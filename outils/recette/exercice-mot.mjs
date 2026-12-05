#!/usr/bin/env node
// Lot C2-a (ticket 288) : le mot de la direction proposé depuis « Ma page ». Par la VRAIE API, sur la pile ÉPHÉMÈRE
// `source` seulement, avec des comptes et des établissements fictifs. À la main, jamais en CI ; rien sur la base partagée
// ni en ligne.
//
//   node outils/recette/exercice-mot.mjs
//
// pgTAP prouve les règles dans la base (`supabase/tests/lot_c2a_mot_propose.test.sql`, `lot_c2a_mot_concurrence.test.sql`).
// Cet exercice suit le même circuit de bout en bout, avec de vraies constructions du site servies par Wrangler :
//   1. la pile porte toutes les migrations du dépôt ; pgTAP du mot, de sa concurrence et des droits passent ;
//   2. deux établissements : les Manguiers, multisite (Plateau : publiée et confirmée par la direction ; Mpita : publiée,
//      non confirmée), avec un mot recueilli par NTanova ; les Palmiers, un seul site publié et non confirmé, sans mot ;
//   3. la première construction : Plateau sert l'ancien mot, sa révision et le mot affiché ; Mpita et les Palmiers n'en
//      servent aucun ;
//   4. un mandat de SITE (Paul, Plateau) lit le mot sans pouvoir le proposer (42501) et ne voit pas ses propositions ;
//   5. un mandat d'ÉTABLISSEMENT (Rose) propose depuis Mpita (une page non confirmée : le mot est commun) ; un second envoi
//      depuis Plateau est refusé (23505) ; l'envoi rejoué ne fait qu'une proposition ;
//   6. la file de l'administration montre le mot du catalogue et les pages de l'établissement ; NTanova accepte : l'accord
//      privé est daté du jour d'envoi à Brazzaville, au canal « espace école », avec la fonction vérifiée et le rôle du
//      mandat ;
//   7. avant toute reconstruction, la page servie montre encore l'ancien texte : le constat la laisse « acceptée » ; un
//      constat sur Mpita (non confirmée) est refusé (PT409) ;
//   8. après reconstruction, Plateau sert le nouveau texte et la révision acceptée : « en ligne » ; Mpita n'en montre aucun ;
//   9. les Palmiers, sans page confirmée : la proposition s'accepte, rien ne paraît après reconstruction, le constat est
//      refusé, elle ne passe jamais « en ligne » ;
//  10. la pile effacée.
//
// `--captures <dossier>` : photographie aussi la fiche servie de Plateau (375 et 1 280 px, Chromium de Playwright) à la
// première construction, après l'acceptation (ancien texte encore servi) et après la reconstruction (nouveau texte).
import { spawn, spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
const options = process.argv.slice(2);
const CAPTURES = options[0] === '--captures' && options[1] ? options[1] : null;
if (options.length && !CAPTURES) {
  console.error(`Option inconnue : ${options.join(' ')}.`);
  process.exit(2);
}
const DERNIERE = readdirSync(join(RACINE, 'supabase/migrations'))
  .filter((f) => /^\d{14}_.*\.sql$/.test(f))
  .map((f) => f.slice(0, 14))
  .sort()
  .at(-1);
const PORT = 4483;
const ORIGINE = `http://127.0.0.1:${PORT}`;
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
const pause = (ms) => new Promise((r) => setTimeout(r, ms));

const construction = mkdtempSync(join(tmpdir(), 'ntanova-mot-'));
let verrouille = false;
let serveur = null;
try {
  etape('Verrou et pile éphémère, avec toutes les migrations du dépôt');
  console.log(pile('verrouiller'));
  verrouille = true;
  console.log(pile('demarrer', 'source'));
  etape('pgTAP du mot, de sa concurrence et des droits, sur la pile migrée et vide');
  let tap;
  try {
    tap = pile(
      'tests',
      'source',
      'supabase/tests/lot_c2a_mot_propose.test.sql',
      'supabase/tests/lot_c2a_mot_concurrence.test.sql',
      'supabase/tests/lot_0_droits.test.sql',
    );
  } catch (e) {
    tap = e instanceof Error ? e.message : String(e);
  }
  constat(/Result: PASS/.test(tap), 'pgTAP : mot proposé, concurrence et droits passent');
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

  // 2. Deux établissements fictifs -----------------------------------------------------------------------------------------
  const E = {
    manguiers: 'a6000000-0000-4000-8000-00000000c001',
    palmiers: 'a6000000-0000-4000-8000-00000000c002',
  };
  const SITE = {
    plateau: 'b6000000-0000-4000-8000-00000000c011',
    mpita: 'b6000000-0000-4000-8000-00000000c012',
    palmiers: 'b6000000-0000-4000-8000-00000000c021',
  };
  sql(`
    insert into public.institutions (id, name, kind) values
      ('${E.manguiers}', '[Exemple] Lycée les Manguiers', 'privee'),
      ('${E.palmiers}', '[Exemple] École les Palmiers', 'privee');
    insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication, verification_state, verified_on)
    select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, 'publiee', v.etat,
           case when v.etat = 'verifiee' then current_date end
    from (values
      ('${SITE.plateau}', '${E.manguiers}', 'recette-mot-plateau', 'Plateau', 'verifiee'),
      ('${SITE.mpita}', '${E.manguiers}', 'recette-mot-mpita', 'Mpita', 'relevee'),
      ('${SITE.palmiers}', '${E.palmiers}', 'recette-mot-palmiers', null, 'relevee')
    ) v(id, inst, slug, label, etat)
    cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;`);

  const personnes = {};
  for (const cle of ['ada', 'rose', 'paul']) {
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
  const { ada, rose, paul } = personnes;
  sql(`insert into prive.admins (id) values ('${ada.id}');`);

  // Rose : responsable des deux établissements (portée établissement) ; Paul : tient la page du seul site Plateau.
  const inviter = async (personne, institution, site, role, fonction) => {
    const i = await rpc(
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
        p_origin: 'https://essai.ntanova.com',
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
  };
  await inviter(rose, E.manguiers, null, 'responsable', 'Directrice');
  await inviter(rose, E.palmiers, null, 'responsable', 'Directrice');
  await inviter(paul, E.manguiers, SITE.plateau, 'tient_la_page', 'Secrétaire');

  const ANCIEN = 'Bienvenue aux Manguiers : un mot recueilli par NTanova.';
  const saisie = await rpc(
    'set_campus_statement',
    {
      p_campus: SITE.mpita,
      p_body: ANCIEN,
      p_stated_on: '2026-11-20',
      p_role: 'directeur',
      p_channel: 'appel',
    },
    ada.jeton,
  );
  if (saisie.statut >= 300) throw new Error(`Mot recueilli : ${saisie.statut} ${saisie.texte}`);
  sql(`update prive.reglages_vitrine set origine_publique = '${ORIGINE}'`);
  const chemin = (site) =>
    sql(
      `select '/ecoles/' || slug || '-' || public_number || '/' from public.campuses where id = '${site}'`,
    );
  const url = (site) => `${ORIGINE}${chemin(site)}`;
  const revisionMot = (institution) =>
    sql(
      `select revision from prive.revisions_mot where institution_id = '${institution}' order by ordre desc limit 1`,
    );
  const statut = (id) => sql(`select status from prive.page_proposals where id = '${id}'`);
  const versionDe = (id) =>
    Number(sql(`select row_version from prive.page_proposals where id = '${id}'`));

  // Construire avec le vrai adaptateur, contre la pile ; servir par Wrangler ------------------------------------------------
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
        ...process.env,
        PUBLIC_ADAPTATEUR: 'supabase',
        PUBLIC_SUPABASE_URL: S.API_URL,
        PUBLIC_SUPABASE_PUBLISHABLE_KEY: S.PUBLISHABLE_KEY,
        PUBLIC_GOOGLE_CLIENT_ID: google,
        PUBLIC_WHATSAPP: '242000000000',
        PUBLIC_ESPACE_ECOLE: 'ouvert',
      },
    });
    if (b.status !== 0) throw new Error(`Construction : ${(b.stderr ?? '').slice(-600)}`);
    return sortie;
  };
  const servir = async (sortie) => {
    if (serveur) {
      serveur.kill();
      await new Promise((r) => serveur.once('close', r));
    }
    const config = join(construction, 'wrangler.json');
    writeFileSync(
      config,
      JSON.stringify({
        name: 'ntanova-recette-mot',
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
      ['exec', 'wrangler', 'dev', '-c', config, '--ip', '127.0.0.1', '--port', String(PORT)],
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
  // Ce que lisent l'écran « Corrections » (la révision) et « Ma page » (le mot affiché) dans la fiche servie.
  const lireServie = async (site) => {
    const reponse = await fetch(`${url(site)}?constat=${Date.now()}`, { cache: 'no-store' });
    const html = await reponse.text();
    // Comme `lireValeursServies` : un attribut vide est écrit sans valeur par Astro.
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
    const motServi = un('data-mot-servi');
    return {
      statut: reponse.status,
      revision: un('data-revision-mot'),
      construiteLe: un('data-construite-le'),
      mot: motServi === null ? undefined : motServi === '' ? null : decodeURIComponent(motServi),
      html,
    };
  };
  // La fiche servie, telle qu'une famille la voit, à 375 et 1 280 px ; le bloc du mot, s'il paraît.
  const photographier = async (site, nom) => {
    if (!CAPTURES) return;
    const { chromium } = await import('@playwright/test');
    const navigateur = await chromium.launch();
    try {
      for (const largeur of [375, 1280]) {
        const page = await navigateur.newPage({ viewport: { width: largeur, height: 900 } });
        await page.goto(`${url(site)}?capture=${Date.now()}`);
        // Le bloc du mot (`MotDirectionEcole.astro`), sinon le haut de la fiche.
        const mot = page.locator('figure.mot-direction').first();
        if (await mot.count()) {
          await mot.scrollIntoViewIfNeeded();
          await page.evaluate(() => scrollBy(0, -160));
        }
        await page.screenshot({ path: join(CAPTURES, `${nom}-${largeur}.png`) });
        await page.close();
      }
    } finally {
      await navigateur.close();
    }
  };
  const constater = async (site) => {
    const lu = await lireServie(site);
    const r = await rpc(
      'record_public_revision',
      {
        p_campus: site,
        p_rubric: 'mot',
        p_url: url(site),
        p_revision_seen: lu.revision,
        p_built_at: lu.construiteLe,
      },
      ada.jeton,
    );
    return { ...lu, r };
  };

  // 3. Première construction ---------------------------------------------------------------------------------------------
  etape('Première construction : seul Plateau (confirmée) montre l’ancien mot');
  await servir(construire());
  const rev0 = revisionMot(E.manguiers);
  const plateau0 = await lireServie(SITE.plateau);
  await photographier(SITE.plateau, '1-servie-avant');
  constat(
    plateau0.statut === 200 && plateau0.revision === rev0 && plateau0.mot === ANCIEN,
    'Plateau sert l’ancien mot, sa révision et le mot affiché',
  );
  const mpita0 = await lireServie(SITE.mpita);
  constat(
    mpita0.statut === 200 &&
      mpita0.revision === null &&
      mpita0.mot === null &&
      !mpita0.html.includes(ANCIEN),
    'Mpita (non confirmée) ne montre aucun mot ni révision du mot',
  );
  const palmiers0 = await lireServie(SITE.palmiers);
  constat(
    palmiers0.statut === 200 && palmiers0.revision === null && palmiers0.mot === null,
    'Les Palmiers ne servent aucun mot',
  );

  // 4. Un mandat de site lit, ne propose pas -------------------------------------------------------------------------------
  etape('Un mandat de site (Paul, Plateau) lit le mot sans pouvoir le proposer');
  const lecturePaul = await rpc('my_institution_statement', { p_campus: SITE.plateau }, paul.jeton);
  const lp = lecturePaul.json?.[0];
  constat(
    lecturePaul.statut === 200 &&
      lp?.body === ANCIEN &&
      lp?.can_propose === false &&
      lp?.source === 'administration',
    'Paul lit le mot de l’établissement, sa provenance (administration), sans droit de le proposer',
  );
  const envoiPaul = await rpc(
    'submit_page_proposal',
    {
      p_id: randomUUID(),
      p_campus: SITE.plateau,
      p_rubric: 'mot',
      p_base: lp?.base,
      p_proposed: { body: 'Un mot proposé par un mandat de site.' },
    },
    paul.jeton,
  );
  constat(code(envoiPaul) === '42501', 'Son envoi est refusé par la base (42501)');
  const autreSite = await rpc('my_institution_statement', { p_campus: SITE.mpita }, paul.jeton);
  constat(
    code(autreSite) === '42501',
    'Il ne lit pas la page d’un autre site de l’établissement (42501)',
  );

  // 5. Un mandat d'établissement propose ------------------------------------------------------------------------------------
  etape('Rose (portée établissement) propose depuis Mpita ; une seule proposition ouverte');
  const lecture = await rpc('my_institution_statement', { p_campus: SITE.mpita }, rose.jeton);
  const l = lecture.json?.[0];
  const pages = Object.fromEntries((l?.sites ?? []).map((s) => [s.campus_id, s.shows_statement]));
  constat(
    lecture.statut === 200 &&
      l?.can_propose === true &&
      pages[SITE.plateau] === true &&
      pages[SITE.mpita] === false,
    'Rose peut proposer ; la lecture dit les pages où le mot paraîtra (Plateau) et pas (Mpita)',
  );
  const NOUVEAU =
    'Notre lycée accueille chaque élève avec exigence et bienveillance. — La direction';
  const id = randomUUID();
  const envoi = () =>
    rpc(
      'submit_page_proposal',
      {
        p_id: id,
        p_campus: SITE.mpita,
        p_rubric: 'mot',
        p_base: l.base,
        p_proposed: { body: `  ${NOUVEAU}  ` },
      },
      rose.jeton,
    );
  const e1 = await envoi();
  const e2 = await envoi();
  constat(
    e1.statut === 200 && e1.json?.[0]?.replayed === false && e2.json?.[0]?.replayed === true,
    'L’envoi part ; rejoué, la base rend la même proposition',
  );
  const deuxieme = await rpc(
    'submit_page_proposal',
    {
      p_id: randomUUID(),
      p_campus: SITE.plateau,
      p_rubric: 'mot',
      p_base: l.base,
      p_proposed: { body: 'Un autre mot, depuis l’autre site.' },
    },
    rose.jeton,
  );
  constat(
    code(deuxieme) === '23505',
    'Un second envoi depuis Plateau est refusé (23505) : le mot est commun',
  );
  constat(
    sql(`select count(*) from prive.page_proposals where institution_id = '${E.manguiers}'`) ===
      '1',
    'Une seule proposition écrite pour l’établissement',
  );
  const suiviPaul = await rpc('my_page_proposals', { p_campus: SITE.plateau }, paul.jeton);
  constat(
    suiviPaul.statut === 200 && !(suiviPaul.json ?? []).some((p) => p.rubric === 'mot'),
    'Paul ne voit pas la proposition du mot dans son suivi',
  );

  // 6. La relecture --------------------------------------------------------------------------------------------------------
  etape('NTanova relit et accepte : l’accord privé daté du jour d’envoi');
  const file = await rpc('admin_page_proposals', { p_view: 'a_traiter' }, ada.jeton);
  const ligne = (file.json ?? []).find((p) => p.proposal_id === id);
  constat(
    ligne?.rubric === 'mot' &&
      ligne?.current_statement?.body === ANCIEN &&
      ligne?.proposed?.body === NOUVEAU &&
      (ligne?.statement_pages ?? []).length === 2 &&
      ligne?.current_revision === rev0,
    'La file montre le mot du catalogue, le texte proposé, les deux pages et la révision de l’établissement',
  );
  const acceptation = await rpc(
    'decide_page_proposal',
    { p_id: id, p_row_version: versionDe(id), p_decision: 'accepter', p_message: null },
    ada.jeton,
  );
  const rev1 = revisionMot(E.manguiers);
  constat(
    acceptation.statut === 200 &&
      statut(id) === 'acceptee' &&
      acceptation.json?.[0]?.applied_revision === rev1 &&
      rev1 !== rev0,
    'Acceptée : une nouvelle révision du mot, celle de la proposition',
  );
  constat(
    sql(
      `select concat_ws('|', a.body, a.stated_on = (p.submitted_at at time zone 'Africa/Brazzaville')::date, a.channel,
                        a.agreed_role, a.school_role, a.verified_function, a.proposal_step)
       from prive.campus_statement_agreements a join prive.page_proposals p on p.id = a.proposal_id
       where a.proposal_id = '${id}'`,
    ) === `${NOUVEAU}|t|espace_ecole|autre|responsable|Directrice|acceptation`,
    'L’accord privé : texte, jour d’envoi à Brazzaville, canal « espace école », rôle et fonction du mandat',
  );
  const lectureApres = await rpc(
    'my_institution_statement',
    { p_campus: SITE.plateau },
    rose.jeton,
  );
  constat(
    lectureApres.json?.[0]?.body === NOUVEAU && lectureApres.json?.[0]?.source === 'ecole',
    'Le catalogue porte le nouveau mot, de provenance « école »',
  );

  // 7. Avant reconstruction : l'ancien texte reste servi -------------------------------------------------------------------
  etape('Avant toute reconstruction : l’ancien texte reste servi, la correction attend');
  const c1 = await constater(SITE.plateau);
  await photographier(SITE.plateau, '2-servie-apres-acceptation');
  constat(
    c1.mot === ANCIEN && c1.revision === rev0 && c1.r.statut === 200 && statut(id) === 'acceptee',
    'Plateau sert encore l’ancien mot : le constat laisse la proposition « acceptée »',
  );
  const cMpita = await constater(SITE.mpita);
  constat(code(cMpita.r) === 'PT409', 'Un constat sur Mpita (non confirmée) est refusé (PT409)');

  // 8. Après reconstruction : le nouveau texte, « en ligne » ---------------------------------------------------------------
  etape('Après reconstruction : le nouveau texte et la révision acceptée');
  await servir(construire());
  const c2 = await constater(SITE.plateau);
  await photographier(SITE.plateau, '3-servie-apres-reconstruction');
  constat(
    c2.mot === NOUVEAU && c2.revision === rev1 && c2.r.statut === 200 && statut(id) === 'en_ligne',
    'Plateau sert le nouveau mot et la révision acceptée : « en ligne »',
  );
  const mpita2 = await lireServie(SITE.mpita);
  constat(
    mpita2.revision === null && mpita2.mot === null && !mpita2.html.includes(NOUVEAU),
    'Mpita ne montre toujours aucun mot',
  );
  const suiviRose = await rpc('my_page_proposals', { p_campus: SITE.mpita }, rose.jeton);
  constat(
    (suiviRose.json ?? []).some(
      (p) => p.proposal_id === id && p.status === 'en_ligne' && p.online_at,
    ),
    'Rose lit la proposition « en ligne », depuis le site d’envoi',
  );

  // 9. Un établissement sans page confirmée --------------------------------------------------------------------------------
  etape('Les Palmiers, sans page confirmée : acceptée sans paraître, jamais « en ligne »');
  const lp2 = (await rpc('my_institution_statement', { p_campus: SITE.palmiers }, rose.jeton))
    .json?.[0];
  const id2 = randomUUID();
  const envoi2 = await rpc(
    'submit_page_proposal',
    {
      p_id: id2,
      p_campus: SITE.palmiers,
      p_rubric: 'mot',
      p_base: lp2?.base,
      p_proposed: { body: 'Le mot des Palmiers, en attente d’une page confirmée.' },
    },
    rose.jeton,
  );
  const acceptation2 = await rpc(
    'decide_page_proposal',
    { p_id: id2, p_row_version: versionDe(id2), p_decision: 'accepter', p_message: null },
    ada.jeton,
  );
  constat(
    envoi2.statut === 200 && acceptation2.statut === 200 && statut(id2) === 'acceptee',
    'La proposition des Palmiers s’accepte',
  );
  await servir(construire());
  const c3 = await constater(SITE.palmiers);
  constat(
    c3.revision === null && c3.mot === null && !c3.html.includes('Le mot des Palmiers'),
    'Après reconstruction, la fiche des Palmiers ne montre aucun mot',
  );
  constat(
    code(c3.r) === 'PT409' && statut(id2) === 'acceptee',
    'Le constat est refusé (PT409) : la proposition ne passe pas « en ligne »',
  );
  constat(
    sql(
      `select statement_revision is null and statement_body is null from public_campuses where id = '${SITE.palmiers}'`,
    ) === 't',
    'La projection publique ne donne ni le mot ni sa révision pour une page non confirmée',
  );
} catch (e) {
  echecs += 1;
  console.error(e instanceof Error ? e.message : e);
} finally {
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
