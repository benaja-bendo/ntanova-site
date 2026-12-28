import assert from 'node:assert/strict';
import { administrer } from './admin.mjs';
import { bureau, dansChrome, ecole, site, relais, entree, largeur, sortir } from './chrome.mjs';
import { sql } from './verifier-catalogue.mjs';
import { fichier } from './environnement.mjs';

const texte = (p) => p.locator('main').innerText();
const compte = site + '/mon-compte';
const bouton = (p, name) => p.getByRole('button', { name, exact: true });
const lien = (p, name) => p.getByRole('link', { name });
const choix = (p, nom) => p.locator('.choix').filter({ hasText: nom });
async function capture(p, nom) {
  await largeur(p);
  await p.evaluate(() => document.fonts.ready);
  await p.screenshot({ path: fichier(nom + '.png') });
}
async function equipe(p) {
  await p.goto(ecole + '/');
  await choix(p, 'Pirogues').click();
  await p.getByRole('link', { name: 'Équipe', exact: true }).click();
}
export async function modifier(p, personne, geste) {
  const membre = p.locator('article').filter({ hasText: personne });
  await membre.locator('summary').click();
  await membre.getByRole('textbox').fill('Essai fictif de la direction');
  await membre.locator('button[value="' + geste + '"]').click();
  await p.getByText(geste === 'suspendre' ? /Accès mis en pause/ : /Accès rouvert/).waitFor();
}
async function suspension(profil, alex) {
  const autre = await profil();
  const gestion = await autre.newPage();
  await entree(gestion, 'seconde', ecole + '/');
  const etudes = await autre.newPage();
  await etudes.goto(ecole + '/');
  await choix(etudes, 'Étudiant').click();
  await choix(gestion, 'Gestionnaire de page').click();
  await capture(gestion, 'p07-gestion');
  await gestion.getByRole('link', { name: 'Gérer ma page' }).first().click();
  await gestion.getByRole('link', { name: 'Cycles, langues et horaires' }).click();
  await lien(gestion, 'Changer les horaires').click();
  await gestion.locator('input[value=journee]').uncheck();
  await gestion.locator('input[value=matin]').check();
  await bouton(gestion, 'Voir le résumé').click();
  const soumettre = bouton(gestion, 'Envoyer à NTanova');
  await soumettre.waitFor();
  const total = sql('select count(*) from page_proposals');
  await equipe(alex);
  await modifier(alex, 'Charlie Atelier', 'suspendre');
  try {
    const ancienne = gestion.waitForResponse(
      (r) => r.request().method() === 'POST' && r.url() === gestion.url(),
    );
    await soumettre.click();
    assert.equal((await ancienne).status(), 404);
    assert.match(await texte(gestion), /Votre accès à cette école est en pause/);
    assert.doesNotMatch(await texte(gestion), /Pirogues|Horaires|Rive/);
    assert.equal(sql('select count(*) from page_proposals'), total);
    await capture(gestion, 'p07-suspension');
    await etudes.reload();
    assert.match(await texte(etudes), /Charlie du groupe A/);
    assert.doesNotMatch(await texte(etudes), /Changer d’accès/);
    await capture(etudes, 'p07-etudiant');
    await gestion.goto(compte);
    assert.match(await texte(gestion), /Un ou plusieurs de vos accès sont en pause/);
    await gestion.goto(ecole + '/');
    assert.equal(gestion.url(), etudes.url());
    console.log(
      'E · suspension de la gestion de Rive · envoi de l’ancien aperçu refusé (404) · aucune écriture · compte et inscription conservés.',
    );
  } finally {
    await modifier(alex, 'Charlie Atelier', 'retablir');
  }
}
async function deconnexion(profil, alex) {
  const navigateur = alex.context();
  const b = await (await profil(bureau)).newPage();
  await entree(b, 'alex', ecole + '/');
  const accueil = b.url();
  const app = await navigateur.newPage();
  const perso = await navigateur.newPage();
  await app.goto(relais + '/');
  await perso.goto(compte);
  const prive = alex.url();
  await alex.goto(ecole + '/');
  await alex.goBack();
  await alex.getByText('Charlie Atelier').first().waitFor();
  assert.equal(alex.url(), prive);
  await sortir(alex);
  await alex.waitForURL(site + '/');
  await alex.goBack();
  await alex.waitForURL(site + '/login');
  assert.doesNotMatch(await texte(alex), /Charlie|Pirogues|Morgan/);
  for (const [p, url] of [
    [app, relais + '/'],
    [perso, compte],
    [alex, prive],
  ]) {
    await p.goto(url);
    await p.waitForURL(site + '/login');
    assert.doesNotMatch(await texte(p), /Alex Atelier|Pirogues|Équipe|Espace relais/);
  }
  await b.reload();
  assert.equal(b.url(), accueil);
  assert.match(await texte(b), /Alex Atelier/);
  console.log(
    'E · sortie depuis École · retour arrière et trois réouvertures aboutissent à la connexion, profil voisin actif.',
  );
}
export async function verifierDeparts() {
  await dansChrome(async (profil) => {
    const p = await (await profil()).newPage();
    await administrer(p, { defi: true });
    await largeur(p);
    // L’administration s’ouvre sur ce qui attend ; l’accès de l’équipe a sa page.
    assert.match(await texte(p), /À traiter/);
    await p.goto(site + '/admin/fonctions');
    assert.match(await texte(p), /Équipe NTanova/);
    assert.match(await texte(p), /Qui entre dans l’administration/);
    const alex = await (await profil()).newPage();
    await entree(alex, 'alex', ecole + '/');
    assert.equal((await alex.goto(site + '/admin')).status(), 403);
    assert.equal((await alex.goto(ecole + '/admin')).status(), 404);
    await suspension(profil, alex);
    await deconnexion(profil, alex);
  });
}
if (import.meta.main) await verifierDeparts();
