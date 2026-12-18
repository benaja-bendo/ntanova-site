import { expect, test, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';

// Nina (compte fictif sans mandat) a deux invitations en attente, créées à la restauration de la copie jetable par le
// circuit existant (outils/recette/jeu-fictif-laravel.sql). Le parcours les décide, puis propose les horaires du site
// accepté, pour de bon : la copie disparaît après.
const { comptes } = JSON.parse(
  readFileSync('/tmp/ntanova-laravel-autonome/recette.json', 'utf8'),
) as {
  comptes: { cle: string; courriel: string; motDePasse: string }[];
};
const nina = comptes.find((c) => c.cle === 'nina')!;
const PALMIERS = '[Exemple] École des Palmiers';
const MANGUIERS = '[Exemple] Lycée les Manguiers';
// La fiche publique des Palmiers dans le jeu fictif : ses horaires servis ne bougent pas avant la relecture de NTanova.
const FICHE_PALMIERS = '/api/v1/ecoles/735188';

const sansDebordement = async (page: Page) =>
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(360);

test('accepte une invitation, propose, retire puis repropose les horaires du site, refuse l’autre invitation, à 360 px sans JavaScript', async ({
  page,
  request,
}, info) => {
  const horairesPublics = async () => {
    const reponse = await request.get(FICHE_PALMIERS);
    expect(reponse.status()).toBe(200);
    return ((await reponse.json()) as { data: { horaires: unknown } }).data.horaires;
  };
  const publicsAvant = await horairesPublics();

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

  // Depuis Mes accès : le site du mandat, ses horaires en vigueur (vides), puis une proposition réelle.
  await page.getByRole('link', { name: 'Proposer un changement d’horaires' }).click();
  await expect(page.getByRole('heading', { name: 'Horaires de vos sites' })).toBeVisible();
  await expect(page.locator('.espace-sites li')).toHaveCount(1);
  await page.getByRole('link', { name: `${PALMIERS} · exemple-ecole-des-palmiers` }).click();
  const enVigueur = page.getByRole('region', { name: 'En vigueur sur la fiche' });
  await expect(enVigueur).toContainText('Non renseignés');
  await page.getByLabel('Le matin').check();
  await page.getByLabel('Le soir').check();
  await sansDebordement(page);
  await page.screenshot({ path: info.outputPath('3-horaires-a-proposer.png'), fullPage: true });
  await page.getByRole('button', { name: 'Envoyer à NTanova' }).click();

  const proposition = page.getByRole('region', { name: 'Votre proposition envoyée' });
  await expect(page.getByRole('status')).toContainText('Proposition envoyée à NTanova');
  await expect(proposition).toContainText('Le matin, Le soir');
  await expect(proposition).toContainText('Chez NTanova · rien à faire');
  await expect(enVigueur).toContainText('Non renseignés');
  await expect(page.getByRole('button', { name: 'Envoyer à NTanova' })).toHaveCount(0);
  await sansDebordement(page);
  await page.screenshot({ path: info.outputPath('4-proposition-envoyee.png'), fullPage: true });

  // Actualiser, puis se reconnecter : la proposition ouverte est relue dans la base ; la fiche publique n'a pas bougé.
  await page.reload();
  await expect(proposition).toContainText('Le matin, Le soir');
  await expect(page.getByRole('status')).toHaveCount(0);
  const adresse = page.url();
  await page.getByRole('button', { name: 'Se déconnecter' }).click();
  await page.goto('/connexion');
  await page.getByLabel('Adresse e-mail').fill(nina.courriel);
  await page.getByLabel('Mot de passe').fill(nina.motDePasse);
  await page.getByRole('button', { name: 'Se connecter' }).click();
  await page.goto(adresse);
  await expect(proposition).toContainText('Le matin, Le soir');
  await expect(enVigueur).toContainText('Non renseignés');
  expect(await horairesPublics()).toEqual(publicsAvant);

  // Retirer : une confirmation qu'on peut annuler sans effet, puis le retrait pour de bon et un nouvel envoi.
  await page.getByRole('link', { name: 'Retirer ma proposition' }).click();
  await expect(page.getByRole('heading', { name: 'Retirer ma proposition ?' })).toBeVisible();
  const concernee = page.getByRole('region', { name: 'La proposition concernée' });
  await expect(concernee).toContainText('Non renseignés');
  await expect(concernee).toContainText('Le matin, Le soir');
  await sansDebordement(page);
  await page.screenshot({ path: info.outputPath('5-confirmer-le-retrait.png'), fullPage: true });
  await page.getByRole('link', { name: 'Garder ma proposition' }).click();
  await expect(proposition).toContainText('Le matin, Le soir');
  await page.getByRole('link', { name: 'Retirer ma proposition' }).click();
  await page.getByRole('button', { name: 'Oui, retirer' }).click();
  await expect(page.getByRole('status')).toContainText('Proposition retirée');
  const precedentes = page.getByRole('region', { name: 'Propositions précédentes' });
  await expect(precedentes).toContainText('Le matin, Le soir · Retirée');
  await expect(proposition).toHaveCount(0);
  await expect(enVigueur).toContainText('Non renseignés');
  await sansDebordement(page);
  await page.screenshot({ path: info.outputPath('6-proposition-retiree.png'), fullPage: true });

  await page.reload();
  await expect(precedentes).toContainText('Le matin, Le soir · Retirée');
  await page.getByLabel('Toute la journée').check();
  await page.getByRole('button', { name: 'Envoyer à NTanova' }).click();
  await expect(page.getByRole('status')).toContainText('Proposition envoyée à NTanova');
  await expect(proposition).toContainText('Toute la journée');
  await expect(precedentes).toContainText('Le matin, Le soir · Retirée');
  await expect(enVigueur).toContainText('Non renseignés');
  expect(await horairesPublics()).toEqual(publicsAvant);
  await sansDebordement(page);
  await page.screenshot({ path: info.outputPath('7-nouvelle-proposition.png'), fullPage: true });

  await page.goto('/compte');
  await page.getByRole('link', { name: 'Invitations d’école reçues' }).click();
  await expect(carte(PALMIERS)).toHaveCount(0);
  await carte(MANGUIERS).getByText('Refuser', { exact: true }).click();
  await carte(MANGUIERS).getByRole('button', { name: 'Oui, refuser' }).click();
  await expect(page.getByRole('status')).toContainText('Invitation refusée');
  await expect(page.getByText('Aucune invitation en attente.')).toBeVisible();
  await expect(page.getByRole('heading', { name: MANGUIERS })).toHaveCount(0);
  await sansDebordement(page);
  await page.screenshot({ path: info.outputPath('8-refus.png'), fullPage: true });

  await page.goto('/compte/acces');
  await expect(page.locator('.espace-liste li')).toHaveCount(1);
  await expect(page.getByText(MANGUIERS)).toHaveCount(0);
});
