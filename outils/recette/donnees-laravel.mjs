#!/usr/bin/env node
// Les données fictives de la migration Laravel (lot 07 du plan du 18/12/2026), sur la pile ÉPHÉMÈRE `source` seulement.
// À la main, jamais en CI :
//
//   node outils/recette/donnees-laravel.mjs            reconstruit deux fois depuis zéro, compare, puis efface la pile
//   node outils/recette/donnees-laravel.mjs --tests    en plus, les tests pgTAP du dépôt sur la première reconstruction
//   node outils/recette/donnees-laravel.mjs --garder   laisse la pile et ses données en place à la fin (lot 08), et écrit
//                                                     les identifiants de recette dans le dossier de la pile (lot 10 bis)
//
//   1. une recette à la fois : verrou, pile `source` neuve (`pile-ephemere.sh`), toutes les migrations du dépôt ;
//   2. les contrôles de la cible : 127.0.0.1 et ports 564xx, aucun lien vers un projet distant, aucun serveur étranger,
//      aucun abonnement, versions relevées, historique complet, clés étrangères validées ;
//   3. les données, toutes fictives (`[Exemple]`, `@recette.invalid`, mots de passe tirés au hasard à chaque pile) :
//      deux écoles, les Palmiers (un site) et les Manguiers (deux sites) ; Ada administratrice, avec deux facteurs TOTP
//      vérifiés et le second facteur exigé pour l'administration (la fonction de maintenance de la production) ; Rémi
//      relais actif ; Rose, directrice responsable aux Palmiers et secrétaire qui tient la page du site de Mpita aux
//      Manguiers ; Paul, responsable de tout le lycée les Manguiers ; Théo, qui tient la page du seul site Centre ; Nina,
//      sans mandat ni relais actif. Les mandats passent par le vrai circuit : invitation d'Ada, acceptation par la
//      personne elle-même, par l'API ;
//      le même établissement fictif que `apps/laravel/app/Infrastructure/Fictif/CatalogueFictif.php` (deux campus publiés,
//      niveaux, horaires, positions, rythmes) et un troisième campus en brouillon, que rien de public ne doit montrer ;
//   4. le rôle de lecture de Laravel, propre à cette pile (lot 08) : `ntanova_laravel_lecture`, sans héritage, en lecture
//      seule par défaut, avec le seul droit de lire quelques colonnes des projections publiques ; il n'existe dans aucune
//      migration : pour une base partagée, il faudra une décision du fondateur et une migration ;
//   5. une empreinte des données posées et des droits du rôle ; la pile remise à zéro puis repeuplée doit donner la même empreinte ;
//   6. la pile effacée, vérifié (sauf `--garder`, qui affiche les réglages locaux de Laravel pour cette pile et écrit
//      `identifiants-recette.json` dans le dossier de la pile, lisible par son seul propriétaire, effacé avec elle :
//      `node outils/recette/recette-laravel.mjs` le lit pour la recette à la main).
//
// Les identifiants sont fixés ici et les numéros publics tirés après `setseed` : deux reconstructions donnent les mêmes.
// Aucune donnée ne vient de la base en ligne ni de la pile de développement (`ntanova-site`, ports 543xx), jamais touchée.
import { spawnSync } from 'node:child_process';
import { createHash, randomUUID } from 'node:crypto';
import { IDENTIFIANTS, PERSONNES } from './recette-commun.mjs';
import { totp as codeTotp } from './totp.mjs';
import { existsSync, readdirSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
const TRAVAIL = '/tmp/ntanova-recette-source';
const GARDER = process.argv.includes('--garder');
const TESTS = process.argv.includes('--tests');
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
  if (r.status !== 0) throw new Error(`pile-ephemere ${args[0]} : ${(r.stderr ?? '').trim()}`);
  return (r.stdout ?? '').trim();
};
const sql = (requete) => pile('psql', 'source', '-Atc', requete);

