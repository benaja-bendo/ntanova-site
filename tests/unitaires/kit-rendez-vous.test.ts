// Le kit du rendez-vous (ticket 252) : le lien stable qu'encodent le QR et l'affiche, l'affiche réservée aux pages confirmées,
// ce qu'elle promet, le message à la direction et le dessin du QR.
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import {
  ADRESSE_DU_SITE,
  afficheDisponible,
  cheminDeLAffiche,
  cheminDuQr,
  elementsDeLAffiche,
  lienDeLaPage,
  messageDeLaPage,
} from '../../src/modele/kit-rendez-vous';
import { MARGE_DU_QR, modulesDuQr, svgDuQr } from '../../src/modele/qr';

describe('le lien de la page', () => {
  it('vise le lien court du site public, celui de la configuration d’Astro', () => {
    const site = /site:\s*'([^']+)'/.exec(readFileSync('astro.config.mjs', 'utf8'))?.[1];
    expect(ADRESSE_DU_SITE).toBe(site);
    expect(lienDeLaPage('482913')).toBe('https://ntanova.com/ecoles/482913/');
    expect(lienDeLaPage(482913, 'https://ntanova.com/')).toBe('https://ntanova.com/ecoles/482913/');
    expect(cheminDuQr(482913)).toBe('/partage/qr/482913.svg');
    expect(cheminDeLAffiche('482913')).toBe('/partage/affiche/482913/');
  });
});

describe('l’affiche', () => {
  it('reste réservée à une page confirmée par la direction (registre, 29/10)', () => {
    expect(afficheDisponible({ etat: 'verifiee', verifieeLe: '2026-11-04' })).toBe(true);
    expect(afficheDisponible({ etat: 'relevee', verifieeLe: null })).toBe(false);
    expect(afficheDisponible({ etat: undefined, verifieeLe: undefined })).toBe(false);
  });

  it('suit le seul critère de la construction, pour l’admin aussi : l’état « verifiee » et sa date', () => {
    // Une date sans l'état (ancienne fiche) : la construction ne fait pas l'affiche, le kit ne la propose donc pas.
    expect(afficheDisponible({ etat: 'relevee', verifieeLe: '2026-11-04' })).toBe(false);
    expect(afficheDisponible({ etat: 'verifiee', verifieeLe: null })).toBe(false);
  });

  it('ne promet que ce que la page montre', () => {
    expect(
      elementsDeLAffiche({ frais: true, inscriptions: true, plan: true, photos: true }),
    ).toEqual(['Nos frais', 'Nos dates d’inscription', 'Notre adresse et le plan', 'Nos photos']);
    expect(
      elementsDeLAffiche({ frais: false, inscriptions: false, plan: true, photos: false }),
    ).toEqual(['Notre adresse et le plan']);
    expect(
      elementsDeLAffiche({ frais: false, inscriptions: false, plan: false, photos: false }),
    ).toEqual([]);
  });
});

describe('le message à la direction', () => {
  it('donne le lien public, dit que rien n’est demandé (D2) et que tout est relu (D3), sans « gratuit »', () => {
    const m = messageDeLaPage('[École Exemple]', 'https://ntanova.com/ecoles/482913/');
    expect(m).toContain('[École Exemple]');
    expect(m).toContain('https://ntanova.com/ecoles/482913/');
    expect(m).toContain('On ne vous demande rien pour votre page.');
    expect(m).toContain('nous la relisons avant de la publier');
    expect(m).not.toMatch(/gratuit/i);
  });
});

describe('le QR', () => {
  const lien = 'https://ntanova.com/ecoles/482913/';

  it('a ses trois repères aux coins (7 × 7, cadre plein, cœur 3 × 3)', () => {
    const m = modulesDuQr(lien);
    const n = m.length;
    // 35 octets en correction M : version 3, 29 modules de côté.
    expect(n).toBe(29);
    for (const [l0, c0] of [
      [0, 0],
      [0, n - 7],
      [n - 7, 0],
    ] as const) {
      for (let i = 0; i < 7; i += 1) {
        expect(m[l0]![c0 + i]).toBe(true);
        expect(m[l0 + 6]![c0 + i]).toBe(true);
        expect(m[l0 + i]![c0]).toBe(true);
        expect(m[l0 + i]![c0 + 6]).toBe(true);
      }
      expect(m[l0 + 1]![c0 + 1]).toBe(false);
      expect(m[l0 + 3]![c0 + 3]).toBe(true);
    }
  });

  it('dessine chaque module sombre, et lui seul, avec sa marge', () => {
    const m = modulesDuQr(lien);
    const svg = svgDuQr(lien, { titre: 'QR & <test>' });
    const cote = m.length + 2 * MARGE_DU_QR;
    expect(svg).toContain(`viewBox="0 0 ${cote} ${cote}"`);
    expect(svg).toContain('<title>QR &amp; &lt;test&gt;</title>');
    expect(svg).toContain('fill="currentColor"');
    expect(svg).not.toContain('<rect');
    const sombres = new Set<string>();
    const d = /\sd="([^"]+)"/.exec(svg)![1]!;
    for (const [, x, y, w] of d.matchAll(/M(\d+) (\d+)h(\d+)v1h-\d+z/g))
      for (let i = 0; i < Number(w); i += 1) sombres.add(`${Number(y)},${Number(x) + i}`);
    const attendus = new Set(
      m.flatMap((ligne, l) =>
        ligne.flatMap((s, c) => (s ? [`${l + MARGE_DU_QR},${c + MARGE_DU_QR}`] : [])),
      ),
    );
    expect(sombres).toEqual(attendus);
    expect(svg.length).toBeLessThan(4000);
  });

  it('pose un fond quand on le demande (fichier téléchargé)', () => {
    const svg = svgDuQr(lien, { encre: 'var(--a)', fond: 'var(--b)' });
    expect(svg).toContain('<rect width="37" height="37" fill="var(--b)"/>');
    expect(svg).toContain('fill="var(--a)"');
  });
});
