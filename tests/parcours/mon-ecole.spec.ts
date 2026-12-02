// L'espace école (lot 1 SaaS, ticket 254, session école), sur le faux serveur : le lien d'invitation nominatif, la connexion,
// l'acceptation et la lecture des accès ; les refus (lien transféré, expiré, annulé, incomplet, inconnu, rejoué) ; le retrait
// pendant une session ouverte, fait depuis l'administration ; la règle du téléphone partagé (deux comptes successifs, les
// fiches du relais intactes, un autre onglet, le retour arrière, la coupure de réseau, la session expirée).
//
// Le faux serveur rejoue les règles de la base ; la VRAIE API (Auth, PostgREST, jetons, IndexedDB du client Supabase) est
// éprouvée par `outils/recette/exercice-session-ecole.mjs`, à la main, sur une pile éphémère.
import { expect, test, type BrowserContext, type Page } from '@playwright/test';
import { JETONS_EXEMPLE } from '../../src/infra/faux/espace-ecole';
import { ouvrirFiche } from './aides';

test.beforeEach(async ({ context }) => {
  await context.addInitScript(() => {
    const w = window as unknown as { __violations: string[] };
    w.__violations = [];
    document.addEventListener('securitypolicyviolation', (e) =>
      w.__violations.push(`${e.effectiveDirective} ${e.blockedURI}`),
    );
  });
});

const violations = (page: Page) =>
  page.evaluate(() => (window as unknown as { __violations: string[] }).__violations);

/** Le compte Google du prochain « Continuer » sur le faux serveur. */
const compteGoogle = (page: Page, email: string) =>
  page.evaluate((e) => localStorage.setItem('ntanova-faux-ecole-compte', e), email);

const continuer = (page: Page) =>
  page.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();

const vosAcces = (page: Page) => page.getByRole('heading', { name: 'Vos accès' });
const carte = (page: Page, nom: RegExp) => page.getByRole('article', { name: nom });

/** Le retour sur l'écran (onglet revenu au premier plan) : l'écran relit les accès. */
const revenirSurLEcran = (page: Page) =>
  page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));

/** Le lien montre l'établissement, le site et le rôle avant « Accepter » (retours d'essai, session 3). */
const apercu = (page: Page) => page.getByRole('region', { name: 'Votre invitation' });
const confirmer = (page: Page) =>
  apercu(page).getByRole('button', { name: 'Accepter', exact: true }).click();

/** Ouvre le lien, se connecte ; `confirmer` : l'aperçu se montre, puis la personne accepte. Sans : le refus attendu. */
async function accepter(page: Page, jeton: string, email: string, { confirmer: oui = true } = {}) {
  await page.goto('/mon-ecole/');
  await compteGoogle(page, email);
  await page.goto(`/mon-ecole/#invitation=${jeton}`);
  await expect(page.getByRole('heading', { name: 'Votre invitation' })).toBeVisible();
  await continuer(page);
  await expect(vosAcces(page)).toBeVisible();
  if (oui) await confirmer(page);
}

