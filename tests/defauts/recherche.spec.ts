// U00a : les quatre défauts de la recherche publique constatés sur ntanova.com le 20/12/2026, rejoués sur un jeu fictif.
// Chaque test PASSE tant que son défaut est présent : il décrit ce qu'Astro fait, à côté de ce qui est attendu. La cible
// est écrite en Pest (`apps/laravel/tests/Feature/Recherche/DefautsRechercheTest.php`).
//
// Défauts 1 à 3 : la page construite et son vrai script, `/recherche.json` remplacé par le jeu fictif.
// Défaut 4 : la première réponse HTML, sans JavaScript, sur le catalogue du faux serveur.
import { readFileSync } from 'node:fs';
import { expect, test, type Page } from '@playwright/test';
import { filtrer, lireEtat } from '../../src/modele/liste-ecoles';
import type { LigneRecherche } from '../../src/modele/recherche';

interface SiteDuJeu {
  cle: string;
  numero: string;
  slug: string;
  etablissement: string;
  site: string | null;
  ville: string;
  arrondissement: string;
  repere: string | null;
  cycles: LigneRecherche['c'];
  formations: {
    cycle: LigneRecherche['c'][number];
    titre: string;
    diplome: 'licence' | null;
    rythmes: ('jour' | 'soir' | 'weekend')[];
  }[];
}

const JEU = JSON.parse(
  readFileSync('apps/laravel/tests/Fixtures/recherche/jeu-u00a.json', 'utf8'),
) as { sites: SiteDuJeu[]; attendus: Record<string, string[]> };

const segment = (nom: string) =>
  nom
    .normalize('NFD')
    .replace(/\p{Diacritic}/gu, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-');

/** Le jeu sous la forme de `/recherche.json` : l'identifiant d'une ligne est la « cle » du jeu. */
const LIGNES: LigneRecherche[] = JEU.sites.map((s) => ({
  i: s.cle,
  n: s.etablissement,
  ...(s.site ? { e: s.site } : {}),
  u: `/ecoles/${s.slug}-${s.numero}/`,
  d: `Congo › ${s.ville} › ${s.arrondissement}`,
  z: `congo/${segment(s.ville)}/${segment(s.arrondissement)}`,
  ...(s.repere ? { r: s.repere } : {}),
  c: s.cycles,
  f: s.formations.map((f) => ({
    c: f.cycle,
    t: f.titre,
    ...(f.diplome ? { d: f.diplome } : {}),
    y: f.rythmes,
  })),
}));

const identifiants = async (page: Page) =>
  (
    await page
      .locator('[data-cartes] [data-ecole]')
      .evaluateAll((els) => els.map((e) => e.getAttribute('data-ecole')!))
  ).sort();

/** Ouvre la liste sur ces paramètres et attend que le script ait répondu depuis le jeu. */
async function ouvrir(page: Page, parametres: Record<string, string>) {
  await page.goto(`/ecoles/?${new URLSearchParams(parametres)}`);
  await expect(page.locator('[data-liste]')).toHaveAttribute('data-resultat', /^(vide|trouve)$/);
}

test.describe('sur le jeu fictif', () => {
  test.beforeEach(async ({ page }) => {
    await page.route('**/recherche.json', (r) => r.fulfill({ json: LIGNES }));
  });

  test('défaut 1 : le mot « primaire » ne trouve rien, le niveau Primaire trouve', async ({
    page,
  }) => {
    await ouvrir(page, { niveau: 'P', ou: 'Tié-Tié' });
    expect(await identifiants(page)).toEqual(JEU.attendus['primaire_a_tie_tie']);

    await ouvrir(page, { q: 'primaire', ou: 'Tié-Tié' });
    expect(await identifiants(page)).toEqual([]); // attendu : les mêmes que par le niveau
  });

  test('défaut 2 : après « Chercher anglais », le champ garde « anglais soir »', async ({
    page,
  }) => {
    await ouvrir(page, { q: 'anglais soir' });
    expect(await identifiants(page)).toEqual([]);

    await page.getByRole('button', { name: /^Chercher « anglais » ·/ }).click();
    await expect(page).toHaveURL(/[?&]q=anglais$/);
    expect(await identifiants(page)).toEqual(
      [
        ...JEU.attendus['cours_d_anglais']!,
        ...JEU.attendus['cours_d_anglais_autres_resultats']!,
      ].sort(), // la licence bilingue y est mêlée aux cours d'anglais
    );
    await expect(page.locator('#liste-q')).toHaveValue('anglais soir'); // attendu : « anglais »
  });

  test('défaut 3 : « cours du soir » propose le mot vide « du »', async ({ page }) => {
    await ouvrir(page, { q: 'cours du soir' });
    expect(await identifiants(page)).toEqual([]); // attendu : les formations du soir

    const premiere = page.locator('[data-sorties] button').first();
    await expect(premiere).toHaveText(/^Chercher « du » ·/);
    await premiere.click();
    // Les repères qui contiennent « du », sans rapport avec un cours du soir.
    expect(await identifiants(page)).toEqual(['cocotiers', 'manguiers']);
  });
});

test.describe('sans JavaScript', () => {
  test.use({ javaScriptEnabled: false });

  test('défaut 4 : la première réponse à « anglais » est tout le catalogue', async ({
    page,
    request,
  }) => {
    const catalogue = (await (await request.get('/recherche.json')).json()) as LigneRecherche[];
    const attendus = filtrer(catalogue, lireEtat(new URLSearchParams({ q: 'anglais' }))).map(
      (t) => t.ligne.i,
    );

    await page.goto('/ecoles/');
    const sansRecherche = await identifiants(page);
    expect(sansRecherche.length).toBeGreaterThan(attendus.length);

    await page.goto('/ecoles/?q=anglais');
    expect(await identifiants(page)).toEqual(sansRecherche); // attendu : les seuls `attendus`
    await expect(page.locator('[data-sous-titre]')).toContainText(`${catalogue.length} écoles`);
  });
});
