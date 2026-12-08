// L'entrée de l'espace école (SaaS, étape 8, 02/12/2026), sur le faux serveur et des écoles fictives : le lien HTML de « Pour les
// écoles » (construction ouverte, celle des parcours ; la position fermée est prouvée par `pnpm test:constructions`), les trois
// chemins de `/mon-ecole/` (invitation, reconnexion, demande d'accès), et l'aide qui passe par Contact, dont les canaux configurés
// restent là sans script, formulaire fermé ou envois refusés (fondateur, 02/12). Aucun jeton, courriel ni nom dans une adresse.
import { expect, test, type Page } from '@playwright/test';
import { JETONS_EXEMPLE } from '../../src/infra/faux/espace-ecole';
import { accueilDe, ouvrirMesAcces, seDeconnecter } from './aides';

const NUMERO = process.env.PUBLIC_WHATSAPP ?? '242000000000';
const AIDE = '/contact/?sujet=ecole&depuis=direct';

const compteGoogle = (page: Page, email: string) =>
  page.evaluate((e) => localStorage.setItem('ntanova-faux-ecole-compte', e), email);
const continuer = (page: Page) =>
  page.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();

/** Le lien montre l'établissement, le site et le rôle ; la personne accepte (retours d'essai, session 3). */
const confirmer = (page: Page) =>
  page
    .getByRole('region', { name: 'Votre invitation' })
    .getByRole('button', { name: 'Accepter', exact: true })
    .click();
const chemin = (page: Page, nom: string) => page.getByRole('region', { name: nom });
const canaux = (page: Page) => page.locator('[data-canaux]');

/** Ce que la personne voit d'un WhatsApp configuré : le numéro de la construction, rien d'autre de personnel. */
async function attendreWhatsApp(page: Page) {
  const wa = canaux(page).getByRole('link', { name: 'Écrire sur WhatsApp' });
  await expect(wa).toBeVisible();
  expect(await wa.getAttribute('href')).toMatch(new RegExp(`^https://wa\\.me/${NUMERO}(\\?|$)`));
}

test('« Pour les écoles » mène à l’espace école par un lien HTML, sans script', async ({
  browser,
  baseURL,
}) => {
  const contexte = await browser.newContext({ javaScriptEnabled: false, baseURL: baseURL ?? '' });
  const page = await contexte.newPage();
  await page.goto('/pour-les-ecoles/');
  const lien = page.getByRole('link', { name: 'Accéder à mon espace école' });
  await expect(lien).toBeVisible();
  await expect(lien).toHaveAttribute('href', '/mon-ecole/');
  // Sans script, l'espace école le dit et mène à Contact, qui propose WhatsApp.
  await lien.click();
  await expect(page.getByText(/L’espace écoles demande JavaScript/)).toBeVisible();
  await page.getByRole('link', { name: 'Écrire à NTanova' }).click();
  await expect(page).toHaveURL(AIDE);
  await attendreWhatsApp(page);
  await expect(page.locator('[data-sans-script]')).toBeVisible();
  await contexte.close();
});

test('les trois chemins : l’invitation s’explique, la connexion se montre à la demande, la demande d’accès mène à Contact', async ({
  page,
}) => {
  await page.goto('/pour-les-ecoles/');
  await page.getByRole('link', { name: 'Accéder à mon espace école' }).click();
  await expect(page).toHaveURL('/mon-ecole/');
  await expect(page.getByRole('heading', { name: 'Accès des écoles' })).toBeVisible();
  await expect(chemin(page, 'J’ai reçu une invitation')).toContainText('Rouvrez le lien reçu');
  // La connexion n'est pas le premier geste proposé à qui n'a pas d'accès.
  await expect(page.getByRole('button', { name: 'Continuer avec mon compte Google' })).toHaveCount(
    0,
  );

  const demander = chemin(page, 'Demander un accès').getByRole('link', {
    name: 'Demander un accès',
  });
  await expect(demander).toHaveAttribute('href', AIDE);
  await expect(demander).not.toHaveAttribute('target', /.+/);
  await demander.click();
  await expect(page).toHaveURL(AIDE);
  await expect(page.getByLabel('Sujet')).toHaveValue('ecole');
  await attendreWhatsApp(page);
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(360);
});

