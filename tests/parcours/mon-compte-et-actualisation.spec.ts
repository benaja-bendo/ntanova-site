// Retours essai, lot 2 : « Mon compte » depuis l'accueil, session conservée à l'actualisation (F5) dans l'onglet
// (compte, école/site, rubrique et données relues), reprise d'une invitation avant acceptation, téléphone partagé
// (déconnexion hors ligne, autre onglet, fermeture/réouverture, passage au compte suivant, brouillons relais intacts),
// mobile et clavier.
import { expect, test, type Page } from '@playwright/test';
import { JETONS_EXEMPLE } from '../../src/infra/faux/espace-ecole';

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

const sansDebordement = async (page: Page) => {
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
    page.viewportSize()!.width,
  );
};

test.describe('Mon compte et actualisation de Mon école', () => {
  test('depuis l’accueil : lien HTML « Mon compte », créer un compte neutre, expliquer comment demander un accès, annuaire libre', async ({
    page,
  }) => {
    await page.goto('/');
    await sansDebordement(page);

    // Lien HTML discret dans l'en-tête, visible sur téléphone dès le premier écran.
    const lienCompte = page.locator('header').getByRole('link', { name: 'Mon compte' });
    await expect(lienCompte).toBeVisible();
    await expect(lienCompte).toBeInViewport();
    await expect(lienCompte).toHaveAttribute('href', '/mon-compte/');

    // L'annuaire reste consultable librement sans compte.
    await page.goto('/ecoles/');
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();

    // Depuis l'accueil vers « Mon compte » → « Créer mon compte ».
    await page.goto('/');
    await lienCompte.click();
    await expect(page).toHaveURL('/mon-compte/');
    await expect(page.getByRole('heading', { name: 'Mon compte', level: 1 })).toBeVisible();
    await sansDebordement(page);

    // Navigation au clavier sur les choix « Me connecter » / « Créer mon compte ».
    const creer = page.getByRole('button', { name: 'Créer mon compte' });
    await creer.focus();
    await page.keyboard.press('Enter');
    await expect(creer).toHaveAttribute('aria-pressed', 'true');
    await expect(
      page.getByText(/Aucun droit d’école ni aucune candidature relais n’est ouvert d’office/),
    ).toBeVisible();

    await compteGoogle(page, 'nouveau@exemple.test');
    await continuer(page);

    // Compte connecté : adresse visible, profil neutre (aucun droit scolaire ni relais), comment demander un accès, déconnexion.
    await expect(page.locator('[data-compte]')).toContainText('nouveau@exemple.test');
    await expect(page.getByText(/Aucun accès d’école n’est ouvert sur ce compte/)).toBeVisible();
    await expect(page.getByRole('link', { name: 'Demander un accès école' })).toHaveAttribute(
      'href',
      '/contact/?sujet=ecole&depuis=direct',
    );
    await expect(
      page.getByText(/Compte standard : aucun accès relais ni d’administration/),
    ).toBeVisible();
    await sansDebordement(page);

    // Retour d'une personne déjà connectée (actualisation de /mon-compte/) : toujours connectée.
    await page.reload();
    await expect(page.locator('[data-compte]')).toContainText('nouveau@exemple.test');
    await expect(page.getByText(/Aucun accès d’école n’est ouvert sur ce compte/)).toBeVisible();

    // Déconnexion claire.
    await page.getByRole('button', { name: 'Se déconnecter', exact: true }).click();
    await expect(page.getByText('Vous êtes déconnecté sur cet appareil.')).toBeVisible();
    await expect(page.locator('[data-compte]')).toHaveCount(0);
  });

  test('avec plusieurs sites : choisir un site depuis Mon compte ouvre Mon école sans reconnexion, et F5 garde compte, site, rubrique et données à jour', async ({
    page,
  }) => {
    // 1. La directrice accepte son mandat établissement sur les Manguiers (2 sites : Centre-ville et Mpita).
    await page.goto('/mon-ecole/');
    await compteGoogle(page, 'directrice@exemple.test');
    await page.goto(`/mon-ecole/#invitation=${JETONS_EXEMPLE.manguiers}`);
    await continuer(page);
    await confirmer(page);
    await expect(page.getByText('Invitation acceptée')).toBeVisible();

    // 2. Passage sur « Mon compte » sans reconnexion : les deux sites sont proposés.
    await page.getByRole('link', { name: 'Mon compte' }).click();
    await expect(page).toHaveURL('/mon-compte/');
    await expect(page.locator('[data-compte]')).toContainText('directrice@exemple.test');
    const listeSites = page.getByRole('list', { name: 'Sites accessibles dans Mon école' });
    await expect(listeSites.getByRole('button')).toHaveCount(2);

    // 3. Choisir Mpita mène à /mon-ecole/ sans se reconnecter, directement sur Mpita.
    await listeSites.getByRole('button', { name: /Mpita/ }).click();
    await expect(page).toHaveURL('/mon-ecole/');
    await expect(page.locator('[data-compte]')).toContainText('directrice@exemple.test');
    await expect(page.getByLabel('Le site')).toHaveValue('40000000-0000-4000-8000-000000000022');
    await expect(
      page
        .getByRole('region', { name: 'Horaires' })
        .getByText('Dans le catalogue : aucun horaire.'),
    ).toBeVisible();

    // 4. Passer sur la rubrique « Ma page · Horaires », puis changer les données côté serveur.
    await page.getByRole('button', { name: 'Ma page · Horaires' }).click();
    await expect(page.locator('[data-rubrique-active]')).toHaveAttribute(
      'data-rubrique-active',
      'horaires',
    );
    await expect(page.getByRole('article')).toHaveCount(0);

    await page.evaluate(() => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
        pages?: Record<string, { horaires: string[]; source: string | null; ditLe: string | null }>;
      };
      if (e.pages?.['40000000-0000-4000-8000-000000000022']) {
        e.pages['40000000-0000-4000-8000-000000000022'] = {
          horaires: ['matin', 'apres_midi'],
          source: 'ecole',
          ditLe: '2026-12-02',
        };
      }
      localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
    });

    // 5. F5 (rechargement) : même compte, même site (Mpita), même rubrique (Horaires) et données fraîches relues !
    await page.reload();
    await expect(page.locator('[data-compte]')).toContainText('directrice@exemple.test');
    await expect(page.locator('[data-rubrique-active]')).toHaveAttribute(
      'data-rubrique-active',
      'horaires',
    );
    await expect(page.getByLabel('Le site')).toHaveValue('40000000-0000-4000-8000-000000000022');
    await expect(
      page
        .getByRole('region', { name: 'Horaires' })
        .getByText('Dans le catalogue : Le matin · L’après-midi.'),
    ).toBeVisible();
    await sansDebordement(page);
  });

  test('actualiser avant d’accepter une invitation garde un chemin clair pour la reprendre (déconnecté puis mauvais compte)', async ({
    page,
  }) => {
    // 1. Lien ouvert déconnecté, jeton retiré de l'URL, puis F5 avant connexion.
    await page.goto(`/mon-ecole/#invitation=${JETONS_EXEMPLE.palmiers}`);
    await expect(page.getByRole('heading', { name: 'Votre invitation' })).toBeVisible();
    expect(page.url()).not.toContain('invitation');

    await page.reload();
    await expect(page.getByRole('heading', { name: 'Votre invitation' })).toBeVisible();
    expect(page.url()).not.toContain('invitation');

    // 2. Connexion avec une mauvaise adresse -> refus, puis F5 : l'onglet propose de reprendre ou changer de compte.
    await compteGoogle(page, 'secretaire@exemple.test');
    await continuer(page);
    await expect(page.getByText(/Cette invitation ne correspond pas à ce compte/)).toBeVisible();

    await page.reload();
    await expect(page.locator('[data-compte]')).toContainText('secretaire@exemple.test');
    await expect(
      page.getByText(/Une invitation d’école attend encore d’être acceptée dans cet onglet/),
    ).toBeVisible();

    // 3. Changer de compte garde l'invitation pour la bonne adresse, puis l'acceptation l'efface du stockage.
    await compteGoogle(page, 'directrice@exemple.test');
    await page.getByRole('button', { name: 'Changer de compte' }).click();
    await expect(page.getByRole('heading', { name: 'Votre invitation' })).toBeVisible();
    await continuer(page);
    await confirmer(page);
    await expect(page.getByText('Invitation acceptée')).toBeVisible();
    expect(
      await page.evaluate(() => sessionStorage.getItem('ntanova-ecole-invitation')),
    ).toBeNull();
  });

  test('notice de confidentialité alignée sur le stockage de session par onglet et les comptes neutres', async ({
    page,
  }) => {
    await page.goto('/confidentialite/');
    const bloc = page.locator('#compte-et-ecoles');
    await expect(bloc).toBeVisible();
    await expect(bloc).toContainText('sans compte');
    await expect(bloc).toContainText('cet onglet seulement');
    await expect(bloc).toContainText('Se déconnecter');
    await expect(bloc).toContainText('téléphone partagé');
  });
});
