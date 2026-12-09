// L'espace école (lot 1 SaaS, ticket 254, session école), sur le faux serveur : le lien d'invitation nominatif, la connexion,
// l'acceptation et la lecture des accès ; les refus (lien transféré, expiré, annulé, incomplet, inconnu, rejoué) ; le retrait
// pendant une session ouverte, fait depuis l'administration ; la règle du téléphone partagé (deux comptes successifs, les
// fiches du relais intactes, un autre onglet, le retour arrière, la coupure de réseau, la session expirée).
//
// Le faux serveur rejoue les règles de la base ; la VRAIE API (Auth, PostgREST, jetons, IndexedDB du client Supabase) est
// éprouvée par `outils/recette/exercice-session-ecole.mjs`, à la main, sur une pile éphémère.
import { expect, test, type BrowserContext, type Page } from '@playwright/test';
import { JETONS_EXEMPLE, etatInitial } from '../../src/infra/faux/espace-ecole';
import { BICALA, BICALA_PLATEAU, etatBicala } from '../../src/infra/faux/scenario-bicala';
import {
  accueilDe,
  allerA,
  choisirLeSite,
  ouvrirFiche,
  ouvrirMesAcces,
  ouvrirRubrique,
  selecteurEcole,
  seDeconnecter,
} from './aides';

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

