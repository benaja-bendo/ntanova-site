// Retours essai, lot 2 : « Mon compte » depuis l'accueil, session conservée à l'actualisation (F5) dans l'onglet
// (compte, école/site, rubrique et données relues), reprise d'une invitation avant acceptation, téléphone partagé
// (déconnexion hors ligne, autre onglet, fermeture/réouverture, passage au compte suivant, brouillons relais intacts),
// mobile et clavier.
import { expect, test, type Page } from '@playwright/test';
import { JETONS_EXEMPLE, etatInitial } from '../../src/infra/faux/espace-ecole';
import { ouvrirRubrique, selecteurEcole } from './aides';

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

    // Compte connecté : adresse visible une fois, profil neutre (ni école, ni relais, ni admin) et ses trois chemins (lot A).
    await expect(page.locator('[data-compte]')).toContainText('nouveau@exemple.test');
    const espaces = page.getByRole('region', { name: 'Mes espaces' });
    await expect(
      espaces.getByRole('link', { name: 'Demander un accès pour une école' }),
    ).toHaveAttribute('href', '/contact/?sujet=ecole&depuis=direct');
    await expect(espaces.getByRole('button', { name: 'Devenir relais NTanova' })).toBeVisible();
    await expect(
      espaces.getByRole('link', { name: /Ouvrir l’(administration|espace relais)/ }),
    ).toHaveCount(0);
    await sansDebordement(page);

    // Retour d'une personne déjà connectée (actualisation de /mon-compte/) : toujours connectée.
    await page.reload();
    await expect(page.locator('[data-compte]')).toContainText('nouveau@exemple.test');
    await expect(
      espaces.getByRole('link', { name: 'Demander un accès pour une école' }),
    ).toBeVisible();

    // Déconnexion claire : le bouton dit ce qu'il ferme (tout NTanova sur cet appareil).
    await page.getByRole('button', { name: 'Se déconnecter de NTanova sur cet appareil' }).click();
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

    // 2. Passage sur « Mon compte » sans reconnexion : les deux sites sont proposés dans « Mes espaces », chacun par le
    //    nom de l'école (lot E). Le menu « Compte et accès » (pied du volet ou rond du téléphone) s'ouvre au clavier ;
    //    « Mon profil » mène à la rubrique #profil de Mon école, et la page Mon compte reste ouverte à son adresse.
    const menu = page.getByRole('button', { name: /^Compte et accès/ });
    await menu.focus();
    await page.keyboard.press('Enter');
    await expect(menu).toHaveAttribute('aria-expanded', 'true');
    await page.keyboard.press('Escape');
    await expect(menu).toHaveAttribute('aria-expanded', 'false');
    await expect(menu).toBeFocused();
    await menu.click();
    await expect(page.getByRole('link', { name: 'Mon profil' })).toHaveAttribute('href', '#profil');
    await page.goto('/mon-compte/');
    await expect(page).toHaveURL('/mon-compte/');
    await expect(page.locator('[data-compte]')).toContainText('directrice@exemple.test');
    const espaces = page.getByRole('region', { name: 'Mes espaces' });
    await expect(espaces.getByRole('button', { name: /Lycée les Manguiers · / })).toHaveCount(2);

    // 3. Choisir Mpita mène à /mon-ecole/ sans se reconnecter, sur l'Accueil de Mpita (lot E).
    await espaces.getByRole('button', { name: /Lycée les Manguiers · Mpita/ }).click();
    await expect(page).toHaveURL('/mon-ecole/');
    await expect(page.locator('[data-compte]').first()).toContainText('directrice@exemple.test');
    await expect(selecteurEcole(page)).toHaveAttribute('aria-label', /Mpita/);
    await expect(
      page.getByRole('heading', { level: 1, name: '[Exemple] Lycée les Manguiers' }),
    ).toBeVisible();
    await expect(
      page.getByRole('region', { name: 'Vos horaires' }).getByText('aucun horaire'),
    ).toBeVisible();

    // 4. Passer sur « Ma page » (l'adresse la garde), puis changer les données côté serveur.
    const destinations = page.getByRole('navigation', { name: 'Mon école' });
    await destinations.getByRole('link', { name: 'Ma page' }).click();
    await expect(page.getByRole('heading', { level: 1, name: 'Ma page' })).toBeFocused();
    await expect(page).toHaveURL('/mon-ecole/#page');
    await expect(destinations.getByRole('link', { name: 'Ma page' })).toHaveAttribute(
      'aria-current',
      'page',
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

    // 5. F5 (rechargement) : même compte, même site (Mpita), même destination (Ma page) et données fraîches relues !
    await page.reload();
    await expect(page.locator('[data-compte]').first()).toContainText('directrice@exemple.test');
    await expect(page.getByRole('heading', { level: 1, name: 'Ma page' })).toBeVisible();
    await expect(selecteurEcole(page)).toHaveAttribute('aria-label', /Mpita/);
    // Reprise du lot C1 : la vue d'ensemble montre la version publiée (Mpita n'en a pas) ; le catalogue relu se lit dans
    // la rubrique, puis le retour du navigateur ramène à la vue d'ensemble.
    await ouvrirRubrique(page, 'Horaires');
    await expect(
      page
        .getByRole('region', { name: 'Horaires' })
        .getByText('Enregistrés au catalogue : Le matin · L’après-midi.'),
    ).toBeVisible();
    await sansDebordement(page);
    await page.goBack();
    await expect(page.getByRole('heading', { level: 3, name: 'Horaires' })).toBeVisible();

    // 6. Le retour du navigateur ramène à l'Accueil, sur le même site, et F5 l'y garde ; « suivant » rend Ma page.
    const accueil = page.getByRole('heading', { level: 1, name: '[Exemple] Lycée les Manguiers' });
    await page.goBack();
    await expect(accueil).toBeFocused();
    await expect(selecteurEcole(page)).toHaveAttribute('aria-label', /Mpita/);
    await page.reload();
    await expect(accueil).toBeVisible();
    await expect(selecteurEcole(page)).toHaveAttribute('aria-label', /Mpita/);
    await page.goForward();
    await expect(page.getByRole('heading', { level: 1, name: 'Ma page' })).toBeVisible();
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

  test('notice de confidentialité alignée sur la session unique par appareil (IndexedDB) et les comptes neutres', async ({
    page,
  }) => {
    await page.goto('/confidentialite/');
    const bloc = page.locator('#compte-et-ecoles');
    await expect(bloc).toBeVisible();
    await expect(bloc).toContainText('sans compte');
    await expect(bloc).toContainText('IndexedDB');
    await expect(bloc).toContainText('Se déconnecter');
    await expect(bloc).toContainText('téléphone partagé');
  });
});

