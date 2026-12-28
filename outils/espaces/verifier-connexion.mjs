import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import {
  dansChrome,
  bureau,
  tel,
  site,
  ecole,
  relais,
  entree,
  remplirConnexion,
  sortir,
} from './chrome.mjs';
import { sql } from './verifier-catalogue.mjs';

const compte = site + '/mon-compte';
const champ = (url, nom) => new URL(url).searchParams.get(nom);
const reference = (url) => createHash('sha256').update(champ(url, 'state')).digest('hex');

async function statut(page, adresse, attendu) {
  const reponse = await page.goto(adresse);
  assert.equal(reponse.status(), attendu, new URL(adresse).pathname);
  if (attendu === 400) {
    await page.getByText('Connexion interrompue').first().waitFor();
  }
}

async function suspendreRedirection(page, source) {
  const session = await page.context().newCDPSession(page);
  let cible;
  await session.send('Fetch.enable', {
    patterns: [{ urlPattern: source + '*', requestStage: 'Response', resourceType: 'Document' }],
  });
  session.on('Fetch.requestPaused', async ({ requestId, responseHeaders, responseStatusCode }) => {
    if (responseStatusCode !== 302) return session.send('Fetch.continueRequest', { requestId });
    cible = responseHeaders.find((h) => h.name.toLowerCase() === 'location')?.value;
    await session.send('Fetch.fulfillRequest', {
      requestId,
      responseCode: 200,
      responseHeaders: [
        { name: 'Content-Type', value: 'text/plain' },
        ...responseHeaders.filter((h) => h.name.toLowerCase() === 'set-cookie'),
      ],
      body: Buffer.from('Pause de recette locale').toString('base64'),
    });
  });
  await page.goto(ecole + '/');
  await session.detach();
  assert.ok(cible, 'Redirection attendue pour la recette.');
  return cible;
}

async function retours(profil) {
  const a = await profil(),
    b = await profil(bureau);
  const page = await a.newPage(),
    tiers = await b.newPage();
  await entree(page, 'page');
  const debut = () => suspendreRedirection(page, ecole + '/');
  const accord = () => suspendreRedirection(page, site + '/connexion/autoriser');
  let demande = await debut();
  assert.equal(champ(demande, 'code_challenge_method'), 'S256');
  for (const [cle, valeur] of [
    ['redirect_uri', relais + '/connexion/retour'],
    ['redirect_uri', ecole + '/connexion/retour/suite'],
    ['code_challenge_method', 'plain'],
    ['code_challenge', 'a'.repeat(43)],
    ['state', 'inconnu'],
    ['scope', 'administration'],
  ]) {
    const fausse = new URL(demande);
    fausse.searchParams.set(cle, valeur);
    await statut(page, fausse.href, 400);
  }
  await statut(page, demande + '&scope=connexion', 400);
  sql(
    "update browser_authorizations set expires_at = now() - interval '1 minute' where state_hash='" +
      reference(demande) +
      "'",
  );
  await statut(page, demande, 400);
  const expire = await accord();
  sql(
    "update browser_authorizations set expires_at = now() - interval '1 minute' where state_hash='" +
      reference(expire) +
      "'",
  );
  await statut(page, expire, 400);
  const altere = new URL(await accord());
  altere.searchParams.set('code', 'invalide');
  await statut(page, altere.href, 400);
  const retour = await accord();
  await statut(tiers, retour, 400);
  await statut(page, retour.replace(ecole, relais), 400);
  await statut(page, retour, 200);
  assert.equal(new URL(page.url()).origin, ecole);
  await statut(page, retour, 400);
  assert.equal(
    sql("select count(*) from browser_authorizations where state_hash='" + reference(retour) + "'"),
    '0',
  );
  assert.equal(sql('select count(*) from oauth_access_tokens where not revoked'), '0');
  assert.equal(sql('select count(*) from oauth_refresh_tokens where not revoked'), '0');
  await statut(tiers, compte, 200);
  assert.equal(tiers.url(), site + '/login');
  console.log(
    'Retours refusés · URI, portée, PKCE, état, doublon, deux expirations, code altéré, autre profil, autre hôte, rejeu. Aucun jeton utilisable.',
  );
}
export async function verifierConnexion() {
  await dansChrome(async (profil) => {
    for (const [adresse, taille] of [
      [compte, tel],
      [ecole + '/', bureau],
      [relais + '/', tel],
    ]) {
      const contexte = await profil(taille);
      let saisies = 0;
      contexte.on('request', (req) => {
        if (req.url() === site + '/login' && req.method() === 'POST') saisies++;
      });
      const page = await contexte.newPage();
      await entree(page, adresse === ecole + '/' ? 'alex' : 'relais', adresse);
      await page.waitForURL(new URL(adresse).origin + '/**');
      for (const origine of [ecole, relais, site]) {
        await statut(page, origine === site ? compte : origine + '/', 200);
        assert.equal(new URL(page.url()).origin, origine);
        assert.doesNotMatch(new URL(page.url()).pathname, /^\/(?:login|connexion)/);
        assert.equal(await page.evaluate(() => document.cookie.includes('ntanova-')), false);
      }
      assert.equal(saisies, 1);
      const cookies = (await contexte.cookies()).filter((c) =>
        c.name.startsWith('__Host-ntanova-'),
      );
      assert.equal(cookies.length, 3);
      assert.equal(new Set(cookies.map((c) => c.value)).size, 3);
      assert.ok(
        cookies.every(
          (c) =>
            c.path === '/' &&
            c.httpOnly &&
            c.secure &&
            c.sameSite === 'Lax' &&
            !c.domain.startsWith('.'),
        ),
      );
      console.log(
        new URL(adresse).hostname +
          ' · ' +
          taille.width +
          ' px · une saisie · École → Relais → Mon compte · 3 cookies limités à leur hôte.',
      );
      await contexte.close();
    }
    const a = await profil(),
      b = await profil();
    const p = await a.newPage(),
      voisin = await b.newPage();
    await entree(p, 'alex', ecole + '/');
    await entree(voisin, 'alex', relais + '/');
    assert.equal(new URL(voisin.url()).origin, relais);
    await p.goto(compte);
    const ancien = await a.newPage();
    // Au téléphone, la sortie est dans « Plus » : l’ancien onglet y reste ouvert avec son jeton périmé.
    await ancien.goto(compte + '/plus');
    await sortir(p);
    await p.waitForURL((url) => url.pathname !== '/mon-compte/plus');
    await p.goto(ecole + '/');
    assert.equal(p.url(), site + '/login');
    await remplirConnexion(p, 'visite');
    assert.equal(new URL(p.url()).origin, ecole);
    assert.doesNotMatch(await p.locator('body').innerText(), /Alex Atelier/);
    const envoi = ancien.waitForResponse((r) => r.url() === site + '/logout');
    await ancien.getByRole('button', { name: 'Se déconnecter', exact: true }).click();
    assert.equal((await envoi).status(), 419);
    await statut(p, relais + '/', 403);
    await voisin.goto(compte);
    assert.equal(voisin.url(), compte);
    assert.match(await voisin.locator('body').innerText(), /Alex Atelier/);
    console.log(
      'Changement de compte sans accès au relais · autre profil du premier titulaire toujours connecté.',
    );
    await retours(profil);
  });
}
if (import.meta.main) await verifierConnexion();
