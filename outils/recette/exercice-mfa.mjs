#!/usr/bin/env node
// La double vérification de l'administration et la CSP, par la VRAIE API et un VRAI navigateur (lot 0, volet 3,
// ticket 248), sur la pile ÉPHÉMÈRE `source` seulement, avec des comptes et des données fictifs. À la main, jamais en CI :
//
//   node outils/recette/exercice-mfa.mjs
//
//   1. une pile neuve (toutes les migrations du dépôt, TOTP ouvert par `supabase/config.toml`) ;
//   2. Ada et Basile administrateurs, Odile compte ordinaire, Rémi relais actif ; une photo de relevé dans le stockage ;
//   3. exigence éteinte : rien ne change ; enrôlement de deux facteurs TOTP chacun (le second : le secours) ; l'activation
//      refusée tant qu'il en manque un, puis accordée par la maintenance SQL ;
//   4. exigence active, par l'API et Storage : Ada en aal1 refusée, en aal2 servie, par son facteur de secours aussi ; Odile
//      en aal2 refusée ; Basile retiré pendant sa session ; le service refusé ; la maintenance ouverte ;
//   5. la perte des facteurs : récupération par la maintenance, effet sur la session ouverte et son renouvellement, accès
//      fermé jusqu'au nouvel enrôlement, puis rouvert ;
//   6. le site construit contre cette pile, servi par Wrangler avec sa CSP bloquante, dans Chromium : en-tête reçu,
//      connexion Google (le script et le cadre de Google), administration vérifiée par TOTP puis appareil de secours ajouté,
//      photo signée du stockage, relais (photo, position), carte, formulaire envoyé à la vraie base ; aucune violation ;
//   7. le retour arrière SQL : refusé tant que l'exigence est active, et quand son réglage manque (ligne ou table) ;
//      accordé une fois l'exigence éteinte par la maintenance ; puis, sur cette base « d'avant la migration », Ada déjà
//      enrôlée saisit son code dans le navigateur et atteint le tableau de bord ;
//   8. la pile effacée, vérifié.
import { spawn, spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { codeNeuf } from './totp.mjs';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
const JETON = randomUUID();
const env = {
  ...process.env,
  NTANOVA_RECETTE_JETON: JETON,
  NTANOVA_RECETTE_PID: String(process.pid),
};
const PORT_SITE = 4471;

let echecs = 0;
let total = 0;
const constat = (vrai, texte) => {
  total += 1;
  if (!vrai) echecs += 1;
  console.log(`${vrai ? 'OK    ' : 'ÉCHEC '} ${texte}`);
};
const etape = (titre) => console.log(`\n— ${titre}`);
const pile = (...args) => {
  const r = spawnSync(PILE, args, { encoding: 'utf8', env });
  if (r.status !== 0)
    throw new Error(`pile-ephemere ${args.join(' ')} : ${(r.stderr ?? '').trim()}`);
  return (r.stdout ?? '').trim();
};
const sql = (requete) => pile('psql', 'source', '-Atc', requete);
const attendre = (ms) => new Promise((r) => setTimeout(r, ms));

const FICHE = 'c0000000-0000-4000-8000-00000000e301';
const CHEMIN = `${FICHE}/${randomUUID()}.jpg`;
const construction = mkdtempSync(join(tmpdir(), 'ntanova-mfa-'));
let verrouille = false;
let serveur = null;
let navigateur = null;
try {
  // 1. La pile -----------------------------------------------------------------------------------------------------
  etape('Verrou et pile éphémère');
  console.log(pile('verrouiller'));
  verrouille = true;
  console.log(pile('demarrer', 'source'));
  const S = JSON.parse(pile('etat', 'source'));
  for (const a of [S.API_URL, S.DB_URL]) {
    const u = new URL(a);
    if (u.hostname !== '127.0.0.1' || !u.port.startsWith('564'))
      throw new Error(`Cible refusée : ${u.host}`);
  }

  const appel = async (
    chemin,
    { methode = 'GET', jeton, corps, cle = S.PUBLISHABLE_KEY, brut, type } = {},
  ) => {
    const r = await fetch(`${S.API_URL}${chemin}`, {
      method: methode,
      headers: {
        apikey: cle,
        Authorization: `Bearer ${jeton ?? cle}`,
        'Content-Type': type ?? 'application/json',
      },
      body: brut ?? (corps === undefined ? undefined : JSON.stringify(corps)),
    });
    const texte = await r.text();
    let json;
    try {
      json = texte ? JSON.parse(texte) : null;
    } catch {
      json = null;
    }
    return { statut: r.status, json };
  };
  const rpc = (f, corps, jeton, cle) =>
    appel(`/rest/v1/rpc/${f}`, { methode: 'POST', corps: corps ?? {}, jeton, cle });
  const refuse = (r) => r.statut >= 400 && r.json?.code === '42501';
  const claims = (jeton) => JSON.parse(Buffer.from(jeton.split('.')[1], 'base64url').toString());
  const connexion = async (p) => {
    const r = await appel('/auth/v1/token?grant_type=password', {
      methode: 'POST',
      corps: { email: p.courriel, password: p.motDePasse },
    });
    if (r.statut !== 200) throw new Error(`Connexion de ${p.cle} : ${r.statut}`);
    return r.json;
  };
  // Enrôle un facteur TOTP et le confirme : la session renvoyée est en aal2.
  const enroler = async (session, nom) => {
    const e = await appel('/auth/v1/factors', {
      methode: 'POST',
      jeton: session.access_token,
      corps: { factor_type: 'totp', friendly_name: nom },
    });
    if (e.statut !== 200)
      throw new Error(`Enrôlement ${nom} : ${e.statut} ${JSON.stringify(e.json)}`);
    const nouvelle = await verifier(session, e.json.id, e.json.totp.secret);
    return { facteur: e.json.id, secret: e.json.totp.secret, session: nouvelle };
  };
  const verifier = async (session, facteur, secret) => {
    const c = await appel(`/auth/v1/factors/${facteur}/challenge`, {
      methode: 'POST',
      jeton: session.access_token,
      corps: {},
    });
    const v = await appel(`/auth/v1/factors/${facteur}/verify`, {
      methode: 'POST',
      jeton: session.access_token,
      corps: { challenge_id: c.json?.id, code: await codeNeuf(secret) },
    });
    if (v.statut !== 200) throw new Error(`Vérification : ${v.statut} ${JSON.stringify(v.json)}`);
    return v.json;
  };
  const estAdmin = async (j) => (await rpc('est_admin', {}, j)).json === true;
  const vueEnsemble = (j) => rpc('admin_overview', { p_days: 1 }, j);
  const photos = async (j) =>
    (
      await appel('/storage/v1/object/list/releves', {
        methode: 'POST',
        jeton: j,
        corps: { prefix: FICHE, limit: 10 },
      })
    ).json;
  const signer = (j) =>
    appel(`/storage/v1/object/sign/releves/${CHEMIN}`, {
      methode: 'POST',
      jeton: j,
      corps: { expiresIn: 60 },
    });

  // 2. Comptes et données fictives ----------------------------------------------------------------------------------
  etape('Comptes et données fictives');
  const personnes = Object.fromEntries(
    ['ada', 'basile', 'odile', 'remi'].map((k) => [
      k,
      { cle: k, courriel: `${k}@recette.invalid`, motDePasse: `recette-${randomUUID()}` },
    ]),
  );
  for (const p of Object.values(personnes)) {
    const r = await appel('/auth/v1/admin/users', {
      methode: 'POST',
      cle: S.SECRET_KEY,
      jeton: S.SECRET_KEY,
      corps: {
        email: p.courriel,
        password: p.motDePasse,
        email_confirm: true,
        user_metadata: { given_name: p.cle },
      },
    });
    if (r.statut !== 200) throw new Error(`Compte ${p.cle} : ${r.statut}`);
    p.id = r.json.id;
  }
  const { ada, basile, odile, remi } = personnes;
  sql(`
    insert into prive.admins (id) values ('${ada.id}'), ('${basile.id}');
    select public.activer_relais('${remi.id}', (select id from public.lots where nom = 'Tié-Tié'));
    insert into public.field_submissions (id, relay_id, taken_at, sign_name) values ('${FICHE}', '${remi.id}', now(), '[Exemple] Relevé');
    select prive.renew_public_request_secret();`);
  const envoi = await appel(`/storage/v1/object/releves/${CHEMIN}`, {
    methode: 'POST',
    cle: S.SECRET_KEY,
    jeton: S.SECRET_KEY,
    brut: readFileSync(join(RACINE, 'tests/parcours/fichiers/enseigne.jpg')),
    type: 'image/jpeg',
  });
  constat(
    envoi.statut === 200,
    `Une photo de relevé fictive dans le stockage (HTTP ${envoi.statut})`,
  );

  // 3. Exigence éteinte, enrôlements, activation --------------------------------------------------------------------
  etape('Exigence éteinte : rien ne change ; enrôlements ; activation');
  let sAda = await connexion(ada);
  constat(
    claims(sAda.access_token).aal === 'aal1' && (await estAdmin(sAda.access_token)),
    'Ada en aal1 : administratrice, comme avant',
  );
  const accesAal1 = (await rpc('mon_acces_admin', {}, sAda.access_token)).json;
  constat(
    accesAal1?.aal2_exige === false && accesAal1?.niveau === 'aal1',
    `Son statut : ${JSON.stringify(accesAal1)}`,
  );
  const ada1 = await enroler(sAda, 'Téléphone');
  constat(
    claims(ada1.session.access_token).aal === 'aal2',
    'Ada confirme son premier facteur : session en aal2',
  );
  const ada2 = await enroler(ada1.session, 'Secours');
  sAda = ada2.session;
  const b1 = await enroler(await connexion(basile), 'Téléphone');
  const refusActivation = spawnSync(
    PILE,
    ['psql', 'source', '-Atc', "select prive.exiger_aal2_admin(true, 'recette')"],
    { encoding: 'utf8', env },
  );
  constat(
    refusActivation.status !== 0 && /Deux facteurs/.test(refusActivation.stderr),
    'Activation refusée : Basile n’a qu’un facteur',
  );
  const b2 = await enroler(b1.session, 'Secours');
  const sBasile = b2.session;
  const o1 = await enroler(await connexion(odile), 'Téléphone');
  const sOdile = o1.session;
  constat(
    sql("select prive.exiger_aal2_admin(true, 'recette : deux facteurs chacun')") ===
      '{"aal2_exige": true}',
    'La maintenance SQL active l’exigence',
  );
  const refusApi = await appel('/rest/v1/rpc/exiger_aal2_admin', {
    methode: 'POST',
    jeton: sAda.access_token,
    corps: { p_exige: false, p_motif: 'x' },
  });
  constat(
    refusApi.statut === 404 || refusApi.statut >= 400,
    `Personne ne la change par l’API (HTTP ${refusApi.statut})`,
  );

  // 4. Exigence active --------------------------------------------------------------------------------------------
  etape('Exigence active, par l’API et Storage');
  const adaAal1 = await connexion(ada);
  constat(!(await estAdmin(adaAal1.access_token)), 'Ada en aal1 : pas l’administration');
  constat(
    refuse(await vueEnsemble(adaAal1.access_token)),
    'aal1 : une fonction d’administration refuse (42501)',
  );
  constat(
    (await appel('/rest/v1/field_submissions?select=id', { jeton: adaAal1.access_token })).json
      ?.length === 0,
    'aal1 : aucun relevé',
  );
  constat(
    Array.isArray(await photos(adaAal1.access_token)) &&
      (await photos(adaAal1.access_token)).length === 0,
    'aal1 : le stockage ne liste aucune photo',
  );
  constat((await signer(adaAal1.access_token)).statut >= 400, 'aal1 : aucune photo signée');
  const statutAal1 = (await rpc('mon_acces_admin', {}, adaAal1.access_token)).json;
  constat(
    statutAal1?.administrateur === true && statutAal1?.acces === false,
    'aal1 : elle lit son seul statut, qui l’envoie au second facteur',
  );
  const adaVerifiee = await verifier(adaAal1, ada1.facteur, ada1.secret);
  constat(
    await estAdmin(adaVerifiee.access_token),
    'Même session vérifiée (aal2) : l’administration s’ouvre',
  );
  constat(
    (await vueEnsemble(adaVerifiee.access_token)).statut === 200,
    'aal2 : la vue d’ensemble répond',
  );
  constat(
    (await photos(adaVerifiee.access_token))?.length === 1,
    'aal2 : le stockage liste la photo',
  );
  const signee = await signer(adaVerifiee.access_token);
  constat(signee.statut === 200 && !!signee.json?.signedURL, 'aal2 : la photo se signe');
  const adaSecours = await verifier(await connexion(ada), ada2.facteur, ada2.secret);
  constat(
    await estAdmin(adaSecours.access_token),
    'Connexion de secours : le second facteur ouvre aussi l’administration',
  );
  constat(
    !(await estAdmin(sOdile.access_token)) && refuse(await vueEnsemble(sOdile.access_token)),
    'Odile, compte ordinaire en aal2 : refusée',
  );
  constat((await photos(sOdile.access_token))?.length === 0, 'Odile en aal2 : aucune photo');
  constat(await estAdmin(sBasile.access_token), 'Basile en aal2 : administrateur…');
  sql(`delete from prive.admins where id = '${basile.id}'`);
  constat(
    !(await estAdmin(sBasile.access_token)) && refuse(await vueEnsemble(sBasile.access_token)),
    '… rôle retiré pendant sa session : refusé à l’appel suivant',
  );
  constat(
    refuse(await vueEnsemble(S.SECRET_KEY)) ||
      refuse(await rpc('admin_overview', { p_days: 1 }, S.SECRET_KEY, S.SECRET_KEY)),
    'Le service (clé secrète) : refusé',
  );
  constat(
    sql("select 'ouverte' from (select public.exiger_admin_session()) x") === 'ouverte',
    'La maintenance SQL du propriétaire reste ouverte, hors de l’API',
  );

  // 5. Perte des facteurs et récupération -------------------------------------------------------------------------------
  etape('Perte des facteurs : récupération par la maintenance');
  constat(
    sql(
      `select prive.reinitialiser_double_verification('${ada.id}', 'recette : deux appareils perdus')`,
    ).includes('"facteurs": 2'),
    'La maintenance efface ses deux facteurs et ses sessions',
  );
  constat(
    !(await estAdmin(adaSecours.access_token)),
    'Son jeton aal2 encore valide ne passe plus, sans attendre son expiration',
  );
  const renouveler = await appel('/auth/v1/token?grant_type=refresh_token', {
    methode: 'POST',
    corps: { refresh_token: adaSecours.refresh_token },
  });
  constat(
    renouveler.statut >= 400,
    `Son jeton de renouvellement est refusé (HTTP ${renouveler.statut})`,
  );
  const apres = await connexion(ada);
  constat(
    !(await estAdmin(apres.access_token)),
    'Nouvelle connexion : aal1, sans facteur, accès fermé',
  );
  const facteurs = await appel('/auth/v1/user', { jeton: apres.access_token });
  constat(
    (facteurs.json?.factors ?? []).length === 0,
    'Plus aucun facteur : l’écran mènera au nouvel enrôlement',
  );
  const ada3 = await enroler(apres, 'Téléphone neuf');
  constat(
    await estAdmin(ada3.session.access_token),
    'Nouvel enrôlement vérifié : l’accès se rouvre',
  );
  constat(
    sql("select string_agg(quoi, ',' order by id) from prive.journal_securite") ===
      'aal2_active,facteurs_reinitialises',
    'Le journal garde l’activation et la récupération',
  );

  // 6. Le site, sa CSP et un vrai navigateur ------------------------------------------------------------------------
  etape('Le site construit contre la pile, servi par Wrangler, dans Chromium');
  const site = join(construction, 'site');
  const google =
    /PUBLIC_GOOGLE_CLIENT_ID=(.*)/
      .exec(readFileSync(join(RACINE, '.env.example'), 'utf8'))?.[1]
      ?.trim() ?? '';
  const b = spawnSync('pnpm', ['exec', 'astro', 'build', '--outDir', site], {
    cwd: RACINE,
    encoding: 'utf8',
    env: {
      ...process.env,
      PUBLIC_ADAPTATEUR: 'supabase',
      PUBLIC_SUPABASE_URL: S.API_URL,
      PUBLIC_SUPABASE_PUBLISHABLE_KEY: S.PUBLISHABLE_KEY,
      PUBLIC_GOOGLE_CLIENT_ID: google,
      PUBLIC_FORMULAIRES: 'ouverts',
      PUBLIC_WHATSAPP: '242000000000',
    },
  });
  if (b.status !== 0) throw new Error(`Construction : ${b.stderr.slice(-500)}`);
  writeFileSync(
    join(construction, 'wrangler.json'),
    JSON.stringify({
      name: 'ntanova-recette-csp',
      compatibility_date: '2026-10-15',
      assets: {
        directory: site,
        not_found_handling: '404-page',
        html_handling: 'auto-trailing-slash',
      },
    }),
  );
  serveur = spawn(
    'pnpm',
    [
      'exec',
      'wrangler',
      'dev',
      '-c',
      join(construction, 'wrangler.json'),
      '--ip',
      '127.0.0.1',
      '--port',
      String(PORT_SITE),
    ],
    {
      cwd: RACINE,
      env: { ...process.env, WRANGLER_SEND_METRICS: 'false' },
      stdio: 'ignore',
    },
  );
  const ADRESSE = `http://127.0.0.1:${PORT_SITE}`;
  for (let i = 0; i < 60; i += 1) {
    if (
      await fetch(`${ADRESSE}/`).then(
        (r) => r.ok,
        () => false,
      )
    )
      break;
    await attendre(1000);
  }
  const entete = (await fetch(`${ADRESSE}/admin/`)).headers.get('content-security-policy') ?? '';
  constat(
    entete.startsWith("default-src 'self'; script-src 'self' 'sha256-") &&
      entete.includes(`connect-src 'self' ${new URL(S.API_URL).origin}`),
    'L’en-tête reçu de Wrangler : la CSP bloquante, la base de la recette dans connect-src',
  );
  console.log(`  ${entete}`);

  const { chromium } = await import('@playwright/test');
  navigateur = await chromium.launch({
    args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream'],
  });
  const contexte = await navigateur.newContext({
    permissions: ['geolocation', 'camera'],
    geolocation: { latitude: -4.8, longitude: 11.9 },
  });
  await contexte.addInitScript(() => {
    window.__violations = [];
    document.addEventListener('securitypolicyviolation', (e) =>
      window.__violations.push(`${e.effectiveDirective} ${e.blockedURI}`),
    );
  });
  const violations = (page) => page.evaluate(() => window.__violations);
  // Une session ouverte par l'API, posée là où le client Supabase la garde (IndexedDB), comme après Google.
  const poserSession = async (page, adresse, session) => {
    await page.goto(adresse);
    // La base du téléphone existe dès que l'application a lu sa session (vide) : on attend sa table.
    await page.waitForFunction(
      () =>
        new Promise((ok) => {
          const o = indexedDB.open('ntanova-session');
          o.onsuccess = () => ok(o.result.objectStoreNames.contains('lignes'));
          o.onerror = () => ok(false);
        }),
      null,
      { timeout: 15000 },
    );
    await page.evaluate(
      ({ valeur }) =>
        new Promise((ok, ko) => {
          const o = indexedDB.open('ntanova-session');
          o.onsuccess = () => {
            const t = o.result.transaction('lignes', 'readwrite');
            t.objectStore('lignes').put({ cle: 'ntanova-session', valeur });
            t.oncomplete = () => ok(null);
            t.onerror = () => ko(t.error);
          };
          o.onerror = () => ko(o.error);
        }),
      { valeur: JSON.stringify(session) },
    );
    await page.reload();
  };

  // Google : le script et le cadre du bouton, sous la CSP. La connexion elle-même demande une origine déclarée chez
  // Google (essai.ntanova.com, ntanova.com) : ici, Google refuse l'origine de la recette, après que la CSP a laissé passer.
  const pGoogle = await contexte.newPage();
  const consoleGoogle = [];
  const reponsesGoogle = [];
  pGoogle.on('console', (m) => consoleGoogle.push(`${m.type()} ${m.text()}`.slice(0, 200)));
  pGoogle.on('response', (r) => {
    if (r.url().startsWith('https://accounts.google.com/gsi/'))
      reponsesGoogle.push(`${r.status()} ${new URL(r.url()).pathname}`);
  });
  await pGoogle.goto(`${ADRESSE}/admin/`);
  await pGoogle.waitForTimeout(6000);
  const scriptGoogle = await pGoogle.evaluate(() => typeof window.google?.accounts?.id);
  const cadreDemande = reponsesGoogle.some((r) => r.includes('/gsi/button'));
  const origineRefusee = consoleGoogle.some((l) => l.includes('origin is not allowed'));
  constat(
    scriptGoogle === 'object' && cadreDemande && (await violations(pGoogle)).length === 0,
    `Google : script chargé, cadre du bouton demandé, aucune violation (réponses : ${reponsesGoogle.join(', ')}${
      origineRefusee ? ' ; Google refuse cette origine non déclarée, comme attendu' : ''
    })`,
  );

  // L'administration : Ada en aal1 (exigence active) passe par la vérification TOTP, puis ajoute un appareil de secours.
  const pAdmin = await contexte.newPage();
  await poserSession(pAdmin, `${ADRESSE}/admin/`, await connexion(ada));
  await pAdmin.getByRole('heading', { name: 'Double vérification' }).waitFor();
  constat(
    (await pAdmin.getByRole('heading', { name: 'À valider' }).count()) === 0,
    'Administration en aal1 : l’écran demande le second facteur, rien d’autre',
  );
  await pAdmin.getByLabel('Code à six chiffres').fill(await codeNeuf(ada3.secret));
  await pAdmin.getByRole('button', { name: 'Vérifier' }).click();
  const ouverte = await pAdmin
    .getByRole('link', { name: /^Aujourd’hui/ })
    .first()
    .waitFor({ timeout: 15000 })
    .then(
      () => true,
      () => false,
    );
  constat(ouverte, 'Code juste : l’administration s’ouvre, avec les données de la vraie base');
  await pAdmin.goto(`${ADRESSE}/admin/#connexion`);
  await pAdmin.getByRole('button', { name: 'Ajouter un appareil de secours' }).click();
  await pAdmin.getByLabel('Nom de l’appareil').fill('Secours');
  await pAdmin.getByRole('button', { name: 'Afficher le code QR' }).click();
  await pAdmin.getByRole('img', { name: 'Code QR de la double vérification' }).waitFor();
  const qrCharge = await pAdmin
    .getByRole('img', { name: 'Code QR de la double vérification' })
    .evaluate((i) => i.naturalWidth > 0);
  const cle = (await pAdmin.locator('code').first().innerText()).trim();
  await pAdmin.getByLabel('Code à six chiffres').fill(await codeNeuf(cle));
  await pAdmin.getByRole('button', { name: 'Confirmer' }).click();
  const ajoute = await pAdmin
    .getByRole('listitem')
    .filter({ hasText: 'Secours' })
    .waitFor({ timeout: 15000 })
    .then(
      () => true,
      () => false,
    );
  constat(
    qrCharge && ajoute,
    'Appareil de secours ajouté depuis l’écran : code QR affiché (data:), confirmé par un code',
  );
  // Une photo du stockage, signée pour la session aal2 de la page, affichée sous la CSP.
  const affichee = await pAdmin
    .evaluate(
      async ({ url, chemin, apikey }) => {
        const brut = JSON.parse(
          await new Promise((ok) => {
            const o = indexedDB.open('ntanova-session');
            o.onsuccess = () => {
              const r = o.result.transaction('lignes').objectStore('lignes').get('ntanova-session');
              r.onsuccess = () => ok(r.result.valeur);
            };
          }),
        );
        const s = await fetch(`${url}/storage/v1/object/sign/releves/${chemin}`, {
          method: 'POST',
          headers: {
            Authorization: `Bearer ${brut.access_token}`,
            apikey,
            'Content-Type': 'application/json',
          },
          body: JSON.stringify({ expiresIn: 60 }),
        }).then((r) => r.json());
        const img = new Image();
        img.src = `${url}/storage/v1${s.signedURL}`;
        return new Promise((ok) => {
          img.onload = () => ok(img.naturalWidth > 0);
          img.onerror = () => ok(false);
        });
      },
      { url: S.API_URL, chemin: CHEMIN, apikey: S.PUBLISHABLE_KEY },
    )
    .catch(() => false);
  constat(affichee, 'Photo du relevé : signée par la session aal2, affichée sous la CSP');
  constat(
    (await violations(pAdmin)).length === 0,
    `Administration : aucune violation (${JSON.stringify(await violations(pAdmin))})`,
  );

  // Le relais : la vraie API, la photo et la position.
  const pRelais = await contexte.newPage();
  await poserSession(pRelais, `${ADRESSE}/relais/`, await connexion(remi));
  await pRelais.getByRole('button', { name: 'Ajouter une école' }).click({ timeout: 20000 });
  await pRelais
    .locator('input[type=file]')
    .first()
    .setInputFiles(join(RACINE, 'tests/parcours/fichiers/enseigne.jpg'));
  const position = await pRelais
    .getByText('Position prise')
    .waitFor({ timeout: 15000 })
    .then(
      () => true,
      () => false,
    );
  constat(
    position && (await violations(pRelais)).length === 0,
    'Relais : profil lu, photo et position prises, aucune violation',
  );

  // La carte, une fiche et S'orienter.
  const pPublic = await contexte.newPage();
  await pPublic.goto(`${ADRESSE}/ecoles/?vue=carte`);
  const carte = await pPublic
    .locator('canvas.maplibregl-canvas')
    .waitFor({ timeout: 20000 })
    .then(
      () => true,
      () => false,
    );
  await pPublic.waitForTimeout(2000);
  constat(
    carte && (await violations(pPublic)).length === 0,
    'Carte : MapLibre, son worker et les tuiles, aucune violation',
  );

  // Le formulaire de contact, envoyé à la vraie base.
  const pContact = await contexte.newPage();
  await pContact.goto(`${ADRESSE}/contact/`);
  await pContact.locator('[data-formulaire][data-etat="pret"]').waitFor();
  await pContact.getByLabel(/^Sujet/).selectOption('trouver');
  await pContact
    .getByLabel('Votre message')
    .fill('[Exemple] Un message de recette, sans donnée réelle.');
  await pContact.getByRole('radio', { name: 'Non, merci' }).check();
  await pContact.getByRole('button', { name: 'Envoyer le message', exact: true }).click();
  await pContact
    .locator('[data-confirmation], [data-refus]')
    .filter({ visible: true })
    .first()
    .waitFor({ timeout: 20000 })
    .catch(() => {});
  if (await pContact.locator('[data-refus]').isVisible()) {
    console.log(`  refus : ${(await pContact.locator('[data-refus]').innerText()).slice(0, 300)}`);
  }
  const reference = await pContact
    .locator('[data-ok-reference]')
    .innerText({ timeout: 20000 })
    .catch(() => '');
  constat(
    /^C-/.test(reference) &&
      sql('select count(*) from prive.public_requests') === '1' &&
      (await violations(pContact)).length === 0,
    `Formulaire : envoyé à la vraie base (${reference || 'pas de référence'}), aucune violation`,
  );

  // 7. Le retour arrière SQL, puis l'écran sur une base d'avant la migration -------------------------------------------
  etape('Retour arrière SQL, puis l’administration sur une base d’avant la migration');
  const RETOUR = join(
    RACINE,
    'supabase/retours/20261201200000_lot_0_mfa_administration.retour.sql',
  );
  // `avant` ouvre une transaction que le refus annule : la pile n'en garde rien.
  const retour = (avant = '') =>
    spawnSync(PILE, ['psql', 'source'], {
      encoding: 'utf8',
      env,
      input: `${avant}\n${readFileSync(RETOUR, 'utf8')}`,
    });
  const migrationPresente = () =>
    sql("select to_regprocedure('public.mon_acces_admin()') is not null") === 't';
  const rActive = retour();
  constat(
    rActive.status !== 0 && /exigence aal2 est active/.test(rActive.stderr) && migrationPresente(),
    'Retour refusé : l’exigence est active, rien n’a changé',
  );
  const rSansLigne = retour('begin; delete from prive.reglages_securite;');
  constat(
    rSansLigne.status !== 0 && /active ou illisible/.test(rSansLigne.stderr) && migrationPresente(),
    'Retour refusé : la ligne du réglage de sécurité manque',
  );
  const rSansTable = retour(
    'begin; alter table prive.reglages_securite rename to reglages_ailleurs;',
  );
  constat(
    rSansTable.status !== 0 && /introuvable/.test(rSansTable.stderr) && migrationPresente(),
    'Retour refusé : la table du réglage de sécurité manque',
  );
  sql("select prive.exiger_aal2_admin(false, 'recette : retour arrière décidé')");
  const rAccorde = retour();
  constat(
    rAccorde.status === 0 && !migrationPresente(),
    `Exigence éteinte par la maintenance : le retour passe${rAccorde.status === 0 ? '' : ` — ${rAccorde.stderr.trim()}`}`,
  );
  const apresRetour = await connexion(ada);
  // PostgREST relit son schéma après le retour : on attend qu'il ne connaisse plus la fonction.
  sql("notify pgrst, 'reload schema'");
  let statutSansFonction = 0;
  for (let i = 0; i < 20 && statutSansFonction !== 404; i += 1) {
    statutSansFonction = (await rpc('mon_acces_admin', {}, apresRetour.access_token)).statut;
    if (statutSansFonction !== 404) await attendre(500);
  }
  constat(
    statutSansFonction === 404 && (await estAdmin(apresRetour.access_token)),
    'Base d’avant la migration : `mon_acces_admin` absent, `est_admin()` comme avant',
  );
  // Ada a des facteurs vérifiés : l'écran lui demande son code. Sans le niveau lu dans le jeton, elle restait en aal1
  // après un code juste et tournait sur cet écran.
  const pAvant = await contexte.newPage();
  await poserSession(pAvant, `${ADRESSE}/admin/`, apresRetour);
  await pAvant.getByRole('heading', { name: 'Double vérification' }).waitFor({ timeout: 15000 });
  await pAvant.getByLabel('Code à six chiffres').fill(await codeNeuf(ada3.secret));
  await pAvant.getByRole('button', { name: 'Vérifier', exact: true }).click();
  const tableau = await pAvant
    .getByRole('link', { name: /^Aujourd’hui/ })
    .first()
    .waitFor({ timeout: 15000 })
    .then(
      () => true,
      () => false,
    );
  constat(
    tableau &&
      (await pAvant.getByText('Ta session n’a pas de second facteur').count()) === 0 &&
      (await violations(pAvant)).length === 0,
    'Ada, enrôlée, code juste sur une base d’avant la migration : le tableau de bord, sans bandeau aal1',
  );
} catch (e) {
  echecs += 1;
  console.error(`\nArrêt : ${e instanceof Error ? e.stack : e}`);
} finally {
  await navigateur?.close().catch(() => {});
  serveur?.kill();
  rmSync(construction, { recursive: true, force: true });
  if (verrouille) {
    etape('Nettoyage');
    try {
      console.log(pile('liberer'));
    } catch (e) {
      echecs += 1;
      console.error(e instanceof Error ? e.message : e);
    }
  }
  console.log(
    `\n${total - Math.min(echecs, total)} / ${total} constats vérifiés${echecs ? `, ${echecs} échec(s)` : ''}.`,
  );
  process.exitCode = echecs ? 1 : 0;
}
