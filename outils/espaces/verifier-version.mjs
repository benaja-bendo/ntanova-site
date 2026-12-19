import assert from 'node:assert/strict';
import { expect } from '@playwright/test';
import { dansChrome, site, relais, bureau, tel } from './chrome.mjs';
import { administrer } from './admin.mjs';
import {
  collecter,
  entrer,
  exemplePhoto,
  ecoleTemoin,
  saisir,
  lireReleve,
  voirEnAdministration,
  bouton,
  pret,
  lien,
} from './terrain.mjs';
import { accueil, surTelephone, capture } from './telephone.mjs';
import { modifierAcces } from './verifier-partage.mjs';
import { version, instance, noms } from './environnement.mjs';
import { requete } from './verifier-hotes.mjs';
import { verifierVersion } from './paquet.mjs';
import { inventorierBase, comparerBase, rapprocherOctets } from './inventaire.mjs';
import { basculer, sante, tracerEtat, garder, memoireVersion } from './version.mjs';

export const attendu = {
  fiches: '2',
  retrait: 'retiree',
  suspension: 'suspendue',
  privilege: '0',
  attributions: '0',
  provenance: '1',
  catalogue: '7',
  droits: 'retire,suspendu',
  restreint: '1',
};
async function transfert(p, temoin, avant) {
  await expect
    .poll(async () => (await surTelephone(p)).find((f) => f.id === avant.id)?.etat, {
      timeout: 15000,
    })
    .toBe('envoyee');
  const lu = await lireReleve(p, temoin);
  assert.equal(lu.sha256, avant.sha256);
  assert.equal(lu.auteur, 'relais');
  assert.equal(lu.requete, avant.id);
  return lu;
}
async function verifierVersionAncienne(profil, nouvelle) {
  const c = await collecter(profil, tel);
  const p = await c.newPage();
  const ancienne = ecoleTemoin('École des Lucioles', 5);
  const recente = ecoleTemoin('École des Palétuviers', 6);
  const images = await Promise.all([exemplePhoto(c, ancienne.nom), exemplePhoto(c, recente.nom)]);
  await entrer(p);
  assert.equal(await memoireVersion(p), version);
  await c.setOffline(true);
  await p.reload();
  await pret(p);
  await saisir(p, ancienne, images[0]);
  const [attente] = await surTelephone(p);
  assert.ok(attente.contact && attente.photos === 1 && attente.etat === 'a_envoyer');
  await capture(p, 'p10-avant');
  const changement = await basculer(nouvelle);
  assert.equal(await memoireVersion(p), version);
  const debut = p.waitForResponse(
    (r) => r.request().method() === 'POST' && r.url() === relais + '/api/v1/releves',
  );
  await c.setOffline(false);
  const rep = await debut;
  assert.equal(rep.headers()['x-ntanova-version'], nouvelle);
  assert.equal(rep.status(), 201);
  const premier = await transfert(p, ancienne, attente);
  assert.equal(await memoireVersion(p), version);
  console.log(
    'G · l’application installée ' +
      version.slice(0, 8) +
      ' a envoyé sa fiche hors ligne au serveur ' +
      nouvelle.slice(0, 8) +
      '.',
  );
  await p.evaluate(async () => {
    await (await navigator.serviceWorker.ready).update();
  });
  const recharger = bouton(p, 'Recharger');
  await recharger.waitFor({ timeout: 15000 });
  // La mise à jour reste volontaire. Une autre saisie en attente doit survivre au changement de version.
  await c.setOffline(true);
  await accueil(p);
  await saisir(p, recente, images[1]);
  const seconde = (await surTelephone(p)).find((f) => f.nom === recente.nom);
  assert.equal(seconde.etat, 'a_envoyer');
  await capture(p, 'p10-attente');
  await recharger.click();
  await p.waitForFunction(
    (v) => document.querySelector('meta[name=version-relais]')?.content === v,
    nouvelle,
    { timeout: 15000 },
  );
  const conservee = (await surTelephone(p)).find((f) => f.id === seconde.id);
  assert.deepEqual(conservee, seconde);
  await p.getByText('Hors ligne', { exact: true }).first().waitFor();
  await c.setOffline(false);
  const deuxieme = await transfert(p, recente, seconde);
  await lien(p, 'Compte').click();
  await p
    .getByText('Version ' + nouvelle.slice(0, 7), { exact: false })
    .first()
    .waitFor();
  await capture(p, 'p10-version');
  await c.close();
  console.log(
    'G · mise à jour volontaire hors réseau, seconde fiche conservée avec auteur, contact et image à l’identique puis transmise.',
  );
  return { fiches: [premier, deuxieme], changement };
}

async function retraits(profil, fiches) {
  const p = await (await profil(bureau)).newPage();
  await administrer(p);
  for (const fiche of fiches) await voirEnAdministration(p, fiche);
  await modifierAcces(p, 'temporaire', true);
  await p.goto(site + '/admin/publication');
  const fiche = p.locator('article').filter({ hasText: '458206' });
  await fiche.locator('summary').click();
  await fiche.locator('textarea').fill('Fin de la publication d’essai du Grand Marché.');
  await bouton(fiche, 'Retirer la fiche').click();
  assert.equal((await requete(noms[0], '/ecoles/458206/')).statusCode, 404);
  await p.context().close();
  assert.deepEqual(tracerEtat(), attendu);
  console.log(
    'G · deux signalements privés en attente, retrait de la fiche du Grand Marché et suspension d’un relais en administration.',
  );
}

export async function verifierChangement(nouvelle) {
  assert.equal(instance, 'recette');
  assert.ok(version && nouvelle && version !== nouvelle);
  assert.notEqual(verifierVersion(version).relais, verifierVersion(nouvelle).relais);
  await sante(version);
  assert.deepEqual(tracerEtat(), {
    ...attendu,
    fiches: '0',
    retrait: 'publiee',
    suspension: '',
    privilege: '1',
  });
  await dansChrome(async (profil) => {
    const rapport = await verifierVersionAncienne(profil, nouvelle);
    garder({ ancienne: version, nouvelle, ...rapport });
    await retraits(profil, rapport.fiches);
  });
  const apresEcriture = inventorierBase();
  const octets = rapprocherOctets();
  const retour = await basculer(version);
  comparerBase(apresEcriture, inventorierBase());
  assert.deepEqual(octets, rapprocherOctets());
  assert.deepEqual(tracerEtat(), attendu);
  await dansChrome(async (profil) => {
    const c = await collecter(profil, bureau);
    const p = await c.newPage();
    await entrer(p);
    assert.equal(await memoireVersion(p), version);
    assert.equal((await p.goto(site + '/ecoles/458206/')).status(), 404);
    await c.close();
  });
  await basculer(nouvelle);
  assert.deepEqual(tracerEtat(), attendu);
  console.log(
    'G · retour au code précédent en ' +
      retour +
      ' ms. Identifiants, écritures, droits, retrait et empreintes des fichiers inchangés.',
  );
}
if (import.meta.main) await verifierChangement(process.argv[2]);
