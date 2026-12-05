#!/usr/bin/env node
// Lot D des retours du 03/12 : dire où en est une correction. Par la VRAIE API, sur la pile ÉPHÉMÈRE `source` seulement,
// avec des comptes et des établissements fictifs. À la main, jamais en CI. Deux scénarios :
//
//   node outils/recette/exercice-suivi-correction.mjs          le site actuel : la pile porte TOUTES les migrations du
//                                                               dépôt ; deux sites construits contre elle et servis par
//                                                               Wrangler, l'un tient lieu de PRODUCTION (l'origine publique
//                                                               réglée en SQL), l'autre d'ESSAI ; ils lisent la même base,
//                                                               comme en ligne ; l'école dans Chromium ;
//   node outils/recette/exercice-suivi-correction.mjs --lot-d  la recette historique du lot D : la pile s'arrête à la
//                                                               migration d'avant ce lot, et la migration s'applique sur ses
//                                                               données ;
//   NTANOVA_RECETTE_CAPTURES=<dossier> node outils/recette/exercice-suivi-correction.mjs   (captures 360 × 640 et 1 280 × 800)
//
// Pourquoi deux (04/12) : le code construit exige le schéma de son temps (depuis `20261206100000`, il refuse un catalogue
// sans les équipements servis). Une pile arrêtée au lot D ne se construit plus avec le code actuel. Le scénario du lot D lit
// donc, à la place de chaque site construit, ce que la construction lit : la projection publique (`public_campuses`, par
// l'API et la clé publiable), avec le moment de sa lecture pour moment de construction. Sans site construit, il n'y a pas
// d'écran : l'école agit par les appels que fait « Ma page » (`submit_page_proposal`, `answer_page_proposal`), et ce
// qu'elle lit se prouve dans le scénario du site actuel (la migration ne change rien à ce que rend `my_page_proposals`).
//
// pgTAP prouve les règles dans la base (`supabase/tests/lot_2_relecture.test.sql`). Les deux scénarios suivent :
//   1. au lot D, la migration `20261204100000` sur des données d'avant elle (une correction déjà en ligne, un constat
//      d'avant) ; dans les deux, l'appel d'avant, à quatre paramètres, reste valable ; pgTAP de la relecture et des
//      propositions sur cette pile ;
//   2. ce que l'école lit dans son espace (ouvert sur l'ESSAI ; envoi depuis « Ma page », lecture dans « Suivi »), dans
//      Chromium à 360 × 640, à chaque étape : envoyée, question de NTanova (« Répondre »), réponse partie, acceptée en
//      attente de constat (site actuel seulement) ;
//   3. une construction ÉCHOUÉE : la production sert l'ancienne révision, la correction reste en attente ;
//   4. la bonne révision servie sur l'ESSAI seulement : le constat à l'adresse d'essai est refusé, celui de la production
//      laisse la correction en attente ;
//   5. la production sert la révision acceptée : « en ligne », le moment de construction lu est gardé ; dans le site
//      actuel, l'école lit « Vos horaires sont sur votre page », ses cases reprennent les horaires acceptés, et « Voir la page
//      publique » mène, depuis l'essai, à `https://ntanova.com` (le `site` de la construction ; la recette l'aiguille vers
//      le serveur de production, l'essai servant alors une autre révision) : la fiche ouverte porte la révision acceptée ;
//   6. la fiche retirée de la publication : « mise en ligne confirmée le …, la fiche est actuellement retirée », plus de
//      lien (site actuel seulement) ;
//   7. une correction acceptée puis remplacée par une saisie de NTanova servie à sa place : « Remplacée », sans lien ;
//   8. lot C1 (site actuel seulement) : A servie, C enregistrée au catalogue sans reconstruction, B proposée puis acceptée,
//      horaires puis équipements : « Ma page » (Chromium, essai) lit A dans la page servie et B en attente, jamais C pour
//      la page ; la page servie illisible se dit et le suivi reste ; après reconstruction, B est dans la page servie,
//      constatée, et « Ma page » le lit ;
//   9. un site jamais publié : une correction acceptée ne se constate pas et n'a pas de lien ; aucune violation de la CSP ;
//  10. la pile effacée, vérifié.
//
// Google n'est pas joué (comme `exercice-refus-depart.mjs`) : son script est remplacé par un bouton d'essai, et la réponse
// de Supabase Auth à `grant_type=id_token` par celle, réelle, d'une connexion par mot de passe.
import { spawn, spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
const inconnus = process.argv.slice(2).filter((a) => a !== '--lot-d');
if (inconnus.length > 0) {
  console.error(
    `Option inconnue : ${inconnus.join(' ')}. Sans option : le site actuel ; --lot-d : la recette du lot D.`,
  );
  process.exit(2);
}
const LOT_D = process.argv.includes('--lot-d');
const SCENARIO = LOT_D ? 'lot D historique' : 'site actuel';
const DERNIERE = readdirSync(join(RACINE, 'supabase/migrations'))
  .filter((f) => /^\d{14}_.*\.sql$/.test(f))
  .map((f) => f.slice(0, 14))
  .sort()
  .at(-1);
const VERSION_AVANT = '20261203230000';
const VERSION_LOT = '20261204100000';
const PORTS = { production: 4481, essai: 4482 };
const ORIGINE = {
  production: `http://127.0.0.1:${PORTS.production}`,
  essai: `http://127.0.0.1:${PORTS.essai}`,
};
const CAPTURES = process.env.NTANOVA_RECETTE_CAPTURES || null;
const JETON = randomUUID();
const env = {
  ...process.env,
  NTANOVA_RECETTE_JETON: JETON,
  NTANOVA_RECETTE_PID: String(process.pid),
};

let echecs = 0;
let total = 0;
const constat = (vrai, texte) => {
  total += 1;
  if (!vrai) echecs += 1;
  console.log(`${vrai ? 'OK    ' : 'ÉCHEC '} ${texte}`);
};
const etape = (titre) => console.log(`\n— ${titre}`);
const pile = (...args) => {
  const r = spawnSync(PILE, args, { encoding: 'utf8', env, maxBuffer: 64 * 1024 * 1024 });
  if (r.status !== 0)
    throw new Error(
      `pile-ephemere ${args.join(' ')} : ${(r.stderr ?? '').trim()}\n${(r.stdout ?? '').slice(-2000)}`,
    );
  return (r.stdout ?? '').trim();
};
const sql = (requete) => pile('psql', 'source', '-Atc', requete);
const version = () => sql('select max(version) from supabase_migrations.schema_migrations');
const pause = (ms) => new Promise((r) => setTimeout(r, ms));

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

const construction = mkdtempSync(join(tmpdir(), 'ntanova-suivi-correction-'));
let verrouille = false;
const serveurs = {};
let navigateur = null;
try {
  // 1. La pile : au lot D, celle d'avant ce lot, des données, puis la migration ; pour le site actuel, toutes les migrations
  console.log(`Scénario : ${SCENARIO}.`);
  etape(
    LOT_D
      ? 'Verrou et pile éphémère, à la migration d’avant ce lot'
      : 'Verrou et pile éphémère, avec toutes les migrations du dépôt',
  );
  console.log(pile('verrouiller'));
  verrouille = true;
  console.log(LOT_D ? pile('demarrer', 'source', VERSION_LOT) : pile('demarrer', 'source'));
  etape('pgTAP de la relecture, des propositions et des droits, sur la pile migrée et vide');
  let tap;
  try {
    tap = pile(
      'tests',
      'source',
      'supabase/tests/lot_2_relecture.test.sql',
      'supabase/tests/lot_2_propositions.test.sql',
      'supabase/tests/lot_0_droits.test.sql',
    );
  } catch (e) {
    tap = e instanceof Error ? e.message : String(e);
  }
  constat(/Result: PASS/.test(tap), 'pgTAP : relecture, propositions et droits passent');
  if (!/Result: PASS/.test(tap)) console.log(tap.slice(-3000));
  console.log(LOT_D ? pile('vider', 'source', VERSION_AVANT) : pile('vider', 'source'));
  const S = JSON.parse(pile('etat', 'source'));
  for (const a of [S.API_URL, S.DB_URL]) {
    const u = new URL(a);
    if (u.hostname !== '127.0.0.1' || !u.port.startsWith('564'))
      throw new Error(`Cible refusée : ${u.host}`);
  }
  constat(
    version() === (LOT_D ? VERSION_AVANT : DERNIERE),
    LOT_D
      ? `La pile est à la migration d’avant ce lot (${VERSION_AVANT})`
      : `La pile porte toutes les migrations du dépôt, jusqu’à ${DERNIERE}`,
  );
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
  const rpc = (fonction, corps, jeton) =>
    appel(`/rest/v1/rpc/${fonction}`, { methode: 'POST', corps: corps ?? {}, jeton });
  const code = (r) => (r.statut >= 400 ? r.json?.code : 'ok');

  const E = {
    palmiers: 'a5000000-0000-4000-8000-00000000d001',
    fleuve: 'a5000000-0000-4000-8000-00000000d002',
    manguiers: 'a5000000-0000-4000-8000-00000000d003',
  };
  const SITE = {
    palmiers: 'b5000000-0000-4000-8000-00000000d011',
    // Un site jamais publié (« prête ») : la fiche n'existe pas en ligne.
    fleuve: 'b5000000-0000-4000-8000-00000000d021',
    // Lot C1 (reprise du 05/12) : trois valeurs distinctes, A servie, C au catalogue, B acceptée.
    manguiers: 'b5000000-0000-4000-8000-00000000d031',
  };
  sql(`
    insert into public.institutions (id, name, kind) values
      ('${E.palmiers}', '[Exemple] École des Palmiers', 'privee'),
      ('${E.fleuve}', '[Exemple] Groupe scolaire du Fleuve', 'privee'),
      ('${E.manguiers}', '[Exemple] École des Manguiers', 'privee');
    insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
    select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', null, v.pub
    from (values
      ('${SITE.palmiers}', '${E.palmiers}', 'recette-d-palmiers', 'publiee'),
      ('${SITE.fleuve}', '${E.fleuve}', 'recette-d-fleuve', 'prete'),
      ('${SITE.manguiers}', '${E.manguiers}', 'recette-d-manguiers', 'publiee')
    ) v(id, inst, slug, pub)
    cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;
    update public.campuses set shifts = '{matin}', shifts_source = 'administration', shifts_declared_on = '2026-11-20'
      where id::text like 'b5000000-%';
    insert into public.campus_facts (campus_id, key, value, source, observed_on) values
      ('${SITE.manguiers}', 'eau', 'present', 'terrain', '2026-11-20'),
      ('${SITE.manguiers}', 'cantine', 'absent', 'ecole', '2026-11-20');`);

  const personnes = {};
  for (const cle of ['ada', 'rose']) {
    const p = { cle, courriel: `${cle}@recette.invalid`, motDePasse: `recette-${randomUUID()}` };
    const r = await appel('/auth/v1/admin/users', {
      methode: 'POST',
      cle: S.SECRET_KEY,
      jeton: S.SECRET_KEY,
      corps: {
        email: p.courriel,
        password: p.motDePasse,
        email_confirm: true,
        user_metadata: { given_name: cle[0].toUpperCase() + cle.slice(1) },
      },
    });
    if (r.statut !== 200) throw new Error(`Compte ${cle} : ${r.statut}`);
    p.id = r.json.id;
    personnes[cle] = p;
  }
  const { ada, rose } = personnes;
  sql(`insert into prive.admins (id) values ('${ada.id}');`);
  const connexion = async (p) => {
    const r = await appel('/auth/v1/token?grant_type=password', {
      methode: 'POST',
      corps: { email: p.courriel, password: p.motDePasse },
    });
    if (r.statut !== 200) throw new Error(`Connexion de ${p.cle} : ${r.statut}`);
    return r;
  };
  for (const p of Object.values(personnes)) p.jeton = (await connexion(p)).json.access_token;

  for (const [institution, site] of [
    [E.palmiers, SITE.palmiers],
    [E.fleuve, SITE.fleuve],
    [E.manguiers, SITE.manguiers],
  ]) {
    const i = await rpc(
      'invite_school_member',
      {
        p_institution: institution,
        p_campus: site,
        p_scope: 'site',
        p_role: 'tient_la_page',
        p_email: rose.courriel,
        p_channel: 'appel',
        p_verified_at: new Date(Date.now() - 3_600_000).toISOString(),
        p_function: 'Secrétaire',
        p_origin: 'https://essai.ntanova.com',
      },
      ada.jeton,
    );
    if (i.statut !== 200) throw new Error(`Invitation : ${i.statut} ${i.texte}`);
    const a = await rpc(
      'accept_my_school_invitation',
      { p_invitation: i.json[0].invitation_id },
      rose.jeton,
    );
    if (a.statut !== 200) throw new Error(`Acceptation : ${a.statut} ${a.texte}`);
  }
  sql(`update prive.reglages_vitrine set origine_publique = '${ORIGINE.production}'`);
  const chemin = (site) =>
    sql(
      `select '/ecoles/' || slug || '-' || public_number || '/' from public.campuses where id = '${site}'`,
    );
  const numero = (site) => sql(`select public_number from public.campuses where id = '${site}'`);
  const url = (cible, site) => `${ORIGINE[cible]}${chemin(site)}`;
  const revision = (site) =>
    sql(`select shifts_revision from public.campuses where id = '${site}'`);
  const statut = (id) => sql(`select status from prive.page_proposals where id = '${id}'`);

  const proposer = async (site, horaires) => {
    const page = await rpc('my_campus_page', { p_campus: site, p_rubric: 'horaires' }, rose.jeton);
    const id = randomUUID();
    const r = await rpc(
      'submit_page_proposal',
      {
        p_id: id,
        p_campus: site,
        p_rubric: 'horaires',
        p_base: page.json[0].base,
        p_proposed: { shifts: horaires },
      },
      rose.jeton,
    );
    if (r.statut !== 200) throw new Error(`Proposition : ${r.statut} ${r.texte}`);
    return id;
  };
  const version_de = (id) =>
    Number(sql(`select row_version from prive.page_proposals where id = '${id}'`));
  const decider = (id, decision, message = null) =>
    rpc(
      'decide_page_proposal',
      { p_id: id, p_row_version: version_de(id), p_decision: decision, p_message: message },
      ada.jeton,
    );

  // Une correction acceptée et constatée avec l'appel d'avant (quatre paramètres) : au lot D, avant la migration.
  const avant = await proposer(SITE.palmiers, ['matin', 'apres_midi']);
  await decider(avant, 'accepter');
  const constatAvant = await rpc(
    'record_public_revision',
    {
      p_campus: SITE.palmiers,
      p_rubric: 'horaires',
      p_url: url('production', SITE.palmiers),
      p_revision_seen: revision(SITE.palmiers),
    },
    ada.jeton,
  );
  constat(
    constatAvant.statut === 200 && statut(avant) === 'en_ligne',
    LOT_D
      ? 'Avant la migration : une correction acceptée puis constatée en ligne'
      : 'Par l’appel d’avant (quatre paramètres) : une correction acceptée puis constatée en ligne',
  );
  if (LOT_D) {
    const ligneAvant = () =>
      sql(
        `select concat_ws(' ', status, row_version, accepted_at, online_at, online_url) from prive.page_proposals where id = '${avant}'`,
      );
    const figee = ligneAvant();
    console.log(pile('migrer', 'source'));
    constat(version() === VERSION_LOT, `La migration ${VERSION_LOT} s’applique sur ces données`);
    constat(
      ligneAvant() === figee &&
        sql(`select online_built_at is null from prive.page_proposals where id = '${avant}'`) ===
          't' &&
        sql('select count(*) from prive.constats_publication where built_at is not null') === '0',
      'La correction et le constat d’avant restent identiques, sans moment de construction inventé',
    );
  }
  const quatre = await rpc(
    'record_public_revision',
    {
      p_campus: SITE.palmiers,
      p_rubric: 'horaires',
      p_url: url('production', SITE.palmiers),
      p_revision_seen: revision(SITE.palmiers),
    },
    ada.jeton,
  );
  constat(quatre.statut === 200, 'L’appel d’avant, à quatre paramètres, reste valable');
  const futur = await rpc(
    'record_public_revision',
    {
      p_campus: SITE.palmiers,
      p_rubric: 'horaires',
      p_url: url('production', SITE.palmiers),
      p_revision_seen: revision(SITE.palmiers),
      p_built_at: new Date(Date.now() + 3_600_000).toISOString(),
    },
    ada.jeton,
  );
  constat(code(futur) === '22023', 'Un moment de construction dans l’avenir est refusé (22023)');
  const parEcole = await rpc('admin_page_proposals', { p_view: 'closes' }, rose.jeton);
  constat(code(parEcole) === '42501', 'La file de l’administration reste fermée à l’école (42501)');

  // 2. Construire, servir la production et l'essai --------------------------------------------------------------------------
  // Le site actuel : de vraies constructions, servies par Wrangler. Le lot D : la projection que la construction lit
  // (`public_campuses`, clé publiable), avec le moment de sa lecture, gardée telle quelle pour chaque cible comme un site
  // servi jusqu'au suivant ; une lecture vers `127.0.0.1:9` échoue comme la construction échouée.
  const google =
    /PUBLIC_GOOGLE_CLIENT_ID=(.*)/
      .exec(readFileSync(join(RACINE, '.env.example'), 'utf8'))?.[1]
      ?.trim() || 'recette.apps.googleusercontent.com';
  const projectionsServies = {};
  const lireProjection = async (adresseBase) => {
    // Comme `FicheEcole.astro` : le moment de construction n'accompagne qu'une fiche qui porte une révision. Il est pris à
    // l'horloge de la base : sans les secondes d'une construction, l'écart entre l'horloge du Mac et celle de Docker
    // suffirait à inverser acceptation, construction et constat.
    const construiteLe = sql(
      `select to_char(clock_timestamp() at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.MS"Z"')`,
    );
    try {
      const r = await fetch(`${adresseBase}/rest/v1/public_campuses?select=id,shifts_revision`, {
        headers: { apikey: S.PUBLISHABLE_KEY, Authorization: `Bearer ${S.PUBLISHABLE_KEY}` },
      });
      if (!r.ok) return { ok: false, erreur: `HTTP ${r.status}` };
      const fiches = await r.json();
      return {
        ok: true,
        sortie: new Map(
          fiches.map((f) => [
            f.id,
            {
              revision: f.shifts_revision ?? null,
              construiteLe: f.shifts_revision ? construiteLe : null,
            },
          ]),
        ),
      };
    } catch (e) {
      return { ok: false, erreur: e instanceof Error ? e.message : String(e) };
    }
  };
  let n = 0;
  const construire = async (adresseBase = S.API_URL) => {
    if (LOT_D) return lireProjection(adresseBase);
    n += 1;
    const sortie = join(construction, `site-${n}`);
    const b = spawnSync('pnpm', ['exec', 'astro', 'build', '--outDir', sortie], {
      cwd: RACINE,
      encoding: 'utf8',
      env: {
        ...process.env,
        PUBLIC_ADAPTATEUR: 'supabase',
        PUBLIC_SUPABASE_URL: adresseBase,
        PUBLIC_SUPABASE_PUBLISHABLE_KEY: S.PUBLISHABLE_KEY,
        PUBLIC_GOOGLE_CLIENT_ID: google,
        PUBLIC_WHATSAPP: '242000000000',
        PUBLIC_ESPACE_ECOLE: 'ouvert',
      },
    });
    return { ok: b.status === 0, sortie, erreur: (b.stderr ?? '').slice(-400) };
  };
  const servir = async (cible, sortie) => {
    if (LOT_D) {
      projectionsServies[cible] = sortie;
      return;
    }
    if (serveurs[cible]) {
      serveurs[cible].kill();
      await new Promise((r) => serveurs[cible].once('close', r));
    }
    const config = join(construction, `wrangler-${cible}.json`);
    writeFileSync(
      config,
      JSON.stringify({
        name: `ntanova-recette-suivi-${cible}`,
        compatibility_date: '2026-10-15',
        assets: {
          directory: sortie,
          not_found_handling: '404-page',
          html_handling: 'auto-trailing-slash',
        },
      }),
    );
    serveurs[cible] = spawn(
      'pnpm',
      [
        'exec',
        'wrangler',
        'dev',
        '-c',
        config,
        '--ip',
        '127.0.0.1',
        '--port',
        String(PORTS[cible]),
      ],
      { cwd: RACINE, env: { ...process.env, WRANGLER_SEND_METRICS: 'false' }, stdio: 'ignore' },
    );
    for (let i = 0; i < 60; i += 1) {
      if (
        await fetch(`${ORIGINE[cible]}/`).then(
          (r) => r.ok,
          () => false,
        )
      )
        return;
      await pause(1000);
    }
    throw new Error(`Wrangler (${cible}) ne répond pas`);
  };
  // Ce que fait l'écran « Corrections » : lire la fiche servie sans cache, puis faire constater ce qu'elle porte.
  const lireServie = async (cible, site) => {
    if (LOT_D)
      return projectionsServies[cible]?.get(site) ?? { revision: null, construiteLe: null };
    const html = await fetch(`${url(cible, site)}?constat=${Date.now()}`, {
      cache: 'no-store',
    }).then((r) => r.text());
    const un = (attribut) => {
      const vues = [
        ...new Set([...html.matchAll(new RegExp(`${attribut}="([^"]*)"`, 'g'))].map((m) => m[1])),
      ];
      return vues.length === 1 ? vues[0] : null;
    };
    return { revision: un('data-revision-horaires'), construiteLe: un('data-construite-le') };
  };
  const constater = async (cible, site) => {
    const lu = await lireServie(cible, site);
    const r = await rpc(
      'record_public_revision',
      {
        p_campus: site,
        p_rubric: 'horaires',
        p_url: url(cible, site),
        p_revision_seen: lu.revision,
        p_built_at: lu.construiteLe,
      },
      ada.jeton,
    );
    return { ...lu, r };
  };

  etape(
    LOT_D
      ? 'Première lecture de la projection publique : production et essai servent la même'
      : 'Première construction : production et essai servent la même',
  );
  const b1 = await construire();
  if (!b1.ok) throw new Error(`Construction : ${b1.erreur}`);
  await servir('production', b1.sortie);
  await servir('essai', b1.sortie);
  const rev1 = revision(SITE.palmiers);
  const servie1 = await lireServie('production', SITE.palmiers);
  constat(
    servie1.revision === rev1 && /^\d{4}-\d{2}-\d{2}T/.test(servie1.construiteLe ?? ''),
    'La fiche servie porte sa révision et le moment de sa construction',
  );
  constat(
    LOT_D
      ? !projectionsServies.production.has(SITE.fleuve)
      : (await fetch(`${ORIGINE.production}${chemin(SITE.fleuve)}`)).status === 404,
    'Le site jamais publié n’a pas de fiche',
  );

  // 3. Chromium : Rose dans « Ma page » (site actuel) ------------------------------------------------------------------------
  // Au lot D, sans site construit, pas d'écran : chaque geste de Rose passe par l'appel que l'écran fait, et chaque lecture
  // de l'écran est sautée (`constatEcran`).
  let contexte = null;
  let page = null;
  const versProduction = [];
  if (!LOT_D) {
    const { chromium } = await import('@playwright/test');
    navigateur = await chromium.launch();
    contexte = await navigateur.newContext({ viewport: { width: 360, height: 640 } });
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
        return route.fulfill({
          status: 400,
          contentType: 'application/json',
          body: '{"code":400}',
        });
      const r = await connexion(p);
      return route.fulfill({ status: 200, contentType: 'application/json', body: r.texte });
    });
    page = await contexte.newPage();
    // La fiche que les familles consultent : `https://ntanova.com` (le `site` d'astro.config.mjs, gardé par la
    // construction d'essai). Rien ne part en ligne : la recette aiguille cette origine vers le serveur de PRODUCTION local.
    await contexte.route('https://ntanova.com/**', async (route) => {
      const u = new URL(route.request().url());
      versProduction.push(u.pathname);
      const r = await route.fetch({
        url: `${ORIGINE.production}${u.pathname}${u.search}`,
        maxRedirects: 0,
      });
      await route.fulfill({ response: r });
    });
    // L'espace école ouvert sur l'ESSAI, comme le fondateur pendant ses essais.
    await page.goto(`${ORIGINE.essai}/mon-ecole/`);
    await page.getByRole('button', { name: 'Me connecter' }).click();
    await page.evaluate(() => (window.__compteEssai = 'rose'));
    await page
      .getByRole('button', { name: 'Continuer avec Google (essai)' })
      .click({ timeout: 20000 });
  }
  // Le chemin dans l'espace école d'aujourd'hui : le site se choisit dans le cadre, « Ma page » s'ouvre sur sa vue
  // d'ensemble et les horaires dans leur rubrique ; la correction se suit dans « Suivi » (lot E, PR 272 et 273 ; lot 3,
  // PR 274). Seul le chemin suit l'écran : ce qui s'y lit reste l'attente du lot D.
  const choisirSite = async (nom) => {
    const declencheur = page.getByRole('button', { name: /^Changer d’école ou de site/ });
    await declencheur.waitFor({ timeout: 20000 });
    if ((await declencheur.getAttribute('aria-expanded')) !== 'true') await declencheur.click();
    await page
      .getByRole('group', { name: 'Mes écoles et sites' })
      .getByRole('group', { name: nom })
      .getByRole('button')
      .first()
      .click();
  };
  const allerA = async (destination) => {
    await page
      .getByRole('navigation', { name: 'Mon école' })
      .getByRole('link', { name: new RegExp(`^${destination}`) })
      .click();
    // Le titre peut porter, pour le lecteur d'écran, l'école et le site (« Ma page · … », lot C1).
    await page
      .getByRole('heading', { level: 1, name: new RegExp(`^${destination}( ·|$)`) })
      .waitFor({ timeout: 15000 });
  };
  const ouvrirHoraires = async () => {
    await allerA('Ma page');
    await page
      .getByRole('button', {
        name: /^(Modifier|Reprendre la saisie|Voir ma correction) : les horaires$/,
      })
      .click({ timeout: 15000 });
    await page
      .getByRole('heading', { level: 2, name: 'Horaires', exact: true })
      .waitFor({ timeout: 15000 });
  };
  // « Envoyer à NTanova », puis « Suivre ma correction », qui n'apparaît qu'une fois l'envoi reçu, mène au Suivi.
  const envoyerPuisSuivre = async () => {
    await page.getByRole('button', { name: 'Envoyer à NTanova' }).click();
    await page
      .getByRole('button', { name: 'Suivre ma correction' })
      .first()
      .click({ timeout: 15000 });
    await page
      .getByRole('heading', { level: 1, name: 'Suivi', exact: true })
      .waitFor({ timeout: 15000 });
  };
  if (!LOT_D) {
    await choisirSite('Palmiers');
    await allerA('Suivi');
  }
  const suivi = page?.getByRole('region', { name: 'Votre dernière correction' });
  const lien = suivi?.getByRole('link', { name: /^Voir ma page/ });
  const revenir = async () => {
    if (LOT_D) return;
    // Le retour sur l'écran relit les propositions (comme un retour d'onglet sur le téléphone).
    await page.evaluate(() => {
      Object.defineProperty(document, 'visibilityState', {
        configurable: true,
        get: () => 'hidden',
      });
      document.dispatchEvent(new Event('visibilitychange'));
      Object.defineProperty(document, 'visibilityState', {
        configurable: true,
        get: () => 'visible',
      });
      document.dispatchEvent(new Event('visibilitychange'));
    });
  };
  const lit = async (texte) => {
    try {
      await suivi.getByText(texte, { exact: true }).waitFor({ timeout: 15000 });
      return true;
    } catch {
      console.error(`Suivi lu :\n${await suivi.innerText().catch(() => '(absent)')}`);
      return false;
    }
  };
  // Ce que l'école lit à l'écran : au lot D, il n'y a pas d'écran, le constat est sauté.
  const constatEcran = async (lecture, texte) => {
    if (!LOT_D) constat(await lecture(), texte);
  };
  const capturer = async (nom) => {
    if (!CAPTURES || LOT_D) return;
    mkdirSync(CAPTURES, { recursive: true });
    await suivi.scrollIntoViewIfNeeded();
    await page.screenshot({ path: join(CAPTURES, `${nom}-360.png`), fullPage: true });
    await page.setViewportSize({ width: 1280, height: 800 });
    await page.screenshot({ path: join(CAPTURES, `${nom}-1280.png`), fullPage: true });
    await page.setViewportSize({ width: 360, height: 640 });
  };

  etape('Envoyer, répondre à la question, être accepté');
  // La correction précédente (en ligne par l'appel d'avant) est suivie en haut : « sur la page », lien vers la fiche.
  await constatEcran(
    () => lit('Vos horaires sont sur votre page.'),
    'La correction constatée par l’appel d’avant se lit « sur la page »',
  );
  // Les cases portent les horaires en ligne (matin, après-midi) : la correction ajoute le soir.
  if (LOT_D) await proposer(SITE.palmiers, ['matin', 'apres_midi', 'soir']);
  else {
    await ouvrirHoraires();
    await page.getByRole('checkbox', { name: 'Le soir' }).check();
    await envoyerPuisSuivre();
  }
  await constatEcran(
    () => lit('Envoyée à NTanova pour relecture.'),
    'Après l’envoi : « Envoyée à NTanova pour relecture. »',
  );
  const p1 = sql(
    `select id from prive.page_proposals where campus_id = '${SITE.palmiers}' and status = 'envoyee'`,
  );
  constat(
    (await decider(p1, 'preciser', 'Le soir, est-ce pour les adultes ?')).statut === 200,
    'NTanova demande une précision',
  );
  await revenir();
  await constatEcran(
    async () =>
      (await lit('NTanova a une question sur votre correction. Répondez-lui ci-dessous.')) &&
      (await suivi.getAttribute('data-qui-agit')) === 'ecole' &&
      (await suivi.getByRole('button', { name: 'Répondre à NTanova' }).isVisible()),
    'La question remonte avec « Répondre » : c’est à l’école d’agir',
  );
  if (LOT_D) {
    const r = await rpc(
      'answer_page_proposal',
      {
        p_id: p1,
        p_row_version: version_de(p1),
        p_reply_id: randomUUID(),
        p_message: 'Oui, des cours du soir pour adultes.',
      },
      rose.jeton,
    );
    if (r.statut !== 200) throw new Error(`Réponse : ${r.statut} ${r.texte}`);
  } else {
    await suivi.getByLabel('Votre réponse à NTanova').fill('Oui, des cours du soir pour adultes.');
    await suivi.getByRole('button', { name: 'Répondre à NTanova' }).click();
  }
  await constatEcran(
    () => lit('Votre réponse est partie. NTanova relit votre correction.'),
    'La réponse partie : NTanova relit',
  );
  constat((await decider(p1, 'accepter')).statut === 200, 'NTanova accepte');
  const rev2 = revision(SITE.palmiers);
  await revenir();
  await constatEcran(
    async () =>
      (await lit('Horaires acceptés. NTanova doit encore confirmer leur mise en ligne.')) &&
      (await lien.count()) === 0,
    'Acceptée : « NTanova doit encore confirmer leur mise en ligne », aucun lien',
  );
  constat(
    (await lireServie('production', SITE.palmiers)).revision === rev1,
    'Les familles voient encore l’ancienne version sur la production',
  );
  await capturer('acceptee');

  etape('Une construction échouée');
  const echouee = await construire('http://127.0.0.1:9');
  const c1 = await constater('production', SITE.palmiers);
  constat(
    !echouee.ok && c1.r.statut === 200 && c1.revision === rev1 && statut(p1) === 'acceptee',
    'La construction échoue : la production sert l’ancienne révision, la correction reste en attente',
  );
  await revenir();
  await constatEcran(
    async () =>
      (await lit('Horaires acceptés. NTanova doit encore confirmer leur mise en ligne.')) &&
      (await lien.count()) === 0,
    'L’école lit toujours la même phrase, sans lien',
  );

  etape('La bonne révision servie sur l’essai seulement');
  const b2 = await construire();
  if (!b2.ok) throw new Error(`Construction : ${b2.erreur}`);
  await servir('essai', b2.sortie);
  const surEssai = await constater('essai', SITE.palmiers);
  const surProduction = await constater('production', SITE.palmiers);
  constat(
    surEssai.revision === rev2 && code(surEssai.r) === '22023',
    'L’essai sert la révision acceptée, mais son constat est refusé (22023 : seule la production fait foi)',
  );
  constat(
    surProduction.r.statut === 200 && surProduction.revision === rev1 && statut(p1) === 'acceptee',
    'Constatée à la production, qui sert encore l’ancienne : la correction reste en attente',
  );
  await revenir();
  await constatEcran(
    async () =>
      (await lit('Horaires acceptés. NTanova doit encore confirmer leur mise en ligne.')) &&
      (await lien.count()) === 0,
    'L’école attend toujours, sans lien',
  );

  etape('La production sert la révision acceptée');
  await servir('production', b2.sortie);
  const c2 = await constater('production', SITE.palmiers);
  const garde = sql(
    `select concat_ws('|', status, online_url, to_char(online_built_at at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.MS"Z"'), submitted_at <= accepted_at and accepted_at <= online_built_at and online_built_at <= online_at) from prive.page_proposals where id = '${p1}'`,
  );
  constat(
    c2.revision === rev2 &&
      garde === `en_ligne|${url('production', SITE.palmiers)}|${c2.construiteLe}|t`,
    'En ligne : l’adresse de production, et le moment de construction lu (envoi ≤ acceptation ≤ construction ≤ constat)',
  );
  if (!garde.endsWith('|t')) console.error(`Lu : ${garde} ; page : ${c2.construiteLe}`);
  const file = await rpc('admin_page_proposals', { p_view: 'closes' }, ada.jeton);
  constat(
    Date.parse(file.json?.find((l) => l.proposal_id === p1)?.online_built_at ?? '') ===
      Date.parse(c2.construiteLe),
    'La file « Traitées » rend le moment de construction, pour les trois mesures',
  );
  await revenir();
  await constatEcran(
    async () =>
      (await lit('Vos horaires sont sur votre page.')) &&
      (await lien.getAttribute('href')) === `https://ntanova.com/ecoles/${numero(SITE.palmiers)}/`,
    '« Vos horaires sont sur votre page », avec « Voir la page publique » vers l’origine de production, depuis l’essai',
  );
  await constatEcran(async () => {
    await ouvrirHoraires();
    const cases =
      (await page.getByRole('checkbox', { name: 'Le soir' }).isChecked()) &&
      (await page.getByRole('checkbox', { name: 'Le matin' }).isChecked());
    await allerA('Suivi');
    return cases;
  }, 'Personne n’avait commencé de saisie : les cases reprennent les horaires acceptés');
  await capturer('en-ligne');
  if (!LOT_D) {
    // L'essai sert désormais l'ancienne révision : si le lien menait à l'essai, la fiche ouverte le dirait.
    await servir('essai', b1.sortie);
    const [publique] = await Promise.all([contexte.waitForEvent('page'), lien.click()]);
    await publique.waitForLoadState();
    const ouverte = await publique
      .locator('article.fiche')
      .getAttribute('data-revision-horaires')
      .catch(() => null);
    constat(
      publique.url().startsWith('https://ntanova.com/') &&
        publique.url().endsWith(chemin(SITE.palmiers)) &&
        versProduction.includes(`/ecoles/${numero(SITE.palmiers)}/`) &&
        ouverte === rev2 &&
        (await lireServie('essai', SITE.palmiers)).revision === rev1,
      '« Voir la page publique » ouvre la fiche de production (révision acceptée), pas la copie d’essai (ancienne)',
    );
    if (ouverte !== rev2) console.error(`Ouverte : ${publique.url()} ${ouverte}`);
    await publique.close();
  }

  etape('La fiche retirée de la publication');
  sql(`update public.campuses set publication = 'prete' where id = '${SITE.palmiers}'`);
  await revenir();
  await constatEcran(async () => {
    let retireeLue = true;
    try {
      await suivi
        .getByText(
          /^NTanova a confirmé la mise en ligne des horaires le .+\. Votre page est actuellement retirée\.$/,
        )
        .waitFor({ timeout: 15000 });
    } catch {
      retireeLue = false;
      console.error(`Suivi lu :\n${await suivi.innerText().catch(() => '(absent)')}`);
    }
    return (
      retireeLue &&
      (await suivi.getByText('Vos horaires sont sur votre page.', { exact: true }).count()) === 0 &&
      (await lien.count()) === 0
    );
  }, '« NTanova a confirmé la mise en ligne des horaires le …. Votre page est actuellement retirée. », sans lien');
  await capturer('fiche-retiree');
  sql(`update public.campuses set publication = 'publiee' where id = '${SITE.palmiers}'`);
  await revenir();
  if (!LOT_D) await lien.waitFor({ timeout: 15000 });
  await servir('essai', b2.sortie);

  etape('Une correction remplacée');
  // Les cases portent les horaires acceptés (matin, après-midi, soir) : la nouvelle correction retire le soir.
  if (LOT_D) await proposer(SITE.palmiers, ['matin', 'apres_midi']);
  else {
    await ouvrirHoraires();
    await page.getByRole('checkbox', { name: 'Le soir' }).uncheck();
    await envoyerPuisSuivre();
    await lit('Envoyée à NTanova pour relecture.');
  }
  const p2 = sql(
    `select id from prive.page_proposals where campus_id = '${SITE.palmiers}' and status = 'envoyee'`,
  );
  await decider(p2, 'accepter');
  const saisie = await rpc(
    'set_campus_profile',
    {
      p_campus: SITE.palmiers,
      p_shifts: ['journee'],
      p_languages: [],
      p_declared_on: '2026-12-03',
      p_source: 'administration',
    },
    ada.jeton,
  );
  if (saisie.statut >= 300) throw new Error(`Saisie : ${saisie.statut} ${saisie.texte}`);
  const b3 = await construire();
  if (!b3.ok) throw new Error(`Construction : ${b3.erreur}`);
  await servir('production', b3.sortie);
  const c3 = await constater('production', SITE.palmiers);
  constat(
    c3.revision === revision(SITE.palmiers) &&
      statut(p2) === 'remplacee' &&
      sql(`select online_built_at is null from prive.page_proposals where id = '${p2}'`) === 't',
    'La saisie de NTanova est servie à sa place : « remplacée », sans moment de construction',
  );
  await revenir();
  await constatEcran(
    async () =>
      (await lit('Une version plus récente des horaires a été mise en ligne à sa place.')) &&
      (await suivi.getByText('Remplacée', { exact: true }).isVisible()) &&
      (await lien.count()) === 0,
    'L’école lit « Remplacée », sans lien',
  );
  await capturer('remplacee');

  // 4. Lot C1, reprise du 05/12 : trois valeurs distinctes, contre une page réellement construite et servie ----------------
  // A est servie ; NTanova enregistre C au catalogue sans reconstruire ; l'école propose B (sur C) et NTanova l'accepte.
  // « Ma page » (Chromium, sur l'essai) lit la fiche servie : A pour les familles, B en attente, jamais C pour la page. Puis
  // le site est reconstruit : B est dans la page servie, et « Ma page » le dit. Horaires puis équipements.
  if (!LOT_D) {
    etape('Ma page : A servie, C au catalogue, B acceptée (horaires et équipements)');
    const T = {
      horaires: {
        A: 'Le matin seulement',
        C: 'L’après-midi seulement',
        B: 'L’après-midi · Le soir',
      },
      equipements: {
        A: 'Il y en a : Eau. Il n’y en a pas : Cantine.',
        C: 'Il y en a : Eau, Électricité. Il n’y en a pas : Cantine.',
        B: 'Il y en a : Cantine, Eau, Électricité.',
      },
    };
    // La fiche servie, comme la lit « Ma page » : ses deux attributs de valeurs (`src/modele/page-servie.ts`).
    const servieDe = async (cible) => {
      const html = await fetch(`${url(cible, SITE.manguiers)}?lecture=${Date.now()}`, {
        cache: 'no-store',
      }).then((r) => r.text());
      const un = (a) => [
        ...new Set([...html.matchAll(new RegExp(`${a}="([^"]*)"`, 'g'))].map((m) => m[1])),
      ];
      return {
        horaires: un('data-horaires-servis').join('|'),
        equipements: un('data-equipements-servis').join('|'),
        revisionH: un('data-revision-horaires').join('|'),
        revisionE: un('data-revision-equipements').join('|'),
      };
    };
    const catalogue = () =>
      sql(`select concat_ws(' / ', (select shifts::text from public.campuses where id = '${SITE.manguiers}'),
             (select string_agg(key || ':' || value, ',' order by key) from public.campus_facts where campus_id = '${SITE.manguiers}'))`);
    const bloc = (titre) =>
      page.getByRole('main').getByRole('region', { name: titre, exact: true });
    const lireBloc = async (titre) => {
      const b = bloc(titre);
      await b.waitFor({ timeout: 15000 });
      return {
        termes: await b.getByRole('term').allInnerTexts(),
        definitions: await b.getByRole('definition').allInnerTexts(),
        correction: (await b.locator('[data-correction]').allInnerTexts()).join(' '),
        avertissement: (await b.locator('[data-avertissement-page]').allInnerTexts()).join(' '),
        texte: await b.innerText(),
      };
    };
    const attendreBloc = async (titre, condition, texte) => {
      let lu = null;
      for (let i = 0; i < 30; i += 1) {
        lu = await lireBloc(titre).catch(() => null);
        if (lu && condition(lu)) return constat(true, texte);
        await pause(500);
      }
      console.error(`${titre} lu :\n${JSON.stringify(lu, null, 2)}`);
      constat(false, texte);
    };
    const capturerPage = async (nom) => {
      if (!CAPTURES) return;
      mkdirSync(CAPTURES, { recursive: true });
      await page.setViewportSize({ width: 375, height: 812 });
      await bloc('Horaires').scrollIntoViewIfNeeded();
      await page.screenshot({ path: join(CAPTURES, `${nom}-375.png`), fullPage: true });
      await page.setViewportSize({ width: 1280, height: 800 });
      await page.screenshot({ path: join(CAPTURES, `${nom}-1280.png`), fullPage: true });
      await page.setViewportSize({ width: 360, height: 640 });
    };

    // A : une construction, servie sur l'essai (l'écran de l'école) et la production.
    const bA = await construire();
    if (!bA.ok) throw new Error(`Construction : ${bA.erreur}`);
    await servir('essai', bA.sortie);
    await servir('production', bA.sortie);
    const servieA = await servieDe('essai');
    constat(
      servieA.horaires === 'matin' && servieA.equipements === 'cantine:absent eau:present',
      `A lue dans la page servie : horaires « ${servieA.horaires} », équipements « ${servieA.equipements} »`,
    );

    // C : NTanova enregistre au catalogue, par ses écrans (les mêmes appels), sans reconstruire.
    const cH = await rpc(
      'set_campus_profile',
      {
        p_campus: SITE.manguiers,
        p_shifts: ['apres_midi'],
        p_languages: [],
        p_declared_on: '2026-12-04',
        p_source: 'administration',
      },
      ada.jeton,
    );
    const cE = await rpc(
      'set_school_fact',
      {
        p_campus: SITE.manguiers,
        p_fact: null,
        p_key: 'electricite',
        p_label: null,
        p_value: 'present',
        p_source: 'ecole',
        p_observed_on: '2026-12-04',
        p_note: null,
      },
      ada.jeton,
    );
    if (cH.statut >= 300 || cE.statut >= 300)
      throw new Error(`Catalogue C : ${cH.statut} ${cH.texte} ${cE.statut} ${cE.texte}`);
    const servieC = await servieDe('essai');
    constat(
      catalogue() === '{apres_midi} / cantine:absent,eau:present,electricite:present' &&
        servieC.horaires === 'matin' &&
        servieC.equipements === servieA.equipements,
      'C au catalogue (après-midi ; électricité), la page servie porte toujours A',
    );

    await choisirSite('Manguiers');
    await allerA('Ma page');
    await attendreBloc(
      'Horaires',
      (l) =>
        l.definitions.join('|') === `${T.horaires.A}|${T.horaires.C}` &&
        l.texte.includes('Mise à jour du site à venir'),
      'Ma page : A « Sur votre page », C « Enregistré par NTanova, à la prochaine mise à jour du site »',
    );
    await attendreBloc(
      'Équipements et services',
      (l) => l.definitions.join('|') === `${T.equipements.A}|${T.equipements.C}`,
      'Équipements : A sur la page, C enregistré à part',
    );

    // B : l'école propose depuis Ma page (horaires) et par l'appel de la rubrique (équipements) ; NTanova accepte.
    await ouvrirHoraires();
    const casesC =
      (await page.getByRole('checkbox', { name: 'L’après-midi' }).isChecked()) &&
      !(await page.getByRole('checkbox', { name: 'Le matin' }).isChecked());
    await page.getByRole('checkbox', { name: 'Le soir' }).check();
    await envoyerPuisSuivre();
    constat(casesC, 'La saisie part du catalogue (C), pas de la page servie');
    const baseE = await rpc(
      'my_campus_page',
      { p_campus: SITE.manguiers, p_rubric: 'equipements' },
      rose.jeton,
    );
    const pE = randomUUID();
    const envoiE = await rpc(
      'submit_page_proposal',
      {
        p_id: pE,
        p_campus: SITE.manguiers,
        p_rubric: 'equipements',
        p_base: baseE.json[0].base,
        p_proposed: { changes: [{ key: 'cantine', value: 'present' }] },
      },
      rose.jeton,
    );
    if (envoiE.statut !== 200) throw new Error(`Équipements : ${envoiE.statut} ${envoiE.texte}`);
    const pH = sql(
      `select id from prive.page_proposals where campus_id = '${SITE.manguiers}' and rubric = 'horaires' and status = 'envoyee'`,
    );
    const departs = sql(
      `select string_agg(rubric || '=' || base::text, ' ; ' order by rubric) from prive.page_proposals where id in ('${pH}', '${pE}')`,
    );
    constat(
      (await decider(pH, 'accepter')).statut === 200 &&
        (await decider(pE, 'accepter')).statut === 200,
      'NTanova accepte les deux corrections (`decide_page_proposal`)',
    );
    const servieB0 = await servieDe('essai');
    constat(
      departs.includes('apres_midi') &&
        departs.includes('electricite') &&
        catalogue() === '{apres_midi,soir} / cantine:present,eau:present,electricite:present' &&
        servieB0.horaires === 'matin' &&
        servieB0.equipements === servieA.equipements,
      'Les départs sont C ; le catalogue porte B ; la page servie porte toujours A',
    );
    await allerA('Ma page');
    await revenir();
    await attendreBloc(
      'Horaires',
      (l) =>
        l.texte.includes('Acceptée, en attente de mise en ligne') &&
        l.termes.join('|') === 'Sur votre page' &&
        l.definitions.join('|') === T.horaires.A &&
        l.correction.includes(T.horaires.B) &&
        !l.texte.includes(T.horaires.C),
      `Horaires : A (« ${T.horaires.A} ») sur la page, B acceptée en attente, C jamais donnée pour la page`,
    );
    await attendreBloc(
      'Équipements et services',
      (l) =>
        l.texte.includes('Acceptée, en attente de mise en ligne') &&
        l.definitions.join('|') === T.equipements.A &&
        l.correction.includes(T.equipements.B) &&
        !l.texte.includes(T.equipements.C),
      'Équipements : A sur la page, B acceptée en attente, C jamais donnée pour la page',
    );
    await capturerPage('reel-b-acceptee-a-servie');

    // La page servie ne se lit pas : Ma page le dit, B reste en attente, le suivi reste.
    const fiche = `${ORIGINE.essai}/ecoles/**`;
    await contexte.route(fiche, (r) => r.abort());
    await revenir();
    await attendreBloc(
      'Horaires',
      (l) =>
        l.avertissement.startsWith('Votre page en ligne ne se lit pas pour le moment') &&
        l.termes.length === 0 &&
        l.correction.includes(T.horaires.B),
      'Page servie illisible : Ma page le dit et garde B en attente',
    );
    constat(
      await page
        .getByRole('region', { name: 'Ma page en ligne' })
        .getByRole('button', { name: /^(Suivi|Répondre)/ })
        .isVisible(),
      'Le suivi reste accessible',
    );
    await capturerPage('reel-page-illisible');
    await contexte.unroute(fiche);

    // Reconstruction : B dans la page servie ; le constat de la production la met en ligne ; Ma page le lit.
    const bB = await construire();
    if (!bB.ok) throw new Error(`Construction : ${bB.erreur}`);
    await servir('essai', bB.sortie);
    await servir('production', bB.sortie);
    const servieB = await servieDe('production');
    constat(
      servieB.horaires === 'apres_midi soir' &&
        servieB.equipements === 'cantine:present eau:present electricite:present',
      `Après reconstruction, B lue dans la page servie : « ${servieB.horaires} », « ${servieB.equipements} »`,
    );
    const constatsB = [];
    for (const [rubrique, revisionVue] of [
      ['horaires', servieB.revisionH],
      ['equipements', servieB.revisionE],
    ])
      constatsB.push(
        await rpc(
          'record_public_revision',
          {
            p_campus: SITE.manguiers,
            p_rubric: rubrique,
            p_url: url('production', SITE.manguiers),
            p_revision_seen: revisionVue,
          },
          ada.jeton,
        ),
      );
    constat(
      constatsB.every((r) => r.statut === 200) &&
        statut(pH) === 'en_ligne' &&
        statut(pE) === 'en_ligne',
      'Les deux constats de la production : en ligne',
    );
    await allerA('Ma page');
    await revenir();
    await attendreBloc(
      'Horaires',
      (l) =>
        l.texte.includes('Sur votre page') &&
        l.definitions.join('|') === T.horaires.B &&
        l.correction === '' &&
        l.avertissement === '',
      `Horaires : « Sur votre page », ${T.horaires.B}`,
    );
    await attendreBloc(
      'Équipements et services',
      (l) => l.definitions.join('|') === T.equipements.B && l.correction === '',
      `Équipements : « Sur votre page », ${T.equipements.B}`,
    );
    await capturerPage('reel-b-sur-la-page');
  }

  etape('Un site jamais publié');
  // Les cases portent les horaires du site (matin) : la correction ajoute le soir.
  if (LOT_D) await proposer(SITE.fleuve, ['matin', 'soir']);
  else {
    await choisirSite('Fleuve');
    await ouvrirHoraires();
    await page.getByRole('checkbox', { name: 'Le soir' }).check();
    await envoyerPuisSuivre();
    await lit('Envoyée à NTanova pour relecture.');
  }
  const p3 = sql(
    `select id from prive.page_proposals where campus_id = '${SITE.fleuve}' and status = 'envoyee'`,
  );
  await decider(p3, 'accepter');
  const nonPublie = await rpc(
    'record_public_revision',
    {
      p_campus: SITE.fleuve,
      p_rubric: 'horaires',
      p_url: url('production', SITE.fleuve),
      p_revision_seen: revision(SITE.fleuve),
    },
    ada.jeton,
  );
  await revenir();
  // Au lot D, la même attente sans sa part d'écran (la phrase lue, le lien absent).
  if (LOT_D)
    constat(
      code(nonPublie) === 'PT409' && statut(p3) === 'acceptee',
      'Une fiche non publiée ne se constate pas (PT409) : la correction attend',
    );
  else
    constat(
      code(nonPublie) === 'PT409' &&
        statut(p3) === 'acceptee' &&
        (await lit('Horaires acceptés. NTanova doit encore confirmer leur mise en ligne.')) &&
        (await lien.count()) === 0,
      'Une fiche non publiée ne se constate pas (PT409) : la correction attend, sans lien public',
    );
  await constatEcran(
    async () => (await page.evaluate(() => window.__violations)).length === 0,
    'Aucune violation de la CSP',
  );
} catch (e) {
  echecs += 1;
  console.error(`\nArrêt : ${e instanceof Error ? e.stack : e}`);
} finally {
  await navigateur?.close().catch(() => {});
  for (const s of Object.values(serveurs)) s.kill();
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
    `\n${total - Math.min(echecs, total)} / ${total} constats vérifiés (${SCENARIO})${echecs ? `, ${echecs} échec(s)` : ''}.`,
  );
  process.exitCode = echecs ? 1 : 0;
}