const sansDebordement = async (page: Page) =>
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
    page.viewportSize()!.width,
  );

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
    // Ticket 291 : le site s'écrit comme partout ailleurs (« Site Centre »).
    await expect(apercu(page).getByText('Site Centre', { exact: true })).toBeVisible();
    await expect(apercu(page).getByText('Responsable')).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(0);
    await confirmer(page);

    expect(page.url()).not.toContain('invitation');
    expect(adresses.filter((a) => a.includes(JETONS_EXEMPLE.palmiers))).toEqual([]);

    await expect(page.getByText('Invitation acceptée')).toBeVisible();
    // Lot E : l'accès ouvert mène à l'Accueil de l'école ; la carte de l'accès est dans « Accès et options ».
    await expect(accueilDe(page, '[Exemple] École les Palmiers')).toBeVisible();
    await expect(page.locator('[data-compte]').first()).toContainText('directrice@exemple.test');
    await ouvrirMesAcces(page);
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

    // Recharger (F5) : le même compte et la même école restent dans l'onglet, sur « Accès et options », les données se relisent,
    // et l'invitation n'est plus dans l'adresse ni le stockage.
    await page.reload();
    await expect(page.getByRole('heading', { level: 1, name: 'Accès et options' })).toBeVisible();
    await expect(page.locator('[data-compte]').first()).toContainText('directrice@exemple.test');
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
    await expect(accueilDe(page, '[Exemple] École les Palmiers')).toBeVisible();

    // L'invitation a servi : la secrétaire qui l'ouvrirait encore n'obtient rien.
    await seDeconnecter(page);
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
      [JETONS_EXEMPLE.expiree, /elle a expiré, été annulée ou refusée/],
      [JETONS_EXEMPLE.annulee, /elle a expiré, été annulée ou refusée/],
      ['f'.repeat(64), /Cette invitation n’existe pas pour ce compte/],
    ] as const) {
      await accepter(page, jeton, 'directrice@exemple.test', { confirmer: false });
      await expect(page.getByText(phrase)).toBeVisible();
      await expect(page.getByRole('article')).toHaveCount(0);
      await seDeconnecter(page);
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

    // Une tierce personne connectée ne voit aucune invitation dans « Mon compte » (on quitte d'abord la session admin de l'appareil).
    await page.goto('/mon-compte/');
    await seDeconnecter(page);
    await compteGoogle(page, 'tiers@exemple.test');
    await continuer(page);
    await expect(
      page.getByRole('heading', { name: 'Votre compte NTanova est prêt' }),
    ).toBeVisible();
    await expect(page.getByRole('group', { name: /^Invitation : / })).toHaveCount(0);
    await seDeconnecter(page);

    // La personne invitée suit le courrier : « Mon compte », connectée avec l'adresse invitée (casse indifférente).
    await compteGoogle(page, 'responsable@exemple.test');
    await continuer(page);
    // L'invitation remonte en priorité dans « Invitations en attente ».
    const recues = page.getByRole('region', { name: 'Invitations en attente' });
    const sienne = recues.getByRole('group', { name: /^Invitation : .*Les Palmiers/ });
    await expect(sienne.getByText('Tient la page')).toBeVisible();
    await expect(sienne.getByText('Site 1', { exact: true })).toBeVisible();
    // Actualiser avant d'accepter : l'invitation est toujours là.
    await page.reload();
    await expect(sienne.getByText('Tient la page')).toBeVisible();
    await sienne.getByRole('button', { name: 'Accepter', exact: true }).click();
    await expect(
      page.getByText(/Invitation acceptée : votre accès à .*Les Palmiers/),
    ).toBeVisible();
    await expect(sienne).toHaveCount(0);
    // L'école se lit par son nom dans « Mes écoles », et le focus y est posé.
    const ecole = page
      .getByRole('region', { name: 'Mes écoles' })
      .getByRole('button', { name: /Les Palmiers · Site 1/ });
    await expect(ecole).toBeFocused();
    await page.reload();
    await expect(page.getByRole('group', { name: /^Invitation : / })).toHaveCount(0);
    await ecole.click();
    await expect(page).toHaveURL('/mon-ecole/');
    await ouvrirMesAcces(page);
    const palmiers = carte(page, /Les Palmiers/);
    await expect(palmiers).toBeVisible();
    await expect(palmiers.getByText('Tient la page')).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(1);

    // L'administration (fermée à la déconnexion de l'appareil puis rouverte sur la même fiche) rouvre « Accès de l'école ».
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

    // La directrice ouvre son invitation sur le même téléphone, puis se déconnecte (on quitte d'abord la session du relais).
    await page.goto('/mon-compte/');
    await seDeconnecter(page);
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test');
    await expect(accueilDe(page, '[Exemple] École les Palmiers')).toBeVisible();
    await seDeconnecter(page);
    await expect(page.getByText('Vous êtes déconnecté sur cet appareil.')).toBeVisible();
    await expect(page.getByText('directrice@exemple.test')).toHaveCount(0);
    await expect(page.getByRole('article')).toHaveCount(0);

    // La secrétaire, ensuite : son accès seulement.
    await accepter(page, JETONS_EXEMPLE.secretaire, 'secretaire@exemple.test');
    await expect(accueilDe(page, '[Exemple] Lycée les Manguiers')).toBeVisible();
    await ouvrirMesAcces(page);
    await expect(carte(page, /Lycée les Manguiers · Mpita/)).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(1);
    await expect(page.getByText(/Palmiers/)).toHaveCount(0);
    await seDeconnecter(page);

    // L'espace relais : déconnecté avec la session unique, sa fiche en brouillon reste intacte et revient à la reconnexion.
    expect(await fichesDuTelephone(page)).toEqual(['brouillon-du-relais']);
    await page.goto('/relais/');
    await compteGoogle(page, 'relais@exemple.test');
    await continuer(page);
    await expect(page.getByRole('heading', { name: /Bonjour/ })).toBeVisible();
    expect(await fichesDuTelephone(page)).toEqual(['brouillon-du-relais']);
  });

  test('un autre onglet partage la session ; une déconnexion ou une autre personne ferme l’onglet ouvert', async ({
    page,
    context,
  }) => {
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test');

    const autre = await context.newPage();
    await autre.goto('/mon-ecole/');
    await expect(accueilDe(autre, '[Exemple] École les Palmiers')).toBeVisible();
    // Se déconnecter dans un onglet ferme l'autre.
    await seDeconnecter(autre);
    await expect(page.getByText('La session a été fermée dans un autre onglet.')).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(0);

    // Une autre personne qui se connecte ailleurs sur l'appareil ferme l'onglet resté ouvert.
    await continuer(page);
    await expect(accueilDe(page, '[Exemple] École les Palmiers')).toBeVisible();
    await compteGoogle(autre, 'secretaire@exemple.test');
    await continuer(autre);
    await expect(vosAcces(autre)).toBeVisible();
    await expect(page.getByText(/Une autre personne s’est connectée/)).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(0);
    await expect(accueilDe(page, '[Exemple] École les Palmiers')).toHaveCount(0);
  });

  test('fermer puis rouvrir l’onglet garde la session ; déconnecter hors ligne efface la session', async ({
    page,
    context,
  }) => {
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test');
    await expect(accueilDe(page, '[Exemple] École les Palmiers')).toBeVisible();

    // Fermeture de l'onglet et réouverture : la session unique de l'appareil reste ouverte.
    await page.close();
    const reouvert = await context.newPage();
    await reouvert.goto('/mon-ecole/');
    await expect(accueilDe(reouvert, '[Exemple] École les Palmiers')).toBeVisible();

    // Déconnexion hors ligne : la session disparaît immédiatement, même après retour en ligne et F5.
    await context.setOffline(true);
    await seDeconnecter(reouvert);
    await expect(reouvert.getByText('Vous êtes déconnecté sur cet appareil.')).toBeVisible();
    await expect(reouvert.getByRole('article')).toHaveCount(0);
    await context.setOffline(false);
    await reouvert.reload();
    await expect(reouvert.getByRole('heading', { name: 'Accès des écoles' })).toBeVisible();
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
    await allerA(page, 'Ma page');
    await ouvrirRubrique(page, 'Horaires');
    await expect(page.getByRole('region', { name: 'Horaires' })).toBeVisible();

    const soir = page.getByRole('checkbox', { name: 'Le soir' });
    await soir.check();
    await context.setOffline(true);
    await revenirSurLEcran(page);
    await expect(
      page.getByText(/Pas de réseau : vos accès n’ont pas pu être vérifiés/),
    ).toBeVisible();
    await expect(page.getByText('Pas de réseau : votre page n’a pas pu être lue.')).toBeVisible();
    // Rien ne part : les gestes de « Accès et options » sont bloqués aussi.
    await ouvrirMesAcces(page);
    const palmiers = carte(page, /École les Palmiers/);
    await expect(palmiers.getByRole('button', { name: 'Ce que cet accès permet' })).toBeDisabled();
    // Reprise manuelle, depuis Ma page, lorsque la notification de retour du réseau ne parvient pas à l'écran.
    await allerA(page, 'Ma page');
    await page.evaluate(() =>
      window.addEventListener('online', (e) => e.stopImmediatePropagation(), {
        capture: true,
        once: true,
      }),
    );
    await context.setOffline(false);
    await page.getByRole('button', { name: 'Réessayer', exact: true }).click();
    await revenirSurLEcran(page);
    await expect(page.getByText(/Pas de réseau/)).toHaveCount(0);
    await ouvrirRubrique(page, 'Horaires');
    await expect(soir).toBeChecked();
    // La saisie commencée est gardée pour ce site, et l'Accueil le dit.
    await allerA(page, 'Accueil');
    await page.getByRole('button', { name: 'Reprendre ma correction' }).click();
    await expect(page.getByRole('region', { name: 'Horaires' })).toBeVisible();
    await expect(soir).toBeChecked();
    await ouvrirMesAcces(page);
    await expect(palmiers.getByRole('button', { name: 'Ce que cet accès permet' })).toBeEnabled();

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
    // Lot E : l'Accueil propose un seul geste, « Gérer ma page ».
    await page.getByRole('button', { name: 'Gérer ma page' }).click();
    await expect(page.getByRole('heading', { level: 1, name: 'Ma page' })).toBeFocused();
    // Lot 3 : « Ma page » s'ouvre sur la vue d'ensemble (la version publiée s'y lit), puis la rubrique.
    await expect(rubrique(page).getByRole('definition')).toHaveText('Le matin seulement');
    await ouvrirRubrique(page, 'Horaires');
    await expect(rubrique(page).getByText(/^Dits par l’école le /)).toBeVisible();
    // La fiche que lisent les familles, sur l'origine de production, quelle que soit la correction en cours.
    await expect(rubrique(page).getByRole('link', { name: /Voir ma page/ })).toHaveAttribute(
      'href',
      'https://ntanova.com/ecoles/482913/',
    );

    // Rien ne change : rien ne part, et l'écran le dit.
    await envoyer(page).click();
    await expect(
      page.getByText('Rien ne change : ces horaires sont déjà enregistrés dans le catalogue.'),
    ).toBeVisible();

    // Un double appui, avec un réseau lent : une seule proposition.
    await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '600'));
    await page.getByRole('checkbox', { name: 'L’après-midi' }).check();
    await envoyer(page).dblclick();
    await expect(page.getByText(/^Envoyée à NTanova pour relecture\./)).toBeVisible();
    await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '50'));
    expect((await lireEtat(page)).propositions).toHaveLength(1);
    // On reste sur Ma page : la fiche inchangée, pas de deuxième formulaire.
    await expect(
      rubrique(page).getByText('Enregistrés au catalogue : Le matin seulement.'),
    ).toBeVisible();
    await expect(envoyer(page)).toHaveCount(0);

    // « Suivre ma correction » mène au Suivi : chez NTanova.
    await page.getByRole('button', { name: 'Suivre ma correction' }).click();
    await expect(page.getByRole('heading', { level: 1, name: 'Suivi' })).toBeFocused();
    await expect(suivi(page).getByText('Chez NTanova · rien à faire')).toBeVisible();
    await expect(
      suivi(page).getByText('Le matin seulement → Le matin · L’après-midi'),
    ).toBeVisible();
    await expect(
      suivi(page).getByRole('list', { name: 'Où en est votre correction' }).getByRole('listitem'),
    ).toHaveText([/Envoyée.*fait/, /Relue par NTanova.*en cours/, /Sur votre page.*à venir/]);

    // Retirer, après confirmation : la correction passe dans l'historique, le formulaire revient sur Ma page.
    await suivi(page).getByRole('button', { name: 'Retirer ma proposition' }).click();
    await suivi(page).getByRole('button', { name: 'Oui, retirer' }).click();
    await expect(
      page
        .getByRole('region', { name: 'Corrections précédentes' })
        .getByText(/^Retirée · envoyée le .* par vous$/),
    ).toBeVisible();
    await page
      .getByRole('region', { name: 'Vos corrections' })
      .getByRole('button', { name: 'Gérer ma page' })
      .click();
    await ouvrirRubrique(page, 'Horaires');
    await expect(envoyer(page)).toBeVisible();
    await sansDebordement(page);
    expect(await violations(page)).toEqual([]);
  });

  test('une réponse perdue se rejoue sans doublon ; une page changée entre-temps se relit ; des entrées suspendues se disent', async ({
    page,
  }) => {
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test');
    await allerA(page, 'Ma page');
    await ouvrirRubrique(page, 'Horaires');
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

    // La personne retire sa proposition (au Suivi), puis NTanova change les horaires pendant que l'écran est ouvert.
    await allerA(page, 'Suivi');
    await suivi(page).getByRole('button', { name: 'Retirer ma proposition' }).click();
    await suivi(page).getByRole('button', { name: 'Oui, retirer' }).click();
    await allerA(page, 'Ma page');
    await ouvrirRubrique(page, 'Horaires');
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
    await expect(
      rubrique(page).getByText('Enregistrés au catalogue : Toute la journée.'),
    ).toBeVisible();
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
    await allerA(page, 'Ma page');
    await selecteurEcole(page).click();
    await expect(
      page.getByRole('group', { name: 'Mes écoles et sites' }).getByRole('button'),
    ).toHaveText([/Centre-ville/, /Mpita/]);
    await choisirLeSite(page, /Mpita/);
    await ouvrirRubrique(page, 'Horaires');
    await expect(
      rubrique(page).getByText('Enregistrés au catalogue : aucun horaire.'),
    ).toBeVisible();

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

  test('NTanova demande une précision, l’école répond, NTanova accepte ; « sur votre page » seulement quand la version est servie en production ; puis remplacée', async ({
    page,
    context,
  }) => {
    test.setTimeout(90_000);
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test');
    await allerA(page, 'Ma page');
    await ouvrirRubrique(page, 'Horaires');
    await page.getByRole('checkbox', { name: 'Le soir' }).check();
    await envoyer(page).click();
    await allerA(page, 'Suivi');
    await expect(suivi(page).getByText('Chez NTanova · rien à faire')).toBeVisible();

    // L'administration, dans un autre onglet : la file « À relire » (session déjà ouverte).
    const admin = await context.newPage();
    await admin.goto('/admin/?scenario=admin#corrections');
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
    await expect(suivi(page).getByText('À vous de répondre')).toBeVisible();
    await expect(suivi(page)).toHaveAttribute('data-qui-agit', 'ecole');
    // Lot E : la destination « Suivi » le signale, aux deux largeurs.
    await expect(
      page
        .getByRole('navigation', { name: 'Mon école' })
        .getByRole('link', { name: /^Suivi.*1 question de NTanova/ }),
    ).toBeVisible();
    const echanges = suivi(page).getByRole('list', { name: 'Échanges avec NTanova' });
    await expect(echanges.getByText('« Le soir, est-ce pour les adultes ? »')).toBeVisible();
    await page.getByRole('button', { name: 'Répondre à NTanova' }).click();
    await expect(page.getByText('Écrivez votre réponse.')).toBeVisible();
    await page.getByLabel('Votre réponse à NTanova').fill('Oui, des cours du soir pour adultes.');
    await page.evaluate(() => localStorage.setItem('ntanova-faux-ecole-perte', '1'));
    await page.getByRole('button', { name: 'Répondre à NTanova' }).click();
    await page.getByRole('button', { name: 'Réessayer l’envoi' }).click();
    await expect(
      suivi(page).getByText('Votre réponse est partie. NTanova relit votre correction.'),
    ).toBeVisible();
    await expect(echanges.getByRole('listitem')).toHaveCount(2);
    await expect(suivi(page).getByText('Le matin seulement → Le matin · Le soir')).toBeVisible();
    expect((await lireEtat(page)).propositions).toHaveLength(1);

    // NTanova lit la réponse et accepte : la fiche change, la page publique pas encore.
    await admin.getByRole('tab', { name: 'À relire' }).click();
    await expect(carteAdmin.getByText('« Oui, des cours du soir pour adultes. »')).toBeVisible();
    await carteAdmin.getByRole('button', { name: 'Accepter' }).click();
    await expect(admin.getByText(/Acceptée · en attente de mise en ligne\.$/)).toBeVisible();
    // Lot D : la phrase reste exacte entre l'acceptation, la construction et le constat ; aucune page à ouvrir encore.
    const enAttente = suivi(page).getByText(
      'Horaires acceptés. NTanova doit encore confirmer leur mise en ligne.',
    );
    const pagePublique = suivi(page).getByRole('link', { name: /^Voir ma page/ });
    await revenirSurLEcran(page);
    await expect(enAttente).toBeVisible();
    await expect(suivi(page)).toHaveAttribute('data-qui-agit', 'ntanova');
    await expect(
      suivi(page).getByRole('list', { name: 'Où en est votre correction' }).getByRole('listitem'),
    ).toHaveText([
      /Envoyée.*fait/,
      /Relue par NTanova.*fait/,
      /Mise en ligne à confirmer par NTanova.*en cours/,
    ]);
    await expect(pagePublique).toHaveCount(0);
    await allerA(page, 'Ma page');
    await ouvrirRubrique(page, 'Horaires');
    await expect(
      rubrique(page).getByText('Enregistrés au catalogue : Le matin · Le soir.'),
    ).toBeVisible();
    await allerA(page, 'Suivi');

    // La construction a échoué : la page servie ne porte pas la version acceptée, rien ne passe « en ligne ».
    await admin.getByRole('tab', { name: 'À mettre en ligne' }).click();
    await expect(carteAdmin.getByText(/^Acceptée le .* à mettre en ligne avant/)).toBeVisible();
    await expect(carteAdmin.getByRole('definition').filter({ hasText: 'non relevé' })).toHaveCount(
      2,
    );
    await carteAdmin.getByRole('button', { name: 'Constater la mise en ligne' }).click();
    await expect(
      admin.getByText('La page servie ne porte aucune version : pas encore en ligne.'),
    ).toBeVisible();
    await expect(carteAdmin).toBeVisible();

    // La version acceptée n'est servie que sur l'essai : la base refuse un constat ailleurs qu'à l'adresse de production.
    await admin.evaluate(() => {
      localStorage.setItem('ntanova-faux-ecole-origine', 'https://ntanova.com');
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
    await expect(
      carteAdmin.getByText(
        /^Le constat se lit à l’adresse publique de la fiche \(https:\/\/ntanova\.com\//,
      ),
    ).toBeVisible();
    await expect(carteAdmin).toBeVisible();
    await revenirSurLEcran(page);
    await expect(enAttente).toBeVisible();
    await expect(pagePublique).toHaveCount(0);
    await admin.evaluate(() => localStorage.removeItem('ntanova-faux-ecole-origine'));

    // La production sert la version acceptée : le constat la met en ligne, avec le moment de la construction lue.
    await admin.evaluate(() =>
      localStorage.setItem('ntanova-faux-ecole-construite', new Date().toISOString()),
    );
    await carteAdmin.getByRole('button', { name: 'Constater la mise en ligne' }).click();
    await expect(
      admin.getByText(/^La version acceptée est servie : en ligne\. Page servie construite le /),
    ).toBeVisible();
    await admin.getByRole('tab', { name: 'Traitées' }).click();
    await expect(carteAdmin.getByText(/Constatée en ligne le .*après l’acceptation/)).toBeVisible();
    const mesures = carteAdmin.getByRole('definition');
    await expect(carteAdmin.getByRole('term')).toHaveText([
      'Envoi → acceptation',
      'Acceptation → construction',
      'Construction → constat',
    ]);
    await expect(mesures.filter({ hasText: 'non relevé' })).toHaveCount(0);

    // L'école lit que ses horaires sont sur la page, et ouvre la fiche de PRODUCTION par son lien court (l'origine vient
    // de `site`, astro.config.mjs : même une construction d'essai y mène).
    await revenirSurLEcran(page);
    await expect(suivi(page).getByText('Vos horaires sont sur votre page.')).toBeVisible();
    await expect(suivi(page)).toHaveAttribute('data-qui-agit', 'personne');
    await expect(pagePublique).toHaveAttribute('href', 'https://ntanova.com/ecoles/482913/');
    await allerA(page, 'Ma page');
    await ouvrirRubrique(page, 'Horaires');
    await expect(envoyer(page)).toBeVisible();
    // Personne n'avait commencé de saisie : les cases reprennent les horaires acceptés, pas ceux d'avant l'envoi.
    await expect(page.getByRole('checkbox', { name: 'Le matin' })).toBeChecked();
    await expect(page.getByRole('checkbox', { name: 'Le soir' })).toBeChecked();
    expect(await violations(page)).toEqual([]);
    await allerA(page, 'Suivi');

    // Une fiche retirée de la publication après le constat : la date du constat, l'état d'aujourd'hui, aucun lien.
    await modifierEtat(page, `e.sites[0].publie = false;`);
    await revenirSurLEcran(page);
    await expect(
      suivi(page).getByText(
        /^NTanova a confirmé la mise en ligne des horaires le .+\. Votre page est actuellement retirée\.$/,
      ),
    ).toBeVisible();
    await expect(suivi(page).getByText('Vos horaires sont sur votre page.')).toHaveCount(0);
    await expect(pagePublique).toHaveCount(0);
    await modifierEtat(page, `e.sites[0].publie = true;`);

    // Une correction acceptée, puis une saisie de NTanova servie à sa place : « Remplacée », sans lien.
    await revenirSurLEcran(page);
    await allerA(page, 'Ma page');
    await ouvrirRubrique(page, 'Horaires');
    await page.getByRole('checkbox', { name: 'L’après-midi' }).check();
    await envoyer(page).click();
    await expect(page.getByText(/^Envoyée à NTanova pour relecture\./)).toBeVisible();
    await admin.getByRole('tab', { name: 'À relire' }).click();
    await carteAdmin.getByRole('button', { name: 'Accepter' }).click();
    await expect(admin.getByText(/Acceptée · en attente de mise en ligne\.$/)).toBeVisible();
    await admin.evaluate(() => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
        propositions: { siteId: string }[];
        pages: Record<string, { revision: string }>;
      };
      const site = e.propositions[0]!.siteId;
      e.pages[site]!.revision = crypto.randomUUID();
      localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
      localStorage.setItem(
        'ntanova-faux-ecole-servie',
        JSON.stringify({ [site]: e.pages[site]!.revision }),
      );
    });
    await admin.getByRole('tab', { name: 'À mettre en ligne' }).click();
    await carteAdmin.getByRole('button', { name: 'Constater la mise en ligne' }).click();
    await expect(admin.getByText(/^Une version plus récente est servie à sa place/)).toBeVisible();
    await revenirSurLEcran(page);
    await allerA(page, 'Suivi');
    await expect(suivi(page).getByText('Remplacée', { exact: true })).toBeVisible();
    await expect(
      suivi(page).getByText(
        'Une version plus récente des horaires a été mise en ligne à sa place.',
      ),
    ).toBeVisible();
    await expect(pagePublique).toHaveCount(0);
    await expect(
      page
        .getByRole('region', { name: 'Corrections précédentes' })
        .getByText(/^Sur votre page · envoyée le /),
    ).toBeVisible();

    // Une saisie en cours quand la fiche change : elle reste, et l'écran dit que la fiche a changé.
    await allerA(page, 'Ma page');
    await ouvrirRubrique(page, 'Horaires');
    await page.getByRole('checkbox', { name: 'Le matin' }).uncheck();
    await modifierEtat(page, `for (const p of Object.values(e.pages)) p.horaires = ['journee'];`);
    await revenirSurLEcran(page);
    await expect(
      rubrique(page).getByText('Enregistrés au catalogue : Toute la journée.'),
    ).toBeVisible();
    await expect(
      page.getByText(
        /^Votre page a changé pendant votre saisie : dans le catalogue, Toute la journée\./,
      ),
    ).toBeVisible();
    await expect(page.getByRole('checkbox', { name: 'Le matin' })).not.toBeChecked();
    await expect(page.getByRole('checkbox', { name: 'Le soir' })).toBeChecked();
    await expect(page.getByRole('checkbox', { name: 'Toute la journée' })).not.toBeChecked();
  });

  test('NTanova refuse après un échange : « envoyée » part dès la question, la phrase du refus reste suivie en haut, au retour et après reconnexion', async ({
    page,
    context,
  }) => {
    test.setTimeout(90_000);
    const bandeauEnvoi = page.getByText('Envoyée à NTanova pour relecture.');
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test');
    await allerA(page, 'Ma page');
    await ouvrirRubrique(page, 'Horaires');
    await page.getByRole('checkbox', { name: 'Le soir' }).check();
    await envoyer(page).click();
    await expect(bandeauEnvoi).toBeVisible();

    const admin = await context.newPage();
    await admin.goto('/admin/?scenario=admin#corrections');
    const carteAdmin = admin.getByRole('article', { name: /Palmiers/ });
    await carteAdmin.getByRole('button', { name: 'Demander une précision' }).click();
    await carteAdmin
      .getByLabel('La question pour l’école')
      .fill('Le soir, est-ce pour les adultes ?');
    await carteAdmin.getByRole('button', { name: 'Envoyer la question' }).click();
    await expect(admin.getByText(/À reprendre · NTanova a une question\.$/)).toBeVisible();

    // Le même onglet revient : la question remplace le bandeau d'envoi, qui ne revient pas après la réponse. Ma page
    // mène à la réponse.
    await revenirSurLEcran(page);
    await expect(bandeauEnvoi).toHaveCount(0);
    await page
      .getByRole('region', { name: 'Correction en cours' })
      .getByRole('button', { name: 'Répondre à NTanova' })
      .click();
    await expect(suivi(page).getByText('À vous de répondre')).toBeVisible();
    await page.getByLabel('Votre réponse à NTanova').fill('Oui, des cours du soir pour adultes.');
    await page.getByRole('button', { name: 'Répondre à NTanova' }).click();
    await expect(suivi(page).getByText('Chez NTanova · rien à faire')).toBeVisible();
    await expect(
      suivi(page).getByText('Votre réponse est partie. NTanova relit votre correction.'),
    ).toBeVisible();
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

    // Lot D : la dernière correction tranchée reste suivie en haut, avec le motif de NTanova ; le formulaire revient.
    const refus = suivi(page);
    await revenirSurLEcran(page);
    await expect(refus.getByText('Non retenue', { exact: true })).toBeVisible();
    await expect(refus).toHaveAttribute('data-qui-agit', 'personne');
    await expect(
      refus.getByRole('list', { name: 'Échanges avec NTanova' }).getByRole('listitem').last(),
    ).toContainText('« Les cours du soir ne figurent pas sur votre agrément. »');
    await expect(refus.getByRole('link', { name: /^Voir ma page/ })).toHaveCount(0);
    await expect(page.getByRole('region', { name: 'Corrections précédentes' })).toHaveCount(0);
    await expect(bandeauEnvoi).toHaveCount(0);
    await allerA(page, 'Ma page');
    await ouvrirRubrique(page, 'Horaires');
    await expect(envoyer(page)).toBeVisible();

    // Une nouvelle connexion relit la même phrase.
    await seDeconnecter(page);
    await expect(page.getByText('Vous êtes déconnecté sur cet appareil.')).toBeVisible();
    await continuer(page);
    await allerA(page, 'Suivi');
    await expect(refus).toContainText('« Les cours du soir ne figurent pas sur votre agrément. »');
    await expect(bandeauEnvoi).toHaveCount(0);
    expect(await violations(page)).toEqual([]);
  });
});

// Lot B des retours du 03/12 : refuser une invitation, quitter une école. Le faux serveur rejoue les règles de
// `20261203230000_refus_et_depart_ecole.sql` ; la vraie API : `outils/recette/exercice-refus-depart.mjs`.
test.describe('refuser une invitation, quitter une école (lot B)', () => {
  // Dans « Mes espaces » de Mon compte comme dans « Invitations reçues » de Mon école : le même groupe.
  const recue = (page: Page, nom: string) =>
    page.getByRole('group', { name: `Invitation : ${nom}` });
  const perdreLaProchaineReponse = (page: Page) =>
    page.evaluate(() => localStorage.setItem('ntanova-faux-ecole-perte', '1'));

  test('refuser depuis Mon compte (réponse perdue puis rejouée) et depuis un lien ; un refus ne s’accepte plus', async ({
    page,
  }) => {
    await page.goto('/mon-compte/');
    await compteGoogle(page, 'directrice@exemple.test');
    await continuer(page);
    const palmiers = recue(page, '[Exemple] École les Palmiers');
    await expect(palmiers.getByRole('button', { name: 'Accepter', exact: true })).toBeVisible();

    // Refuser se confirme ; « Garder l'invitation » ne fait rien.
    await palmiers.getByRole('button', { name: 'Refuser', exact: true }).click();
    const confirmation = page.getByRole('group', {
      name: 'Refuser l’invitation de [Exemple] École les Palmiers ?',
    });
    await expect(confirmation.getByText('Aucune explication n’est demandée')).toBeVisible();
    await confirmation.getByRole('button', { name: 'Garder l’invitation' }).click();
    await expect(confirmation).toHaveCount(0);
    await expect(palmiers).toBeVisible();

    // Le refus est reçu mais la réponse se perd : l'écran le dit, on rejoue, un seul refus.
    await palmiers.getByRole('button', { name: 'Refuser', exact: true }).click();
    await perdreLaProchaineReponse(page);
    await confirmation.getByRole('button', { name: 'Oui, refuser' }).click();
    await expect(
      confirmation.getByText(/Pas de réseau : la réponse n’est pas arrivée/),
    ).toBeVisible();
    await confirmation.getByRole('button', { name: 'Réessayer le refus' }).click();
    await expect(
      page.getByText(
        'Invitation de [Exemple] École les Palmiers refusée. NTanova en est informée ; aucun accès n’est ouvert.',
      ),
    ).toBeVisible();
    await expect(palmiers).toHaveCount(0);
    await expect(recue(page, '[Exemple] Lycée les Manguiers')).toBeVisible();
    await page.reload();
    await expect(recue(page, '[Exemple] Lycée les Manguiers')).toBeVisible();
    await expect(recue(page, '[Exemple] École les Palmiers')).toHaveCount(0);
    await sansDebordement(page);
    expect(
      await page.evaluate(
        () =>
          (
            JSON.parse(localStorage.getItem('ntanova-faux-ecole')!) as {
              journal: { action: string }[];
            }
          ).journal.filter((j) => j.action === 'invitation_refusee').length,
      ),
    ).toBe(1);

    // Le lien de l'invitation refusée n'ouvre plus rien.
    await seDeconnecter(page);
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test', { confirmer: false });
    await expect(page.getByText(/elle a expiré, été annulée ou refusée/)).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(0);
    await seDeconnecter(page);

    // Le lien de secours montre « Refuser » à côté d'« Accepter ».
    await accepter(page, JETONS_EXEMPLE.secretaire, 'secretaire@exemple.test', {
      confirmer: false,
    });
    await apercu(page).getByRole('button', { name: 'Refuser', exact: true }).click();
    await page
      .getByRole('group', { name: 'Refuser l’invitation de [Exemple] Lycée les Manguiers ?' })
      .getByRole('button', { name: 'Oui, refuser' })
      .click();
    await expect(
      page.getByText(/Invitation de \[Exemple\] Lycée les Manguiers refusée/),
    ).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(0);
    await page.goto(`/mon-ecole/#invitation=${JETONS_EXEMPLE.secretaire}`);
    await expect(page.getByText(/elle a expiré, été annulée ou refusée/)).toBeVisible();
    await sansDebordement(page);
    expect(await violations(page)).toEqual([]);
  });

  test('quitter une école retire tous ses accès, suspendu compris ; l’autre école reste ; Mon compte et 1 280 px', async ({
    page,
  }) => {
    // Une deuxième invitation aux Manguiers (Mpita), pour deux accès dans le même établissement.
    const etat = etatInitial();
    etat.invitations.push({
      ...etat.invitations[4]!,
      id: 'i-mpita',
      jeton: '9'.repeat(64),
      email: 'directrice@exemple.test',
    });
    await page.goto('/mon-compte/');
    await page.evaluate((e) => localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e)), etat);
    await compteGoogle(page, 'directrice@exemple.test');
    await continuer(page);
    await expect(recue(page, '[Exemple] École les Palmiers')).toBeVisible();
    const accepterRecue = async (nom: string, reste: number) => {
      await recue(page, nom).first().getByRole('button', { name: 'Accepter', exact: true }).click();
      await expect(recue(page, nom)).toHaveCount(reste);
    };
    await accepterRecue('[Exemple] École les Palmiers', 0);
    await accepterRecue('[Exemple] Lycée les Manguiers', 1);
    await accepterRecue('[Exemple] Lycée les Manguiers', 0);
    // NTanova suspend l'accès de Mpita.
    await page.evaluate(() => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole')!) as {
        mandats: { site: string | null; statut: string }[];
      };
      e.mandats.find((m) => m.site === 'Mpita')!.statut = 'suspendu';
      localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
    });

    await page.goto('/mon-ecole/');
    await ouvrirMesAcces(page);
    await expect(page.getByRole('article')).toHaveCount(3);
    await page
      .getByRole('button', { name: 'Quitter cette école : [Exemple] Lycée les Manguiers' })
      .click();
    const confirmation = page.getByRole('group', {
      name: 'Quitter [Exemple] Lycée les Manguiers ?',
    });
    const retires = confirmation.getByRole('list', { name: 'Accès qui seront retirés' });
    await expect(retires.getByRole('listitem')).toHaveCount(2);
    await expect(retires.getByText('Tout l’établissement · Responsable')).toBeVisible();
    await expect(
      retires.getByText('Site Mpita · Tient la page · suspendu par NTanova'),
    ).toBeVisible();
    await expect(confirmation.getByText(/corrections déjà envoyées restent relues/)).toBeVisible();
    await sansDebordement(page);
    await confirmation.getByRole('button', { name: 'Garder mon accès' }).click();
    await expect(page.getByRole('article')).toHaveCount(3);

    // Reçu, réponse perdue : on rejoue, un seul départ.
    await page
      .getByRole('button', { name: 'Quitter cette école : [Exemple] Lycée les Manguiers' })
      .click();
    await perdreLaProchaineReponse(page);
    await confirmation.getByRole('button', { name: 'Quitter cette école' }).click();
    await expect(confirmation.getByText(/Pas de réseau/)).toBeVisible();
    await confirmation.getByRole('button', { name: 'Quitter cette école' }).click();
    await expect(
      page.getByText(
        'Vous avez quitté [Exemple] Lycée les Manguiers. Votre compte NTanova et vos autres écoles restent disponibles.',
      ),
    ).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(1);
    await expect(carte(page, /École les Palmiers/)).toBeVisible();
    expect(
      await page.evaluate(
        () =>
          (
            JSON.parse(localStorage.getItem('ntanova-faux-ecole')!) as {
              journal: { action: string }[];
            }
          ).journal.filter((j) => j.action === 'mandat_quitte').length,
      ),
    ).toBe(2);
    expect(await violations(page)).toEqual([]);

    // L'invitation acceptée ne rouvre pas l'accès quitté.
    await page.goto(`/mon-ecole/#invitation=${JETONS_EXEMPLE.manguiers}`);
    await expect(page.getByText(/elle a déjà servi/)).toBeVisible();
    await expect(page.getByRole('article')).toHaveCount(1);

    // Mon compte, sur ordinateur : « Mes écoles » ne garde que les Palmiers, qu'on peut quitter depuis ses options.
    await page.setViewportSize({ width: 1280, height: 800 });
    await page.goto('/mon-compte/');
    const ecoles = page.getByRole('region', { name: 'Mes écoles' });
    await expect(
      ecoles.getByRole('heading', { level: 3, name: '[Exemple] École les Palmiers' }),
    ).toBeVisible();
    await expect(ecoles.getByText('[Exemple] Lycée les Manguiers')).toHaveCount(0);
    await ecoles.getByRole('button', { name: 'Options pour [Exemple] École les Palmiers' }).click();
    await ecoles
      .getByRole('menuitem', { name: 'Quitter cette école : [Exemple] École les Palmiers' })
      .click();
    await page
      .getByRole('dialog', { name: 'Quitter [Exemple] École les Palmiers ?' })
      .getByRole('button', { name: 'Quitter cette école' })
      .click();
    await expect(page.getByText(/Vous avez quitté \[Exemple\] École les Palmiers/)).toBeVisible();
    await expect(page.getByRole('region', { name: 'Mes écoles' })).toHaveCount(0);
    await expect(page.getByText('Votre compte NTanova est prêt')).toBeVisible();
    await sansDebordement(page);
  });

  test('l’administration voit « Refusée par le destinataire », le départ et l’école à reprendre ; elle note la reprise', async ({
    page,
    context,
  }) => {
    test.setTimeout(90_000);
    // Deux invitations sur le site 1 des Palmiers du scénario de l'administration : une responsable, un refus.
    const PALMIERS_ADMIN = '51000000-0000-4000-8000-000000000001';
    const etat = etatInitial();
    const site = {
      id: PALMIERS_ADMIN,
      etablissementId: PALMIERS_ADMIN,
      etablissement: 'Complexe scolaire Les Palmiers',
      site: 'Site 1',
      actif: true,
    };
    etat.sites.push(site);
    for (const [id, email, role] of [
      ['i-resp', 'responsable@exemple.test', 'responsable'],
      ['i-refus', 'refus@exemple.test', 'tient_la_page'],
    ] as const)
      etat.invitations.push({
        ...etat.invitations[0]!,
        id,
        jeton: (id === 'i-resp' ? '7' : '8').repeat(64),
        email,
        role,
        etablissementId: site.etablissementId,
        etablissement: site.etablissement,
        siteId: site.id,
        site: site.site,
      });
    const admin = await context.newPage();
    await admin.goto('/admin/?scenario=admin#ecoles');
    await admin.evaluate(
      (e) => localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e)),
      etat,
    );
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    await expect(admin.getByRole('heading', { name: 'Écoles', level: 1 })).toBeAttached();
    await ouvrirFiche(admin.getByRole('row', { name: /Site 1/ }).first());
    const ouvrirAcces = async () => {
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
    };
    await ouvrirAcces();
    const tiroir = admin.getByRole('dialog', { name: /Accès de l’école/ });
    await expect(tiroir.getByText('Aucun accès ouvert pour cet établissement.')).toBeVisible();

    await page.goto('/mon-compte/');
    await seDeconnecter(page);
    await compteGoogle(page, 'refus@exemple.test');
    await continuer(page);
    const invitation = page
      .getByRole('region', { name: 'Invitations en attente' })
      .getByRole('group', { name: /^Invitation : / });
    await invitation.getByRole('button', { name: 'Refuser', exact: true }).click();
    await page
      .getByRole('group', { name: /^Refuser l’invitation de / })
      .getByRole('button', { name: 'Oui, refuser' })
      .click();
    await expect(page.getByText(/refusée\. NTanova en est informée/)).toBeVisible();
    await seDeconnecter(page);

    await compteGoogle(page, 'responsable@exemple.test');
    await continuer(page);
    await invitation.getByRole('button', { name: 'Accepter', exact: true }).click();
    await expect(page.getByText(/Invitation acceptée/)).toBeVisible();
    const ecoles = page.getByRole('region', { name: 'Mes écoles' });
    await ecoles.getByRole('button', { name: /^Options pour / }).click();
    await ecoles.getByRole('menuitem', { name: /^Quitter cette école : / }).click();
    await page
      .getByRole('dialog', { name: /^Quitter .* \?$/ })
      .getByRole('button', { name: 'Quitter cette école' })
      .click();
    await expect(page.getByText(/^Vous avez quitté /)).toBeVisible();

    // L'administration (rouverte sur la même fiche après le changement de compte) rouvre « Accès de l'école ».
    await ouvrirAcces();
    await tiroir.getByRole('button', { name: 'Actualiser' }).click();
    await expect(tiroir.getByText('École à reprendre.', { exact: true })).toBeVisible();
    await expect(
      tiroir.getByText(/Le dernier responsable \(.*\) a quitté l’école le/),
    ).toBeVisible();
    await tiroir.getByText(/^Invitations closes/).click();
    await expect(
      tiroir.getByRole('listitem').filter({ hasText: 'refus@exemple.test' }),
    ).toContainText('Refusée par le destinataire');
    await expect(tiroir.getByRole('button', { name: /Renvoyer le courrier/ })).toHaveCount(0);
    await tiroir.getByText(/^Historique/).click();
    await expect(tiroir.getByText('Accès quitté par la personne')).toBeVisible();

    // « Aujourd'hui » le signale aussi.
    await admin.evaluate(() => (location.hash = '#accueil'));
    await expect(
      admin.getByText(/: le dernier responsable est parti, vérifie le prochain contact/),
    ).toBeVisible();

    // Noter la reprise sans inviter : le signalement se ferme.
    await admin.evaluate(() => (location.hash = '#ecoles'));
    await ouvrirFiche(admin.getByRole('row', { name: /Site 1/ }).first());
    await ouvrirAcces();
    await tiroir.getByRole('button', { name: 'Noter la reprise sans inviter' }).click();
    await tiroir
      .getByLabel('Comment l’école a été reprise')
      .fill('Exemple : appel à la direction, nouveau contact à inviter');
    await tiroir.getByRole('button', { name: 'Noter la reprise', exact: true }).click();
    await expect(tiroir.getByText('École à reprendre.', { exact: true })).toHaveCount(0);
    expect(await violations(page)).toEqual([]);
    expect(await violations(admin)).toEqual([]);
  });
});