test('une personne déjà mandatée se reconnecte par « J’ai déjà un accès », puis se déconnecte', async ({
  page,
}) => {
  await page.goto('/mon-ecole/');
  await compteGoogle(page, 'directrice@exemple.test');
  await page.goto(`/mon-ecole/#invitation=${JETONS_EXEMPLE.palmiers}`);
  // Une invitation reçue ouvre directement son parcours : ni les trois chemins, ni un bouton à révéler.
  await expect(page.getByRole('heading', { name: 'Votre invitation' })).toBeVisible();
  await expect(chemin(page, 'J’ai déjà un accès')).toHaveCount(0);
  await continuer(page);
  await confirmer(page);
  await expect(page.getByText('Invitation acceptée')).toBeVisible();

  // Dans le même onglet, actualiser (F5) garde le compte connecté et son école (lot E : l'Accueil du site).
  await page.reload();
  await expect(accueilDe(page, '[Exemple] École les Palmiers')).toBeVisible();
  await expect(page.getByText('Invitation acceptée')).toHaveCount(0);

  // Plus tard, dans un nouvel onglet sur le même téléphone : la session unique est déjà ouverte, sans reconnexion.
  const nouvelOnglet = await page.context().newPage();
  await nouvelOnglet.goto('/mon-ecole/');
  await expect(accueilDe(nouvelOnglet, '[Exemple] École les Palmiers')).toBeVisible();
  await expect(nouvelOnglet.getByText('Invitation acceptée')).toHaveCount(0);
  await nouvelOnglet.close();

  // L'aide, connecté (dans « Accès et options ») : Contact dans un nouvel onglet, pour ne pas quitter la page en cours.
  await ouvrirMesAcces(page);
  const ecrire = page.getByRole('link', { name: /Écrire à NTanova/ });
  await expect(ecrire).toHaveAttribute('href', AIDE);
  const [onglet] = await Promise.all([page.context().waitForEvent('page'), ecrire.click()]);
  await onglet.waitForLoadState();
  expect(new URL(onglet.url()).pathname + new URL(onglet.url()).search).toBe(AIDE);
  await attendreWhatsApp(onglet);
  await onglet.close();
  await expect(page.getByRole('article', { name: /École les Palmiers/ })).toBeVisible();

  // Se déconnecter : la connexion revient d'emblée, sans rien de l'école ; puis une visite fraîche passe par « Me connecter ».
  await seDeconnecter(page);
  await expect(page.getByText('Vous êtes déconnecté sur cet appareil.')).toBeVisible();
  await expect(
    page.getByRole('button', { name: 'Continuer avec mon compte Google' }),
  ).toBeVisible();
  await expect(page.getByRole('article')).toHaveCount(0);
  await expect(page.getByText('directrice@exemple.test')).toHaveCount(0);

  await page.goto('/mon-ecole/');
  await expect(page.getByRole('heading', { name: 'Accès des écoles' })).toBeVisible();
  await page.getByRole('button', { name: 'Me connecter' }).click();
  await expect(
    page.getByRole('button', { name: 'Continuer avec mon compte Google' }),
  ).toBeFocused();
  await continuer(page);
  await expect(accueilDe(page, '[Exemple] École les Palmiers')).toBeVisible();
});

test('un compte sans accès : « Demander un accès » mène à Contact puis à WhatsApp, sans le courriel dans l’adresse', async ({
  page,
}) => {
  const adresses: string[] = [];
  page.on('request', (r) => adresses.push(r.url()));
  await page.goto('/mon-ecole/');
  await compteGoogle(page, 'sans-acces@exemple.test');
  await page.getByRole('button', { name: 'Me connecter' }).click();
  await continuer(page);
  await expect(page.getByText(/Aucun accès d’école pour ce compte/)).toBeVisible();
  const demander = page.getByRole('link', { name: /Demander un accès/ });
  await expect(demander).toHaveAttribute('href', AIDE);
  const [onglet] = await Promise.all([page.context().waitForEvent('page'), demander.click()]);
  onglet.on('request', (r) => adresses.push(r.url()));
  await onglet.waitForLoadState();
  await expect(onglet.getByLabel('Sujet')).toHaveValue('ecole');
  await attendreWhatsApp(onglet);
  expect(adresses.filter((a) => a.includes('sans-acces') || a.includes('exemple.test'))).toEqual(
    [],
  );
});

