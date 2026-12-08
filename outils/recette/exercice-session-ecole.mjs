#!/usr/bin/env node
// Lot 1 SaaS, troisième étape (ticket 254) : la session école, par la VRAIE API et un VRAI navigateur, sur la pile ÉPHÉMÈRE
// `source` seulement, avec des comptes et des établissements fictifs. À la main, jamais en CI :
//
//   node outils/recette/exercice-session-ecole.mjs
//
//   1. une pile neuve (toutes les migrations du dépôt) ; deux établissements fictifs, les Palmiers (un site) et les
//      Manguiers (deux sites) ; Ada administratrice, Rose directrice, Paul secrétaire, Rémi relais actif ; les invitations
//      créées par Ada, par l'API ;
//   2. le site construit contre cette pile, servi par Wrangler avec ses en-têtes (CSP, `no-store`, `no-referrer`) ;
//   3. dans Chromium, `/mon-ecole/` : le jeton retiré de l'adresse, absent de toute adresse de requête et de tout stockage
//      du navigateur, envoyé dans le seul corps de `preview_` puis `accept_school_invitation` (l'aperçu avant « Accepter », 02/12) ;
//      la session unique dans IndexedDB (`ntanova-session`), jamais dans `localStorage` ni `sessionStorage` ;
//      un lien transféré refusé et toujours en attente pour la bonne personne ; l'acceptation ; ce que l'accès permet ;
//   4. la session ouverte : Ada suspend, rétablit, retire par l'API ; l'écran le voit au retour, et avant un geste ;
//   5. le téléphone partagé : Rose se déconnecte (session close chez Supabase Auth, son jeton de renouvellement refusé) ;
//      Rémi connecté à l'espace relais avec une fiche en brouillon, se déconnecte depuis Mon compte (ferme l'onglet relais) ;
//      Paul ensuite sur `/mon-ecole/` (ses seuls accès) ; la fiche de Rémi dans `ntanova-relais` reste intacte ;
//   6. un autre onglet (partage la session unique ; une déconnexion le ferme), la fermeture puis réouverture (garde la session),
//      la coupure de réseau et la déconnexion hors ligne ; aucune violation de CSP ;
//   7. la pile effacée, vérifié.
//
// Google n'est pas joué : la connexion Google de bout en bout ne se vérifie que sur essai, la seule origine déclarée chez
// Google, et D5 (le mode de connexion) reste ouvert. Ici, le script de Google est remplacé par un bouton d'essai, et la
// réponse de Supabase Auth à `grant_type=id_token` par celle, réelle, d'une connexion par mot de passe de l'identité
// d'essai choisie : tout le reste (le client, ses jetons, PostgREST, la base) est le vrai.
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
const PORT_SITE = 4472;

