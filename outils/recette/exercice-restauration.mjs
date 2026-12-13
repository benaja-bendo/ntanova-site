#!/usr/bin/env node
// L'exercice de reprise après sinistre (lot 0, ticket 248), sur les piles ÉPHÉMÈRES de recette seulement, avec des comptes
// et des données fictifs. À la main, jamais en CI :
//
//   node outils/recette/exercice-restauration.mjs
//
// Deux piles : `source` (on y fabrique les données et les sauvegardes) et `cible` (un projet neuf, ses propres clés de
// signature). Le déroulé :
//   1. une recette à la fois : verrou, et une autre recette refusée ;
//   2. la source : six comptes (Ada et Xavier à l'administration ; Rémi, Gaël, Wil relais actifs ; Sara suspendue), deux
//      liens Google (celui de Rémi correspond à la base, celui de Gaël non), une école publiée avec un contact public, une
//      fiche de Rémi et sa photo, les formulaires ouverts ;
//      Ada et Xavier enrôlent deux facteurs TOTP chacun, et la maintenance active l'exigence `aal2` (volet 3) ;
//      les mandats d'école (lot 1 SaaS) : Mona et Yann acceptent leur invitation par l'API ; celles d'Iris (portée
//      établissement) et de Léo attendent ;
//   3. la sauvegarde planifiée, telle quelle (sans identités), puis l'archive A avec identités, dans un instantané ;
//   4. après A : Wil suspendu, Xavier retiré de l'administration, le contact public retiré, notés dans un registre HORS de
//      la base ; Yann quitte lui-même l'école et Léo refuse son invitation, par l'API (lot B des retours du 03/12) ; Iris
//      accepte son invitation ; puis l'archive B ;
//   5. les refus avant toute écriture : mauvaise clé, base de développement, base en ligne, pile source, mauvais jeton,
//      archive sans identités, archive altérée (diagnostic sans donnée personnelle) ;
//   6. A restaurée dans la cible : identités, droits fermés, anciennes sessions, fiche sortie de la publication, formulaires
//      fermés, photo identique et protégée ; tous les mandats retirés, les invitations en attente annulées. B est restaurée
//      dans un nouveau projet, avec de nouvelles clés ;
//   7. le rapprochement sur preuve : refus et réouvertures (le mandat de Mona rouvert en un mandat neuf ; celui de Yann,
//      retiré avant B, jamais) ; puis, par la vraie API, l'ancien jeton toujours refusé, la nouvelle connexion autorisée qui
//      marche, les droits de chacun, la photo, les anciens liens d'invitation qui ne rouvrent rien ;
//      l'exigence `aal2` revient avec la copie, pas les facteurs (Auth ne les sauvegarde pas) : Ada, rouverte, est en aal1
//      sans facteur, refusée, réenrôle un appareil sur la cible, puis l'administration s'ouvre ;
//   8. la republication comparée, la remise en service (formulaires rouverts), plus aucune restauration possible ;
//   9. les piles effacées, vérifié : un nettoyage incomplet fait échouer l'exercice.
import { execFileSync, spawnSync } from 'node:child_process';
import { createHash, randomUUID } from 'node:crypto';
import {
  mkdtempSync,
  readFileSync,
  readdirSync,
  rmSync,
  writeFileSync,
  appendFileSync,
  mkdirSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { codeNeuf } from './totp.mjs';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
const PG17 = '/opt/homebrew/opt/postgresql@17/bin';
const JETON = randomUUID();
const env = {
  ...process.env,
  PATH: `${PG17}:${process.env.PATH}`,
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
const lancer = (commande, args, envPlus = {}) => {
  const r = spawnSync(commande, args, { encoding: 'utf8', env: { ...env, ...envPlus } });
  return { code: r.status, sortie: (r.stdout ?? '').trim(), erreur: (r.stderr ?? '').trim() };
};
const pile = (...args) => {
  const r = lancer(PILE, args);
  if (r.code !== 0) throw new Error(`pile-ephemere ${args.join(' ')} : ${r.erreur}`);
  return r.sortie;
};
const sql = (role, requete) => pile('psql', role, '-Atc', requete);
const empreinte = (octets) => createHash('sha256').update(octets).digest('hex');

const travail = mkdtempSync(join(tmpdir(), 'ntanova-exercice-'));
const registre = join(travail, 'registre-independant.txt');
let verrouille = false;
try {
  // 1. Une recette à la fois ------------------------------------------------------------------------------------------
  etape('Verrou et piles');
  console.log(pile('verrouiller'));
  verrouille = true;
  const autre = { NTANOVA_RECETTE_JETON: randomUUID(), NTANOVA_RECETTE_PID: String(process.pid) };
  constat(
    lancer(PILE, ['verrouiller'], autre).code !== 0,
    'Une seconde recette ne prend pas le verrou tenu par celle-ci',
  );
  console.log(pile('demarrer', 'source'));
  console.log(pile('demarrer', 'cible'));
  const marqueurAvant = JSON.parse(pile('etat', 'cible')).MARQUEUR;
  constat(
    lancer(PILE, ['vider', 'cible'], autre).code !== 0,
    'Une seconde recette ne remet pas à zéro la pile de celle-ci',
  );
  constat(
    JSON.parse(pile('etat', 'cible')).MARQUEUR === marqueurAvant,
    '… et la pile cible est restée intacte (même marqueur)',
  );
  const S = JSON.parse(pile('etat', 'source'));
  let C = JSON.parse(pile('etat', 'cible'));
  const nouvelleCible = () => {
    console.log(pile('arreter', 'cible'));
    console.log(pile('demarrer', 'cible'));
    C = JSON.parse(pile('etat', 'cible'));
  };
  for (const e of [S, C]) {
    for (const a of [e.API_URL, e.DB_URL]) {
      const u = new URL(a);
      if (u.hostname !== '127.0.0.1' || !/^56[45]/.test(u.port))
        throw new Error(`Cible refusée : ${u.host}`);
    }
  }
  // Les appels à l'API d'une pile. Une connexion gardée d'avant une remise à zéro est coupée : une seule nouvelle tentative.
  const envoyer = (url, init) => fetch(url, init).catch(() => fetch(url, init));
  const jwks = async (e) =>
    (await (await envoyer(`${e.API_URL}/auth/v1/.well-known/jwks.json`)).json()).keys
      .map((k) => k.kid)
      .join(',');
  constat(
    (await jwks(S)) !== (await jwks(C)),
    'La source et la cible ont des clés de signature différentes',
  );

  const appel = async (
    e,
    chemin,
    { methode = 'GET', jeton, corps, brut, type, cle = e.PUBLISHABLE_KEY } = {},
  ) => {
    const r = await envoyer(`${e.API_URL}${chemin}`, {
      method: methode,
      headers: {
        apikey: cle,
        Authorization: `Bearer ${jeton ?? cle}`,
        'Content-Type': type ?? 'application/json',
        Prefer: 'return=minimal',
      },
      body: brut ?? (corps === undefined ? undefined : JSON.stringify(corps)),
    });
    const octets = Buffer.from(await r.arrayBuffer());
    const lire = () => {
      try {
        return octets.length ? JSON.parse(octets.toString('utf8')) : null;
      } catch {
        return null;
      }
    };
    return { statut: r.status, json: lire(), octets };
  };
  const connexion = (e, p) =>
    appel(e, '/auth/v1/token?grant_type=password', {
      methode: 'POST',
      corps: { email: p.courriel, password: p.motDePasse },
    });
  const estAdmin = async (e, jeton) =>
    appel(e, '/rest/v1/rpc/est_admin', { methode: 'POST', jeton, corps: {} });
  // Enrôle un facteur TOTP et le confirme : la session renvoyée est en aal2.
  const enroler = async (e, session, nom) => {
    const f = await appel(e, '/auth/v1/factors', {
      methode: 'POST',
      jeton: session.access_token,
      corps: { factor_type: 'totp', friendly_name: nom },
    });
    if (f.statut !== 200)
      throw new Error(`Enrôlement ${nom} : ${f.statut} ${JSON.stringify(f.json)}`);
    const c = await appel(e, `/auth/v1/factors/${f.json.id}/challenge`, {
      methode: 'POST',
      jeton: session.access_token,
      corps: {},
    });
    const v = await appel(e, `/auth/v1/factors/${f.json.id}/verify`, {
      methode: 'POST',
      jeton: session.access_token,
      corps: { challenge_id: c.json?.id, code: await codeNeuf(f.json.totp.secret) },
    });
    if (v.statut !== 200)
      throw new Error(`Vérification ${nom} : ${v.statut} ${JSON.stringify(v.json)}`);
    return v.json;
  };
  const niveau = (jeton) =>
    JSON.parse(Buffer.from(jeton.split('.')[1], 'base64url').toString()).aal;
  const passe = (e) =>
    appel(e, '/rest/v1/rpc/issue_public_request_pass', { methode: 'POST', corps: {} });

  // 2. La source ------------------------------------------------------------------------------------------------------
  etape('Source : comptes, droits, liens Google, école publiée, photo, formulaires');
  const personnes = Object.fromEntries(
    ['ada', 'xavier', 'remi', 'gael', 'wil', 'sara', 'mona', 'yann', 'iris', 'leo'].map((k) => [
      k,
      {
        cle: k,
        prenom: k[0].toUpperCase() + k.slice(1),
        courriel: `${k}@recette.invalid`,
        motDePasse: `recette-${randomUUID()}`,
      },
    ]),
  );
  const { ada, xavier, remi, gael, wil, sara, mona, yann, iris, leo } = personnes;
  for (const p of Object.values(personnes)) {
    const r = await appel(S, '/auth/v1/admin/users', {
      methode: 'POST',
      cle: S.SECRET_KEY,
      jeton: S.SECRET_KEY,
      corps: {
        email: p.courriel,
        password: p.motDePasse,
        email_confirm: true,
        user_metadata: { given_name: p.prenom },
      },
    });
    if (r.statut !== 200) throw new Error(`Compte ${p.cle} : ${r.statut}`);
    p.id = r.json.id;
  }
  const CAMPUS = 'b0000000-0000-4000-8000-00000000e001';
  const FICHE = 'c0000000-0000-4000-8000-00000000e001';
  sql(
    'source',
    `insert into prive.admins (id) values ('${ada.id}'), ('${xavier.id}');
     select public.activer_relais(r.id, (select id from public.lots where nom = 'Tié-Tié'))
       from public.relais r where r.id in ('${remi.id}', '${gael.id}', '${wil.id}', '${sara.id}');
     update public.relais set statut = 'suspendu' where id = '${sara.id}';
     -- Des liens Google fictifs : celui de Rémi est celui que la base a noté ; celui de Gaël, non.
     insert into auth.identities (provider_id, user_id, identity_data, provider, created_at, updated_at) values
       ('google-remi-recette', '${remi.id}', '{"sub":"google-remi-recette","email":"${remi.courriel}"}', 'google', now(), now()),
       ('google-gael-autre', '${gael.id}', '{"sub":"google-gael-autre","email":"${gael.courriel}"}', 'google', now(), now());
     update public.relais set google_sub = 'google-remi-recette' where id = '${remi.id}';
     update public.relais set google_sub = 'google-gael-recette' where id = '${gael.id}';
     insert into public.institutions (id, name, kind) values ('a0000000-0000-4000-8000-00000000e001', '[Exemple] École de recette', 'privee');
     insert into public.campuses (id, institution_id, slug, division_id, publication, origin)
       select '${CAMPUS}', 'a0000000-0000-4000-8000-00000000e001', 'ecole-de-recette', id, 'prete', 'admin'
       from public.geo_divisions where level = 3 order by id limit 1;
     insert into public.field_submissions (id, relay_id, batch_id, taken_at, sign_name)
       values ('${FICHE}', '${remi.id}', (select id from public.lots where nom = 'Tié-Tié'), now(), '[Exemple] Enseigne');
     select prive.renew_public_request_secret();
     -- Le contact public se note au nom d'une administratrice (Ada), après la fiche de Rémi : le compte de la session
     -- signerait aussi une fiche insérée ensuite.
     select set_config('request.jwt.claims', '{"sub":"${ada.id}"}', false);
     select public.set_school_public_contact('${CAMPUS}', '242060000001', current_date, 'directeur', 'appel');
     select public.publish_campus('${CAMPUS}');`,
  );
  const avant = {};
  for (const p of Object.values(personnes)) {
    const r = await connexion(S, p);
    if (r.statut !== 200) throw new Error(`Connexion de ${p.cle} : ${r.statut}`);
    avant[p.cle] = { acces: r.json.access_token, rafraichir: r.json.refresh_token };
  }
  // La photo : envoyée par Rémi lui-même, comme le fait le téléphone.
  const photo = Buffer.concat([Buffer.from('RIFF\0\0\0\0WEBPVP8 '), Buffer.from(randomUUID())]);
  const CHEMIN = `${FICHE}/${randomUUID()}.webp`;
  const envoi = await appel(S, `/storage/v1/object/releves/${CHEMIN}`, {
    methode: 'POST',
    jeton: avant.remi.acces,
    brut: photo,
    type: 'image/webp',
  });
  constat(
    envoi.statut === 200,
    `Source : Rémi envoie la photo de sa fiche (HTTP ${envoi.statut}${envoi.statut === 200 ? '' : ` ${JSON.stringify(envoi.json)}`})`,
  );
  sql(
    'source',
    `insert into public.field_submission_photos (id, submission_id, role, storage_path, mime, bytes, received_at)
     values ('${randomUUID()}', '${FICHE}', 'signboard', '${CHEMIN}', 'image/webp', ${photo.length}, now())`,
  );
  const fichePublique = async (e) =>
    (await appel(e, `/rest/v1/public_campuses?id=eq.${CAMPUS}&select=id,public_phone`)).json ?? [];
  constat(
    (await fichePublique(S))[0]?.public_phone === '242060000001',
    'Source : la fiche publique montre le contact',
  );
  constat((await passe(S)).statut === 200, 'Source : les formulaires sont ouverts');
  constat(
    (await estAdmin(S, avant.xavier.acces)).json === true,
    'Source : Xavier est administrateur',
  );

  // Les mandats d'école (lot 1 SaaS) : la maintenance invite, chacun accepte par l'API avec sa propre session.
  const ECOLE = 'a0000000-0000-4000-8000-00000000e001';
  const inviter = (p, portee, role) =>
    sql(
      'source',
      `select i.token from public.invite_school_member('${ECOLE}', ${portee === 'site' ? `'${CAMPUS}'` : 'null'}, '${portee}',
         '${role}', '${p.courriel}', 'sur_place', now(), 'Secrétaire') i`,
    );
  const accepter = (e, jeton, invitation) =>
    appel(e, '/rest/v1/rpc/accept_school_invitation', {
      methode: 'POST',
      jeton,
      corps: { p_token: invitation },
    });
  const liens = {
    mona: inviter(mona, 'site', 'responsable'),
    yann: inviter(yann, 'site', 'tient_la_page'),
    iris: inviter(iris, 'etablissement', 'responsable'),
    leo: inviter(leo, 'site', 'tient_la_page'),
  };
  const mandats = {};
  for (const p of [mona, yann]) {
    mandats[p.cle] = (await accepter(S, avant[p.cle].acces, liens[p.cle])).json?.[0]?.membership_id;
  }
  constat(
    Boolean(mandats.mona && mandats.yann) &&
      sql('source', "select count(*) from public.school_memberships where status = 'actif'") ===
        '2',
    'Source : Mona et Yann acceptent leur invitation par l’API ; Iris et Léo attendent',
  );

  // Lot 2 : une proposition acceptée par la vraie relecture (Xavier, administrateur, avant l'exigence aal2), puis une
  // seconde envoyée sur la fiche qui en résulte ; aucune n'est en ligne au moment de la sauvegarde.
  const horairesAvantCorrection = sql(
    'source',
    `select shifts::text || ' ' || shifts_revision from public.campuses where id = '${CAMPUS}'`,
  );
  const propositions = [randomUUID(), randomUUID()];
  for (const [i, id] of propositions.entries()) {
    const r = await appel(S, '/rest/v1/rpc/submit_page_proposal', {
      methode: 'POST',
      jeton: avant.mona.acces,
      corps: {
        p_id: id,
        p_campus: CAMPUS,
        p_rubric: 'horaires',
        p_base: JSON.parse(
          sql(
            'source',
            `select prive.base_de_rubrique(c, 'horaires') from public.campuses c where c.id = '${CAMPUS}'`,
          ),
        ),
        p_proposed: { shifts: [i === 0 ? 'soir' : 'matin'] },
      },
    });
    if (r.statut !== 200 || r.json?.[0]?.status !== 'envoyee') {
      throw new Error(`Proposition de recette non envoyée (HTTP ${r.statut}, ${r.json?.code})`);
    }
    if (i === 0) {
      const d = await appel(S, '/rest/v1/rpc/decide_page_proposal', {
        methode: 'POST',
        jeton: avant.xavier.acces,
        corps: { p_id: id, p_row_version: 1, p_decision: 'accepter', p_message: null },
      });
      if (d.statut !== 200 || d.json?.[0]?.status !== 'acceptee') {
        throw new Error(`Acceptation de recette refusée (HTTP ${d.statut}, ${d.json?.code})`);
      }
    }
  }
  const revisionSource = sql(
    'source',
    `select shifts_revision from public.campuses where id = '${CAMPUS}'`,
  );

  // L'exigence aal2, active avant toute sauvegarde : deux facteurs chacun, puis la maintenance SQL.
  for (const p of [ada, xavier]) {
    const s1 = await enroler(S, (await connexion(S, p)).json, 'Téléphone');
    await enroler(S, s1, 'Secours');
  }
  constat(
    sql('source', "select prive.exiger_aal2_admin(true, 'exercice : deux facteurs chacun')") ===
      '{"aal2_exige": true}' &&
      sql('source', "select count(*) from auth.mfa_factors where status = 'verified'") === '4',
    'Source : exigence aal2 active, quatre facteurs vérifiés (Ada et Xavier)',
  );
  constat(
    (await estAdmin(S, avant.ada.acces)).json === false,
    'Source : la session aal1 d’Ada n’ouvre plus l’administration',
  );

  // 3. Les sauvegardes -------------------------------------------------------------------------------------------------
  etape('Sauvegardes');
  const cle = join(travail, 'cle.txt');
  const autreCle = join(travail, 'autre-cle.txt');
  execFileSync('age-keygen', ['-o', cle], { stdio: 'ignore' });
  execFileSync('age-keygen', ['-o', autreCle], { stdio: 'ignore' });
  const publique = execFileSync('age-keygen', ['-y', cle], { encoding: 'utf8' }).trim();
  const comptes = (role) => {
    const noms = sql(
      role,
      `select string_agg(format('%I.%I', schemaname, tablename), ',' order by 1, 2) from pg_tables where schemaname in ('public', 'prive')`,
    ).split(',');
    return Object.fromEntries(
      sql(role, noms.map((n) => `select '${n}', count(*) from ${n}`).join(' union all '))
        .split('\n')
        .map((l) => l.split('|'))
        .map(([n, c]) => [n, Number(c)]),
    );
  };
  const sauvegarder = (nom, envPlus) => {
    const dossier = join(travail, nom);
    mkdirSync(dossier);
    const r = lancer(join(RACINE, 'outils/sauvegarder-la-base.sh'), [dossier], {
      PG_DUMP: join(PG17, 'pg_dump'),
      SAUVEGARDE_DB_URL: S.DB_URL,
      SUPABASE_URL: S.API_URL,
      SUPABASE_SECRET_KEY: S.SECRET_KEY,
      SAUVEGARDE_CLE_PUBLIQUE: publique,
      ...envPlus,
    });
    if (r.code !== 0) throw new Error(`Sauvegarde ${nom} : ${r.erreur}`);
    console.log(`${nom} : ${r.sortie.replace(/^Sauvegarde chiffrée : \S+ /, '')}`);
    return join(
      dossier,
      readdirSync(dossier).find((f) => f.endsWith('.tar.gz.age')),
    );
  };
  const contenu = (archive, cleChoisie = cle) => {
    const r = spawnSync('sh', ['-c', `age -d -i "$1" "$2" | tar -tz`, 'sh', cleChoisie, archive], {
      encoding: 'utf8',
    });
    return r.status === 0 ? r.stdout.split('\n').filter(Boolean) : null;
  };
  const planifiee = sauvegarder('planifiee', {});
  const fichiersPlanifiee = contenu(planifiee);
  constat(
    fichiersPlanifiee?.includes('base.sql') &&
      fichiersPlanifiee.some((f) => f.startsWith('photos/')) &&
      !fichiersPlanifiee.some((f) => f.startsWith('identites')),
    'La sauvegarde planifiée, inchangée, garde base et photos, sans aucune identité',
  );
  const comptesA = comptes('source');
  const archiveA = sauvegarder('A', { SAUVEGARDE_IDENTITES: 'oui', SAUVEGARDE_HACHAGES: 'oui' });
  const fichiersA = contenu(archiveA);
  constat(
    [
      'base.sql',
      'identites/users.csv',
      'identites/identities.csv',
      'migrations.txt',
      'instantane.txt',
    ].every((f) => fichiersA?.includes(f)),
    'L’archive A porte la base, les identités, les migrations et l’heure du même instantané',
  );
  const lireDansArchive = (archive, fichier) =>
    spawnSync('sh', ['-c', `age -d -i "$1" "$2" | tar -xzO "$3"`, 'sh', cle, archive, fichier], {
      encoding: 'utf8',
    }).stdout;
  const enteteUsers = lireDansArchive(archiveA, 'identites/users.csv').split('\n')[0].split(',');
  const temporaires = [
    'confirmation_token',
    'confirmation_sent_at',
    'recovery_token',
    'recovery_sent_at',
    'email_change_token_new',
    'email_change',
    'email_change_sent_at',
    'email_change_token_current',
    'email_change_confirm_status',
    'phone_change',
    'phone_change_token',
    'phone_change_sent_at',
    'reauthentication_token',
    'reauthentication_sent_at',
    'confirmed_at',
  ];
  constat(
    enteteUsers.includes('id') && enteteUsers.every((c) => !temporaires.includes(c)),
    `Les comptes exportés portent ${enteteUsers.length} champs durables, aucun jeton ni date d’envoi temporaires`,
  );
  const ouvrir = (k) => spawnSync('age', ['-d', '-i', k, '-o', '/dev/null', archiveA]).status;
  constat(
    ouvrir(cle) === 0 && ouvrir(autreCle) !== 0,
    'La bonne clé privée ouvre l’archive, une autre non',
  );

  // 4. Après A : trois retraits, notés hors de la base ; puis B --------------------------------------------------------
  etape('Retraits après la sauvegarde A, puis B');
  sql(
    'source',
    `update public.relais set statut = 'suspendu' where id = '${wil.id}';
     delete from prive.admins where id = '${xavier.id}';
     select set_config('request.jwt.claims', '{"sub":"${ada.id}"}', false); select public.set_school_public_contact('${CAMPUS}', null, null, null, null);`,
  );
  writeFileSync(registre, `${new Date().toISOString()} relais suspendu ${wil.id}\n`);
  appendFileSync(registre, `${new Date().toISOString()} administration retirée ${xavier.id}\n`);
  appendFileSync(registre, `${new Date().toISOString()} contact public retiré ${CAMPUS}\n`);
  // Lot B des retours du 03/12 : Yann quitte lui-même l'école, Léo refuse son invitation ; tous deux par la vraie API.
  const yannPart = await appel(S, '/rest/v1/rpc/leave_school', {
    methode: 'POST',
    jeton: avant.yann.acces,
    corps: { p_institution: ECOLE },
  });
  appendFileSync(registre, `${new Date().toISOString()} mandat quitté ${mandats.yann}\n`);
  const leoRefuse = await appel(S, '/rest/v1/rpc/decline_school_invitation', {
    methode: 'POST',
    jeton: avant.leo.acces,
    corps: { p_token: liens.leo },
  });
  constat(
    yannPart.statut === 200 &&
      yannPart.json?.[0]?.memberships_closed === 1 &&
      yannPart.json?.[0]?.takeover === false &&
      leoRefuse.statut === 200 &&
      sql(
        'source',
        `select count(*) from prive.journal_mandats where action in ('mandat_quitte', 'invitation_refusee')`,
      ) === '2',
    'Source, après A : Yann quitte lui-même l’école, Léo refuse son invitation (par l’API, au journal)',
  );
  const irisAccepte = await accepter(S, avant.iris.acces, liens.iris);
  mandats.iris = irisAccepte.json?.[0]?.membership_id;
  constat(
    irisAccepte.statut === 200 &&
      Boolean(mandats.iris) &&
      sql('source', `select status from public.school_memberships where id = '${mandats.yann}'`) ===
        'retire',
    'Source, après A : le mandat de Yann est retiré (quitté) ; Iris accepte son invitation',
  );
  constat(
    (await fichePublique(S))[0]?.public_phone == null,
    'Source : le contact public est retiré',
  );
  // Un jeton de relevé réglé avant la sauvegarde (publication ciblée, ticket 311) : la restauration doit l'effacer.
  sql('source', `select prive.regler_releve_publication('jeton-d-exercice-de-restauration-311')`);
  const comptesB = comptes('source');
  const archiveB = sauvegarder('B', { SAUVEGARDE_IDENTITES: 'oui', SAUVEGARDE_HACHAGES: 'oui' });

  // 5. Les refus, avant toute écriture ---------------------------------------------------------------------------------
  etape('Refus');
  const restaurer = (archive, envPlus = {}) =>
    lancer(join(RACINE, 'outils/restaurer-la-base.sh'), [archive], {
      PSQL: join(PG17, 'psql'),
      RESTAURATION_DB_URL: C.DB_URL,
      RESTAURATION_JETON: C.MARQUEUR,
      RESTAURATION_CLE_PRIVEE: cle,
      RESTAURATION_SUPABASE_URL: C.API_URL,
      RESTAURATION_SUPABASE_SECRET_KEY: C.SECRET_KEY,
      ...envPlus,
    });
  const cibleVide = () =>
    sql(
      'cible',
      "select not exists (select 1 from auth.users) and not exists (select 1 from storage.objects) and to_regclass('reprise.restaurations') is null",
    ) === 't';
  const refusAvecRaison = (r, motif, texte) => {
    const raison = r.erreur.split('\n').pop();
    constat(r.code !== 0 && motif.test(r.erreur) && cibleVide(), `${texte} — « ${raison} »`);
  };
  refusAvecRaison(
    restaurer(archiveA, { RESTAURATION_CLE_PRIVEE: autreCle }),
    /n'ouvre pas/,
    'Refusé : une autre clé privée',
  );
  refusAvecRaison(
    restaurer(archiveA, {
      RESTAURATION_DB_URL: 'postgresql://postgres:postgres@127.0.0.1:54322/postgres',
    }),
    /développement/,
    'Refusé : la base de développement',
  );
  refusAvecRaison(
    restaurer(archiveA, {
      RESTAURATION_DB_URL:
        'postgresql://postgres.rtwghmbupzuhptqywezr@aws-0-eu-west-3.pooler.supabase.com:5432/postgres',
    }),
    /en ligne/,
    'Refusé : la base en ligne (essai et production)',
  );
  refusAvecRaison(
    restaurer(archiveA, {
      RESTAURATION_DB_URL: 'postgresql://postgres:postgres@127.0.0.1:54329/postgres',
    }),
    /développement/,
    'Refusé : le pooleur de développement',
  );
  refusAvecRaison(
    restaurer(archiveA, { RESTAURATION_DB_URL: S.DB_URL, RESTAURATION_JETON: S.MARQUEUR }),
    /pile source/,
    'Refusé : la pile source, même avec son marqueur',
  );
  refusAvecRaison(
    restaurer(archiveA, { RESTAURATION_SUPABASE_URL: S.API_URL }),
    /même cible/,
    'Refusé avant l’import : l’API des photos appartient à la pile source',
  );
  refusAvecRaison(
    restaurer(archiveA, { RESTAURATION_SUPABASE_URL: '' }),
    /donner l'API/,
    'Refusé avant l’import : archive avec photos et API manquante',
  );
  refusAvecRaison(
    restaurer(archiveA, { RESTAURATION_DB_URL: C.DB_URL.split('?')[0] + '?hostaddr=127.0.0.1' }),
    /paramètres de connexion refusés/,
    'Refusé : la chaîne de connexion peut changer d’hôte',
  );
  refusAvecRaison(
    restaurer(archiveA, { RESTAURATION_JETON: randomUUID() }),
    /marqueur/,
    'Refusé : la cible, avec un autre jeton',
  );
  refusAvecRaison(
    restaurer(planifiee),
    /identités/,
    'Refusé : une archive sans identités (sauvegarde planifiée)',
  );
  // Une archive altérée : un identifiant de compte remplacé par une adresse fictive. L'import échoue ; le diagnostic ne la
  // cite pas.
  const altere = join(travail, 'altere');
  mkdirSync(altere);
  execFileSync('sh', ['-c', `age -d -i "$1" "$2" | tar -C "$3" -xz`, 'sh', cle, archiveA, altere]);
  const users = readFileSync(join(altere, 'identites/users.csv'), 'utf8').split('\n');
  // La deuxième colonne est l'identifiant du compte (`instance_id, id, …`).
  const champs = users[1].split(',');
  champs[1] = 'pii-diagnostic@recette.invalid';
  users[1] = champs.join(',');
  writeFileSync(join(altere, 'identites/users.csv'), users.join('\n'));
  const archiveAlteree = join(travail, 'alteree.tar.gz.age');
  execFileSync('sh', [
    '-c',
    `tar -C "$1" -cz . | age -r "$2" -o "$3"`,
    'sh',
    altere,
    publique,
    archiveAlteree,
  ]);
  const rAlteree = restaurer(archiveAlteree);
  constat(
    rAlteree.code !== 0 && cibleVide() && !/recette\.invalid|pii|@/.test(rAlteree.erreur),
    `Archive altérée : import annulé, cible inchangée, diagnostic sans donnée — « ${rAlteree.erreur.split('\n').slice(-1)[0]} »`,
  );

  const mettreEnService = () =>
    lancer(join(PG17, 'psql'), [
      C.DB_URL,
      '-X',
      '-q',
      '-At',
      '-v',
      'ON_ERROR_STOP=1',
      '-f',
      join(RACINE, 'outils/restauration/remettre-en-service.sql'),
    ]);
  const importSansPhotos = restaurer(archiveA, {
    RESTAURATION_SUPABASE_SECRET_KEY: C.PUBLISHABLE_KEY,
  });
  const remiseSansPhotos = mettreEnService();
  constat(
    importSansPhotos.code !== 0 &&
      /l'import SQL a réussi/.test(importSansPhotos.erreur) &&
      remiseSansPhotos.code !== 0 &&
      /stockage/.test(remiseSansPhotos.erreur) &&
      (await passe(C)).json?.code === '55000',
    'Un échec de Storage après l’import SQL maintient la cible et les formulaires hors service',
  );
  nouvelleCible();

  // 6. A, puis B, sur deux cibles successives -----------------------------------------------------------------------------------------
  etape('Restauration de A dans la cible');
  const t0 = Date.now();
  const rA = restaurer(archiveA);
  if (rA.code !== 0) throw new Error(`Restauration A : ${rA.erreur}`);
  console.log(rA.sortie);
  const dureeA = (Date.now() - t0) / 1000;
  const pendant = {};
  for (const p of Object.values(personnes)) {
    const r = await connexion(C, p);
    pendant[p.cle] = r.json?.access_token;
    constat(
      r.statut === 200 && r.json.user.id === p.id,
      `${p.prenom} se connecte à la cible avec le même identifiant de compte`,
    );
  }
  const candidats = () =>
    sql(
      'cible',
      `select coalesce(string_agg(d.right_kind || ':' || d.account_id, ' ' order by 1), '') from reprise.droits_en_attente d join reprise.restaurations r on r.id = d.restauration_id where r.statut = 'en_cours'`,
    );
  constat(
    ['admin:' + ada.id, 'admin:' + xavier.id, 'relais_actif:' + wil.id].every((c) =>
      candidats().includes(c),
    ),
    'A : Ada, Xavier (admin) et Wil (relais) sont candidats, comme tous les droits de la copie',
  );
  constat(
    (await estAdmin(C, pendant.ada)).json === false,
    'A : aucun droit d’administration avant rapprochement',
  );
  constat(
    sql('cible', `select statut from public.relais where id = '${remi.id}'`) === 'suspendu',
    'A : Rémi, actif dans la copie, est fermé',
  );
  const vieux = await estAdmin(C, avant.ada.acces);
  constat(
    vieux.statut === 401,
    `A : l’ancien jeton d’accès d’Ada (source) est refusé par la cible (HTTP ${vieux.statut})`,
  );
  const rafraichir = await appel(C, '/auth/v1/token?grant_type=refresh_token', {
    methode: 'POST',
    corps: { refresh_token: avant.ada.rafraichir },
  });
  constat(
    rafraichir.statut >= 400,
    `A : l’ancienne session d’Ada est refusée (HTTP ${rafraichir.statut})`,
  );
  constat(
    sql('cible', `select public_phone from public.campuses where id = '${CAMPUS}'`) ===
      '242060000001' && (await fichePublique(C)).length === 0,
    'A : la copie contient le contact retiré depuis, mais la fiche est sortie de la publication : rien de visible',
  );
  const passeA = await passe(C);
  constat(
    passeA.json?.code === '55000',
    `A : les formulaires sont fermés (code ${passeA.json?.code})`,
  );
  const photoAnonyme = await appel(C, `/storage/v1/object/releves/${CHEMIN}`);
  const photoRemiFerme = await appel(C, `/storage/v1/object/releves/${CHEMIN}`, {
    jeton: pendant.remi,
  });
  constat(
    photoAnonyme.statut >= 400 && photoRemiFerme.statut >= 400,
    `A : la photo n’est lisible ni par un visiteur ni par un relais fermé (HTTP ${photoAnonyme.statut}, ${photoRemiFerme.statut})`,
  );
  constat(
    sql('cible', "select count(*) from public.school_memberships where status <> 'retire'") ===
      '0' && ['mandat:' + mona.id, 'mandat:' + yann.id].every((c) => candidats().includes(c)),
    'A : chaque mandat de la copie est retiré ; Mona et Yann, actifs dans la copie, sont candidats',
  );
  constat(
    sql(
      'cible',
      "select string_agg(distinct close_reason, ',') || ' ' || count(*) from prive.school_invitations where status = 'annulee'",
    ) === 'restauration 2',
    'A : les invitations en attente dans la copie (Iris, Léo) sont annulées',
  );
  constat(
    sql(
      'cible',
      "select count(*) from prive.page_proposals where status = 'a_reverifier' and status_reason = 'restauration'",
    ) === '2',
    'A : une proposition envoyée et une acceptée sans publication reviennent en vérification',
  );
  const horairesApres = sql(
    'cible',
    `select shifts::text || ' ' || shifts_revision from public.campuses where id = '${CAMPUS}'`,
  );
  constat(
    horairesApres.split(' ')[0] === horairesAvantCorrection.split(' ')[0] &&
      horairesApres.split(' ')[1] !== revisionSource &&
      sql(
        'cible',
        `select count(*) from prive.page_proposals where id = '${propositions[0]}' and applied_revision = '${revisionSource}'`,
      ) === '1',
    'A : la correction acceptée sans publication quitte le catalogue : les horaires d’avant elle reviennent, sous une nouvelle révision ; une nouvelle relecture les réécrira (20261206200000)',
  );
  const irisSurA = await accepter(C, pendant.iris, liens.iris);
  const monaSurA = await appel(C, '/rest/v1/rpc/my_school_memberships', {
    methode: 'POST',
    jeton: pendant.mona,
    corps: {},
  });
  constat(
    irisSurA.json?.code === 'PT410' && monaSurA.json?.length === 0,
    `A : le lien d’Iris ne vaut plus (code ${irisSurA.json?.code}) ; Mona n’a aucun mandat avant le rapprochement`,
  );
  // Le registre dit que le contact a été retiré : on le retire de nouveau, puis on republie la fiche comparée.
  sql(
    'cible',
    `select set_config('request.jwt.claims', '{"sub":"${ada.id}"}', false); select public.set_school_public_contact('${CAMPUS}', null, null, null, null); select public.publish_campus('${CAMPUS}');`,
  );
  const republieeA = await fichePublique(C);
  constat(
    republieeA.length === 1 && republieeA[0].public_phone == null,
    'A : republiée après comparaison avec le registre, la fiche ne montre pas le contact retiré',
  );

  constat(
    sql(
      'cible',
      `select shifts::text || ' ' || shifts_revision from public.public_campuses where id = '${CAMPUS}'`,
    ) === horairesApres,
    'A : republier la fiche ne ressort pas la correction encore en vérification ; elle sert ce que dit le catalogue',
  );

  etape('Restauration de B dans un projet neuf');
  const reutilisation = restaurer(archiveB);
  constat(
    reutilisation.code !== 0 &&
      /projet neuf/.test(reutilisation.erreur) &&
      candidats().includes(xavier.id) &&
      sql('cible', "select count(*) > 0 from reprise.journal where action = 'ferme'") === 't',
    'Une seconde archive est refusée dans la première cible, dont le journal et les candidats restent intacts',
  );
  const jwksA = await jwks(C);
  nouvelleCible();
  constat(jwksA !== (await jwks(C)), 'La nouvelle cible de B a ses propres clés de signature');
  const rB = restaurer(archiveB);
  if (rB.code !== 0) throw new Error(`Restauration B : \${rB.erreur}`);
  console.log(rB.sortie);
  constat(
    !candidats().includes(xavier.id) && !candidats().includes(wil.id),
    'B : Xavier et Wil, absents de B, ne sont plus candidats',
  );
  constat(
    ['mandat:' + mona.id, 'mandat:' + iris.id].every((c) => candidats().includes(c)) &&
      !candidats().includes('mandat:' + yann.id),
    'B : les mandats de Mona et d’Iris sont candidats ; celui de Yann, retiré avant B, ne l’est pas',
  );

  // 7. Le rapprochement -------------------------------------------------------------------------------------------------
  etape('Rapprochement sur preuve');
  const instantaneB = sql(
    'cible',
    `select instantane_le from reprise.restaurations where statut = 'en_cours'`,
  );
  const maintenant = new Date().toISOString();
  const rouvrir = (
    p,
    droit,
    {
      adresse = p.courriel,
      preuveLe = maintenant,
      source = 'exercice : appel au numéro déjà connu',
      mandat,
    } = {},
  ) => {
    const r = lancer(join(PG17, 'psql'), [
      C.DB_URL,
      '-X',
      '-q',
      '-v',
      'ON_ERROR_STOP=1',
      ...(mandat ? ['-v', `mandat=${mandat}`] : []),
      '-v',
      `compte=${p.id}`,
      '-v',
      `droit=${droit}`,
      '-v',
      `adresse=${adresse}`,
      '-v',
      `preuve_le=${preuveLe}`,
      '-v',
      `source=${source}`,
      '-f',
      join(RACINE, 'outils/restauration/rouvrir-un-acces.sql'),
    ]);
    return r.code === 0
      ? 'rouvert'
      : (r.erreur.split('\n').find((l) => /ERR/.test(l)) ?? 'refusé').replace(
          /^.*ERR[A-Z]*:\s*/,
          '',
        );
  };
  const refuse = (resultat, texte) =>
    constat(resultat !== 'rouvert', `Refusé : ${texte} — « ${resultat} »`);
  refuse(
    rouvrir(ada, 'admin', { adresse: 'quelquun@recette.invalid' }),
    'Ada, avec une autre adresse que la sienne',
  );
  refuse(
    rouvrir(ada, 'admin', { preuveLe: new Date(Date.parse(instantaneB) - 60_000).toISOString() }),
    'Ada, preuve antérieure à l’instantané',
  );
  refuse(
    rouvrir(ada, 'admin', { preuveLe: new Date(Date.now() + 86_400_000).toISOString() }),
    'Ada, preuve datée du futur',
  );
  refuse(rouvrir(ada, 'admin', { source: ' ' }), 'Ada, preuve sans source');
  refuse(rouvrir(sara, 'relais_actif'), 'Sara, déjà suspendue dans la copie');
  refuse(rouvrir(remi, 'admin'), 'un droit que Rémi n’avait pas');
  refuse(rouvrir(xavier, 'admin'), 'Xavier, absent de la dernière archive (B)');
  refuse(rouvrir(wil, 'relais_actif'), 'Wil, absent de la dernière archive (B)');
  refuse(rouvrir(gael, 'relais_actif'), 'Gaël, lien Google divergent');
  constat(rouvrir(ada, 'admin') === 'rouvert', 'Rouvert sur preuve : Ada (administration)');
  constat(
    rouvrir(remi, 'relais_actif') === 'rouvert',
    'Rouvert sur preuve : Rémi (relais, lien Google correspondant)',
  );
  refuse(rouvrir(ada, 'admin'), 'rouvrir deux fois le même droit');
  refuse(
    rouvrir(yann, 'mandat', { mandat: mandats.yann }),
    'le mandat de Yann, retiré avant la sauvegarde B',
  );
  refuse(rouvrir(iris, 'mandat', { mandat: mandats.mona }), 'Iris, avec le mandat de Mona');
  refuse(
    rouvrir(iris, 'mandat', { mandat: mandats.iris, adresse: mona.courriel }),
    'Iris, avec l’adresse de Mona',
  );
  refuse(rouvrir(mona, 'mandat'), 'un mandat, sans dire lequel');
  const adresseConfirmeeLe = sql(
    'cible',
    `select email_confirmed_at from auth.users where id = '${mona.id}'`,
  );
  sql('cible', `update auth.users set email_confirmed_at = null where id = '${mona.id}'`);
  constat(
    rouvrir(mona, 'mandat', { mandat: mandats.mona }).includes(
      'adresse de connexion n’est pas confirmée',
    ),
    'Refusé : mandat candidat, mais adresse de connexion non confirmée chez Auth',
  );
  sql(
    'cible',
    `update auth.users set email_confirmed_at = '${adresseConfirmeeLe}' where id = '${mona.id}'`,
  );
  constat(
    rouvrir(mona, 'mandat', { mandat: mandats.mona }) === 'rouvert',
    'Rouvert sur preuve : le mandat de Mona',
  );
  refuse(rouvrir(mona, 'mandat', { mandat: mandats.mona }), 'rouvrir deux fois le même mandat');

  etape('Après réouverture, par la vraie API de la cible');
  const jetonDeLaPremiereCible = await estAdmin(C, pendant.ada);
  constat(
    jetonDeLaPremiereCible.statut === 401,
    `Le jeton de la première cible reste refusé après la réouverture (HTTP ${jetonDeLaPremiereCible.statut})`,
  );
  const vieuxApres = await estAdmin(C, avant.ada.acces);
  constat(
    vieuxApres.statut === 401,
    `L’ancien jeton d’Ada reste refusé après la réouverture (HTTP ${vieuxApres.statut})`,
  );
  const neuf = {};
  for (const p of Object.values(personnes)) neuf[p.cle] = (await connexion(C, p)).json.access_token;
  constat(
    sql('cible', 'select admin_aal2_exige from prive.reglages_securite') === 't' &&
      sql('cible', 'select count(*) from auth.mfa_factors') === '0',
    'La copie ramène l’exigence aal2 active ; la cible ne récupère aucun facteur',
  );
  const statutAal1 = (
    await appel(C, '/rest/v1/rpc/mon_acces_admin', { methode: 'POST', jeton: neuf.ada, corps: {} })
  ).json;
  constat(
    niveau(neuf.ada) === 'aal1' &&
      (await estAdmin(C, neuf.ada)).json === false &&
      statutAal1?.administrateur === true &&
      statutAal1?.acces === false,
    `Ada rouverte, nouvelle connexion en aal1 sans facteur : refusée, son statut l’envoie au second facteur (${JSON.stringify(statutAal1)})`,
  );
  const sessionsAda = await appel(C, '/auth/v1/user', { jeton: neuf.ada });
  constat(
    (sessionsAda.json?.factors ?? []).length === 0,
    'Aucun facteur sur la cible : l’écran mène au réenrôlement',
  );
  const adaReenrolee = await enroler(C, (await connexion(C, ada)).json, 'Téléphone de la reprise');
  neuf.ada = adaReenrolee.access_token;
  constat(
    niveau(neuf.ada) === 'aal2' && (await estAdmin(C, neuf.ada)).json === true,
    'Ada réenrôle un appareil sur la cible : aal2, l’administration s’ouvre',
  );
  const lecture = await appel(C, '/rest/v1/rpc/relay_identities', {
    methode: 'POST',
    jeton: neuf.ada,
    corps: {},
  });
  constat(
    lecture.statut === 200,
    'Ada lit une fonction réservée à l’administration (adresses des relais)',
  );
  const refusX = await appel(C, '/rest/v1/rpc/relay_identities', {
    methode: 'POST',
    jeton: neuf.xavier,
    corps: {},
  });
  constat(
    refusX.statut === 403 && (await estAdmin(C, neuf.xavier)).json === false,
    `Xavier, nouvelle connexion : refusé (HTTP ${refusX.statut})`,
  );
  const lot = sql('cible', `select id from public.lots where nom = 'Tié-Tié'`);
  const fiche = (jeton) =>
    appel(C, '/rest/v1/field_submissions', {
      methode: 'POST',
      jeton,
      corps: {
        id: randomUUID(),
        batch_id: lot,
        taken_at: new Date().toISOString(),
        sign_name: '[Exemple] Enseigne',
      },
    });
  const fRemi = await fiche(neuf.remi);
  constat(fRemi.statut === 201, `Rémi envoie une fiche (HTTP ${fRemi.statut})`);
  for (const p of [sara, wil, gael]) {
    const f = await fiche(neuf[p.cle]);
    constat(f.statut === 403, `${p.prenom} reste fermé : envoi refusé (HTTP ${f.statut})`);
  }
  const mesMandats = async (p) =>
    (
      await appel(C, '/rest/v1/rpc/my_school_memberships', {
        methode: 'POST',
        jeton: neuf[p.cle],
        corps: {},
      })
    ).json;
  const permet = async (p) =>
    (
      await appel(C, '/rest/v1/rpc/school_membership_allows', {
        methode: 'POST',
        jeton: neuf[p.cle],
        corps: { p_campus: CAMPUS, p_action: 'proposer_site' },
      })
    ).json;
  const monaRouverte = await mesMandats(mona);
  constat(
    monaRouverte?.length === 1 &&
      monaRouverte[0].status === 'actif' &&
      monaRouverte[0].membership_id !== mandats.mona &&
      (await permet(mona)) === true,
    'Mona, rouverte : un mandat NEUF, actif ; elle propose sur son site',
  );
  constat(
    (await mesMandats(iris))?.length === 0 &&
      (await permet(iris)) === false &&
      (await mesMandats(yann))?.length === 0 &&
      (await permet(yann)) === false,
    'Iris (jamais prouvée) et Yann (retiré) n’ont aucun droit d’école',
  );
  const irisRejoue = await accepter(C, neuf.iris, liens.iris);
  const leoRejoue = await accepter(C, neuf.leo, liens.leo);
  constat(
    irisRejoue.json?.code === '42501' && leoRejoue.json?.code === 'PT410',
    `Les anciens liens ne rouvrent rien : Iris (déjà servi, code ${irisRejoue.json?.code}), Léo (refusée avant B, code ${leoRejoue.json?.code})`,
  );
  constat(
    sql(
      'cible',
      `select reason || ' | ' || (details ->> 'source') from prive.journal_mandats where account_id = '${mona.id}' and action = 'mandat_ouvert' order by id desc limit 1`,
    ) === 'rouvert après restauration | exercice : appel au numéro déjà connu',
    'Le journal des mandats dit la réouverture et sa preuve',
  );
  const photoAda = await appel(C, `/storage/v1/object/releves/${CHEMIN}`, { jeton: neuf.ada });
  const photoRemi = await appel(C, `/storage/v1/object/releves/${CHEMIN}`, { jeton: neuf.remi });
  const photoSara = await appel(C, `/storage/v1/object/releves/${CHEMIN}`, { jeton: neuf.sara });
  const photoVisiteur = await appel(C, `/storage/v1/object/releves/${CHEMIN}`);
  constat(
    photoAda.statut === 200 && empreinte(photoAda.octets) === empreinte(photo),
    'La photo revient identique à l’octet près (lue par l’administration)',
  );
  constat(
    photoRemi.statut === 200 && empreinte(photoRemi.octets) === empreinte(photo),
    'Rémi relit la photo de sa fiche',
  );
  constat(
    photoSara.statut >= 400 && photoVisiteur.statut >= 400,
    `Ni Sara ni un visiteur ne la lisent (HTTP ${photoSara.statut}, ${photoVisiteur.statut})`,
  );
  const comptesC = comptes('cible');
  // Écarts attendus : Ada rouverte seule à l'administration, la fiche envoyée par Rémi, le secret d'envoi effacé (formulaires
  // fermés) et la purge des messages notée dans son journal d'exécutions.
  const attendus = {
    ...comptesB,
    'prive.admins': 1,
    'public.field_submissions': comptesB['public.field_submissions'] + 1,
    'prive.public_request_secrets': 0,
    // Publication ciblée : le jeton de relevé est effacé comme les autres secrets. Les horaires rendus à l'historique
    // puis la fiche sortie du catalogue (ci-dessous) notent deux intentions : une publication, remplacée par un retrait.
    'prive.publication_releve': 0,
    'prive.publication_intentions': comptesB['prive.publication_intentions'] + 2,
    'prive.public_request_runs': comptesB['prive.public_request_runs'] + 1,
    // Mandats : celui de Mona, rouvert (neuf) ; au journal, les deux retraits de la restauration (Mona, Iris) et la
    // réouverture. L'invitation de Léo, refusée avant B (lot B), n'est plus en attente : la restauration n'a rien à annuler.
    'public.school_memberships': comptesB['public.school_memberships'] + 1,
    'prive.journal_mandats': comptesB['prive.journal_mandats'] + 3,
    'prive.journal_propositions': comptesB['prive.journal_propositions'] + 2,
    // Horaires (`20261206200000`) : l'acceptée sans publication repasse à revérifier et quitte le catalogue : un retour
    // à l'historique du site et une révision nouvelle des horaires.
    'prive.school_profile_history': comptesB['prive.school_profile_history'] + 1,
    'prive.revisions_horaires': comptesB['prive.revisions_horaires'] + 1,
  };
  const ecarts = Object.keys({ ...attendus, ...comptesC }).filter(
    (t) => attendus[t] !== comptesC[t],
  );
  constat(
    ecarts.length === 0,
    `Données métier : ${Object.keys(comptesC).length} tables de public et prive comme dans B${ecarts.length ? ` (écarts : ${ecarts.join(', ')})` : ''}`,
  );
  void comptesA;

  // 8. Le public, puis la remise en service -----------------------------------------------------------------------------
  etape('Republication et remise en service');
  constat(
    (await fichePublique(C)).length === 0,
    'B : la fiche est de nouveau hors publication après la seconde restauration',
  );
  sql('cible', `select public.publish_campus('${CAMPUS}')`);
  const republieeB = await fichePublique(C);
  constat(
    republieeB.length === 1 && republieeB[0].public_phone == null,
    'Republiée : la fiche est visible, sans le contact retiré',
  );
  const passeAvant = await passe(C);
  constat(
    passeAvant.json?.code === '55000',
    'Les formulaires restent fermés jusqu’à la remise en service',
  );
  const remise = mettreEnService();
  console.log(remise.sortie || remise.erreur);
  const passeApres = await passe(C);
  constat(
    remise.code === 0 && passeApres.statut === 200,
    `Remise en service : les formulaires rouvrent (HTTP ${passeApres.statut})`,
  );
  constat(
    sql(
      'cible',
      `select count(*) from reprise.journal where action = 'non_rouvert' and account_id = '${gael.id}'`,
    ) === '1',
    'Gaël, jamais prouvé, reste fermé pour de bon (journal « non_rouvert »)',
  );
  constat(
    sql(
      'cible',
      `select count(*) from reprise.journal where action = 'non_rouvert' and right_kind = 'mandat' and membership_id = '${mandats.iris}'`,
    ) === '1',
    'Le mandat d’Iris, jamais prouvé, reste fermé pour de bon (journal « non_rouvert »)',
  );
  refusAvecRaisonApresService(restaurer(archiveB));
  function refusAvecRaisonApresService(r) {
    constat(
      r.code !== 0 && /remise en service/.test(r.erreur),
      `Refusé : restaurer encore dans une base remise en service — « ${r.erreur.split('\n').pop()} »`,
    );
  }
  const journal = sql(
    'cible',
    `select string_agg(action || ' ' || n, ', ') from (select action, count(*) n from reprise.journal group by 1 order by 1) x`,
  );
  console.log(`\nJournal de reprise : ${journal}`);
  console.log(`Restauration A (script complet) : ${dureeA.toFixed(1)} s.`);
} finally {
  rmSync(travail, { recursive: true, force: true });
  if (verrouille) {
    const r = lancer(PILE, ['liberer']);
    console.log(r.sortie);
    constat(r.code === 0, `Nettoyage : piles et verrou${r.code === 0 ? '' : ` — ${r.erreur}`}`);
  }
}
console.log(`\n${total - echecs} constats vérifiés, ${echecs} échec(s).`);
process.exit(echecs === 0 ? 0 : 1);