// Les identifiants fixes des données fictives.
const E = {
  palmiers: 'a7000000-0000-4000-8000-000000000001',
  manguiers: 'a7000000-0000-4000-8000-000000000002',
};
const SITE = {
  palmiers: 'b7000000-0000-4000-8000-000000000011',
  centre: 'b7000000-0000-4000-8000-000000000021',
  mpita: 'b7000000-0000-4000-8000-000000000022',
};
// L'établissement que le catalogue fictif de Laravel décrit, pour comparer les deux sources (numéros publics mis à part).
const EXEMPLE = 'a7000000-0000-4000-8000-000000000003';
const CAMPUS_EXEMPLE = {
  quartier: 'b7000000-0000-4000-8000-000000000031',
  mongo: 'b7000000-0000-4000-8000-000000000032',
  brouillon: 'b7000000-0000-4000-8000-000000000033',
};
const LECTEUR = 'ntanova_laravel_lecture';
// Les colonnes que Laravel lit, et rien d'autre : `apps/laravel/app/Infrastructure/Postgres/`.
const COLONNES_LUES = {
  public_campuses: [
    'id',
    'institution_id',
    'institution_name',
    'kind',
    'label',
    'slug',
    'public_number',
    'division_slugs',
    'division_names',
    'latitude',
    'longitude',
    'shifts',
  ],
  public_campus_cycles: ['campus_id', 'cycle'],
  public_campus_programs: ['campus_id', 'rhythms'],
};
let motDePasseLecteur = '';
// La clé publique de la pile (pas un secret) : Laravel appelle les fonctions de la base par sa Data API.
let clePublique = '';
const COMPTE = Object.fromEntries(Object.entries(PERSONNES).map(([cle, p]) => [cle, p.id]));
// Les personnes du dernier passage : leurs mots de passe et secrets TOTP, pour `identifiants-recette.json` (`--garder`).
let personnesPosees = {};
const migrationsDuDepot = readdirSync(join(RACINE, 'supabase/migrations'))
  .filter((f) => /^\d{14}_.*\.sql$/.test(f))
  .map((f) => f.slice(0, 14))
  .sort();

// Les contrôles de la cible, avant toute écriture.
const controlerLaCible = (S, passage) => {
  for (const a of [S.API_URL, S.DB_URL]) {
    const u = new URL(a);
    constat(
      u.hostname === '127.0.0.1' && u.port.startsWith('564'),
      `${passage} : ${u.protocol}//${u.host} est la pile éphémère locale`,
    );
  }
  const liens = ['project-ref', 'linked-project.json', 'pooler-url'].filter((f) =>
    existsSync(join(TRAVAIL, 'supabase/.temp', f)),
  );
  constat(liens.length === 0, `${passage} : le dossier de la pile ne connaît aucun projet distant`);
  const [serveurs, abonnements, correspondances, extensionsReseau] = sql(`
    select (select count(*) from pg_foreign_server) || '|' || (select count(*) from pg_subscription) || '|'
      || (select count(*) from pg_user_mappings) || '|'
      || coalesce((select string_agg(extname, ',') from pg_extension where extname in ('dblink', 'postgres_fdw', 'pg_net', 'http')), '')`).split(
    '|',
  );
  constat(
    serveurs === '0' && abonnements === '0' && correspondances === '0',
    `${passage} : aucun serveur étranger, abonnement ni correspondance d'utilisateur`,
  );
  constat(
    extensionsReseau === '',
    `${passage} : aucune extension réseau (dblink, postgres_fdw, pg_net, http)${extensionsReseau ? ` : ${extensionsReseau}` : ''}`,
  );
  const taches = sql(
    `select count(*) || '|' || count(*) filter (where command ~* 'http|net\\.') from cron.job`,
  ).split('|');
  constat(
    taches[1] === '0',
    `${passage} : ${taches[0]} tâche(s) pg_cron, aucune ne sort sur le réseau`,
  );
  const [nb, derniere] = sql(
    `select count(*) || '|' || max(version) from supabase_migrations.schema_migrations`,
  ).split('|');
  constat(
    Number(nb) === migrationsDuDepot.length && derniere === migrationsDuDepot.at(-1),
    `${passage} : ${nb} migrations appliquées sur ${migrationsDuDepot.length} du dépôt, dernière ${derniere}`,
  );
  const [cles, nonValidees, contrainteNonValidees] = sql(`
    select count(*) filter (where c.contype = 'f') || '|' || count(*) filter (where c.contype = 'f' and not c.convalidated) || '|'
      || count(*) filter (where c.contype = 'c' and not c.convalidated)
    from pg_constraint c join pg_namespace n on n.oid = c.connamespace where n.nspname in ('public', 'prive')`).split(
    '|',
  );
  constat(
    nonValidees === '0',
    `${passage} : ${cles} clés étrangères dans public et prive, toutes validées`,
  );
  return { cles, contrainteNonValidees };
};

