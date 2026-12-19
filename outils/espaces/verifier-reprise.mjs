import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { bureau, tel, dansChrome, entree, largeur, site, relais, appel } from './chrome.mjs';
import { instance, espace, version, fichier, lire, executer } from './environnement.mjs';
import { verifierCatalogue } from './verifier-catalogue.mjs';
import { sante, tracerEtat, memoireVersion } from './version.mjs';
import { attendu } from './verifier-version.mjs';
import { sql, rapprocherOctets, verifierCible } from './inventaire.mjs';
import { liste, capture } from './telephone.mjs';
import { administrer } from './admin.mjs';
import {
  collecter,
  entrer,
  ecoleTemoin,
  lireReleve,
  voirSuivi,
  verifierPhoto,
  voirEnAdministration,
} from './terrain.mjs';

const temoins = [ecoleTemoin('École des Lucioles', 5), ecoleTemoin('École des Palétuviers', 6)];

async function catalogue(p) {
  for (const [numero, lieu] of [
    [458203, 'Pointe-Noire'],
    [458202, 'Rive'],
  ]) {
    assert.equal((await p.goto(site + '/ecoles/' + numero + '/')).status(), 200);
    await p.getByRole('heading', { name: 'École des Pirogues', exact: true }).waitFor();
    const contenu = await p.locator('main').innerText();
    assert.ok(contenu.includes(lieu) && contenu.includes(String(numero)));
    assert.doesNotMatch(contenu, /@exemple|témoin privé|[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}/i);
    await largeur(p);
    await capture(p, 'p10-' + numero + '-' + p.viewportSize().width);
  }
  for (const adresse of ['458206', 'grand-marche-458206']) {
    assert.equal((await p.goto(site + '/ecoles/' + adresse + '/')).status(), 404);
    assert.doesNotMatch(await p.locator('body').innerText(), /Grand Marché/);
  }
  await capture(p, 'p10-retrait-' + p.viewportSize().width);
  await entree(p, 'temporaire', relais + '/');
  await p.getByRole('heading', { name: 'Accès refusé' }).waitFor();
  assert.equal((await appel(p, relais + '/api/v1/moi')).statut, 403);
}
async function documents(profil, admin, taille, photos) {
  const c = await collecter(profil, taille);
  const p = await c.newPage();
  const autre = await (await collecter(profil, taille)).newPage();
  await entrer(p);
  assert.equal(await memoireVersion(p), version);
  await entrer(autre, 'alex');
  await admin.setViewportSize(taille);
  for (const temoin of temoins) {
    const f = await lireReleve(p, temoin);
    assert.equal(f.auteur, 'relais');
    const [chemin, info] = Object.entries(photos).find(([, detail]) => detail.id === f.photo);
    assert.equal(info.rapport, f.id);
    assert.equal(info.sha256, f.sha256);
    assert.equal(info.auteur, sql("select id from users where email='relais@exemple.test'"));
    await liste(p);
    const src = await voirSuivi(p, f, 'p10-photo-' + f.n + '-' + taille.width);
    await verifierPhoto(p, src, info.sha256);
    const octets = await p.evaluate(
      async (url) =>
        new Uint8Array(
          await (await fetch(url, { mode: 'same-origin', redirect: 'error' })).arrayBuffer(),
        ).toBase64(),
      src,
    );
    assert.ok(
      readFileSync(fichier('stockage/app/private', chemin)).equals(Buffer.from(octets, 'base64')),
    );
    assert.equal((await appel(autre, src)).statut, 404);
    assert.ok(!(await appel(autre, relais + '/api/v1/moi/releves')).texte.includes(temoin.nom));
    await voirEnAdministration(admin, f, 'p10-admin-' + f.n + '-' + taille.width);
  }
  await c.close();
  await autre.context().close();
  console.log(
    'G · ' +
      taille.width +
      ' px · homonyme sans mandat et Rive lisibles. Retrait et suspension maintenus. Deux relevés intacts, photos identiques octet par octet. Autre auteur refusé, contact relu avec double vérification.',
  );
}

export function mesurer() {
  const frontal = Number(lire('frontal.pid'));
  const postgres = Number(lire('pg/postmaster.pid').split('\n')[0]);
  const liste = executer('ps', ['-ax', '-o', 'pid=,ppid=,rss='])
    .trim()
    .split('\n')
    .map((l) => l.trim().split(/\s+/).map(Number));
  function rss(pid) {
    const enfants = liste.filter(([, pere]) => pere === pid);
    return liste.find(([id]) => id === pid)[2] + enfants.reduce((s, [id]) => s + rss(id), 0);
  }
  const taille = (d) => Number(executer('du', ['-sk', d]).split(/\s+/)[0]);
  console.log(
    JSON.stringify({
      version,
      unite: 'Kio',
      paquet: taille(join(espace, 'versions', version)),
      instance: taille(fichier()),
      photos: taille(fichier('stockage/app/private')),
      rssFrontalEtPHP: rss(frontal),
      rssPostgreSQL: rss(postgres),
    }),
  );
}

export async function verifierReprise() {
  assert.ok(['reprise', 'demonstration'].includes(instance));
  assert.equal(
    existsSync(join(espace, 'recette')),
    false,
    'Ranger la source avant de vérifier la reprise.',
  );
  assert.equal(JSON.parse(lire('restauration.json')).version, version);
  verifierCible();
  assert.equal(sql("select count(*) from pg_database where datname='ntanova_source_test'"), '0');
  await sante(version);
  await verifierCatalogue();
  assert.deepEqual(tracerEtat(), attendu);
  const photos = rapprocherOctets();
  assert.equal(Object.keys(photos).length, 2);
  await dansChrome(async (profil, navigateur) => {
    console.log(
      'Google Chrome ' + navigateur.version() + ' · ' + instance + ' · ' + version.slice(0, 8),
    );
    const admin = await (await profil()).newPage();
    await administrer(admin);
    for (const taille of [tel, bureau]) {
      const visite = await (await profil(taille)).newPage();
      await catalogue(visite);
      await visite.context().close();
      await documents(profil, admin, taille, photos);
    }
  });
  assert.deepEqual(tracerEtat(), attendu);
  mesurer();
}
if (import.meta.main) await verifierReprise();
