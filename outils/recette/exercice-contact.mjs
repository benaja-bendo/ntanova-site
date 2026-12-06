#!/usr/bin/env node
// Lot C2-b : Contact et inscriptions proposés depuis « Ma page » et relus dans « Corrections ». Par la VRAIE API, sur la
// pile ÉPHÉMÈRE `source` seulement, avec des comptes et des établissements fictifs. À la main, jamais en CI ; rien sur la
// base partagée ni en ligne.
//
//   NO_PROXY="127.0.0.1,localhost" no_proxy="127.0.0.1,localhost" node outils/recette/exercice-contact.mjs
//
// pgTAP prouve les règles dans la base (`supabase/tests/lot_c2b_contact_propose.test.sql`). Cet exercice suit le circuit de
// bout en bout avec de vraies constructions du site servies par Wrangler :
//   1. la pile porte toutes les migrations du dépôt ; pgTAP contact et droits passent ;
//   2. deux sites : Plateau (publié, confirmé, contact A + enseigne + date 2026-2027) et Mpita (publié, non confirmé, sans
//      contact ni enseigne) ; deux mandats limités chacun à un site (Paul sur Plateau, Rose sur Mpita) ;
//   3. 1re construction : Plateau sert A (Appeler + WhatsApp) et 2026-2027 ; Mpita ne sert ni Appeler ni WhatsApp ;
//   4. droits par site : Paul est refusé (42501) sur Mpita ;
//   5. Paul propose B + date 2027-2028 sur Plateau ; le rejeu du même UUID ne crée pas de doublon ; Rose propose un numéro
//      sur Mpita (non confirmée) ;
//   6. Ada relit et accepte les deux ; les tables privées (accords datés + historique des dates) tracent la proposition ;
//   7. avant reconstruction : Plateau sert encore A (`data-contact-servi` et `tel:+A`) ; le constat laisse la proposition
//      `acceptee` ;
//   8. 2e construction : Plateau sert B (Appeler + WhatsApp) et 2027-2028 -> `en_ligne` ; Mpita sert Appeler SANS WhatsApp
//      (page non confirmée) -> `en_ligne` ;
//   9. retrait du contact public sur Plateau -> accepté -> 3e construction : repli sur le numéro d'enseigne (Appeler seul,
//      plus de WhatsApp) -> `en_ligne` ;
//  10. la pile est arrêtée et effacée.
import { spawn, spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
const DERNIERE = readdirSync(join(RACINE, 'supabase/migrations'))
  .filter((f) => /^\d{14}_.*\.sql$/.test(f))
  .map((f) => f.slice(0, 14))
  .sort()
  .at(-1);
const PORT = 4485;
const ORIGINE = `http://127.0.0.1:${PORT}`;
const JETON = randomUUID();
const env = { ...process.env };
for (const k of [
  'HTTP_PROXY',
  'HTTPS_PROXY',
  'http_proxy',
  'https_proxy',
  'ALL_PROXY',
  'all_proxy',
])
  delete env[k];
env.NO_PROXY = '127.0.0.1,localhost';
env.no_proxy = '127.0.0.1,localhost';
env.NTANOVA_RECETTE_JETON = JETON;
env.NTANOVA_RECETTE_PID = String(process.pid);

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
const pause = (ms) => new Promise((r) => setTimeout(r, ms));

const construction = mkdtempSync(join(tmpdir(), 'ntanova-contact-'));
let verrouille = false;
let serveur = null;
const arreterServeur = async () => {
  if (!serveur) return;
  const s = serveur;
  serveur = null;
  if (s.exitCode !== null || s.signalCode !== null) return;
  s.kill('SIGTERM');
  await Promise.race([new Promise((r) => s.once('close', r)), pause(3000)]);
  if (s.exitCode === null && s.signalCode === null) s.kill('SIGKILL');
};
try {
  etape('1. Verrou, pile éphémère migrée et pgTAP (contact + droits)');
  console.log(pile('verrouiller'));
  verrouille = true;
  console.log(pile('demarrer', 'source'));

  let tap;
  try {
    tap = pile(
      'tests',
      'source',
      'supabase/tests/lot_c2b_contact_propose.test.sql',
      'supabase/tests/lot_0_droits.test.sql',
    );
  } catch (e) {
    tap = e instanceof Error ? e.message : String(e);
  }
  constat(/Result: PASS/.test(tap), 'pgTAP : lot_c2b_contact_propose et lot_0_droits passent');
  if (!/Result: PASS/.test(tap)) console.log(tap.slice(-3000));

  console.log(pile('vider', 'source'));
  const S = JSON.parse(pile('etat', 'source'));
  for (const a of [S.API_URL, S.DB_URL]) {
    const u = new URL(a);
    if (u.hostname !== '127.0.0.1' || !u.port.startsWith('564'))
      throw new Error(`Cible refusée : ${u.host}`);
  }
  constat(
    sql('select max(version) from supabase_migrations.schema_migrations') === DERNIERE,
    `La pile porte toutes les migrations du dépôt, jusqu’à ${DERNIERE}`,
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
  const rpc = (fonction, corps, jeton) =>
    appel(`/rest/v1/rpc/${fonction}`, { methode: 'POST', corps: corps ?? {}, jeton });
  const code = (r) => (r.statut >= 400 ? r.json?.code : 'ok');

  // 2. Deux sites fictifs et trois comptes ----------------------------------------------------------------------------------
  etape(
    '2. Deux sites (Plateau confirmé avec A + enseigne, Mpita non confirmé) et mandats limités au site',
  );
  const INST = 'a7000000-0000-4000-8000-00000000c001';
  const SITE = {
    plateau: 'b7000000-0000-4000-8000-00000000c011',
    mpita: 'b7000000-0000-4000-8000-00000000c012',
  };
  const TEL_A = '242066001111';
  const TEL_B = '242066002222';
  const TEL_MPITA = '242066003333';
  const ENSEIGNE = '242055009999';

  sql(`
    insert into public.institutions (id, name, kind) values
      ('${INST}', '[Exemple] Complexe les Flamboyants', 'privee');
    insert into public.campuses (
      id, institution_id, slug, division_id, origin, label, publication, verification_state, verified_on, sign_phone
    )
    select v.id::uuid, '${INST}'::uuid, v.slug, d.id, 'admin', v.label, 'publiee', v.etat,
           case when v.etat = 'verifiee' then current_date end, v.enseigne
    from (values
      ('${SITE.plateau}', 'recette-contact-plateau', 'Plateau', 'verifiee', '${ENSEIGNE}'),
      ('${SITE.mpita}', 'recette-contact-mpita', 'Mpita', 'relevee', null)
    ) v(id, slug, label, etat, enseigne)
    cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;`);

  const personnes = {};
  for (const cle of ['ada', 'paul', 'rose']) {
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
    const c = await appel('/auth/v1/token?grant_type=password', {
      methode: 'POST',
      corps: { email: p.courriel, password: p.motDePasse },
    });
    if (c.statut !== 200) throw new Error(`Connexion de ${cle} : ${c.statut}`);
    p.jeton = c.json.access_token;
    personnes[cle] = p;
  }
  const { ada, paul, rose } = personnes;
  sql(`insert into prive.admins (id) values ('${ada.id}');`);

  const inviter = async (personne, site, role, fonction, delegation = false) => {
    const i = await rpc(
      'invite_school_member',
      {
        p_institution: INST,
        p_campus: site,
        p_scope: 'site',
        p_role: role,
        p_email: personne.courriel,
        p_channel: 'appel',
        p_verified_at: new Date(Date.now() - 3_600_000).toISOString(),
        p_function: fonction,
        p_origin: 'https://essai.ntanova.com',
        p_can_authorize_public_phone: delegation,
      },
      ada.jeton,
    );
    if (i.statut !== 200) throw new Error(`Invitation : ${i.statut} ${i.texte}`);
    const a = await rpc(
      'accept_my_school_invitation',
      { p_invitation: i.json[0].invitation_id },
      personne.jeton,
    );
    if (a.statut !== 200) throw new Error(`Acceptation : ${a.statut} ${a.texte}`);
    return a.json[0].membership_id;
  };
  await inviter(paul, SITE.plateau, 'responsable', 'Directeur du site');
  const mandatRose = await inviter(rose, SITE.mpita, 'tient_la_page', 'Secrétaire', false);

  // Enregistrer le numéro initial A et une date 2026-2027 sur Plateau via les RPC admin existantes.
  const initTel = await rpc(
    'set_school_public_contact',
    {
      p_campus: SITE.plateau,
      p_phone: TEL_A,
      p_agreed_on: '2026-11-10',
      p_role: 'directeur',
      p_channel: 'appel',
    },
    ada.jeton,
  );
  if (initTel.statut >= 300) throw new Error(`Init tel A : ${initTel.statut} ${initTel.texte}`);
  const initDate = await rpc(
    'set_campus_enrollment_deadline',
    {
      p_campus: SITE.plateau,
      p_deadline_id: null,
      p_school_year: '2026-2027',
      p_deadline: '2026-12-30',
      p_declared_on: '2026-11-10',
    },
    ada.jeton,
  );
  if (initDate.statut >= 300) throw new Error(`Init date : ${initDate.statut} ${initDate.texte}`);

  // Enregistrer aussi une date déjà passée sur Mpita (2025-2026) pour éprouver l'expiration avant reconstruction,
  // et en faire un campus du supérieur avec dépôt de dossiers ouvert pour prouver la coexistence avec la date d'inscription.
  sql(`
    insert into public.campus_cycles (campus_id, cycle)
    values ('${SITE.mpita}', 'superieur')
    on conflict do nothing;
    insert into public.campus_admissions (campus_id, school_year, documents, where_to_apply, on_site_only, declared_on)
    values ('${SITE.mpita}', '2026-2027', array['Relevé de notes du bac'], 'Au secrétariat du site', true, current_date - 5);
    insert into public.campus_admission_steps (campus_id, school_year, step, starts_on, ends_on)
    values ('${SITE.mpita}', '2026-2027', 'dossiers', current_date - 5, current_date + 15);
    insert into public.campus_enrollment_deadlines (campus_id, school_year, deadline, declared_on)
    values ('${SITE.mpita}', '2025-2026', current_date - 5, current_date - 30);
  `);

  sql(`update prive.reglages_vitrine set origine_publique = '${ORIGINE}'`);
  const chemin = (site) =>
    sql(
      `select '/ecoles/' || slug || '-' || public_number || '/' from public.campuses where id = '${site}'`,
    );
  const url = (site) => `${ORIGINE}${chemin(site)}`;
  const revContact = (site) =>
    sql(
      `select revision from prive.revisions_contact where campus_id = '${site}' order by ordre desc limit 1`,
    );
  const statutDe = (id) => sql(`select status from prive.page_proposals where id = '${id}'`);
  const versionDe = (id) =>
    Number(sql(`select row_version from prive.page_proposals where id = '${id}'`));

  const google =
    /PUBLIC_GOOGLE_CLIENT_ID=(.*)/
      .exec(readFileSync(join(RACINE, '.env.example'), 'utf8'))?.[1]
      ?.trim() || 'recette.apps.googleusercontent.com';
  let n = 0;
  const construire = () => {
    n += 1;
    const sortie = join(construction, `site-${n}`);
    const b = spawnSync('pnpm', ['exec', 'astro', 'build', '--outDir', sortie], {
      cwd: RACINE,
      encoding: 'utf8',
      env: {
        ...env,
        PUBLIC_ADAPTATEUR: 'supabase',
        PUBLIC_SUPABASE_URL: S.API_URL,
        PUBLIC_SUPABASE_PUBLISHABLE_KEY: S.PUBLISHABLE_KEY,
        PUBLIC_GOOGLE_CLIENT_ID: google,
        PUBLIC_WHATSAPP: '242000000000',
        PUBLIC_ESPACE_ECOLE: 'ouvert',
      },
    });
    if (b.status !== 0)
      throw new Error(
        `Construction ${n} (code ${b.status}) :\n${(b.stderr ?? '').slice(-1200)}\n${(b.stdout ?? '').slice(-1200)}`,
      );
    return sortie;
  };
  const servir = async (sortie) => {
    await arreterServeur();
    const config = join(construction, 'wrangler.json');
    writeFileSync(
      config,
      JSON.stringify({
        name: 'ntanova-recette-contact',
        compatibility_date: '2026-10-15',
        assets: {
          directory: sortie,
          not_found_handling: '404-page',
          html_handling: 'auto-trailing-slash',
        },
      }),
    );
    let journalServeur = '';
    serveur = spawn(
      'pnpm',
      ['exec', 'wrangler', 'dev', '-c', config, '--ip', '127.0.0.1', '--port', String(PORT)],
      {
        cwd: RACINE,
        env: { ...env, WRANGLER_SEND_METRICS: 'false' },
        stdio: ['ignore', 'pipe', 'pipe'],
      },
    );
    serveur.stderr?.on('data', (d) => {
      journalServeur = (journalServeur + String(d)).slice(-1500);
    });
    for (let i = 0; i < 60; i += 1) {
      if (serveur.exitCode !== null)
        throw new Error(`Wrangler s'est arrêté (${serveur.exitCode}) : ${journalServeur}`);
      if (
        await fetch(`${ORIGINE}/`).then(
          (r) => r.ok,
          () => false,
        )
      )
        return;
      await pause(1000);
    }
    throw new Error(`Wrangler ne répond pas : ${journalServeur}`);
  };
  const lireServie = async (site) => {
    const reponse = await fetch(`${url(site)}?constat=${Date.now()}`, { cache: 'no-store' });
    const html = await reponse.text();
    const un = (attribut) => {
      const vues = [
        ...new Set(
          [...html.matchAll(new RegExp(`\\s${attribut}(?:="([^"]*)")?(?=[\\s/>])`, 'g'))].map(
            (m) => m[1] ?? '',
          ),
        ),
      ];
      return vues.length === 1 ? vues[0] : null;
    };
    const brut = un('data-contact-servi');
    let contact = null;
    if (brut !== null) {
      const m = new Map(
        brut
          .split(' ')
          .filter(Boolean)
          .map((t) => {
            const i = t.indexOf('=');
            return [t.slice(0, i), t.slice(i + 1)];
          }),
      );
      const d = (m.get('d') ?? '')
        .split(',')
        .filter(Boolean)
        .map((x) => {
          const [a, l] = x.split(':');
          return { anneeScolaire: decodeURIComponent(a), limite: l };
        });
      const vBrut = m.get('v');
      let v = undefined;
      if (vBrut !== undefined) {
        if (vBrut === '') v = null;
        else {
          const [a, l] = vBrut.split(':');
          v = { anneeScolaire: decodeURIComponent(a), limite: l };
        }
      }
      contact = {
        t: m.get('p') || null,
        e: m.get('e') || null,
        c: m.get('c') === '1',
        d,
        v,
      };
    }
    const article = /<article\b[\s\S]*?<\/article>/i.exec(html)?.[0] ?? html;
    const texteVisible = article
      .replace(/<script[\s\S]*?<\/script>/gi, ' ')
      .replace(/<style[\s\S]*?<\/style>/gi, ' ')
      .replace(/<[^>]+>/g, ' ')
      .replace(/&nbsp;/g, ' ')
      .replace(/\s+/g, ' ')
      .trim();
    return {
      statut: reponse.status,
      revision: un('data-revision-contact'),
      construiteLe: un('data-construite-le'),
      contact,
      html,
      texteVisible,
    };
  };
  const constater = async (site) => {
    const lu = await lireServie(site);
    const r = await rpc(
      'record_public_revision',
      {
        p_campus: site,
        p_rubric: 'contact',
        p_url: url(site),
        p_revision_seen: lu.revision,
        p_built_at: lu.construiteLe,
      },
      ada.jeton,
    );
    return { lu, r };
  };

  // 3. 1re construction ----------------------------------------------------------------------------------------------------
  etape(
    '3. 1re construction : Plateau sert A (Appeler + WhatsApp) et 2026-2027 ; Mpita sans numéro',
  );
  const revA = revContact(SITE.plateau);
  await servir(construire());
  const p1 = await lireServie(SITE.plateau);
  const m1 = await lireServie(SITE.mpita);
  constat(p1.statut === 200 && p1.revision === revA, 'Plateau sert la révision initiale A');
  constat(
    p1.contact?.t === TEL_A &&
      p1.contact?.e === null &&
      p1.contact?.c === true &&
      p1.contact?.d?.some((x) => x.anneeScolaire === '2026-2027' && x.limite === '2026-12-30'),
    'data-contact-servi sur Plateau porte A, masque l’enseigne différente tant que A est public, et porte 2026-2027',
  );
  constat(
    p1.html.includes(`href="tel:+${TEL_A}"`) && p1.html.includes(`https://wa.me/${TEL_A}`),
    'Page famille Plateau : liens Appeler (+A) et WhatsApp (+A) présents',
  );
  constat(
    !m1.html.includes('href="tel:+') && m1.contact?.t === null && m1.contact?.c === false,
    'Page famille Mpita (non confirmée, sans numéro) : aucun lien Appeler',
  );

  // 4. Droits par site sur la vraie API ------------------------------------------------------------------------------------
  etape(
    '4. Isolement d’un mandat limité à un site (Paul sur Plateau ne peut rien lire ni proposer sur Mpita)',
  );
  constat(
    code(await rpc('my_campus_contact', { p_campus: SITE.mpita }, paul.jeton)) === '42501',
    'my_campus_contact(Mpita) refusé (42501) pour Paul (mandaté sur Plateau seul)',
  );
  constat(
    code(
      await rpc(
        'submit_page_proposal',
        {
          p_id: randomUUID(),
          p_campus: SITE.mpita,
          p_rubric: 'contact',
          p_base: { public_phone: null, agreed_on: null, deadlines: [] },
          p_proposed: {
            phone_change: { phone: TEL_B, consent: true },
            deadline_changes: [],
          },
        },
        paul.jeton,
      ),
    ) === '42501',
    'submit_page_proposal(Mpita) refusé (42501) pour Paul',
  );

  // 5. Proposition B + date 2027-2028, idempotence après coupure, et proposition sur page non confirmée --------------------
  etape(
    '5. Propositions (B + date 2027-2028 sur Plateau, numéro sur Mpita non confirmée) et rejeu sans doublon',
  );
  const luPlateau = await rpc('my_campus_contact', { p_campus: SITE.plateau }, paul.jeton);
  constat(
    luPlateau.statut === 200 &&
      luPlateau.json?.[0]?.public_phone === TEL_A &&
      luPlateau.json?.[0]?.signboard_phone === ENSEIGNE &&
      luPlateau.json?.[0]?.confirmed === true,
    'my_campus_contact(Plateau) rend A, l’enseigne en repli et la confirmation',
  );
  const idPropPlateau = randomUUID();
  // Deux dates valides sans retirer la première (2026-2027 reste en place, 2027-2028 s'ajoute).
  const payloadPlateau = {
    p_id: idPropPlateau,
    p_campus: SITE.plateau,
    p_rubric: 'contact',
    p_base: luPlateau.json[0].base,
    p_proposed: {
      phone_change: { phone: TEL_B, consent: true },
      deadline_changes: [{ school_year: '2027-2028', deadline: '2027-09-30' }],
    },
  };
  const envoi1 = await rpc('submit_page_proposal', payloadPlateau, paul.jeton);
  const envoi2 = await rpc('submit_page_proposal', payloadPlateau, paul.jeton);
  constat(
    envoi1.statut === 200 && envoi1.json?.[0]?.replayed === false,
    '1er envoi Plateau accepté en file de relecture',
  );
  constat(
    envoi2.statut === 200 &&
      envoi2.json?.[0]?.replayed === true &&
      envoi2.json?.[0]?.proposal_id === idPropPlateau,
    'Rejeu du même UUID après coupure : replayed = true, aucun doublon',
  );
  constat(
    Number(
      sql(
        `select count(*) from prive.page_proposals where campus_id = '${SITE.plateau}' and rubric = 'contact'`,
      ),
    ) === 1,
    'Une seule ligne en base pour la proposition rejouée',
  );

  const luMpita = await rpc('my_campus_contact', { p_campus: SITE.mpita }, rose.jeton);
  constat(
    luMpita.statut === 200 && luMpita.json[0].can_authorize_public_phone === false,
    'Rose (tient_la_page sans délégation sur Mpita) lit can_authorize_public_phone = false',
  );
  const refusTelSansDeleg = await rpc(
    'submit_page_proposal',
    {
      p_id: randomUUID(),
      p_campus: SITE.mpita,
      p_rubric: 'contact',
      p_base: luMpita.json[0].base,
      p_proposed: {
        phone_change: { phone: TEL_MPITA, consent: true },
        deadline_changes: [],
      },
    },
    rose.jeton,
  );
  constat(
    refusTelSansDeleg.statut === 403 && refusTelSansDeleg.json?.code === '42501',
    'Rose sans délégation est refusée (42501) pour proposer un numéro public',
  );
  const idDateSeule = randomUUID();
  const envoiDateSeule = await rpc(
    'submit_page_proposal',
    {
      p_id: idDateSeule,
      p_campus: SITE.mpita,
      p_rubric: 'contact',
      p_base: luMpita.json[0].base,
      p_proposed: {
        phone_change: null,
        deadline_changes: [{ school_year: '2028-2029', deadline: '2028-09-30' }],
      },
    },
    rose.jeton,
  );
  constat(
    envoiDateSeule.statut === 200,
    'Rose sans délégation peut proposer une date limite d’inscription seule',
  );
  await rpc(
    'withdraw_page_proposal',
    { p_id: idDateSeule, p_row_version: versionDe(idDateSeule) },
    rose.jeton,
  );
  const deleg = await rpc(
    'set_school_membership_phone_delegation',
    {
      p_membership: mandatRose,
      p_allowed: true,
      p_reason: 'Délégation vérifiée par téléphone auprès de la direction',
    },
    ada.jeton,
  );
  constat(
    deleg.statut === 204 || deleg.statut === 200,
    'NTanova accorde la délégation explicite sur le numéro public à Rose',
  );
  const luMpitaApresDeleg = await rpc('my_campus_contact', { p_campus: SITE.mpita }, rose.jeton);
  constat(
    luMpitaApresDeleg.statut === 200 &&
      luMpitaApresDeleg.json[0].can_authorize_public_phone === true,
    'Après délégation, my_campus_contact rend can_authorize_public_phone = true pour Rose',
  );
  const idPropMpita = randomUUID();
  const envoiMpita = await rpc(
    'submit_page_proposal',
    {
      p_id: idPropMpita,
      p_campus: SITE.mpita,
      p_rubric: 'contact',
      p_base: luMpitaApresDeleg.json[0].base,
      p_proposed: {
        phone_change: { phone: TEL_MPITA, consent: true },
        deadline_changes: [{ school_year: '2027-2028', deadline: '2027-09-30' }],
      },
    },
    rose.jeton,
  );
  constat(
    envoiMpita.statut === 200,
    'Proposition sur site non confirmé (Mpita) reçue après délégation explicite',
  );

  // 6. Relecture et acceptation par NTanova --------------------------------------------------------------------------------
  etape('6. Relecture NTanova et acceptation (accords privés + historique des dates tracés)');
  const file = await rpc('admin_page_proposals', { p_view: 'a_traiter' }, ada.jeton);
  const lignePlateau = file.json?.find((x) => x.proposal_id === idPropPlateau);
  constat(
    file.statut === 200 &&
      lignePlateau?.rubric === 'contact' &&
      lignePlateau?.signboard_phone === ENSEIGNE &&
      lignePlateau?.campus_confirmed === true,
    'admin_page_proposals expose le contact actuel, l’enseigne et le statut confirmé',
  );
  const decPlateau = await rpc(
    'decide_page_proposal',
    {
      p_id: idPropPlateau,
      p_row_version: versionDe(idPropPlateau),
      p_decision: 'accepter',
      p_message: null,
    },
    ada.jeton,
  );
  const decMpita = await rpc(
    'decide_page_proposal',
    {
      p_id: idPropMpita,
      p_row_version: versionDe(idPropMpita),
      p_decision: 'accepter',
      p_message: null,
    },
    ada.jeton,
  );
  constat(
    decPlateau.statut === 200 && statutDe(idPropPlateau) === 'acceptee',
    'Proposition Plateau acceptée (statut acceptee)',
  );
  constat(
    decMpita.statut === 200 && statutDe(idPropMpita) === 'acceptee',
    'Proposition Mpita acceptée (statut acceptee)',
  );
  constat(
    sql(
      `select channel || '|' || school_role || '|' || verified_function from prive.public_contact_agreements where proposal_id = '${idPropPlateau}'`,
    ) === 'espace_ecole|responsable|Directeur du site' &&
      sql(
        `select channel || '|' || school_role || '|' || verified_function from prive.public_contact_agreements where proposal_id = '${idPropMpita}'`,
      ) === 'espace_ecole|tient_la_page|Secrétaire',
    'Accords datés tracés dans prive.public_contact_agreements (responsable sur Plateau et déléguée sur Mpita)',
  );
  constat(
    sql(
      `select (after_data ->> 'school_year') || '|' || (after_data ->> 'deadline') from prive.campus_enrollment_history where proposal_id = '${idPropPlateau}' and action = 'ajout'`,
    ) === '2027-2028|2027-09-30',
    'Date limite 2027-2028 tracée dans prive.campus_enrollment_history',
  );

  // 7. Avant reconstruction : A est encore servi alors que B est accepté ---------------------------------------------------
  etape(
    '7. Avant reconstruction : Plateau sert toujours A, le constat laisse la proposition acceptée',
  );
  const revB = revContact(SITE.plateau);
  constat(revB !== revA, 'La révision contact du catalogue a changé après acceptation');
  const { lu: avant, r: constatAvant } = await constater(SITE.plateau);
  constat(
    avant.revision === revA &&
      avant.contact?.t === TEL_A &&
      avant.html.includes(`href="tel:+${TEL_A}"`) &&
      !avant.html.includes(`href="tel:+${TEL_B}"`),
    'Avant reconstruction, la page publique sert encore l’ancien numéro A (et pas B)',
  );
  constat(
    constatAvant.statut === 200 && statutDe(idPropPlateau) === 'acceptee',
    'record_public_revision sur la révision A laisse la proposition en attente (acceptee)',
  );

  // 8. 2e construction : Plateau avec deux dates valides (seule la 1re est visible) ; Mpita avec 1re date expirée ----------
  etape(
    '8. 2e construction : deux dates valides sur Plateau (seule la 1re visible), 1re date expirée sur Mpita (la 2e visible, sans WhatsApp)',
  );
  await servir(construire());
  const { lu: apresP, r: constatApresP } = await constater(SITE.plateau);
  constat(
    apresP.revision === revB &&
      apresP.contact?.t === TEL_B &&
      apresP.contact?.d?.length === 2 &&
      apresP.contact?.d?.some(
        (x) => x.anneeScolaire === '2026-2027' && x.limite === '2026-12-30',
      ) &&
      apresP.contact?.d?.some(
        (x) => x.anneeScolaire === '2027-2028' && x.limite === '2027-09-30',
      ) &&
      apresP.contact?.v?.anneeScolaire === '2026-2027' &&
      apresP.contact?.v?.limite === '2026-12-30' &&
      apresP.html.includes(`href="tel:+${TEL_B}"`) &&
      apresP.html.includes(`https://wa.me/${TEL_B}`),
    'Plateau reconstruite : révision B, liens Appeler/WhatsApp (+B), deux dates enregistrées et v=2026-2027:2026-12-30',
  );
  constat(
    apresP.texteVisible.includes('30 décembre 2026') &&
      !apresP.texteVisible.includes('30 septembre 2027'),
    'Texte visible de Plateau (2 dates valides) : seule la 1re échéance (30 décembre 2026) paraît, pas la 2e',
  );
  constat(
    constatApresP.statut === 200 && statutDe(idPropPlateau) === 'en_ligne',
    'record_public_revision sur la révision B passe Plateau à en_ligne',
  );

  const { lu: apresM, r: constatApresM } = await constater(SITE.mpita);
  constat(
    apresM.contact?.t === TEL_MPITA &&
      apresM.contact?.d?.some((x) => x.anneeScolaire === '2025-2026') &&
      apresM.contact?.d?.some(
        (x) => x.anneeScolaire === '2027-2028' && x.limite === '2027-09-30',
      ) &&
      apresM.contact?.v?.anneeScolaire === '2027-2028' &&
      apresM.contact?.v?.limite === '2027-09-30' &&
      apresM.html.includes(`href="tel:+${TEL_MPITA}"`) &&
      !apresM.html.includes(`https://wa.me/${TEL_MPITA}`),
    'Mpita (non confirmée) : Appeler (+Mpita) SANS WhatsApp, attributs HTML complets et v=2027-2028:2027-09-30',
  );
  constat(
    apresM.texteVisible.includes('30 septembre 2027') && !apresM.texteVisible.includes('2025-2026'),
    'Texte visible de Mpita (1re date expirée avant reconstruction) : la 2e échéance (30 septembre 2027) paraît seule',
  );
  const carteContactM =
    /<div class="carte-contact"[\s\S]*?<\/div>\s*<\/section>/i.exec(apresM.html)?.[0] ?? '';
  constat(
    carteContactM.includes('Dépôt des dossiers jusqu’au') &&
      carteContactM.includes('href="#admission"') &&
      carteContactM.includes('Inscriptions jusqu’au 30 septembre 2027') &&
      carteContactM.includes('Année 2027-2028') &&
      apresM.html.includes('aria-label="Dossiers ouverts"') &&
      apresM.html.includes('aria-label="Inscriptions"'),
    'Mpita (supérieur, dossiers ouverts + date limite d’inscription) : les deux alertes coexistent dans « À savoir » (1 280 px) et en blocs dédiés (375 px)',
  );
  constat(
    constatApresM.statut === 200 && statutDe(idPropMpita) === 'en_ligne',
    'record_public_revision sur Mpita (non confirmée, 1re date expirée) passe la proposition à en_ligne',
  );

  // 8 bis. Expiration de la 1re date de Plateau : même HTML avant reconstruction garde le 30 déc, puis bascule après reconstruction
  etape(
    '8 bis. Expiration de la 1re date de Plateau : le HTML figé garde 2026-12-30 avant reconstruction, puis bascule sur 2027-09-30 après reconstruction',
  );
  sql(`
    update public.campus_enrollment_deadlines
    set deadline = current_date - 1
    where campus_id = '${SITE.plateau}' and school_year = '2026-2027';
  `);
  const pAvantRebuild = await lireServie(SITE.plateau);
  constat(
    pAvantRebuild.contact?.v?.anneeScolaire === '2026-2027' &&
      pAvantRebuild.contact?.v?.limite === '2026-12-30' &&
      pAvantRebuild.texteVisible.includes('30 décembre 2026') &&
      !pAvantRebuild.texteVisible.includes('30 septembre 2027'),
    'Avant reconstruction, le HTML statique servi garde v=2026-2027:2026-12-30 et affiche toujours le 30 décembre 2026',
  );
  const revExpire = revContact(SITE.plateau);
  await servir(construire());
  const pExpire = await lireServie(SITE.plateau);
  constat(
    pExpire.revision === revExpire &&
      pExpire.contact?.d?.length === 2 &&
      pExpire.contact?.v?.anneeScolaire === '2027-2028' &&
      pExpire.contact?.v?.limite === '2027-09-30' &&
      pExpire.texteVisible.includes('30 septembre 2027') &&
      !pExpire.texteVisible.includes('30 décembre 2026'),
    'Après vraie reconstruction, v= bascule sur 2027-2028:2027-09-30 et le texte visible de Plateau passe au 30 septembre 2027',
  );

  // 9. Retrait du contact public sur Plateau : repli sur l'enseigne --------------------------------------------------------
  etape(
    '9. Retrait du contact public sur Plateau : repli sur l’enseigne (Appeler seul, plus de WhatsApp)',
  );
  const luAvantRetrait = await rpc('my_campus_contact', { p_campus: SITE.plateau }, paul.jeton);
  const idRetrait = randomUUID();
  const envoiRetrait = await rpc(
    'submit_page_proposal',
    {
      p_id: idRetrait,
      p_campus: SITE.plateau,
      p_rubric: 'contact',
      p_base: luAvantRetrait.json[0].base,
      p_proposed: {
        phone_change: { phone: null, consent: false },
        deadline_changes: [],
      },
    },
    paul.jeton,
  );
  constat(envoiRetrait.statut === 200, 'Proposition de retrait envoyée');
  const decRetrait = await rpc(
    'decide_page_proposal',
    {
      p_id: idRetrait,
      p_row_version: versionDe(idRetrait),
      p_decision: 'accepter',
      p_message: null,
    },
    ada.jeton,
  );
  constat(decRetrait.statut === 200, 'Retrait accepté par NTanova');

  await servir(construire());
  const { lu: apresRetrait, r: constatRetrait } = await constater(SITE.plateau);
  constat(
    apresRetrait.contact?.t === null &&
      apresRetrait.contact?.e === ENSEIGNE &&
      apresRetrait.html.includes(`href="tel:+${ENSEIGNE}"`) &&
      !apresRetrait.html.includes(`href="tel:+${TEL_B}"`) &&
      !apresRetrait.html.includes(`https://wa.me/${TEL_B}`) &&
      !apresRetrait.html.includes(`https://wa.me/${ENSEIGNE}`),
    'Après retrait et reconstruction, Plateau se replie sur Appeler (enseigne) et retire WhatsApp',
  );
  constat(
    constatRetrait.statut === 200 && statutDe(idRetrait) === 'en_ligne',
    'record_public_revision constate le retrait en ligne',
  );
} finally {
  etape('10. Arrêt et effacement de la pile éphémère');
  await arreterServeur();
  rmSync(construction, { recursive: true, force: true });
  try {
    console.log(pile('arreter', 'source'));
  } catch (e) {
    console.error(e instanceof Error ? e.message : String(e));
    echecs += 1;
  }
  if (verrouille) {
    try {
      console.log(pile('liberer'));
    } catch (e) {
      console.error(e instanceof Error ? e.message : String(e));
      echecs += 1;
    }
  }
}

console.log(
  `\n${total - echecs} / ${total} constats vérifiés (Contact et inscriptions, vraie API)`,
);
process.exit(echecs ? 1 : 0);