const relever = () => {
  const lignes = sql(`
    select 'postgres ' || current_setting('server_version') union all
    select 'postgis ' || extensions.postgis_lib_version() union all
    select e.extname || ' ' || e.extversion from pg_extension e
      where e.extname in ('ltree', 'pg_trgm', 'unaccent', 'pgcrypto', 'pg_cron') order by 1`).split(
    '\n',
  );
  const cli = spawnSync('pnpm', ['--dir', RACINE, 'exec', 'supabase', '--version'], {
    encoding: 'utf8',
  })
    .stdout.trim()
    .split('\n')[0];
  const image = spawnSync(
    'docker',
    ['inspect', '--format', '{{.Config.Image}}', 'supabase_db_ntanova-recette-source'],
    { encoding: 'utf8' },
  ).stdout.trim();
  return { cli, image, lignes };
};

const poserLesDonnees = async (S) => {
  const vide = sql(
    `select (select count(*) from public.institutions) + (select count(*) from auth.users)`,
  );
  if (vide !== '0')
    throw new Error(
      'La base n’est pas vide : les données fictives ne se posent que sur une pile neuve.',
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
    return { statut: r.status, json, texte };
  };
  // Après une remise à zéro, Auth et la passerelle redémarrent : attendre qu'Auth réponde à l'administration avant
  // d'écrire, plutôt que de rejouer une écriture.
  const pret = async () => {
    try {
      const r = await appel('/auth/v1/admin/users?per_page=1', { cle: S.SECRET_KEY });
      return r.statut === 200;
    } catch {
      return false;
    }
  };
  for (let essai = 0; !(await pret()); essai += 1) {
    if (essai >= 60) throw new Error('Auth ne répond pas sur la pile éphémère.');
    await new Promise((r) => setTimeout(r, 1000));
  }
  const rpc = (f, corps, jeton) => appel(`/rest/v1/rpc/${f}`, { methode: 'POST', corps, jeton });

  // Les écoles : publiées dans Tié-Tié, numéros publics tirés après une graine fixe.
  sql(`
    select setseed(0.2026);
    insert into public.institutions (id, name, kind) values
      ('${E.palmiers}', '[Exemple] École des Palmiers', 'privee'),
      ('${E.manguiers}', '[Exemple] Lycée les Manguiers', 'privee');
    insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
    select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, 'publiee'
    from (values
      ('${SITE.palmiers}', '${E.palmiers}', 'exemple-ecole-des-palmiers', null),
      ('${SITE.centre}', '${E.manguiers}', 'exemple-lycee-les-manguiers-centre', 'Centre'),
      ('${SITE.mpita}', '${E.manguiers}', 'exemple-lycee-les-manguiers-mpita', 'Mpita')
    ) v(id, inst, slug, label)
    cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d
    order by v.id;
    insert into public.institutions (id, name, kind) values ('${EXEMPLE}', '[Groupe scolaire Exemple]', 'privee');
    insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication, position, position_source)
    select v.id::uuid, '${EXEMPLE}', 'groupe-scolaire-exemple', d.id, 'admin', v.label, v.publication,
      extensions.st_setsrid(extensions.st_makepoint(v.lon, v.lat), 4326), 'ecole'
    from (values
      ('${CAMPUS_EXEMPLE.quartier}', 'Campus du quartier', 'loandjili', -4.7955, 11.928, 'publiee'),
      ('${CAMPUS_EXEMPLE.mongo}', 'Campus de Mongo-Mpoukou', 'mongo_mpoukou', -4.8, 11.89, 'publiee'),
      ('${CAMPUS_EXEMPLE.brouillon}', 'Campus en préparation', 'ngoyo', -4.79, 11.87, 'brouillon')
    ) v(id, label, division, lat, lon, publication)
    join public.geo_divisions d on d.path::text = 'congo.pointe_noire.pointe_noire.' || v.division
    order by v.id;
    select public.set_campus_profile('${CAMPUS_EXEMPLE.quartier}', '{matin}', '{}', date '2026-12-01', 'ecole');
    insert into public.campus_cycles (campus_id, cycle)
    select v.campus::uuid, v.cycle from (values
      ('${CAMPUS_EXEMPLE.quartier}', 'maternelle'), ('${CAMPUS_EXEMPLE.quartier}', 'primaire'),
      ('${CAMPUS_EXEMPLE.quartier}', 'college'), ('${CAMPUS_EXEMPLE.quartier}', 'lycee'),
      ('${CAMPUS_EXEMPLE.mongo}', 'maternelle'), ('${CAMPUS_EXEMPLE.mongo}', 'primaire'),
      ('${CAMPUS_EXEMPLE.brouillon}', 'primaire')
    ) v(campus, cycle);
    insert into public.campus_programs (campus_cycle_id, title, rhythms)
    select id, 'Enseignement général', '{jour,soir}' from public.campus_cycles
    where campus_id = '${CAMPUS_EXEMPLE.quartier}' and cycle = 'lycee';`);

  // Les comptes : créés par Auth (le déclencheur donne le profil), identifiants fixes, adresse confirmée.
  const personnes = {};
  for (const [cle, id] of Object.entries(COMPTE)) {
    const p = {
      cle,
      id,
      courriel: `${cle}@recette.invalid`,
      motDePasse: `recette-${randomUUID()}`,
    };
    const r = await appel('/auth/v1/admin/users', {
      methode: 'POST',
      cle: S.SECRET_KEY,
      jeton: S.SECRET_KEY,
      corps: { id, email: p.courriel, password: p.motDePasse, email_confirm: true },
    });
    if (r.statut !== 200 || r.json?.id !== id)
      throw new Error(
        `Compte ${cle} : ${r.statut}, identifiant ${r.json?.id === id ? 'fixe' : 'non repris'}`,
      );
    personnes[cle] = p;
  }
  const { ada, remi, rose, paul, theo, nina } = personnes;
  sql(`
    insert into prive.admins (id) values ('${ada.id}');
    select public.activer_relais('${remi.id}', (select id from public.lots where nom = 'Tié-Tié'));`);
  const connexion = async (p) => {
    const r = await appel('/auth/v1/token?grant_type=password', {
      methode: 'POST',
      corps: { email: p.courriel, password: p.motDePasse },
    });
    if (r.statut !== 200) throw new Error(`Connexion de ${p.cle} : ${r.statut}`);
    return r.json.access_token;
  };
  for (const p of [ada, rose, paul, theo, nina, remi]) p.jeton = await connexion(p);

  // Les mandats, par le vrai circuit : invitation d'Ada, acceptation par la personne elle-même.
  // Rose : deux fonctions, deux rôles, deux écoles. Paul : tout un établissement. Théo : un seul site, sans plus.
  const inviter = async (personne, institution, site, role, fonction) => {
    const r = await rpc(
      'invite_school_member',
      {
        p_institution: institution,
        p_campus: site,
        p_scope: site ? 'site' : 'etablissement',
        p_role: role,
        p_email: personne.courriel,
        p_channel: 'appel',
        p_verified_at: new Date(Date.now() - 3_600_000).toISOString(),
        p_function: fonction,
      },
      ada.jeton,
    );
    if (r.statut !== 200) throw new Error(`Invitation : ${r.statut}`);
    return r.json[0].token;
  };
  for (const [personne, ...invitation] of [
    [rose, E.palmiers, SITE.palmiers, 'responsable', 'Directrice'],
    [rose, E.manguiers, SITE.mpita, 'tient_la_page', 'Secrétaire'],
    [paul, E.manguiers, null, 'responsable', 'Proviseur'],
    [theo, E.manguiers, SITE.centre, 'tient_la_page', 'Surveillant'],
  ]) {
    const jetonInvitation = await inviter(personne, ...invitation);
    const r = await rpc('accept_school_invitation', { p_token: jetonInvitation }, personne.jeton);
    if (r.statut !== 200) throw new Error(`Acceptation de ${personne.cle} : ${r.statut}`);
  }

  // Ada : deux facteurs TOTP vérifiés (celui de tous les jours et celui de secours), puis le second facteur exigé pour
  // l'administration, par la fonction de maintenance de la production : la recette ne l'affaiblit pas, elle l'exerce.
  const facteur = async (jeton, nom) => {
    const auth = (chemin, corps) => appel(`/auth/v1${chemin}`, { methode: 'POST', jeton, corps });
    const f = await auth('/factors', { factor_type: 'totp', friendly_name: nom });
    if (f.statut !== 200) throw new Error(`Facteur ${nom} : ${f.statut}`);
    const defi = await auth(`/factors/${f.json.id}/challenge`);
    const v = await auth(`/factors/${f.json.id}/verify`, {
      challenge_id: defi.json?.id,
      code: codeTotp(f.json.totp.secret),
    });
    if (v.statut !== 200) throw new Error(`Vérification du facteur ${nom} : ${v.statut}`);
    return { secret: f.json.totp.secret, jeton: v.json.access_token };
  };
  const quotidien = await facteur(ada.jeton, 'quotidien');
  const secours = await facteur(quotidien.jeton, 'secours');
  ada.totp = quotidien.secret;
  ada.totpSecours = secours.secret;
  sql(
    `select prive.exiger_aal2_admin(true, 'Recette Laravel : le second facteur, comme en production')`,
  );
  const accesAda = async (jeton) => (await rpc('mon_acces_admin', {}, jeton)).json ?? {};
  const [auMotDePasse, auxDeuxFacteurs] = [
    await accesAda(ada.jeton),
    await accesAda(secours.jeton),
  ];
  constat(
    auMotDePasse.administrateur === true &&
      auMotDePasse.aal2_exige === true &&
      auMotDePasse.acces === false &&
      auxDeuxFacteurs.acces === true,
    'Ada : administratrice, refusée au mot de passe seul, admise après le code (deux facteurs vérifiés)',
  );

  // Ce que la base et l'API en disent.
  const mandats = await rpc('my_school_memberships', {}, rose.jeton);
  const ecoles = new Set((mandats.json ?? []).map((m) => m.institution_id));
  const roles = new Set((mandats.json ?? []).map((m) => m.role));
  constat(
    mandats.statut === 200 && mandats.json.length === 2 && ecoles.size === 2 && roles.size === 2,
    'Rose lit par l’API ses deux mandats : deux écoles, deux rôles',
  );
  const fonctions = sql(
    `select string_agg(verified_function, ', ' order by verified_function) from prive.school_invitations where status = 'acceptee'`,
  );
  constat(
    fonctions === 'Directrice, Proviseur, Secrétaire, Surveillant',
    `Quatre fonctions vérifiées par NTanova : ${fonctions}`,
  );
  const publiques = await appel(
    '/rest/v1/public_campuses?select=id,public_number,institution_name&order=id',
  );
  constat(
    publiques.statut === 200 && publiques.json.length === 5,
    'Un visiteur lit les cinq sites publiés par public_campuses (clé publiable), pas le brouillon',
  );
  constat(
    sql(`select statut from public.relais where id = '${remi.id}'`) === 'actif',
    'Rémi est relais actif',
  );
  const mandatsDe = async (p) => (await rpc('my_school_memberships', {}, p.jeton)).json ?? [];
  const [dePaul, deTheo, deNina, deRemi] = [
    await mandatsDe(paul),
    await mandatsDe(theo),
    await mandatsDe(nina),
    await mandatsDe(remi),
  ];
  constat(
    dePaul.length === 1 && dePaul[0].role === 'responsable' && dePaul[0].campus_id === null,
    'Paul est responsable de tout le lycée les Manguiers (aucun site précisé)',
  );
  constat(
    deTheo.length === 1 &&
      deTheo[0].role === 'tient_la_page' &&
      deTheo[0].campus_id === SITE.centre,
    'Théo tient la page du seul site Centre des Manguiers',
  );
  const relaisDeNina = (await rpc('est_relais_actif', {}, nina.jeton)).json;
  constat(
    deNina.length === 0 && deRemi.length === 0 && relaisDeNina === false,
    'Nina n’a ni mandat ni relais actif ; Rémi, relais, n’a aucun mandat d’école',
  );
  personnesPosees = personnes;
  constat(
    sql(`select count(*) from public.school_memberships m
         where not exists (select 1 from public.institutions i where i.id = m.institution_id)
            or (m.campus_id is not null and not exists (select 1 from public.campuses c where c.id = m.campus_id and c.institution_id = m.institution_id))`) ===
      '0',
    'Les liens sans clé étrangère (mandat → école, site) désignent des lignes existantes et cohérentes',
  );
  constat(
    sql(`select count(*) from public.public_campuses where institution_id = '${EXEMPLE}'`) === '2',
    'L’établissement du catalogue fictif : deux campus publiés, le brouillon absent de public_campuses',
  );

  // Le rôle de lecture de Laravel : un mot de passe neuf par pile, jamais écrit dans le dépôt.
  motDePasseLecteur = `lecture-${randomUUID()}`;
  const droits = Object.entries(COLONNES_LUES)
    .map(
      ([vue, colonnes]) => `grant select (${colonnes.join(', ')}) on public.${vue} to ${LECTEUR};`,
    )
    .join('\n');
  const r = spawnSync(PILE, ['psql', 'source', '-v', `mdp=${motDePasseLecteur}`], {
    encoding: 'utf8',
    env,
    input: `
      create role ${LECTEUR} login password :'mdp' noinherit nocreatedb nocreaterole noreplication nobypassrls
        connection limit 10;
      alter role ${LECTEUR} set default_transaction_read_only = on;
      alter role ${LECTEUR} set statement_timeout = '5s';
      alter role ${LECTEUR} set search_path = public;
      grant usage on schema public to ${LECTEUR};
      ${droits}
    `,
  });
  if (r.status !== 0) throw new Error(`Rôle de lecture : ${(r.stderr ?? '').trim()}`);
  constat(
    sql(
      `select rolcanlogin and not rolinherit and not rolsuper and not rolbypassrls from pg_roles where rolname = '${LECTEUR}'`,
    ) === 't',
    `Rôle ${LECTEUR} : connexion, sans héritage, ni super-utilisateur, ni contournement des règles de ligne`,
  );
};

