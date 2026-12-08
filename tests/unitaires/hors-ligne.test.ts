// Ce que le téléphone d'un relais garde : les fiches et les photos vivent dans IndexedDB (Dexie), jamais dans
// `localStorage` ni `sessionStorage` (une limite de 5 Mo, effacés par le navigateur sans prévenir, et lus par
// n'importe quel script de la page). Ces tests relisent le code : si quelqu'un y remet un `localStorage`, ils échouent.
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative } from 'node:path';
import { describe, expect, it } from 'vitest';

const RACINE = join(import.meta.dirname, '../..');

function fichiersDe(dossier: string): string[] {
  return readdirSync(join(RACINE, dossier)).flatMap((nom) => {
    const chemin = join(dossier, nom);
    if (statSync(join(RACINE, chemin)).isDirectory()) return fichiersDe(chemin);
    return /\.(ts|tsx|astro)$/.test(nom) ? [chemin] : [];
  });
}

/** Le code d'un fichier, sans ses commentaires (un commentaire peut dire « jamais localStorage »). */
function code(chemin: string): string {
  return readFileSync(join(RACINE, chemin), 'utf8')
    .replace(/\/\*[\s\S]*?\*\//g, '')
    .replace(/(^|[^:])\/\/.*$/gm, '$1');
}

const STOCKAGES_DU_NAVIGATEUR = /\b(localStorage|sessionStorage)\b/;

describe('fiches et photos : IndexedDB, jamais localStorage', () => {
  it('l’espace relais n’utilise ni localStorage ni sessionStorage', () => {
    const fautifs = fichiersDe('src/app/relais').filter((f) =>
      STOCKAGES_DU_NAVIGATEUR.test(code(f)),
    );
    expect(fautifs).toEqual([]);
  });

  it('le modèle, les écrans de l’administration et l’adaptateur Supabase non plus, sauf la reprise d’une ancienne session', () => {
    const dossiers = ['src/modele', 'src/app/admin', 'src/infra/supabase', 'src/ui'];
    const fautifs = dossiers
      .flatMap(fichiersDe)
      .filter((f) => STOCKAGES_DU_NAVIGATEUR.test(code(f)))
      .map((f) => relative('.', f));
    // La reprise, une fois, d'une session ouverte par la version d'avant, aussitôt retirée de là ; et, depuis le lot 4
    // (16/11/2026), la clé tirée au hasard de « Demander la vérification » sur la fiche publique : ni fiche ni photo, seulement
    // `ntanova-cle`, dont la base ne reçoit que l'empreinte. La session unique vit dans IndexedDB (`ntanova-session`), jamais
    // dans `localStorage` ni `sessionStorage`.
    expect(fautifs).toEqual(['src/infra/supabase/stockage-session.ts', 'src/ui/FicheEcole.astro']);
    const ecole = code('src/infra/supabase/espace-ecole.ts');
    expect(ecole).not.toMatch(/localStorage|sessionStorage|document\.cookie/);
    const fiche = code('src/ui/FicheEcole.astro');
    expect(fiche.match(/localStorage\.\w+\('[^']*'/g)).toEqual([
      "localStorage.getItem('ntanova-cle'",
      "localStorage.setItem('ntanova-cle'",
    ]);
    expect(fiche).not.toMatch(/sessionStorage/);
    const reprise = code('src/infra/supabase/stockage-session.ts');
    expect(reprise).toContain('localStorage.removeItem');
    expect(reprise).not.toContain('localStorage.setItem');
  });

  it('le téléphone garde les fiches avec leurs photos dans une base locale Dexie', () => {
    const base = code('src/app/relais/base-locale.ts');
    expect(base).toContain("from 'dexie'");
    expect(base).toContain('fiches');
    // Les photos sont des fichiers (Blob) dans la fiche, pas du texte.
    expect(readFileSync(join(RACINE, 'src/app/relais/base-locale.ts'), 'utf8')).toMatch(/Blob/);
  });

  it('le faux serveur, lui, vit dans le navigateur : il est le seul à écrire dans localStorage, et jamais pour les fiches du relais', () => {
    const faux = fichiersDe('src/infra/faux').filter((f) => STOCKAGES_DU_NAVIGATEUR.test(code(f)));
    // Depuis la refonte, lot 3C : les fausses portes publiques écrivent dans la même fausse base de messages, et rien d'autre.
    // Lot 0, volet 3 : le faux second facteur de l'administration garde son état sous sa propre clé, rien d'autre.
    // Lot 1 SaaS, session école : le faux serveur des mandats garde son état sous sa clé ; la SESSION de l'école, elle, reste
    // en mémoire (aucun stockage dans `src/app/ecole/` ni dans l'adaptateur Supabase, vérifié plus haut).
    // Lot 2, relecture : le faux serveur de la relecture LIT la révision « servie » réglée par un parcours, et écrit
    // seulement par l'état de l'espace école.
    // Lot C des retours du 03/12 : le faux serveur de « Utilisateurs » garde les gestes (activation, suspension) sous sa
    // clé ; la recherche, elle, n'est jamais écrite.
    // Lot E : le scénario fictif « Bicala School » (`?scenario=bicala`) repart d'un état de l'espace école, sous les clés
    // du faux serveur de l'école, et vide la session de l'onglet.
    // Ticket 292 : les épreuves d'un geste (`ntanova-faux-panne-geste`, `ntanova-faux-geste-lent`) se LISENT seulement.
    // Session unique (08/12/2026) : `src/infra/faux/session.ts` centralise la session du faux serveur sous la clé
    // `ntanova-faux-serveur` (et la reflète dans IndexedDB `ntanova-session` pour l'en-tête public).
    expect(faux.map((f) => relative('.', f))).toEqual([
      'src/infra/faux/demandes-publiques.ts',
      'src/infra/faux/double-verification.ts',
      'src/infra/faux/epreuves.ts',
      'src/infra/faux/espace-ecole.ts',
      'src/infra/faux/index.ts',
      'src/infra/faux/mandats-admin.ts',
      'src/infra/faux/relecture-vitrine.ts',
      'src/infra/faux/scenario-bicala.ts',
      'src/infra/faux/session.ts',
      'src/infra/faux/utilisateurs.ts',
    ]);
    expect(code('src/infra/faux/session.ts').match(/localStorage\.setItem\([^,]*/g)).toEqual([
      'localStorage.setItem(CLE_FAUX_SERVEUR',
      'localStorage.setItem(CLE_FAUX_SERVEUR',
    ]);
    expect(
      code('src/infra/faux/scenario-bicala.ts').match(
        /localStorage\.(setItem|removeItem)\([^,)]*/g,
      ),
    ).toEqual([
      "localStorage.setItem('ntanova-faux-scenario'",
      "localStorage.removeItem('ntanova-faux-ecole'",
      "localStorage.removeItem('ntanova-faux-ecole-page-servie'",
      "localStorage.setItem('ntanova-faux-ecole-compte'",
      "localStorage.setItem('ntanova-faux-ecole-profils'",
    ]);
    expect(code('src/infra/faux/utilisateurs.ts').match(/localStorage\.setItem\([^,]*/g)).toEqual([
      'localStorage.setItem(CLE',
    ]);
    expect(code('src/infra/faux/relecture-vitrine.ts')).not.toMatch(
      /localStorage\.(setItem|removeItem)/,
    );
    // Lot E : « Modifier mon profil » écrit le nom dans les profils imités, comme `profiles.display_name`.
    expect(code('src/infra/faux/espace-ecole.ts').match(/localStorage\.setItem\([^,]*/g)).toEqual([
      'localStorage.setItem(CLE_ECOLE',
      // Lot C1 : la page servie figée de chaque site (`pageServie`), jamais une fiche du relais.
      'localStorage.setItem(CLE_PAGE_SERVIE',
      "localStorage.setItem('ntanova-faux-ecole-profils'",
    ]);
    expect(code('src/infra/faux/mandats-admin.ts')).not.toMatch(
      /localStorage\.(setItem|removeItem)/,
    );
    expect(
      code('src/infra/faux/demandes-publiques.ts').match(/localStorage\.setItem\([^,]*/g),
    ).toEqual(["localStorage.setItem('ntanova-faux-messages'"]);
    expect(
      code('src/infra/faux/double-verification.ts').match(/localStorage\.setItem\([^,]*/g),
    ).toEqual(['localStorage.setItem(CLE']);
  });

  it('un formulaire public garde son brouillon dans l’onglet (sessionStorage), jamais dans localStorage', () => {
    const formulaire = code('src/app/formulaires/formulaire.ts');
    expect(formulaire).not.toMatch(/localStorage|document\.cookie|indexedDB|console\./);
    expect(formulaire.match(/sessionStorage\.\w+/g)).toEqual([
      'sessionStorage.getItem',
      'sessionStorage.setItem',
      'sessionStorage.removeItem',
    ]);
  });

  it('Mon compte et Mon école gardent leur état dans l’onglet (sessionStorage), jamais dans localStorage ni IndexedDB', () => {
    const onglet = code('src/app/ecole/session-onglet.ts');
    expect(onglet).not.toMatch(/localStorage|document\.cookie|indexedDB/);
    expect(onglet).toMatch(/sessionStorage/);
  });
});
