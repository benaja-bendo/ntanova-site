import assert from 'node:assert/strict';
import { createHash, randomUUID } from 'node:crypto';
import { expect } from '@playwright/test';
import { fichier } from './environnement.mjs';
import { entree, relais, site, largeur, tel } from './chrome.mjs';
import { sql } from './verifier-catalogue.mjs';
import { envoyerSansBonus, ligneDeFiche } from '../../apps/relais/tests/parcours/aides.ts';

export const empreinte = (octets) => createHash('sha256').update(octets).digest('hex');
export const bouton = (p, name) => p.getByRole('button', { name, exact: true });
export const lien = (p, name) => p.getByRole('link', { name, exact: true });
export const collecter = (profil, taille = tel) =>
  profil(taille, {
    permissions: ['geolocation'],
    geolocation: { latitude: -4.71721, longitude: 11.93154, accuracy: 7 },
  });
export const aliasUnique = () => randomUUID().slice(0, 6);

export async function pret(p) {
  await bouton(p, 'Ajouter une école').waitFor();
  await p.waitForFunction(async () => {
    const db = await new Promise((ok, ko) => {
      const a = indexedDB.open('ntanova-relais');
      a.onsuccess = () => ok(a.result);
      a.onerror = () => ko(a.error);
    });
    try {
      const cles = await new Promise((ok, ko) => {
        const q = db.transaction('memoire').objectStore('memoire').getAllKeys();
        q.onsuccess = () => ok(q.result);
        q.onerror = () => ko(q.error);
      });
      return cles.some((c) => c.endsWith(':ecoles'));
    } finally {
      db.close();
    }
  });
  await p.waitForFunction(() => navigator.serviceWorker.controller !== null);
  await largeur(p);
  assert.equal(await p.getByRole('link', { name: 'Ma paie' }).count(), 0);
  assert.equal(await p.locator('a[href^="http"]').count(), 0);
}
export async function entrer(p, alias = 'relais') {
  await entree(p, alias, relais + '/');
  await pret(p);
}

// Une enseigne typographique entièrement fictive. Le JPEG passe par le traitement normal de l'application.
export async function exemplePhoto(c, nom, enregistrer = false) {
  const photo = await c.newPage();
  try {
    await photo.setViewportSize({ width: 1120, height: 720 });
    await photo.setContent(
      '<!doctype html><html lang="fr"><style>body{margin:0;background:#f8efdb;color:#075b50;padding:55px;font:700 29px sans-serif;text-align:center}section{border:10px solid;border-radius:22px;display:grid;align-content:space-evenly;box-sizing:border-box;height:610px;padding:20px;background:#fffcf3}small{font-size:30px;letter-spacing:7px}b{font:700 86px/1.05 Georgia,serif;text-wrap:balance}span{margin:auto;padding:17px 38px;background:#ffcd52;border-radius:50px;color:#21302a}</style><section><small>ENSEIGNE FICTIVE</small><b></b><span>NTanova · Essai local</span></section></html>',
    );
    await photo.locator('b').evaluate((titre, texte) => {
      titre.textContent = texte;
    }, nom);
    return await photo.screenshot({
      type: 'jpeg',
      quality: 90,
      ...(enregistrer ? { path: fichier('enseigne-essai.jpg') } : {}),
    });
  } finally {
    await photo.close();
  }
}
export const ecoleTemoin = (nom, n = 1) => ({
  nom,
  n,
  latitude: -4.71231 - n * 0.004,
  longitude: 11.93521 + n * 0.003,
  numero: '24206123456' + n,
  repere: 'Face au jardin d’essai ' + n,
});
export async function saisir(p, temoin, image, { confirmation = true, capture } = {}) {
  const { nom, n, latitude, longitude, repere } = temoin;
  if (!temoin.aDistance) await p.context().setGeolocation({ latitude, longitude, accuracy: 7 });
  await bouton(p, 'Ajouter une école').click();
  await p.getByRole('heading', { name: 'Photo et lieu' }).waitFor();
  await p
    .locator('input[type=file]')
    .first()
    .setInputFiles({ name: 'enseigne.jpg', mimeType: 'image/jpeg', buffer: image });
  await p.getByAltText("La photo de l'enseigne").waitFor();
  if (temoin.aDistance) {
    await p.getByText(/gardez la localisation désactivée/).waitFor();
    assert.doesNotMatch(await p.locator('body').innerText(), /Réglages Système/);
    await bouton(p, 'Je ne suis pas devant l’école').click();
    await p.getByLabel('Position fictive de l’école').fill(latitude + ', ' + longitude);
    await p.getByText('Position saisie à distance', { exact: true }).first().waitFor();
  } else {
    await p.getByText('Position prise').waitFor();
  }
  if (capture) {
    await p.evaluate(() => scrollTo(0, 0));
    await p.screenshot({ path: fichier(capture + '.png') });
  }
  await p.getByLabel('Comment la trouver ?').fill(repere);
  await largeur(p);
  await bouton(p, 'Suivant').click();
  await p.getByLabel("Nom de l'établissement").fill(nom);
  await bouton(p, 'Primaire').click();
  await largeur(p);
  await bouton(p, 'Suivant').click();
  await bouton(p, 'Oui').click();
  await bouton(p.getByRole('group', { name: 'Qui ?' }), 'Promoteur').click();
  await p.getByLabel('La personne accepte que NTanova lui écrive sur WhatsApp').check();
  await p.getByLabel(/Son WhatsApp/).fill('06 123 45 6' + n);
  await largeur(p);
  if (!confirmation) return;
  await envoyerSansBonus(p);
  await p.getByRole('heading', { name: 'Mes fiches' }).waitFor();
  await ligneDeFiche(p, nom).waitFor();
  await largeur(p);
}

