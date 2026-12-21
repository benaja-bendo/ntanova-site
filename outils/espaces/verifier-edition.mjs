import assert from 'node:assert/strict';
import { get } from 'node:http';
import { spawn } from 'node:child_process';
import { join } from 'node:path';
import { setTimeout as pause } from 'node:timers/promises';
import { environnement, outils, laravel, instance, version, lire } from './environnement.mjs';
import { dansChrome, entree, site, ecole, bureau, tel } from './chrome.mjs';

assert.equal(instance, 'reprise');
assert.equal(JSON.parse(lire('restauration.json')).version, version);
const chemin = '/ecoles/centre-linguistique-les-palmiers-700001/';
const lien = chemin + '?formation=anglais&groupe=debutants';
const voisins = '/ecoles/groupe-scolaire-la-traversee-700003/';
const liste = '/ecoles/?q=anglais+soir';
const carte = '/carte/ecoles.geojson?q=anglais+soir';
const image = '/medias/700001/langues/apercu.webp';
const local = '127.0.0.1';
const lectures = [lien, chemin, liste, carte, voisins, '/'];
const temps = [];
const modifier = (geste) =>
  new Promise((resolve, reject) => {
    const enfant = spawn('php', [join(outils, 'edition-fictive.php'), geste], {
      cwd: laravel,
      env: { ...environnement(), NTANOVA_JEU: 'fictif' },
      stdio: 'inherit',
    });
    enfant.on('error', reject);
    enfant.on('exit', (code) => (code === 0 ? resolve() : reject(new Error('Échec de ' + geste))));
  });
async function lirePage(url) {
  return new Promise((resolve, reject) => {
    get(
      { host: local, port: 18081, path: url, headers: { Host: 'ntanova.localhost:18081' } },
      (reponse) => {
        let texte = '';
        reponse.setEncoding('utf8');
        reponse.on('data', (chunk) => {
          texte += chunk;
        });
        reponse.on('end', () =>
          resolve({ statut: reponse.statusCode, texte, cache: reponse.headers['cache-control'] }),
        );
        reponse.on('error', reject);
      },
    ).on('error', reject);
  });
}
let termine = false;
async function lireEnBoucle(index) {
  while (!termine) {
    const url = lectures[index++ % lectures.length];
    const debut = performance.now();
    const r = await lirePage(url);
    temps.push(performance.now() - debut);
    assert.ok(
      r.statut === 200 || (r.statut === 404 && url.startsWith(chemin)),
      url + ' ' + r.statut,
    );
    if (r.statut === 200) assert.match(r.cache, /no-store/);
    if (url.startsWith(chemin) && r.statut === 200) {
      assert.ok(!(r.texte.includes('18 h 15') && r.texte.includes('19 h 15')));
      assert.doesNotMatch(r.texte, /Créneau fictif|@exemple.test/);
    }
    await pause(20);
  }
}
await dansChrome(async (profil) => {
  const a = await (await profil(tel)).newPage();
  const b = await (await profil(bureau, { javaScriptEnabled: false })).newPage();
  const direction = await (await profil(bureau)).newPage();
  await entree(direction, 'centre', ecole + '/');
  await direction.getByText('Formations et groupes de cours', { exact: false }).first().waitFor();
  const voisin = await lirePage(voisins);
  assert.equal(voisin.statut, 200);
  assert.equal((await lirePage(image)).statut, 200);
  for (const p of [a, b]) {
    assert.equal((await p.goto(site + lien)).status(), 200);
    assert.match(await p.locator('.choix-recu').innerText(), /Horaires à confirmer/);
  }
  const depart = performance.now();
  const charge = Promise.all(Array.from({ length: 6 }, (_, i) => lireEnBoucle(i)));
  try {
    for (const [etape, attendu] of [
      ['completer', /18 h 15/],
      ['corriger', /19 h 15/],
      ['groupe', /Ce choix n’est plus disponible/],
    ]) {
      await modifier(etape);
      await modifier('constater');
      for (const p of [a, b]) {
        const reponse = await p.reload();
        assert.equal(reponse.status(), 200);
        assert.equal(p.url(), site + lien);
        assert.match(await p.locator('main').innerText(), attendu);
        if (etape !== 'completer')
          assert.doesNotMatch(await p.locator('main').innerText(), /18 h 15/);
        if (etape === 'groupe')
          assert.doesNotMatch(await p.locator('main').innerText(), /19 h 15|Débutants du soir/);
      }
    }
    await modifier('retirer');
    for (const p of [a, b]) assert.equal((await p.reload()).status(), 404);
    for (const url of [
      image,
      chemin,
      lien,
      '/ecoles/700001/',
      '/partage/qr/700001.svg',
      '/partage/ecoles/centre-linguistique-les-palmiers-700001.png',
    ]) {
      assert.equal((await lirePage(url)).statut, 404, url);
    }
    for (const url of [
      liste,
      carte,
      '/recherche.json',
      '/sitemap.xml',
      '/llms.txt',
      '/ecoles/brazzaville/',
    ]) {
      const r = await lirePage(url);
      assert.equal(r.statut, 200, url);
      assert.doesNotMatch(r.texte, /700001|Centre linguistique Les Palmiers/);
    }
    assert.ok((await lirePage(voisins)).texte === voisin.texte, 'La fiche voisine a changé.');
    await direction.reload();
    assert.equal(new URL(direction.url()).origin, ecole);
    assert.match(await direction.locator('main').innerText(), /Directeur/);
  } finally {
    termine = true;
    await charge;
  }
  temps.sort((a, b) => a - b);
  console.log(
    JSON.stringify({
      lectures: temps.length,
      concurrence: 6,
      dureeMs: Math.round(performance.now() - depart),
      p95Ms: Math.round(temps[Math.ceil(temps.length * 0.95) - 1]),
      erreurs: 0,
    }),
  );
});
