import { expect, test, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';

// Nina (compte fictif sans mandat) a deux invitations en attente, créées à la restauration de la copie jetable par le
// circuit existant (outils/recette/invitations-laravel.sql). Le parcours les décide pour de bon : la copie disparaît après.
const { comptes } = JSON.parse(
  readFileSync('/tmp/ntanova-laravel-autonome/recette.json', 'utf8'),
) as {
  comptes: { cle: string; courriel: string; motDePasse: string }[];
};
const nina = comptes.find((c) => c.cle === 'nina')!;
const PALMIERS = '[Exemple] École des Palmiers';
const MANGUIERS = '[Exemple] Lycée les Manguiers';

const sansDebordement = async (page: Page) =>
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(360);

test('accepte une invitation, en refuse une autre, à 360 px sans JavaScript', async ({
  page,
}, info) => {
  await page.goto('/connexion');
  await page.getByLabel('Adresse e-mail').fill(nina.courriel);
  await page.getByLabel('Mot de passe').fill(nina.motDePasse);
  await page.getByRole('button', { name: 'Se connecter' }).click();
  await expect(page.getByRole('heading', { name: 'Mon compte' })).toBeVisible();

  await page.getByRole('link', { name: 'Invitations d’école reçues' }).click();
  const carte = (ecole: string) =>
    page.getByRole('listitem').filter({ has: page.getByRole('heading', { name: ecole }) });
  await expect(carte(PALMIERS)).toContainText('Tient la page');
  await expect(carte(PALMIERS)).toContainText('Numéro public du site');
  await expect(carte(MANGUIERS)).toContainText('Tout l’établissement');
  await expect(carte(MANGUIERS)).toContainText('Responsable');
  await sansDebordement(page);
  await page.screenshot({ path: info.outputPath('1-deux-invitations.png'), fullPage: true });

  await carte(PALMIERS).getByRole('button', { name: 'Accepter' }).click();
  await expect(page.getByRole('heading', { name: 'Mes accès' })).toBeVisible();
  await expect(page.getByRole('status')).toContainText('Invitation acceptée');
  await expect(page.locator('.espace-liste')).toHaveText(
    `${PALMIERS} · exemple-ecole-des-palmiers : Tient la page, avec le numéro public du site`,
    { useInnerText: true },
  );
  await sansDebordement(page);
  await page.screenshot({ path: info.outputPath('2-mandat-dans-mes-acces.png'), fullPage: true });

  await page.getByRole('link', { name: 'Retour à mon compte' }).click();
  await page.getByRole('link', { name: 'Invitations d’école reçues' }).click();
  await expect(carte(PALMIERS)).toHaveCount(0);
  await carte(MANGUIERS).getByText('Refuser', { exact: true }).click();
  await carte(MANGUIERS).getByRole('button', { name: 'Oui, refuser' }).click();
  await expect(page.getByRole('status')).toContainText('Invitation refusée');
  await expect(page.getByText('Aucune invitation en attente.')).toBeVisible();
  await expect(page.getByRole('heading', { name: MANGUIERS })).toHaveCount(0);
  await sansDebordement(page);
  await page.screenshot({ path: info.outputPath('3-refus.png'), fullPage: true });

  await page.goto('/compte/acces');
  await expect(page.locator('.espace-liste li')).toHaveCount(1);
  await expect(page.getByText(MANGUIERS)).toHaveCount(0);
});
