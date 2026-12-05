#!/usr/bin/env node
// Lot C (retours de production du 03/12/2026) : « Utilisateurs » de l'administration par la VRAIE API (PostgREST et
// Supabase Auth, vrais jetons, vrai second facteur TOTP), sur la pile ÉPHÉMÈRE `source` seulement, avec des comptes
// fictifs. À la main, jamais en CI :
//
//   node outils/recette/exercice-utilisateurs.mjs
//
//   1. une pile arrêtée à la migration d'avant ce lot (20261204100000) ; Bruno inscrit relais d'office AVANT que la
//      candidature soit exigée, puis l'exigence, puis Claire qui demande à devenir relais ; les lectures n'existent pas
//      encore (le défaut que ce lot corrige : aucune manière de retrouver une personne) ;
//   2. la migration du lot sur ces données : Claire a la date de sa candidature, Bruno reste « origine à vérifier » ;
//   3. les autres comptes : Ada et Basile administrateurs, Odile compte simple, Rémi relais actif mandaté par deux écoles,
//      deux homonymes ;
//   4. les refus, par statut HTTP : sans compte, Odile, Rémi, et Ada en aal1 alors que l'exigence globale est éteinte ;
//   5. Ada confirme un vrai facteur TOTP : aal2, la liste répond ; une ligne par profil, Rémi une fois, homonymes,
//      recherche vide, filtres ; le compteur « Candidatures » (vue d'ensemble) égal aux lignes de son filtre, Bruno et
//      Claire ensemble (PR 285) ; la recherche part dans le corps du POST, jamais dans l'adresse ;
//   6. la fiche ; l'effet exact d'une activation (rien d'autre ne change) ;
//   7. la pile effacée, vérifié.
import { spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { codeNeuf } from './totp.mjs';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
const VERSION_AVANT = '20261204100000';
const VERSION_LOT = '20261205100000';
const env = {
  ...process.env,
  NTANOVA_RECETTE_JETON: randomUUID(),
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
  const r = spawnSync(PILE, args, { encoding: 'utf8', env });
  if (r.status !== 0)
    throw new Error(`pile-ephemere ${args.join(' ')} : ${(r.stderr ?? '').trim()}`);
  return (r.stdout ?? '').trim();
};
const sql = (requete) => pile('psql', 'source', '-Atc', requete);

let verrouille = false;
try {
  // 1. La pile, arrêtée avant ce lot ------------------------------------------------------------------------------------
  etape('Verrou et pile éphémère, à la migration d’avant ce lot');
  console.log(pile('verrouiller'));
  verrouille = true;
  console.log(pile('demarrer', 'source', VERSION_LOT));
  console.log(pile('vider', 'source', VERSION_AVANT));
  const S = JSON.parse(pile('etat', 'source'));
  for (const a of [S.API_URL, S.DB_URL]) {
    const u = new URL(a);
    if (u.hostname !== '127.0.0.1' || !u.port.startsWith('564'))
      throw new Error(`Cible refusée : ${u.host}`);
  }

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
  // Comme l'adaptateur : un POST JSON, la recherche dans le corps.
  const liste = (jeton, { q = null, filtre = null, limite = 30, decalage = 0 } = {}) =>
    appel('/rest/v1/rpc/admin_accounts', {
      methode: 'POST',
      jeton,
      corps: { p_query: q, p_filter: filtre, p_limit: limite, p_offset: decalage },
    });
  const fiche = (jeton, id) =>
    appel('/rest/v1/rpc/admin_account', { methode: 'POST', jeton, corps: { p_account: id } });

  const personnes = {};
  const creer = async (cle, nom) => {
    const p = { cle, courriel: `${cle}@recette.invalid`, motDePasse: `recette-${randomUUID()}` };
    const r = await appel('/auth/v1/admin/users', {
      methode: 'POST',
      cle: S.SECRET_KEY,
      jeton: S.SECRET_KEY,
      corps: {
        email: p.courriel,
        password: p.motDePasse,
        email_confirm: true,
        user_metadata: { full_name: nom },
      },
    });
    if (r.statut !== 200) throw new Error(`Compte ${cle} : ${r.statut}`);
    p.id = r.json.id;
    personnes[cle] = p;
    return p;
  };
  const connecter = async (p) => {
    const r = await appel('/auth/v1/token?grant_type=password', {
      methode: 'POST',
      corps: { email: p.courriel, password: p.motDePasse },
    });
    if (r.statut !== 200) throw new Error(`Connexion de ${p.cle} : ${r.statut}`);
    return r.json;
  };

  // Avant l'exigence : la première connexion inscrit encore le relais en attente.
  const bruno = await creer('bruno', 'Bruno Exemple');
  sql("select prive.exiger_candidature_relais(true, 'Recette du lot C')");
  const claire = await creer('claire', 'Claire Exemple');
  const sClaire = await connecter(claire);
  const candidature = await appel('/rest/v1/rpc/apply_as_relay', {
    methode: 'POST',
    jeton: sClaire.access_token,
    corps: {},
  });
  constat(
    candidature.statut === 200 && candidature.json === 'en_attente',
    'Claire, compte neuf, demande à devenir relais (avant ce lot)',
  );
  const avant = await liste(sClaire.access_token);
  constat(
    avant.statut === 404 && avant.json?.code === 'PGRST202',
    'Avant ce lot : aucune lecture des comptes n’existe (`admin_accounts` introuvable)',
  );
  constat(
    sql(
      "select count(*) from information_schema.columns where table_name = 'relais' and column_name = 'applied_at'",
    ) === '0',
    'Avant ce lot : rien ne distingue la candidature de Claire de l’inscription d’office de Bruno',
  );

  // 2. La migration sur ces données ----------------------------------------------------------------------------------
  etape('La migration du lot, sur les données d’avant elle');
  console.log(pile('migrer', 'source'));
  const origines = sql(
    `select string_agg(case id when '${bruno.id}' then 'bruno' else 'claire' end || '=' || (applied_at is not null)::text, ',' order by id = '${bruno.id}')
     from public.relais where id in ('${bruno.id}', '${claire.id}')`,
  );
  constat(
    origines === 'claire=true,bruno=false',
    'Rattrapage : la candidature de Claire est datée, l’inscription de Bruno reste à vérifier',
  );

  // 3. Les autres comptes ----------------------------------------------------------------------------------------------
  etape('Comptes fictifs');
  const ada = await creer('ada', 'Ada Exemple');
  const basile = await creer('basile', 'Basile Exemple');
  const odile = await creer('odile', 'Odile Exemple');
  const remi = await creer('remi', 'Rémi Exemple');
  await creer('jean.mabiala', 'Jean Mabiala');
  await creer('j.mabiala', 'Jean Mabiala');
  sql(`insert into prive.admins (id) values ('${ada.id}'), ('${basile.id}')`);
  const sRemi0 = await connecter(remi);
  await appel('/rest/v1/rpc/apply_as_relay', {
    methode: 'POST',
    jeton: sRemi0.access_token,
    corps: {},
  });
  sql(`
    select public.activer_relais('${remi.id}', null);
    insert into public.institutions (id, name, kind) values
      ('a9000000-0000-4000-8000-0000000000c1', '[Exemple] Complexe scolaire Les Manguiers', 'privee'),
      ('a9000000-0000-4000-8000-0000000000c2', '[Exemple] Groupe scolaire du Fleuve', 'privee');
    insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
    select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, 'publiee'
    from (values
      ('b9000000-0000-4000-8000-0000000000c1', 'a9000000-0000-4000-8000-0000000000c1', 'recette-lot-c-centre', 'Centre'),
      ('b9000000-0000-4000-8000-0000000000c2', 'a9000000-0000-4000-8000-0000000000c2', 'recette-lot-c-fleuve', null)
    ) v(id, inst, slug, label)
    cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;
    insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name) values
      ('${remi.id}', 'a9000000-0000-4000-8000-0000000000c1', 'b9000000-0000-4000-8000-0000000000c1', 'responsable',
       '[Exemple] Complexe scolaire Les Manguiers', 'Centre'),
      ('${remi.id}', 'a9000000-0000-4000-8000-0000000000c2', null, 'responsable', '[Exemple] Groupe scolaire du Fleuve', null);`);
  constat(
    sql('select admin_aal2_exige from prive.reglages_securite') === 'f',
    'L’exigence globale de aal2 est éteinte (comme en production aujourd’hui)',
  );

  // 4. Les refus -------------------------------------------------------------------------------------------------------
  etape('Refus');
  const anonyme = await liste(undefined);
  constat(
    anonyme.statut === 401 || anonyme.statut === 403,
    `Sans compte : refusé (${anonyme.statut})`,
  );
  const sOdile = await connecter(odile);
  const rOdile = await liste(sOdile.access_token, { q: 'mabiala' });
  constat(
    rOdile.statut === 403 && rOdile.json?.code === '42501',
    'Odile, compte simple : 403, réservé à l’administration',
  );
  const sRemi = await connecter(remi);
  const rRemi = await fiche(sRemi.access_token, ada.id);
  constat(
    rRemi.statut === 403 && rRemi.json?.code === '42501',
    'Rémi, relais actif et mandaté : 403 sur une fiche',
  );
  const sAda1 = await connecter(ada);
  const estAdmin = await appel('/rest/v1/rpc/est_admin', {
    methode: 'POST',
    jeton: sAda1.access_token,
    corps: {},
  });
  constat(estAdmin.json === true, 'Ada en aal1 : administratrice pour l’administration ordinaire…');
  const rAda1 = await liste(sAda1.access_token);
  constat(
    rAda1.statut === 403 && rAda1.json?.code === 'PT403',
    '… mais la liste des comptes lui est refusée : 403, second facteur exigé par la fonction elle-même',
  );
  const sBasile = await connecter(basile);
  const rBasile = await fiche(sBasile.access_token, claire.id);
  constat(
    rBasile.statut === 403 && rBasile.json?.code === 'PT403',
    'Basile en aal1 : fiche refusée',
  );

  // 5. Ada en aal2, avec un vrai facteur -------------------------------------------------------------------------------
  etape('Ada confirme un facteur TOTP : la liste');
  const enrole = await appel('/auth/v1/factors', {
    methode: 'POST',
    jeton: sAda1.access_token,
    corps: { factor_type: 'totp', friendly_name: 'Téléphone de recette' },
  });
  if (enrole.statut !== 200) throw new Error(`Facteur : ${enrole.statut}`);
  const defi = await appel(`/auth/v1/factors/${enrole.json.id}/challenge`, {
    methode: 'POST',
    jeton: sAda1.access_token,
    corps: {},
  });
  const verifie = await appel(`/auth/v1/factors/${enrole.json.id}/verify`, {
    methode: 'POST',
    jeton: sAda1.access_token,
    corps: { challenge_id: defi.json?.id, code: await codeNeuf(enrole.json.totp.secret) },
  });
  if (verifie.statut !== 200) throw new Error(`Vérification : ${verifie.statut}`);
  const jeton = verifie.json.access_token;

  const tous = await liste(jeton, { limite: 100 });
  const lignes = tous.json?.rows ?? [];
  constat(tous.statut === 200, 'Ada en aal2 : 200');
  constat(
    lignes.length === 8 && tous.json?.total === 8,
    `Une ligne par profil, profils sans accès compris (${lignes.length})`,
  );
  const lRemi = lignes.filter((l) => l.account_id === remi.id);
  constat(
    lRemi.length === 1 && lRemi[0].schools === 2 && lRemi[0].relay_status === 'actif',
    'Rémi, relais et mandaté par deux écoles : une seule ligne, 2 écoles, relais actif',
  );
  const lBruno = lignes.find((l) => l.account_id === bruno.id);
  const lClaire = lignes.find((l) => l.account_id === claire.id);
  constat(
    lBruno?.relay_applied === false && lClaire?.relay_applied === true,
    'Bruno : origine à vérifier ; Claire : candidature',
  );
  const homonymes = await liste(jeton, { q: '  MABIALA ' });
  constat(
    (homonymes.json?.rows ?? [])
      .map((l) => l.email)
      .sort()
      .join(',') === 'j.mabiala@recette.invalid,jean.mabiala@recette.invalid',
    'Deux homonymes, distingués par leur adresse',
  );
  const parAdresse = await liste(jeton, { q: 'claire@' });
  constat(
    parAdresse.json?.rows?.length === 1 && parAdresse.json.rows[0].account_id === claire.id,
    'Par une partie d’adresse',
  );
  const vide = await liste(jeton, { q: 'personne de ce nom' });
  constat(
    vide.statut === 200 && vide.json?.total === 0,
    'Recherche sans résultat : 0, sans erreur',
  );
  const filtres = {};
  for (const f of ['sans_acces', 'candidatures', 'relais_actifs', 'avec_ecole', 'administration']) {
    const r = await liste(jeton, { filtre: f, limite: 100 });
    filtres[f] = (r.json?.rows ?? [])
      .map((l) => l.email.split('@')[0])
      .sort()
      .join(',');
  }
  constat(
    filtres.sans_acces === 'j.mabiala,jean.mabiala,odile' &&
      filtres.candidatures === 'bruno,claire' &&
      filtres.relais_actifs === 'remi' &&
      filtres.avec_ecole === 'remi' &&
      filtres.administration === 'ada,basile',
    `Filtres : ${JSON.stringify(filtres)}`,
  );
  // PR 285 (05/12) : le compteur « Candidatures » de l'administration (`admin_overview`, relais en attente) vaut les
  // lignes du filtre qu'il ouvre, l'ancien compte d'origine à vérifier (Bruno) et la candidate datée (Claire) ensemble.
  const vueEnsemble = await appel('/rest/v1/rpc/admin_overview', {
    methode: 'POST',
    jeton,
    corps: { p_days: 14 },
  });
  const enAttente = vueEnsemble.json?.relays?.pending;
  const candidatures = await liste(jeton, { filtre: 'candidatures', limite: 100 });
  constat(
    vueEnsemble.statut === 200 &&
      enAttente === 2 &&
      candidatures.json?.total === enAttente &&
      candidatures.json?.rows?.length === enAttente &&
      tous.json?.counts?.candidatures === enAttente,
    `Compteur « Candidatures » = lignes de sa liste : vue d’ensemble ${enAttente}, filtre ${candidatures.json?.total}, lignes ${candidatures.json?.rows?.length}`,
  );
  const inconnu = await liste(jeton, { filtre: 'tout' });
  constat(inconnu.statut === 400 && inconnu.json?.code === '22023', 'Un filtre inconnu : 400');
  const p1 = await liste(jeton, { limite: 3 });
  const p2 = await liste(jeton, { limite: 3, decalage: 3 });
  const ids1 = new Set(p1.json?.rows.map((l) => l.account_id));
  constat(
    p1.json?.rows.length === 3 &&
      p2.json?.rows.length === 3 &&
      !p2.json.rows.some((l) => ids1.has(l.account_id)),
    'Pages côté base, sans chevauchement',
  );

  // 6. La fiche et l'activation ---------------------------------------------------------------------------------------
  etape('Fiche et activation');
  const fRemi = await fiche(jeton, remi.id);
  constat(
    fRemi.statut === 200 &&
      fRemi.json?.memberships?.length === 2 &&
      fRemi.json.memberships.every((m) => m.open_campus_id),
    'Fiche de Rémi : deux accès d’école, chacun avec le site à ouvrir',
  );
  const fBruno = await fiche(jeton, bruno.id);
  constat(
    fBruno.json?.relay?.applied_at === null && !!fBruno.json?.relay?.created_at,
    'Fiche de Bruno : inscrit à une date, sans geste volontaire daté',
  );
  const absent = await fiche(jeton, randomUUID());
  constat(absent.statut === 404 && absent.json?.code === 'PT404', 'Un compte inconnu : 404');

  const fAvant = (await fiche(jeton, claire.id)).json;
  const active = await appel('/rest/v1/rpc/activer_relais', {
    methode: 'POST',
    jeton,
    corps: { relais: claire.id, lot: null },
  });
  constat(
    active.statut === 200 || active.statut === 204,
    `Activer Claire comme relais (${active.statut})`,
  );
  const fApres = (await fiche(jeton, claire.id)).json;
  constat(
    fApres?.relay?.status === 'actif' &&
      !!fApres.relay.activated_at &&
      fApres.relay.applied_at === fAvant?.relay?.applied_at &&
      fApres.relay.lot_id === null &&
      fApres.is_admin === false &&
      fApres.memberships.length === 0 &&
      fApres.email === fAvant?.email,
    'L’effet exact : relais actif et date d’activation ; candidature, lot, administration, écoles et adresse inchangés',
  );
} catch (e) {
  echecs += 1;
  console.error(`\nArrêt : ${e instanceof Error ? e.stack : e}`);
} finally {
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
