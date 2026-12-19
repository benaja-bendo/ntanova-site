import { chromium } from '@playwright/test';
import assert from 'node:assert/strict';
import https from 'node:https';
import { optionsChrome, noms, ports, lire, artisan } from './environnement.mjs';

export const site = 'https://' + noms[0];
export const ecole = 'https://' + noms[1];
export const relais = 'https://' + noms[2];
export function requete(
  hote,
  path,
  method = 'GET',
  servername = noms.includes(hote) ? hote : noms[0],
) {
  return new Promise((resolve, reject) => {
    const req = https.request(
      {
        hostname: '127.0.0.1',
        headers: { host: hote },
        servername,
        port: ports.https,
        ca: lire('cert.pem'),
        method,
        path,
        timeout: 5000,
      },
      (res) => {
        res.resume();
        resolve(res);
      },
    );
    req.on('timeout', () => req.destroy(new Error('Hôte sans réponse')));
    req.on('error', reject);
    req.end();
  });
}

async function verifier() {
  for (const [h, chemin, methode, statut] of [
    ['inconnu.ntanova.test', '/up', 'GET', 421],
    [noms[1], '/admin', 'GET', 404],
    [noms[2], '/admin', 'GET', 404],
    [noms[1], '/mon-compte', 'GET', 404],
    [noms[1], '/login', 'GET', 404],
    [noms[0], '/mon-ecole/invitations', 'POST', 404],
    [noms[0], '/storage/fichier', 'GET', 404],
    [noms[0], '/admin', 'GET', 302],
  ]) {
    const rep = await requete(h, chemin, methode);
    assert.equal(rep.statusCode, statut, methode + ' ' + h + chemin);
    if (statut >= 400) assert.equal(rep.headers.location, undefined);
  }
  assert.equal((await requete(noms[1], '/up', 'GET', noms[0])).statusCode, 421);
  const routes = JSON.parse(artisan(['route:list', '--json']));
  for (const r of routes) {
    if (r.uri === 'up' || r.uri.startsWith('_boost/')) continue;
    assert.ok(noms.includes(r.domain), r.uri);
    if (r.uri.startsWith('admin') || r.uri === 'login' || r.uri.startsWith('email/'))
      assert.equal(r.domain, noms[0], r.uri);
    if (r.uri.startsWith('mon-ecole/') && r.method.includes('POST'))
      assert.equal(r.domain, noms[1], r.uri);
    if (r.uri.startsWith('api/v1/')) assert.equal(r.domain, noms[2], r.uri);
  }
  const navigateur = await chromium.launch({ channel: 'chrome', args: optionsChrome() });
  try {
    console.log('Google Chrome ' + navigateur.version() + ' · ' + routes.length + ' routes');
    const contexte = await navigateur.newContext({ viewport: { width: 360, height: 800 } });
    const erreurs = [];
    const page = await contexte.newPage();
    page.on('request', (req) => {
      const u = new URL(req.url());
      if (u.protocol === 'https:' && noms.includes(u.hostname)) return;
      if (u.protocol !== 'data:') erreurs.push(u.host);
    });
    for (const origine of [site, ecole, relais]) {
      const reponse = await page.goto(origine + '/');
      assert.equal(reponse.status(), 200);
      assert.equal(await page.evaluate(() => window.isSecureContext), true);
      assert.ok((await reponse.securityDetails())?.protocol?.startsWith('TLS'));
      await page.locator('h1').first().waitFor();
      console.log(
        origine,
        (await reponse.securityDetails()).protocol,
        (await page.locator('h1').first().innerText()).slice(0, 55),
      );
      const liens = await page
        .locator('a[href],form[action]')
        .evaluateAll((ls) => ls.map((l) => l.href ?? l.action));
      for (const lien of liens)
        assert.ok([site, ecole, relais].includes(new URL(lien).origin), lien);
    }
    assert.deepEqual(erreurs, []);
  } finally {
    await navigateur.close();
  }
}
if (import.meta.main) await verifier();
