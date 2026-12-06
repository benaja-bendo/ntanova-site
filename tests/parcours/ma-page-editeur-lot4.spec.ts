// Lot éditeur 4 : Frais (accord daté + P10 lecture seule sans délégation), Nouvelles, et zéro renvoi Contact
// pour un compte habilité sur toutes les rubriques éditables de Ma page.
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

test.describe('Ma page : éditeur complet lot 4 (frais P10, nouvelles, matrice complète)', () => {
  test('ajouter des frais avec accord daté + une nouvelle, vérifier zéro lien Contact sur rubriques éditables, soumettre en lot et accepter dans Corrections', async ({
    page,
    context,
  }) => {
    test.setTimeout(90_000);
    await entrerBicala(page, /Plateau/);
    await sansDebordement(page);

    // Les rubriques éditables ont leur propre action ; les rubriques pas encore couvertes gardent
    // honnêtement le lien Contact. Vérifier la matrice uniquement là où le bouton Modifier existe.
    const rubriquesEditables = page
      .locator('section[data-rubrique]')
      .filter({ has: page.getByRole('button', { name: /^Modifier/ }) });
    await expect(
      rubriquesEditables.getByRole('link', { name: /Demander un changement à NTanova/ }),
    ).toHaveCount(0);

    // 1. Ouvrir Frais, ajouter une ligne avec cantine, cocher l'accord daté
    await page.locator('[data-action="ouvrir-frais"]').click();
    await expect(page.locator('#rubrique-frais')).toBeVisible();
    await page.getByLabel('Classe ou groupe (facultatif)').fill('CP1 à CM2');
    await page.getByLabel('Montant (FCFA)').fill('15000');
    await page.getByLabel('Inscription (FCFA, facultatif)', { exact: true }).fill('10000');
    await page.getByLabel('Cantine (FCFA, facultatif)').fill('25000');
    await page.getByRole('button', { name: 'Ajouter cette ligne de frais' }).click();
    await expect(page.getByText(/15\s?000 FCFA par mois/).first()).toBeVisible();
    await page.locator('[data-champ="frais-accord-date"]').check();
    await page.getByRole('button', { name: 'Garder ce changement pour l’envoi' }).click();

    // 2. Ouvrir Nouvelles, ajouter une nouvelle
    await page.locator('[data-action="ouvrir-nouvelles"]').click();
    await expect(page.locator('#rubrique-nouvelles')).toBeVisible();
    await page.getByLabel('Titre (80 caractères max)').fill('Portes ouvertes samedi');
    await page
      .getByLabel('Texte (400 caractères max)')
      .fill('Visite des salles et rencontre avec les enseignants de 9h à 13h.');
    await page.getByRole('button', { name: 'Ajouter cette nouvelle' }).click();
    await expect(page.getByText(/Portes ouvertes samedi/)).toBeVisible();
    await page.getByRole('button', { name: 'Garder ce changement pour l’envoi' }).click();

    // 3. Vérifier et envoyer le lot (2 changements)
    await page.locator('[data-action="ouvrir-recapitulatif"]').click();
    await expect(page.locator('[data-recap-item="frais"]')).toBeVisible();
    await expect(page.locator('[data-recap-item="nouvelles"]')).toBeVisible();
    await sansDebordement(page);
    await page.locator('[data-champ="recap-confirmation"]').check();
    await page.locator('[data-action="confirmer-envoi-lot"]').click();
    await expect(page.getByText(/2 changements envoyés à NTanova/)).toBeVisible();

    // 4. Relecture côté NTanova dans Corrections
    const admin = await context.newPage();
    await admin.goto('/admin/?scenario=admin#corrections');
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    await expect(admin.locator('[data-diff="frais"]').first()).toContainText('15');
    await expect(admin.locator('[data-diff="nouvelles"]').first()).toContainText(
      'Portes ouvertes samedi',
    );
    await admin
      .locator('[data-rubrique="frais"]')
      .first()
      .getByRole('button', { name: 'Accepter' })
      .click();
    await admin
      .locator('[data-rubrique="nouvelles"]')
      .first()
      .getByRole('button', { name: 'Accepter' })
      .click();
    await admin.close();
  });
});
