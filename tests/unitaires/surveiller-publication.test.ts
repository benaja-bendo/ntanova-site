import { describe, expect, it } from 'vitest';
import {
  jugerEtat,
  lireLaFiche,
  SEUILS,
  type EtatDuRegistre,
} from '../../outils/surveiller-publication';

/**
 * Lot 3c : la commande de surveillance dit si la publication va bien. On l'éprouve sans réseau : un état lu, une heure, un
 * jugement. Les seuils sont ceux de B-SEANCE.md, posés avant toute mesure.
 */
const t0 = Date.parse('2026-12-16T12:00:00.000Z');
const il = (s: number) => new Date(t0 - s * 1000).toISOString();
const sain = (): EtatDuRegistre => ({
  maintenant: t0,
  source: true,
  alarme: t0 + 5000,
  releves: { echecs: 0, reussiLe: il(8), prochain: t0 + 7000, erreur: null },
  taches: [],
  tachesParEtat: [],
  appliques: [],
  retraits: [],
  alarmesMax: { appels: 31, nombre: 12 },
  limiteDAppels: 45,
  construitLe: '2026-12-16T10:00:00.000Z',
});
const gravite = (e: EtatDuRegistre) => jugerEtat(e).gravite;

describe('la surveillance de la publication', () => {
  it('dit OK pour un registre qui relève, sans tâche en retard', () => {
    expect(gravite(sain())).toBe('OK');
  });

  it('prévient quand aucun consommateur n’est configuré (avant l’activation)', () => {
    const e = { ...sain(), source: false, releves: null };
    const { gravite: g, constats } = jugerEtat(e);
    expect(g).toBe('ATTENTION');
    expect(constats[0]!.texte).toContain('Aucun consommateur');
  });

  it('juge le relevé à son âge : sain jusqu’à 60 s, en panne au-delà de 180 s ou après trois échecs', () => {
    const avec = (age: number, echecs = 0) => ({
      ...sain(),
      releves: { echecs, reussiLe: il(age), prochain: t0, erreur: echecs ? 'base' : null },
    });
    expect(gravite(avec(SEUILS.releveSainS))).toBe('OK');
    expect(gravite(avec(SEUILS.releveSainS + 1))).toBe('ATTENTION');
    expect(gravite(avec(SEUILS.relevePanneS + 1))).toBe('PANNE');
    expect(gravite(avec(20, 1))).toBe('ATTENTION');
    expect(gravite(avec(20, SEUILS.echecsDeReleveAvantPanne))).toBe('PANNE');
  });

  it('un relevé jamais réussi est une attente, puis une panne après trois échecs', () => {
    const jamais = (echecs: number) => ({
      ...sain(),
      releves: { echecs, reussiLe: null, prochain: t0, erreur: 'jeton' },
    });
    expect(gravite(jamais(0))).toBe('ATTENTION');
    expect(gravite(jamais(3))).toBe('PANNE');
  });

  it('signale une tâche en échec, une attente trop longue et une intention abandonnée', () => {
    const e = sain();
    e.tachesParEtat = [{ etat: 'echec', n: 1 }];
    e.taches = [
      { id: 1, numero: 42, etat: 'echec', cree_le: il(900), fini_le: il(800), erreur: 'base' },
    ];
    const { gravite: g, constats } = jugerEtat(e);
    expect(g).toBe('ATTENTION');
    expect(constats.some((c) => c.texte.includes('fiche 42 (base)'))).toBe(true);

    const attente = sain();
    attente.tachesParEtat = [{ etat: 'attente', n: 1 }];
    attente.taches = [
      {
        id: 2,
        numero: 7,
        etat: 'attente',
        cree_le: il(SEUILS.attenteSuspecteS + 1),
        fini_le: null,
        erreur: null,
      },
    ];
    expect(gravite(attente)).toBe('ATTENTION');
    attente.taches[0]!.cree_le = il(30);
    expect(gravite(attente)).toBe('OK');

    const abandon = sain();
    abandon.appliques = [{ numero: 9, etat: 'abandonnee', erreur: 'base' }];
    expect(jugerEtat(abandon).constats.some((c) => c.texte.includes('fiches 9'))).toBe(true);
    expect(gravite(abandon)).toBe('ATTENTION');
  });

  it('une alarme qui dépasse sa limite d’appels est une panne', () => {
    const e = sain();
    e.alarmesMax = { appels: 46, nombre: 3 };
    expect(gravite(e)).toBe('PANNE');
    e.alarmesMax = { appels: 45, nombre: 3 };
    expect(gravite(e)).toBe('OK');
  });

  it('ne rend jamais le secret, même cité dans une erreur du relevé', () => {
    const e = sain();
    e.releves = { echecs: 1, reussiLe: il(10), prochain: t0, erreur: 'base' };
    expect(JSON.stringify(jugerEtat(e))).not.toMatch(/secret|jeton/i);
  });
});

describe('la fiche servie', () => {
  const page = (revision: string) =>
    `<html><body data-revision-horaires="${revision}"></body></html>`;
  const lire =
    (
      fiche: { statut: number; revision?: string },
      base: { revision: string | null }[] | null,
    ): typeof fetch =>
    async (url) => {
      if (String(url).includes('/rest/v1/'))
        return base === null ? new Response(null, { status: 503 }) : Response.json(base);
      return new Response(fiche.statut === 200 ? page(fiche.revision ?? '') : '', {
        status: fiche.statut,
        headers: { 'x-ntanova-fiche': 'calculee' },
      });
    };
  const base = { url: 'https://base.invalid', cle: 'publique' };

  it('compare la révision servie à celle de la base', async () => {
    const bon = await lireLaFiche(
      'https://site.invalid',
      '/ecoles/exemple-12/',
      base,
      lire({ statut: 200, revision: 'r1' }, [{ shifts_revision: 'r1' } as never]),
    );
    expect(bon.at(-1)!.gravite).toBe('OK');
    const faux = await lireLaFiche(
      'https://site.invalid',
      '/ecoles/exemple-12/',
      base,
      lire({ statut: 200, revision: 'r0' }, [{ shifts_revision: 'r1' } as never]),
    );
    expect(faux.at(-1)!.gravite).toBe('ATTENTION');
  });

  it('une école que la base ne publie plus mais que le site sert est une panne', async () => {
    const c = await lireLaFiche(
      'https://site.invalid',
      '/ecoles/exemple-12/',
      base,
      lire({ statut: 200, revision: 'r1' }, []),
    );
    expect(c.at(-1)!.gravite).toBe('PANNE');
    const absente = await lireLaFiche(
      'https://site.invalid',
      '/ecoles/exemple-12/',
      base,
      lire({ statut: 404 }, []),
    );
    expect(absente.at(-1)!.gravite).toBe('OK');
  });

  it('refuse un chemin qui n’est pas une fiche d’école', async () => {
    for (const chemin of ['/admin/', '/ecoles/../x/', 'https://autre.invalid/', '/ecoles/a b/'])
      expect(
        (await lireLaFiche('https://site.invalid', chemin, base, lire({ statut: 200 }, [])))[0]!
          .gravite,
      ).toBe('PANNE');
  });
});