export async function lireReleve(p, temoin) {
  const { nom, latitude, longitude, repere, numero } = temoin;
  const requete = await p.evaluate(async () => {
    const r = await fetch('/api/v1/moi/releves', { headers: { Accept: 'application/json' } });
    return { statut: r.status, cache: r.headers.get('cache-control'), donnees: await r.json() };
  });
  assert.equal(requete.statut, 200);
  assert.match(requete.cache, /no-store/);
  assert.ok(!JSON.stringify(requete.donnees).includes(numero));
  const trouves = requete.donnees.filter((r) => r.nomEnseigne === nom);
  assert.equal(trouves.length, 1, nom);
  const [recu] = trouves;
  assert.ok(Math.abs(recu.position.latitude - latitude) < 0.000001);
  assert.ok(Math.abs(recu.position.longitude - longitude) < 0.000001);
  assert.equal(recu.precisionM, temoin.aDistance ? null : 7);
  assert.deepEqual(recu.niveaux, ['primaire']);
  assert.equal(recu.repere, repere);
  assert.equal(recu.statut, 'a_valider');
  assert.equal(recu.pageEnLigne, null);
  assert.equal(recu.campusId, null);
  assert.equal(recu.aContact, true);
  assert.deepEqual(recu.photos, ['signboard']);
  assert.match(recu.id, /^[a-f0-9-]{36}$/);
  const lecture = sql(
    "select r.id,split_part(u.email,'@',1),p.id,p.sha256 from school_reports r join users u on u.id=r.author_id join school_report_contacts c on c.school_report_id=r.id join school_report_photos p on p.school_report_id=r.id where r.status='soumis' and r.campus_id is null and r.request_id='" +
      recu.id +
      "'",
  );
  assert.equal(lecture.split('\n').length, 1);
  const [id, auteur, photo, sha256] = lecture.split('|');
  assert.match(id, /^[a-f0-9-]{36}$/);
  assert.match(sha256, /^[a-f0-9]{64}$/);
  return { ...temoin, id, requete: recu.id, auteur, photo, sha256 };
}

export async function voirSuivi(p, fiche, capture) {
  const ligne = ligneDeFiche(p, fiche.nom);
  await ligne.getByRole('link').click();
  await bouton(p, 'Voir les photos reçues').waitFor();
  await bouton(p, 'Voir les photos reçues').click();
  const image = p.getByRole('img', { name: /Photo reçue/ });
  await expect.poll(() => image.evaluate((img) => img.naturalWidth)).toBeGreaterThan(0);
  await p.getByText(/contact envoyé à NTanova/).waitFor();
  assert.ok(!(await p.locator('body').innerText()).includes(fiche.numero));
  assert.ok(!(await p.locator('body').innerText()).includes('paie'));
  await largeur(p);
  if (capture) {
    await image.evaluate((img) => img.scrollIntoView({ block: 'center', behavior: 'instant' }));
    await p.screenshot({ path: fichier(capture + '.png') });
  }
  return image.getAttribute('src');
}

export async function voirEnAdministration(p, fiche, capture) {
  const chemin = site + '/admin/signalements/' + fiche.id;
  await p.goto(site + '/admin/signalements');
  const ligne = p.locator('a[href="' + chemin + '"]');
  if (await ligne.count()) await ligne.click();
  else await p.goto(chemin);
  await p.getByRole('heading', { name: fiche.nom, exact: true }).waitFor();
  const photo = p.getByRole('img', { name: 'Enseigne', exact: true });
  await expect.poll(() => photo.evaluate((img) => img.naturalWidth)).toBeGreaterThan(0);
  const src = await photo.getAttribute('src');
  await verifierPhoto(p, src, fiche.sha256);
  await p.getByText(/Position relevée/).waitFor();
  await p.getByText(fiche.repere, { exact: true }).waitFor();
  await p.getByText('Contacts privés de la direction').click();
  await p.getByText('WhatsApp · +' + fiche.numero).waitFor();
  await largeur(p);
  await p.getByText('Contacts privés de la direction').click();
  if (capture) {
    await photo.scrollIntoViewIfNeeded();
    await p.screenshot({ path: fichier(capture + '.png') });
  }
}

export async function verifierPhoto(p, url, sha256) {
  assert.equal(new URL(url).origin, new URL(p.url()).origin);
  const rep = await p.evaluate(async (url) => {
    const r = await fetch(url, { mode: 'same-origin', redirect: 'error' });
    const octets = await r.arrayBuffer();
    return {
      statut: r.status,
      cache: r.headers.get('cache-control'),
      hash: new Uint8Array(await crypto.subtle.digest('SHA-256', octets)).toHex(),
    };
  }, url);
  assert.equal(rep.statut, 200);
  assert.match(rep.cache, /no-store/);
  assert.equal(rep.hash, sha256);
}
