import assert from 'node:assert/strict';
import {
  dansChrome,
  site,
  ecole,
  relais,
  tel,
  bureau,
  remplirConnexion,
  entree,
  largeur,
  sortir,
} from './chrome.mjs';
import { bouton, lien, pret } from './terrain.mjs';
import { capture, verrou } from './telephone.mjs';

const choix = (p, texte) => p.locator('.choix').filter({ hasText: texte });
async function depuisLaFiche(profil, taille) {
  const c = await profil(taille);
  const p = await c.newPage();
  let motsDePasse = 0;
  c.on('request', (r) => {
    if (r.url() === site + '/login' && r.method() === 'POST') motsDePasse++;
  });
  const etape = async (nom) => {
    await p.evaluate(() => document.fonts.ready);
    await capture(p, 'p11-' + nom + '-' + taille.width);
  };
  await p.goto(site + '/ecoles/458201/');
  await p.locator('header a.compte').click();
  await remplirConnexion(p, 'alex');
  await p.waitForURL(site + '/mon-compte');
  await etape('compte');
  await choix(p, 'École des Pirogues').click();
  assert.equal(new URL(p.url()).origin, ecole);
  await p.getByText('Directeur · Tout l’établissement', { exact: true }).waitFor();
  await lien(p, 'Équipe').waitFor();
  await etape('direction');
  const prive = p.url();
  await lien(p, 'Changer d’établissement').click();
  await choix(p, 'Complexe scolaire').click();
  await p.getByText(/Ateliers\s\(Pointe-Noire\)\s·\snº\s458204/).waitFor();
  await p.getByText('Gestionnaire de page', { exact: true }).waitFor();
  assert.equal(await lien(p, 'Équipe').count(), 0);
  await etape('gestion');
  await lien(p, 'Mon compte').click();
  await lien(p, 'Espace relais').click();
  await pret(p);
  assert.equal(new URL(p.url()).origin, relais);
  await etape('collecte');
  await lien(p, 'Compte').click();
  await p.getByText('Alex Atelier', { exact: true }).waitFor();
  const retour = c.waitForEvent('page');
  await p.getByRole('link', { name: /Mon compte personnel/ }).click();
  const perso = await retour;
  await perso.waitForURL(site + '/mon-compte');
  await perso.getByRole('heading', { name: 'Bonjour, Alex Atelier' }).waitFor();
  await largeur(perso);
  assert.equal(motsDePasse, 1);
  await sortir(perso);
  await perso.waitForURL(site + '/');
  // Le verrou local ramène le routeur sur l’accueil avant le rechargement.
  await verrou(p).waitFor();
  await p.waitForURL(relais + '/#/missions');
  assert.equal(
    await p.evaluate(
      async () => (await fetch('/api/v1/moi', { headers: { Accept: 'application/json' } })).status,
    ),
    401,
  );
  await p.reload();
  // Chrome conserve la section React dans le fragment local lors de la redirection.
  await p.waitForURL((url) => url.origin === site && url.pathname === '/login' && !url.search);
  assert.ok(['', '#/missions'].includes(new URL(p.url()).hash), p.url());
  await p.getByRole('heading', { name: 'Se connecter', exact: true }).waitFor();
  assert.doesNotMatch(await p.locator('body').innerText(), /Alex Atelier|Pirogues/);
  await perso.goto(prive);
  await perso.waitForURL(site + '/login');
  assert.doesNotMatch(await perso.locator('body').innerText(), /Alex Atelier|Pirogues/);
  await c.close();
  console.log(
    'D · ' +
      taille.width +
      ' px · une seule saisie en suivant les liens de la fiche à la direction, aux Ateliers, à la collecte puis au compte. Déconnexion sur le site, École et Relais fermés.',
  );
}
async function indisponibilite(profil) {
  const c = await profil();
  const p = await c.newPage();
  let interruptions = 0;
  const chemin = relais + '/api/v1/moi';
  // Seul le défaut est injecté. Le compte et les sessions proviennent de la vraie application.
  await c.route(chemin, async (route) => {
    interruptions++;
    await route.fulfill({ status: 503, contentType: 'text/html', body: 'Interruption de test' });
  });
  await entree(p, 'relais', relais + '/');
  await verrou(p).waitFor();
  await p.getByText(/service de collecte est indisponible/).waitFor();
  assert.ok(interruptions);
  assert.equal(await bouton(p, 'Ajouter une école').count(), 0);
  await capture(p, 'p11-indisponible');
  await c.unroute(chemin);
  await lien(p, 'Se connecter').click();
  await pret(p);
  await c.close();
  console.log(
    'F · API provisoirement en 503, collecte fermée sans changer de pilote. Relance sur Laravel après rétablissement.',
  );
}
export async function verifierParcours() {
  await dansChrome(async (profil) => {
    for (const taille of [tel, bureau]) await depuisLaFiche(profil, taille);
    await indisponibilite(profil);
  });
}
if (import.meta.main) await verifierParcours();