// Lot A (retours de production du 03/12/2026) : retrouver ses espaces depuis « Mon compte ».
test.describe('Mes espaces depuis Mon compte', () => {
  /** Le profil que lit « Mon compte » (faux serveur), par adresse. */
  const profils = (page: Page, p: Record<string, { admin?: boolean; relais?: string | null }>) =>
    page.evaluate((x) => localStorage.setItem('ntanova-faux-ecole-profils', JSON.stringify(x)), p);

  /** Le haut du lien, mesuré dans la fenêtre : il doit tenir au premier écran, sans défiler. */
  const hautDuLien = async (page: Page, nom: string) => {
    const lien = page.getByRole('region', { name: 'Mes espaces' }).getByRole('link', { name: nom });
    await expect(lien).toBeInViewport({ ratio: 1 });
    return Math.round((await lien.boundingBox())!.y);
  };

  test('administrateur et relais avec une invitation en attente : Administration au premier écran à 360 × 640 et à 1 280 × 800, puis l’admin du même compte s’ouvre', async ({
    page,
  }) => {
    // Une invitation en attente pour le compte qui est aussi relais et administrateur (relais@exemple.test).
    const etat = etatInitial();
    etat.invitations.push({
      ...etat.invitations[0]!,
      id: 'i-admin',
      jeton: 'f'.repeat(64),
      email: 'relais@exemple.test',
    });
    await page.goto('/mon-compte/');
    await page.evaluate((e) => localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e)), etat);
    await profils(page, { 'relais@exemple.test': { admin: true, relais: 'actif' } });
    await compteGoogle(page, 'relais@exemple.test');
    await continuer(page);

    // L'identité en tête, puis « Mes espaces » sans l'adresse (« Mon profil » la redit, plus bas, avec « Google »).
    await expect(page.locator('[data-compte]')).toHaveText('relais@exemple.test');
    const espaces = page.getByRole('region', { name: 'Mes espaces' });
    await expect(espaces.getByText('relais@exemple.test')).toHaveCount(0);
    await expect(espaces.getByRole('link', { name: 'Ouvrir l’espace relais' })).toHaveAttribute(
      'href',
      '/relais/',
    );
    await expect(espaces.getByRole('group', { name: /^Invitation : / })).toBeVisible();
    const haut360 = await hautDuLien(page, 'Ouvrir l’administration');
    await sansDebordement(page);

    await page.setViewportSize({ width: 1280, height: 800 });
    const haut1280 = await hautDuLien(page, 'Ouvrir l’administration');
    test.info().annotations.push({
      type: 'mesure',
      description: `haut du lien « Ouvrir l’administration » : ${haut360} px à 360 × 640, ${haut1280} px à 1 280 × 800`,
    });
    await page.setViewportSize({ width: 360, height: 640 });

    // Session unique (08/12/2026) : l'administration s'ouvre directement sans seconde connexion Google.
    await espaces.getByRole('link', { name: 'Ouvrir l’administration' }).click();
    await expect(page).toHaveURL(/\/admin\/$/);
    await expect(page.getByRole('region', { name: 'Ce qui t’attend' })).toBeVisible();

    // Retour par « Mon compte » puis retour sur l'administration : toujours connecté, sans jamais se reconnecter.
    await page.goto('/mon-compte/');
    await expect(page.locator('[data-compte]')).toHaveText('relais@exemple.test');
    await page
      .getByRole('region', { name: 'Mes espaces' })
      .getByRole('link', { name: 'Ouvrir l’administration' })
      .click();
    await expect(page.getByRole('region', { name: 'Ce qui t’attend' })).toBeVisible();
  });

  test('session unique de bout en bout : connexion unique, en-tête public connecté, second onglet, MFA conservé et déconnexion globale', async ({
    page,
    context,
  }) => {
    // 1. Avant connexion : l'en-tête public affiche « Mon compte » sans état connecté.
    await page.goto('/');
    const lienPublic = page.locator('header a[data-lien-compte]');
    await expect(lienPublic).not.toHaveAttribute('data-connecte', 'true');
    await expect(lienPublic.locator('[data-compte-rond]')).toBeHidden();

    // 2. Une seule connexion dans Mon compte (avec double vérification exigée sur l'administration).
    await page.goto('/mon-compte/');
    await profils(page, { 'relais@exemple.test': { admin: true, relais: 'actif' } });
    await page.evaluate(() =>
      localStorage.setItem(
        'ntanova-faux-double',
        JSON.stringify({
          exige: true,
          niveau: 'aal1',
          facteurs: [{ id: 'f-1', nom: 'Téléphone', verifie: true }],
        }),
      ),
    );
    await compteGoogle(page, 'relais@exemple.test');
    await continuer(page);
    await expect(page.locator('[data-compte]')).toHaveText('relais@exemple.test');

    // 3. Sur le site public : l'en-tête reflète l'état connecté (initiale + libellé accessible).
    const ongletPublic = await context.newPage();
    await ongletPublic.goto('/');
    const lienOngletPublic = ongletPublic.locator('header a[data-lien-compte]');
    await expect(lienOngletPublic).toHaveAttribute('data-connecte', 'true');
    await expect(lienOngletPublic).toHaveAttribute('aria-label', 'Mon compte (connecté)');
    await expect(lienOngletPublic.locator('[data-compte-rond]')).toHaveText('R');
    await expect(lienOngletPublic.locator('[data-compte-rond]')).toBeVisible();

    // 4. L'administration demande le code OTP (aal2), sans redemander Google ; puis revenir de Mon compte garde aal2.
    await page
      .getByRole('region', { name: 'Mes espaces' })
      .getByRole('link', { name: 'Ouvrir l’administration' })
      .click();
    await expect(page.getByRole('heading', { name: 'Double vérification' })).toBeVisible();
    await page.getByLabel('Code à six chiffres').fill('123456');
    await page.getByRole('button', { name: 'Vérifier' }).click();
    await expect(page.getByRole('region', { name: 'Ce qui t’attend' })).toBeVisible();

    await page.goto('/mon-compte/');
    await expect(page.locator('[data-compte]')).toHaveText('relais@exemple.test');
    await page.goto('/admin/');
    await expect(page.getByRole('region', { name: 'Ce qui t’attend' })).toBeVisible();

    // 5. Un nouvel onglet sur Mon compte, puis fermeture de l'onglet d'origine : la session reste active.
    const secondCompte = await context.newPage();
    await secondCompte.goto('/mon-compte/');
    await expect(secondCompte.locator('[data-compte]')).toHaveText('relais@exemple.test');

    // 6. Se déconnecter depuis Mon compte ferme aussi l'onglet admin ET retire la pastille de l'en-tête public.
    await secondCompte.getByRole('button', { name: /^Se déconnecter/ }).click();
    await expect(secondCompte.getByText('Vous êtes déconnecté sur cet appareil.')).toBeVisible();
    await expect(
      page.getByRole('button', { name: 'Continuer avec mon compte Google' }),
    ).toBeVisible();
    await expect(lienOngletPublic).not.toHaveAttribute('data-connecte', 'true');
    await expect(lienOngletPublic.locator('[data-compte-rond]')).toBeHidden();
    await ongletPublic.close();
    await secondCompte.close();
  });

  test('profil simple : annuaire, demander un accès, devenir relais par son seul envoi ; une lecture en panne garde le reste', async ({
    page,
  }) => {
    await page.goto('/mon-compte/');
    await compteGoogle(page, 'nouveau@exemple.test');
    await continuer(page);

    const espaces = page.getByRole('region', { name: 'Mes espaces' });
    await expect(
      espaces.getByRole('link', { name: 'Parcourir l’annuaire des écoles' }),
    ).toBeVisible();
    await expect(
      espaces.getByRole('link', { name: 'Demander un accès pour une école' }),
    ).toHaveAttribute('href', '/contact/?sujet=ecole&depuis=direct');
    await expect(espaces.getByRole('link', { name: 'Ouvrir l’administration' })).toHaveCount(0);

    // La visite (Mon compte, le guide) ne crée aucune candidature.
    const candidatures = () =>
      page.evaluate(
        () =>
          (
            JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
              candidatures?: string[];
            }
          ).candidatures ?? [],
      );
    const devenir = espaces.getByRole('button', { name: 'Devenir relais NTanova' });
    await devenir.click();
    await expect(devenir).toHaveAttribute('aria-expanded', 'true');
    await expect(espaces.getByText(/Vous allez à la rencontre des écoles/)).toBeVisible();
    await expect(espaces.getByRole('link', { name: 'Lire le guide du relais' })).toHaveAttribute(
      'href',
      '/guide-relais/',
    );
    await page.reload();
    expect(await candidatures()).toEqual([]);

    // Deux appuis rapides : une seule candidature, et l'écran dit où elle en est.
    await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '400'));
    await espaces.getByRole('button', { name: 'Devenir relais NTanova' }).click();
    const envoyer = espaces.getByRole('button', { name: 'Envoyer ma candidature' });
    await envoyer.dblclick();
    await expect(espaces.getByText('Candidature envoyée')).toBeVisible();
    expect(await candidatures()).toEqual(['nouveau@exemple.test']);
    await page.evaluate(() => localStorage.removeItem('ntanova-faux-latence'));
    // Rechargée, l'écran ne sait plus d'où vient l'attente : il dit l'état, pas une candidature qu'il n'a pas vue partir.
    await page.reload();
    await expect(espaces.getByText('Accès relais en attente')).toBeVisible();
    await expect(espaces.getByRole('button', { name: 'Devenir relais NTanova' })).toHaveCount(0);

    // Les écoles en panne : la rubrique le dit avec « Réessayer », le reste (relais, annuaire) reste là.
    await page.evaluate(() =>
      localStorage.setItem('ntanova-faux-ecole-panne', 'mandats,invitations'),
    );
    await page.reload();
    const panne = page.getByText('Vos accès d’école n’ont pas pu être lus.');
    await expect(panne).toBeVisible();
    await expect(espaces.getByText('Accès relais en attente')).toBeVisible();
    await page.evaluate(() => localStorage.removeItem('ntanova-faux-ecole-panne'));
    await page.getByRole('button', { name: 'Réessayer', exact: true }).first().click();
    await expect(panne).toHaveCount(0);
  });

  test('administration en panne de lecture : la rubrique le dit, les écoles restent ; un relais actif voit son espace', async ({
    page,
  }) => {
    await page.goto('/mon-compte/');
    await profils(page, { 'directrice@exemple.test': { admin: true, relais: 'actif' } });
    await page.evaluate(() => localStorage.setItem('ntanova-faux-ecole-panne', 'compte'));
    await compteGoogle(page, 'directrice@exemple.test');
    await continuer(page);
    await expect(
      page.getByText('L’administration et l’espace relais n’ont pas pu être vérifiés.'),
    ).toBeVisible();
    await expect(
      page
        .getByRole('region', { name: 'Mes espaces' })
        .getByRole('group', { name: /^Invitation : / })
        .first(),
    ).toBeVisible();
    await page.evaluate(() => localStorage.removeItem('ntanova-faux-ecole-panne'));
    await page.getByRole('button', { name: 'Réessayer', exact: true }).click();
    const espaces = page.getByRole('region', { name: 'Mes espaces' });
    await expect(espaces.getByRole('link', { name: 'Ouvrir l’administration' })).toBeVisible();
    await expect(espaces.getByRole('link', { name: 'Ouvrir l’espace relais' })).toBeVisible();
  });

  test('revue du lot A : une attente d’avant n’est pas une candidature ; l’admin s’affiche sans attendre les invitations', async ({
    page,
  }) => {
    // Un relais « en attente » inscrit d'office avant la bascule : rien ne dit qu'il a candidaté.
    await page.goto('/mon-compte/');
    await profils(page, {
      'directrice@exemple.test': { admin: true, relais: 'en_attente' },
    });
    // Les invitations répondent en 20 s : l'administration et le relais n'attendent pas.
    await page.evaluate(() => localStorage.setItem('ntanova-faux-ecole-lent', 'invitations'));
    await compteGoogle(page, 'directrice@exemple.test');
    await continuer(page);
    const espaces = page.getByRole('region', { name: 'Mes espaces' });
    await expect(espaces.getByRole('link', { name: 'Ouvrir l’administration' })).toBeInViewport({
      timeout: 5_000,
    });
    await expect(espaces.getByText('Lecture de vos accès…')).toBeVisible();
    await expect(espaces.getByText('Accès relais en attente')).toBeVisible();
    await expect(espaces.getByText('Candidature envoyée')).toHaveCount(0);
  });

  test('revue du lot A : réponse perdue après l’envoi de la candidature, puis réponse tardive pour un autre compte', async ({
    page,
  }) => {
    await page.goto('/mon-compte/');
    await compteGoogle(page, 'nouveau@exemple.test');
    await continuer(page);
    const espaces = page.getByRole('region', { name: 'Mes espaces' });

    // Reçue par le serveur, réponse perdue : l'écran vérifie au lieu d'affirmer un échec.
    await page.evaluate(() => localStorage.setItem('ntanova-faux-ecole-perte', '1'));
    await espaces.getByRole('button', { name: 'Devenir relais NTanova' }).click();
    await espaces.getByRole('button', { name: 'Envoyer ma candidature' }).click();
    await expect(espaces.getByText('Candidature envoyée')).toBeVisible();
    await expect(page.getByText(/n’est pas partie|n’est pas enregistrée/)).toHaveCount(0);

    // Une réponse lente arrive après un changement de compte : elle ne s'affiche pas sur le second compte.
    await page.getByRole('button', { name: 'Se déconnecter' }).click();
    await compteGoogle(page, 'tardif@exemple.test');
    await continuer(page);
    await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '1500'));
    await espaces.getByRole('button', { name: 'Devenir relais NTanova' }).click();
    await espaces.getByRole('button', { name: 'Envoyer ma candidature' }).click();
    await page.getByRole('button', { name: 'Se déconnecter' }).click();
    await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '50'));
    await compteGoogle(page, 'second@exemple.test');
    await continuer(page);
    await expect(espaces.getByRole('button', { name: 'Devenir relais NTanova' })).toBeVisible();
    await page.waitForFunction(
      () =>
        (
          JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
            candidatures?: string[];
          }
        ).candidatures?.includes('tardif@exemple.test') === true,
    );
    await expect(espaces.getByText(/Candidature envoyée|Accès relais en attente/)).toHaveCount(0);
    await expect(espaces.getByRole('button', { name: 'Devenir relais NTanova' })).toBeVisible();
  });

  test('session unique avec l’espace relais : ouverture directe depuis Mon compte, et déconnexion synchronisée sans toucher les fiches', async ({
    page,
    context,
  }) => {
    await page.goto('/mon-compte/');
    await profils(page, { 'relais@exemple.test': { relais: 'actif' } });
    await compteGoogle(page, 'relais@exemple.test');
    await continuer(page);

    // Ouvrir l'espace relais depuis Mon compte : déjà connecté, sans seconde connexion.
    await page
      .getByRole('region', { name: 'Mes espaces' })
      .getByRole('link', { name: 'Ouvrir l’espace relais' })
      .click();
    await expect(page).toHaveURL(/\/relais\/$/);
    await expect(page.getByRole('heading', { name: /Bonjour/ })).toBeVisible();

    // Une déconnexion dans un autre onglet (Mon compte) ferme aussi l'espace relais.
    const autre = await context.newPage();
    await autre.goto('/mon-compte/');
    await expect(autre.locator('[data-compte]')).toHaveText('relais@exemple.test');
    await autre.getByRole('button', { name: /^Se déconnecter/ }).click();
    await expect(
      page.getByRole('button', { name: 'Continuer avec mon compte Google' }),
    ).toBeVisible();
    await autre.close();
  });
});

