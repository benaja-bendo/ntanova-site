#!/usr/bin/env node
// Lot A (retours de production du 03/12/2026) : « Mes espaces » et « Devenir relais » depuis Mon compte, par la VRAIE API
// et un VRAI navigateur, sur la pile ÉPHÉMÈRE `source` seulement, avec des comptes fictifs. À la main, jamais en CI :
//
//   node outils/recette/exercice-mon-compte.mjs
//
//   1. une pile neuve (toutes les migrations du dépôt) ; Ada administratrice, Rémi relais actif, Bruno inscrit relais
//      d'office AVANT que la candidature soit exigée (l'attente d'avant le 02/12), puis la candidature exigée et Claire,
//      compte neuf ;
//   2. ce que lit la liste « Relais » de l'administration (`relais` + `relay_identities`, par le jeton d'Ada) : Claire n'y
//      est pas ;
//   2 bis. lot E, « Mon profil » : Claire change son nom affiché comme l'écran (PATCH de `profiles` filtré sur son id, une
//      seule colonne, la ligne relue) : le nom revient normalisé, la date de création se lit ; 81 caractères sont refusés
//      (23514) ; la même requête sur le profil de Rémi ne touche rien ; une autre colonne est refusée ;
//   3. le site construit contre la pile, servi par Wrangler, dans Chromium à 360 × 640 : Claire, depuis Mon compte, ouvre
//      « Devenir relais NTanova » (rien ne part), puis envoie sa candidature par un double appui : une seule ligne, en
//      attente, à sa propre adresse ; l'écran dit « Candidature envoyée » ;
//   4. Bruno lit « Accès relais en attente », jamais « Candidature envoyée » ;
//   5. Ada : « Ouvrir l'administration » au premier écran ; l'admin s'ouvre directement sans seconde connexion, l'en-tête
//      public affiche la pastille connectée, et « Relais » montre la candidature de Claire une seule fois, à la bonne adresse ;
//   6. Rémi part de son profil après la déconnexion d'Ada : l'espace relais s'ouvre directement, un second onglet partage la
//      session, et « Se déconnecter » ferme tous les onglets ouverts ; aucune violation de la CSP ;
//   7. la pile effacée, vérifié.
//
// Google n'est pas joué (comme `exercice-session-ecole.mjs`) : son script est remplacé par un bouton d'essai, et la
// réponse de Supabase Auth à `grant_type=id_token` par celle, réelle, d'une connexion par mot de passe.
import { spawn, spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
const JETON = randomUUID();
const env = {
  ...process.env,
  NTANOVA_RECETTE_JETON: JETON,
  NTANOVA_RECETTE_PID: String(process.pid),
};
const PORT_SITE = 4474;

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

const GIS_ESSAI = `
window.google = { accounts: { id: {
  initialize: function (o) { window.__gis = o; },
  renderButton: function (el) {
    var b = document.createElement('button');
    b.type = 'button';
    b.textContent = 'Continuer avec Google (essai)';
    b.onclick = function () { window.__gis.callback({ credential: 'essai-' + (window.__compteEssai || '') }); };
    el.append(b);
  },
} } };`;

const construction = mkdtempSync(join(tmpdir(), 'ntanova-mon-compte-'));
let verrouille = false;
let serveur = null;
let navigateur = null;
try {
  // 1. La pile et les comptes -----------------------------------------------------------------------------------------
  etape('Verrou, pile éphémère et comptes fictifs');
  console.log(pile('verrouiller'));
  verrouille = true;
  console.log(pile('demarrer', 'source'));
  const S = JSON.parse(pile('etat', 'source'));
  for (const a of [S.API_URL, S.DB_URL]) {
    const u = new URL(a);
    if (u.hostname !== '127.0.0.1' || !u.port.startsWith('564'))
      throw new Error(`Cible refusée : ${u.host}`);
  }
  const API = new URL(S.API_URL).origin;
  const appel = async (chemin, { methode = 'GET', jeton, corps, cle = S.PUBLISHABLE_KEY } = {}) => {
    const r = await fetch(`${S.API_URL}${chemin}`, {
      method: methode,
      headers: {
        apikey: cle,
        Authorization: `Bearer ${jeton ?? cle}`,
        'Content-Type': 'application/json',
      },
      body: corps === undefined ? undefined : JSON.stringify(corps),
    });
    const texte = await r.text();
    let json;
    try {
      json = texte ? JSON.parse(texte) : null;
    } catch {
      json = null;
    }
    return { statut: r.status, json, texte };
  };
  const personnes = {};
  const creer = async (cle, prenom) => {
    const p = { cle, courriel: `${cle}@recette.invalid`, motDePasse: `recette-${randomUUID()}` };
    const r = await appel('/auth/v1/admin/users', {
      methode: 'POST',
      cle: S.SECRET_KEY,
      jeton: S.SECRET_KEY,
      corps: {
        email: p.courriel,
        password: p.motDePasse,
        email_confirm: true,
        user_metadata: { given_name: prenom },
      },
    });
    if (r.statut !== 200) throw new Error(`Compte ${cle} : ${r.statut}`);
    p.id = r.json.id;
    personnes[cle] = p;
    return p;
  };
  const connexion = async (p) => {
    const r = await appel('/auth/v1/token?grant_type=password', {
      methode: 'POST',
      corps: { email: p.courriel, password: p.motDePasse },
    });
    if (r.statut !== 200) throw new Error(`Connexion de ${p.cle} : ${r.statut}`);
    return r;
  };

  // Avant l'exigence : la première connexion inscrivait encore le relais en attente (Ada, Rémi et Bruno).
  const ada = await creer('ada', 'Ada');
  const remi = await creer('remi', 'Rémi');
  const bruno = await creer('bruno', 'Bruno');
  sql(`
    insert into prive.admins (id) values ('${ada.id}');
    select public.activer_relais('${remi.id}', (select id from public.lots where nom = 'Tié-Tié'));`);
  sql(`select prive.exiger_candidature_relais(true, 'Recette lot A : Mon compte')`);
  const claire = await creer('claire', 'Claire');
  constat(
    sql(`select statut from public.relais where id = '${bruno.id}'`) === 'en_attente' &&
      sql(`select count(*) from public.relais where id = '${claire.id}'`) === '0' &&
      sql(`select count(*) from public.profiles where id = '${claire.id}'`) === '1',
    'Bruno inscrit relais en attente avant l’exigence ; Claire, après, n’a que son profil',
  );

  // 2. Ce que lit la liste « Relais » de l'administration --------------------------------------------------------------
  etape('La liste « Relais » de l’administration, par la vraie API');
  ada.jeton = (await connexion(ada)).json.access_token;
  const listeAdmin = async () => {
    const relais = await appel('/rest/v1/relais?select=id,statut', { jeton: ada.jeton });
    const adresses = await appel('/rest/v1/rpc/relay_identities', {
      methode: 'POST',
      corps: {},
      jeton: ada.jeton,
    });
    if (relais.statut !== 200 || adresses.statut !== 200)
      throw new Error(`Liste admin : ${relais.statut} / ${adresses.statut}`);
    const parId = new Map(adresses.json.map((a) => [a.relay_id, a.email]));
    return relais.json.map((r) => ({ ...r, email: parId.get(r.id) ?? null }));
  };
  const avant = await listeAdmin();
  constat(
    !avant.some((r) => r.id === claire.id || r.email === claire.courriel) &&
      avant.some((r) => r.id === bruno.id && r.statut === 'en_attente'),
    'Claire, profil simple, est absente de la liste « Relais » ; Bruno y est en attente',
  );

  // 2 bis. Lot E : le nom affiché, comme `changerNom` (`src/infra/supabase/espace-ecole.ts`) -----------------------------
  etape('Lot E : changer son nom affiché par la vraie API');
  claire.jeton = (await connexion(claire)).json.access_token;
  const changerNom = (jeton, id, corps) =>
    fetch(`${S.API_URL}/rest/v1/profiles?id=eq.${id}&select=display_name`, {
      method: 'PATCH',
      headers: {
        apikey: S.PUBLISHABLE_KEY,
        Authorization: `Bearer ${jeton}`,
        'Content-Type': 'application/json',
        Prefer: 'return=representation',
        Accept: 'application/vnd.pgrst.object+json',
      },
      body: JSON.stringify(corps),
    }).then(async (r) => ({ statut: r.status, json: await r.json().catch(() => null) }));
  const nomRemi = sql(`select display_name from public.profiles where id = '${remi.id}'`);
  const sien = await changerNom(claire.jeton, claire.id, { display_name: '  Claire\t Mabiala ' });
  constat(
    sien.statut === 200 && sien.json?.display_name === 'Claire Mabiala',
    `Claire change son nom : relu « ${sien.json?.display_name} » (normalisé), statut ${sien.statut}`,
  );
  const lu = await appel(`/rest/v1/profiles?id=eq.${claire.id}&select=display_name,created_at`, {
    jeton: claire.jeton,
  });
  constat(
    lu.statut === 200 &&
      lu.json?.[0]?.display_name === 'Claire Mabiala' &&
      !!lu.json?.[0]?.created_at,
    'Mon compte relit son nom et sa date de création',
  );
  const long = await changerNom(claire.jeton, claire.id, { display_name: 'é'.repeat(81) });
  constat(
    long.statut === 400 &&
      long.json?.code === '23514' &&
      sql(`select display_name from public.profiles where id = '${claire.id}'`) ===
        'Claire Mabiala',
    `81 caractères : refusé (${long.statut} ${long.json?.code}), le nom reste « Claire Mabiala »`,
  );
  const autre = await changerNom(claire.jeton, remi.id, { display_name: 'Pas Rémi' });
  constat(
    autre.statut !== 200 &&
      sql(`select display_name from public.profiles where id = '${remi.id}'`) === nomRemi,
    `Le profil de Rémi : aucune ligne touchée (${autre.statut}), son nom inchangé`,
  );
  const colonne = await changerNom(claire.jeton, claire.id, { created_at: '2020-01-01T00:00:00Z' });
  constat(
    colonne.statut === 401 || colonne.statut === 403,
    `Une autre colonne que le nom : refusée (${colonne.statut})`,
  );

  // 3. Le site --------------------------------------------------------------------------------------------------------
  etape('Le site construit contre la pile, servi par Wrangler');
  const site = join(construction, 'site');
  const google =
    /PUBLIC_GOOGLE_CLIENT_ID=(.*)/
      .exec(readFileSync(join(RACINE, '.env.example'), 'utf8'))?.[1]
      ?.trim() || 'recette.apps.googleusercontent.com';
  const b = spawnSync('pnpm', ['exec', 'astro', 'build', '--outDir', site], {
    cwd: RACINE,
    encoding: 'utf8',
    env: {
      ...process.env,
      PUBLIC_ADAPTATEUR: 'supabase',
      PUBLIC_SUPABASE_URL: S.API_URL,
      PUBLIC_SUPABASE_PUBLISHABLE_KEY: S.PUBLISHABLE_KEY,
      PUBLIC_GOOGLE_CLIENT_ID: google,
      PUBLIC_WHATSAPP: '242000000000',
      PUBLIC_ESPACE_ECOLE: 'ouvert',
    },
  });
  if (b.status !== 0) throw new Error(`Construction : ${b.stderr.slice(-500)}`);
  writeFileSync(
    join(construction, 'wrangler.json'),
    JSON.stringify({
      name: 'ntanova-recette-mon-compte',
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
    { cwd: RACINE, env: { ...process.env, WRANGLER_SEND_METRICS: 'false' }, stdio: 'ignore' },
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

  const { chromium } = await import('@playwright/test');
  navigateur = await chromium.launch();
  const contexte = await navigateur.newContext({ viewport: { width: 360, height: 640 } });
  await contexte.addInitScript(() => {
    window.__violations = [];
    document.addEventListener('securitypolicyviolation', (e) =>
      window.__violations.push(`${e.effectiveDirective} ${e.blockedURI}`),
    );
  });
  await contexte.route('https://accounts.google.com/gsi/client', (r) =>
    r.fulfill({ status: 200, contentType: 'text/javascript', body: GIS_ESSAI }),
  );
  await contexte.route('https://accounts.google.com/gsi/style', (r) =>
    r.fulfill({ status: 200, contentType: 'text/css', body: '' }),
  );
  await contexte.route(`${API}/auth/v1/token?grant_type=id_token`, async (route) => {
    const corps = JSON.parse(route.request().postData() ?? '{}');
    const p = personnes[String(corps.id_token ?? '').replace(/^essai-/, '')];
    if (!p)
      return route.fulfill({ status: 400, contentType: 'application/json', body: '{"code":400}' });
    const r = await connexion(p);
    return route.fulfill({ status: 200, contentType: 'application/json', body: r.texte });
  });
  const appelsCandidature = [];
  contexte.on('request', (r) => {
    if (r.url().includes('/rpc/apply_as_relay')) appelsCandidature.push(r.url());
  });
  const seConnecter = async (page, cle) => {
    await page.evaluate((c) => (window.__compteEssai = c), cle);
    await page.getByRole('button', { name: 'Continuer avec Google (essai)' }).click();
  };
  const seDeconnecter = async (page) => {
    await page.getByRole('button', { name: 'Se déconnecter' }).click();
    await page.getByText('Vous êtes déconnecté sur cet appareil.').waitFor();
  };

  // 3. Claire candidate depuis Mon compte -----------------------------------------------------------------------------
  etape('Claire, profil simple : devenir relais depuis Mon compte');
  const page = await contexte.newPage();
  await page.goto(`${ADRESSE}/mon-compte/`);
  await seConnecter(page, 'claire');
  const espaces = page.getByRole('region', { name: 'Mes espaces' });
  await espaces.getByRole('button', { name: 'Devenir relais NTanova' }).click();
  await espaces.getByRole('link', { name: 'Lire le guide du relais' }).waitFor();
  await page.reload();
  await espaces.getByRole('button', { name: 'Devenir relais NTanova' }).waitFor();
  constat(
    appelsCandidature.length === 0 &&
      sql(`select count(*) from public.relais where id = '${claire.id}'`) === '0' &&
      (await espaces.getByRole('link', { name: /Ouvrir l’administration/ }).count()) === 0,
    'Ouvrir « Devenir relais », lire le lien du guide, actualiser : aucune candidature, aucun lien admin',
  );
  await espaces.getByRole('button', { name: 'Devenir relais NTanova' }).click();
  await espaces.getByRole('button', { name: 'Envoyer ma candidature' }).dblclick();
  await espaces.getByText('Candidature envoyée').waitFor();
  constat(
    sql(
      `select count(*) || ':' || min(statut::text) from public.relais where id = '${claire.id}'`,
    ) === '1:en_attente' &&
      sql(`select email from prive.relay_identity where relay_id = '${claire.id}'`) ===
        claire.courriel,
    `Double appui sur « Envoyer ma candidature » (${appelsCandidature.length} appel) : une seule ligne en attente, à l’adresse de Claire ; l’écran dit « Candidature envoyée »`,
  );
  await seDeconnecter(page);

  // 4. Bruno : une attente d'avant ----------------------------------------------------------------------------------
  etape('Bruno, inscrit d’office avant l’exigence');
  await seConnecter(page, 'bruno');
  await espaces.getByText('Accès relais en attente').waitFor();
  constat(
    (await espaces.getByText('Candidature envoyée').count()) === 0,
    'Bruno lit « Accès relais en attente », pas « Candidature envoyée »',
  );
  await seDeconnecter(page);

  // 5. Ada ouvre l'administration et retrouve Claire ------------------------------------------------------------------
  etape('Ada : l’administration depuis Mon compte (session unique), puis « Relais »');
  await seConnecter(page, 'ada');
  const lienAdmin = espaces.getByRole('link', { name: 'Ouvrir l’administration' });
  await lienAdmin.waitFor();
  const boite = await lienAdmin.boundingBox();
  constat(
    boite !== null && boite.y >= 0 && boite.y + boite.height <= 640,
    `Lien « Ouvrir l’administration » entier au premier écran (haut à ${Math.round(boite?.y ?? -1)} px sur 640)`,
  );
  // L'en-tête public reflète la session locale dans IndexedDB sans appel réseau.
  const ongletPublic = await contexte.newPage();
  await ongletPublic.goto(`${ADRESSE}/`);
  await ongletPublic.locator('header a[data-lien-compte][data-connecte="true"]').waitFor();
  constat(
    (await ongletPublic.locator('header [data-compte-rond]').innerText()) === 'A',
    'Sur le site public, l’en-tête montre l’état connecté (initiale A) depuis IndexedDB',
  );
  await lienAdmin.click();
  await page.getByRole('region', { name: 'Ce qui t’attend' }).waitFor({ timeout: 20000 });
  constat(true, 'L’administration s’ouvre directement depuis Mon compte, sans seconde connexion');
  await page.goto(`${ADRESSE}/admin/#relais`);
  await page.getByRole('heading', { name: 'Relais', level: 1 }).waitFor();
  await page.getByText(claire.courriel).first().waitFor({ timeout: 20000 });
  const apres = await listeAdmin();
  constat(
    (await page.getByText(claire.courriel).count()) === 1 &&
      apres.filter((r) => r.id === claire.id).length === 1 &&
      apres.filter((r) => r.email === claire.courriel).length === 1,
    'Dans « Relais », la candidature de Claire paraît une fois, à sa propre adresse',
  );

  // 6. Rémi part de son profil : session unique avec /relais/, second onglet et déconnexion globale -------------------
  etape('Rémi : session unique avec l’espace relais, second onglet et déconnexion globale');
  await page.goto(`${ADRESSE}/mon-compte/`);
  await page.locator('[data-compte]').waitFor();
  constat(
    (await page.locator('[data-compte]').innerText()).includes(ada.courriel),
    'Retour sur Mon compte depuis l’administration : Ada reste connectée sans reconnexion',
  );
  await seDeconnecter(page);
  await seConnecter(page, 'remi');
  await espaces.getByRole('link', { name: 'Ouvrir l’espace relais' }).click();
  await page.getByRole('heading', { name: /Bonjour/ }).waitFor({ timeout: 20000 });
  constat(true, 'L’espace relais s’ouvre directement pour Rémi, sans seconde connexion');

  const second = await contexte.newPage();
  await second.goto(`${ADRESSE}/mon-compte/`);
  await second.locator('[data-compte]').waitFor();
  constat(
    (await second.locator('[data-compte]').innerText()).includes(remi.courriel),
    'Un second onglet sur Mon compte reprend la session de Rémi sans reconnexion',
  );
  await seDeconnecter(second);
  await page.getByRole('button', { name: 'Continuer avec Google (essai)' }).waitFor();
  constat(
    (await ongletPublic.locator('header a[data-lien-compte][data-connecte="true"]').count()) === 0,
    'Se déconnecter dans un onglet ferme l’espace relais ET retire l’état connecté sur le site public',
  );
  await second.close();
  await ongletPublic.close();
  constat(
    (await page.evaluate(() => window.__violations)).length === 0,
    'Aucune violation de la CSP',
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
