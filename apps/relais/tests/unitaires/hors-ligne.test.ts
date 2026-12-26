// Ce que le téléphone d'un relais garde : les fiches et les photos vivent dans IndexedDB (Dexie), jamais dans
// `localStorage` ni `sessionStorage` (une limite de 5 Mo, effacés par le navigateur sans prévenir, et lus par n'importe quel
// script de la page). Ces tests relisent le code : si quelqu'un y remet un `localStorage`, ils échouent.
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { describe, expect, it } from 'vitest';

const SRC = join(import.meta.dirname, '../../src');

function fichiersDe(dossier: string): string[] {
  return readdirSync(join(SRC, dossier)).flatMap((nom) => {
    const chemin = join(dossier, nom);
    if (statSync(join(SRC, chemin)).isDirectory()) return fichiersDe(chemin);
    return /\.(ts|tsx)$/.test(nom) ? [chemin] : [];
  });
}

/** Le code d'un fichier, sans ses commentaires (un commentaire peut dire « jamais localStorage »). */
function code(chemin: string): string {
  return readFileSync(join(SRC, chemin), 'utf8')
    .replace(/\/\*[\s\S]*?\*\//g, '')
    .replace(/(^|[^:])\/\/.*$/gm, '$1');
}

const STOCKAGES_DU_NAVIGATEUR = /\b(localStorage|sessionStorage)\b/;

describe('fiches et photos : IndexedDB, jamais localStorage', () => {
  it('seule la reprise d’une ancienne session touche localStorage (le faux serveur mis à part)', () => {
    const fautifs = fichiersDe('.')
      .filter((f) => !f.startsWith('api/faux'))
      .filter((f) => STOCKAGES_DU_NAVIGATEUR.test(code(f)))
      .map((f) => relative('.', f))
      .sort();
    // La reprise, une fois, d'une session ouverte par la version d'avant, aussitôt retirée de là ; le faux serveur, qui
    // vit dans le navigateur, garde son état sous ses clés (jamais les fiches du relais).
    expect(fautifs).toEqual(['api/commun/stockage-session.ts']);
    const reprise = code('api/commun/stockage-session.ts');
    expect(reprise).toContain('localStorage.removeItem');
    expect(reprise).not.toContain('localStorage.setItem');
  });

  it('le téléphone garde les fiches avec leurs photos dans une base locale Dexie', () => {
    const base = code('db/base-locale.ts');
    expect(base).toContain("from 'dexie'");
    expect(base).toContain('fiches');
    // Les photos sont des octets dans la fiche, ni du texte ni un `Blob` : Safari ne sait plus relire celui d'une fiche réécrite.
    expect(code('domain/fiche.ts')).toMatch(/contenu: ArrayBuffer \| null/);
  });

  it('les versions de la base du téléphone se suivent sans trou', () => {
    const versions = [...code('db/base-locale.ts').matchAll(/\.version\((\d+)\)/g)].map((m) =>
      Number(m[1]),
    );
    expect(versions).toEqual(versions.map((_, i) => i + 1));
  });
});

describe('les frontières de l’architecture', () => {
  it('seul src/api/supabase/ connaît Supabase', () => {
    const fautifs = fichiersDe('.')
      .filter((f) => !f.startsWith('api/supabase'))
      .filter((f) => /@supabase\//.test(code(f)));
    expect(fautifs).toEqual([]);
  });

  it('le domaine ne dépend ni de React, ni de l’API, ni de l’interface', () => {
    const fautifs = fichiersDe('domain').filter((f) =>
      /from '(react|react-dom|react-router|zustand|@\/(api|features|components|stores))/.test(
        code(f),
      ),
    );
    expect(fautifs).toEqual([]);
  });
});