// Lot E (proposition « Mon profil » du 03/12) : le nom affiché se change sur place, se relit après F5, et un refus se lit.
// La vraie API : le droit `update (display_name)`, la normalisation et le refus au-delà de 80 caractères sont gardés par
// `supabase/tests/lot_1_comptes.test.sql` ; l'adaptateur, par `tests/unitaires/adaptateur-espace-ecole.test.ts`.
test.describe('Mon profil (lot E)', () => {
  test('changer son nom : feuille sans croix à 360 px, champ sur place à 1 280 px ; F5, réseau coupé, réponse perdue', async ({
    page,
    context,
  }) => {
    await page.goto('/mon-compte/');
    // Une page privée : ni moteur de recherche ni référent.
    await expect(page.locator('meta[name="robots"]')).toHaveAttribute(
      'content',
      'noindex, nofollow',
    );
    // Un compte sans nom affiché (le faux serveur prend sinon le début de l'adresse).
    await page.evaluate(() =>
      localStorage.setItem(
        'ntanova-faux-ecole-profils',
        JSON.stringify({ 'directrice@exemple.test': { nom: '' } }),
      ),
    );
    await compteGoogle(page, 'directrice@exemple.test');
    await continuer(page);

    // Sans nom : le rond prend l'initiale de l'adresse, « Mon profil » propose d'en ajouter un.
    await expect(page.locator('[data-initiales]').first()).toHaveText('D');
    const profil = page.getByRole('region', { name: 'Mon profil' });
    await expect(profil.getByRole('button', { name: 'Ajouter le nom affiché' })).toBeVisible();
    await expect(profil.getByText('Aucun nom')).toBeVisible();
    await expect(
      profil.getByRole('link', { name: 'Lire la page Confidentialité' }),
    ).toHaveAttribute('href', '/confidentialite/');
    // L'adresse est tenue par Google : aucun bouton pour la changer ici.
    await expect(
      profil.getByText(/^Google : modifiable seulement dans votre compte Google$/),
    ).toHaveCount(1);
    await expect(profil.getByRole('button')).toHaveCount(1);

    // 360 px : une feuille, sans croix (« Annuler » ferme), le champ a le focus ; vide et trop long sont refusés.
    const modifier = page.getByRole('button', { name: 'Modifier mon profil' });
    await modifier.click();
    const feuille = page.getByRole('dialog', { name: 'Modifier mon profil' });
    await expect(feuille).toBeVisible();
    await expect(feuille.getByRole('button', { name: /Close|Fermer/ })).toHaveCount(0);
    const champ = feuille.getByLabel('Nom affiché');
    await expect(champ).toBeFocused();
    await feuille.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(feuille.getByRole('alert')).toHaveText('Écrivez le nom à afficher.');
    await champ.fill('é'.repeat(81));
    await expect(feuille.getByText('1 caractère de trop.')).toBeVisible();
    await feuille.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(feuille.getByRole('alert')).toHaveText('Le nom compte 80 caractères au plus.');
    await feuille.getByRole('button', { name: 'Annuler' }).click();
    await expect(feuille).toHaveCount(0);
    await expect(modifier).toBeFocused();

    // Réseau coupé : rien ne change, l'écran le dit ; la feuille reste ouverte avec la saisie.
    await modifier.click();
    await champ.fill('  Awa   Mabiala ');
    await context.setOffline(true);
    await feuille.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(feuille.getByRole('alert')).toContainText(
      'Pas de réseau : votre nom n’a pas changé',
    );
    await expect(champ).toHaveValue('  Awa   Mabiala ');
    await context.setOffline(false);

    // Le nom est écrit mais la réponse se perd : « Réessayer » ne fait qu'une écriture du même nom.
    await page.evaluate(() => localStorage.setItem('ntanova-faux-ecole-perte', '1'));
    await feuille.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(feuille.getByRole('alert')).toContainText(
      'votre nom est peut-être déjà enregistré',
    );
    await feuille.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(feuille).toHaveCount(0);
    await expect(page.getByRole('status').filter({ hasText: 'Nom enregistré.' })).toBeVisible();
    await expect(page.locator('[data-nom]')).toHaveText('Awa Mabiala');
    await expect(page.locator('[data-initiales]').first()).toHaveText('AM');
    await expect(modifier).toBeFocused();
    await sansDebordement(page);

    // F5 : le nom est relu du serveur.
    await page.reload();
    await expect(profil.locator('[data-nom-affiche]')).toHaveText('Awa Mabiala');

    // 1 280 px : le champ s'ouvre sur place dans « Mon profil », Échap l'abandonne et rend le focus.
    await page.setViewportSize({ width: 1280, height: 800 });
    const ligne = profil.getByRole('button', { name: 'Modifier le nom affiché' });
    await ligne.click();
    await expect(page.getByRole('dialog')).toHaveCount(0);
    const surPlace = profil.getByLabel('Nom affiché');
    await expect(surPlace).toBeFocused();
    await surPlace.fill('Awa M.');
    await page.keyboard.press('Escape');
    await expect(surPlace).toHaveCount(0);
    await expect(ligne).toBeFocused();
    await expect(profil.locator('[data-nom-affiche]')).toHaveText('Awa Mabiala');
    await ligne.click();
    await profil.getByLabel('Nom affiché').fill('Awa M.');
    await page.keyboard.press('Enter');
    await expect(profil.locator('[data-nom-affiche]')).toHaveText('Awa M.');
    await expect(page.locator('[data-nom]')).toHaveText('Awa M.');
    await sansDebordement(page);
  });

  test('une invitation se répond dans « Mes espaces » ; acceptée, l’école paraît par son nom avec le focus, à 360 et 1 280 px', async ({
    page,
  }) => {
    await page.goto('/mon-compte/?scenario=bicala');
    await continuer(page);
    const espaces = page.getByRole('region', { name: 'Mes espaces' });
    const invitation = espaces.getByRole('group', { name: 'Invitation : [Exemple] Bicala School' });
    await expect(invitation.getByText('Invitation reçue')).toBeVisible();
    await expect(
      invitation.getByText('Rien ne s’ouvre sans votre réponse.', { exact: false }),
    ).toBeVisible();
    await expect(
      invitation.getByRole('button', { name: 'Accepter', exact: true }),
    ).toBeInViewport();
    await sansDebordement(page);
    await page.setViewportSize({ width: 1280, height: 800 });
    await expect(
      invitation.getByRole('button', { name: 'Accepter', exact: true }),
    ).toBeInViewport();
    await sansDebordement(page);
    await page.setViewportSize({ width: 360, height: 640 });

    await invitation.getByRole('button', { name: 'Accepter', exact: true }).click();
    await expect(
      espaces.getByText('Invitation acceptée : votre accès à [Exemple] Bicala School est ouvert.'),
    ).toBeVisible();
    await expect(invitation).toHaveCount(0);
    const ecoles = espaces.getByRole('button', { name: /^\[Exemple\] Bicala School · / });
    await expect(ecoles).toHaveCount(2);
    await expect(ecoles.first()).toBeFocused();
    await expect(espaces.getByRole('button', { name: /Bicala School · Moungali/ })).toContainText(
      'Mon école · Responsable',
    );

    await espaces.getByRole('button', { name: /Bicala School · Moungali/ }).click();
    await expect(page).toHaveURL('/mon-ecole/');
    await expect(page.locator('[data-compte]')).toContainText('direction.bicala@exemple.test');
  });

  test('Plateau déjà géré, invitation pour Moungali : le focus va au site qui vient d’apparaître, un lien par site, sans erreur, à 360 et 1 280 px', async ({
    page,
  }) => {
    const erreurs: string[] = [];
    page.on('pageerror', (e) => erreurs.push(e.message));
    page.on('console', (m) => {
      if (m.type() === 'error') erreurs.push(m.text());
    });
    for (const largeur of [360, 1280]) {
      await page.setViewportSize({ width: largeur, height: largeur === 360 ? 640 : 800 });
      await page.goto('/mon-compte/?scenario=bicala-second-site');
      await continuer(page);
      const espaces = page.getByRole('region', { name: 'Mes espaces' });
      const ecoles = espaces.getByRole('button', { name: /^\[Exemple\] Bicala School · / });
      await expect(ecoles).toHaveCount(1);
      await expect(ecoles).toHaveAccessibleName(/Bicala School · Plateau/);
      const invitation = espaces.getByRole('group', {
        name: 'Invitation : [Exemple] Bicala School',
      });
      await expect(invitation).toContainText('Moungali');

      await invitation.getByRole('button', { name: 'Accepter', exact: true }).click();
      await expect(espaces.getByText('Invitation acceptée', { exact: false })).toBeVisible();
      await expect(invitation).toHaveCount(0);
      // Un lien par site, sans doublon : Plateau d'abord, Moungali ensuite.
      await expect(ecoles).toHaveCount(2);
      await expect(ecoles.nth(0)).toHaveAccessibleName(/Bicala School · Plateau/);
      await expect(ecoles.nth(1)).toHaveAccessibleName(/Bicala School · Moungali/);
      // Le focus va à l'entrée qui vient d'apparaître, pas à Plateau, déjà là.
      await expect(espaces.getByRole('button', { name: /Bicala School · Moungali/ })).toBeFocused();
      await expect(espaces.getByRole('alert')).toHaveCount(0);
      await sansDebordement(page);
    }
    expect(erreurs).toEqual([]);
  });
});