// Lot E (03/12) : le cadre de Mon école (barre du bas au téléphone, volet à l'ordinateur) et ses trois destinations, sur
// le scénario fictif « Bicala School » (deux sites, Plateau et Moungali).
test.describe('Mon école : Accueil, Ma page, Suivi (lot E)', () => {
  test('deux sites : une saisie gardée par site, la dernière action au-dessus de la barre, puis 1 280 px', async ({
    page,
  }) => {
    await page.goto('/mon-compte/?scenario=bicala');
    await continuer(page);
    await page
      .getByRole('region', { name: 'Invitations en attente' })
      .getByRole('button', { name: 'Accepter', exact: true })
      .click();
    await page
      .getByRole('region', { name: 'Mes écoles' })
      .getByRole('button', { name: /Bicala School · Plateau/ })
      .click();
    await expect(page).toHaveURL('/mon-ecole/');

    // L'Accueil : le site, un seul geste principal, la barre du bas sur l'Accueil.
    await expect(accueilDe(page, '[Exemple] Bicala School')).toBeVisible();
    const barre = page.getByRole('navigation', { name: 'Mon école' });
    await expect(barre.getByRole('link')).toHaveText(['Accueil', 'Ma page', 'Suivi']);
    await expect(barre.getByRole('link', { name: 'Accueil' })).toHaveAttribute(
      'aria-current',
      'page',
    );
    await expect(
      page.getByRole('main').getByRole('button', { name: /ma page|correction|NTanova/ }),
    ).toHaveCount(1);
    await expect(selecteurEcole(page)).toHaveAttribute('aria-label', /Plateau/);

    // Une saisie sur Plateau ; changer de site la garde, et la liste le dit.
    await allerA(page, 'Ma page');
    await ouvrirRubrique(page, 'Horaires');
    const soir = page.getByRole('checkbox', { name: 'Le soir' });
    await soir.check();
    await choisirLeSite(page, /Moungali/);
    await expect(
      page
        .getByRole('region', { name: 'Horaires' })
        .getByText('Enregistrés au catalogue : Toute la journée.'),
    ).toBeVisible();
    await expect(page.getByRole('checkbox', { name: 'Toute la journée' })).toBeChecked();
    await expect(soir).not.toBeChecked();
    await selecteurEcole(page).click();
    await expect(
      page
        .getByRole('group', { name: 'Mes écoles et sites' })
        .getByRole('button', { name: /Plateau\s+correction commencée/ }),
    ).toHaveCount(1);
    await choisirLeSite(page, /Plateau/);
    await expect(soir).toBeChecked();
    await expect(page.getByRole('checkbox', { name: 'Le matin' })).toBeChecked();

    // La dernière action de la page se lit au-dessus de la barre du bas, sans rien masquer.
    const envoyer = page.getByRole('button', { name: 'Envoyer à NTanova' });
    await envoyer.scrollIntoViewIfNeeded();
    await page.evaluate(() => scrollTo({ top: document.documentElement.scrollHeight }));
    const bas = (await envoyer.boundingBox())!;
    const haut = (await barre.boundingBox())!;
    expect(bas.y + bas.height).toBeLessThanOrEqual(haut.y);
    await sansDebordement(page);

    // L'Accueil propose de reprendre la correction commencée.
    await allerA(page, 'Accueil');
    await expect(page.getByRole('button', { name: 'Reprendre ma correction' })).toBeVisible();

    // 1 280 px : le volet gauche remplace la barre du bas ; Mes accès est dans le menu du compte, en pied de volet.
    await page.setViewportSize({ width: 1280, height: 800 });
    await expect(barre.getByRole('link')).toHaveText(['Accueil', 'Ma page', 'Suivi']);
    expect((await barre.boundingBox())!.x).toBeLessThan(260);
    await expect(page.getByRole('button', { name: /^Compte et accès/ })).toBeVisible();
    await ouvrirMesAcces(page);
    await expect(page.getByRole('article', { name: /Bicala School/ })).toBeVisible();
    await sansDebordement(page);
    await allerA(page, 'Ma page');
    await ouvrirRubrique(page, 'Horaires');
    await expect(soir).toBeChecked();
    expect(await violations(page)).toEqual([]);
  });

  test('le cadre : l’Accueil puis le module « Gérer la page », le sélecteur d’école, le menu du compte (Mon profil, Mes accès, Se déconnecter) ; 360 puis 1 280 px', async ({
    page,
  }) => {
    await page.goto('/mon-compte/?scenario=bicala');
    await continuer(page);
    await page
      .getByRole('region', { name: 'Invitations en attente' })
      .getByRole('button', { name: 'Accepter', exact: true })
      .click();
    await page
      .getByRole('region', { name: 'Mes écoles' })
      .getByRole('button', { name: /Bicala School · Plateau/ })
      .click();
    await expect(accueilDe(page, '[Exemple] Bicala School')).toBeVisible();

    for (const largeur of [360, 1280]) {
      await page.setViewportSize({ width: largeur, height: largeur === 360 ? 640 : 800 });
      const bureau = largeur === 1280;

      // Le module : un titre de groupe, ses sous-entrées ; rien d'autre (aucune fonction promise).
      const module = page.getByRole('group', { name: 'Gérer la page' });
      if (bureau) {
        await expect(module.getByRole('link')).toHaveText(['Ma page', 'Suivi']);
        await expect(page.getByRole('group', { name: 'Gérer la page' })).toHaveCount(1);
      } else await expect(module).toBeHidden();

      // Le sélecteur : le nom de l'école et le site ; la liste groupée par établissement, le site courant marqué.
      const selecteur = selecteurEcole(page);
      await expect(selecteur).toHaveAttribute('aria-expanded', 'false');
      await selecteur.click();
      const liste = page.getByRole('group', { name: 'Mes écoles et sites' });
      await expect(liste.getByRole('button', { name: /Plateau/ })).toHaveAttribute(
        'aria-current',
        'true',
      );
      await expect(liste.getByRole('button', { name: /Moungali/ })).not.toHaveAttribute(
        'aria-current',
        'true',
      );
      for (const b of await liste.getByRole('button').all())
        expect((await b.boundingBox())!.height).toBeGreaterThanOrEqual(44);
      await page.keyboard.press('Escape');
      await expect(selecteur).toHaveAttribute('aria-expanded', 'false');
      await expect(selecteur).toBeFocused();

      // Le compte : un seul menu, trois gestes, « Mon profil » mène à #profil.
      const compte = page.getByRole('button', { name: /^Compte et accès/ });
      expect((await compte.boundingBox())!.height).toBeGreaterThanOrEqual(40);
      await compte.click();
      await expect(page.getByRole('link', { name: 'Mon profil' })).toHaveAttribute(
        'href',
        '#profil',
      );
      await expect(page.getByRole('link', { name: 'Accès et options', exact: true })).toBeVisible();
      await expect(page.getByRole('button', { name: /^Se déconnecter/ })).toBeVisible();
      await page.getByRole('link', { name: 'Mon profil' }).click();
      await expect(page).toHaveURL('/mon-ecole/#profil');
      await expect(compte).toHaveAttribute('aria-expanded', 'false');
      await sansDebordement(page);
      await allerA(page, 'Accueil');
    }
    expect(await violations(page)).toEqual([]);
  });

  test('un seul site : le bandeau dit l’école et le site, pas de sélecteur ; 360 puis 1 280 px', async ({
    page,
  }) => {
    // Plateau seul (l'invitation pour Moungali attend) : rien à choisir.
    await page.goto('/mon-compte/?scenario=bicala-second-site');
    await continuer(page);
    await page
      .getByRole('region', { name: 'Mes écoles' })
      .getByRole('button', { name: /Bicala School · Plateau/ })
      .click();
    const titre = accueilDe(page, '[Exemple] Bicala School · Site Plateau');
    await expect(titre).toHaveCount(1);
    for (const largeur of [360, 1280]) {
      await page.setViewportSize({ width: largeur, height: largeur === 360 ? 640 : 800 });
      await expect(selecteurEcole(page)).toHaveCount(0);
      if (largeur === 360) {
        await expect(page.locator('[data-contexte-telephone] [data-ecole-ouverte]')).toBeVisible();
        expect((await titre.boundingBox())?.height).toBeLessThanOrEqual(1);
      } else expect((await titre.boundingBox())?.height).toBeGreaterThan(20);
      await sansDebordement(page);
    }
  });

  test('revue du fondateur : enregistrés au catalogue ou publiés sur la fiche, fiche retirée ou jamais publiée, titre du téléphone ; une correction à revérifier mène au suivi ; 360 puis 1 280 px', async ({
    page,
  }) => {
    await page.goto('/mon-compte/?scenario=bicala');
    await continuer(page);
    await page
      .getByRole('region', { name: 'Invitations en attente' })
      .getByRole('button', { name: 'Accepter', exact: true })
      .click();
    await page
      .getByRole('region', { name: 'Mes écoles' })
      .getByRole('button', { name: /Bicala School · Plateau/ })
      .click();
    await expect(accueilDe(page, '[Exemple] Bicala School')).toBeVisible();

    const ecrire = async (code: string) => {
      await page.evaluate(
        ([c, site, ecole]) => {
          const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as Record<
            string,
            unknown
          >;
          new Function('e', 'PLATEAU', 'BICALA', c)(e, site, ecole);
          localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
        },
        [code, BICALA_PLATEAU, BICALA] as const,
      );
      await revenirSurLEcran(page);
    };
    const accueil = page.getByRole('region', { name: 'Vos horaires' });
    const horaires = page.getByRole('region', { name: 'Horaires' });
    // Ticket 291 : l'Accueil dit « Voir la page publique » (en haut) ; la rubrique garde « Voir ma page ».
    const fichePubliqueAccueil = page.getByRole('link', { name: /Voir la page publique/ });
    const fiche = page.getByRole('link', { name: /Voir ma page/ });
    const titre = accueilDe(page, '[Exemple] Bicala School · Site Plateau');
    const bandeau = page.locator('[data-contexte-telephone] [data-ecole-ouverte]');
    /** L'Accueil puis Ma page disent la même chose : le catalogue, puis la fiche publique ; à 360 puis 1 280 px. */
    const lire = async (
      catalogue: string,
      liste: string,
      fichePublique: string | RegExp,
      lien: 0 | 1,
    ) => {
      for (const largeur of [360, 1280]) {
        await page.setViewportSize({ width: largeur, height: largeur === 360 ? 640 : 800 });
        await allerA(page, 'Accueil');
        await expect(accueil.getByRole('term')).toHaveText([
          'Enregistrés au catalogue',
          'Sur votre page',
        ]);
        await expect(accueil.getByRole('definition')).toHaveText([catalogue, fichePublique]);
        await expect(fichePubliqueAccueil).toHaveCount(lien);
        await allerA(page, 'Ma page');
        await ouvrirRubrique(page, 'Horaires');
        await expect(horaires.getByText(`Enregistrés au catalogue : ${liste}`)).toBeVisible();
        await expect(horaires.getByText(fichePublique)).toBeVisible();
        await expect(fiche).toHaveCount(lien);
      }
    };

    // Consigne du fondateur : au téléphone, le bandeau dit l'école et le site ; le grand titre ne les répète plus à
    // l'écran, il reste lu en entier. À 1 280 px, rien ne change. Deux sites (Plateau, Moungali) : le sélecteur reste.
    for (const largeur of [360, 1280]) {
      await page.setViewportSize({ width: largeur, height: largeur === 360 ? 640 : 800 });
      await allerA(page, 'Accueil');
      await expect(titre).toHaveCount(1);
      await expect(selecteurEcole(page)).toHaveAttribute('aria-label', /Plateau/);
      const boite = await titre.boundingBox();
      if (largeur === 360) {
        await expect(bandeau).toContainText('[Exemple] Bicala School');
        await expect(bandeau.locator('[data-site-ouvert]')).toHaveText('Site Plateau');
        expect(boite?.height).toBeLessThanOrEqual(1);
        await expect(
          page.getByRole('main').getByText('Site Plateau', { exact: true }),
        ).toBeHidden();
      } else {
        await expect(bandeau).toBeHidden();
        expect(boite?.height).toBeGreaterThan(20);
        await expect(
          page.getByRole('main').getByText('Site Plateau', { exact: true }),
        ).toBeVisible();
      }
    }

    // Rien de suivi : le catalogue ; la fiche existe, sans constat : l'ouvrir pour vérifier ; son lien.
    await lire(
      'Le matin seulement',
      'Le matin seulement.',
      'Ouvrez votre page pour vérifier les horaires affichés.',
      1,
    );

    // Acceptée par NTanova : au catalogue, pas encore constatée sur la fiche.
    await ecrire(`
      const maintenant = new Date().toISOString();
      e.propositions = [{ id: 'p-bicala-1', siteId: PLATEAU, etablissementId: BICALA, auteur: 'x', base: '',
        depart: ['matin'], propose: ['matin', 'soir'], statut: 'acceptee', envoyeeLe: maintenant,
        changeeLe: maintenant, message: null, version: 2, dialogue: [], accepteeLe: maintenant }];
      e.pages[PLATEAU].horaires = ['matin', 'soir'];
    `);
    await lire(
      'Le matin · Le soir',
      'Le matin · Le soir.',
      'Horaires acceptés. NTanova doit encore confirmer leur mise en ligne : votre page peut montrer les anciens.',
      1,
    );

    // Constatée en ligne : les familles voient ces horaires sur la fiche, avec la date du constat.
    await ecrire(`
      e.propositions[0].statut = 'en_ligne';
      e.propositions[0].enLigneLe = new Date().toISOString();
    `);
    await lire(
      'Le matin · Le soir',
      'Le matin · Le soir.',
      /^Les familles voient ces horaires sur votre page : NTanova a constaté leur mise en ligne le .+\.$/,
      1,
    );

    // La fiche est retirée : les horaires restent au catalogue, aucune fiche n'est visible des familles, aucun lien.
    await ecrire(`e.sites.find((s) => s.id === PLATEAU).publie = false;`);
    await lire(
      'Le matin · Le soir',
      'Le matin · Le soir.',
      /^Votre page n’est pas visible des familles\. NTanova a confirmé la mise en ligne des horaires le .+\. Votre page est actuellement retirée\.$/,
      0,
    );

    // Jamais publiée, rien de constaté : les horaires restent au catalogue, aucun lien.
    await ecrire(`e.propositions = [];`);
    await lire(
      'Le matin · Le soir',
      'Le matin · Le soir.',
      'Votre page n’est pas visible des familles : ces horaires restent dans le catalogue.',
      0,
    );

    // Une correction renvoyée « à revérifier » : pas de nouvel envoi, « Suivre ma correction » à la place du formulaire.
    await ecrire(`
      e.sites.find((s) => s.id === PLATEAU).publie = true;
      const plusTard = new Date(Date.now() + 1000).toISOString();
      e.propositions.push({ id: 'p-bicala-2', siteId: PLATEAU, etablissementId: BICALA, auteur: 'x', base: '',
        depart: ['matin', 'soir'], propose: ['journee'], statut: 'a_reverifier', envoyeeLe: plusTard,
        changeeLe: plusTard, message: null, version: 1, dialogue: [] });
    `);
    const enCours = page.getByRole('region', { name: 'Correction en cours' });
    for (const largeur of [360, 1280]) {
      await page.setViewportSize({ width: largeur, height: largeur === 360 ? 640 : 800 });
      await allerA(page, 'Accueil');
      await expect(
        page.getByRole('main').getByRole('button', { name: 'Suivre ma correction' }),
      ).toBeVisible();
      await allerA(page, 'Ma page');
      await ouvrirRubrique(page, 'Horaires');
      await expect(page.getByRole('button', { name: 'Envoyer à NTanova' })).toHaveCount(0);
      await expect(
        page.getByRole('group', { name: 'Corriger les horaires de ce site' }),
      ).toHaveCount(0);
      await expect(enCours.getByRole('button', { name: 'Suivre ma correction' })).toBeVisible();
      await sansDebordement(page);
    }
    await enCours.getByRole('button', { name: 'Suivre ma correction' }).click();
    await expect(page.getByRole('heading', { level: 1, name: 'Suivi' })).toBeFocused();
    expect(await violations(page)).toEqual([]);
  });
});

