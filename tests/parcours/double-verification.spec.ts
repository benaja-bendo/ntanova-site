import { expect, test, type Page } from '@playwright/test';
import { ouvrirEcranAdmin, seConnecter } from './aides';

// La double vérification de l'administration (lot 0, volet 3, ticket 248), sur le faux serveur : les écrans mènent un
// administrateur jusqu'au second facteur. Ce faux ne prouve pas les droits : la base les prouve
// (`supabase/tests/lot_0_mfa.supabase.test.sql`) et la vraie API aussi (`outils/recette/exercice-mfa.mjs`).
const CODE = '123456';

async function poser(page: Page, etat: object) {
  await page.goto('/admin/');
  await page.evaluate((e) => localStorage.setItem('ntanova-faux-double', JSON.stringify(e)), etat);
}
const titre = (page: Page, nom: string) => page.getByRole('heading', { name: nom, level: 1 });

test.describe('double vérification de l’administration', () => {
  test('pas encore exigée : l’administration s’ouvre, propose un appareil puis un appareil de secours', async ({
    page,
  }) => {
    await seConnecter(page, '/admin/');
    await expect(page.getByText('Ta session n’a pas de second facteur')).toBeVisible();
    await ouvrirEcranAdmin(page, 'Connexion');
    await expect(
      page.getByText('La base n’exige pas encore la double vérification.'),
    ).toBeVisible();

    await page.getByRole('button', { name: 'Ajouter un appareil' }).click();
    await expect(page.getByLabel('Nom de l’appareil')).toHaveValue('Téléphone');
    await page.getByRole('button', { name: 'Afficher le code QR' }).click();
    await expect(
      page.getByRole('img', { name: 'Code QR de la double vérification' }),
    ).toBeVisible();
    await page.getByLabel('Code à six chiffres').fill('000000');
    await page.getByRole('button', { name: 'Confirmer' }).click();
    await expect(page.getByText('Ce code ne va pas.')).toBeVisible();
    await page.getByLabel('Code à six chiffres').fill(CODE);
    await page.getByRole('button', { name: 'Confirmer' }).click();
    await expect(page.getByRole('listitem').filter({ hasText: 'Téléphone' })).toBeVisible();

    // Le secours, maintenant que la session est en aal2.
    await page.getByRole('button', { name: 'Ajouter un appareil de secours' }).click();
    await expect(page.getByLabel('Nom de l’appareil')).toHaveValue('Secours');
    await page.getByRole('button', { name: 'Afficher le code QR' }).click();
    await page.getByLabel('Code à six chiffres').fill(CODE);
    await page.getByRole('button', { name: 'Confirmer' }).click();
    await expect(page.getByRole('listitem').filter({ hasText: 'Secours' })).toBeVisible();
  });

  test('exigée, sans appareil : l’enrôlement d’abord, rien de l’administration avant', async ({
    page,
  }) => {
    await poser(page, { exige: true });
    await seConnecter(page, '/admin/#valider');
    await expect(titre(page, 'Double vérification')).toBeVisible();
    await expect(page.getByRole('heading', { name: 'À valider' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Plus tard' })).toHaveCount(0);
    await page.getByRole('button', { name: 'Afficher le code QR' }).click();
    await page.getByLabel('Code à six chiffres').fill(CODE);
    await page.getByRole('button', { name: 'Confirmer' }).click();
    await expect(titre(page, 'À valider')).toBeVisible();
  });

  test('exigée, deux appareils : on choisit l’appareil de secours et son code ouvre l’administration', async ({
    page,
  }) => {
    await poser(page, {
      exige: true,
      facteurs: [
        { id: 'f1', nom: 'Téléphone', verifie: true },
        { id: 'f2', nom: 'Secours', verifie: true },
      ],
    });
    await seConnecter(page, '/admin/');
    await expect(titre(page, 'Double vérification')).toBeVisible();
    await expect(page.getByRole('button', { name: /Continuer sans vérifier/ })).toHaveCount(0);
    await page.getByRole('radio', { name: 'Secours' }).check();
    await page.getByLabel('Code à six chiffres').fill('12345');
    await page.getByRole('button', { name: 'Vérifier' }).click();
    await expect(page.getByText('Six chiffres.')).toBeVisible();
    await page.getByLabel('Code à six chiffres').fill(CODE);
    await page.getByRole('button', { name: 'Vérifier' }).click();
    await expect(titre(page, 'Aujourd’hui')).toBeVisible();
    await expect(page.getByText('Ta session n’a pas de second facteur')).toHaveCount(0);
  });

  test('un compte qui n’est pas administrateur ne voit aucun écran de second facteur', async ({
    page,
  }) => {
    await poser(page, { exige: true });
    await page.evaluate(() =>
      localStorage.setItem('ntanova-faux-serveur', JSON.stringify({ admin: false })),
    );
    await seConnecter(page, '/admin/');
    await expect(page.getByRole('heading', { name: 'Accès refusé' })).toBeVisible();
    await expect(page.getByLabel('Code à six chiffres')).toHaveCount(0);
  });
});
