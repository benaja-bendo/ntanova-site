import assert from 'node:assert/strict';
import { expect } from '@playwright/test';
import { bouton, lien, pret } from './terrain.mjs';
import { site, relais, largeur, remplirConnexion } from './chrome.mjs';
import { fichier } from './environnement.mjs';
import { sql } from './verifier-catalogue.mjs';

export const verrou = (p) => p.getByRole('heading', { name: 'Application verrouillée' });
export const liste = async (p) => {
  await lien(p, 'Mes fiches').click();
  await p.getByRole('heading', { name: 'Mes fiches', exact: true }).waitFor();
};
export const accueil = async (p) => {
  await lien(p, 'Collecte').click();
  await bouton(p, 'Ajouter une école').waitFor();
};
export async function fermer(p) {
  await lien(p, 'Compte').click();
  await bouton(p, 'Se déconnecter').click();
  await p.getByRole('alertdialog').getByRole('button', { name: /^Me déconnecter/ }).click();
  await verrou(p).waitFor();
  await largeur(p);
}
export async function rouvrir(p, alias) {
  await lien(p, 'Se connecter').click();
  await p.waitForURL(site + '/login');
  await remplirConnexion(p, alias);
  await pret(p);
}

export async function surTelephone(p) {
  assert.equal(new URL(p.url()).origin, relais);
  return p.evaluate(async () => {
    const base = await new Promise((ok, ko) => {
      const a = indexedDB.open('ntanova-relais');
      a.onsuccess = () => ok(a.result);
      a.onerror = () => ko(a.error);
    });
    try {
      const fiches = await new Promise((ok, ko) => {
        const lire = base.transaction('fiches').objectStore('fiches').getAll();
        lire.onsuccess = () => ok(lire.result);
        lire.onerror = () => ko(lire.error);
      });
      return Promise.all(
        fiches.map(async (f) => {
          const image = f.photos[0]?.blob;
          const sha256 = image
            ? new Uint8Array(
                await crypto.subtle.digest('SHA-256', await image.arrayBuffer()),
              ).toHex()
            : null;
          return {
            id: f.id,
            nom: f.nomEnseigne,
            auteur: f.compteId ?? null,
            etat: f.etat,
            contact: !!f.contact,
            photos: f.photos.filter((p) => p.blob).length,
            sha256,
            raison: f.rejet?.message,
            etape: f.dernierEchec?.etape,
          };
        }),
      );
    } finally {
      base.close();
    }
  });
}
// Deux contre-exemples créés uniquement dans le profil jetable des essais.
export async function injecterArchives(p) {
  assert.equal(new URL(p.url()).origin, relais);
  return p.evaluate(async () => {
    const base = await new Promise((ok, ko) => {
      const a = indexedDB.open('ntanova-relais');
      a.onsuccess = () => ok(a.result);
      a.onerror = () => ko(a.error);
    });
    try {
      const tx = base.transaction('fiches', 'readwrite');
      const magasin = tx.objectStore('fiches');
      const q = magasin.getAll();
      const orpheline = crypto.randomUUID(),
        invalide = crypto.randomUUID();
      q.onsuccess = () => {
        const modele = q.result[0];
        const ancienne = {
          ...modele,
          id: orpheline,
          nomEnseigne: 'Ancienne sans auteur',
          photos: modele.photos.map((p) => ({ ...p, id: crypto.randomUUID() })),
        };
        delete ancienne.compteId;
        magasin.add(ancienne);
        magasin.add({
          ...modele,
          id: invalide,
          nomEnseigne: 'École de la latitude impossible',
          position: { latitude: 110, longitude: 10 },
          photos: modele.photos.map((p) => ({ ...p, id: crypto.randomUUID() })),
        });
      };
      await new Promise((ok, ko) => {
        tx.oncomplete = ok;
        tx.onabort = () => ko(tx.error);
      });
      return { orpheline, invalide };
    } finally {
      base.close();
    }
  });
}
export function nombreRecu(ids) {
  assert.ok(ids.length > 0 && ids.every((id) => /^[a-f0-9-]{36}$/.test(id)));
  return Number(
    sql("select count(*) from school_reports where request_id in ('" + ids.join("','") + "')"),
  );
}

export async function verifierCache(p) {
  const chemins = await p.evaluate(async () => {
    const urls = [];
    for (const cle of await caches.keys())
      for (const requete of await (await caches.open(cle)).keys()) urls.push(requete.url);
    return urls;
  });
  assert.ok(chemins.length > 10);
  for (const url of chemins) {
    const u = new URL(url);
    assert.equal(u.origin, relais);
    assert.match(
      u.pathname,
      /^\/(?:index\.html|assets\/|icones\/|polices\/|manifest\.webmanifest|apple-touch-icon\.png|favicon\.svg)/,
    );
  }
  assert.equal(
    await p.evaluate(() =>
      Object.keys(localStorage).some((k) => /session|token|faux|auth/.test(k)),
    ),
    false,
  );
}

export async function couperSeulement(p) {
  const session = await p.context().newCDPSession(p);
  const changer = (offline) =>
    session.send('Network.emulateNetworkConditions', {
      offline,
      latency: 0,
      downloadThroughput: -1,
      uploadThroughput: -1,
    });
  await session.send('Network.enable');
  await changer(true);
  await p.waitForFunction(() => !navigator.onLine);
  return async () => {
    await changer(false);
    await p.waitForFunction(() => navigator.onLine);
    await session.detach();
  };
}

// Chrome interrompt la réponse seulement après le 201 de Laravel. Les octets sont déjà en base ou sur disque.
export async function perdreLesAccuses(p) {
  const session = await p.context().newCDPSession(p);
  const perdus = new Set();
  const erreurs = [];
  await session.send('Fetch.enable', {
    patterns: ['releves', 'contacts', 'photos/*'].map((chemin) => ({
      urlPattern: relais + '/api/v1/' + chemin,
      requestStage: 'Response',
    })),
  });
  session.on('Fetch.requestPaused', ({ requestId, request, responseStatusCode }) => {
    const route = new URL(request.url).pathname.split('/')[3];
    const perdre = responseStatusCode === 201 && !perdus.has(route);
    if (perdre) perdus.add(route);
    void (
      perdre
        ? session.send('Fetch.failRequest', { requestId, errorReason: 'ConnectionReset' })
        : session.send('Fetch.continueRequest', { requestId })
    ).catch((e) => erreurs.push(e));
  });
  return async () => {
    await expect
      .poll(() => [...perdus].sort(), { timeout: 15000 })
      .toEqual(['contacts', 'photos', 'releves']);
    await session.send('Fetch.disable');
    await session.detach();
    assert.deepEqual(erreurs, []);
  };
}

export async function capture(p, nom) {
  await largeur(p);
  await p.screenshot({ path: fichier(nom + '.png') });
}
