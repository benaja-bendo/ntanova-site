import assert from 'node:assert/strict';
import { expect } from '@playwright/test';
import { dansChrome, site, relais, ecole, tel, bureau, entree, appel, sortir } from './chrome.mjs';
import { administrer } from './admin.mjs';
import {
  collecter,
  entrer,
  exemplePhoto,
  ecoleTemoin,
  saisir,
  lireReleve,
  aliasUnique,
  bouton,
  pret,
  lien,
} from './terrain.mjs';
import {
  verrou,
  liste,
  fermer,
  rouvrir,
  surTelephone,
  nombreRecu,
  couperSeulement,
  capture,
} from './telephone.mjs';

async function ouvrirHorsReseau(profil, taille, alias, nom) {
  const c = await collecter(profil, taille);
  const p = await c.newPage();
  const temoin = ecoleTemoin(nom + ' · ' + aliasUnique(), 4);
  const image = await exemplePhoto(c, temoin.nom);
  await entrer(p, alias);
  const ecritures = [];
  p.on('request', (req) => {
    const url = new URL(req.url());
    if (req.method() !== 'GET' && url.pathname.startsWith('/api/v1/')) ecritures.push(url.pathname);
  });
  const retour = await couperSeulement(p);
  await saisir(p, temoin, image);
  const [fiche] = await surTelephone(p);
  assert.equal(fiche.etat, 'a_envoyer');
  return { c, p, retour, fiche, temoin, ecritures };
}
async function quitter(c, origine) {
  const autre = await c.newPage();
  await autre.goto(origine === site ? site + '/mon-compte' : ecole + '/');
  await sortir(autre);
  await autre.waitForURL(site + '/');
  await autre.close();
}

async function sortieCollecteFermee(profil, taille) {
  const c = await collecter(profil, taille);
  const p = await c.newPage();
  await entrer(p, 'relais');
  await p.close();
  await quitter(c, site);
  await c.setOffline(true);
  const retour = await c.newPage();
  await retour.goto(relais + '/');
  await verrou(retour).or(bouton(retour, 'Ajouter une école')).waitFor();
  assert.ok(
    await verrou(retour).isVisible(),
    'La collecte fermée a rouvert hors ligne après déconnexion du site.',
  );
  await c.close();
  console.log(
    'F · collecte fermée avant la déconnexion du site, réouverture hors ligne verrouillée.',
  );
}

async function sortieEcole(profil, taille) {
  const { c, p, retour, fiche, temoin, ecritures } = await ouvrirHorsReseau(
    profil,
    taille,
    'alex',
    'École du baobab',
  );
  // Isoler le stockage hors ligne de l'avis envoyé au navigateur qui se déconnecte.
  // Les deux contextes utilisent la même connexion serveur, avec le seul cookie du site.
  const enLigne = await profil(taille, {
    storageState: { cookies: await c.cookies(site), origins: [] },
  });
  await quitter(enLigne, ecole);
  await enLigne.close();
  assert.equal(await p.evaluate(() => navigator.onLine), false);
  const lecture = p.waitForResponse((r) => r.url() === relais + '/api/v1/moi');
  await retour();
  assert.equal((await lecture).status(), 401);
  await verrou(p).waitFor();
  assert.deepEqual(ecritures, []);
  assert.equal(nombreRecu([fiche.id]), 0);
  await rouvrir(p, 'alex');
  await expect
    .poll(async () => (await surTelephone(p))[0]?.etat, { timeout: 10000 })
    .toBe('envoyee');
  const recu = await lireReleve(p, temoin);
  assert.equal(recu.auteur, 'alex');
  assert.equal(recu.sha256, fiche.sha256);
  await c.close();
  console.log(
    'F · déconnexion depuis École pendant la coupure propre à Relais. 401 au retour, zéro envoi, reprise par le seul auteur.',
  );
}

async function sortieMemeNavigateur(profil, taille) {
  const { c, p, retour, fiche, ecritures } = await ouvrirHorsReseau(
    profil,
    taille,
    'alex',
    'Groupe des Manguiers',
  );
  await quitter(c, ecole);
  await verrou(p).waitFor();
  await retour();
  await lien(p, 'Se connecter').waitFor();
  assert.deepEqual(ecritures, []);
  assert.equal(nombreRecu([fiche.id]), 0);
  assert.deepEqual(await surTelephone(p), [fiche]);
  await c.close();
  console.log(
    'F · déconnexion depuis École dans le même navigateur, collecte verrouillée même hors ligne, photo et contact gardés.',
  );
}

