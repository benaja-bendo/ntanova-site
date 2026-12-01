#!/usr/bin/env node
// Lot 2 SaaS, première PR (ticket 258) : proposer une correction de la page d'un site (les horaires). Par la VRAIE API, sur
// la pile ÉPHÉMÈRE `source` seulement, avec des comptes et des établissements fictifs. À la main, jamais en CI :
//
//   node outils/recette/exercice-propositions.mjs
//
// pgTAP prouve les règles dans la base (`supabase/tests/lot_2_propositions*.test.sql`). Cet exercice prouve la MIGRATION sur
// des données d'avant elle, et ce que PostgREST et Auth en font réellement :
//   1. une recette à la fois : verrou, pile `source` arrêtée à la migration d'avant ce lot ;
//   2. des sites d'avant, avec horaires et langues sous une seule provenance ; la migration la reprend rubrique par
//      rubrique sans toucher à la date de mise à jour des sites ;
//   3. l'administration invite, chacun accepte ; `set_campus_profile` par l'API ne redate que la rubrique qui change ;
//   4. qui peut lire sa page et proposer : un visiteur, un compte sans mandat, une autre école, un autre site, rien ; le
//      responsable de l'établissement, ses sites ; les statuts HTTP de chaque refus ;
//   5. cinq envois simultanés du même identifiant : une proposition ; un autre identifiant pour la même rubrique : refusé ;
//      une fiche changée entre la lecture et l'envoi : refusé ; la fiche ne change pas à l'envoi ;
//   6. retirer, suspendre les entrées, retirer un mandat avec la session encore ouverte ;
//   7. le périmètre suit le site, gestes concurrents compris : un envoi qui attend un rattachement en cours, puis un
//      rattachement qui attend un envoi en cours ; les propositions non publiées repassent par une vérification ;
//   8. le retour arrière SQL : refusé tant qu'un historique existe et n'est pas gardé, puis appliqué ; la migration se
//      rejoue ;
//   9. la pile effacée, vérifié.
import { spawn, spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
const VERSION_AVANT = '20261201230000';
const VERSION_LOT = '20261202100000';
const RETOUR = join(
  RACINE,
  `supabase/retours/${VERSION_LOT}_lot_2_propositions_vitrine.retour.sql`,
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
      sql("select to_regclass('prive.page_proposals') is null") === 't',
    `La pile est à la migration d’avant ce lot (${VERSION_AVANT}), sans propositions`,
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
  const rpc = (fonction, corps, jeton) =>
    appel(`/rest/v1/rpc/${fonction}`, { methode: 'POST', corps: corps ?? {}, jeton });
  const code = (r) => (r.statut >= 400 ? r.json?.code : 'ok');

  // 2. Des sites d'avant, une seule provenance ; puis la migration -------------------------------------------------------
  etape('Sites d’avant, puis la migration');
  const E = {
    palmiers: 'a2000000-0000-4000-8000-00000000f001',
    manguiers: 'a2000000-0000-4000-8000-00000000f002',
    fleuve: 'a2000000-0000-4000-8000-00000000f003',
  };
  const SITE = {
    palmiers: 'b2000000-0000-4000-8000-00000000f011',
    centre: 'b2000000-0000-4000-8000-00000000f021',
    annexe: 'b2000000-0000-4000-8000-00000000f022',
    pont: 'b2000000-0000-4000-8000-00000000f023',
    fleuve: 'b2000000-0000-4000-8000-00000000f031',
  };
  sql(`
    insert into public.institutions (id, name, kind) values
      ('${E.palmiers}', '[Exemple] École des Palmiers', 'privee'),
      ('${E.manguiers}', '[Exemple] Complexe scolaire Les Manguiers', 'privee'),
      ('${E.fleuve}', '[Exemple] Groupe scolaire du Fleuve', 'privee');
    insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
    select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, v.pub
    from (values
      ('${SITE.palmiers}', '${E.palmiers}', 'recette2-palmiers', null, 'publiee'),
      ('${SITE.centre}', '${E.manguiers}', 'recette2-manguiers-centre', 'Centre', 'publiee'),
      ('${SITE.annexe}', '${E.manguiers}', 'recette2-manguiers-annexe', 'Annexe', 'brouillon'),
      ('${SITE.pont}', '${E.manguiers}', 'recette2-manguiers-pont', 'Pont', 'brouillon'),
      ('${SITE.fleuve}', '${E.fleuve}', 'recette2-fleuve', null, 'publiee')
    ) v(id, inst, slug, label, pub)
    cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;
    update public.campuses set shifts = '{matin}', teaching_languages = '{francais,lingala}', profile_source = 'ecole',
      profile_declared_on = '2026-11-20', updated_at = '2026-11-21 10:00+00' where id = '${SITE.palmiers}';
    update public.campuses set shifts = '{journee}', teaching_languages = '{francais}', profile_source = 'administration',
      profile_declared_on = '2026-11-18', updated_at = '2026-11-19 10:00+00' where id = '${SITE.centre}';
    update public.campuses set teaching_languages = '{anglais}', profile_source = 'ecole', profile_declared_on = '2026-11-10',
      updated_at = '2026-11-11 10:00+00' where id = '${SITE.annexe}';`);
  const personnes = {};
  for (const cle of ['ada', 'rose', 'paul', 'lea', 'marc', 'nina']) {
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
  const { ada, rose, paul, lea, marc, nina } = personnes;
  sql(`insert into prive.admins (id) values ('${ada.id}');`);
  const lignes = () =>
    sql(`select string_agg(concat_ws(' ', slug, shifts::text, teaching_languages::text, profile_source, profile_declared_on, updated_at::text), ' / ' order by slug)
         from public.campuses where id::text like 'b2000000-%'`);
  const avant = lignes();
  console.log(pile(['migrer', 'source']));
  constat(version() === VERSION_LOT, `La migration ${VERSION_LOT} s’applique sur ces données`);
  constat(
    lignes() === avant,
    'Horaires, langues, ancienne provenance et date de mise à jour des sites restent identiques',
  );
  constat(
    sql(`select string_agg(concat_ws(' ', slug, shifts_source, shifts_declared_on, languages_source, languages_declared_on), ' / ' order by slug)
         from public.campuses where id::text like 'b2000000-%'`) ===
      'recette2-fleuve / recette2-manguiers-annexe ecole 2026-11-10 / recette2-manguiers-centre administration 2026-11-18 administration 2026-11-18 / recette2-manguiers-pont / recette2-palmiers ecole 2026-11-20 ecole 2026-11-20',
    'La provenance est reprise rubrique par rubrique, et seulement pour une rubrique remplie',
  );
  constat(
    sql('select propositions_ouvertes from prive.reglages_vitrine') === 't' &&
      sql('select count(*) from prive.page_proposals') === '0',
    'Livrée ouverte, sans aucune proposition',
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

  // 3. Les mandats, et le profil par l'administration --------------------------------------------------------------------
  etape('Mandats ; le profil écrit par l’administration');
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
    'Quatre mandats ouverts par l’invitation : site, établissement, site, site',
  );

  const profil = await rpc(
    'set_campus_profile',
    {
      p_campus: SITE.palmiers,
      p_shifts: ['matin'],
      p_languages: ['anglais'],
      p_declared_on: '2026-11-27',
      p_source: 'administration',
    },
    ada.jeton,
  );
  constat(
    code(profil) === 'ok' &&
      sql(
        `select concat_ws(' ', shifts_source, shifts_declared_on, languages_source, languages_declared_on) from public.campuses where id = '${SITE.palmiers}'`,
      ) === 'ecole 2026-11-20 administration 2026-11-27',
    'Par l’API, changer les langues seules ne redate pas les horaires des Palmiers',
  );
  constat(
    code(
      await rpc(
        'set_campus_profile',
        {
          p_campus: SITE.palmiers,
          p_shifts: ['soir'],
          p_languages: ['anglais'],
          p_declared_on: '2026-11-27',
          p_source: 'ecole',
        },
        rose.jeton,
      ),
    ) === '42501',
    'Un mandat n’écrit pas la fiche : set_campus_profile reste à l’administration',
  );

  // 4. Qui lit sa page et propose ----------------------------------------------------------------------------------------
  etape('Lire sa page et proposer : les droits par l’API');
  const page = async (p, site) =>
    rpc('my_campus_page', { p_campus: site, p_rubric: 'horaires' }, p.jeton);
  const envoi = (p, id, site, base, shifts) =>
    rpc(
      'submit_page_proposal',
      { p_id: id, p_campus: site, p_rubric: 'horaires', p_base: base, p_proposed: { shifts } },
      p.jeton,
    );
  const visiteur = await rpc('submit_page_proposal', {
    p_id: randomUUID(),
    p_campus: SITE.palmiers,
    p_rubric: 'horaires',
    p_base: {},
    p_proposed: { shifts: ['soir'] },
  });
  constat(
    visiteur.statut === 401 && code(visiteur) === '42501',
    `Un visiteur ne propose rien (HTTP ${visiteur.statut})`,
  );
  const marcPage = await page(marc, SITE.palmiers);
  const marcEnvoi = await envoi(marc, randomUUID(), SITE.palmiers, {}, ['soir']);
  constat(
    marcPage.statut === 403 && marcEnvoi.statut === 403,
    'Un compte sans mandat ne lit ni ne propose (HTTP 403)',
  );
  constat(
    (await page(rose, SITE.fleuve)).statut === 403 && (await page(lea, SITE.annexe)).statut === 403,
    'Rose ne lit pas la page d’une autre école ; Léa, limitée au Centre, ne lit pas celle de l’Annexe',
  );
  const sitesPaul = (await rpc('my_proposable_sites', {}, paul.jeton)).json
    ?.map((s) => s.campus_name)
    .sort()
    .join(',');
  constat(
    sitesPaul === 'Annexe,Centre,Pont',
    `Paul, responsable des Manguiers, propose sur ses trois sites (${sitesPaul})`,
  );
  const lecture = await appel('/rest/v1/page_proposals?select=id', { jeton: rose.jeton });
  constat(
    lecture.statut >= 400,
    `La table des propositions n’est pas exposée par l’API (HTTP ${lecture.statut})`,
  );

  // 5. Envoyer : sans doublon, version de départ comparée -----------------------------------------------------------------
  etape('Envoyer');
  const pRose = (await page(rose, SITE.palmiers)).json[0];
  constat(
    JSON.stringify(pRose.shifts) === '["matin"]' && pRose.shifts_source === 'ecole',
    'Rose lit « matin », dit par l’école',
  );
  const id = randomUUID();
  const rafale = await Promise.all(
    Array.from({ length: 5 }, () =>
      envoi(rose, id, SITE.palmiers, pRose.base, ['matin', 'apres_midi']),
    ),
  );
  constat(
    rafale.every((r) => r.statut === 200) &&
      rafale.filter((r) => r.json?.[0]?.replayed === false).length === 1 &&
      sql(`select count(*) from prive.page_proposals where campus_id = '${SITE.palmiers}'`) === '1',
    'Cinq envois simultanés du même identifiant (double appui, réponse perdue) : une proposition, rendue à chaque appel',
  );
  const autre = await envoi(rose, randomUUID(), SITE.palmiers, pRose.base, ['soir']);
  constat(
    autre.statut === 409 && code(autre) === '23505',
    'Un autre envoi pour la même rubrique : refusé (HTTP 409, 23505)',
  );
  constat(
    sql(
      `select shifts::text || ' ' || shifts_source from public.campuses where id = '${SITE.palmiers}'`,
    ) === '{matin} ecole',
    'La fiche ne change pas à l’envoi',
  );
  const pLea = (await page(lea, SITE.centre)).json[0];
  await rpc(
    'set_campus_profile',
    {
      p_campus: SITE.centre,
      p_shifts: ['journee', 'soir'],
      p_languages: ['francais'],
      p_declared_on: '2026-11-30',
      p_source: 'administration',
    },
    ada.jeton,
  );
  const perime = await envoi(lea, randomUUID(), SITE.centre, pLea.base, ['matin']);
  constat(
    perime.statut === 409 && code(perime) === 'PT409',
    'La fiche a changé entre la lecture et l’envoi : refusé (HTTP 409, PT409)',
  );
  const rien = await envoi(
    lea,
    randomUUID(),
    SITE.centre,
    (await page(lea, SITE.centre)).json[0].base,
    ['journee', 'soir'],
  );
  constat(
    rien.statut === 400 && code(rien) === '22023',
    'Une proposition qui ne change rien : refusée (HTTP 400)',
  );

  // 6. Retirer, suspendre, retirer le mandat -------------------------------------------------------------------------------
  etape('Retirer, suspendre, retirer le mandat');
  const pCentre = (await page(lea, SITE.centre)).json[0];
  const idLea = randomUUID();
  await envoi(lea, idLea, SITE.centre, pCentre.base, ['matin']);
  const retraitPaul = await rpc(
    'withdraw_page_proposal',
    { p_id: idLea, p_row_version: 1 },
    paul.jeton,
  );
  constat(retraitPaul.statut === 404, 'Paul ne retire pas la proposition de Léa (HTTP 404)');
  const retrait = await rpc('withdraw_page_proposal', { p_id: idLea, p_row_version: 1 }, lea.jeton);
  constat(retrait.json === 'retiree', 'Léa retire la sienne');

  const suspendre = await rpc(
    'set_page_proposals_open',
    { p_open: false, p_reason: 'relecture en retard' },
    ada.jeton,
  );
  const suspenduRose = await rpc(
    'set_page_proposals_open',
    { p_open: true, p_reason: 'essai' },
    rose.jeton,
  );
  const pNina = (await page(nina, SITE.fleuve)).json[0];
  const ferme = await envoi(nina, randomUUID(), SITE.fleuve, pNina.base, ['soir']);
  const rejoue = await envoi(rose, id, SITE.palmiers, {}, ['apres_midi', 'matin']);
  constat(
    code(suspendre) === 'ok' &&
      suspenduRose.statut === 403 &&
      pNina.entries_open === false &&
      ferme.statut === 423 &&
      rejoue.json?.[0]?.replayed === true,
    `Entrées suspendues par l’administration seule : l’école le lit, rien de nouveau ne part (HTTP ${ferme.statut}), un envoi déjà reçu se rejoue`,
  );
  await rpc('set_page_proposals_open', { p_open: true, p_reason: 'relecture à jour' }, ada.jeton);

  const idNina = randomUUID();
  await envoi(nina, idNina, SITE.fleuve, (await page(nina, SITE.fleuve)).json[0].base, ['soir']);
  await rpc(
    'revoke_school_membership',
    { p_membership: mandats.nina, p_reason: 'départ de l’école' },
    ada.jeton,
  );
  const apresRetrait = [
    await rpc('my_page_proposals', { p_campus: SITE.fleuve }, nina.jeton),
    await envoi(nina, randomUUID(), SITE.fleuve, {}, ['matin']),
    await rpc('withdraw_page_proposal', { p_id: idNina, p_row_version: 1 }, nina.jeton),
  ].map((r) => r.statut);
  constat(
    apresRetrait.every((s) => s === 403) &&
      sql(`select status from prive.page_proposals where id = '${idNina}'`) === 'envoyee',
    `Mandat retiré, même jeton : Nina ne suit, ne propose ni ne retire plus (${apresRetrait.join(', ')}) ; sa proposition reste à traiter`,
  );

  // 7. Le périmètre suit le site, en concurrence ----------------------------------------------------------------------------
  etape('Le périmètre suit le site');
  // a. Un rattachement de l'Annexe tenu ouvert : l'envoi de Paul attend, puis voit le site parti.
  const idAnnexe = randomUUID();
  await envoi(paul, idAnnexe, SITE.annexe, (await page(paul, SITE.annexe)).json[0].base, ['matin']);
  const baseAnnexe = (await page(paul, SITE.annexe)).json[0].base;
  const rattachement = sessionTenue(
    `select set_config('request.jwt.claims', '{"sub":"${ada.id}","role":"authenticated"}', true);
     select public.attach_campus_to_institution('${SITE.annexe}', '${E.fleuve}') is not null;`,
    'rattachement',
  );
  await attendre(rattachement.tenue, 'le rattachement de l’Annexe tenu ouvert');
  const envoiPendant = envoi(paul, randomUUID(), SITE.annexe, baseAnnexe, ['soir']);
  await attendre(() => enAttenteDeVerrou('submit_page_proposal'), 'l’envoi en attente du site');
  const finRattachement = await rattachement.valider();
  const refusPendant = await envoiPendant;
  constat(
    finRattachement.code === 0 &&
      refusPendant.statut === 403 &&
      sql(
        `select status || ' ' || status_reason from prive.page_proposals where id = '${idAnnexe}'`,
      ) === 'a_reverifier site_rattache_ailleurs',
    `L’envoi attend le rattachement, puis voit le site parti (HTTP ${refusPendant.statut}) ; la proposition déjà envoyée repasse par une vérification`,
  );
  // b. Un envoi de Paul tenu ouvert sur le Pont : le rattachement par l'API attend, puis renvoie la proposition en vérification.
  const basePont = (await page(paul, SITE.pont)).json[0].base;
  const idPont = randomUUID();
  const envoiTenu = sessionTenue(
    `select set_config('request.jwt.claims', '{"sub":"${paul.id}","role":"authenticated"}', true);
     select status from public.submit_page_proposal('${idPont}', '${SITE.pont}', 'horaires', '${JSON.stringify(basePont)}', '{"shifts": ["soir"]}');`,
    'envoi',
  );
  await attendre(envoiTenu.tenue, 'l’envoi du Pont tenu ouvert');
  const rattachePont = rpc(
    'attach_campus_to_institution',
    { p_campus: SITE.pont, p_institution: E.fleuve },
    ada.jeton,
  );
  await attendre(
    () => enAttenteDeVerrou('attach_campus_to_institution'),
    'le rattachement en attente de l’envoi',
  );
  const finEnvoi = await envoiTenu.valider();
  const rPont = await rattachePont;
  constat(
    finEnvoi.code === 0 &&
      rPont.statut === 200 &&
      sql(
        `select status || ' ' || status_reason from prive.page_proposals where id = '${idPont}'`,
      ) === 'a_reverifier site_rattache_ailleurs',
    'Le rattachement attend l’envoi en cours, puis le renvoie en vérification dans sa transaction',
  );
  constat(
    (await rpc('my_page_proposals', { p_campus: SITE.pont }, paul.jeton)).statut === 403,
    'Paul n’a plus la main sur le Pont parti ailleurs',
  );

  // 8. Le retour arrière SQL, puis la migration rejouée ---------------------------------------------------------------------
  etape('Retour arrière');
  let refus = '';
  try {
    pile(['psql', 'source'], readFileSync(RETOUR, 'utf8'));
  } catch (e) {
    refus = e instanceof Error ? e.message : String(e);
  }
  constat(
    /garder hors de la base/.test(refus) &&
      sql("select to_regclass('prive.page_proposals') is not null") === 't',
    'Refusé tant que l’historique n’est pas gardé hors de la base et dit',
  );
  const avantRetour = sql(
    `select string_agg(concat_ws(' ', slug, shifts::text, teaching_languages::text, profile_source, profile_declared_on), ' / ' order by slug) from public.campuses where id::text like 'b2000000-%'`,
  );
  pile(
    ['psql', 'source'],
    `set ntanova.retour_propositions_avec_historique = 'oui';\n${readFileSync(RETOUR, 'utf8')}`,
  );
  constat(
    sql(
      "select to_regclass('prive.page_proposals') is null and to_regprocedure('public.submit_page_proposal(uuid,uuid,text,jsonb,jsonb)') is null",
    ) === 't' &&
      sql(
        "select count(*) from information_schema.columns where table_schema = 'public' and table_name = 'campuses' and column_name in ('shifts_source', 'languages_source')",
      ) === '0' &&
      sql(
        `select string_agg(concat_ws(' ', slug, shifts::text, teaching_languages::text, profile_source, profile_declared_on), ' / ' order by slug) from public.campuses where id::text like 'b2000000-%'`,
      ) === avantRetour,
    'Appliqué : propositions et colonnes par rubrique parties ; horaires, langues et ancienne paire restent',
  );
  const apres = await rpc(
    'set_campus_profile',
    {
      p_campus: SITE.centre,
      p_shifts: ['matin'],
      p_languages: ['francais'],
      p_declared_on: '2026-11-30',
      p_source: 'ecole',
    },
    ada.jeton,
  );
  constat(code(apres) === 'ok', 'set_campus_profile d’avant sert de nouveau l’administration');
  sql(`delete from supabase_migrations.schema_migrations where version = '${VERSION_LOT}'`);
  console.log(pile(['migrer', 'source']));
  constat(
    version() === VERSION_LOT &&
      sql(
        `select shifts_source || ' ' || languages_source from public.campuses where id = '${SITE.centre}'`,
      ) === 'ecole ecole',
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