// L'empreinte : ce qui doit être identique d'une reconstruction à l'autre (ni dates, ni jetons, ni mots de passe).
const empreinte = () => {
  const texte = sql(`
    select json_build_object(
      'institutions', (select json_agg(json_build_object('id', id, 'name', name, 'kind', kind) order by id) from public.institutions),
      'campuses', (select json_agg(json_build_object('id', id, 'institution', institution_id, 'slug', slug, 'label', label,
                     'publication', publication, 'numero', public_number) order by id) from public.campuses),
      'comptes', (select json_agg(json_build_object('id', u.id, 'courriel', u.email, 'confirme', u.email_confirmed_at is not null,
                     'profil', p.id is not null) order by u.id) from auth.users u left join public.profiles p on p.id = u.id),
      'admins', (select json_agg(id order by id) from prive.admins),
      'aal2_exige', (select admin_aal2_exige from prive.reglages_securite where ligne),
      'facteurs', (select json_agg(json_build_object('compte', user_id, 'nom', friendly_name, 'statut', status)
                     order by user_id, friendly_name) from auth.mfa_factors),
      'relais', (select json_agg(json_build_object('id', id, 'statut', statut) order by id) from public.relais),
      'mandats', (select json_agg(json_build_object('compte', account_id, 'ecole', institution_id, 'site', campus_id, 'role', role,
                     'statut', status) order by institution_id) from public.school_memberships),
      'invitations', (select json_agg(json_build_object('ecole', institution_id, 'site', campus_id, 'role', role,
                     'fonction', verified_function, 'statut', status) order by institution_id) from prive.school_invitations),
      'publiques', (select json_agg(json_build_object('id', id, 'numero', public_number, 'nom', institution_name) order by id)
                     from public.public_campuses),
      'cycles', (select json_agg(json_build_object('campus', campus_id, 'cycle', cycle) order by campus_id, cycle)
                     from public.campus_cycles),
      'lecteur', (select json_agg(json_build_object('vue', table_name, 'colonne', column_name, 'droit', privilege_type)
                     order by table_name, column_name, privilege_type)
                     from information_schema.column_privileges where grantee = '${LECTEUR}')
    )`);
  return { texte, hash: createHash('sha256').update(texte).digest('hex') };
};

