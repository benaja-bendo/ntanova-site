import { expect, test, type Page } from '@playwright/test';
import { readFileSync } from 'node:fs';

// Une question de NTanova attend la réponse de l'école sur le site Centre des Manguiers : Théo y a proposé des horaires,
// Ada a demandé une précision, par le circuit existant, à la restauration de la copie jetable
// (outils/recette/question-horaires-laravel.sql, mode `essai-parcours`). Paul, au mandat d'établissement, répond au nom
// de l'école sans pouvoir retirer la proposition de son collègue. Le parcours ne dépend pas de celui des invitations.
const { comptes } = JSON.parse(
  readFileSync('/tmp/ntanova-laravel-autonome/recette.json', 'utf8'),
) as {
  comptes: { cle: string; courriel: string; motDePasse: string }[];
};
const paul = comptes.find((c) => c.cle === 'paul')!;
const MANGUIERS = '[Exemple] Lycée les Manguiers';
const QUESTION =
  'Les cours du soir finissent-ils après 20 h ? Précisez pour les classes <terminale> & BTS.';
const REPONSE = 'Oui, jusqu’à 20 h 30 en terminale et en BTS.\nLe samedi matin aussi.';
// La fiche publique du Centre dans le jeu fictif : ses horaires servis ne bougent pas avant la relecture de NTanova.
const FICHE_CENTRE = '/api/v1/ecoles/110631';

const sansDebordement = async (page: Page) =>
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(360);

const connecter = async (page: Page) => {
  await page.goto('/connexion');
  await page.getByLabel('Adresse e-mail').fill(paul.courriel);
  await page.getByLabel('Mot de passe').fill(paul.motDePasse);
  await page.getByRole('button', { name: 'Se connecter' }).click();
  await expect(page.getByRole('heading', { name: 'Mon compte' })).toBeVisible();
};

test('lit la question de NTanova, y répond au nom de l’école et retrouve l’échange après reconnexion, à 360 px sans JavaScript', async ({
  page,
  request,
}, info) => {
  const horairesPublics = async () => {
    const reponse = await request.get(FICHE_CENTRE);
    expect(reponse.status()).toBe(200);
    return ((await reponse.json()) as { data: { horaires: unknown } }).data.horaires;
  };
  const publicsAvant = await horairesPublics();

  await connecter(page);
  await page.goto('/compte/acces');
  await page.getByRole('link', { name: 'Proposer un changement d’horaires' }).click();
  await page.getByRole('link', { name: `${MANGUIERS} · Centre` }).click();
  await expect(page.getByRole('heading', { name: 'Horaires du site' })).toBeVisible();

  // Trois blocs distincts : les horaires en vigueur, le changement proposé, les échanges.
  const enVigueur = page.getByRole('region', { name: 'En vigueur sur la fiche' });
  const proposition = page.getByRole('region', {
    name: 'Proposition envoyée par votre établissement',
  });
  const echanges = page.getByRole('region', { name: 'Échanges avec NTanova' });
  await expect(enVigueur).toContainText('Non renseignés');
  await expect(proposition).toContainText('Le matin, Le soir');
  await expect(proposition).toContainText('À reprendre · NTanova a une question');
  await expect(echanges.getByRole('listitem')).toHaveCount(1);
  await expect(echanges.getByRole('listitem')).toContainText('NTanova ·');
  // La question entière, balises comprises, lue comme du texte.
  await expect(echanges.getByRole('listitem')).toContainText(QUESTION);
  await expect(page.locator('terminale')).toHaveCount(0);
  // Le collègue répond, il ne retire pas.
  await expect(page.getByRole('link', { name: 'Retirer ma proposition' })).toHaveCount(0);
  await expect(page.getByText('seule la personne qui l’a envoyée peut la retirer')).toBeVisible();
  await sansDebordement(page);
  await page.screenshot({ path: info.outputPath('1-question-de-ntanova.png'), fullPage: true });

  // Trop court : refusé par Laravel, le texte revient dans son champ avec l'erreur, rien ne part.
  const champ = page.getByLabel('Votre réponse à NTanova');
  await champ.fill('ok');
  await page.getByRole('button', { name: 'Répondre à NTanova' }).click();
  await expect(page.getByRole('alert')).toHaveText(
    'Écrivez votre réponse : de 3 à 1 000 caractères.',
  );
  await expect(champ).toHaveValue('ok');
  await expect(proposition).toContainText('À reprendre · NTanova a une question');
  await sansDebordement(page);
  await page.screenshot({ path: info.outputPath('2-reponse-trop-courte.png'), fullPage: true });

  await champ.fill(REPONSE);
  await page.getByRole('button', { name: 'Répondre à NTanova' }).click();
  await expect(page.getByRole('status')).toContainText('Réponse envoyée à NTanova');
  const verifierLEchange = async () => {
    await expect(proposition).toContainText('Chez NTanova · rien à faire');
    await expect(proposition).toContainText(
      'Votre réponse est partie. NTanova relit la proposition.',
    );
    await expect(proposition).toContainText('Le matin, Le soir');
    await expect(echanges.getByRole('listitem')).toHaveCount(2);
    await expect(echanges.getByRole('listitem').nth(0)).toContainText(QUESTION);
    await expect(echanges.getByRole('listitem').nth(1)).toContainText('Votre école ·');
    await expect(echanges.getByRole('listitem').nth(1)).toContainText(
      'Oui, jusqu’à 20 h 30 en terminale et en BTS.',
    );
    await expect(echanges.getByRole('listitem').nth(1)).toContainText('Le samedi matin aussi.');
    await expect(page.getByLabel('Votre réponse à NTanova')).toHaveCount(0);
    await expect(enVigueur).toContainText('Non renseignés');
  };
  await verifierLEchange();
  await sansDebordement(page);
  await page.screenshot({ path: info.outputPath('3-reponse-envoyee.png'), fullPage: true });

  // Actualiser, puis se reconnecter : l'échange et l'état sont relus dans la base ; la fiche publique n'a pas bougé.
  await page.reload();
  await expect(page.getByRole('status')).toHaveCount(0);
  await verifierLEchange();
  const adresse = page.url();
  await page.getByRole('button', { name: 'Se déconnecter' }).click();
  await connecter(page);
  await page.goto(adresse);
  await verifierLEchange();
  expect(await horairesPublics()).toEqual(publicsAvant);
  await sansDebordement(page);
  await page.screenshot({ path: info.outputPath('4-apres-reconnexion.png'), fullPage: true });
});