test.describe('l’invitation nominative', () => {
  test('la bonne personne accepte ; le jeton quitte l’adresse et ne part dans aucune requête ; rejouer n’ouvre rien de plus', async ({
    page,
  }) => {
    const adresses: string[] = [];
    page.on('request', (r) => adresses.push(r.url()));
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test', { confirmer: false });
    // Avant « Accepter » : l'établissement, le site et le rôle ; rien n'est ouvert.
    await expect(apercu(page).getByText('[Exemple] École les Palmiers')).toBeVisible();
    await expect(apercu(page).getByText('Centre', { exact: true })).toBeVisible();
    await expect(apercu(page).getByText('Responsable')).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(0);
    await confirmer(page);

    expect(page.url()).not.toContain('invitation');
    expect(adresses.filter((a) => a.includes(JETONS_EXEMPLE.palmiers))).toEqual([]);

    await expect(page.getByText('Invitation acceptée')).toBeVisible();
    await expect(page.getByText('directrice@exemple.test')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Se déconnecter' })).toBeVisible();
    const palmiers = carte(page, /École les Palmiers · Centre/);
    await expect(palmiers).toBeVisible();
    await expect(palmiers.getByText('Responsable')).toBeVisible();

    // Avant un geste : la base relit le droit. Le site, oui ; l'établissement entier et les frais, non.
    await palmiers.getByRole('button', { name: 'Ce que cet accès permet' }).click();
    const permis = palmiers.getByRole('list', { name: /Ce que cet accès permet/ });
    await expect(permis.getByText(/✓ Proposer une correction de la page du site/)).toBeVisible();
    await expect(permis.getByText(/✗ Proposer une correction commune/)).toBeVisible();
    await expect(permis.getByText(/✗ Engager l’école sur les frais/)).toBeVisible();

    // Le même lien, rouvert dans l'onglet par la même personne : accepté de nouveau, le même accès, pas un second.
    await page.goto(`/mon-ecole/#invitation=${JETONS_EXEMPLE.palmiers}`);
    await expect(page.getByText('Invitation acceptée')).toBeVisible();
    expect(page.url()).not.toContain('invitation');
    await expect(page.getByRole('article')).toHaveCount(1);

    // Recharger (F5) : le même compte et la même école restent dans l'onglet, les données se relisent, et l'invitation n'est plus dans l'adresse ni le stockage.
    await page.reload();
    await expect(vosAcces(page)).toBeVisible();
    await expect(page.getByText('directrice@exemple.test')).toBeVisible();
    await expect(carte(page, /École les Palmiers · Centre/)).toBeVisible();
    await expect(page.getByText('Invitation acceptée')).toHaveCount(0);
    expect(page.url()).not.toContain('invitation');
    expect(
      await page.evaluate(() => sessionStorage.getItem('ntanova-ecole-invitation')),
    ).toBeNull();

    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
      360,
    );
    expect(await violations(page)).toEqual([]);
  });

  test('un lien transféré n’ouvre rien à une autre adresse ; changer de compte garde l’invitation pour la bonne', async ({
    page,
  }) => {
    await accepter(page, JETONS_EXEMPLE.palmiers, 'secretaire@exemple.test', { confirmer: false });
    await expect(page.getByText(/Cette invitation ne correspond pas à ce compte/)).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(0);
    // Elle n'apprend ni l'établissement ni le site.
    await expect(page.getByText('[Exemple] École les Palmiers')).toHaveCount(0);

    await compteGoogle(page, 'directrice@exemple.test');
    await page.getByRole('button', { name: 'Changer de compte' }).click();
    await expect(page.getByRole('heading', { name: 'Votre invitation' })).toBeVisible();
    await continuer(page);
    await confirmer(page);
    await expect(page.getByText('Invitation acceptée')).toBeVisible();
    await expect(carte(page, /École les Palmiers/)).toBeVisible();

    // L'invitation a servi : la secrétaire qui l'ouvrirait encore n'obtient rien.
    await page.getByRole('button', { name: 'Se déconnecter' }).click();
    await accepter(page, JETONS_EXEMPLE.palmiers, 'secretaire@exemple.test', { confirmer: false });
    await expect(page.getByText(/Cette invitation ne correspond pas à ce compte/)).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(0);
  });

  test('expirée, annulée ou inconnue : rien ne s’ouvre ; un lien coupé se dit avant la connexion', async ({
    page,
  }) => {
    await page.goto(`/mon-ecole/#invitation=${JETONS_EXEMPLE.palmiers.slice(0, 40)}`);
    await expect(page.getByText(/Ce lien d’invitation est incomplet/)).toBeVisible();

    for (const [jeton, phrase] of [
      [JETONS_EXEMPLE.expiree, /elle a expiré ou elle a été annulée/],
      [JETONS_EXEMPLE.annulee, /elle a expiré ou elle a été annulée/],
      ['f'.repeat(64), /Cette invitation n’existe pas pour ce compte/],
    ] as const) {
      await accepter(page, jeton, 'directrice@exemple.test', { confirmer: false });
      await expect(page.getByText(phrase)).toBeVisible();
      await expect(page.getByRole('article')).toHaveCount(0);
      await page.getByRole('button', { name: 'Se déconnecter' }).click();
    }
  });
});