test('invitation incomplète, inconnue : le refus se dit et propose Contact, sans le jeton', async ({
  page,
}) => {
  await page.goto(`/mon-ecole/#invitation=${JETONS_EXEMPLE.palmiers.slice(0, 40)}`);
  await expect(page.getByText(/Ce lien d’invitation est incomplet/)).toBeVisible();
  // Les trois chemins restent : rouvrir le lien, se connecter, demander.
  await expect(chemin(page, 'Demander un accès').getByRole('link')).toHaveAttribute('href', AIDE);

  await compteGoogle(page, 'directrice@exemple.test');
  await page.goto(`/mon-ecole/#invitation=${'f'.repeat(64)}`);
  await continuer(page);
  await expect(page.getByText(/Cette invitation n’existe pas pour ce compte/)).toBeVisible();
  const nouveau = page.getByRole('link', { name: /Demander un nouveau lien à NTanova/ });
  await expect(nouveau).toHaveAttribute('href', AIDE);
  for (const lien of await page
    .locator('a[href]')
    .evaluateAll((l) => l.map((a) => a.getAttribute('href') ?? ''))) {
    expect(lien).not.toContain('f'.repeat(16));
    expect(lien).not.toContain('exemple.test');
  }
});

test.describe('Contact garde ses canaux', () => {
  test('sans script : le formulaire ne paraît pas, WhatsApp et l’explication si', async ({
    browser,
    baseURL,
  }) => {
    const contexte = await browser.newContext({
      javaScriptEnabled: false,
      baseURL: baseURL ?? '',
    });
    const page = await contexte.newPage();
    await page.goto(AIDE);
    await expect(page.locator('form[data-form]')).toBeHidden();
    await attendreWhatsApp(page);
    await contexte.close();
  });

  test('sur téléphone, un raccourci du haut de page mène aux canaux, sous le formulaire', async ({
    page,
  }) => {
    await page.goto(AIDE);
    await expect(page.locator('[data-formulaire]')).toHaveAttribute('data-etat', 'pret');
    const wa = canaux(page).getByRole('link', { name: 'Écrire sur WhatsApp' });
    await expect(wa).not.toBeInViewport();
    const raccourci = page.getByRole('link', { name: 'Écrire plutôt sur WhatsApp' });
    await expect(raccourci).toBeInViewport();
    await raccourci.click();
    await expect(wa).toBeInViewport();
    await expect(page).toHaveURL(`${AIDE}#t-canaux`);
  });

  test('envois fermés : WhatsApp se voit avant d’écrire, et encore après le refus', async ({
    page,
  }) => {
    await page.goto(AIDE);
    await page.evaluate(() => localStorage.setItem('ntanova-faux-envois', 'fermes'));
    await page.reload();
    await expect(page.locator('[data-formulaire]')).toHaveAttribute('data-etat', 'pret');
    await attendreWhatsApp(page);
    await page.getByLabel('Votre message').fill('Bonjour, je souhaite un accès pour mon école.');
    await expect(page.locator('[data-refus]').getByRole('heading')).toHaveText(
      'Ce formulaire ne reçoit pas encore d’envois.',
    );
    await attendreWhatsApp(page);
    // Une seule fois, à côté du formulaire : pas de second « Vous préférez WhatsApp ? » dessous.
    await expect(page.getByText('Vous préférez WhatsApp')).toHaveCount(0);
  });
});

