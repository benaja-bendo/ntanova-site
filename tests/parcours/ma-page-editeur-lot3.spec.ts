// Lot éditeur 3 : Formations du supérieur, Admission (pièces, lieu de dépôt, étapes, 2e rentrée)
// et Agrément officiel, soumis en lot et relus dans Corrections.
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

test.describe('Ma page : éditeur complet lot 3 (supérieur, admission, agrément)', () => {
  test('activer le cycle supérieur, ajouter une formation, un agrément et soumettre en lot vers Corrections', async ({
    page,
    context,
  }) => {
    test.setTimeout(90_000);
    await entrerBicala(page, /Plateau/);
    await sansDebordement(page);

    // 1. Activer le cycle Supérieur dans Enseignement
    await page.locator('[data-action="ouvrir-enseignement"]').click();
    await page.getByLabel('Supérieur').check();
    await page.getByRole('button', { name: 'Garder ce changement pour l’envoi' }).click();

    // 2. La carte Formations du supérieur apparaît -> ajouter une Licence
    await expect(page.locator('[data-action="ouvrir-formations-superieur"]')).toBeVisible();
    await page.locator('[data-action="ouvrir-formations-superieur"]').click();
    await expect(page.locator('#rubrique-formations-superieur')).toBeVisible();
    await page.getByLabel('Intitulé de la formation').fill('Licence Génie logiciel');
    await page.getByLabel('Niveau d’entrée').fill('Bac C ou D');
    await page.getByRole('button', { name: 'Ajouter cette formation' }).click();
    await expect(page.getByText(/Licence Génie logiciel/)).toBeVisible();
    await page.getByRole('button', { name: 'Garder ce changement pour l’envoi' }).click();

    // 3. Ouvrir Agrément -> ajouter une référence officielle
    await page.locator('[data-action="ouvrir-agrement"]').click();
    await expect(page.locator('#rubrique-agrement')).toBeVisible();
    await page.getByLabel('Numéro / référence officielle').fill('Arrêté n° 2025-42 MESRS');
    await page.getByLabel('Date de délivrance').fill('2025-04-12');
    await page.getByRole('button', { name: 'Ajouter cette référence' }).click();
    await expect(page.getByText(/Arrêté n° 2025-42 MESRS/)).toBeVisible();
    await page.getByRole('button', { name: 'Garder ce changement pour l’envoi' }).click();

    // 4. Vérifier et envoyer le lot (3 changements)
    await page.locator('[data-action="ouvrir-recapitulatif"]').click();
    await expect(page.locator('[data-recap-item="enseignement"]')).toBeVisible();
    await expect(page.locator('[data-recap-item="formations_superieur"]')).toBeVisible();
    await expect(page.locator('[data-recap-item="agrement"]')).toBeVisible();
    await sansDebordement(page);
    await page.locator('[data-champ="recap-confirmation"]').check();
    await page.locator('[data-action="confirmer-envoi-lot"]').click();
    await expect(page.getByText(/3 changements envoyés à NTanova/)).toBeVisible();

    // 5. Relecture côté NTanova dans Corrections
    const admin = await context.newPage();
    await admin.goto('/admin/?scenario=admin#corrections');
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    await expect(admin.locator('[data-diff="formations_superieur"]').first()).toContainText(
      'Licence Génie logiciel',
    );
    await expect(admin.locator('[data-diff="agrement"]').first()).toContainText(
      'Arrêté n° 2025-42 MESRS',
    );
    await admin
      .locator('[data-rubrique="formations_superieur"]')
      .first()
      .getByRole('button', { name: 'Accepter' })
      .click();
    await admin
      .locator('[data-rubrique="agrement"]')
      .first()
      .getByRole('button', { name: 'Accepter' })
      .click();
    await admin.close();
  });
});