test.describe('le retrait pendant une session ouverte', () => {
  test('l’administration invite, la personne accepte ; suspendre, rétablir, retirer valent sans nouvelle connexion', async ({
    page,
    context,
  }) => {
    test.setTimeout(90_000);
    // L'administration, dans un autre onglet (ailleurs, en vrai) : inviter une personne sur un site des Palmiers.
    const admin = await context.newPage();
    await admin.goto('/admin/?scenario=admin#ecoles');
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    await expect(admin.getByRole('heading', { name: 'Écoles', level: 1 })).toBeAttached();
    await ouvrirFiche(admin.getByRole('row', { name: /Site 1/ }).first());
    await admin
      .locator('summary[aria-label^="Autres actions pour "]')
      .filter({ visible: true })
      .first()
      .click();
    await admin
      .getByRole('button', { name: 'Accès de l’école' })
      .filter({ visible: true })
      .first()
      .click();
    const tiroir = admin.getByRole('dialog', { name: /Accès de l’école/ });
    await expect(tiroir.getByText('Aucun accès ouvert pour cet établissement.')).toBeVisible();

    await tiroir.getByRole('button', { name: 'Inviter une personne' }).click();
    // Rien de choisi d'avance : créer sans rien dire refuse et dit quoi.
    await tiroir.getByRole('button', { name: 'Créer l’invitation' }).click();
    await expect(tiroir.getByText('Choisir le rôle.')).toBeVisible();
    await tiroir.getByLabel('Adresse de connexion de la personne').fill('Responsable@Exemple.test');
    await tiroir.getByRole('button', { name: 'Tient la page', exact: true }).click();
    await tiroir.getByRole('button', { name: 'Un site', exact: true }).click();
    const groupeSite = tiroir.getByRole('group', { name: 'Site' });
    if (await groupeSite.isVisible()) await groupeSite.getByRole('button').first().click();
    await tiroir.getByRole('button', { name: 'Appel à l’établissement' }).click();
    await tiroir.getByLabel('Le', { exact: true }).fill(new Date().toISOString().slice(0, 10));
    await tiroir.getByLabel('Fonction de la personne').fill('Secrétaire');
    await tiroir.getByRole('button', { name: 'Créer l’invitation' }).click();
    // Le courrier part côté serveur, sans jeton ; le lien à jeton reste un secours, replié, montré une fois.
    await expect(tiroir.getByText(/Le courrier part dans les 5 minutes/)).toBeVisible();
    const lien = await tiroir.getByLabel('Lien d’invitation').inputValue();
    expect(lien).toMatch(/\/mon-ecole\/#invitation=[0-9a-f]{64}$/);
    const enAttente = tiroir.getByRole('region', { name: 'Invitations en attente' });
    await expect(enAttente.getByText('responsable@exemple.test')).toBeVisible();
    await expect(enAttente.locator('[data-etape="pris_en_charge"]')).toContainText(
      'Envoi pris en charge',
    );
    await expect(enAttente.getByRole('button', { name: /Renvoyer le courrier/ })).toHaveCount(0);

    // Le service a échoué (adresse refusée) : l'administration le voit et relance, sans second mandat ni invitation.
    await admin.evaluate(() => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
        invitations: { email: string; courrier?: { etat: string; erreur: string | null } }[];
      };
      const i = e.invitations.find((x) => x.email === 'responsable@exemple.test')!;
      i.courrier = { ...i.courrier!, etat: 'echec', erreur: 'refus_definitif' };
      localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
    });
    await tiroir.getByRole('button', { name: 'Actualiser' }).click();
    await expect(enAttente.locator('[data-etape="echec"]')).toContainText('refuse cette adresse');
    await enAttente.getByRole('button', { name: 'Renvoyer le courrier' }).click();
    await expect(enAttente.locator('[data-etape="pris_en_charge"]')).toBeVisible();
    await expect(enAttente.getByText('responsable@exemple.test')).toHaveCount(1);

    // Une tierce personne connectée ne voit aucune invitation dans « Mon compte ».
    await page.goto('/mon-compte/');
    await compteGoogle(page, 'tiers@exemple.test');
    await continuer(page);
    await expect(page.getByRole('heading', { name: 'Compte connecté' })).toBeVisible();
    await expect(page.getByRole('region', { name: 'Invitations reçues' })).toHaveCount(0);
    await page.getByRole('button', { name: 'Se déconnecter', exact: true }).click();

    // La personne invitée suit le courrier : « Mon compte », connectée avec l'adresse invitée (casse indifférente).
    await compteGoogle(page, 'responsable@exemple.test');
    await continuer(page);
    const recues = page.getByRole('region', { name: 'Invitations reçues' });
    const sienne = recues.getByRole('group', { name: /Les Palmiers/ });
    await expect(sienne.getByText('Tient la page')).toBeVisible();
    await expect(sienne.getByText('Site 1', { exact: true })).toBeVisible();
    // Actualiser avant d'accepter : l'invitation est toujours là.
    await page.reload();
    await expect(sienne.getByText('Tient la page')).toBeVisible();
    await sienne.getByRole('button', { name: 'Accepter', exact: true }).click();
    await expect(
      page.getByText(/Invitation acceptée : votre accès à .*Les Palmiers/),
    ).toBeVisible();
    await expect(recues).toHaveCount(0);
    await page.reload();
    await expect(page.getByRole('region', { name: 'Invitations reçues' })).toHaveCount(0);
    await page.getByRole('button', { name: /Ouvrir Mon école/ }).click();
    await expect(page).toHaveURL('/mon-ecole/');
    await page.getByRole('button', { name: 'Mes accès' }).click();
    const palmiers = carte(page, /Les Palmiers/);
    await expect(palmiers).toBeVisible();
    await expect(palmiers.getByText('Tient la page')).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(1);

    // L'administration voit l'invitation acceptée parmi les closes.
    await tiroir.getByRole('button', { name: 'Actualiser' }).click();
    await tiroir.getByText(/^Invitations closes/).click();
    await expect(enAttente.getByText('Invitation acceptée')).toBeVisible();

    // L'administration voit l'accès ouvert ; elle le suspend : au retour sur l'écran, l'accès se dit suspendu.
    await tiroir.getByRole('button', { name: 'Actualiser' }).click();
    await expect(tiroir.getByRole('button', { name: 'Suspendre', exact: true })).toBeVisible();
    const changer = async (geste: 'Suspendre' | 'Rétablir' | 'Retirer') => {
      await tiroir.getByRole('button', { name: geste, exact: true }).first().click();
      await tiroir.getByLabel('Pourquoi').fill(`Exemple : ${geste.toLowerCase()}`);
      await tiroir
        .getByRole('form', { name: new RegExp(`^${geste} l’accès`) })
        .getByRole('button', { name: geste, exact: true })
        .click();
      await expect(tiroir.getByLabel('Pourquoi')).toHaveCount(0);
    };
    await changer('Suspendre');
    await revenirSurLEcran(page);
    await expect(page.getByText(/NTanova a suspendu votre accès/)).toBeVisible();
    await expect(palmiers.getByText('Suspendu par NTanova')).toBeVisible();
    await expect(palmiers.getByRole('button', { name: 'Ce que cet accès permet' })).toHaveCount(0);

    await changer('Rétablir');
    await revenirSurLEcran(page);
    await expect(page.getByText(/est rétabli/)).toBeVisible();

    // Retiré pendant que l'écran est ouvert : le geste suivant le découvre, et l'accès disparaît.
    await changer('Retirer');
    await palmiers.getByRole('button', { name: 'Ce que cet accès permet' }).click();
    await expect(page.getByText(/a pris fin/)).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(0);
    await expect(tiroir.getByText('Aucun accès ouvert pour cet établissement.')).toBeVisible();
    await tiroir.getByText(/^Historique/).click();
    await expect(tiroir.getByText('Accès retiré')).toBeVisible();
    expect(await violations(page)).toEqual([]);
    expect(await violations(admin)).toEqual([]);
  });
});

