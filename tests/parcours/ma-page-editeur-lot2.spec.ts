// Lot éditeur 2 : Enseignement (cycles, langues, programme, séries) + Places disponibles (30 j) & Effectifs par classe
// avec opt-in public, soumission en lot et relecture avant/après dans Corrections.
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

test.describe('Ma page : éditeur complet lot 2 (enseignement, places et effectifs)', () => {
  test('éditer les cycles, langues et séries puis activer places & effectifs, envoyer en lot et accepter dans Corrections', async ({
    page,
    context,
  }) => {
    test.setTimeout(90_000);
    await entrerBicala(page, /Plateau/);
    await sansDebordement(page);

    // 1. Ouvrir Enseignement (plus de renvoi vers Contact !)
    await page.locator('[data-action="ouvrir-enseignement"]').click();
    await expect(page.locator('#rubrique-enseignement')).toBeVisible();
    await page.getByLabel('Lycée').check();
    await page.getByLabel('Anglais').check();
    await page
      .getByLabel('Programme et particularité pédagogique (facultatif)')
      .fill('Programme congolais bilingue');
    await page.getByLabel('Intitulé affiché').fill('Série C');
    await page.getByLabel('Série du bac (facultatif)').selectOption('c');
    await page.getByLabel('Diplôme préparé (facultatif)').selectOption('bac');
    await page.getByRole('button', { name: 'Ajouter cette série' }).click();
    await expect(page.getByText('Lycée · Série C')).toBeVisible();
    await page.getByRole('button', { name: 'Garder ce changement pour l’envoi' }).click();

    await expect(page.locator('[data-barre-changements]')).toContainText(
      '1 changement en brouillon',
    );

    // 2. Ouvrir Places & Effectifs, activer l'opt-in et ajouter une annonce + une tranche
    await page.locator('[data-action="ouvrir-places-effectifs"]').click();
    await expect(page.locator('#rubrique-places-effectifs')).toBeVisible();
    await page.getByLabel('Afficher les places disponibles sur notre page publique').check();
    await page.getByLabel('Afficher les tranches d’effectifs sur notre page publique').check();

    // Ajouter une ligne de places
    const blocPlaces = page.locator('section').filter({ hasText: 'Places disponibles' }).first();
    await blocPlaces.getByLabel('Cycle').selectOption('lycee');
    await blocPlaces.getByLabel('Classe (facultatif)').fill('Seconde C');
    await blocPlaces.getByRole('button', { name: 'Ajouter ces places' }).click();
    await expect(blocPlaces.getByText(/Lycée · Seconde C/)).toBeVisible();

    // Ajouter une tranche d'effectif
    const blocEffectifs = page
      .locator('section')
      .filter({ hasText: 'Effectifs indicatifs par classe' })
      .first();
    await blocEffectifs.getByLabel('Classe (facultatif)').fill('6e');
    await blocEffectifs.getByLabel('Tranche par classe').selectOption('20_a_34');
    await blocEffectifs.getByRole('button', { name: 'Ajouter cet effectif' }).click();
    await expect(blocEffectifs.getByText(/6e — 20 à 34 élèves/)).toBeVisible();

    await page.getByRole('button', { name: 'Garder ce changement pour l’envoi' }).click();

    // 3. Vérifier et envoyer le lot (2 changements)
    await page.locator('[data-action="ouvrir-recapitulatif"]').click();
    await expect(page.locator('[data-recap-item="enseignement"]')).toBeVisible();
    await expect(page.locator('[data-recap-item="places_effectifs"]')).toBeVisible();
    await sansDebordement(page);
    await page.locator('[data-champ="recap-confirmation"]').check();
    await page.locator('[data-action="confirmer-envoi-lot"]').click();
    await expect(page.getByText(/2 changements envoyés à NTanova/)).toBeVisible();

    // 4. Relecture côté NTanova dans Corrections
    const admin = await context.newPage();
    await admin.goto('/admin/?scenario=admin#corrections');
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    await expect(admin.locator('[data-diff="enseignement"]').first()).toContainText('Série C');
    await expect(admin.locator('[data-diff="places_effectifs"]').first()).toContainText(
      'Seconde C',
    );
    await admin
      .locator('[data-rubrique="enseignement"]')
      .first()
      .getByRole('button', { name: 'Accepter' })
      .click();
    await admin
      .locator('[data-rubrique="places_effectifs"]')
      .first()
      .getByRole('button', { name: 'Accepter' })
      .click();
    await admin.close();
  });
});