// Lot B de Mon école (05/12) : « Quelle école, quel site ? » et l'Accueil des planches `Cn-p2-*`, sur le scénario fictif
// `bicala-deux-ecoles` (deux écoles, trois sites : Plateau responsable, Moungali et Loandjili « tient la page »).
test.describe('Mon école : choisir le site et l’Accueil (lot B)', () => {
  test('trois sites : l’Accueil, ses actions réelles, le choix du site avec son rôle, la saisie gardée par site, F5, retour du navigateur et aller-retour vers Mon compte ; 360 puis 1 280 px', async ({
    page,
  }) => {
    await page.goto('/mon-compte/?scenario=bicala-deux-ecoles');
    await continuer(page);
    await page
      .getByRole('region', { name: 'Mes écoles' })
      .getByRole('button', { name: /Bicala School · Plateau/ })
      .click();
    await expect(page).toHaveURL('/mon-ecole/');

    // L'Accueil : un bonjour, deux actions vraies (jamais frais, présentation ni photo, non modifiables ici).
    const accueil = accueilDe(page, '[Exemple] Bicala School');
    await expect(accueil).toBeVisible();
    await expect(page.getByRole('heading', { level: 2, name: 'Bonjour Awa' })).toBeVisible();
    const main = page.getByRole('main');
    await expect(main.getByRole('button', { name: /^Vérifiez vos/ })).toHaveText([
      /Vérifiez vos horaires/,
      /Vérifiez vos équipements et services/,
    ]);
    await expect(main.getByText(/frais|présentation|photo de l’entrée/i)).toHaveCount(0);
    // Rien n'est publié sans constat : la fiche de Plateau a un numéro, le lien existe (ticket 291 : en haut de l'Accueil).
    await expect(main.getByRole('link', { name: /Voir la page publique/ })).toHaveCount(1);
    await main.getByRole('button', { name: 'Copier le lien' }).click();
    await expect(main.getByRole('status').filter({ hasText: /copié|impossible/ })).toBeVisible();
    await expect(main.getByText('Aucune correction en cours.')).toBeVisible();

    // « Vérifiez vos équipements » ouvre la rubrique ; le retour du navigateur ramène à l'Accueil.
    await main.getByRole('button', { name: /^Vérifiez vos équipements/ }).click();
    await expect(page).toHaveURL('/mon-ecole/#page');
    await expect(
      page.getByRole('heading', { level: 2, name: 'Équipements et services' }),
    ).toBeVisible();
    await page.goBack();
    await expect(page).toHaveURL(/\/mon-ecole\/(#accueil)?$/);
    await expect(main.getByRole('button', { name: /^Vérifiez vos horaires/ })).toBeVisible();

    // Une saisie d'horaires sur Plateau, puis « Voir le suivi » et retour.
    await main.getByRole('button', { name: /^Vérifiez vos horaires/ }).click();
    await page.getByRole('checkbox', { name: 'Le soir' }).check();
    await allerA(page, 'Accueil');
    await expect(page.getByRole('button', { name: 'Reprendre ma correction' })).toBeVisible();
    await main.getByRole('button', { name: 'Voir le suivi' }).click();
    await expect(page.getByRole('heading', { level: 1, name: 'Suivi' })).toBeFocused();
    await page.goBack();

    for (const largeur of [360, 1280]) {
      await page.setViewportSize({ width: largeur, height: largeur === 360 ? 640 : 800 });
      await allerA(page, 'Accueil');
      await sansDebordement(page);
    }

    // « Quelle école, quel site ? » : deux écoles, trois sites, le rôle de chaque site, la saisie de Plateau gardée.
    await selecteurEcole(page).click();
    await page
      .getByRole('group', { name: 'Mes écoles et sites' })
      .getByRole('link', { name: 'Toutes mes écoles et mes rôles' })
      .click();
    await expect(page).toHaveURL('/mon-ecole/#choisir');
    await expect(
      page.getByRole('heading', { level: 1, name: 'Quelle école, quel site ?' }),
    ).toBeFocused();
    await expect(main.getByRole('heading', { level: 2 })).toHaveText([
      '[Exemple] Bicala School',
      '[Exemple] Complexe scolaire Les Flamboyants',
    ]);
    const sites = main.getByRole('listitem').getByRole('button');
    await expect(sites).toHaveCount(3);
    await expect(sites.nth(0)).toContainText('Site Plateau');
    await expect(sites.nth(0)).toContainText('Responsable');
    await expect(sites.nth(0)).toHaveAttribute('aria-current', 'true');
    await expect(sites.nth(1)).toContainText('Tient la page');
    await expect(sites.nth(2)).toContainText('Site Loandjili');
    await expect(sites.nth(2)).toContainText('Tient la page');
    for (const b of await sites.all())
      expect((await b.boundingBox())!.height).toBeGreaterThanOrEqual(44);
    await expect(
      main.getByRole('link', { name: 'Demander un accès à une autre école' }),
    ).toHaveAttribute('href', /\/contact\//);
    await sansDebordement(page);

    // Loandjili : l'Accueil de l'autre école, ses horaires à elle ; F5 garde le site et la destination.
    await sites.nth(2).click();
    await expect(page).toHaveURL('/mon-ecole/#accueil');
    await expect(accueilDe(page, '[Exemple] Complexe scolaire Les Flamboyants')).toBeVisible();
    await expect(main.getByRole('button', { name: /^Vérifiez vos horaires/ })).toContainText(
      'Le matin · Le soir',
    );
    // La saisie de Plateau, laissée là, se dit sur son site depuis l'écran de choix.
    await selecteurEcole(page).click();
    await page
      .getByRole('group', { name: 'Mes écoles et sites' })
      .getByRole('link', { name: 'Toutes mes écoles et mes rôles' })
      .click();
    await expect(main.getByRole('listitem').getByRole('button').nth(0)).toContainText(
      'Responsable · correction commencée',
    );
    await expect(main.getByRole('listitem').getByRole('button').nth(2)).toHaveAttribute(
      'aria-current',
      'true',
    );
    await page.goBack();

    await page.reload();
    await expect(accueilDe(page, '[Exemple] Complexe scolaire Les Flamboyants')).toBeVisible();
    await expect(selecteurEcole(page)).toHaveAttribute('aria-label', /Loandjili/);

    // Aller-retour vers Mon compte : même site, même destination.
    await allerA(page, 'Suivi');
    await page.goto('/mon-compte/');
    await expect(page.getByRole('region', { name: 'Mes écoles' })).toBeVisible();
    await page.goto('/mon-ecole/');
    await expect(page.getByRole('heading', { level: 1, name: 'Suivi' })).toBeVisible();
    await expect(selecteurEcole(page)).toHaveAttribute('aria-label', /Loandjili/);

    // Retour sur Plateau : l'actualisation a vidé la saisie (mémoire de l'onglet seulement), jamais le site ni la page.
    await choisirLeSite(page, /Plateau/);
    await allerA(page, 'Ma page');
    await ouvrirRubrique(page, 'Horaires');
    await expect(page.getByRole('checkbox', { name: 'Le soir' })).not.toBeChecked();
    expect(await violations(page)).toEqual([]);
  });
});

// Lot C1 de Mon école (05/12, repris le même jour) : « Ma page », la page comme un parent la voit (planches
// `Cn-p2-editeur-*`), d'après la version publiée (projection publique, lue avec les droits d'un visiteur). Le scénario
// `bicala-deux-ecoles` porte trois sites : Plateau (primaire, fiche non confirmée), Moungali (rien de publié), Loandjili
// (supérieur, fiche confirmée). Les deux rubriques à circuit gardent leurs parcours, éprouvés plus haut et dans
// `ma-page-equipements.spec.ts` (acceptation puis constat par l'administration, pour les équipements).
test.describe('Mon école : Ma page bloc par bloc (lot C1)', () => {
  test('trois sites : l’école reconnue au premier écran, « Modifier » seulement là où un circuit existe, A servi pendant que B attend sa mise en ligne, Contact pour le reste, panne de la lecture publique ; 375 puis 1 280 px', async ({
    page,
  }) => {
    await page.goto('/mon-compte/?scenario=bicala-deux-ecoles');
    await continuer(page);
    await page
      .getByRole('region', { name: 'Mes écoles' })
      .getByRole('button', { name: /Bicala School · Plateau/ })
      .click();
    await page.setViewportSize({ width: 375, height: 812 });
    await page.getByRole('button', { name: 'Gérer ma page' }).click();
    await expect(page.getByRole('heading', { level: 1, name: /^Ma page/ })).toBeFocused();
    const main = page.getByRole('main');
    const bloc = (titre: string) => main.getByRole('region', { name: titre, exact: true });
    const commandes = main.getByRole('region', { name: 'Ma page en ligne' });
    const horaires = bloc('Horaires');
    const ecrire = async (code: string) => {
      await page.evaluate((c) => {
        const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as unknown;
        new Function('e', c)(e);
        localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
      }, code);
      await revenirSurLEcran(page);
    };

    // 1. Le premier écran : la couverture (l'enseigne servie), le rond aux initiales, le nom et le site, les trois commandes
    // compactes, puis le début d'une rubrique, au-dessus de la barre du bas.
    await expect(main.locator('[data-en-tete-page] img').first()).toHaveAttribute(
      'src',
      /^\/photos\/.+\.webp$/,
    );
    await expect(main.locator('[data-rond-ecole]')).toHaveText('BS');
    await expect(
      main.getByRole('heading', { level: 2, name: '[Exemple] Bicala School' }),
    ).toBeVisible();
    // Le site et son lieu portent le même nom : un seul « Plateau ».
    await expect(main.getByText('Site Plateau', { exact: true })).toBeVisible();
    const barre = (await page.getByRole('navigation', { name: 'Mon école' }).boundingBox())!;
    for (const geste of [
      commandes.getByRole('link', { name: /^Voir ma page/ }),
      commandes.getByRole('button', { name: 'Copier le lien de ma page' }),
      commandes.getByRole('button', { name: 'Suivi', exact: true }),
      main.getByRole('heading', { level: 3, name: 'Nom et identité' }),
    ])
      expect((await geste.boundingBox())!.y + 44).toBeLessThan(barre.y);

    // 2. L'ordre des planches ; l'admission n'existe pas hors du supérieur ; les commandes proposées selon le profil.
    const titres = await main.getByRole('heading', { level: 3 }).allTextContents();
    const titresDuSocle: (string | RegExp)[] = [
      'Nom et identité',
      'Mot de la direction',
      /^Frais(?: de scolarité)?$/,
      'Contact et inscriptions',
      'Horaires',
      /^Niveaux(?: et formations|, langues et séries)$/,
      'Équipements et services',
      'Adresse, repère et carte',
      'Logo, couverture et photos',
      /^Nouvelles(?: de l’école)?$/,
    ];
    const positions = titresDuSocle.map((attendu) =>
      titres.findIndex((titre) =>
        typeof attendu === 'string' ? titre === attendu : attendu.test(titre),
      ),
    );
    expect(positions.every((position) => position >= 0)).toBe(true);
    expect(positions).toEqual([...positions].sort((a, b) => a - b));
    // L’admission reste une rubrique du supérieur, jamais une commande générique pour le primaire.
    expect(titres).not.toContain('Admission');
    await expect(main.getByRole('button', { name: 'Modifier le nom' })).toBeVisible();
    await expect(main.locator('[data-action="ouvrir-identite"]')).toBeVisible();
    await expect(main.locator('[data-action="ouvrir-localisation"]')).toBeVisible();
    await expect(main.locator('[data-action="ouvrir-images"]')).toBeVisible();
    await expect(
      main.getByRole('button', { name: 'Modifier : le contact et les inscriptions' }),
    ).toBeVisible();
    await expect(main.getByRole('button', { name: 'Modifier : les horaires' })).toBeVisible();
    await expect(
      main.getByRole('button', { name: 'Modifier : les équipements et services' }),
    ).toBeVisible();
    // Le mot de la direction d'une fiche non confirmée n'est pas « publié » : les familles ne le voient pas. Lot C2-a : un
    // accès limité au site le lit sans pouvoir le proposer (« Lire », jamais « Modifier »).
    await expect(bloc('Mot de la direction')).toContainText('Absent');
    await expect(bloc('Mot de la direction')).toContainText(
      'Votre page n’est pas confirmée par la direction : le mot de la direction n’y paraît pas.',
    );
    await expect(
      bloc('Mot de la direction').getByRole('button', { name: 'Lire : le mot de la direction' }),
    ).toBeVisible();
    const blocFrais = bloc('Frais de scolarité');
    await expect(blocFrais).toContainText('Publié');
    await expect(blocFrais).toContainText('2 lignes de frais');
    await expect(
      blocFrais.getByRole('button', { name: /^Modifier : frais de scolarité/ }),
    ).toBeVisible();
    // Ce que lisent les familles : lu sur la page servie.
    await expect(horaires.getByRole('term')).toHaveText('Sur votre page');
    await expect(horaires.getByRole('definition')).toHaveText('Le matin seulement');
    await sansDebordement(page);

    // 3. Trois valeurs distinctes. A est servie ; NTanova enregistre C au catalogue sans reconstruire le site ; l'école
    // propose B (sur C) et NTanova l'accepte. Les familles lisent toujours A : jamais C n'est donné pour la page.
    await ecrire(`
      const site = e.sites.find((s) => s.numeroPublic === '731406');
      e.pages[site.id].horaires = ['apres_midi'];
    `);
    await expect(horaires.getByText('Mise à jour du site à venir', { exact: true })).toBeVisible();
    await expect(horaires.getByRole('term')).toHaveText([
      'Sur votre page',
      'Enregistré par NTanova, à la prochaine mise à jour du site',
    ]);
    await expect(horaires.getByRole('definition')).toHaveText([
      'Le matin seulement',
      'L’après-midi seulement',
    ]);

    await ouvrirRubrique(page, 'Horaires');
    await expect(page.getByRole('checkbox', { name: 'L’après-midi' })).toBeChecked();
    await page.getByRole('checkbox', { name: 'Le soir' }).check();
    await page.getByRole('button', { name: 'Envoyer à NTanova' }).click();
    await page.getByRole('button', { name: 'Toutes les rubriques' }).click();
    await expect(horaires.getByText('Correction proposée', { exact: true })).toBeVisible();
    await expect(horaires.getByRole('definition')).toHaveText([
      'Le matin seulement',
      'L’après-midi seulement',
    ]);
    await expect(horaires.locator('[data-correction]')).toHaveText(
      'Correction proposée, chez NTanovaL’après-midi · Le soir',
    );
    await expect(
      commandes.getByRole('button', { name: 'Suivi : suivre ma correction' }),
    ).toBeVisible();

    // NTanova accepte B : le catalogue (la projection) porte B ; la page servie, pas encore reconstruite, montre A.
    await ecrire(`
      const p = e.propositions.find((x) => x.statut === 'envoyee');
      p.statut = 'acceptee'; p.accepteeLe = new Date().toISOString(); p.version += 1;
      e.pages[p.siteId].horaires = p.propose;
    `);
    await expect(
      horaires.getByText('Acceptée, en attente de mise en ligne', { exact: true }),
    ).toBeVisible();
    await expect(horaires.getByRole('term')).toHaveText('Sur votre page');
    await expect(horaires.getByRole('definition')).toHaveText('Le matin seulement');
    await expect(horaires.locator('[data-correction]')).toHaveText(
      'Acceptée par NTanova, attend sa mise en ligneL’après-midi · Le soir',
    );
    await expect(horaires).not.toContainText('L’après-midi seulement');
    await expect(
      horaires.getByRole('button', { name: 'Voir ma correction : les horaires' }),
    ).toBeVisible();
    await sansDebordement(page);

    // La page servie ne se lit pas : Ma page le dit, garde B en attente et le suivi.
    await page.evaluate(() => localStorage.setItem('ntanova-faux-ecole-panne', 'servie'));
    await revenirSurLEcran(page);
    await expect(horaires.locator('[data-avertissement-page]')).toHaveText(
      'Votre page en ligne ne se lit pas pour le moment : ce que voient les familles n’est pas confirmé.',
    );
    await expect(horaires.getByRole('term')).toHaveCount(0);
    await expect(horaires.locator('[data-correction]')).toContainText('L’après-midi · Le soir');
    await expect(
      commandes.getByRole('button', { name: 'Suivi : suivre ma correction' }),
    ).toBeVisible();
    await page.evaluate(() => localStorage.removeItem('ntanova-faux-ecole-panne'));

    // Le site est reconstruit et NTanova constate : B est sur la page servie.
    await ecrire(`
      const p = e.propositions.find((x) => x.statut === 'acceptee');
      p.statut = 'en_ligne'; p.enLigneLe = new Date().toISOString();
      localStorage.removeItem('ntanova-faux-ecole-page-servie');
    `);
    await expect(horaires.getByText('Sur votre page', { exact: true }).first()).toBeVisible();
    await expect(horaires.getByRole('term')).toHaveText('Sur votre page');
    await expect(horaires.getByRole('definition')).toHaveText('L’après-midi · Le soir');
    await expect(horaires.locator('[data-correction]')).toHaveCount(0);
    await expect(horaires.locator('[data-avertissement-page]')).toHaveCount(0);
    await expect(horaires.getByRole('button', { name: 'Modifier : les horaires' })).toBeVisible();

    // 4. Moungali : rien de publié ; l'en-tête et chaque bloc restent reconnaissables, sans contenu inventé ; « Modifier »
    // reste ; « Mettre à jour cette fiche » n'a pas de sens.
    await choisirLeSite(page, /Moungali/);
    await allerA(page, 'Ma page');
    await expect(main.locator('[data-sans-couverture]')).toHaveText('Pas encore de page publiée');
    await expect(main.locator('[data-rond-ecole]')).toHaveText('BS');
    await expect(commandes.getByRole('link', { name: /^Voir ma page/ })).toHaveCount(0);
    await expect(commandes).toContainText(
      'La page de ce site n’est pas encore visible des familles.',
    );
    await expect(bloc('Frais de scolarité')).toContainText('À compléter');
    await expect(bloc('Frais de scolarité')).toContainText('Aucun frais publié');
    await expect(horaires).toContainText('Pas encore sur votre page');
    await expect(horaires.getByRole('button', { name: 'Modifier : les horaires' })).toBeVisible();
    await expect(bloc('Nom et identité').getByRole('button', { name: /Modifier/ })).toBeVisible();
    await expect(
      bloc('Adresse, repère et carte').getByRole('button', { name: /Modifier/ }),
    ).toBeVisible();
    await expect(
      bloc('Logo, couverture et photos').getByRole('button', { name: /Modifier/ }),
    ).toBeVisible();
    await sansDebordement(page);

    // Loandjili (supérieur, fiche confirmée) : le logo et la couverture servis, l'admission, le mot servi, les frais
    // rattachés aux formations ; à 1 280 px, deux colonnes.
    await choisirLeSite(page, /Loandjili/);
    await allerA(page, 'Ma page');
    await page.setViewportSize({ width: 1280, height: 800 });
    await expect(main.locator('[data-rond-ecole] img')).toHaveAttribute(
      'src',
      /^\/medias\/.+-logo\.webp$/,
    );
    await expect(main.locator('[data-en-tete-page] img').first()).toHaveAttribute(
      'src',
      /^\/medias\/.+-couverture\.webp$/,
    );
    await expect(bloc('Admission')).toContainText('Publié');
    // Lot C2-a : le mot est une rubrique à circuit, lu sur la page servie (confirmée).
    await expect(bloc('Mot de la direction').getByRole('term')).toHaveText('Sur votre page');
    await expect(bloc('Frais de scolarité')).toContainText('Publié');
    await expect(bloc('Frais de scolarité')).toContainText('2 lignes de frais');
    await expect(
      bloc('Frais de scolarité').getByRole('button', { name: /^Consulter : frais de scolarité/ }),
    ).toBeVisible();
    await expect(bloc('Frais de scolarité')).toContainText('Délégation P10 requise');
    const [gauche, droite] = await Promise.all([
      bloc('Nom et identité').boundingBox(),
      bloc('Mot de la direction').boundingBox(),
    ]);
    expect(droite!.x).toBeGreaterThan(gauche!.x + gauche!.width);
    await sansDebordement(page);

    // La lecture publique en panne : elle le dit ; les rubriques à circuit, leur commande et le suivi restent.
    await page.evaluate(() => localStorage.setItem('ntanova-faux-ecole-panne', 'publiee'));
    await choisirLeSite(page, /Plateau/);
    await allerA(page, 'Ma page');
    await expect(
      main.getByText(/La lecture de la version publiée de votre page a échoué/),
    ).toBeVisible();
    // Les données du catalogue restent consultables ; seul le rendu réellement servi aux familles
    // est en panne et le bandeau l’annonce séparément.
    await expect(bloc('Frais de scolarité')).toContainText('Publié');
    await expect(horaires.getByRole('button', { name: 'Modifier : les horaires' })).toBeVisible();
    await expect(commandes.getByRole('button', { name: 'Suivi', exact: true })).toBeVisible();
    await page.evaluate(() => localStorage.removeItem('ntanova-faux-ecole-panne'));
    await main.getByRole('button', { name: 'Réessayer' }).click();
    await expect(bloc('Frais de scolarité')).toContainText('Publié');
    expect(await violations(page)).toEqual([]);
  });
});

test.describe('Mon profil dans Mon école', () => {
  test('la page de la personne vit dans l’espace école : nom modifiable, rôle dans l’école, sans quitter Mon école', async ({
    page,
  }) => {
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test');
    await page.evaluate(() => {
      location.hash = '#profil';
    });
    await expect(page.getByRole('heading', { level: 1, name: 'Mon profil' })).toBeFocused();
    expect(new URL(page.url()).pathname).toBe('/mon-ecole/');
    await expect(page.getByRole('main').getByText('directrice@exemple.test').first()).toBeVisible();
    // Le rôle dans cette école, lu dans les mandats.
    await expect(page.locator('[data-roles-ecole]')).toContainText(/Responsable|Tient la page/);
    // Le nom se change ici, sans passer par Mon compte.
    await page.getByRole('button', { name: /Ajouter|Modifier/ }).click();
    await page.getByRole('textbox').fill('Mme Directrice');
    await page.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(page.getByRole('main').locator('[data-nom-affiche]').first()).toContainText(
      'Mme Directrice',
    );
    expect(new URL(page.url()).pathname).toBe('/mon-ecole/');
    // Le retour du navigateur reste dans l'espace école.
    await page.goBack();
    await expect(page.getByRole('heading', { level: 1 })).not.toHaveText('Mon profil');
  });
  test('recette : Mon profil depuis le menu (titre et focus), liste du sélecteur sans débordement, rôles de l’école ouverte, nom enregistré au clavier ; 360 puis 1 280 px', async ({
    page,
  }) => {
    await page.goto('/mon-compte/?scenario=bicala');
    await continuer(page);
    await page
      .getByRole('region', { name: 'Invitations en attente' })
      .getByRole('button', { name: 'Accepter', exact: true })
      .click();
    await page
      .getByRole('region', { name: 'Mes écoles' })
      .getByRole('button', { name: /Bicala School · Plateau/ })
      .click();
    await expect(accueilDe(page, '[Exemple] Bicala School')).toBeVisible();

    // Une seconde école du même nom, avec un autre rôle : le sélecteur doit les distinguer.
    await page.evaluate(() => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}');
      const moi = e.mandats.find((m: { etablissementId: string }) =>
        m.etablissementId.endsWith('b0'),
      );
      e.sites.push({
        id: '40000000-0000-4000-8000-0000000000c1',
        etablissementId: '30000000-0000-4000-8000-0000000000c0',
        etablissement: moi.etablissement,
        site: 'Centre',
        actif: true,
        numeroPublic: '900001',
      });
      e.mandats.push({
        ...moi,
        id: 'm-homonyme',
        etablissementId: '30000000-0000-4000-8000-0000000000c0',
        siteId: '40000000-0000-4000-8000-0000000000c1',
        site: 'Centre',
        role: 'tient_la_page',
      });
      localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
    });
    await page.reload();
    await expect(accueilDe(page, '[Exemple] Bicala School')).toBeVisible();

    for (const largeur of [360, 1280]) {
      await page.setViewportSize({ width: largeur, height: largeur === 360 ? 640 : 800 });
      const bureau = largeur === 1280;
      await allerA(page, 'Accueil');

      // Le sélecteur ouvert tient dans l'écran, deux écoles du même nom se distinguent.
      const selecteur = selecteurEcole(page);
      await selecteur.click();
      const liste = page.getByRole('group', { name: 'Mes écoles et sites' });
      const boite = (await liste.boundingBox())!;
      expect(boite.x).toBeGreaterThanOrEqual(0);
      expect(boite.x + boite.width).toBeLessThanOrEqual(largeur);
      await sansDebordement(page);
      await expect(liste.getByRole('group')).toHaveCount(2);
      await expect(
        liste.getByRole('group', { name: '[Exemple] Bicala School (page n° 731406)' }),
      ).toBeVisible();
      await expect(
        liste.getByRole('group', { name: '[Exemple] Bicala School (page n° 900001)' }),
      ).toBeVisible();
      await page.keyboard.press('Escape');

      // Mon profil depuis le menu : le titre s'affiche et reçoit le focus ; le rôle est celui de l'école ouverte.
      await page.getByRole('button', { name: /^Compte et accès/ }).click();
      await page.getByRole('link', { name: 'Mon profil' }).click();
      await expect(page.getByRole('heading', { level: 1, name: 'Mon profil' })).toBeFocused();
      const roles = page.locator('[data-roles-ecole]');
      await expect(roles).toContainText('Responsable');
      await expect(roles).not.toContainText('Tient la page');
      await sansDebordement(page);

      // Rouvrir « Mon profil » alors qu'on y est : le titre garde le focus.
      await page.getByRole('button', { name: /^Compte et accès/ }).click();
      await page.getByRole('link', { name: 'Mon profil' }).click();
      await expect(page.getByRole('heading', { level: 1, name: 'Mon profil' })).toBeFocused();

      // Depuis le profil, changer d'école : les rôles suivent l'école ouverte, le titre prend le focus, le nom se distingue.
      await selecteur.click();
      await liste.getByRole('button', { name: /Centre/ }).click();
      await expect(page.getByRole('heading', { level: 1, name: 'Mon profil' })).toBeFocused();
      await expect(roles).toContainText('Tient la page');
      await expect(roles).not.toContainText('Responsable');
      await expect(page.getByRole('main')).toContainText(
        '[Exemple] Bicala School (page n° 900001)',
      );
      await selecteur.click();
      await liste.getByRole('button', { name: /Plateau/ }).click();
      await expect(roles).toContainText('Responsable');
      await expect(roles).toContainText('Tout l’établissement');

      // Le nom : la phrase dit, avant toute modification et dans le champ, qu'il vaut aussi pour le compte NTanova.
      await expect(page.getByRole('main').locator('[data-aide-nom]')).toContainText(
        'aussi à votre compte NTanova',
      );
      const modifier = page.getByRole('button', { name: /Modifier|Ajouter/ });
      await expect(modifier).toHaveAccessibleDescription(/aussi à votre compte NTanova/);
      if (bureau) {
        await modifier.focus();
        await page.keyboard.press('Enter');
        const champ = page.getByRole('textbox');
        await expect(champ).toBeFocused();
        await expect(champ).toHaveAccessibleDescription(/aussi à votre compte NTanova/);
        await champ.fill(`Mme Mabiala ${largeur}`);
        await page.keyboard.press('Enter');
        await expect(page.getByRole('main').locator('[data-nom-affiche]').first()).toContainText(
          `Mme Mabiala ${largeur}`,
        );
        await expect(page.getByRole('button', { name: /Modifier|Ajouter/ })).toBeFocused();
      } else {
        // Téléphone : la feuille redit la phrase dans le champ ; « Annuler » rend le focus au bouton.
        await modifier.click();
        const feuille = page.getByRole('dialog', { name: 'Modifier mon profil' });
        await expect(feuille.getByRole('textbox')).toHaveAccessibleDescription(
          /aussi à votre compte NTanova/,
        );
        await feuille.getByRole('button', { name: 'Annuler' }).click();
        await expect(feuille).toBeHidden();
        await expect(modifier).toBeFocused();
      }
    }

    // Après une actualisation sur #profil, changer d'école met encore le focus sur le titre.
    await page.reload();
    await expect(page.getByRole('heading', { level: 1, name: 'Mon profil' })).toBeVisible();
    await selecteurEcole(page).click();
    await page
      .getByRole('group', { name: 'Mes écoles et sites' })
      .getByRole('button', { name: /Centre/ })
      .click();
    await expect(page.getByRole('heading', { level: 1, name: 'Mon profil' })).toBeFocused();
    // Le retour arrière ramène à la destination précédente, sans quitter Mon école.
    await allerA(page, 'Ma page');
    await page.goBack();
    await expect(page.getByRole('heading', { level: 1, name: 'Mon profil' })).toBeFocused();

    // Mes accès : deux écoles du même nom se distinguent aussi là, et le bouton « Quitter » dit laquelle.
    await page.getByRole('button', { name: /^Compte et accès/ }).click();
    await page.getByRole('link', { name: 'Accès et options', exact: true }).click();
    for (const n of ['731406', '900001']) {
      await expect(
        page.getByRole('heading', { level: 2, name: `[Exemple] Bicala School (page n° ${n})` }),
      ).toBeVisible();
      await expect(
        page.getByRole('button', {
          name: `Quitter cette école : [Exemple] Bicala School (page n° ${n})`,
        }),
      ).toBeVisible();
    }
    expect(await violations(page)).toEqual([]);
  });
  /** Bicala acceptée (tout l'établissement : Plateau et Moungali), Plateau ouvert ; `modifier` ajuste l'état puis recharge. */
  async function ouvrirBicala(page: Page, modifier?: string) {
    await page.goto('/mon-compte/?scenario=bicala');
    await continuer(page);
    await page
      .getByRole('region', { name: 'Invitations en attente' })
      .getByRole('button', { name: 'Accepter', exact: true })
      .click();
    await page
      .getByRole('region', { name: 'Mes écoles' })
      .getByRole('button', { name: /Bicala School · Plateau/ })
      .click();
    await expect(accueilDe(page, '[Exemple] Bicala School')).toBeVisible();
    if (!modifier) return;
    await page.evaluate((code) => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}');
      new Function('e', code)(e);
      localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
    }, modifier);
    await page.reload();
    await expect(accueilDe(page, '[Exemple] Bicala School')).toBeVisible();
  }
  const ouvrirMonProfil = async (page: Page) => {
    await page.getByRole('button', { name: /^Compte et accès/ }).click();
    await page.getByRole('link', { name: 'Mon profil' }).click();
    await expect(page.getByRole('heading', { level: 1, name: 'Mon profil' })).toBeFocused();
  };
  const choisir = async (page: Page, site: RegExp) => {
    await selecteurEcole(page).click();
    await page
      .getByRole('group', { name: 'Mes écoles et sites' })
      .getByRole('button', { name: site })
      .click();
  };

  test('changer de site pendant la saisie ou l’envoi du nom : la saisie reste, le nouveau nom reste, l’ancien ne revient pas ; 1 280 px', async ({
    page,
  }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await ouvrirBicala(page);
    await ouvrirMonProfil(page);
    const nomAffiche = page.getByRole('main').locator('[data-nom-affiche]').first();

    // Une saisie commencée survit au changement de site ; le titre (pas le champ) prend le focus.
    await page.getByRole('button', { name: /Modifier|Ajouter/ }).click();
    await page.getByRole('textbox').fill('Brouillon gardé');
    await choisir(page, /Moungali/);
    await expect(page.getByRole('heading', { level: 1, name: 'Mon profil' })).toBeFocused();
    await expect(page.getByRole('textbox')).toHaveValue('Brouillon gardé');
    await page.getByRole('button', { name: 'Annuler' }).click();
    await expect(page.getByRole('textbox')).toHaveCount(0);

    // Un envoi en vol quand on change de site : le nom écrit s'affiche et se dit enregistré, jamais l'ancien.
    await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '700'));
    await page.getByRole('button', { name: /Modifier|Ajouter/ }).click();
    await page.getByRole('textbox').fill('Mme Awa Mabiala');
    await page.getByRole('button', { name: 'Enregistrer' }).click();
    await choisir(page, /Plateau/);
    await expect(page.getByRole('status').filter({ hasText: 'Nom enregistré.' })).toBeVisible();
    await expect(nomAffiche).toHaveText('Mme Awa Mabiala');
    await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '50'));
    await choisir(page, /Moungali/);
    await expect(nomAffiche).toHaveText('Mme Awa Mabiala');
    await page.reload();
    await expect(nomAffiche).toHaveText('Mme Awa Mabiala');
  });

  test('changer de compte pendant l’enregistrement du nom : rien ne passe à l’autre compte, qui garde son nom et peut enregistrer le sien ; 1 280 px', async ({
    page,
  }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    // La secrétaire a déjà son accès ; puis la directrice ouvre le sien sur le même appareil.
    await accepter(page, JETONS_EXEMPLE.secretaire, 'secretaire@exemple.test');
    await expect(accueilDe(page, '[Exemple] Lycée les Manguiers')).toBeVisible();
    await seDeconnecter(page);
    await accepter(page, JETONS_EXEMPLE.palmiers, 'directrice@exemple.test');
    await expect(accueilDe(page, '[Exemple] École les Palmiers')).toBeVisible();
    await ouvrirMonProfil(page);
    const nomAffiche = page.getByRole('main').locator('[data-nom-affiche]').first();
    const nomDe = (email: string) =>
      page.evaluate(
        (e) =>
          (
            JSON.parse(localStorage.getItem('ntanova-faux-ecole-profils') ?? '{}') as Record<
              string,
              { nom?: string }
            >
          )[e]?.nom ?? null,
        email,
      );

    // La directrice enregistre son nom sur un réseau lent et se déconnecte avant la réponse ; la secrétaire se
    // connecte dans le même onglet, sans le recharger.
    await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '1500'));
    await page.getByRole('button', { name: /Modifier|Ajouter/ }).click();
    await page.getByRole('textbox').fill('Mme la Directrice');
    await page.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(page.getByRole('button', { name: 'Enregistrement…' })).toBeDisabled();
    await compteGoogle(page, 'secretaire@exemple.test');
    const seDeconnecterIci = () =>
      page
        .getByRole('main')
        .getByRole('button', { name: /^Se déconnecter/ })
        .click();
    await seDeconnecterIci();
    await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '50'));
    await continuer(page);
    // L'adresse garde #profil : la secrétaire arrive sur son propre profil.
    const profilDe = async (ecole: string) => {
      await expect(page.getByRole('heading', { level: 1, name: 'Mon profil' })).toBeVisible();
      await expect(page.getByRole('region', { name: `Dans ${ecole}` })).toBeVisible();
    };
    await profilDe('[Exemple] Lycée les Manguiers');

    // La requête partie avec le compte de la directrice écrit son nom à elle, jamais celui de la secrétaire.
    await expect.poll(() => nomDe('directrice@exemple.test')).toBe('Mme la Directrice');
    expect(await nomDe('secretaire@exemple.test')).toBeNull();
    await expect(nomAffiche).toHaveText('secretaire');
    await expect(page.getByRole('status').filter({ hasText: 'Nom enregistré.' })).toHaveCount(0);

    // La secrétaire modifie et enregistre son propre nom : le champ et ses deux gestes répondent.
    await page.getByRole('button', { name: /Modifier|Ajouter/ }).click();
    await expect(page.getByRole('textbox')).toHaveValue('secretaire');
    await expect(page.getByRole('button', { name: 'Enregistrer' })).toBeEnabled();
    await expect(page.getByRole('button', { name: 'Annuler' })).toBeEnabled();
    await page.getByRole('textbox').fill('Mme la Secrétaire');
    await page.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Nom enregistré.' })).toBeVisible();
    await expect(nomAffiche).toHaveText('Mme la Secrétaire');
    expect(await nomDe('directrice@exemple.test')).toBe('Mme la Directrice');

    // La directrice, de retour : son nom à elle.
    await compteGoogle(page, 'directrice@exemple.test');
    await seDeconnecterIci();
    await continuer(page);
    await profilDe('[Exemple] École les Palmiers');
    await expect(nomAffiche).toHaveText('Mme la Directrice');
  });

  test('une homonyme suspendue : Mes accès et « Quitter cette école » distinguent les deux écoles ; 360 puis 1 280 px', async ({
    page,
  }) => {
    await ouvrirBicala(
      page,
      `const moi = e.mandats.find((m) => m.etablissementId.endsWith('b0'));
       e.mandats.push({ ...moi, id: 'm-suspendu', etablissementId: '30000000-0000-4000-8000-0000000000d0',
         siteId: null, site: null, role: 'tient_la_page', statut: 'suspendu' });`,
    );
    for (const largeur of [360, 1280]) {
      await page.setViewportSize({ width: largeur, height: largeur === 360 ? 640 : 800 });
      await page.getByRole('button', { name: /^Compte et accès/ }).click();
      await page.getByRole('link', { name: 'Accès et options', exact: true }).click();
      for (const detail of ['page n° 731406', 'accès suspendu']) {
        const nom = `[Exemple] Bicala School (${detail})`;
        await expect(page.getByRole('heading', { level: 2, name: nom })).toBeVisible();
        await expect(
          page.getByRole('button', { name: `Quitter cette école : ${nom}` }),
        ).toBeVisible();
      }
      // L'école ouverte porte la même mention dans le sélecteur et le titre.
      await expect(selecteurEcole(page)).toHaveAccessibleName(/page n° 731406/);
      await sansDebordement(page);
    }
  });

  test('sélecteur en paysage, texte agrandi, liste longue : la liste tient dans la hauteur visible, défile, et le dernier site se choisit', async ({
    page,
  }) => {
    await ouvrirBicala(
      page,
      `for (let i = 1; i <= 9; i++) e.sites.push({ id: '40000000-0000-4000-8000-0000000001' + String(i).padStart(2, '0'),
         etablissementId: '30000000-0000-4000-8000-0000000000b0', etablissement: e.sites.find((s) => s.etablissementId.endsWith('b0')).etablissement,
         site: 'Annexe ' + i, actif: true });`,
    );
    await page.setViewportSize({ width: 740, height: 360 });
    await page.addStyleTag({ content: 'html { font-size: 200% !important; }' });
    await selecteurEcole(page).click();
    const liste = page.getByRole('group', { name: 'Mes écoles et sites' });
    await expect(liste).toBeVisible();
    const boite = (await liste.boundingBox())!;
    const barre = (await page.locator('.ecole-bas').boundingBox())!;
    expect(boite.y + boite.height).toBeLessThanOrEqual(barre.y);
    expect(boite.x).toBeGreaterThanOrEqual(0);
    expect(boite.x + boite.width).toBeLessThanOrEqual(740);
    expect(await liste.evaluate((el) => el.scrollHeight > el.clientHeight)).toBe(true);
    const derniere = liste.getByRole('button', { name: /Annexe 9/ });
    await derniere.scrollIntoViewIfNeeded();
    await derniere.click();
    await expect(selecteurEcole(page)).toHaveAccessibleName(/Annexe 9/);
    await sansDebordement(page);
  });
});

