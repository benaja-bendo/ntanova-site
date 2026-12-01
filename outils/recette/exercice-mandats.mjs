#!/usr/bin/env node
// Lot 1 SaaS, deuxième étape (ticket 254) : les mandats d'école et l'invitation nominative. Par la VRAIE API, sur la pile
// ÉPHÉMÈRE `source` seulement, avec des comptes et des établissements fictifs. À la main, jamais en CI :
//
//   node outils/recette/exercice-mandats.mjs
//
// pgTAP prouve les règles dans la base (`supabase/tests/lot_1_mandats*.test.sql`). Cet exercice prouve la MIGRATION sur des
// données d'avant elle, et ce que PostgREST et Auth en font réellement :
//   1. une recette à la fois : verrou, pile `source` arrêtée à la migration d'avant ce lot ;
//   2. trois établissements fictifs d'avant (les Palmiers, un site ; les Manguiers, plusieurs sites ; le Fleuve) et des
//      comptes ouverts par Auth ; puis la migration, appliquée sur ces données ;
//   3. un visiteur et un compte ordinaire n'ont rien ; l'administration invite ; un lien transféré ne sert à personne
//      d'autre ; la bonne personne accepte, cinq fois en même temps : un seul mandat ;
//   4. ce que chaque mandat permet : son site, son établissement, rien chez une autre école, jamais les frais ; les
//      écritures de l'administration restent à l'administration ;
//   5. suspendre, rétablir, retirer : dès l'appel suivant, avec le même jeton ; un relais qui est aussi responsable garde
//      ses deux droits indépendants ; une invitation échue ou annulée ne s'accepte pas ;
//   6. le périmètre suit le site, gestes concurrents compris : une acceptation qui attend un rattachement en cours, puis un
//      rattachement qui attend une acceptation en cours ; l'écriture directe de l'administration ; l'historique d'un
//      établissement disparu reste lisible ;
//   7. le retour arrière SQL : refusé tant qu'un historique existe et n'est pas gardé, puis appliqué ; la migration se
//      rejoue ;
//   8. la pile effacée, vérifié.
import { spawn, spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
const VERSION_AVANT = '20261201220000';
const VERSION_LOT = '20261201230000';
const RETOUR = join(
  RACINE,
  `supabase/retours/${VERSION_LOT}_lot_1_mandats_et_invitations.retour.sql`,
);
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
// Une session psql tenue ouverte sur la pile : une transaction commencée ici, validée plus tard, sur ordre.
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
    valider: (avantCommit = '') => {
      enfant.stdin.write(`${avantCommit}\ncommit;\n`);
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
try {
  // 1. La pile, arrêtée à la migration d'avant ce lot -------------------------------------------------------------------
  etape('Verrou et pile éphémère');
  console.log(pile(['verrouiller']));
  verrouille = true;
  console.log(pile(['demarrer', 'source', VERSION_LOT]));
  console.log(pile(['vider', 'source', VERSION_AVANT]));
  const S = JSON.parse(pile(['etat', 'source']));
  for (const a of [S.API_URL, S.DB_URL]) {
    const u = new URL(a);
    if (u.hostname !== '127.0.0.1' || !u.port.startsWith('564'))
      throw new Error(`Cible refusée : ${u.host}`);
  }
  constat(
    version() === VERSION_AVANT &&
      sql("select to_regclass('public.school_memberships') is null") === 't',
    `La pile est à la migration d’avant ce lot (${VERSION_AVANT}), sans mandats`,
  );

  const appel = async (
    chemin,
    { methode = 'GET', jeton, corps, cle = S.PUBLISHABLE_KEY, entetes = {} } = {},
  ) => {
    const r = await fetch(`${S.API_URL}${chemin}`, {
      method: methode,
      headers: {
        apikey: cle,
        Authorization: `Bearer ${jeton ?? cle}`,
        'Content-Type': 'application/json',
        ...entetes,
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
  const rpc = (fonction, corps, jeton) =>
    appel(`/rest/v1/rpc/${fonction}`, { methode: 'POST', corps: corps ?? {}, jeton });
  const code = (r) => (r.statut >= 400 ? r.json?.code : 'ok');

  // 2. Des établissements et des comptes d'avant, puis la migration -----------------------------------------------------
  etape('Établissements et comptes d’avant, puis la migration');
  const E = {
    palmiers: 'a1000000-0000-4000-8000-00000000f001',
    manguiers: 'a1000000-0000-4000-8000-00000000f002',
    fleuve: 'a1000000-0000-4000-8000-00000000f003',
  };
  const SITE = {
    palmiers: 'b1000000-0000-4000-8000-00000000f011',
    centre: 'b1000000-0000-4000-8000-00000000f021',
    annexe: 'b1000000-0000-4000-8000-00000000f022',
    pont: 'b1000000-0000-4000-8000-00000000f023',
    fleuve: 'b1000000-0000-4000-8000-00000000f031',
  };
  sql(`
    insert into public.institutions (id, name, kind) values
      ('${E.palmiers}', '[Exemple] École des Palmiers', 'privee'),
      ('${E.manguiers}', '[Exemple] Complexe scolaire Les Manguiers', 'privee'),
      ('${E.fleuve}', '[Exemple] Groupe scolaire du Fleuve', 'privee');
    insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
    select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, v.pub
    from (values
      ('${SITE.palmiers}', '${E.palmiers}', 'recette-palmiers', null, 'publiee'),
      ('${SITE.centre}', '${E.manguiers}', 'recette-manguiers-centre', 'Centre', 'publiee'),
      ('${SITE.annexe}', '${E.manguiers}', 'recette-manguiers-annexe', 'Annexe', 'brouillon'),
      ('${SITE.pont}', '${E.manguiers}', 'recette-manguiers-pont', 'Pont', 'brouillon'),
      ('${SITE.fleuve}', '${E.fleuve}', 'recette-fleuve', null, 'publiee')
    ) v(id, inst, slug, label, pub)
    cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;`);
  const personnes = {};
  for (const cle of ['ada', 'rose', 'paul', 'lea', 'marc', 'nina', 'remi', 'zoe']) {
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
  const { ada, rose, paul, lea, marc, nina, remi, zoe } = personnes;
  sql(`
    insert into prive.admins (id) values ('${ada.id}');
    select public.activer_relais('${remi.id}', (select id from public.lots where nom = 'Tié-Tié'));`);
  const avant = sql(
    `select (select count(*) from public.campuses) || ' ' || (select count(*) from public.institutions) || ' ' ||
            (select count(*) from public.profiles) || ' ' || (select string_agg(statut, ',' order by statut) from public.relais)`,
  );
  console.log(pile(['migrer', 'source']));
  constat(version() === VERSION_LOT, `La migration ${VERSION_LOT} s’applique sur ces données`);
  constat(
    sql(
      `select (select count(*) from public.campuses) || ' ' || (select count(*) from public.institutions) || ' ' ||
              (select count(*) from public.profiles) || ' ' || (select string_agg(statut, ',' order by statut) from public.relais)`,
    ) === avant &&
      sql(
        'select (select count(*) from public.school_memberships) + (select count(*) from prive.school_invitations) + (select count(*) from prive.journal_mandats)',
      ) === '0',
    `Rien ne bouge : sites, établissements, profils et relais identiques (${avant}) ; aucun mandat`,
  );
  constat(
    sql(
      "select string_agg(tgname, ',' order by tgname) from pg_trigger where tgname in ('mandats_du_site', 'mandats_de_l_etablissement')",
    ) === 'mandats_de_l_etablissement,mandats_du_site',
    'Les sites et les établissements portent les déclencheurs du périmètre',
  );

  const connecter = async (p) => {
    const r = await appel('/auth/v1/token?grant_type=password', {
      methode: 'POST',
      corps: { email: p.courriel, password: p.motDePasse },
    });
    if (r.statut !== 200) throw new Error(`Connexion de ${p.cle} : ${r.statut}`);
    p.jeton = r.json.access_token;
  };
  for (const p of Object.values(personnes)) await connecter(p);
  const permet = async (p, site, geste = 'proposer_site') =>
    (await rpc('school_membership_allows', { p_campus: site, p_action: geste }, p.jeton)).json;
  const mesMandats = async (p) => (await rpc('my_school_memberships', {}, p.jeton)).json;
  const inviter = (p, institution, site, role, jeton = ada.jeton) =>
    rpc(
      'invite_school_member',
      {
        p_institution: institution,
        p_campus: site,
        p_scope: site ? 'site' : 'etablissement',
        p_role: role,
        p_email: p.courriel.toUpperCase(),
        p_channel: 'appel',
        p_verified_at: new Date(Date.now() - 3_600_000).toISOString(),
        p_function: 'Secrétaire',
      },
      jeton,
    );
  const accepter = (p, lien) => rpc('accept_school_invitation', { p_token: lien }, p.jeton);

  // 3. Inviter, accepter ------------------------------------------------------------------------------------------------
  etape('Inviter et accepter, par la vraie API');
  const visiteur = await rpc('my_school_memberships', {});
  const visiteurInvite = await inviter(nina, E.palmiers, SITE.palmiers, 'responsable', null);
  constat(
    code(visiteur) === '42501' && code(visiteurInvite) === '42501',
    `Un visiteur ne lit aucun mandat et n’invite personne (codes ${code(visiteur)}, ${code(visiteurInvite)})`,
  );
  constat(
    (await mesMandats(nina))?.length === 0 && (await permet(nina, SITE.palmiers)) === false,
    'Un compte ordinaire n’a aucun mandat et ne peut rien sur un site',
  );
  const ninaInvite = await inviter(rose, E.palmiers, SITE.palmiers, 'responsable', nina.jeton);
  constat(code(ninaInvite) === '42501', 'Un compte ordinaire n’invite personne');
  const liens = {};
  const invitation = async (p, institution, site, role) => {
    const r = await inviter(p, institution, site, role);
    if (r.statut !== 200)
      throw new Error(`Invitation de ${p.cle} : ${r.statut} ${JSON.stringify(r.json)}`);
    return r.json[0];
  };
  const iRose = await invitation(rose, E.palmiers, SITE.palmiers, 'responsable');
  liens.rose = iRose.token;
  constat(
    /^[0-9a-f]{64}$/.test(iRose.token) &&
      sql(
        `select email || ' ' || (token_hash = sha256(convert_to('${iRose.token}', 'UTF8')))::text from prive.school_invitations where id = '${iRose.invitation_id}'`,
      ) === `${rose.courriel} true`,
    'L’administration invite Rose : un jeton rendu une fois, son empreinte seule en base, l’adresse normalisée',
  );
  const transfere = await accepter(nina, liens.rose);
  constat(
    code(transfere) === '42501' &&
      sql(`select status from prive.school_invitations where id = '${iRose.invitation_id}'`) ===
        'en_attente',
    'Le lien de Rose, transféré à Nina, est refusé ; l’invitation attend toujours Rose',
  );
  const rafale = await Promise.all(Array.from({ length: 5 }, () => accepter(rose, liens.rose)));
  const ids = new Set(rafale.map((r) => r.json?.[0]?.membership_id));
  constat(
    rafale.every((r) => r.statut === 200) &&
      ids.size === 1 &&
      sql(`select count(*) from public.school_memberships where account_id = '${rose.id}'`) === '1',
    'Rose accepte cinq fois en même temps (double appui, réseau perdu) : un seul mandat, rendu à chaque appel',
  );
  const mandats = { rose: [...ids][0] };
  const iPaul = await invitation(paul, E.manguiers, null, 'responsable');
  const iLea = await invitation(lea, E.manguiers, SITE.centre, 'tient_la_page');
  const iMarc = await invitation(marc, E.manguiers, SITE.annexe, 'tient_la_page');
  const iRemi = await invitation(remi, E.manguiers, SITE.centre, 'responsable');
  for (const [p, i] of [
    [paul, iPaul],
    [lea, iLea],
    [marc, iMarc],
    [remi, iRemi],
  ]) {
    mandats[p.cle] = (await accepter(p, i.token)).json?.[0]?.membership_id;
  }
  constat(
    Object.values(mandats).every(Boolean) &&
      sql("select count(*) from public.school_memberships where status = 'actif'") === '5',
    'Paul (établissement), Léa, Marc et Rémi (sites des Manguiers) acceptent leur invitation',
  );

  // 4. Ce que chaque mandat permet ----------------------------------------------------------------------------------------
  etape('Ce que chaque mandat permet');
  constat(
    (await permet(rose, SITE.palmiers)) === true &&
      (await permet(rose, SITE.centre)) === false &&
      (await permet(rose, SITE.palmiers, 'proposer_commun')) === false,
    'Rose (un site, les Palmiers) : son site ; rien aux Manguiers ; pas de rubrique commune',
  );
  constat(
    (await permet(paul, SITE.centre)) === true &&
      (await permet(paul, SITE.annexe)) === true &&
      (await permet(paul, SITE.annexe, 'proposer_commun')) === true &&
      (await permet(paul, SITE.palmiers)) === false,
    'Paul (établissement, les Manguiers) : tous ses sites et les rubriques communes ; rien aux Palmiers',
  );
  constat(
    (await permet(lea, SITE.centre)) === true && (await permet(lea, SITE.annexe)) === false,
    'Léa tient la page du Centre, pas celle de l’Annexe',
  );
  const frais = await Promise.all(
    [rose, paul, lea, marc, remi].map((p) => permet(p, SITE.centre, 'engager_frais')),
  );
  constat(
    frais.every((f) => f === false),
    'Engager les frais : refusé à tous (P10, désactivé)',
  );
  const lignesRose = await appel('/rest/v1/school_memberships?select=id,account_id', {
    jeton: rose.jeton,
  });
  const ecritureRose = await appel('/rest/v1/school_memberships', {
    methode: 'POST',
    jeton: rose.jeton,
    corps: {
      account_id: rose.id,
      institution_id: E.manguiers,
      role: 'responsable',
      institution_name: 'x',
    },
  });
  constat(
    lignesRose.json?.length === 1 &&
      lignesRose.json[0].account_id === rose.id &&
      code(ecritureRose) === '42501',
    `Par la table, Rose ne lit que son mandat et ne s’en écrit pas (code ${code(ecritureRose)})`,
  );
  const rattachePaul = await rpc(
    'attach_campus_to_institution',
    { p_campus: SITE.annexe, p_institution: E.fleuve },
    paul.jeton,
  );
  const patchPaul = await appel(`/rest/v1/campuses?id=eq.${SITE.centre}`, {
    methode: 'PATCH',
    jeton: paul.jeton,
    corps: { label: 'Réécrit par Paul' },
  });
  constat(
    code(rattachePaul) === '42501' &&
      sql(`select label from public.campuses where id = '${SITE.centre}'`) === 'Centre',
    `Un responsable d’établissement ne rattache pas un site et n’écrit pas sa fiche (codes ${code(rattachePaul)}, ${patchPaul.statut})`,
  );

  // 5. Suspendre, rétablir, retirer : dès l'appel suivant ------------------------------------------------------------------
  etape('Suspendre, rétablir, retirer, session ouverte');
  const jetonLea = lea.jeton;
  constat((await permet(lea, SITE.centre)) === true, 'Léa, session ouverte : elle propose');
  await rpc(
    'suspend_school_membership',
    { p_membership: mandats.lea, p_reason: 'à revérifier avec la direction' },
    ada.jeton,
  );
  constat(
    lea.jeton === jetonLea &&
      (await permet(lea, SITE.centre)) === false &&
      (await mesMandats(lea))?.[0]?.status === 'suspendu',
    'Suspendue, Léa ne peut plus rien dès l’appel suivant, avec le même jeton',
  );
  await rpc(
    'reinstate_school_membership',
    { p_membership: mandats.lea, p_reason: 'la direction confirme' },
    ada.jeton,
  );
  constat((await permet(lea, SITE.centre)) === true, 'Rétablie, elle propose de nouveau');
  const retraitParRose = await rpc(
    'revoke_school_membership',
    { p_membership: mandats.lea, p_reason: 'je la retire' },
    rose.jeton,
  );
  await rpc(
    'revoke_school_membership',
    { p_membership: mandats.lea, p_reason: 'départ de l’école' },
    ada.jeton,
  );
  constat(
    code(retraitParRose) === '42501' &&
      (await permet(lea, SITE.centre)) === false &&
      (await mesMandats(lea))?.length === 0 &&
      (await permet(paul, SITE.centre)) === true &&
      (await permet(remi, SITE.centre)) === true,
    'Retirée par l’administration (Rose ne le peut pas), Léa n’a plus rien ; les autres mandats du Centre demeurent',
  );
  const estRelais = async (p) => (await rpc('est_relais_actif', {}, p.jeton)).json;
  sql(`update public.relais set statut = 'suspendu' where id = '${remi.id}'`);
  constat(
    (await estRelais(remi)) === false && (await permet(remi, SITE.centre)) === true,
    'Rémi, relais suspendu, garde son mandat de responsable',
  );
  sql(`update public.relais set statut = 'actif' where id = '${remi.id}'`);
  await rpc(
    'revoke_school_membership',
    { p_membership: mandats.remi, p_reason: 'fin de mission' },
    ada.jeton,
  );
  constat(
    (await estRelais(remi)) === true && (await permet(remi, SITE.centre)) === false,
    'Son mandat retiré, Rémi reste relais actif : deux droits indépendants',
  );
  const echu = (randomUUID() + randomUUID()).replaceAll('-', '');
  sql(`insert into prive.school_invitations (token_hash, email, institution_id, campus_id, role, institution_name, campus_name,
         verified_channel, verified_at, verified_function, created_at, expires_at)
       values (sha256(convert_to('${echu}', 'UTF8')), '${nina.courriel}', '${E.fleuve}', '${SITE.fleuve}', 'tient_la_page', '', '',
         'appel', now() - interval '9 days', 'Secrétaire', now() - interval '9 days', now() - interval '2 days')`);
  const iAnnulee = await invitation(nina, E.fleuve, SITE.fleuve, 'responsable');
  await rpc(
    'cancel_school_invitation',
    { p_invitation: iAnnulee.invitation_id, p_reason: 'désignée par erreur' },
    ada.jeton,
  );
  const rEchu = await accepter(nina, echu);
  const rAnnulee = await accepter(nina, iAnnulee.token);
  constat(
    code(rEchu) === 'PT410' && code(rAnnulee) === 'PT410' && (await mesMandats(nina))?.length === 0,
    'Une invitation échue ou annulée ne s’accepte pas ; Nina n’a toujours aucun mandat',
  );

  // 6. Le périmètre suit le site, gestes concurrents compris -----------------------------------------------------------------
  etape('Le périmètre suit le site, gestes concurrents compris');
  // a. Nina accepte pendant qu'on rattache l'Annexe au Fleuve : elle attend, puis voit l'invitation tombée.
  const iNina = await invitation(nina, E.manguiers, SITE.annexe, 'tient_la_page');
  const rattachement = sessionTenue(
    `select public.attach_campus_to_institution('${SITE.annexe}', '${E.fleuve}') is not null;`,
    'rattachement',
  );
  await attendre(rattachement.tenue, 'le rattachement tenu ouvert');
  let acceptationFinie = false;
  const acceptation = accepter(nina, iNina.token).then((r) => {
    acceptationFinie = true;
    return r;
  });
  await attendre(() => enAttenteDeVerrou('accept_school_invitation'), 'l’acceptation en attente');
  constat(
    !acceptationFinie,
    'Nina accepte pendant un rattachement en cours : son appel attend le verrou du site',
  );
  const finRattachement = await rattachement.valider();
  const rNina = await acceptation;
  constat(
    finRattachement.code === 0 &&
      code(rNina) === 'PT410' &&
      (await mesMandats(nina))?.length === 0 &&
      sql(
        `select close_reason from prive.school_invitations where id = '${iNina.invitation_id}'`,
      ) === 'site_rattache_ailleurs',
    `Le rattachement validé, son acceptation voit l’invitation tombée avec lui (code ${code(rNina)})`,
  );
  constat(
    sql(`select status from public.school_memberships where id = '${mandats.marc}'`) === 'retire' &&
      (await permet(marc, SITE.annexe)) === false &&
      (await permet(paul, SITE.annexe)) === false &&
      (await permet(paul, SITE.centre)) === true,
    'Le mandat de Marc sur l’Annexe tombe ; Paul ne la couvre plus et garde le Centre',
  );

  // b. Zoé accepte (transaction ouverte) quand l'administration rattache le seul site des Palmiers : le rattachement attend,
  //    puis retire le mandat qu'elle vient d'ouvrir ; les Palmiers disparaissent, leur historique reste lisible.
  const iZoe = await invitation(zoe, E.palmiers, SITE.palmiers, 'tient_la_page');
  const acceptationTenue = sessionTenue(
    `set local role authenticated;
     select set_config('request.jwt.claims', '{"sub":"${zoe.id}","role":"authenticated"}', true) is not null;
     select membership_id from public.accept_school_invitation('${iZoe.token}');`,
    'acceptation',
  );
  await attendre(acceptationTenue.tenue, 'l’acceptation tenue ouverte');
  let rattachementFini = false;
  const rattachementApi = rpc(
    'attach_campus_to_institution',
    { p_campus: SITE.palmiers, p_institution: E.fleuve },
    ada.jeton,
  ).then((r) => {
    rattachementFini = true;
    return r;
  });
  await attendre(
    () => enAttenteDeVerrou('attach_campus_to_institution'),
    'le rattachement en attente',
  );
  constat(
    !rattachementFini,
    'L’administration rattache les Palmiers pendant que Zoé accepte : le rattachement attend',
  );
  const finAcceptation = await acceptationTenue.valider();
  const mandatZoe = finAcceptation.sortie.split('\n').find((l) => /^[0-9a-f-]{36}$/.test(l));
  const rPalmiers = await rattachementApi;
  constat(
    finAcceptation.code === 0 &&
      Boolean(mandatZoe) &&
      rPalmiers.statut === 200 &&
      rPalmiers.json?.deleted_institution === E.palmiers,
    'L’acceptation passe, puis le rattachement : les Palmiers, sans site, disparaissent',
  );
  constat(
    sql(
      `select string_agg(m.status || ':' || j.reason, ',' order by m.granted_at) from public.school_memberships m
       join prive.journal_mandats j on j.membership_id = m.id and j.action = 'mandat_retire'
       where m.id in ('${mandatZoe}', '${mandats.rose}')`,
    ) === 'retire:site_rattache_ailleurs,retire:site_rattache_ailleurs' &&
      (await permet(zoe, SITE.palmiers)) === false &&
      (await permet(rose, SITE.palmiers)) === false,
    'Le mandat que Zoé vient d’ouvrir et celui de Rose tombent dans la transaction du rattachement',
  );
  const historique = await rpc(
    'school_membership_history',
    { p_institution: E.palmiers, p_campus: null },
    ada.jeton,
  );
  constat(
    sql(`select count(*) from public.institutions where id = '${E.palmiers}'`) === '0' &&
      historique.json?.length >= 6 &&
      historique.json.every((h) => h.institution_name === '[Exemple] École des Palmiers'),
    `L’historique des Palmiers, disparus, reste lisible à leur nom (${historique.json?.length} décisions)`,
  );

  // c. L'écriture directe de l'administration sur la table des sites suit la même règle.
  const iPont = await invitation(nina, E.manguiers, SITE.pont, 'tient_la_page');
  const mandatPont = (await accepter(nina, iPont.token)).json?.[0]?.membership_id;
  const patch = await appel(`/rest/v1/campuses?id=eq.${SITE.pont}`, {
    methode: 'PATCH',
    jeton: ada.jeton,
    corps: { institution_id: E.fleuve },
  });
  constat(
    patch.statut === 204 &&
      sql(`select status from public.school_memberships where id = '${mandatPont}'`) === 'retire' &&
      (await mesMandats(nina))?.length === 0,
    `L’administration change l’établissement du Pont par la table (HTTP ${patch.statut}) : le mandat de Nina tombe`,
  );
  constat(
    sql(
      `select count(*) from public.school_memberships m where m.status <> 'retire' and m.campus_id is not null
         and not exists (select 1 from public.campuses c where c.id = m.campus_id and c.institution_id = m.institution_id)`,
    ) === '0',
    'Aucun mandat ouvert ne désigne un site d’un autre établissement',
  );

  // d. Un renouvellement doit attendre le site avant de toucher l'invitation échue.
  sql(`insert into prive.school_invitations (token_hash, email, institution_id, campus_id, role, institution_name, campus_name,
         verified_channel, verified_at, verified_function, created_at, expires_at)
       values (sha256(convert_to('ancienne invitation du Pont', 'UTF8')), '${nina.courriel}', '${E.fleuve}', '${SITE.pont}',
         'tient_la_page', '', '', 'appel', now() - interval '9 days', 'Secrétaire',
         now() - interval '9 days', now() - interval '2 days')`);
  const avantRattachement = sessionTenue(
    `select id from public.campuses where id = '${SITE.pont}' for update;`,
    'avant-rattachement',
  );
  await attendre(avantRattachement.tenue, 'le site verrouillé avant son rattachement');
  const renouvellement = inviter(nina, E.fleuve, SITE.pont, 'tient_la_page');
  await attendre(
    () => enAttenteDeVerrou('invite_school_member'),
    'le renouvellement en attente du site',
  );
  const finDuDeplacement = await avantRattachement.valider(
    `select public.attach_campus_to_institution('${SITE.pont}', '${E.manguiers}') is not null;`,
  );
  const refusRenouvellement = await renouvellement;
  constat(
    finDuDeplacement.code === 0 &&
      code(refusRenouvellement) === '22023' &&
      sql(`select close_reason from prive.school_invitations
           where token_hash = sha256(convert_to('ancienne invitation du Pont', 'UTF8'))`) ===
        'site_rattache_ailleurs',
    `Le renouvellement attend le site sans bloquer le rattachement (rattachement ${finDuDeplacement.code}, API ${code(refusRenouvellement)})`,
  );

  // 7. Le retour arrière SQL, puis la migration rejouée -------------------------------------------------------------------
  etape('Retour arrière');
  let refus = '';
  try {
    pile(['psql', 'source'], readFileSync(RETOUR, 'utf8'));
  } catch (e) {
    refus = e instanceof Error ? e.message : String(e);
  }
  constat(
    /garder hors de la base/.test(refus) &&
      sql("select to_regclass('public.school_memberships') is not null") === 't',
    'Refusé tant que l’historique n’est pas gardé hors de la base et dit',
  );
  const journal = sql('select count(*) from prive.journal_mandats');
  pile(
    ['psql', 'source'],
    `set ntanova.retour_mandats_avec_historique = 'oui';\n${readFileSync(RETOUR, 'utf8')}`,
  );
  constat(
    sql(
      "select to_regclass('public.school_memberships') is null and to_regclass('prive.journal_mandats') is null and to_regprocedure('public.accept_school_invitation(text)') is null",
    ) === 't' &&
      sql(
        "select count(*) from pg_trigger where tgname in ('mandats_du_site', 'mandats_de_l_etablissement')",
      ) === '0' &&
      /Étape C/.test(
        sql("select prosrc from pg_proc where oid = 'public.peut_gerer_site(uuid)'::regprocedure"),
      ),
    `Appliqué (journal de ${journal} décisions gardé à part) : mandats, invitations, journal et déclencheurs partis ; la gestion des sites d’avant revient`,
  );
  constat(
    sql(`select count(*) from public.campuses where id::text like 'b1000000-%'`) === '5' &&
      sql(`select count(*) from public.institutions where id::text like 'a1000000-%'`) === '2',
    'Les sites et les établissements restent tels que les gestes les ont laissés',
  );
  sql(`delete from supabase_migrations.schema_migrations where version = '${VERSION_LOT}'`);
  console.log(pile(['migrer', 'source']));
  constat(
    version() === VERSION_LOT && sql('select count(*) from public.school_memberships') === '0',
    'La migration se rejoue sur ces données',
  );
} finally {
  if (verrouille) {
    etape('Nettoyage');
    try {
      console.log(pile(['liberer']));
    } catch (e) {
      echecs += 1;
      console.error(e instanceof Error ? e.message : e);
    }
  }
  console.log(`\n${total - echecs} constats vérifiés, ${echecs} échec(s).`);
}
process.exit(echecs === 0 ? 0 : 1);
