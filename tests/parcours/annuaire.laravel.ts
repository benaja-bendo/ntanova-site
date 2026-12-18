import { readFile } from 'node:fs/promises';
import { expect, test } from '@playwright/test';
import { erreurFicheV1, fichePubliqueV1 } from '../../contrats/http/fiche-publique';
import { libelleNiveau } from '../../src/modele/libelles';
import { lireHorairesServis, lireValeursServies } from '../../src/modele/page-servie';
import { libellesDesHoraires } from '../../src/modele/presentation-fiche';

for (const numero of ['158427', '904316']) {
  test(`campus ${numero} · le HTML sans JS et l’API concordent avec la fiche Astro`, async ({
    page,
    request,
    baseURL,
  }) => {
    const chemin = `/ecoles/groupe-scolaire-exemple-${numero}/`;
    const astro = await readFile(`dist${chemin}index.html`, 'utf8');
    const reference = lireValeursServies(astro);
    if (!reference?.vitrine) throw new Error('Fiche Astro fictive absente ou illisible.');

    const reponse = await request.get(`/api/v1/ecoles/${numero}`);
    expect(reponse.status()).toBe(200);
    const { data } = fichePubliqueV1.parse(await reponse.json());
    expect(data).toMatchObject({
      numero,
      chemin,
      nom: reference.vitrine.nom,
      etiquette: reference.vitrine.etiquette,
      horaires: reference.horaires,
    });

    const externes: string[] = [];
    await page.route('**/*', (route) => {
      const url = new URL(route.request().url());
      if (url.origin === baseURL) return route.continue();
      externes.push(url.origin);
      return route.abort();
    });
    await page.goto('/ecoles/');
    await page.locator(`a[href="${chemin}"]`).click();
    await expect(page).toHaveURL(chemin);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(data.nom);
    const article = page.getByRole('article');
    await expect(article).toContainText(data.etiquette!);
    await expect(article).toContainText(`${data.arrondissement} · ${data.ville}`);
    await expect(article.getByRole('definition')).toHaveText([
      data.niveaux.map((niveau) => libelleNiveau[niveau]).join(' · '),
      libellesDesHoraires(reference.horaires).join(' · ') || 'Non renseignés',
    ]);
    expect(lireHorairesServis(await page.content())).toBe(lireHorairesServis(astro));
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
      360,
    );
    expect(externes).toEqual([]);
  });
}

test('une fiche inconnue ne renvoie aucune donnée de repli', async ({ request }) => {
  const reponse = await request.get('/api/v1/ecoles/000000');
  expect(reponse.status()).toBe(404);
  expect(erreurFicheV1.parse(await reponse.json())).toEqual({ erreur: 'introuvable' });
});
