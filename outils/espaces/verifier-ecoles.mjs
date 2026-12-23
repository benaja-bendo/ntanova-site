import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
import { join } from 'node:path';
import { appel, bureau, ecran, tel, dansChrome, ecole, site, entree, largeur } from './chrome.mjs';
import { inscription } from './verifier-compte.mjs';
import { sql } from './verifier-catalogue.mjs';
import { environnement, executer, outils, laravel } from './environnement.mjs';

const lien = (p, name) => p.getByRole('link', { name, exact: false });
const texte = (p) => p.locator('main').innerText();
const racine = ecole + '/';
const lieu = (page, nom) => page.locator('.choix-ecole').filter({ hasText: nom });
async function ouvrir(profil, compte, taille = ecran) {
  const p = await (await profil(taille)).newPage();
  await entree(p, compte, racine);
  await largeur(p);
  assert.equal(new URL(p.url()).origin, ecole);
  return p;
}
async function verifierFonctions(profil) {
  const p = await ouvrir(profil, 'seconde');
  assert.match(await texte(p), /Choisir une fonction/);
  assert.doesNotMatch(await texte(p), /Changer d’établissement/);
  await p.locator('.choix').filter({ hasText: 'Étudiant' }).click();
  assert.match(await texte(p), /Charlie du groupe A/);
  assert.doesNotMatch(await texte(p), /Éli du groupe A|Attestation réservée/);
  await lien(p, 'Changer de fonction').click();
  await p.locator('.choix').filter({ hasText: 'Gestionnaire' }).click();
  assert.match(await texte(p), /Gestionnaire de page · Rive/);
  assert.doesNotMatch(await texte(p), /Éli du groupe A|Jardins|Direction/);
  const page = await ouvrir(profil, 'page', ecran === bureau ? tel : bureau);
  assert.match(await texte(page), /Responsable de page/);
  assert.doesNotMatch(await texte(page), /Choisir|Changer de fonction|Inviter/);
  console.log(
    'C · fonction unique directe, deux fonctions dans une même école, périmètres séparés.',
  );
}
async function verifierScolarite(profil) {
  const prof = await ouvrir(profil, 'prof');
  assert.match(await texte(prof), /Élève témoin B/);
  assert.doesNotMatch(await texte(prof), /Élève de la Rive|Attestation réservée|ETU-001001/);
  const eleve = await ouvrir(profil, 'eleve');
  assert.match(await texte(eleve), /Attestation réservée à Éli/);
  assert.doesNotMatch(await texte(eleve), /Élève témoin B|Charlie du groupe/);
  const doc = await lien(eleve, 'Télécharger le spécimen texte').getAttribute('href');
  const fichier = await appel(eleve, doc);
  assert.equal(fichier.statut, 200);
  assert.match(fichier.cache, /no-store/);
  assert.match(fichier.texte, /Document réservé/);
  const parent = await ouvrir(profil, 'famille');
  assert.doesNotMatch(
    await texte(parent),
    /Attestation réservée|Télécharger|Groupe A|Élève témoin/,
  );
  await parent.locator('.choix').filter({ hasText: 'Un résultat' }).click();
  assert.match(await texte(parent), /14/);
  const ancien = await ouvrir(profil, 'ancien', ecran === bureau ? tel : bureau);
  assert.match(await texte(ancien), /Attestation de fin d’année/);
  assert.doesNotMatch(await texte(ancien), /Attestation réservée|Éli du groupe|Charlie du groupe/);
  for (const [p, url] of [
    [parent, doc],
    [prof, doc],
    [ancien, doc],
    [eleve, prof.url()],
    [eleve, parent.url()],
    [prof, eleve.url()],
    [parent, ancien.url()],
  ]) {
    const refus = await appel(p, url);
    assert.equal(refus.statut, 404);
    assert.doesNotMatch(refus.texte, /Attestation réservée|Document réservé|Élève témoin B/);
  }
  console.log(
    'C · professeur, étudiant, parent limité aux résultats et ancien étudiant · sept accès croisés refusés.',
  );
}
export async function inviter(p, email) {
  await lien(p, 'Inviter un gestionnaire de page').click();
  await p.locator('#email').fill(email);
  await p.locator('#campus_id').selectOption({ label: 'École des Pirogues · Jardins' });
  await largeur(p);
  await p.getByRole('button', { name: 'Envoyer l’invitation' }).click();
  await p.getByText(/Invitation créée/).waitFor();
}
export async function accepter(p) {
  await p.goto(site + '/mon-compte');
  await p.getByRole('button', { name: 'Accepter', exact: true }).click();
  await p.getByText(/Invitation acceptée/).waitFor();
  await p.goto(racine);
  assert.match(await texte(p), /Gestionnaire de page · Jardins/);
  assert.doesNotMatch(await texte(p), /Inviter|Rive/);
}
async function verifierOnglets(profil) {
  const direction = await ouvrir(profil, 'alex');
  const session = direction.context();
  const gestion = await session.newPage();
  await gestion.setViewportSize(bureau);
  await gestion.goto(racine);
  await lieu(gestion, 'Complexe scolaire').click();
  await lieu(direction, 'Pirogues').click();
  assert.equal(await direction.locator('[data-embleme=pirogue]').count(), 1);
  assert.equal(await gestion.locator('[data-embleme=pirogue]').count(), 0);
  assert.equal(
    await gestion.locator('.rond-ecole').evaluate((e) => getComputedStyle(e).color),
    'rgb(0, 0, 0)',
  );
  assert.match(await texte(direction), /Directeur · Tout l’établissement/);
  assert.match(await texte(gestion), /Gestionnaire de page · Ateliers/);
  assert.doesNotMatch(await texte(gestion), /Inviter|Équipe|Jardins · Essai/);
  await gestion.setViewportSize(tel);
  await largeur(gestion);
  const collegue = await (await profil()).newPage();
  const email = 'invite-' + randomBytes(6).toString('hex') + '@exemple.test';
  await inscription(
    collegue,
    await (await profil()).newPage(),
    email,
    randomBytes(18).toString('hex') + 'Aa!',
  );
  const id = new URL(gestion.url()).pathname.split('/').at(-1);
  const invitation = await lien(direction, 'Inviter un gestionnaire de page').getAttribute('href');
  await direction.goto(invitation);
  const avant = sql('select count(*) from school_invitations');
  const faux = new URL(invitation);
  faux.searchParams.set('mandat', id);
  const r = await appel(direction, faux.href, {
    email,
    campus_id: await direction.locator('#campus_id').inputValue(),
    _token: await direction.locator('form:has(#campus_id) input[name=_token]').inputValue(),
  });
  assert.equal(r.statut, 403);
  assert.equal(sql('select count(*) from school_invitations'), avant);
  await gestion.reload();
  await direction.goBack();
  await inviter(direction, email);
  await accepter(collegue);
  await gestion.reload();
  assert.match(await texte(gestion), /Gestionnaire de page · Ateliers/);
  await lien(gestion, 'Changer d’établissement').click();
  await lieu(gestion, 'Pirogues').click();
  assert.match(await texte(gestion), /Directeur/);
  console.log(
    'C · un compte, deux onglets et deux écoles · invitation refusée au mauvais mandat, créée par la direction et acceptée par le collègue.',
  );
}
async function retrait(profil) {
  const p = await ouvrir(profil, 'direction');
  const chemin = site + '/ecoles/458206/';
  const visible = sql('select publication from campuses where public_number=458206') === 'publiee';
  const visiteur = await (await profil()).newPage();
  if (visible) assert.equal((await visiteur.goto(chemin)).status(), 200);
  executer('php', [join(outils, 'retirer-fiche.php')], {
    cwd: laravel,
    env: { ...environnement(), NTANOVA_JEU: 'fictif' },
  });
  assert.equal((await visiteur.goto(chemin)).status(), 404);
  await p.reload();
  assert.match(await texte(p), /Directeur · Marché/);
  await lien(p, 'Gérer l’équipe').click();
  assert.match(await texte(p), /Directeur · Marché/);
  console.log(
    'C · ' +
      (visible ? 'passage public → retiré' : 'fiche déjà retirée') +
      ' · gestion de l’équipe toujours ouverte.',
  );
}
// Au retour sur une page privée, le dossier reste masqué tant que l'accès n'est pas vérifié. Jamais de blanc durable, et la saisie survit.
export async function verifierSaisieGardee(profil) {
  const p = await ouvrir(profil, 'alex');
  await lieu(p, 'Pirogues').click();
  await lien(p, 'Inviter un gestionnaire de page').click();
  await p.locator('#email').fill('saisie.gardee@exemple.test');
  const visibilite = (masquee) =>
    p.evaluate((cache) => {
      Object.defineProperty(document, 'hidden', { configurable: true, get: () => cache });
      document.dispatchEvent(new Event('visibilitychange'));
    }, masquee);
  await p.context().setOffline(true);
  await visibilite(true);
  await visibilite(false);
  await p.getByRole('heading', { name: 'Connexion lente ou coupée' }).waitFor();
  assert.equal(await p.locator('#email').isVisible(), false);
  // Le réseau revenu suffit : la page se rouvre sans qu'on touche à rien.
  await p.context().setOffline(false);
  await p.locator('#email').waitFor();
  assert.equal(await p.locator('#email').inputValue(), 'saisie.gardee@exemple.test');
  const panne = (route) =>
    route.request().method() === 'HEAD' ? route.fulfill({ status: 503 }) : route.continue();
  await p.route(ecole + '/**', panne);
  await visibilite(true);
  await visibilite(false);
  await p.getByRole('button', { name: 'Réessayer' }).waitFor();
  assert.equal(await p.locator('#email').isVisible(), false);
  await p.unroute(ecole + '/**', panne);
  await p.getByRole('button', { name: 'Réessayer' }).click();
  await p.locator('#email').waitFor();
  assert.equal(await p.locator('#email').inputValue(), 'saisie.gardee@exemple.test');
  // Une vérification qui ne répond jamais se dit en trois secondes ; sa réponse tardive rend la page.
  let repondre;
  const attente = new Promise((fini) => (repondre = fini));
  const muette = async (route) => {
    if (route.request().method() === 'HEAD') await attente;
    await route.continue().catch(() => {});
  };
  await p.route(ecole + '/**', muette);
  await visibilite(true);
  await visibilite(false);
  await p.getByRole('button', { name: 'Réessayer' }).waitFor({ timeout: 3000 });
  assert.equal(await p.locator('#email').isVisible(), false);
  repondre();
  await p.locator('#email').waitFor();
  assert.equal(await p.locator('#email').inputValue(), 'saisie.gardee@exemple.test');
  await p.unroute(ecole + '/**', muette);
  console.log(
    'C · retour sans réseau, en panne ou sans réponse · dossier masqué, saisie retrouvée.',
  );
}
export async function verifierEcoles() {
  await dansChrome(async (profil) => {
    await verifierFonctions(profil);
    await verifierScolarite(profil);
    await verifierOnglets(profil);
    await verifierSaisieGardee(profil);
    await retrait(profil);
  });
}
if (import.meta.main) await verifierEcoles();