/** Dépose une fiche en brouillon dans le téléphone (la base locale de l'espace relais, déjà ouverte par lui). */
function deposerUnBrouillon(page: Page) {
  return page.evaluate(
    () =>
      new Promise<void>((resoudre, rejeter) => {
        const ouverture = indexedDB.open('ntanova-relais');
        ouverture.onerror = () => rejeter(ouverture.error);
        ouverture.onsuccess = () => {
          const ecriture = ouverture.result.transaction('fiches', 'readwrite');
          ecriture.objectStore('fiches').put({
            id: 'brouillon-du-relais',
            creeeLe: new Date().toISOString(),
            type: 'releve',
            corrigeReleveId: null,
            lotId: null,
            photos: [],
            position: null,
            precisionM: null,
            prisLe: null,
            horsLot: null,
            doublonPropose: null,
            reponseDoublon: null,
            nomEnseigne: '[École en brouillon]',
            niveaux: [],
            typeEcole: 'non_indique',
            programme: '',
            programmesVus: '',
            programmesEnPhoto: false,
            repere: '',
            numeroEnseigne: '',
            direction: 'absente',
            contact: null,
            repasser: '',
            etat: 'brouillon',
            envoyes: { releve: false, photo: false, contact: false },
            dernierEssai: null,
            compteId: '00000000-0000-4000-8000-00000000000a',
          });
          ecriture.oncomplete = () => resoudre();
          ecriture.onerror = () => rejeter(ecriture.error);
        };
      }),
  );
}

const fichesDuTelephone = (page: Page) =>
  page.evaluate(
    () =>
      new Promise<string[]>((resoudre, rejeter) => {
        const ouverture = indexedDB.open('ntanova-relais');
        ouverture.onerror = () => rejeter(ouverture.error);
        ouverture.onsuccess = () => {
          const lecture = ouverture.result.transaction('fiches').objectStore('fiches').getAllKeys();
          lecture.onsuccess = () => resoudre(lecture.result.map(String));
        };
      }),
  );

