#!/usr/bin/env node
// Lot B (retours de production du 03/12/2026) : refuser une invitation, quitter une école. Par la VRAIE API et un VRAI
// navigateur, sur la pile ÉPHÉMÈRE `source` seulement, avec des comptes et des établissements fictifs. À la main, jamais en
// CI :
//
//   node outils/recette/exercice-refus-depart.mjs
//
// pgTAP prouve les règles dans la base (`supabase/tests/refus_et_depart*.supabase.test.sql`). Cet exercice rejoue l'« Essai
// du lot B » de bout en bout, par PostgREST et Auth :
//   1. une pile neuve (toutes les migrations du dépôt) ; deux établissements fictifs, dont un à deux sites publiés ; Ada
//      administratrice, Rose, Paul, Léa, Marc et Zoé ;
//   2. refuser : la mauvaise identité ne peut rien ; Rose refuse ; un double appui et une réponse perdue rejouent le même
//      refus ; plus d'acceptation ensuite, ni par l'identifiant ni par le lien ; le courrier ne part plus, la relance est
//      refusée ; une invitation échue ne se refuse pas ; cinq refus et cinq acceptations lâchés ensemble : un seul côté
//      gagne ;
//   3. quitter : Paul, responsable de tout l'établissement et « tient la page » d'un site suspendu, part ; les deux accès
//      ferment ensemble, au journal avec l'auteur et le périmètre ; rejoué, rien de plus ; sa page restée ouverte (le même
//      jeton) ne lit ni ne propose plus ; son autre école reste ; sa correction déjà envoyée reste dans la file de NTanova ;
//      la fiche publique ne bouge pas ; l'invitation déjà acceptée ne rouvre rien ; une nouvelle invitation, acceptée
//      explicitement, ouvre un nouvel accès ;
//   4. le dernier responsable : l'école est signalée à l'administration, une fois ; un nouveau responsable la reprend ;
//   5. l'historique de l'administration : « invitation_refusee », « mandat_quitte », « ecole_a_reprendre », « ecole_reprise » ;
//   6. le site construit contre la pile, dans Chromium à 360 × 640, avec deux onglets de Zoé : elle refuse dans « Mon
//      compte », l'autre onglet (« Mon école ») ne propose plus l'invitation au retour ; puis elle quitte une école depuis
//      « Mon compte » pendant que « Ma page » est ouverte dans l'autre onglet : l'envoi suivant est refusé ; aucune violation
//      de la CSP ;
//   7. la pile effacée, vérifié.
//
// Google n'est pas joué (comme `exercice-mon-compte.mjs`) : son script est remplacé par un bouton d'essai, et la réponse
// de Supabase Auth à `grant_type=id_token` par celle, réelle, d'une connexion par mot de passe.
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
const PORT_SITE = 4475;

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