async function confirmationAncienne(profil, taille) {
  const { c, p, retour, fiche, temoin, ecritures } = await ouvrirHorsReseau(
    profil,
    taille,
    'relais',
    'Institut des Vagues',
  );
  await fermer(p);
  await quitter(c, site);
  const ancien = await c.newPage();
  await entree(ancien, 'alex', relais + '/');
  await pret(ancien);
  await retour();
  await lien(p, 'Se connecter').waitFor();
  await liste(ancien);
  assert.ok(!(await ancien.locator('body').innerText()).includes(temoin.nom));
  assert.deepEqual(ecritures, []);
  assert.equal(nombreRecu([fiche.id]), 0);
  assert.equal((await appel(ancien, relais + '/api/v1/moi')).statut, 200);
  await ancien.goto(site + '/mon-compte');
  assert.equal(ancien.url(), site + '/mon-compte');
  await ancien.getByText('Alex Atelier', { exact: false }).first().waitFor();
  await c.close();
  console.log(
    'F · une ancienne fermeture différée a vu une autre connexion sur le même appareil. Le compte du collègue reste connecté, aucune fiche transférée.',
  );
}

export async function modifierAcces(p, alias, suspendre) {
  await p.goto(site + '/admin/relais');
  await p
    .locator('.lignes-relais a')
    .filter({ hasText: new RegExp(alias, 'i') })
    .first()
    .click();
  await p
    .getByText(alias + '@exemple.test')
    .first()
    .waitFor();
  const dossier = p.locator('.decisions-rares');
  if (suspendre) {
    await dossier.locator('summary').click();
    await dossier.locator('textarea').fill('Fin temporaire de la collecte d’essai.');
  }
  await bouton(dossier, suspendre ? 'Suspendre la collecte' : 'Rétablir la collecte').click();
  await dossier
    .getByText(suspendre ? 'Rétablir la collecte' : 'Suspendre la collecte')
    .first()
    .waitFor();
}

async function suspendre(profil, taille) {
  const admin = await (await profil(bureau)).newPage();
  await administrer(admin);
  const { c, p, retour, fiche, ecritures } = await ouvrirHorsReseau(
    profil,
    taille,
    'alex',
    'École de la Passerelle',
  );
  await modifierAcces(admin, 'alex', true);
  try {
    const lecture = p.waitForResponse((r) => r.url() === relais + '/api/v1/moi');
    await retour();
    assert.equal((await lecture).status(), 403);
    await verrou(p).waitFor();
    await p.getByText(/Accès relais suspendu/).waitFor();
    assert.deepEqual(ecritures, []);
    assert.equal(nombreRecu([fiche.id]), 0);
    const [ici] = await surTelephone(p);
    assert.ok(ici.photos === 1 && ici.contact && ici.etat === 'a_envoyer');
    await capture(p, 'p09-suspendu-' + taille.width);
    const autres = await c.newPage();
    await autres.goto(site + '/mon-compte');
    assert.equal(autres.url(), site + '/mon-compte');
    await autres.goto(ecole + '/');
    assert.equal(new URL(autres.url()).origin, ecole);
    assert.match(await autres.locator('body').innerText(), /Alex Atelier/);
    assert.equal((await autres.goto(relais + '/')).status(), 403);
    await c.close();
  } finally {
    await modifierAcces(admin, 'alex', false);
  }
  console.log(
    'F · suspension par l’administration pendant la coupure. 403 avant tout dépôt, brouillon et pièces conservés, accès école et compte inchangés. Rétablissement explicite du témoin.',
  );
}

export async function verifierPartage(taille = tel, essai) {
  await dansChrome(async (profil) => {
    for (const action of [
      sortieEcole,
      confirmationAncienne,
      suspendre,
      sortieCollecteFermee,
      sortieMemeNavigateur,
    ])
      if (!essai || action.name === essai) await action(profil, taille);
  });
}
if (import.meta.main)
  await verifierPartage(
    process.argv.includes('--bureau') ? bureau : tel,
    process.argv.slice(2).find((a) => !a.startsWith('--')),
  );