test.describe('le téléphone partagé', () => {
  test('deux comptes l’un après l’autre : chacun ne voit que ses accès, et les fiches du relais restent', async ({
    page,
  }) => {
    test.setTimeout(60_000);
    // Le relais du téléphone, connecté, avec une fiche en brouillon.
    await page.goto('/relais/');
    await continuer(page);
    await expect(page.getByRole('heading', { name: /Bonjour/ })).toBeVisible();
    await deposerUnBrouillon(page);

    // La directrice ouvre son invitation sur le même téléphone, puis se déconnecte.
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test');
    await expect(carte(page, /École les Palmiers/)).toBeVisible();
    await page.getByRole('button', { name: 'Se déconnecter' }).click();
    await expect(page.getByText('L’espace école est fermé sur cet appareil.')).toBeVisible();
    await expect(page.getByText('directrice@exemple.test')).toHaveCount(0);
    await expect(page.getByRole('article')).toHaveCount(0);

    // La secrétaire, ensuite : son accès seulement.
    await accepter(page, JETONS_EXEMPLE.secretaire, 'secretaire@exemple.test');
    await expect(carte(page, /Lycée les Manguiers · Mpita/)).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(1);
    await expect(page.getByText(/Palmiers/)).toHaveCount(0);
    await page.getByRole('button', { name: 'Se déconnecter' }).click();

    // L'espace relais : toujours connecté, sa fiche en brouillon intacte.
    expect(await fichesDuTelephone(page)).toEqual(['brouillon-du-relais']);
    await page.goto('/relais/');
    await expect(page.getByRole('heading', { name: /Bonjour/ })).toBeVisible();
    expect(await fichesDuTelephone(page)).toEqual(['brouillon-du-relais']);
  });

  test('un autre onglet se connecte à part ; une déconnexion ou une autre personne ferme les autres onglets', async ({
    page,
    context,
  }) => {
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test');

    const autre = await context.newPage();
    await autre.goto('/mon-ecole/');
    await expect(autre.getByRole('heading', { name: 'Accès des écoles' })).toBeVisible();
    // Sans invitation, la connexion se montre par « J'ai déjà un accès » (étape 8, 02/12).
    await autre.getByRole('button', { name: 'Me connecter' }).click();
    await continuer(autre);
    await expect(carte(autre, /École les Palmiers/)).toBeVisible();
    // Se déconnecter dans un onglet ferme l'autre.
    await autre.getByRole('button', { name: 'Se déconnecter' }).click();
    await expect(page.getByText('L’espace école a été fermé dans un autre onglet.')).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(0);

    // Une autre personne qui se connecte ailleurs sur l'appareil ferme l'onglet resté ouvert.
    await continuer(page);
    await expect(carte(page, /École les Palmiers/)).toBeVisible();
    await compteGoogle(autre, 'secretaire@exemple.test');
    await continuer(autre);
    await expect(vosAcces(autre)).toBeVisible();
    await expect(page.getByText(/Une autre personne s’est connectée/)).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(0);
  });

  test('fermer puis rouvrir l’onglet demande une nouvelle connexion ; déconnecter hors ligne efface la session', async ({
    page,
    context,
  }) => {
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test');
    await expect(carte(page, /École les Palmiers/)).toBeVisible();

    // Déconnexion hors ligne : la session disparaît immédiatement, même après retour en ligne et F5.
    await context.setOffline(true);
    await page.getByRole('button', { name: 'Se déconnecter' }).click();
    await expect(page.getByText('L’espace école est fermé sur cet appareil.')).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(0);
    await context.setOffline(false);
    await page.reload();
    await expect(page.getByRole('heading', { name: 'Accès des écoles' })).toBeVisible();
    await expect(page.getByText('directrice@exemple.test')).toHaveCount(0);

    // Reconnexion, puis fermeture de l'onglet et réouverture : session repartie à zéro.
    await page.getByRole('button', { name: 'Me connecter' }).click();
    await continuer(page);
    await expect(carte(page, /École les Palmiers/)).toBeVisible();
    await page.close();

    const reouvert = await context.newPage();
    await reouvert.goto('/mon-ecole/');
    await expect(reouvert.getByRole('heading', { name: 'Accès des écoles' })).toBeVisible();
    await expect(reouvert.getByRole('article')).toHaveCount(0);
    await expect(reouvert.getByText('directrice@exemple.test')).toHaveCount(0);
  });

  test('sans réseau, rien n’est possible et l’écran le dit ; la session expirée ramène à la connexion', async ({
    page,
    context,
  }: {
    page: Page;
    context: BrowserContext;
  }) => {
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test');
    const palmiers = carte(page, /École les Palmiers/);
    await expect(palmiers).toBeVisible();
    await expect(page.getByRole('region', { name: 'Horaires' })).toBeVisible();

    await context.setOffline(true);
    await revenirSurLEcran(page);
    await expect(
      page.getByText(/Pas de réseau : vos accès n’ont pas pu être vérifiés/),
    ).toBeVisible();
    await expect(palmiers.getByRole('button', { name: 'Ce que cet accès permet' })).toBeDisabled();
    await expect(page.getByText('Pas de réseau : votre page n’a pas pu être lue.')).toBeVisible();
    await context.setOffline(false);
    await expect(page.getByText(/Pas de réseau/)).toHaveCount(0);
    await expect(palmiers.getByRole('button', { name: 'Ce que cet accès permet' })).toBeEnabled();
    await expect(page.getByRole('region', { name: 'Horaires' })).toBeVisible();

    await page.evaluate(() => localStorage.setItem('ntanova-faux-ecole-fin', '1'));
    await revenirSurLEcran(page);
    await expect(
      page.getByText('Votre session a pris fin. Reconnectez-vous pour continuer.'),
    ).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(0);
  });
});

