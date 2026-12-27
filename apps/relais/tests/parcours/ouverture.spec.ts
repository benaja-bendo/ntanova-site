import { expect, test, type Page } from '@playwright/test';
import { seConnecter } from './aides';

// La toute première ouverture : rien n'est encore gardé sur le téléphone, et des fichiers peuvent ne jamais arriver.
test.use({ serviceWorkers: 'block' });

const ENTREE = /\/assets\/index-[^/]*\.js/;
const PREMIER_ECRAN = /\/assets\/Accueil-[^/]*\.js/;
const TOUT = /\/assets\//;

const reessayer = (page: Page) => page.getByRole('link', { name: 'Réessayer' });
const jamais = () => new Promise<void>(() => {});

for (const [cas, motif] of [
  ['le script est refusé', ENTREE],
  ['aucun fichier n’arrive', TOUT],
] as const) {
  test(`${cas} : l'attente se dit, puis « Réessayer » rouvre l'application`, async ({ page }) => {
    // Ce qui est retenu le reste : seul « Réessayer » redemande les fichiers.
    let revenu = false;
    await page.route(motif, (route) =>
      revenu ? route.continue() : motif === ENTREE ? route.abort() : jamais(),
    );
    await page.goto('/', { waitUntil: 'commit' });
    await expect(page.getByText('Ouverture de l’espace relais…')).toBeVisible();
    await expect(reessayer(page)).toBeHidden();
    // Peint à l'écran, et pas seulement présent dans la page : une feuille de style qui manque ne cache rien.
    await expect
      .poll(() =>
        page.evaluate(() => performance.getEntriesByName('first-contentful-paint').length),
      )
      .toBe(1);
    await expect(reessayer(page)).toBeVisible({ timeout: 12_000 });

    revenu = true;
    await reessayer(page).click();
    await expect(page.getByRole('button', { name: /Continuer avec/ })).toBeVisible();
    await expect(reessayer(page)).toHaveCount(0);
  });
}

test("une connexion lente ouvre l'application, même après le message", async ({ page }) => {
  await page.route(ENTREE, async (route) => {
    await new Promise((fin) => setTimeout(fin, 11_000));
    await route.continue();
  });
  await page.goto('/', { waitUntil: 'commit' });
  await expect(reessayer(page)).toBeVisible({ timeout: 10_500 });
  await expect(page.getByRole('button', { name: /Continuer avec/ })).toBeVisible();
});

for (const adresse of ['/', '/#/missions']) {
  test(`un écran qui n'arrive pas (${adresse}) ne laisse ni page blanche ni message technique`, async ({
    page,
  }) => {
    await seConnecter(page);
    await expect(page.getByRole('button', { name: 'Ajouter une école' })).toBeVisible();
    await page.goto('about:blank');

    let reseau: 'muet' | 'coupe' | 'revenu' = 'muet';
    await page.route(PREMIER_ECRAN, (route) =>
      reseau === 'muet' ? jamais() : reseau === 'coupe' ? route.abort() : route.continue(),
    );
    await page.goto(adresse, { waitUntil: 'commit' });
    await expect(page.getByRole('button', { name: 'Recharger' })).toBeVisible({ timeout: 12_000 });
    await expect(page.getByText('Ouverture de l’espace relais…')).toBeVisible();

    reseau = 'coupe';
    await page.getByRole('button', { name: 'Recharger' }).click();
    await expect(
      page.getByRole('heading', { name: 'Cet écran ne s’est pas ouvert' }),
    ).toBeVisible();
    await expect(page.locator('body')).not.toContainText('Error');

    reseau = 'revenu';
    await page.getByRole('button', { name: 'Réessayer' }).click();
    await expect(page.getByRole('button', { name: 'Ajouter une école' })).toBeVisible();
  });
}