let verrouille = false;
try {
  etape('Verrou et pile éphémère neuve, toutes les migrations du dépôt');
  console.log(pile('verrouiller'));
  verrouille = true;
  console.log(pile('demarrer', 'source'));
  let S = JSON.parse(pile('etat', 'source'));
  const premier = controlerLaCible(S, '1re reconstruction');
  const versions = relever();
  console.log(`  ${versions.cli} · image ${versions.image}`);
  for (const l of versions.lignes) console.log(`  ${l}`);
  console.log(
    `  ${premier.contrainteNonValidees} contrainte(s) CHECK de domaine « not valid » (attendues : ajoutées sans relire l’existant)`,
  );

  if (TESTS) {
    etape('Tests pgTAP du dépôt');
    const r = spawnSync(PILE, ['tests', 'source'], {
      encoding: 'utf8',
      env,
      maxBuffer: 64 * 1024 * 1024,
    });
    const resume = `${r.stdout ?? ''}${r.stderr ?? ''}`
      .split('\n')
      .filter((l) => /^(Files=|Result:|Failed)/.test(l));
    for (const l of resume) console.log(`  ${l}`);
    constat(r.status === 0, 'pgTAP du dépôt sur la pile reconstruite');
  }

  etape('Données fictives, premier passage');
  await poserLesDonnees(S);
  const a = empreinte();
  console.log(`  empreinte ${a.hash}`);

  etape('Remise à zéro de la pile éphémère, puis second passage');
  console.log(pile('vider', 'source'));
  S = JSON.parse(pile('etat', 'source'));
  clePublique = S.PUBLISHABLE_KEY;
  controlerLaCible(S, '2e reconstruction');
  await poserLesDonnees(S);
  const b = empreinte();
  console.log(`  empreinte ${b.hash}`);
  constat(
    a.hash === b.hash,
    'Deux reconstructions depuis zéro donnent exactement les mêmes données',
  );
  if (a.hash !== b.hash) console.log(`  1er : ${a.texte}\n  2e  : ${b.texte}`);
} catch (e) {
  echecs += 1;
  console.error(`\nArrêt : ${e.message}`);
} finally {
  if (verrouille && !GARDER) {
    etape('Nettoyage');
    try {
      console.log(pile('liberer'));
    } catch (e) {
      echecs += 1;
      console.error(e.message);
    }
  } else if (verrouille) {
    console.log(
      `\nPile gardée : http://127.0.0.1:56421 (base 127.0.0.1:56422). Pour la lire puis l'effacer :`,
    );
    console.log(`  NTANOVA_RECETTE_JETON=${JETON} outils/recette/pile-ephemere.sh etat source`);
    if (motDePasseLecteur) {
      console.log('Réglages locaux de Laravel pour cette pile (à ne copier nulle part ailleurs) :');
      console.log('  NTANOVA_CATALOGUE=postgres NTANOVA_ANNUAIRE_PORT=56422');
      console.log(`  NTANOVA_ANNUAIRE_MOT_DE_PASSE=${motDePasseLecteur}`);
      console.log(
        `  NTANOVA_DONNEES_URL=http://127.0.0.1:56421 NTANOVA_DONNEES_CLE_PUBLIQUE=${clePublique}`,
      );
      // Les identifiants de recette, pour cette pile seulement : dans son dossier (effacé par « liberer »), lisibles par
      // ce seul compte du Mac, jamais dans le dépôt ni affichés ici.
      writeFileSync(
        IDENTIFIANTS,
        `${JSON.stringify(
          {
            jeton: JETON,
            laravel: {
              NTANOVA_CATALOGUE: 'postgres',
              NTANOVA_ANNUAIRE_PORT: '56422',
              NTANOVA_ANNUAIRE_MOT_DE_PASSE: motDePasseLecteur,
              NTANOVA_DONNEES_URL: 'http://127.0.0.1:56421',
              NTANOVA_DONNEES_CLE_PUBLIQUE: clePublique,
            },
            comptes: Object.values(personnesPosees).map((p) => ({
              cle: p.cle,
              courriel: p.courriel,
              motDePasse: p.motDePasse,
              ...(p.totp ? { totp: p.totp, totpSecours: p.totpSecours } : {}),
            })),
          },
          null,
          2,
        )}\n`,
        { mode: 0o600 },
      );
      console.log(
        'Recette à la main (identifiants, codes, serveur) : node outils/recette/recette-laravel.mjs',
      );
    }
    console.log(`  NTANOVA_RECETTE_JETON=${JETON} outils/recette/pile-ephemere.sh liberer`);
  }
  console.log(
    `\n${total - echecs}/${total} contrôles réussis${echecs ? `, ${echecs} échec(s)` : ''}.`,
  );
  process.exitCode = echecs ? 1 : 0;
}