test('invitation ouverte sans compte : l’aide part dans un nouvel onglet, l’invitation reste prête à la connexion', async ({
  page,
}) => {
  const adresses: string[] = [];
  page.context().on('request', (r) => adresses.push(r.url()));
  await page.goto('/mon-ecole/');
  await compteGoogle(page, 'directrice@exemple.test');
  await page.goto(`/mon-ecole/#invitation=${JETONS_EXEMPLE.palmiers}`);
  await expect(page.getByRole('heading', { name: 'Votre invitation' })).toBeVisible();

  const aide = page.getByRole('link', { name: /Écrire à NTanova/ });
  await expect(aide).toHaveAttribute('href', AIDE);
  await expect(aide).toHaveAttribute('target', '_blank');
  const [onglet] = await Promise.all([page.context().waitForEvent('page'), aide.click()]);
  await onglet.waitForLoadState();
  expect(new URL(onglet.url()).pathname + new URL(onglet.url()).search).toBe(AIDE);
  expect(onglet.url()).not.toContain(JETONS_EXEMPLE.palmiers);
  await attendreWhatsApp(onglet);
  await onglet.close();

  // L'onglet d'origine n'a pas bougé : l'invitation, en mémoire, s'accepte à la connexion.
  await expect(page).toHaveURL('/mon-ecole/');
  await expect(page.getByRole('heading', { name: 'Votre invitation' })).toBeVisible();
  await continuer(page);
  await confirmer(page);
  await expect(page.getByText('Invitation acceptée')).toBeVisible();
  expect(adresses.filter((a) => a.includes(JETONS_EXEMPLE.palmiers))).toEqual([]);
});

test.describe('un seul lien d’aide par état', () => {
  /** Les liens visibles de l'écran qui mènent à Contact. */
  const aides = (page: Page) => page.locator(`main a[href="${AIDE}"]`);

  test('connecté sans accès : « Demander un accès » seul', async ({ page }) => {
    await page.goto('/mon-ecole/');
    await compteGoogle(page, 'sans-acces@exemple.test');
    await page.getByRole('button', { name: 'Me connecter' }).click();
    await continuer(page);
    await expect(page.getByText(/Aucun accès d’école pour ce compte/)).toBeVisible();
    await expect(aides(page)).toHaveCount(1);
    await expect(aides(page)).toHaveText(/Demander un accès/);
  });

  test('invitation refusée, compte sans accès : « Demander un nouveau lien » seul', async ({
    page,
  }) => {
    await page.goto('/mon-ecole/');
    await compteGoogle(page, 'sans-acces@exemple.test');
    await page.goto(`/mon-ecole/#invitation=${'f'.repeat(64)}`);
    await continuer(page);
    await expect(page.getByText(/Cette invitation n’existe pas pour ce compte/)).toBeVisible();
    await expect(page.getByText(/Aucun accès d’école pour ce compte/)).toBeVisible();
    await expect(aides(page)).toHaveCount(1);
    await expect(aides(page)).toHaveText(/Demander un nouveau lien à NTanova/);
  });

  test('avec des accès : « Écrire à NTanova » en bas, seul', async ({ page }) => {
    await page.goto('/mon-ecole/');
    await compteGoogle(page, 'directrice@exemple.test');
    await page.goto(`/mon-ecole/#invitation=${JETONS_EXEMPLE.palmiers}`);
    await continuer(page);
    await confirmer(page);
    // Lot E : « Écrire à NTanova » est dans « Accès et options », seul ; le contenu de l'Accueil n'en porte pas (ticket
    // 291 : l'aide discrète vit dans le cadre, hors du contenu). Un accès limité au site y ajoute un second chemin vers
    // Contact, distinct : demander l'accès à tout l'établissement.
    await expect(accueilDe(page, '[Exemple] École les Palmiers')).toBeVisible();
    await expect(aides(page)).toHaveCount(0);
    await ouvrirMesAcces(page);
    await expect(page.getByRole('article', { name: /École les Palmiers/ })).toBeVisible();
    await expect(aides(page)).toHaveText([
      /^Demander l’accès à tout l’établissement/,
      /^Écrire à NTanova/,
    ]);
  });
});
