#!/usr/bin/env node
// La relecture de NTanova et la mise en ligne constatée (lot 2 SaaS, ticket 258), par la VRAIE API, sur la pile ÉPHÉMÈRE
// `source` seulement, avec des comptes et des établissements fictifs. À la main, jamais en CI. Deux scénarios :
//
//   node outils/recette/exercice-relecture.mjs          le site actuel : la pile porte TOUTES les migrations du dépôt ; le
//                                                        site est construit contre elle, servi par Wrangler, et la révision
//                                                        EXACTE est lue à l'URL de la fiche servie ;
//   node outils/recette/exercice-relecture.mjs --lot-2  la recette historique du lot 2 : la pile s'arrête à la migration
//                                                        d'avant ce lot, la migration s'applique sur ses données, puis son
//                                                        retour arrière et la migration rejouée.
//
// Pourquoi deux (04/12) : le code construit exige le schéma de son temps (depuis `20261206100000`, il refuse un catalogue
// sans les équipements servis). Une pile arrêtée au lot 2 ne se construit plus avec le code actuel, et une pile à jour ne
// peut plus défaire le lot 2 : les migrations suivantes en dépendent. Le scénario du lot 2 lit donc, à la place de la page
// construite, ce que la construction lit : la projection publique (`public_campuses`, par l'API et la clé publiable). La
// construction et la page servie se prouvent dans le scénario du site actuel.
//
// pgTAP prouve les règles dans la base (`supabase/tests/lot_2_relecture.test.sql`). Les deux scénarios suivent :
//   1. une recette à la fois : verrou, pile `source`, des sites avec horaires, chacun avec sa révision ; au lot 2, c'est la
//      migration qui la tire, sur ces sites d'avant elle, sans toucher à la date de mise à jour ;
//   2. les mandats ouverts par l'invitation ; l'origine publique réglée sur le site servi par Wrangler ;
//   3. une première construction (au lot 2 : une première lecture de la projection) : chaque fiche porte la révision de ses
//      horaires ;
//   4. les refus par rôle (visiteur, école, compte sans rôle, service) ;
//   5. le dialogue : question de NTanova, réponse rejouée cinq fois en même temps (une seule s'écrit), réponses refusées
//      (sans mandat, autre école), contenu d'origine intact ;
//   6. accepter : cinq appuis simultanés n'écrivent qu'une fois ; seuls les horaires changent, langues et provenance restent ;
//   7. une construction ÉCHOUÉE : la page servie garde l'ancienne révision, rien ne passe en ligne ;
//   8. la construction suivante : la révision exacte est lue, « en ligne » ; délai mesuré depuis l'acceptation ;
//   9. plusieurs révisions qui se succèdent, une saisie de l'administration après l'acceptation, un transfert de site
//      après l'acceptation, puis une construction : en ligne, remplacée, à revérifier ;
//  10. en concurrence : une acceptation tenue ouverte pendant un rattachement, puis un rattachement tenu ouvert pendant une
//      acceptation ;
//  11. un mandat retiré pendant le dialogue ;
//  12. au lot 2 seulement : le retour arrière SQL, refusé tant que l'historique n'est pas gardé, puis appliqué ; la
//      migration se rejoue ;
//  13. la pile effacée, vérifié.
import { spawn, spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
const inconnus = process.argv.slice(2).filter((a) => a !== '--lot-2');
if (inconnus.length > 0) {
  console.error(
    `Option inconnue : ${inconnus.join(' ')}. Sans option : le site actuel ; --lot-2 : la recette du lot 2.`,
  );
  process.exit(2);
}
const LOT_2 = process.argv.includes('--lot-2');
const SCENARIO = LOT_2 ? 'lot 2 historique' : 'site actuel';
const DERNIERE = readdirSync(join(RACINE, 'supabase/migrations'))
  .filter((f) => /^\d{14}_.*\.sql$/.test(f))
  .map((f) => f.slice(0, 14))
  .sort()
  .at(-1);
const VERSION_AVANT = '20261202100000';
const VERSION_LOT = '20261202200000';
const RETOUR = join(
  RACINE,
  `supabase/retours/${VERSION_LOT}_lot_2_relecture_publication.retour.sql`,
);
const PORT_SITE = 4473;
const ORIGINE = `http://127.0.0.1:${PORT_SITE}`;
const JETON = randomUUID();
const env = {
  ...process.env,
  NTANOVA_RECETTE_JETON: JETON,
  NTANOVA_RECETTE_PID: String(process.pid),
};
const construction = mkdtempSync(join(tmpdir(), 'ntanova-relecture-'));

let echecs = 0;
let total = 0;
const constat = (vrai, texte) => {
  total += 1;
  if (!vrai) echecs += 1;
  console.log(`${vrai ? 'OK    ' : 'ÉCHEC '} ${texte}`);
};
const etape = (titre) => console.log(`\n— ${titre}`);
const pile = (args, entree) => {
  const r = spawnSync(PILE, args, { encoding: 'utf8', env, input: entree });
  if (r.status !== 0) throw new Error(`pile-ephemere ${args[0]} : ${(r.stderr ?? '').trim()}`);
  return (r.stdout ?? '').trim();
};
const sql = (requete) => pile(['psql', 'source', '-Atc', requete]);
const version = () => sql('select max(version) from supabase_migrations.schema_migrations');
const pause = (ms) => new Promise((r) => setTimeout(r, ms));
const attendre = async (condition, texte) => {
  for (let i = 0; i < 150; i += 1) {
    if (condition()) return;
    await pause(100);
  }
  throw new Error(`Attente trop longue : ${texte}`);
};
const sessionTenue = (requetes, marque) => {
  const enfant = spawn(PILE, ['psql', 'source', '-At'], { env });
  let sortie = '';
  let erreurs = '';
  enfant.stdout.on('data', (d) => (sortie += d));
  enfant.stderr.on('data', (d) => (erreurs += d));
  const fin = new Promise((resoudre) =>
    enfant.on('close', (code) => resoudre({ code, sortie, erreurs })),
  );
  enfant.stdin.write(`begin;\n${requetes}\nselect 'tenue-${marque}';\n`);
  return {
    tenue: () =>
      sql(
        `select count(*) from pg_stat_activity where state = 'idle in transaction' and query like '%tenue-${marque}%'`,
      ) === '1',
    valider: () => {
      enfant.stdin.write('commit;\n');
      enfant.stdin.end();
      return fin;
    },
  };
};
const enAttenteDeVerrou = (fonction) =>
  sql(
    `select count(*) from pg_stat_activity where wait_event_type = 'Lock' and query like '%${fonction}%'`,
  ) !== '0';

let verrouille = false;
let serveur = null;
try {
  // 1. La pile : au lot 2, arrêtée à la migration d'avant ce lot ; pour le site actuel, toutes les migrations du dépôt -------
  console.log(`Scénario : ${SCENARIO}.`);
  etape('Verrou et pile éphémère');
  console.log(pile(['verrouiller']));
  verrouille = true;
  if (LOT_2) {
    console.log(pile(['demarrer', 'source', VERSION_LOT]));
    console.log(pile(['vider', 'source', VERSION_AVANT]));
  } else {
    console.log(pile(['demarrer', 'source']));
  }
  const S = JSON.parse(pile(['etat', 'source']));
  for (const a of [S.API_URL, S.DB_URL]) {
    const u = new URL(a);
    if (u.hostname !== '127.0.0.1' || !u.port.startsWith('564'))
      throw new Error(`Cible refusée : ${u.host}`);
  }
  constat(
    LOT_2
      ? version() === VERSION_AVANT &&
          sql("select to_regclass('prive.page_proposal_messages') is null") === 't'
      : version() === DERNIERE,
    LOT_2
      ? `La pile est à la migration d’avant ce lot (${VERSION_AVANT})`
      : `La pile porte toutes les migrations du dépôt, jusqu’à ${DERNIERE}`,
  );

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
    return { statut: r.status, json };
  };
  const rpc = (fonction, corps, jeton, cle) =>
    appel(`/rest/v1/rpc/${fonction}`, { methode: 'POST', corps: corps ?? {}, jeton, cle });
  const code = (r) => (r.statut >= 400 ? r.json?.code : 'ok');

  const E = {
    palmiers: 'a3000000-0000-4000-8000-00000000f001',
    manguiers: 'a3000000-0000-4000-8000-00000000f002',
    fleuve: 'a3000000-0000-4000-8000-00000000f003',
  };
  const SITE = {
    palmiers: 'b3000000-0000-4000-8000-00000000f011',
    centre: 'b3000000-0000-4000-8000-00000000f021',
    annexe: 'b3000000-0000-4000-8000-00000000f022',
    pont: 'b3000000-0000-4000-8000-00000000f023',
    gare: 'b3000000-0000-4000-8000-00000000f024',
    fleuve: 'b3000000-0000-4000-8000-00000000f031',
  };
  etape(LOT_2 ? 'Sites d’avant, puis la migration' : 'Les sites et leurs horaires');
  sql(`
    insert into public.institutions (id, name, kind) values
      ('${E.palmiers}', '[Exemple] École des Palmiers', 'privee'),
      ('${E.manguiers}', '[Exemple] Complexe scolaire Les Manguiers', 'privee'),
      ('${E.fleuve}', '[Exemple] Groupe scolaire du Fleuve', 'privee');
    insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
    select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, 'publiee'
    from (values
      ('${SITE.palmiers}', '${E.palmiers}', 'recette3-palmiers', null),
      ('${SITE.centre}', '${E.manguiers}', 'recette3-manguiers-centre', 'Centre'),
      ('${SITE.annexe}', '${E.manguiers}', 'recette3-manguiers-annexe', 'Annexe'),
      ('${SITE.pont}', '${E.manguiers}', 'recette3-manguiers-pont', 'Pont'),
      ('${SITE.gare}', '${E.manguiers}', 'recette3-manguiers-gare', 'Gare'),
      ('${SITE.fleuve}', '${E.fleuve}', 'recette3-fleuve', null)
    ) v(id, inst, slug, label)
    cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;
    update public.campuses set shifts = '{matin}', teaching_languages = '{francais,lingala}', shifts_source = 'ecole',
      shifts_declared_on = '2026-11-20', languages_source = 'ecole', languages_declared_on = '2026-11-20',
      updated_at = '2026-11-21 10:00+00' where id = '${SITE.palmiers}';
    update public.campuses set shifts = '{journee}', shifts_source = 'administration', shifts_declared_on = '2026-11-18',
      updated_at = '2026-11-19 10:00+00' where id::text like 'b3000000-%' and id <> '${SITE.palmiers}' and id <> '${SITE.fleuve}';
    update public.campuses set shifts = '{matin}', shifts_source = 'administration', shifts_declared_on = '2026-11-18',
      updated_at = '2026-11-19 10:00+00' where id = '${SITE.fleuve}';`);
  const lignes = () =>
    sql(`select string_agg(concat_ws(' ', slug, shifts::text, teaching_languages::text, shifts_source, languages_source, updated_at::text), ' / ' order by slug)
         from public.campuses where id::text like 'b3000000-%'`);
  if (LOT_2) {
    const avant = lignes();
    console.log(pile(['migrer', 'source']));
    constat(version() === VERSION_LOT, `La migration ${VERSION_LOT} s’applique sur ces données`);
    constat(
      lignes() === avant,
      'Horaires, langues, provenance et date de mise à jour des sites restent identiques',
    );
  }
  constat(
    sql(
      `select count(distinct shifts_revision) from public.campuses where id::text like 'b3000000-%'`,
    ) === '6',
    'Chaque site qui a des horaires reçoit sa propre révision',
  );

  const personnes = {};
  for (const cle of ['ada', 'rose', 'paul', 'lea', 'nina', 'xavier']) {
    const p = { cle, courriel: `${cle}@recette.invalid`, motDePasse: `recette-${randomUUID()}` };
    const r = await appel('/auth/v1/admin/users', {
      methode: 'POST',
      cle: S.SECRET_KEY,
      jeton: S.SECRET_KEY,
      corps: {
        email: p.courriel,
        password: p.motDePasse,
        email_confirm: true,
        user_metadata: { full_name: cle },
      },
    });
    if (r.statut !== 200) throw new Error(`Compte ${cle} : ${r.statut}`);
    p.id = r.json.id;
    personnes[cle] = p;
  }
  const { ada, rose, paul, lea, nina, xavier } = personnes;
  sql(`insert into prive.admins (id) values ('${ada.id}');`);
  for (const p of Object.values(personnes)) {
    const r = await appel('/auth/v1/token?grant_type=password', {
      methode: 'POST',
      corps: { email: p.courriel, password: p.motDePasse },
    });
    if (r.statut !== 200) throw new Error(`Connexion de ${p.cle} : ${r.statut}`);
    p.jeton = r.json.access_token;
  }

  // 2. Les mandats ; l'origine publique ------------------------------------------------------------------------------------
  etape('Mandats et origine publique');
  const mandats = {};
  const ouvrir = async (p, institution, site, role) => {
    const i = await rpc(
      'invite_school_member',
      {
        p_institution: institution,
        p_campus: site,
        p_scope: site ? 'site' : 'etablissement',
        p_role: role,
        p_email: p.courriel,
        p_channel: 'appel',
        p_verified_at: new Date(Date.now() - 3_600_000).toISOString(),
        p_function: 'Secrétaire',
      },
      ada.jeton,
    );
    if (i.statut !== 200)
      throw new Error(`Invitation de ${p.cle} : ${i.statut} ${JSON.stringify(i.json)}`);
    const a = await rpc('accept_school_invitation', { p_token: i.json[0].token }, p.jeton);
    if (a.statut !== 200) throw new Error(`Acceptation de ${p.cle} : ${a.statut}`);
    mandats[p.cle] = a.json[0].membership_id;
  };
  await ouvrir(rose, E.palmiers, SITE.palmiers, 'tient_la_page');
  await ouvrir(paul, E.manguiers, null, 'responsable');
  await ouvrir(lea, E.manguiers, SITE.centre, 'tient_la_page');
  await ouvrir(nina, E.fleuve, SITE.fleuve, 'tient_la_page');
  constat(
    Object.keys(mandats).length === 4,
    'Quatre mandats : un mono-site, un établissement multi-sites, deux sites',
  );
  sql(`update prive.reglages_vitrine set origine_publique = '${ORIGINE}'`);
  constat(
    code(await appel('/rest/v1/reglages_vitrine', { jeton: ada.jeton })) !== 'ok',
    'L’origine publique se règle en SQL, jamais par l’API',
  );
  const chemin = (site) =>
    sql(
      `select '/ecoles/' || slug || '-' || public_number || '/' from public.campuses where id = '${site}'`,
    );
  const url = (site) => `${ORIGINE}${chemin(site)}`;
  const revision = (site) =>
    sql(`select coalesce(shifts_revision::text, '') from public.campuses where id = '${site}'`);

  // 3. Construire, servir, lire ---------------------------------------------------------------------------------------------
  // Le site actuel : la vraie construction, servie par Wrangler, la révision lue dans la page. Le lot 2 : la projection que
  // la construction lit (`public_campuses`, clé publiable), gardée telle quelle comme une page servie jusqu'à la suivante.
  let numero = 0;
  let projectionServie = null;
  const lireProjection = async (adresseBase) => {
    const debut = Date.now();
    try {
      const r = await fetch(`${adresseBase}/rest/v1/public_campuses?select=id,shifts_revision`, {
        headers: { apikey: S.PUBLISHABLE_KEY, Authorization: `Bearer ${S.PUBLISHABLE_KEY}` },
      });
      if (!r.ok) return { ok: false, duree: Date.now() - debut, erreur: `HTTP ${r.status}` };
      const fiches = await r.json();
      return {
        ok: true,
        sortie: new Map(fiches.map((f) => [f.id, f.shifts_revision ?? ''])),
        duree: Date.now() - debut,
      };
    } catch (e) {
      return {
        ok: false,
        duree: Date.now() - debut,
        erreur: e instanceof Error ? e.message : String(e),
      };
    }
  };
  const construire = async (adresseBase = S.API_URL) => {
    if (LOT_2) return lireProjection(adresseBase);
    numero += 1;
    const sortie = join(construction, `site-${numero}`);
    const debut = Date.now();
    const b = spawnSync('pnpm', ['exec', 'astro', 'build', '--outDir', sortie], {
      cwd: RACINE,
      encoding: 'utf8',
      env: {
        ...process.env,
        PUBLIC_ADAPTATEUR: 'supabase',
        PUBLIC_SUPABASE_URL: adresseBase,
        PUBLIC_SUPABASE_PUBLISHABLE_KEY: S.PUBLISHABLE_KEY,
        PUBLIC_WHATSAPP: '242000000000',
      },
    });
    return {
      ok: b.status === 0,
      sortie,
      duree: Date.now() - debut,
      erreur: (b.stderr ?? '').slice(-300),
    };
  };
  const servir = async (sortie) => {
    if (LOT_2) {
      projectionServie = sortie;
      return;
    }
    if (serveur) {
      serveur.kill();
      await new Promise((r) => serveur.once('close', r));
    }
    writeFileSync(
      join(construction, 'wrangler.json'),
      JSON.stringify({
        name: 'ntanova-recette-relecture',
        compatibility_date: '2026-10-15',
        assets: {
          directory: sortie,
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
    for (let i = 0; i < 60; i += 1) {
      if (
        await fetch(`${ORIGINE}/`).then(
          (r) => r.ok,
          () => false,
        )
      )
        return;
      await pause(1000);
    }
    throw new Error('Wrangler ne répond pas');
  };
  // Ce que fait l'écran « Corrections » : lire la fiche servie sans cache, puis faire constater la révision lue.
  const lireServie = async (site) => {
    if (LOT_2) return projectionServie?.get(site) ?? null;
    const html = await fetch(`${url(site)}?constat=${Date.now()}`, { cache: 'no-store' }).then(
      (r) => r.text(),
    );
    const vues = [
      ...new Set([...html.matchAll(/data-revision-horaires="([^"]*)"/g)].map((m) => m[1])),
    ];
    return vues.length === 1 ? vues[0] : null;
  };
  const constater = async (site) => {
    const vue = await lireServie(site);
    const r = await rpc(
      'record_public_revision',
      { p_campus: site, p_rubric: 'horaires', p_url: url(site), p_revision_seen: vue },
      ada.jeton,
    );
    if (r.statut !== 200)
      throw new Error(`Constat ${site} : ${r.statut} ${JSON.stringify(r.json)}`);
    return { vue, etats: Object.fromEntries(r.json.map((l) => [l.proposal_id, l.status])) };
  };

  etape(
    LOT_2
      ? 'Première lecture de la projection publique'
      : 'Première construction, servie par Wrangler',
  );
  const b0 = await construire();
  if (!b0.ok) throw new Error(`Construction : ${b0.erreur}`);
  await servir(b0.sortie);
  const rev0 = revision(SITE.palmiers);
  constat(
    (await lireServie(SITE.palmiers)) === rev0 &&
      (await lireServie(SITE.centre)) === revision(SITE.centre),
    `Chaque fiche porte la révision de ses horaires (${LOT_2 ? 'projection lue' : 'construction'} en ${Math.round(b0.duree / 1000)} s)`,
  );

  // 4. Les refus par rôle ---------------------------------------------------------------------------------------------------
  etape('Les refus par rôle');
  const base = async (p, site) =>
    (await rpc('my_campus_page', { p_campus: site, p_rubric: 'horaires' }, p.jeton)).json[0].base;
  const envoyer = async (p, site, shifts) => {
    const id = randomUUID();
    const r = await rpc(
      'submit_page_proposal',
      {
        p_id: id,
        p_campus: site,
        p_rubric: 'horaires',
        p_base: await base(p, site),
        p_proposed: { shifts },
      },
      p.jeton,
    );
    if (r.statut !== 200)
      throw new Error(`Envoi de ${p.cle} : ${r.statut} ${JSON.stringify(r.json)}`);
    return id;
  };
  const versionDe = (id) =>
    Number(sql(`select row_version from prive.page_proposals where id = '${id}'`));
  const statut = (id) => sql(`select status from prive.page_proposals where id = '${id}'`);
  const decider = (id, decision, message = null, jeton = ada.jeton, v = versionDe(id)) =>
    rpc(
      'decide_page_proposal',
      { p_id: id, p_row_version: v, p_decision: decision, p_message: message },
      jeton,
    );

  const p1 = await envoyer(rose, SITE.palmiers, ['matin', 'soir']);
  const refus = {
    visiteur: await rpc('admin_page_proposals', { p_view: 'a_traiter' }),
    rose: await rpc('admin_page_proposals', { p_view: 'a_traiter' }, rose.jeton),
    roseDecide: await decider(p1, 'accepter', null, rose.jeton),
    xavier: await decider(p1, 'refuser', 'Non.', xavier.jeton),
    service: await rpc('admin_page_proposals', { p_view: 'a_traiter' }, S.SECRET_KEY, S.SECRET_KEY),
    roseConstat: await rpc(
      'record_public_revision',
      {
        p_campus: SITE.palmiers,
        p_rubric: 'horaires',
        p_url: url(SITE.palmiers),
        p_revision_seen: rev0,
      },
      rose.jeton,
    ),
  };
  constat(
    Object.values(refus).every((r) => r.statut === 401 || r.statut === 403) &&
      statut(p1) === 'envoyee',
    `Visiteur, école, compte sans rôle et service ne lisent ni ne décident (${Object.entries(refus)
      .map(([k, r]) => `${k} ${r.statut}`)
      .join(', ')})`,
  );
  const file = await rpc('admin_page_proposals', { p_view: 'a_traiter' }, ada.jeton);
  constat(
    file.statut === 200 &&
      file.json.length === 1 &&
      file.json[0].author_name === 'rose' &&
      file.json[0].public_path === chemin(SITE.palmiers),
    'L’administration lit la file : le site, l’auteur, l’adresse publique',
  );

  // 5. Le dialogue ----------------------------------------------------------------------------------------------------------
  etape('Le dialogue de précision');
  const q = await decider(p1, 'preciser', 'Le soir, est-ce pour les adultes ?');
  constat(
    code(q) === 'ok' && q.json[0].status === 'precision_demandee',
    'NTanova demande une précision',
  );
  const lu = (await rpc('my_page_proposals', { p_campus: SITE.palmiers }, rose.jeton)).json.find(
    (x) => x.proposal_id === p1,
  );
  constat(
    lu.status_reason === 'Le soir, est-ce pour les adultes ?' &&
      lu.messages.length === 1 &&
      !('author_id' in lu.messages[0]),
    'Rose lit la question à son retour, sans identifiant de compte',
  );
  const idReponse = randomUUID();
  const repondre = (
    p,
    id = idReponse,
    texte = 'Oui, des cours du soir pour adultes.',
    v = versionDe(p1),
  ) =>
    rpc(
      'answer_page_proposal',
      { p_id: p1, p_row_version: v, p_reply_id: id, p_message: texte },
      p.jeton,
    );
  const vRose = versionDe(p1);
  constat(
    (await repondre(xavier, randomUUID(), 'Je réponds.', vRose)).statut === 403 &&
      (await repondre(nina, randomUUID(), 'Je réponds.', vRose)).statut === 403,
    'Un compte sans mandat et une autre école ne répondent pas (HTTP 403)',
  );
  const cinq = await Promise.all(
    [1, 2, 3, 4, 5].map(() => repondre(rose, idReponse, undefined, vRose)),
  );
  constat(
    cinq.every((r) => r.statut === 200) &&
      cinq.filter((r) => r.json[0].replayed === false).length === 1 &&
      sql(
        `select count(*) from prive.page_proposal_messages where proposal_id = '${p1}' and kind = 'reponse'`,
      ) === '1' &&
      statut(p1) === 'envoyee',
    'Cinq envois simultanés de la même réponse : une seule s’écrit, la proposition repasse chez NTanova',
  );
  constat(
    sql(
      `select proposed::text || ' ' || base::text from prive.page_proposals where id = '${p1}'`,
    ).startsWith('{"shifts": ["matin", "soir"]} {"shifts": ["matin"]'),
    'La proposition d’origine reste intacte',
  );

  // 6. Accepter -------------------------------------------------------------------------------------------------------------
  etape('Accepter : seulement les horaires');
  const vAccept = versionDe(p1);
  const appuis = await Promise.all(
    [1, 2, 3, 4, 5].map(() => decider(p1, 'accepter', null, ada.jeton, vAccept)),
  );
  const tAccept = Date.now();
  constat(
    appuis.every((r) => r.statut === 200 && r.json[0].status === 'acceptee') &&
      appuis.filter((r) => r.json[0].replayed === false).length === 1 &&
      sql(
        `select count(*) from prive.school_profile_history where after_data ->> 'proposition' = '${p1}'`,
      ) === '1',
    'Cinq appuis simultanés sur « Accepter » : une seule écriture, quatre rejouées',
  );
  const rev1 = revision(SITE.palmiers);
  constat(
    sql(
      `select concat_ws(' ', shifts::text, shifts_source, teaching_languages::text, languages_source, languages_declared_on) from public.campuses where id = '${SITE.palmiers}'`,
    ) === '{matin,soir} ecole {francais,lingala} ecole 2026-11-20' &&
      rev1 !== rev0 &&
      sql(`select applied_revision from prive.page_proposals where id = '${p1}'`) === rev1,
    'Les horaires et leur provenance changent ; les langues et la leur restent ; la révision acceptée est retenue',
  );
  constat(
    (await rpc('my_page_proposals', { p_campus: SITE.palmiers }, rose.jeton)).json.find(
      (x) => x.proposal_id === p1,
    ).status === 'acceptee',
    'Rose lit « acceptée, en attente de mise en ligne »',
  );

  // 7. Une construction échouée ---------------------------------------------------------------------------------------------
  etape('Une construction échouée');
  const echec = await construire('http://127.0.0.1:9');
  const c1 = await constater(SITE.palmiers);
  constat(
    !echec.ok && c1.vue === rev0 && c1.etats[p1] === 'acceptee' && statut(p1) === 'acceptee',
    'La construction échoue : la page servie garde l’ancienne révision, la proposition reste en attente',
  );
  const refusAdresse = await rpc(
    'record_public_revision',
    {
      p_campus: SITE.palmiers,
      p_rubric: 'horaires',
      p_url: `https://essai.ntanova.com${chemin(SITE.palmiers)}`,
      p_revision_seen: rev1,
    },
    ada.jeton,
  );
  constat(
    refusAdresse.statut === 400 && statut(p1) === 'acceptee',
    'Un constat à une autre adresse que l’URL publique réglée est refusé (HTTP 400)',
  );

  // 8. La construction suivante -----------------------------------------------------------------------------------------
  etape('La construction suivante : en ligne');
  const b1 = await construire();
  if (!b1.ok) throw new Error(`Construction : ${b1.erreur}`);
  await servir(b1.sortie);
  const c2 = await constater(SITE.palmiers);
  const tEnLigne = Date.now();
  const echeance = Number(
    sql(
      `select extract(epoch from prive.echeance_mise_en_ligne(accepted_at)) * 1000 from prive.page_proposals where id = '${p1}'`,
    ),
  );
  constat(
    c2.vue === rev1 &&
      c2.etats[p1] === 'en_ligne' &&
      sql(`select online_url from prive.page_proposals where id = '${p1}'`) === url(SITE.palmiers),
    'La révision exacte acceptée est servie : en ligne, avec l’adresse du constat',
  );
  const delai = Math.round((tEnLigne - tAccept) / 1000);
  constat(
    tEnLigne < echeance,
    `Délai de la recette, de l’acceptation au constat : ${delai} s (dont construction ${Math.round(b1.duree / 1000)} s), avant l’échéance (${new Date(echeance).toISOString()})`,
  );

  // 9. Révisions successives, saisie de l'administration, transfert ------------------------------------------------------
  etape('Révisions successives, saisie de l’administration, transfert de site');
  const p2 = await envoyer(lea, SITE.centre, ['matin']);
  await decider(p2, 'accepter');
  const p3 = await envoyer(lea, SITE.centre, ['apres_midi']);
  await decider(p3, 'accepter');
  const p4 = await envoyer(nina, SITE.fleuve, ['soir']);
  await decider(p4, 'accepter');
  const saisie = await rpc(
    'set_campus_profile',
    {
      p_campus: SITE.fleuve,
      p_shifts: ['journee'],
      p_languages: [],
      p_declared_on: '2026-12-01',
      p_source: 'administration',
    },
    ada.jeton,
  );
  const revAvantAnnexe = revision(SITE.annexe);
  const p5 = await envoyer(paul, SITE.annexe, ['soir']);
  await decider(p5, 'accepter');
  const p5bis = await envoyer(paul, SITE.annexe, ['apres_midi']);
  await decider(p5bis, 'accepter');
  const transfert = await rpc(
    'attach_campus_to_institution',
    { p_campus: SITE.annexe, p_institution: E.fleuve },
    ada.jeton,
  );
  constat(
    code(saisie) === 'ok' && code(transfert) === 'ok' && statut(p5) === 'a_reverifier',
    'Deux acceptations au Centre, une au Fleuve puis une saisie de l’administration, une à l’Annexe puis son transfert',
  );
  const b2 = await construire();
  if (!b2.ok) throw new Error(`Construction : ${b2.erreur}`);
  await servir(b2.sortie);
  const cCentre = await constater(SITE.centre);
  const cFleuve = await constater(SITE.fleuve);
  const cAnnexe = await constater(SITE.annexe);
  constat(
    cCentre.etats[p2] === 'remplacee' && cCentre.etats[p3] === 'en_ligne',
    'Centre : la dernière révision est servie, en ligne ; la précédente, jamais servie, est « remplacée »',
  );
  constat(
    cFleuve.vue === revision(SITE.fleuve) && cFleuve.etats[p4] === 'remplacee',
    'Fleuve : la saisie de l’administration est servie à la place de la proposition, « remplacée »',
  );
  constat(
    (LOT_2
      ? cAnnexe.vue === revAvantAnnexe
      : cAnnexe.vue === revision(SITE.annexe) &&
        cAnnexe.vue !== revAvantAnnexe &&
        sql(`select shifts::text from public.campuses where id = '${SITE.annexe}'`) ===
          '{journee}') &&
      Object.keys(cAnnexe.etats).length === 0 &&
      statut(p5) === 'a_reverifier' &&
      statut(p5bis) === 'a_reverifier' &&
      sql(`select shifts::text from public.public_campuses where id = '${SITE.annexe}'`) ===
        '{journee}',
    LOT_2
      ? 'Annexe transférée : la projection sert la révision antérieure aux deux acceptations en vérification'
      : 'Annexe transférée : le catalogue rend les horaires d’avant les deux acceptations, et la fiche sert cette nouvelle révision',
  );
  const reAccept = await decider(p5, 'accepter');
  constat(
    reAccept.statut === 409 && statut(p5) === 'a_reverifier',
    'Elle ne s’accepte plus : le site appartient à un autre établissement (HTTP 409)',
  );

  // 10. En concurrence avec un rattachement -------------------------------------------------------------------------------
  etape('Acceptation et rattachement simultanés');
  const p6 = await envoyer(paul, SITE.pont, ['soir']);
  const acceptTenue = sessionTenue(
    `select set_config('request.jwt.claims', '{"sub":"${ada.id}","role":"authenticated"}', true);
     select status from public.decide_page_proposal('${p6}', ${versionDe(p6)}, 'accepter', null);`,
    'acceptation',
  );
  await attendre(acceptTenue.tenue, 'l’acceptation tenue ouverte');
  const rattachePont = rpc(
    'attach_campus_to_institution',
    { p_campus: SITE.pont, p_institution: E.fleuve },
    ada.jeton,
  );
  await attendre(
    () => enAttenteDeVerrou('attach_campus_to_institution'),
    'le rattachement en attente',
  );
  const finAccept = await acceptTenue.valider();
  const rPont = await rattachePont;
  constat(
    finAccept.code === 0 &&
      rPont.statut === 200 &&
      statut(p6) === 'a_reverifier' &&
      sql(`select shifts::text from public.campuses where id = '${SITE.pont}'`) ===
        (LOT_2 ? '{soir}' : '{journee}'),
    'Le rattachement attend l’acceptation, puis renvoie l’acceptée non publiée en vérification',
  );
  const p7 = await envoyer(paul, SITE.gare, ['matin']);
  const v7 = versionDe(p7);
  const rattachementTenu = sessionTenue(
    `select set_config('request.jwt.claims', '{"sub":"${ada.id}","role":"authenticated"}', true);
     select public.attach_campus_to_institution('${SITE.gare}', '${E.fleuve}') is not null;`,
    'rattachement',
  );
  await attendre(rattachementTenu.tenue, 'le rattachement tenu ouvert');
  const acceptPendant = decider(p7, 'accepter', null, ada.jeton, v7);
  await attendre(
    () => enAttenteDeVerrou('decide_page_proposal'),
    'l’acceptation en attente du site',
  );
  const finRattachement = await rattachementTenu.valider();
  const rGare = await acceptPendant;
  constat(
    finRattachement.code === 0 &&
      rGare.statut === 409 &&
      statut(p7) === 'a_reverifier' &&
      sql(`select shifts::text from public.campuses where id = '${SITE.gare}'`) === '{journee}',
    `L’acceptation attend le rattachement, puis est refusée (HTTP ${rGare.statut}) : la fiche ne change pas`,
  );
  constat(
    sql('select deadlocks from pg_stat_database where datname = current_database()') === '0',
    'Aucun interblocage',
  );

  // 11. Un mandat retiré pendant le dialogue ------------------------------------------------------------------------------
  etape('Un mandat retiré pendant le dialogue');
  const p8 = await envoyer(rose, SITE.palmiers, ['matin']);
  await decider(p8, 'preciser', 'Seulement le matin ?');
  const retrait = await rpc(
    'revoke_school_membership',
    { p_membership: mandats.rose, p_reason: 'départ de la personne' },
    ada.jeton,
  );
  const reponseApres = await rpc(
    'answer_page_proposal',
    {
      p_id: p8,
      p_row_version: versionDe(p8),
      p_reply_id: randomUUID(),
      p_message: 'Oui, le matin.',
    },
    rose.jeton,
  );
  const refusNtanova = await decider(p8, 'refuser', 'Sans réponse de l’école.');
  constat(
    code(retrait) === 'ok' &&
      reponseApres.statut === 403 &&
      code(refusNtanova) === 'ok' &&
      statut(p8) === 'refusee',
    'Mandat retiré, session encore ouverte : Rose ne répond plus (HTTP 403) ; NTanova traite la proposition',
  );
  constat(
    sql(
      `select string_agg(coalesce(from_status, '') || '→' || to_status, ' ' order by id) from prive.journal_propositions where proposal_id = '${p1}'`,
    ) ===
      '→envoyee envoyee→precision_demandee precision_demandee→envoyee envoyee→acceptee acceptee→en_ligne' &&
      sql('select count(*) from prive.constats_publication') === '5',
    'Chaque décision est au journal, dans l’ordre ; chaque constat accepté est écrit (5), les constats refusés non',
  );

  // 12. Le retour arrière, puis la migration rejouée : au lot 2 seulement (une pile à jour ne peut plus défaire le lot 2) ---
  if (LOT_2) {
    etape('Retour arrière');
    let refusRetour = '';
    try {
      pile(['psql', 'source'], readFileSync(RETOUR, 'utf8'));
    } catch (e) {
      refusRetour = e instanceof Error ? e.message : String(e);
    }
    constat(
      /garder hors de la base/.test(refusRetour) &&
        sql("select to_regclass('prive.page_proposal_messages') is not null") === 't',
      'Refusé tant que le dialogue, les constats et les remplacées ne sont pas gardés hors de la base',
    );
    const horairesAvant = sql(
      `select string_agg(concat_ws(' ', c.slug, h.shifts::text, h.source, c.teaching_languages::text), ' / ' order by c.slug)
        from public.campuses c join prive.horaires_a_publier h on h.campus_id = c.id where c.id::text like 'b3000000-%'`,
    );
    pile(
      ['psql', 'source'],
      `set ntanova.retour_relecture_avec_historique = 'oui';\n${readFileSync(RETOUR, 'utf8')}`,
    );
    constat(
      sql(
        "select to_regclass('prive.page_proposal_messages') is null and to_regprocedure('public.decide_page_proposal(uuid,integer,text,text)') is null",
      ) === 't' &&
        sql(
          "select count(*) from information_schema.columns where table_name = 'public_campuses' and column_name = 'shifts_revision'",
        ) === '0' &&
        sql(
          `select string_agg(status, ',' order by status) from prive.page_proposals where id in ('${p2}', '${p4}')`,
        ) === 'a_reverifier,a_reverifier' &&
        sql(
          `select string_agg(concat_ws(' ', slug, shifts::text, shifts_source, teaching_languages::text), ' / ' order by slug) from public.campuses where id::text like 'b3000000-%'`,
        ) === horairesAvant,
      'Appliqué : relecture et révision parties ; les remplacées repassent à revérifier ; les horaires publiables et leur provenance restent',
    );
    const pAvant = await rpc('my_page_proposals', { p_campus: SITE.centre }, lea.jeton);
    constat(
      pAvant.statut === 200 && !('messages' in pAvant.json[0]),
      'Le suivi de l’école d’avant sert de nouveau',
    );
    sql(`delete from supabase_migrations.schema_migrations where version = '${VERSION_LOT}'`);
    console.log(pile(['migrer', 'source']));
    constat(
      version() === VERSION_LOT &&
        sql(
          `select count(*) from public.campuses where id::text like 'b3000000-%' and shifts_revision is not null`,
        ) === '6',
      'La migration se rejoue sur ces données',
    );
  }
} catch (e) {
  echecs += 1;
  console.error(`\nArrêt : ${e instanceof Error ? e.stack : e}`);
} finally {
  if (serveur) serveur.kill();
  rmSync(construction, { recursive: true, force: true });
  if (verrouille) {
    etape('Nettoyage');
    try {
      console.log(pile(['liberer']));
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