let echecs = 0;
let total = 0;
const constat = (vrai, texte) => {
  total += 1;
  if (!vrai) echecs += 1;
  console.log(`${vrai ? 'OK    ' : 'ÉCHEC '} ${texte}`);
};
// Depuis les retours d'essai du 02/12 : l'écran montre l'établissement, le site et le rôle, puis la personne accepte.
const confirmerInvitation = async (page) => {
  const apercu = page.getByRole('region', { name: 'Votre invitation' });
  await apercu.getByRole('button', { name: 'Accepter', exact: true }).click();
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

// Le faux script de Google : un bouton qui rend un « jeton » d'essai nommant l'identité choisie par l'exercice.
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

const E = {
  palmiers: 'a2000000-0000-4000-8000-00000000f001',
  manguiers: 'a2000000-0000-4000-8000-00000000f002',
};
const SITE = {
  palmiers: 'b2000000-0000-4000-8000-00000000f011',
  centre: 'b2000000-0000-4000-8000-00000000f021',
  mpita: 'b2000000-0000-4000-8000-00000000f022',
};

const construction = mkdtempSync(join(tmpdir(), 'ntanova-ecole-'));
let verrouille = false;
let serveur = null;
let navigateur = null;
try {
  // 1. La pile, les établissements, les comptes, les invitations ----------------------------------------------------
  etape('Verrou, pile éphémère, établissements et comptes fictifs');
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
  const rpc = (f, corps, jeton) =>
    appel(`/rest/v1/rpc/${f}`, { methode: 'POST', corps: corps ?? {}, jeton });

  sql(`
    insert into public.institutions (id, name, kind) values
      ('${E.palmiers}', '[Exemple] École des Palmiers', 'privee'),
      ('${E.manguiers}', '[Exemple] Lycée les Manguiers', 'privee');
    insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
    select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, 'publiee'
    from (values
      ('${SITE.palmiers}', '${E.palmiers}', 'recette-ecole-palmiers', null),
      ('${SITE.centre}', '${E.manguiers}', 'recette-ecole-manguiers-centre', 'Centre'),
      ('${SITE.mpita}', '${E.manguiers}', 'recette-ecole-manguiers-mpita', 'Mpita')
    ) v(id, inst, slug, label)
    cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;`);
  const personnes = {};
  for (const cle of ['ada', 'rose', 'paul', 'remi']) {
    const p = { cle, courriel: `${cle}@recette.invalid`, motDePasse: `recette-${randomUUID()}` };
    const r = await appel('/auth/v1/admin/users', {
      methode: 'POST',
      cle: S.SECRET_KEY,
      jeton: S.SECRET_KEY,
      corps: { email: p.courriel, password: p.motDePasse, email_confirm: true },
    });
    if (r.statut !== 200) throw new Error(`Compte ${cle} : ${r.statut}`);
    p.id = r.json.id;
    personnes[cle] = p;
  }
  const { ada, rose, paul, remi } = personnes;
  sql(`
    insert into prive.admins (id) values ('${ada.id}');
    select public.activer_relais('${remi.id}', (select id from public.lots where nom = 'Tié-Tié'));`);
  const connexion = async (p) => {
    const r = await appel('/auth/v1/token?grant_type=password', {
      methode: 'POST',
      corps: { email: p.courriel, password: p.motDePasse },
    });
    if (r.statut !== 200) throw new Error(`Connexion de ${p.cle} : ${r.statut}`);
    return r;
  };
  ada.jeton = (await connexion(ada)).json.access_token;
  const inviter = async (p, institution, site, role) => {
    const r = await rpc(
      'invite_school_member',
      {
        p_institution: institution,
        p_campus: site,
        p_scope: site ? 'site' : 'etablissement',
        p_role: role,
        p_email: p.courriel,
        p_channel: 'appel',
        p_verified_at: new Date(Date.now() - 3_600_000).toISOString(),
        p_function: 'Fonction d’essai',
      },
      ada.jeton,
    );
    if (r.statut !== 200) throw new Error(`Invitation : ${r.statut} ${r.texte}`);
    return r.json[0];
  };
  const invRose = await inviter(rose, E.palmiers, SITE.palmiers, 'responsable');
  const invPaul = await inviter(paul, E.manguiers, SITE.mpita, 'tient_la_page');
  const invRoseManguiers = await inviter(rose, E.manguiers, null, 'responsable');
  constat(
    /^[0-9a-f]{64}$/.test(invRose.token) &&
      /^[0-9a-f]{64}$/.test(invPaul.token) &&
      /^[0-9a-f]{64}$/.test(invRoseManguiers.token),
    'Ada invite Rose (Palmiers + Manguiers multi-sites) et Paul (Manguiers, site de Mpita) : un jeton chacun, rendu une fois',
  );
  // G12 : exiger la candidature relais explicite, puis créer un compte ordinaire (Claire) et vérifier qu'il reste neutre.
  sql(
    `select prive.exiger_candidature_relais(true, 'Recette lot 2 : profil neutre avant ouverture Mon compte')`,
  );
  {
    const claire = {
      cle: 'claire',
      courriel: 'claire@recette.invalid',
      motDePasse: `recette-${randomUUID()}`,
    };
    const r = await appel('/auth/v1/admin/users', {
      methode: 'POST',
      cle: S.SECRET_KEY,
      jeton: S.SECRET_KEY,
      corps: {
        email: claire.courriel,
        password: claire.motDePasse,
        email_confirm: true,
        user_metadata: { given_name: 'Claire' },
      },
    });
    if (r.statut !== 200) throw new Error(`Compte claire : ${r.statut}`);
    claire.id = r.json.id;
    personnes.claire = claire;
    constat(
      sql(`select display_name from public.profiles where id = '${claire.id}'`) === 'Claire' &&
        sql(`select count(*) from public.relais where id = '${claire.id}'`) === '0' &&
        sql(`select count(*) from prive.relay_identity where relay_id = '${claire.id}'`) === '0' &&
        sql(`select count(*) from public.school_memberships where account_id = '${claire.id}'`) ===
          '0' &&
        sql(`select count(*) from prive.admins where id = '${claire.id}'`) === '0',
      'G12 activé : un nouveau compte (Claire) reçoit un profil neutre, sans candidature relais ni droit scolaire',
    );
  }
  const etatInvitation = (id) =>
    sql(`select status from prive.school_invitations where id = '${id}'`);

  // 2. Le site ------------------------------------------------------------------------------------------------------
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
      name: 'ntanova-recette-ecole',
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
  for (const chemin of ['/mon-ecole/', '/mon-compte/']) {
    const reponse = await fetch(`${ADRESSE}${chemin}`);
    const h = (n) => reponse.headers.get(n) ?? '';
    constat(
      reponse.ok &&
        h('cache-control') === 'no-store' &&
        h('referrer-policy') === 'no-referrer' &&
        h('x-robots-tag').includes('noindex') &&
        h('content-security-policy').includes(`connect-src 'self' ${API}`),
      `${chemin} : servie sans cache, sans référent, hors des moteurs, sous la CSP qui nomme la base`,
    );
  }

  // 3. Le navigateur --------------------------------------------------------------------------------------------------
  const { chromium } = await import('@playwright/test');
  navigateur = await chromium.launch();
  const contexte = await navigateur.newContext({ viewport: { width: 360, height: 740 } });
  await contexte.addInitScript(() => {
    window.__violations = [];
    document.addEventListener('securitypolicyviolation', (e) =>
      window.__violations.push(`${e.effectiveDirective} ${e.blockedURI}`),
    );
  });
  const violations = (page) => page.evaluate(() => window.__violations);
  // Le script de Google remplacé ; la connexion « Google » d'une identité d'essai rendue par une vraie connexion.
  await contexte.route('https://accounts.google.com/gsi/client', (r) =>
    r.fulfill({ status: 200, contentType: 'text/javascript', body: GIS_ESSAI }),
  );
  await contexte.route('https://accounts.google.com/gsi/style', (r) =>
    r.fulfill({ status: 200, contentType: 'text/css', body: '' }),
  );
  const sessionsDonnees = [];
  await contexte.route(`${API}/auth/v1/token?grant_type=id_token`, async (route) => {
    const corps = JSON.parse(route.request().postData() ?? '{}');
    const cle = String(corps.id_token ?? '').replace(/^essai-/, '');
    const p = personnes[cle];
    if (!p)
      return route.fulfill({ status: 400, contentType: 'application/json', body: '{"code":400}' });
    const r = await connexion(p);
    sessionsDonnees.push({ cle, refresh: r.json.refresh_token });
    return route.fulfill({ status: 200, contentType: 'application/json', body: r.texte });
  });
  const requetes = [];
  contexte.on('request', (r) =>
    requetes.push({
      url: r.url(),
      referer: r.headers()['referer'] ?? '',
      corps: r.postData() ?? '',
    }),
  );
  const seConnecter = async (page, cle) => {
    await page.evaluate((c) => (window.__compteEssai = c), cle);
    await page.getByRole('button', { name: 'Continuer avec Google (essai)' }).click();
  };
  const carte = (page, nom) => page.getByRole('article', { name: nom });
  const compteEtAcces = async (page) => {
    const bouton = page.getByRole('button', { name: /^Compte et accès/ });
    if ((await bouton.count()) > 0 && (await bouton.isVisible())) {
      if ((await bouton.getAttribute('aria-expanded')) !== 'true') await bouton.click();
    }
  };
  const ouvrirMesAcces = async (page) => {
    await page.getByRole('button', { name: /^Compte et accès/ }).waitFor();
    await compteEtAcces(page);
    await page.getByRole('link', { name: 'Accès et options', exact: true }).click();
    await page.getByRole('heading', { level: 1, name: 'Accès et options' }).waitFor();
  };
  const allerA = async (page, destination) => {
    await page
      .getByRole('navigation', { name: 'Mon école' })
      .getByRole('link', { name: new RegExp(`^${destination}`) })
      .click();
  };
  const seDeconnecter = async (page) => {
    await compteEtAcces(page);
    await page.getByRole('button', { name: /^Se déconnecter/ }).click();
  };
  const revenir = (page) =>
    page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
  /** Tout ce que le navigateur garde pour l'origine : IndexedDB (toutes ses bases), localStorage, sessionStorage. */
  const stockages = (page) =>
    page.evaluate(async () => {
      const bases = {};
      for (const { name } of await indexedDB.databases()) {
        bases[name] = await new Promise((ok) => {
          const o = indexedDB.open(name);
          o.onsuccess = () => {
            const db = o.result;
            const noms = [...db.objectStoreNames];
            if (!noms.length) return ok([]);
            const t = db.transaction(noms);
            const tout = [];
            for (const n of noms) {
              const q = t.objectStore(n).getAll();
              q.onsuccess = () => tout.push(...q.result);
            }
            t.oncomplete = () => ok(JSON.stringify(tout));
          };
          o.onerror = () => ok('');
        });
      }
      return {
        bases,
        local: JSON.stringify({ ...localStorage }),
        session: JSON.stringify({ ...sessionStorage }),
      };
    });

  etape(
    'Mon compte (profil neutre G12), lien d’invitation, actualisation avant acceptation et acceptation',
  );
  const page = await contexte.newPage();
  // Depuis l'accueil vers Mon compte : Claire (profil neutre G12) voit son adresse, aucun droit, puis se déconnecte.
  await page.goto(`${ADRESSE}/`);
  await page.locator('header').getByRole('link', { name: 'Mon compte' }).click();
  await page.getByRole('heading', { name: 'Mon compte', level: 1 }).waitFor();
  await page.getByRole('button', { name: 'Créer mon compte' }).click();
  await seConnecter(page, 'claire');
  // Lot A : « Mes espaces » d'un profil simple (aucun lien vers l'administration ni l'espace relais).
  const espacesClaire = page.getByRole('region', { name: 'Mes espaces' });
  await espacesClaire.getByRole('link', { name: 'Demander un accès pour une école' }).waitFor();
  await espacesClaire.getByRole('button', { name: 'Devenir relais NTanova' }).waitFor();
  constat(
    (await espacesClaire
      .getByRole('link', { name: /Ouvrir l’(administration|espace relais)/ })
      .count()) === 0,
    'Mes espaces de Claire : ni administration ni espace relais',
  );
  constat(
    (await page.locator('[data-compte]').innerText()).includes('claire@recette.invalid'),
    'Mon compte (Claire, post-G12) : adresse affichée, profil neutre sans droit scolaire ni relais',
  );
  await page.getByRole('button', { name: /^Se déconnecter/ }).click();
  await page.getByText('Vous êtes déconnecté sur cet appareil.').waitFor();

  // Paul ouvre le lien de Rose (un lien transféré) et actualise (F5) AVANT de se connecter : l'invitation reste prête.
  await page.goto(`${ADRESSE}/mon-ecole/#invitation=${invRose.token}`);
  await page.getByRole('heading', { name: 'Votre invitation' }).waitFor();
  constat(!page.url().includes(invRose.token), 'Le jeton a quitté l’adresse dès l’arrivée');
  await page.reload();
  await page.getByRole('heading', { name: 'Votre invitation' }).waitFor();
  constat(
    !page.url().includes(invRose.token),
    'Actualiser (F5) avant acceptation garde le chemin pour reprendre l’invitation sans la remettre dans l’adresse',
  );
  await seConnecter(page, 'paul');
  await page.getByText(/Cette invitation ne correspond pas à ce compte/).waitFor();
  constat(
    (await page.getByRole('article').count()) === 0 &&
      etatInvitation(invRose.invitation_id) === 'en_attente',
    'Le lien de Rose transféré à Paul : refusé, rien d’ouvert, l’invitation attend toujours Rose',
  );
  await page.getByRole('button', { name: 'Changer de compte' }).click();
  await seConnecter(page, 'rose');
  await confirmerInvitation(page);
  await page.getByText('Invitation acceptée').waitFor();
  await page.getByRole('heading', { level: 1, name: '[Exemple] École des Palmiers' }).waitFor();
  await ouvrirMesAcces(page);
  const palmiers = carte(page, /École des Palmiers/);
  await palmiers.waitFor();
  constat(
    etatInvitation(invRose.invitation_id) === 'acceptee' &&
      sql(
        `select count(*) from public.school_memberships where account_id = '${rose.id}' and status = 'actif'`,
      ) === '1',
    'Rose, après « Changer de compte » : invitation acceptée, un mandat actif dans la base',
  );
  await palmiers.getByRole('button', { name: 'Ce que cet accès permet' }).click();
  await palmiers.getByText(/✓ Proposer une correction de la page du site/).waitFor();
  constat(
    (await palmiers.getByText(/✓ Engager l’école sur les frais/).count()) === 1 &&
      (await palmiers.getByText(/✗ Proposer une correction commune/).count()) === 1,
    'Ce que l’accès permet, relu par la base : son site et les frais oui (responsable) ; l’établissement entier non',
  );
  const jetonVu = (t) => requetes.filter((r) => r.url.includes(t) || r.referer.includes(t));
  const corpsAvecJeton = requetes
    .filter((r) => r.corps.includes(invRose.token))
    .map((r) => new URL(r.url).pathname);
  constat(
    jetonVu(invRose.token).length === 0 &&
      corpsAvecJeton.length > 0 &&
      corpsAvecJeton.every((c) =>
        [
          '/rest/v1/rpc/preview_school_invitation',
          '/rest/v1/rpc/accept_school_invitation',
        ].includes(c),
      ),
    `Le jeton : dans aucune adresse ni aucun référent de requête, seulement dans le corps de preview_ puis accept_school_invitation (${corpsAvecJeton.length} envoi(s))`,
  );
  const s1 = await stockages(page);
  const toutStockage = JSON.stringify(s1);
  const jetonRose = sessionsDonnees.findLast((s) => s.cle === 'rose').refresh;
  constat(
    !toutStockage.includes(invRose.token) &&
      (s1.bases['ntanova-session'] ?? '').includes(jetonRose) &&
      !s1.local.includes(jetonRose) &&
      !s1.session.includes(jetonRose),
    `Jeton d’invitation effacé partout après acceptation ; session unique de Rose dans IndexedDB (ntanova-session), jamais localStorage ni sessionStorage`,
  );

  // Rose accepte aussi Manguiers (multi-sites), passe sur Mon compte sans reconnexion, choisit Mpita, passe sur Ma page et fait F5.
  await page.goto(`${ADRESSE}/mon-ecole/#invitation=${invRoseManguiers.token}`);
  await confirmerInvitation(page);
  await page.getByText('Invitation acceptée').waitFor();
  await page.goto(`${ADRESSE}/mon-compte/`);
  await page.getByRole('heading', { name: 'Mon compte', level: 1 }).waitFor();
  await page
    .getByRole('region', { name: 'Mes espaces' })
    .getByRole('button', { name: /Lycée les Manguiers · Mpita/ })
    .click();
  await page.getByRole('heading', { level: 1, name: '[Exemple] Lycée les Manguiers' }).waitFor();
  await allerA(page, 'Ma page');
  await page.getByRole('heading', { level: 1, name: 'Ma page' }).waitFor();
  await page.reload();
  await page.getByRole('heading', { level: 1, name: 'Ma page' }).waitFor();
  constat(
    (await page.locator('[data-compte]').first().innerText()).includes('rose@recette.invalid') &&
      /Mpita/.test(
        (await page
          .getByRole('button', { name: /^Changer d’école ou de site/ })
          .getAttribute('aria-label')) ?? '',
      ),
    'Mon compte → choix du site (Mpita) → Mon école sans reconnexion → F5 conserve compte, site et destination Ma page',
  );
  // Retour dans « Accès et options » pour la suite des essais de révocation.
  await ouvrirMesAcces(page);
  await palmiers.waitFor();

  // 4. La session ouverte ---------------------------------------------------------------------------------------------
  etape('Suspendre, rétablir, retirer pendant que l’écran est ouvert');
  const mandatRose = sql(
    `select id from public.school_memberships where account_id = '${rose.id}' and campus_id = '${SITE.palmiers}'`,
  );
  const changer = (fonction) =>
    rpc(fonction, { p_membership: mandatRose, p_reason: 'Exercice de recette' }, ada.jeton);
  await changer('suspend_school_membership');
  await revenir(page);
  await page.getByText(/NTanova a suspendu votre accès/).waitFor();
  constat(
    (await palmiers.getByText('Suspendu par NTanova').count()) === 1 &&
      (await palmiers.getByRole('button', { name: 'Ce que cet accès permet' }).count()) === 0,
    'Suspendu par Ada : au retour sur l’écran, l’accès se dit suspendu, sans geste possible',
  );
  await changer('reinstate_school_membership');
  await revenir(page);
  await page.getByText(/est rétabli/).waitFor();
  constat(true, 'Rétabli : l’écran le dit au retour');
  await changer('revoke_school_membership');
  await palmiers.getByRole('button', { name: 'Ce que cet accès permet' }).click();
  await page.getByText(/a pris fin/).waitFor();
  constat(
    (await palmiers.count()) === 0,
    'Retiré pendant que l’écran est ouvert : le geste suivant le découvre, l’accès disparaît (même jeton, sans reconnexion)',
  );
  // Un nouvel accès pour la suite (une nouvelle invitation : un accès retiré ne se rétablit pas).
  const invRose2 = await inviter(rose, E.palmiers, SITE.palmiers, 'responsable');
  await page.goto(`${ADRESSE}/mon-ecole/#invitation=${invRose2.token}`);
  await confirmerInvitation(page);
  await page.getByText('Invitation acceptée').waitFor();
  await ouvrirMesAcces(page);
  await palmiers.waitFor();
  constat(
    (await palmiers.count()) === 1 && !page.url().includes(invRose2.token),
    'Un nouveau lien ouvert dans l’onglet déjà connecté : accepté sans rechargement, retiré de l’adresse',
  );

  // 5. Le téléphone partagé ---------------------------------------------------------------------------------------------
  etape('Le téléphone partagé : Rose se déconnecte, Rémi (relais + brouillon), puis Paul');
  // IndexedDB, sans jamais créer une base que l'application n'a pas ouverte (Dexie y perdrait ses versions), et en
  // refermant chaque connexion.
  const ecrireDans = async (p, base, magasin, valeur) => {
    for (let i = 0; i < 80; i += 1) {
      const fait = await p.evaluate(
        async ({ base, magasin, valeur }) => {
          if (!(await indexedDB.databases()).some((d) => d.name === base)) return false;
          return new Promise((ok, ko) => {
            const o = indexedDB.open(base);
            o.onsuccess = () => {
              const db = o.result;
              if (!db.objectStoreNames.contains(magasin)) {
                db.close();
                return ok(false);
              }
              const t = db.transaction(magasin, 'readwrite');
              t.objectStore(magasin).put(valeur);
              t.oncomplete = () => {
                db.close();
                ok(true);
              };
              t.onerror = () => ko(t.error);
            };
            o.onerror = () => ko(o.error);
          });
        },
        { base, magasin, valeur },
      );
      if (fait) return;
      await attendre(250);
    }
    throw new Error(`La base ${base} (${magasin}) n’a pas été créée par l’application.`);
  };
  const lireDans = (p, base, magasin) =>
    p.evaluate(
      async ({ base, magasin }) => {
        if (!(await indexedDB.databases()).some((d) => d.name === base)) return '';
        return new Promise((ok) => {
          const o = indexedDB.open(base);
          o.onsuccess = () => {
            try {
              const q = o.result.transaction(magasin).objectStore(magasin).getAll();
              q.onsuccess = () => {
                o.result.close();
                ok(JSON.stringify(q.result));
              };
              q.onerror = () => ok('');
            } catch {
              ok('');
            }
          };
          o.onerror = () => ok('');
        });
      },
      { base, magasin },
    );

  // Rose se déconnecte : la session close chez Supabase Auth, plus rien de l'école à l'écran.
  const fermetureAuth = page.waitForResponse(
    (r) => new URL(r.url()).pathname === '/auth/v1/logout' && r.request().method() === 'POST',
  );
  await seDeconnecter(page);
  await page.getByText('Vous êtes déconnecté sur cet appareil.').waitFor();
  await fermetureAuth;
  const renouveler = await appel('/auth/v1/token?grant_type=refresh_token', {
    methode: 'POST',
    corps: { refresh_token: sessionsDonnees.findLast((s) => s.cle === 'rose').refresh },
  });
  constat(
    renouveler.statut >= 400 &&
      (await page.getByText('rose@recette.invalid').count()) === 0 &&
      (await page.getByRole('article').count()) === 0,
    `Rose déconnectée : sa session est close chez Supabase Auth (renouvellement refusé, ${renouveler.statut}), rien d’elle à l’écran`,
  );

  // Rémi se connecte à l'espace relais et laisse une fiche en brouillon, puis se déconnecte depuis Mon compte.
  const relais = await contexte.newPage();
  await relais.goto(`${ADRESSE}/relais/`);
  await seConnecter(relais, 'remi');
  await relais.getByRole('heading', { name: /Bonjour/ }).waitFor({ timeout: 20000 });
  await ecrireDans(relais, 'ntanova-relais', 'fiches', {
    id: 'brouillon-de-remi',
    creeeLe: new Date().toISOString(),
    type: 'releve',
    nomEnseigne: '[Exemple] École en brouillon',
    etat: 'brouillon',
    photos: [],
    envoyes: { releve: false, photo: false, contact: false },
    compteId: remi.id,
  });
  const fichesAvant = await lireDans(relais, 'ntanova-relais', 'fiches');
  await page.goto(`${ADRESSE}/mon-compte/`);
  await page.locator('[data-compte]').waitFor();
  constat(
    (await page.locator('[data-compte]').innerText()).includes(remi.courriel),
    'Rémi connecté dans /relais/ est déjà reconnu sur /mon-compte/ (session unique)',
  );
  await seDeconnecter(page);
  await page.getByText('Vous êtes déconnecté sur cet appareil.').waitFor();
  await relais.getByRole('button', { name: 'Continuer avec Google (essai)' }).waitFor();
  await relais.close();

  // Paul, ensuite, sur le même téléphone.
  await page.goto(`${ADRESSE}/mon-ecole/#invitation=${invPaul.token}`);
  await seConnecter(page, 'paul');
  await confirmerInvitation(page);
  await page.getByText('Invitation acceptée').waitFor();
  await page.getByRole('heading', { level: 1, name: '[Exemple] Lycée les Manguiers' }).waitFor();
  await ouvrirMesAcces(page);
  await carte(page, /Manguiers · Mpita/).waitFor();
  constat(
    (await page.getByRole('article').count()) === 1 &&
      (await page.getByText(/Palmiers/).count()) === 0,
    'Paul : son seul accès (Manguiers, Mpita), rien de Rose',
  );
  // Ce que Paul permet : son site, pas l'autre site du même établissement.
  const permisPaul = await rpc(
    'school_membership_allows',
    { p_campus: SITE.centre, p_action: 'proposer_site' },
    (await connexion(paul)).json.access_token,
  );
  constat(permisPaul.json === false, 'Paul ne peut rien sur le site Centre du même établissement');

  // 6. Autre onglet, fermeture/réouverture, coupure de réseau et déconnexion hors ligne ---------------------------------
  etape(
    'Un autre onglet, la fermeture puis réouverture, la coupure de réseau et la déconnexion hors ligne',
  );
  const autre = await contexte.newPage();
  await autre.goto(`${ADRESSE}/mon-ecole/`);
  await autre.getByRole('heading', { level: 1, name: '[Exemple] Lycée les Manguiers' }).waitFor();
  constat(
    (await autre.locator('[data-compte]').first().innerText()).includes('paul@recette.invalid'),
    'Un autre onglet partage la session unique de Paul sans redemander de connexion',
  );
  await seDeconnecter(autre);
  await page.getByText('La session a été fermée dans un autre onglet.').waitFor();
  constat(
    (await page.getByRole('article').count()) === 0,
    'Se déconnecter dans un onglet ferme l’autre',
  );
  await autre.close();

  // Reconnexion, fermeture de l'onglet et réouverture : la session unique de l'appareil reste ouverte.
  await seConnecter(page, 'paul');
  await carte(page, /Manguiers · Mpita/).waitFor();
  const pageFermee = page;
  const page2 = await contexte.newPage();
  await pageFermee.close();
  await page2.goto(`${ADRESSE}/mon-ecole/`);
  await page2.getByRole('heading', { level: 1, name: '[Exemple] Lycée les Manguiers' }).waitFor();
  constat(
    (await page2.locator('[data-compte]').first().innerText()).includes('paul@recette.invalid'),
    'Fermer puis rouvrir l’onglet : la session de Paul reste ouverte sur l’appareil',
  );

  // Coupure réseau, retour réseau, puis déconnexion hors ligne.
  await allerA(page2, 'Ma page');
  await page2
    .getByRole('button', {
      name: /^(Modifier|Reprendre la saisie|Voir ma correction) : les horaires$/,
    })
    .click();
  const envoyer = page2.getByRole('button', { name: 'Envoyer à NTanova' });
  await envoyer.waitFor();
  await contexte.setOffline(true);
  await revenir(page2);
  const horsLigne = [
    page2.getByText(/Pas de réseau : vos accès n’ont pas pu être vérifiés/),
    page2.getByText(
      /Pas de réseau : vos horaires n’ont pas pu être relus|Pas de réseau : votre page n’a pas pu être lue/,
    ),
  ];
  await horsLigne[0].waitFor();
  constat(
    (await envoyer.count()) === 0,
    'Sans réseau : l’écran prévient, aucun geste d’envoi possible',
  );
  const relue = (fonction) =>
    page2.waitForResponse((r) => r.url().includes(`/rest/v1/rpc/${fonction}`) && r.ok(), {
      timeout: 20000,
    });
  const relectures = Promise.all([relue('my_school_memberships'), relue('my_campus_page')]);
  await contexte.setOffline(false);
  await relectures;
  await horsLigne[0].waitFor({ state: 'detached' });
  await envoyer.waitFor();
  constat(
    await envoyer.isEnabled(),
    'Le réseau revient : accès et page relus par la base, les gestes se rouvrent',
  );
  // Déconnexion hors ligne : fonctionne aussitôt et résiste au retour en ligne + F5.
  await contexte.setOffline(true);
  await seDeconnecter(page2);
  await page2.getByText('Vous êtes déconnecté sur cet appareil.').waitFor();
  await contexte.setOffline(false);
  await page2.reload();
  await page2.getByRole('heading', { name: 'Accès des écoles' }).waitFor();
  constat(
    (await page2.getByText('paul@recette.invalid').count()) === 0,
    'Se déconnecter hors ligne efface la session immédiatement et après retour en ligne + F5',
  );

  const fichesApres = await lireDans(page2, 'ntanova-relais', 'fiches');
  constat(
    fichesApres === fichesAvant && fichesAvant.includes('brouillon-de-remi'),
    'Les fiches en brouillon de Rémi dans ntanova-relais : intactes après Rose et Paul',
  );
  const revuRelais = await contexte.newPage();
  await revuRelais.goto(`${ADRESSE}/relais/`);
  await seConnecter(revuRelais, 'remi');
  await revuRelais.getByRole('heading', { name: /Bonjour/ }).waitFor({ timeout: 20000 });
  constat(true, 'Rémi se reconnecte à l’espace relais et retrouve ses fiches intactes');
  constat(
    (await violations(page2)).length === 0 && (await violations(revuRelais)).length === 0,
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