// Lot 2 SaaS (ticket 258) : « Ma page · Horaires ». La proposition part chez NTanova ; la fiche ne change pas. Les droits,
// l'envoi rejoué, la version de départ et les gestes simultanés sont éprouvés dans la base (`lot_2_propositions*.test.sql`)
// et par la vraie API (`outils/recette/exercice-propositions.mjs`).
test.describe('Ma page : corriger les horaires', () => {
  const lireEtat = (page: Page) =>
    page.evaluate(
      () =>
        JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
          propositions?: { statut: string }[];
          mandats?: { statut: string; siteId: string | null }[];
          pages?: Record<string, { horaires: string[]; source: string; ditLe: string }>;
          entreesOuvertes?: boolean;
        },
    );
  const modifierEtat = (page: Page, code: string) =>
    page.evaluate((c) => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as Record<
        string,
        unknown
      >;
      new Function('e', c)(e);
      localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
    }, code);
  const rubrique = (page: Page) => page.getByRole('region', { name: 'Horaires' });
  const suivi = (page: Page) => page.getByRole('region', { name: 'Votre dernière correction' });
  const envoyer = (page: Page) => page.getByRole('button', { name: 'Envoyer à NTanova' });

  test('lire les horaires du catalogue, envoyer une seule fois, suivre, retirer', async ({
    page,
  }) => {
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test');
    await expect(rubrique(page).getByText('Dans le catalogue : Le matin seulement.')).toBeVisible();
    await expect(rubrique(page).getByText(/^Dits par l’école le /)).toBeVisible();
    await expect(
      rubrique(page).getByText('La page publique affiche la version de la dernière mise en ligne.'),
    ).toBeVisible();

    // Rien ne change : rien ne part, et l'écran le dit.
    await envoyer(page).click();
    await expect(
      page.getByText('Rien ne change : ces horaires sont déjà enregistrés dans le catalogue.'),
    ).toBeVisible();

    // Un double appui, avec un réseau lent : une seule proposition.
    await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '600'));
    await page.getByRole('checkbox', { name: 'L’après-midi' }).check();
    await envoyer(page).dblclick();
    await expect(
      page.getByText('Votre correction est partie chez NTanova. Rien à faire de votre côté.'),
    ).toBeVisible();
    await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '50'));
    expect((await lireEtat(page)).propositions).toHaveLength(1);

    // Le suivi : chez NTanova, la fiche inchangée, pas de deuxième formulaire.
    await expect(suivi(page).getByText('Chez NTanova · rien à faire')).toBeVisible();
    await expect(
      suivi(page).getByText('Le matin seulement → Le matin · L’après-midi'),
    ).toBeVisible();
    await expect(
      suivi(page).getByRole('list', { name: 'Où en est votre correction' }).getByRole('listitem'),
    ).toHaveText([/Envoyée.*fait/, /Relue par NTanova.*en cours/, /Sur votre page.*à venir/]);
    await expect(rubrique(page).getByText('Dans le catalogue : Le matin seulement.')).toBeVisible();
    await expect(envoyer(page)).toHaveCount(0);

    // Retirer, après confirmation : le formulaire revient, la correction passe dans l'historique.
    await suivi(page).getByRole('button', { name: 'Retirer ma proposition' }).click();
    await suivi(page).getByRole('button', { name: 'Oui, retirer' }).click();
    await expect(envoyer(page)).toBeVisible();
    await expect(
      page
        .getByRole('region', { name: 'Corrections précédentes' })
        .getByText(/^Retirée · envoyée le .* par vous$/),
    ).toBeVisible();
    expect(await violations(page)).toEqual([]);
  });

  test('une réponse perdue se rejoue sans doublon ; une page changée entre-temps se relit ; des entrées suspendues se disent', async ({
    page,
  }) => {
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test');
    await expect(rubrique(page)).toBeVisible();

    await page.evaluate(() => localStorage.setItem('ntanova-faux-ecole-perte', '1'));
    await page.getByRole('checkbox', { name: 'Le soir' }).check();
    await envoyer(page).click();
    await expect(
      page.getByText(/La réponse n’est pas arrivée : votre correction est peut-être déjà partie/),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Réessayer l’envoi' }).click();
    await expect(
      page.getByText('NTanova avait déjà reçu cette correction : elle n’est partie qu’une fois.'),
    ).toBeVisible();
    expect((await lireEtat(page)).propositions).toHaveLength(1);

    // NTanova retire la proposition (comme une relecture) et change les horaires de la fiche pendant que l'écran est ouvert.
    await suivi(page).getByRole('button', { name: 'Retirer ma proposition' }).click();
    await suivi(page).getByRole('button', { name: 'Oui, retirer' }).click();
    await expect(envoyer(page)).toBeVisible();
    await modifierEtat(
      page,
      `for (const p of Object.values(e.pages)) if (p.horaires.includes('matin')) Object.assign(p, { horaires: ['journee'], source: 'administration', ditLe: '2026-11-30' });`,
    );
    await page.getByRole('checkbox', { name: 'L’après-midi' }).check();
    await envoyer(page).click();
    await expect(
      page.getByText('La page a changé depuis votre lecture. Relisez-la avant d’envoyer.'),
    ).toBeVisible();
    await expect(rubrique(page).getByText('Dans le catalogue : Toute la journée.')).toBeVisible();
    // Le choix de la personne reste, pour comparer avec la fiche relue ; renvoyer part sur la nouvelle version.
    await expect(page.getByRole('checkbox', { name: 'L’après-midi' })).toBeChecked();
    expect((await lireEtat(page)).propositions).toHaveLength(1);

    // NTanova suspend les nouvelles entrées : l'écran le dit au retour.
    await modifierEtat(page, `e.entreesOuvertes = false;`);
    await page.getByRole('checkbox', { name: 'Le soir' }).check();
    await envoyer(page).click();
    await expect(
      page
        .getByText('NTanova a suspendu les nouvelles corrections pour le moment.', { exact: false })
        .first(),
    ).toBeVisible();
    await expect(envoyer(page)).toHaveCount(0);
  });

  test('plusieurs sites : choisir le site ; un accès retiré pendant la saisie n’envoie rien', async ({
    page,
  }) => {
    await accepter(page, JETONS_EXEMPLE.manguiers, 'directrice@exemple.test');
    const site = page.getByLabel('Le site');
    await expect(site.getByRole('option')).toHaveText([/Centre-ville/, /Mpita/]);
    await site.selectOption({ label: '[Exemple] Lycée les Manguiers · Mpita' });
    await expect(rubrique(page).getByText('Dans le catalogue : aucun horaire.')).toBeVisible();

    // NTanova retire l'accès pendant que la personne remplit : l'envoi est refusé, les accès se relisent.
    await page.getByRole('checkbox', { name: 'Le matin' }).check();
    await modifierEtat(page, `for (const m of e.mandats) m.statut = 'retire';`);
    await envoyer(page).click();
    await expect(
      page.getByText(/Votre accès ne permet plus de proposer une correction pour ce site/),
    ).toBeVisible();
    await expect(page.getByText(/Votre accès à .*Manguiers.* a pris fin/)).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Ma page' })).toHaveCount(0);
    expect((await lireEtat(page)).propositions ?? []).toHaveLength(0);
  });

  test('NTanova demande une précision, l’école répond, NTanova accepte ; « sur votre page » seulement quand la version est servie', async ({
    page,
    context,
  }) => {
    test.setTimeout(90_000);
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test');
    await page.getByRole('checkbox', { name: 'Le soir' }).check();
    await envoyer(page).click();
    await expect(suivi(page).getByText('Chez NTanova · rien à faire')).toBeVisible();

    // L'administration, dans un autre onglet : la file « À relire ».
    const admin = await context.newPage();
    await admin.goto('/admin/?scenario=admin#corrections');
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    const carteAdmin = admin.getByRole('article', { name: /Palmiers/ });
    await expect(
      carteAdmin.getByText('Horaires : Le matin seulement → Le matin · Le soir'),
    ).toBeVisible();
    await carteAdmin.getByRole('button', { name: 'Demander une précision' }).click();
    await carteAdmin.getByRole('button', { name: 'Envoyer la question' }).click();
    await expect(carteAdmin.getByText('Écris la phrase que l’école lira.')).toBeVisible();
    await carteAdmin
      .getByLabel('La question pour l’école')
      .fill('Le soir, est-ce pour les adultes ?');
    await carteAdmin.getByRole('button', { name: 'Envoyer la question' }).click();
    await expect(admin.getByText(/À reprendre · NTanova a une question\.$/)).toBeVisible();

    // L'école relit à son retour sur l'écran : la question, puis sa réponse ; la proposition ne change pas.
    await revenirSurLEcran(page);
    await expect(suivi(page).getByText('À reprendre · NTanova a une question')).toBeVisible();
    const echanges = suivi(page).getByRole('list', { name: 'Échanges avec NTanova' });
    await expect(echanges.getByText('« Le soir, est-ce pour les adultes ? »')).toBeVisible();
    await page.getByRole('button', { name: 'Répondre à NTanova' }).click();
    await expect(page.getByText('Écrivez votre réponse.')).toBeVisible();
    await page.getByLabel('Votre réponse à NTanova').fill('Oui, des cours du soir pour adultes.');
    await page.evaluate(() => localStorage.setItem('ntanova-faux-ecole-perte', '1'));
    await page.getByRole('button', { name: 'Répondre à NTanova' }).click();
    await page.getByRole('button', { name: 'Réessayer l’envoi' }).click();
    await expect(suivi(page).getByText('Chez NTanova · rien à faire')).toBeVisible();
    await expect(echanges.getByRole('listitem')).toHaveCount(2);
    await expect(suivi(page).getByText('Le matin seulement → Le matin · Le soir')).toBeVisible();
    expect((await lireEtat(page)).propositions).toHaveLength(1);

    // NTanova lit la réponse et accepte : la fiche change, la page publique pas encore.
    await admin.getByRole('tab', { name: 'À relire' }).click();
    await expect(carteAdmin.getByText('« Oui, des cours du soir pour adultes. »')).toBeVisible();
    await carteAdmin.getByRole('button', { name: 'Accepter' }).click();
    await expect(admin.getByText(/Acceptée · en attente de mise en ligne\.$/)).toBeVisible();
    await revenirSurLEcran(page);
    await expect(suivi(page).getByText('Acceptée · en attente de mise en ligne')).toBeVisible();
    await expect(
      suivi(page).getByRole('list', { name: 'Où en est votre correction' }).getByRole('listitem'),
    ).toHaveText([/Envoyée.*fait/, /Relue par NTanova.*fait/, /prochaine mise en ligne.*en cours/]);
    await expect(rubrique(page).getByText('Dans le catalogue : Le matin · Le soir.')).toBeVisible();

    // La construction a échoué : la page servie ne porte pas la version acceptée, rien ne passe « en ligne ».
    await admin.getByRole('tab', { name: 'À mettre en ligne' }).click();
    await expect(carteAdmin.getByText(/à mettre en ligne avant/)).toBeVisible();
    await carteAdmin.getByRole('button', { name: 'Constater la mise en ligne' }).click();
    await expect(
      admin.getByText('La page servie ne porte aucune version : pas encore en ligne.'),
    ).toBeVisible();
    await expect(carteAdmin).toBeVisible();

    // La mise en ligne suivante sert la version acceptée : le constat la met en ligne.
    await admin.evaluate(() => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
        propositions: { siteId: string; revisionAcceptee: string }[];
      };
      const p = e.propositions[0]!;
      localStorage.setItem(
        'ntanova-faux-ecole-servie',
        JSON.stringify({ [p.siteId]: p.revisionAcceptee }),
      );
    });
    await carteAdmin.getByRole('button', { name: 'Constater la mise en ligne' }).click();
    await expect(admin.getByText('La version acceptée est servie : en ligne.')).toBeVisible();
    await admin.getByRole('tab', { name: 'Traitées' }).click();
    await expect(carteAdmin.getByText(/Constatée en ligne le .*après l’acceptation/)).toBeVisible();

    await revenirSurLEcran(page);
    await expect(
      page
        .getByRole('region', { name: 'Corrections précédentes' })
        .getByText(/^Sur votre page · envoyée le /),
    ).toBeVisible();
    await expect(envoyer(page)).toBeVisible();
    expect(await violations(page)).toEqual([]);
  });

  test('NTanova refuse après un échange : le bandeau d’envoi part dès la question, la phrase du refus se lit dans l’historique, au retour et après reconnexion', async ({
    page,
    context,
  }) => {
    test.setTimeout(90_000);
    const bandeauEnvoi = page.getByText(
      'Votre correction est partie chez NTanova. Rien à faire de votre côté.',
    );
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test');
    await page.getByRole('checkbox', { name: 'Le soir' }).check();
    await envoyer(page).click();
    await expect(bandeauEnvoi).toBeVisible();

    const admin = await context.newPage();
    await admin.goto('/admin/?scenario=admin#corrections');
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    const carteAdmin = admin.getByRole('article', { name: /Palmiers/ });
    await carteAdmin.getByRole('button', { name: 'Demander une précision' }).click();
    await carteAdmin
      .getByLabel('La question pour l’école')
      .fill('Le soir, est-ce pour les adultes ?');
    await carteAdmin.getByRole('button', { name: 'Envoyer la question' }).click();
    await expect(admin.getByText(/À reprendre · NTanova a une question\.$/)).toBeVisible();

    // Le même onglet revient : la question remplace le bandeau d'envoi, qui ne revient pas après la réponse.
    await revenirSurLEcran(page);
    await expect(suivi(page).getByText('À reprendre · NTanova a une question')).toBeVisible();
    await expect(bandeauEnvoi).toHaveCount(0);
    await page.getByLabel('Votre réponse à NTanova').fill('Oui, des cours du soir pour adultes.');
    await page.getByRole('button', { name: 'Répondre à NTanova' }).click();
    await expect(suivi(page).getByText('Chez NTanova · rien à faire')).toBeVisible();
    await expect(bandeauEnvoi).toHaveCount(0);

    // NTanova refuse, avec la phrase que l'école lira (pas la question d'avant).
    await admin.getByRole('tab', { name: 'À relire' }).click();
    await expect(carteAdmin.getByText('« Oui, des cours du soir pour adultes. »')).toBeVisible();
    await carteAdmin.getByRole('button', { name: 'Refuser' }).click();
    await carteAdmin
      .getByLabel('Pourquoi, pour l’école')
      .fill('Les cours du soir ne figurent pas sur votre agrément.');
    await carteAdmin.getByRole('button', { name: 'Refuser' }).click();
    await expect(carteAdmin).toHaveCount(0);

    const historique = page.getByRole('region', { name: 'Corrections précédentes' });
    const refus = historique.getByRole('listitem').first();
    await revenirSurLEcran(page);
    await expect(refus.getByText(/^Non retenue · envoyée le .* par vous$/)).toBeVisible();
    await expect(
      refus.getByText('NTanova : « Les cours du soir ne figurent pas sur votre agrément. »'),
    ).toBeVisible();
    await expect(refus.getByText(/est-ce pour les adultes/)).toHaveCount(0);
    await expect(bandeauEnvoi).toHaveCount(0);
    await expect(envoyer(page)).toBeVisible();

    // Une nouvelle connexion relit la même phrase.
    await page.getByRole('button', { name: 'Se déconnecter' }).click();
    await expect(page.getByText('L’espace école est fermé sur cet appareil.')).toBeVisible();
    await continuer(page);
    await expect(
      refus.getByText('NTanova : « Les cours du soir ne figurent pas sur votre agrément. »'),
    ).toBeVisible();
    await expect(bandeauEnvoi).toHaveCount(0);
    expect(await violations(page)).toEqual([]);
  });
});