test.describe('Cadre et accueil de Mon école (ticket 291)', () => {
  const contexte = (page: Page) => page.locator('[data-ecole-ouverte]:visible');
  const gestes = (page: Page) => page.locator('[data-gestes-de-la-page]');
  const demandes = (page: Page) =>
    page.getByRole('link', { name: /^Demander l’accès à tout l’établissement/ });

  test('un site sans libellé à côté d’un site nommé « annexe » : « Site sans nom » et « Site annexe », les gestes de la page en haut, la portée de chaque accès et la demande d’accès à tout l’établissement ; 375 puis 1 280 px', async ({
    page,
  }) => {
    // Deux accès limités à un site chez Bicala School : Plateau (sans libellé, page publiée) et « annexe » (Moungali).
    await page.goto('/mon-compte/?scenario=bicala-sans-nom');
    await continuer(page);
    await page
      .getByRole('region', { name: 'Mes écoles' })
      .getByRole('button', { name: /Bicala School · / })
      .first()
      .click();
    await choisirLeSite(page, /Site sans nom/);
    await expect(accueilDe(page, '[Exemple] Bicala School · Site sans nom')).toHaveCount(1);
    for (const largeur of [375, 1280]) {
      await page.setViewportSize({ width: largeur, height: largeur === 375 ? 812 : 800 });
      await allerA(page, 'Accueil');
      // Le site sans libellé : un libellé humain, ses cycles (lus sur sa page publiée), « Changer » visible.
      await expect(contexte(page)).toContainText('[Exemple] Bicala School');
      await expect(contexte(page).locator('[data-site-ouvert]')).toHaveText('Site sans nom');
      await expect(contexte(page).locator('[data-cycles-du-site]')).toHaveText(
        'Maternelle et primaire',
      );
      await expect(selecteurEcole(page)).toContainText('Changer');
      // L'aide discrète mène à Contact, dans un nouvel onglet.
      const aide = page.getByRole('link', { name: /^Aide/ });
      await expect(aide).toHaveAttribute('href', /^\/contact\/\?sujet=ecole/);
      await expect(aide).toHaveAttribute('target', '_blank');
      // En haut : gérer la page, voir la page publique ; le mot ne se propose pas avec cet accès.
      await expect(gestes(page).getByRole('button', { name: 'Gérer ma page' })).toBeVisible();
      await expect(
        gestes(page).getByRole('link', { name: /Voir la page publique/ }),
      ).toHaveAttribute('href', /\/ecoles\/731406\/$/);
      await expect(page.getByRole('button', { name: /mot de la direction/ })).toHaveCount(0);
      await sansDebordement(page);
      // « annexe », en minuscules, est un nom : il ne devient jamais « Site sans nom ».
      await choisirLeSite(page, /Site annexe/);
      await expect(contexte(page).locator('[data-site-ouvert]')).toHaveText('Site annexe');
      await expect(contexte(page).locator('[data-cycles-du-site]')).toHaveCount(0);
      await expect(gestes(page).getByRole('link', { name: /Voir la page publique/ })).toHaveCount(
        0,
      );
      await sansDebordement(page);
      await choisirLeSite(page, /Site sans nom/);
    }

    // « Accès et options » : la portée de chaque accès, ce qu'elle permet et non, et une seule demande pour l'école.
    await ouvrirMesAcces(page);
    await expect(
      page
        .getByRole('article', { name: '[Exemple] Bicala School · Site sans nom' })
        .locator('[data-portee]'),
    ).toHaveText('Ce site seulement : Site sans nom');
    const annexe = page.getByRole('article', { name: '[Exemple] Bicala School · annexe' });
    await expect(annexe.locator('[data-portee]')).toHaveText('Ce site seulement : Site annexe');
    await expect(annexe.getByRole('list', { name: 'Il ne permet pas' })).toContainText(
      'Proposer le mot de la direction, commun à tout l’établissement',
    );
    await expect(demandes(page)).toHaveCount(1);
    await expect(demandes(page)).toHaveAttribute('href', /^\/contact\/\?sujet=ecole/);
    await expect(page.locator('[data-demander-acces-etablissement]')).toContainText(
      'NTanova vérifie votre demande auprès du responsable de l’établissement',
    );

    // Le mot en lecture seule porte le même chemin.
    await allerA(page, 'Ma page');
    await page
      .getByRole('main')
      .getByRole('region', { name: 'Mot de la direction', exact: true })
      .getByRole('button', { name: 'Lire : le mot de la direction' })
      .click();
    const lecture = page.locator('[data-mot-lecture-seule]');
    await expect(lecture).toContainText('Votre accès est limité à ce site');
    await expect(
      lecture.getByRole('link', { name: /^Demander l’accès à tout l’établissement/ }),
    ).toBeVisible();
  });

  test('un accès suspendu n’annonce aucun droit : accès de site puis d’établissement suspendus ; la demande d’accès suit les accès actifs seuls', async ({
    page,
  }) => {
    // Tout Bicala School (accès d'établissement) et Loandjili seul chez Les Flamboyants (accès de site).
    await page.goto('/mon-compte/?scenario=bicala-mot');
    await continuer(page);
    await page
      .getByRole('region', { name: 'Mes écoles' })
      .getByRole('button', { name: /Bicala School · / })
      .first()
      .click();
    await expect(page.getByRole('heading', { level: 2, name: /^Bonjour/ })).toBeVisible();
    const suspendre = async (id: string, retablir?: string) => {
      // L'état du faux serveur n'est écrit qu'au premier geste : sinon, celui du scénario.
      await page.evaluate(
        ([i, r, depart]) => {
          const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? depart) as {
            mandats: { id: string; statut: string }[];
          };
          for (const m of e.mandats) {
            if (m.id === i) m.statut = 'suspendu';
            if (m.id === r) m.statut = 'actif';
          }
          localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
        },
        [id, retablir ?? '', JSON.stringify(etatBicala('bicala-mot'))] as const,
      );
      await page.reload();
      await ouvrirMesAcces(page);
    };
    const carteDe = (nom: RegExp) => page.getByRole('article', { name: nom });
    const sansDroitAnnonce = async (carte: ReturnType<typeof carteDe>) => {
      await expect(carte).toContainText('Suspendu par NTanova');
      await expect(carte.getByRole('list', { name: 'Cet accès permet' })).toHaveCount(0);
      await expect(carte.getByRole('button', { name: 'Ce que cet accès permet' })).toHaveCount(0);
      await expect(carte.locator('[data-acces-suspendu]')).toContainText(
        'ni proposer de correction, ni le mot de la direction',
      );
      await expect(
        carte.getByRole('link', { name: /^Écrire à NTanova pour en savoir plus/ }),
      ).toHaveAttribute('target', '_blank');
    };

    // Un accès de site suspendu (Loandjili) : rien d'annoncé, et pas de demande pour Les Flamboyants (aucun accès actif).
    await suspendre('m-flamboyants');
    await sansDroitAnnonce(carteDe(/Flamboyants · Loandjili/));
    await expect(
      carteDe(/Bicala School · tout l’établissement/).getByRole('list', {
        name: 'Cet accès permet',
      }),
    ).toBeVisible();
    await expect(demandes(page)).toHaveCount(0);

    // Un accès d'établissement suspendu (Bicala), Loandjili rétabli : rien d'annoncé pour Bicala ; la demande revient pour
    // Les Flamboyants seulement (son accès actif est limité à un site).
    await suspendre('m-bicala', 'm-flamboyants');
    await sansDroitAnnonce(carteDe(/Bicala School · tout l’établissement/));
    await expect(demandes(page)).toHaveCount(1);
    await expect(demandes(page)).toHaveAccessibleName(/Les Flamboyants/);
    await sansDebordement(page);
  });

  test('plusieurs écoles : « Changer » se voit ; après chaque changement, le site, ses cycles, les actions et le lien public suivent la sélection ; 375 puis 1 280 px', async ({
    page,
  }) => {
    // Tout Bicala School (Plateau publiée, Moungali sans adresse publique) et Loandjili seul chez Les Flamboyants.
    await page.goto('/mon-compte/?scenario=bicala-mot');
    await continuer(page);
    await page
      .getByRole('region', { name: 'Mes écoles' })
      .getByRole('button', { name: /Bicala School · / })
      .first()
      .click();
    const verifier = async (
      site: RegExp,
      attendu: {
        ecole: string;
        site: string;
        cycles: string | null;
        lien: string | null;
        mot: boolean;
      },
    ) => {
      await choisirLeSite(page, site);
      await expect(selecteurEcole(page)).toContainText(attendu.ecole);
      await expect(selecteurEcole(page)).toContainText(attendu.site);
      const cycles = selecteurEcole(page).locator('[data-cycles-du-site]');
      if (attendu.cycles) await expect(cycles).toHaveText(attendu.cycles);
      else await expect(cycles).toHaveCount(0);
      const lien = gestes(page).getByRole('link', { name: /Voir la page publique/ });
      if (attendu.lien)
        await expect(lien).toHaveAttribute('href', new RegExp(`/ecoles/${attendu.lien}/$`));
      else await expect(lien).toHaveCount(0);
      await expect(
        page.getByRole('button', { name: /Vérifiez le mot de la direction/ }),
      ).toHaveCount(attendu.mot ? 1 : 0);
    };
    for (const largeur of [375, 1280]) {
      await page.setViewportSize({ width: largeur, height: largeur === 375 ? 812 : 800 });
      await allerA(page, 'Accueil');
      await expect(selecteurEcole(page)).toContainText('Changer');
      await verifier(/Plateau/, {
        ecole: 'Bicala School',
        site: 'Site Plateau',
        cycles: 'Maternelle et primaire',
        lien: '731406',
        mot: true,
      });
      await verifier(/Loandjili/, {
        ecole: 'Les Flamboyants',
        site: 'Site Loandjili',
        cycles: 'Supérieur',
        lien: '731422',
        mot: false,
      });
      await verifier(/Moungali/, {
        ecole: 'Bicala School',
        site: 'Site Moungali',
        cycles: null,
        lien: null,
        mot: true,
      });
      await sansDebordement(page);
    }
  });
});