const construction = mkdtempSync(join(tmpdir(), 'ntanova-refus-depart-'));
let verrouille = false;
let serveur = null;
let navigateur = null;
try {
  // 1. La pile, les écoles et les comptes ------------------------------------------------------------------------------
  etape('Verrou, pile éphémère, écoles et comptes fictifs');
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
  const rpc = (fonction, corps, jeton) =>
    appel(`/rest/v1/rpc/${fonction}`, { methode: 'POST', corps: corps ?? {}, jeton });
  const code = (r) => (r.statut >= 400 ? r.json?.code : 'ok');

  const E = {
    manguiers: 'a4000000-0000-4000-8000-00000000b001',
    fleuve: 'a4000000-0000-4000-8000-00000000b002',
  };
  const SITE = {
    centre: 'b4000000-0000-4000-8000-00000000b011',
    annexe: 'b4000000-0000-4000-8000-00000000b012',
    fleuve: 'b4000000-0000-4000-8000-00000000b021',
  };
  sql(`
    insert into public.institutions (id, name, kind) values
      ('${E.manguiers}', '[Exemple] Complexe scolaire Les Manguiers', 'privee'),
      ('${E.fleuve}', '[Exemple] Groupe scolaire du Fleuve', 'privee');
    insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
    select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, 'publiee'
    from (values
      ('${SITE.centre}', '${E.manguiers}', 'recette-b-manguiers-centre', 'Centre'),
      ('${SITE.annexe}', '${E.manguiers}', 'recette-b-manguiers-annexe', 'Annexe'),
      ('${SITE.fleuve}', '${E.fleuve}', 'recette-b-fleuve', null)
    ) v(id, inst, slug, label)
    cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;
    update public.campuses set shifts = '{matin}', shifts_source = 'administration', shifts_declared_on = '2026-11-20'
      where id::text like 'b4000000-%';`);
  const personnes = {};
  for (const cle of ['ada', 'rose', 'paul', 'lea', 'marc', 'zoe']) {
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
  const { ada, rose, paul, lea, marc, zoe } = personnes;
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

  const inviter = async (p, institution, site, role) => {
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
        p_origin: 'https://essai.ntanova.com',
      },
      ada.jeton,
    );
    if (i.statut !== 200)
      throw new Error(`Invitation de ${p.cle} : ${i.statut} ${JSON.stringify(i.json)}`);
    return { id: i.json[0].invitation_id, jeton: i.json[0].token };
  };
  const accepter = (p, invitation) =>
    rpc('accept_my_school_invitation', { p_invitation: invitation.id }, p.jeton);
  const refuser = (p, invitation) =>
    rpc('decline_my_school_invitation', { p_invitation: invitation.id }, p.jeton);
  const quitter = (p, institution) => rpc('leave_school', { p_institution: institution }, p.jeton);
  const statutInvitation = (invitation) =>
    sql(`select status from prive.school_invitations where id = '${invitation.id}'`);
  const journal = (action, compte) =>
    sql(
      `select count(*) from prive.journal_mandats where action = '${action}'${compte ? ` and account_id = '${compte.id}'` : ''}`,
    );

  // 2. Refuser ---------------------------------------------------------------------------------------------------------
  etape('Refuser une invitation, par la vraie API');
  const invRose = await inviter(rose, E.manguiers, SITE.centre, 'tient_la_page');
  constat(
    sql(`select state from prive.school_invitation_mails where invitation_id = '${invRose.id}'`) ===
      'a_envoyer',
    'L’invitation de Rose est créée, son courrier attend l’envoi',
  );
  const parPaul = await refuser(paul, invRose);
  const parLien = await rpc('decline_school_invitation', { p_token: invRose.jeton }, paul.jeton);
  const visiteur = await rpc('decline_my_school_invitation', { p_invitation: invRose.id });
  constat(
    code(parPaul) === 'PT404' &&
      ['42501', 'PT404'].includes(code(parLien)) &&
      visiteur.statut >= 400 &&
      statutInvitation(invRose) === 'en_attente',
    `La mauvaise identité ne refuse rien : Paul par l’identifiant (${code(parPaul)}) ou par le lien transféré (${code(parLien)}), un visiteur (HTTP ${visiteur.statut})`,
  );
  const [r1, r2] = await Promise.all([refuser(rose, invRose), refuser(rose, invRose)]);
  const r3 = await refuser(rose, invRose); // la réponse précédente perdue : on rejoue
  constat(
    [r1, r2, r3].every((r) => r.statut === 200 && r.json === 'refusee') &&
      statutInvitation(invRose) === 'refusee' &&
      journal('invitation_refusee') === '1',
    'Rose refuse : un double appui et un rejeu après une réponse perdue rendent le même refus, un seul au journal',
  );
  const accParId = await accepter(rose, invRose);
  const accParLien = await rpc('accept_school_invitation', { p_token: invRose.jeton }, rose.jeton);
  constat(
    code(accParId) === 'PT410' &&
      code(accParLien) === 'PT410' &&
      sql(`select count(*) from public.school_memberships where account_id = '${rose.id}'`) === '0',
    'Refusée, l’invitation ne s’accepte plus, ni par l’identifiant ni par le lien (PT410) : aucun accès',
  );
  // Le service de courrier (clé secrète, comme la fonction `alerte-messages`) ne reçoit pas l'invitation refusée.
  const courrier = await appel('/rest/v1/rpc/claim_school_invitation_mails', {
    methode: 'POST',
    corps: { p_limit: 20 },
    cle: S.SECRET_KEY,
    jeton: S.SECRET_KEY,
  });
  const etatCourrier = sql(
    `select state from prive.school_invitation_mails where invitation_id = '${invRose.id}'`,
  );
  const relance = await rpc('resend_school_invitation', { p_invitation: invRose.id }, ada.jeton);
  constat(
    etatCourrier === 'sans_objet' &&
      courrier.statut === 200 &&
      !JSON.stringify(courrier.json).includes(rose.courriel) &&
      code(relance) === 'PT409',
    `Le courrier de l’invitation refusée ne part plus (« ${etatCourrier} », service HTTP ${courrier.statut}) et l’administration ne peut la relancer (${code(relance)})`,
  );
  const invEchue = await inviter(rose, E.fleuve, SITE.fleuve, 'tient_la_page');
  // Le temps passe : l'échéance ne s'écrit pas par l'API (le déclencheur la garde), on la recule ici, en superutilisateur.
  sql(`begin;
    alter table prive.school_invitations disable trigger invitation_avant_ecriture;
    update prive.school_invitations set verified_at = now() - interval '9 days', created_at = now() - interval '8 days',
      expires_at = now() - interval '1 minute' where id = '${invEchue.id}';
    alter table prive.school_invitations enable trigger invitation_avant_ecriture;
    commit;`);
  constat(
    code(await refuser(rose, invEchue)) === 'PT410' && statutInvitation(invEchue) === 'en_attente',
    'Une invitation échue ne se refuse pas (PT410) : elle expire d’elle-même',
  );
  const invCourse = await inviter(lea, E.manguiers, SITE.annexe, 'tient_la_page');
  const course = await Promise.all(
    Array.from({ length: 10 }, (_, i) =>
      i % 2 ? refuser(lea, invCourse) : accepter(lea, invCourse),
    ),
  );
  const refus = course.filter((_, i) => i % 2).map(code);
  const accs = course.filter((_, i) => !(i % 2)).map(code);
  const gagnant = statutInvitation(invCourse);
  constat(
    (gagnant === 'acceptee' &&
      accs.every((c) => c === 'ok') &&
      refus.every((c) => c === 'PT409')) ||
      (gagnant === 'refusee' && refus.every((c) => c === 'ok') && accs.every((c) => c === 'PT410')),
    `Cinq refus et cinq acceptations de Léa lâchés ensemble : un seul côté gagne (${gagnant} ; refus ${refus.join(',')} ; acceptations ${accs.join(',')})`,
  );

  // 3. Quitter ---------------------------------------------------------------------------------------------------------
  etape('Quitter une école, par la vraie API');
  const invPaulEtab = await inviter(paul, E.manguiers, null, 'responsable');
  const invPaulAnnexe = await inviter(paul, E.manguiers, SITE.annexe, 'tient_la_page');
  const invPaulFleuve = await inviter(paul, E.fleuve, SITE.fleuve, 'tient_la_page');
  for (const i of [invPaulEtab, invPaulAnnexe, invPaulFleuve]) {
    const a = await accepter(paul, i);
    if (a.statut !== 200) throw new Error(`Acceptation de Paul : ${a.statut} ${a.texte}`);
  }
  // Léa tient encore la page de l'Annexe si elle a gagné la course ; sinon, elle l'accepte maintenant.
  if (
    sql(
      `select count(*) from public.school_memberships where account_id = '${lea.id}' and status = 'actif'`,
    ) === '0'
  )
    await accepter(lea, await inviter(lea, E.manguiers, SITE.annexe, 'tient_la_page'));
  const mandatAnnexe = sql(
    `select id from public.school_memberships where account_id = '${paul.id}' and campus_id = '${SITE.annexe}'`,
  );
  const suspension = await rpc(
    'suspend_school_membership',
    { p_membership: mandatAnnexe, p_reason: 'Recette lot B : accès suspendu' },
    ada.jeton,
  );
  if (suspension.statut >= 400) throw new Error(`Suspension : ${suspension.texte}`);
  // Une correction envoyée avant le départ.
  const base = (
    await rpc('my_campus_page', { p_campus: SITE.centre, p_rubric: 'horaires' }, paul.jeton)
  ).json?.[0]?.base;
  const idProposition = randomUUID();
  const envoi = await rpc(
    'submit_page_proposal',
    {
      p_id: idProposition,
      p_campus: SITE.centre,
      p_rubric: 'horaires',
      p_base: base,
      p_proposed: { shifts: ['matin', 'soir'] },
    },
    paul.jeton,
  );
  constat(
    code(envoi) === 'ok',
    'Paul, responsable de tout l’établissement, envoie une correction des horaires du Centre',
  );
  const publicAvant = (
    await appel(`/rest/v1/public_campuses?select=*&id=in.(${SITE.centre},${SITE.annexe})&order=id`)
  ).texte;

  const intrus = await quitter(marc, E.manguiers);
  constat(code(intrus) === 'PT404', 'Marc, sans accès aux Manguiers, ne quitte rien (PT404)');
  const [d1, d2] = await Promise.all([quitter(paul, E.manguiers), quitter(paul, E.manguiers)]);
  const d3 = await quitter(paul, E.manguiers); // la réponse perdue : on rejoue
  const lignes = [d1, d2, d3].map((d) => d.json?.[0]);
  constat(
    [d1, d2, d3].every((d) => d.statut === 200) &&
      lignes
        .map((l) => `${l?.memberships_closed}:${l?.already_left}`)
        .sort()
        .join(' ') === '0:true 0:true 2:false',
    `Double appui puis rejeu : un seul départ ferme les deux accès, les autres rendent le même départ (${lignes.map((l) => `${l?.memberships_closed}:${l?.already_left}`).join(' ')})`,
  );
  constat(
    sql(
      `select string_agg(coalesce(c.label, 'tout') || ':' || m.status, ' ' order by c.label nulls first) from public.school_memberships m left join public.campuses c on c.id = m.campus_id where m.account_id = '${paul.id}' and m.institution_id = '${E.manguiers}'`,
    ) === 'tout:retire Annexe:retire',
    'Tout l’établissement et l’Annexe suspendue : les deux accès sont retirés ensemble',
  );
  const departs = sql(
    `select string_agg(concat_ws('|', actor = account_id, coalesce(campus_name, 'tout'), reason, details->>'geste'), ' / ' order by campus_name nulls first) from prive.journal_mandats where action = 'mandat_quitte' and account_id = '${paul.id}'`,
  );
  constat(
    departs === 't|tout|quitté par le titulaire|depart / t|Annexe|quitté par le titulaire|depart',
    `Au journal : deux « mandat_quitte », l’auteur est Paul lui-même, le périmètre de chacun et le motif (${departs})`,
  );
  const pageOuverte = await rpc(
    'my_campus_page',
    { p_campus: SITE.centre, p_rubric: 'horaires' },
    paul.jeton,
  );
  const envoiApres = await rpc(
    'submit_page_proposal',
    {
      p_id: randomUUID(),
      p_campus: SITE.annexe,
      p_rubric: 'horaires',
      p_base: base,
      p_proposed: { shifts: ['soir'] },
    },
    paul.jeton,
  );
  constat(
    pageOuverte.statut === 403 && envoiApres.statut === 403,
    `La page restée ouverte, avec le même jeton : plus de lecture ni d’envoi (HTTP ${pageOuverte.statut} / ${envoiApres.statut})`,
  );
  const fleuvePaul = await rpc(
    'my_campus_page',
    { p_campus: SITE.fleuve, p_rubric: 'horaires' },
    paul.jeton,
  );
  constat(
    fleuvePaul.statut === 200 &&
      sql(
        `select status from public.school_memberships where account_id = '${paul.id}' and institution_id = '${E.fleuve}'`,
      ) === 'actif',
    'Son autre école (le Fleuve) reste ouverte',
  );
  const file = await rpc('admin_page_proposals', { p_view: 'a_traiter' }, ada.jeton);
  constat(
    sql(`select status from prive.page_proposals where id = '${idProposition}'`) === 'envoyee' &&
      (file.json ?? []).some((l) => l.proposal_id === idProposition),
    'Sa correction déjà envoyée reste dans la file « à traiter » de NTanova',
  );
  constat(
    (
      await appel(
        `/rest/v1/public_campuses?select=*&id=in.(${SITE.centre},${SITE.annexe})&order=id`,
      )
    ).texte === publicAvant,
    'La fiche publique des deux sites est identique avant et après le départ',
  );
  const rejeu = await accepter(paul, invPaulEtab);
  constat(
    rejeu.statut >= 400 &&
      sql(
        `select count(*) from public.school_memberships where account_id = '${paul.id}' and institution_id = '${E.manguiers}' and status <> 'retire'`,
      ) === '0',
    `L’invitation déjà acceptée ne rouvre pas l’accès quitté (${code(rejeu)})`,
  );

  // 4. Le dernier responsable ------------------------------------------------------------------------------------------
  etape('Le dernier responsable');
  const signalements = await rpc('school_takeovers', { p_institution: E.manguiers }, ada.jeton);
  const lu = signalements.json ?? [];
  constat(
    signalements.statut === 200 &&
      lu.length === 1 &&
      lu[0].left_by_name === 'Paul' &&
      (d1.json?.[0]?.takeover || d2.json?.[0]?.takeover) === true &&
      sql(
        `select count(*) from prive.school_takeovers where institution_id = '${E.manguiers}' and resolved_at is null`,
      ) === '1',
    'Paul était le dernier responsable : l’école est signalée une fois, à son nom, à l’administration',
  );
  const lecture = await rpc('school_takeovers', {}, lea.jeton);
  constat(
    lecture.statut >= 400,
    `Un mandat « tient la page » ne lit pas les signalements (HTTP ${lecture.statut})`,
  );
  const invMarc = await inviter(marc, E.manguiers, null, 'responsable');
  await accepter(marc, invMarc);
  constat(
    sql(
      `select resolution || ':' || (resolved_at is not null) from prive.school_takeovers where institution_id = '${E.manguiers}'`,
    ) === 'nouveau_responsable:true' &&
      ((await rpc('school_takeovers', { p_institution: E.manguiers }, ada.jeton)).json ?? [])
        .length === 0,
    'Marc, invité puis accepté comme responsable, reprend l’école : le signalement se clôt',
  );
  const retour = await inviter(paul, E.manguiers, SITE.centre, 'tient_la_page');
  const retourAccepte = await accepter(paul, retour);
  constat(
    retourAccepte.statut === 200 &&
      sql(
        `select count(*) from public.school_memberships where account_id = '${paul.id}' and institution_id = '${E.manguiers}' and status = 'actif'`,
      ) === '1',
    'Revenir : une nouvelle invitation, acceptée explicitement, ouvre un nouvel accès',
  );

  // 5. L'historique de l'administration --------------------------------------------------------------------------------
  etape('L’historique de l’administration');
  const histo = await rpc(
    'school_membership_history',
    { p_institution: E.manguiers, p_campus: null },
    ada.jeton,
  );
  const actions = new Set((histo.json ?? []).map((l) => l.action));
  constat(
    ['invitation_refusee', 'mandat_quitte', 'ecole_a_reprendre', 'ecole_reprise'].every((a) =>
      actions.has(a),
    ),
    'L’administration lit le refus, les départs, l’école à reprendre et sa reprise',
  );
  const invitationsAdmin = await rpc(
    'school_invitations_of',
    { p_institution: E.manguiers },
    ada.jeton,
  );
  constat(
    (invitationsAdmin.json ?? []).find((i) => i.invitation_id === invRose.id)?.status === 'refusee',
    'Dans les invitations de l’établissement, celle de Rose est « refusee » (« Refusée par le destinataire » à l’écran)',
  );

  // 6. Le site, deux onglets de Zoé ------------------------------------------------------------------------------------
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
      name: 'ntanova-recette-refus-depart',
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
  const seConnecter = async (page, cle) => {
    await page.evaluate((c) => (window.__compteEssai = c), cle);
    const bouton = page.getByRole('button', { name: 'Continuer avec Google (essai)' });
    try {
      await bouton.click({ timeout: 20000 });
    } catch (e) {
      console.error(
        `Écran sans bouton de connexion :\n${(await page.locator('main').innerText()).slice(0, 800)}`,
      );
      throw e;
    }
  };

  etape('Zoé : refuser dans un onglet, revenir dans l’autre');
  const invZoe = await inviter(zoe, E.manguiers, SITE.centre, 'tient_la_page');
  const ongletCompte = await contexte.newPage();
  await ongletCompte.goto(`${ADRESSE}/mon-compte/`);
  await seConnecter(ongletCompte, 'zoe');
  const ongletEcole = await contexte.newPage();
  await ongletEcole.goto(`${ADRESSE}/mon-ecole/`);
  await ongletEcole.getByRole('button', { name: 'Me connecter' }).click();
  await seConnecter(ongletEcole, 'zoe');
  const recueDans = (page) =>
    page
      .getByRole('region', { name: 'Invitations reçues' })
      .getByRole('group', { name: /^Invitation : .*Manguiers/ });
  await recueDans(ongletEcole).waitFor({ timeout: 20000 });
  await recueDans(ongletCompte).waitFor({ timeout: 20000 });
  await ongletCompte.bringToFront();
  await recueDans(ongletCompte).getByRole('button', { name: 'Refuser', exact: true }).click();
  await ongletCompte
    .getByRole('group', { name: /^Refuser l’invitation de / })
    .getByRole('button', { name: 'Oui, refuser' })
    .dblclick();
  await ongletCompte.getByText(/refusée\. NTanova en est informée/).waitFor({ timeout: 20000 });
  constat(
    statutInvitation(invZoe) === 'refusee' &&
      sql(
        `select count(*) from prive.journal_mandats where action = 'invitation_refusee' and invitation_id = '${invZoe.id}'`,
      ) === '1',
    'Zoé refuse dans « Mon compte » (double appui) : un seul refus en base',
  );
  await ongletEcole.bringToFront();
  await ongletEcole.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
  let disparue = false;
  for (let i = 0; i < 50 && !disparue; i += 1) {
    disparue = (await recueDans(ongletEcole).count()) === 0;
    if (!disparue) await attendre(200);
  }
  constat(disparue, 'De retour dans « Mon école », l’invitation refusée n’est plus proposée');

  etape('Zoé : quitter une école pendant que « Ma page » est ouverte');
  await accepter(zoe, await inviter(zoe, E.fleuve, SITE.fleuve, 'tient_la_page'));
  await accepter(zoe, await inviter(zoe, E.manguiers, SITE.annexe, 'tient_la_page'));
  await ongletEcole.reload(); // F5 garde la session de l'onglet (lot A)
  const choixSite = ongletEcole.getByLabel('Le site');
  await choixSite.waitFor({ timeout: 20000 });
  await choixSite.selectOption({ label: '[Exemple] Complexe scolaire Les Manguiers · Annexe' });
  await ongletEcole.getByRole('checkbox', { name: 'Le soir' }).check();

  await ongletCompte.bringToFront();
  await ongletCompte.reload();
  const ecoles = ongletCompte.getByRole('region', { name: 'Mes écoles' });
  await ecoles
    .getByRole('button', {
      name: 'Quitter cette école : [Exemple] Complexe scolaire Les Manguiers',
    })
    .click({ timeout: 20000 });
  const confirmation = ecoles.getByRole('group', {
    name: 'Quitter [Exemple] Complexe scolaire Les Manguiers ?',
  });
  constat(
    (await confirmation.getByText('Site Annexe · Tient la page').count()) === 1,
    'La confirmation nomme l’établissement et liste le site concerné',
  );
  await confirmation.getByRole('button', { name: 'Quitter cette école' }).click();
  await ongletCompte
    .getByText('Vous avez quitté [Exemple] Complexe scolaire Les Manguiers.', { exact: false })
    .waitFor({ timeout: 20000 });
  constat(
    (await ecoles.getByText('[Exemple] Groupe scolaire du Fleuve').count()) === 1,
    'Dans « Mon compte », le Fleuve reste',
  );

  // Pas de retour au premier plan : l'onglet resté ouvert n'a rien relu, il envoie comme si de rien n'était.
  const propositionsAvant = sql(
    `select count(*) from prive.page_proposals where author_id = '${zoe.id}'`,
  );
  await ongletEcole.getByRole('button', { name: 'Envoyer à NTanova' }).click();
  // L'envoi est refusé (42501) ; l'écran relit les accès et dit la fin de celui de l'Annexe. Avec un seul site restant, Ma
  // page passe au Fleuve et la phrase du refus s'efface avec l'ancien formulaire : on attend l'une ou l'autre.
  const finEcran = ongletEcole.getByText(/Votre accès à .*Annexe a pris fin/);
  const refusEcran = ongletEcole.getByText(
    /Votre accès ne permet plus de proposer une correction pour ce site/,
  );
  await finEcran.or(refusEcran).first().waitFor({ timeout: 20000 });
  constat(
    sql(`select count(*) from prive.page_proposals where author_id = '${zoe.id}'`) ===
      propositionsAvant,
    'Depuis la page restée ouverte, l’envoi est refusé par le serveur : rien n’est enregistré ; l’écran dit que l’accès à l’Annexe a pris fin',
  );
  constat(
    (await ongletCompte.evaluate(() => window.__violations)).length === 0 &&
      (await ongletEcole.evaluate(() => window.__violations)).length === 0,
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
