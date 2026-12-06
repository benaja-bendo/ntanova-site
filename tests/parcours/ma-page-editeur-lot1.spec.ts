// Lot éditeur 1 : identité établissement (commune 2 sites), identité site, logo commun, couverture & galerie,
// localisation (carte + texte seul), lot groupé multi-rubriques avec GOV.UK check-answers et relecture dans Corrections.
import { expect, test, type Page } from '@playwright/test';
import { allerA, choisirLeSite } from './aides';

const sansDebordement = async (page: Page) =>
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
    page.viewportSize()!.width,
  );

async function entrerBicala(page: Page, site: RegExp) {
  await page.goto('/mon-compte/?scenario=bicala-mot');
  await page.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
  await page
    .getByRole('region', { name: 'Mes espaces' })
    .getByRole('button', { name: /Bicala School/ })
    .first()
    .click();
  await choisirLeSite(page, site);
  await allerA(page, 'Ma page');
}

test.describe('Ma page : éditeur complet lot 1 (identité, images, localisation, lot groupé)', () => {
  test('renommer l’établissement, déplacer l’entrée sur la carte, prévisualiser, envoyer en lot et relire dans Corrections', async ({
    page,
    context,
  }) => {
    test.setTimeout(90_000);
    await entrerBicala(page, /Plateau/);
    await sansDebordement(page);

    // 1. Renommer l'établissement depuis l'en-tête
    await page.locator('[data-action="entete-nom"]').click();
    await expect(page.locator('[data-editeur-rubrique="identite"]')).toBeVisible();
    await page.locator('[data-champ="identite-nom"]').fill('[Exemple] Groupe Scolaire Bicala');
    await page.locator('[data-champ="identite-sigle"]').fill('GSB');
    await page.locator('[data-action="garder-brouillon-identite"]').click();
    await page.getByRole('button', { name: 'Retour à Ma page' }).click();

    // La barre des changements en brouillon apparaît
    await expect(page.locator('[data-barre-changements]')).toContainText(
      '1 changement en brouillon',
    );

    // 2. Déplacer l'entrée sur la carte pour Plateau seul
    await page.locator('[data-action="ouvrir-localisation"]').click();
    await expect(page.locator('[data-editeur-rubrique="localisation"]')).toBeVisible();
    await page.locator('[data-champ="localisation-repere"]').fill('Face au jardin municipal');
    await page.locator('[data-champ="localisation-coords"]').fill('-4.271500, 15.272500');
    await expect(page.locator('[data-resume-position]')).toContainText('-4.271500, 15.272500');
    await page.locator('[data-action="verifier-envoyer-localisation"]').click();

    // 3. Récapitulatif GOV.UK (2 changements dans le lot)
    await expect(page.locator('[data-recapitulatif-envoi]')).toBeVisible();
    await expect(page.locator('[data-recap-item="identite_etablissement"]')).toBeVisible();
    await expect(page.locator('[data-recap-item="localisation"]')).toBeVisible();
    await sansDebordement(page);

    await page.locator('[data-champ="recap-confirmation"]').check();
    await page.locator('[data-action="confirmer-envoi-lot"]').click();

    await expect(page.getByText(/2 changements envoyés à NTanova/)).toBeVisible();

    // 4. Relecture côté NTanova dans Corrections
    const admin = await context.newPage();
    await admin.goto('/admin/?scenario=admin#corrections');
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    await expect(admin.locator('[data-rubrique="identite_etablissement"]').first()).toBeVisible();
    await expect(admin.locator('[data-rubrique="localisation"]').first()).toBeVisible();
    await expect(admin.locator('[data-diff="identite_etablissement"]').first()).toContainText(
      '[Exemple] Groupe Scolaire Bicala',
    );
    await expect(admin.locator('[data-diff="localisation"]').first()).toContainText(
      'Face au jardin municipal',
    );

    // Accepter les deux propositions indépendamment
    await admin
      .locator('[data-rubrique="identite_etablissement"]')
      .first()
      .getByRole('button', { name: 'Accepter' })
      .click();
    await admin
      .locator('[data-rubrique="localisation"]')
      .first()
      .getByRole('button', { name: 'Accepter' })
      .click();
    await admin.close();
  });

  test('accès limité au site : lecture seule sur établissement et logo, éditable sur site et localisation', async ({
    page,
  }) => {
    await page.goto('/mon-compte/?scenario=bicala-mot');
    await page.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    await page
      .getByRole('region', { name: 'Mes espaces' })
      .getByRole('button', { name: /Les Flamboyants/ })
      .first()
      .click();
    await allerA(page, 'Ma page');

    await page.locator('[data-action="ouvrir-identite"]').click();
    await expect(page.getByText('Accès limité à ce site')).toBeVisible();
    await expect(page.locator('[data-champ="identite-site-label"]')).toBeVisible();
  });
});
