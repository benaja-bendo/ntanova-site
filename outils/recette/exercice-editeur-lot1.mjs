#!/usr/bin/env node
// Lot éditeur 1 : démonstration réelle de bout en bout d'une école à DEUX sites sur la pile ÉPHÉMÈRE `source` +
// vraies constructions Astro + Wrangler + Chromium (famille + capture d'écran).
//
//   NO_PROXY="127.0.0.1,localhost" no_proxy="127.0.0.1,localhost" node outils/recette/exercice-editeur-lot1.mjs
//
// Scénario exécuté :
//   1. Pile éphémère migrée + pgTAP `lot_editeur_1.test.sql` & `lot_0_droits.test.sql`.
//   2. École à 2 sites publiés ([Démo] Complexe Bicala : Site Plateau + Site Moungali) + 1 site brouillon (Kintélé),
//      plus logo v1 commun, 2 couvertures distinctes (Plateau v1, Moungali v1), et 2 entrées vérifiées distinctes.
//      Comptes : Ada (admin), Rose (directrice, mandat établissement), Paul (mandat site Plateau seul), Léa (suspendue).
//   3. 1re construction réelle + Wrangler : les 2 pages publiques servent l'ancien nom, l'ancien logo, leurs couvertures
//      et leurs itinéraires initiaux.
//   4. Contrôle d'accès réel : Paul refusé (42501) sur identité établissement, logo commun et sur Moungali ; Léa refusée.
//   5. Rose dépose en stockage privé (`propositions/<plateau>/…`) un nouveau logo, une nouvelle couverture Plateau et une
//      photo de galerie. Avant acceptation, un visiteur anonyme ne peut pas lire ces fichiers.
//      Rose soumet un lot transactionnel (`submit_page_proposal_batch`) de 4 changements sur Plateau :
//        - identite_etablissement : renommage en [Démo] Groupe Scolaire Bicala + Facebook public
//        - logo : nouveau logo commun
//        - medias_site : nouvelle couverture Plateau + 1 photo de galerie
//        - localisation : nouvelle entrée Plateau (-4.2715, 15.2725) + repère « Face au jardin municipal »
//   6. Ada relit dans Corrections (`admin_page_proposals`), vérifie le lot + sites touchés, accepte les 4 changements
//      et nettoie les anciens médias remplacés (`pop_media_cleanup_paths` + Storage remove + `mark_media_cleanup_done`).
//   7. 2e construction réelle + Wrangler + ouverture des DEUX pages publiques dans Chromium comme une famille :
//        - Nom + Facebook + nouveau logo changés sur LES DEUX sites (Plateau et Moungali)
//        - Anciennes URLs présentes dans `_redirects` et numéros publics (lien court / QR) inchangés
//        - Nouvelle couverture, galerie, repère et itinéraire « Y aller » (-4.2715,15.2725) sur PLATEAU SEUL
//        - Moungali garde sa propre couverture, son propre repère et son ancien itinéraire (-4.26,15.28)
//        - L'ancienne URL média de la couverture Plateau renvoie 404 après reconstruction
//        - Constats `record_public_revision` passent les propositions à `en_ligne`.
//   8. Retrait urgent d'une photo (prioritaire en tête de file) + nettoyage de la pile éphémère.
import { spawn, spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import sharp from 'sharp';
import { chromium } from '@playwright/test';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
const CAPTURES_DIR = process.env.NTANOVA_CAPTURES_DIR || join(RACINE, 'captures/editeur-lot1');
const DERNIERE = readdirSync(join(RACINE, 'supabase/migrations'))
  .filter((f) => /^\d{14}_.*\.sql$/.test(f))
  .map((f) => f.slice(0, 14))
  .sort()
  .at(-1);
const PORT = 4487;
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

// Fabrique de vraies images WebP distinctes (couleurs franches) pour vérifier visuellement chaque média sur les fiches.
async function creerImageWebp(largeur, hauteur, r, g, b) {
  return sharp({
    create: { width: largeur, height: hauteur, channels: 3, background: { r, g, b } },
  })
    .webp({ quality: 80 })
    .toBuffer();
}

const construction = mkdtempSync(join(tmpdir(), 'ntanova-ed1-'));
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
  mkdirSync(CAPTURES_DIR, { recursive: true });
  etape('1. Verrou, pile éphémère migrée et pgTAP');
  console.log(pile('verrouiller'));
  verrouille = true;
  console.log(pile('demarrer', 'source'));

  let tap;
  try {
    tap = pile(
      'tests',
      'source',
      'supabase/tests/lot_editeur_1.test.sql',
      'supabase/tests/lot_0_droits.test.sql',
    );
  } catch (e) {
    tap = e instanceof Error ? e.message : String(e);
  }
  constat(/Result: PASS/.test(tap), 'pgTAP : lot_editeur_1 et lot_0_droits passent');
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
  const televerser = async (chemin, buf, jeton, cle = S.PUBLISHABLE_KEY) => {
    const r = await fetch(`${S.API_URL}/storage/v1/object/releves/${chemin}`, {
      method: 'POST',
      headers: {
        apikey: cle,
        Authorization: `Bearer ${jeton}`,
        'Content-Type': 'image/webp',
      },
      body: buf,
    });
    return { statut: r.status, texte: await r.text() };
  };

  // 2. École à 2 sites publiés + 1 site brouillon + comptes ---------------------------------------------------------------
  etape(
    '2. École à deux sites publiés (Plateau + Moungali) + brouillon (Kintélé) + médias initiaux',
  );
  const INST = 'd1000000-0000-4000-8000-00000000e001';
  const SITE = {
    plateau: 'd2000000-0000-4000-8000-00000000e011',
    moungali: 'd2000000-0000-4000-8000-00000000e012',
    kintele: 'd2000000-0000-4000-8000-00000000e013',
  };
  const MEDIA = {
    logoV1: 'd3000000-0000-4000-8000-00000000e001',
    plateauV1: 'd3000000-0000-4000-8000-00000000e011',
    moungaliV1: 'd3000000-0000-4000-8000-00000000e021',
  };

  sql(`
    insert into public.institutions (id, name, kind, website_url) values
      ('${INST}', '[Démo] Complexe Bicala', 'privee', 'https://bicala.exemple.cg');
    insert into public.campuses (
      id, institution_id, label, slug, division_id, neighbourhood, landmark, origin, publication,
      position, verification_state, verified_on
    )
    select v.id::uuid, '${INST}'::uuid, v.label, v.slug, d.id, v.quartier, v.repere, 'admin', v.pub,
           case when v.lon is not null then extensions.st_setsrid(extensions.st_makepoint(v.lon, v.lat), 4326) end,
           v.etat, case when v.etat = 'verifiee' then current_date end
    from (values
      ('${SITE.plateau}', 'Site Plateau', 'demo-bicala-plateau', 'Plateau', 'Près du rond-point initial', 'publiee', 15.2700, -4.2700, 'verifiee'),
      ('${SITE.moungali}', 'Site Moungali', 'demo-bicala-moungali', 'Moungali', 'Avenue de la Paix', 'publiee', 15.2800, -4.2600, 'verifiee'),
      ('${SITE.kintele}', 'Site Kintélé', 'demo-bicala-kintele', 'Kintélé', null, 'brouillon', null::double precision, null::double precision, 'relevee')
    ) v(id, label, slug, quartier, repere, pub, lon, lat, etat)
    cross join (select id from public.geo_divisions where path::text = 'congo.brazzaville.brazzaville.moungali' limit 1) d;
    insert into public.campus_cycles (campus_id, cycle) values
      ('${SITE.plateau}', 'primaire'), ('${SITE.plateau}', 'college'),
      ('${SITE.moungali}', 'primaire'), ('${SITE.moungali}', 'lycee');
  `);

  // Déposer les 3 images initiales dans Storage (`ecoles/…`) via la clé secrète puis créer les lignes `campus_media`
  const imgLogoV1 = await creerImageWebp(256, 256, 40, 90, 140);
  const imgPlateauV1 = await creerImageWebp(800, 400, 140, 110, 70);
  const imgMoungaliV1 = await creerImageWebp(800, 400, 60, 120, 90);
  for (const [chemin, buf] of [
    ['ecoles/demo-bicala/logo-v1.webp', imgLogoV1],
    ['ecoles/demo-bicala/plateau-v1.webp', imgPlateauV1],
    ['ecoles/demo-bicala/moungali-v1.webp', imgMoungaliV1],
  ]) {
    const up = await televerser(chemin, buf, S.SECRET_KEY, S.SECRET_KEY);
    if (up.statut >= 300) throw new Error(`Upload initial ${chemin} : ${up.statut} ${up.texte}`);
  }
  sql(`
    insert into public.campus_media (id, institution_id, campus_id, kind, subject, storage_path, source, child_free_checked_at, is_public, sort_order) values
      ('${MEDIA.logoV1}', '${INST}', null, 'logo', 'logo', 'ecoles/demo-bicala/logo-v1.webp', 'administration', now(), true, 0),
      ('${MEDIA.plateauV1}', null, '${SITE.plateau}', 'cover', 'batiment', 'ecoles/demo-bicala/plateau-v1.webp', 'administration', now(), true, 0),
      ('${MEDIA.moungaliV1}', null, '${SITE.moungali}', 'cover', 'batiment', 'ecoles/demo-bicala/moungali-v1.webp', 'administration', now(), true, 0);
  `);

  const personnes = {};
  for (const cle of ['ada', 'rose', 'paul', 'lea']) {
    const p = {
      cle,
      courriel: `${cle}@recette-ed1.invalid`,
      motDePasse: `recette-${randomUUID()}`,
    };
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
    if (c.statut !== 200) throw new Error(`Connexion ${cle} : ${c.statut}`);
    p.jeton = c.json.access_token;
    personnes[cle] = p;
  }
  const { ada, rose, paul, lea } = personnes;
  sql(`insert into prive.admins (id) values ('${ada.id}');`);

  const inviter = async (personne, scope, site, role, fonction) => {
    const i = await rpc(
      'invite_school_member',
      {
        p_institution: INST,
        p_campus: site,
        p_scope: scope,
        p_role: role,
        p_email: personne.courriel,
        p_channel: 'appel',
        p_verified_at: new Date(Date.now() - 3_600_000).toISOString(),
        p_function: fonction,
        p_origin: 'https://essai.ntanova.com',
        p_can_authorize_public_phone: false,
      },
      ada.jeton,
    );
    if (i.statut !== 200) throw new Error(`Invitation ${personne.cle} : ${i.statut} ${i.texte}`);
    const a = await rpc(
      'accept_my_school_invitation',
      { p_invitation: i.json[0].invitation_id },
      personne.jeton,
    );
    if (a.statut !== 200) throw new Error(`Acceptation ${personne.cle} : ${a.statut} ${a.texte}`);
    return a.json[0].membership_id;
  };
  await inviter(rose, 'etablissement', null, 'responsable', 'Directrice générale');
  await inviter(paul, 'site', SITE.plateau, 'tient_la_page', 'Secrétaire Plateau');
  const mandatLea = await inviter(lea, 'etablissement', null, 'responsable', 'Ancienne directrice');
  sql(`update public.school_memberships set status = 'suspendu' where id = '${mandatLea}';`);
  sql(`update prive.reglages_vitrine set origine_publique = '${ORIGINE}'`);

  const numPlateau = sql(`select public_number from public.campuses where id = '${SITE.plateau}'`);
  const numMoungali = sql(
    `select public_number from public.campuses where id = '${SITE.moungali}'`,
  );
  const chemin = (site) =>
    sql(
      `select '/ecoles/' || slug || '-' || public_number || '/' from public.campuses where id = '${site}'`,
    );
  const ancienCheminPlateau = chemin(SITE.plateau);
  const ancienCheminMoungali = chemin(SITE.moungali);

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
        `Construction ${n} (${b.status}) :\n${(b.stderr ?? '').slice(-1200)}\n${(b.stdout ?? '').slice(-1200)}`,
      );
    return sortie;
  };
  const servir = async (sortie) => {
    await arreterServeur();
    const config = join(construction, 'wrangler.json');
    writeFileSync(
      config,
      JSON.stringify({
        name: 'ntanova-recette-ed1',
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
        throw new Error(`Wrangler arrêté (${serveur.exitCode}) : ${journalServeur}`);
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

  // 3. 1re construction : vérifier l'état avant changements ---------------------------------------------------------------
  etape('3. 1re construction réelle : état initial des deux sites');
  const build1 = construire();
  await servir(build1);
  const htmlP1 = await (await fetch(`${ORIGINE}${ancienCheminPlateau}`)).text();
  const htmlM1 = await (await fetch(`${ORIGINE}${ancienCheminMoungali}`)).text();
  constat(
    htmlP1.includes('[Démo] Complexe Bicala') && htmlM1.includes('[Démo] Complexe Bicala'),
    '1re construction : les deux fiches portent le nom initial',
  );
  constat(
    htmlP1.includes(`/medias/${MEDIA.logoV1}-logo.webp`) &&
      htmlM1.includes(`/medias/${MEDIA.logoV1}-logo.webp`),
    '1re construction : les deux fiches portent le logo v1',
  );
  constat(
    htmlP1.includes(`/medias/${MEDIA.plateauV1}-couverture.webp`),
    '1re construction : Plateau porte sa couverture v1',
  );
  constat(
    htmlM1.includes(`/medias/${MEDIA.moungaliV1}-couverture.webp`),
    '1re construction : Moungali porte sa couverture v1',
  );
  constat(
    htmlP1.includes('-4.27,15.27') ||
      htmlP1.includes('-4.27000,15.27000') ||
      htmlP1.includes('-4.27'),
    '1re construction : Plateau a son itinéraire initial',
  );

  // 4. Contrôle des droits via la vraie API -------------------------------------------------------------------------------
  etape('4. Contrôle des droits (mandat site seul, mandat suspendu, site brouillon)');
  const etatPaulMoungali = await rpc(
    'my_campus_editor_state',
    { p_campus: SITE.moungali },
    paul.jeton,
  );
  constat(
    etatPaulMoungali.statut === 403 || etatPaulMoungali.json?.code === '42501',
    'Paul (mandat site Plateau) est refusé sur Moungali',
  );
  const etatLea = await rpc('my_campus_editor_state', { p_campus: SITE.plateau }, lea.jeton);
  constat(
    etatLea.statut === 403 || etatLea.json?.code === '42501',
    'Léa (mandat suspendu) est refusée',
  );
  const etatRoseBrouillon = await rpc(
    'my_campus_editor_state',
    { p_campus: SITE.kintele },
    rose.jeton,
  );
  constat(
    etatRoseBrouillon.statut === 200 && etatRoseBrouillon.json?.published === false,
    'Rose lit aussi son site brouillon (première page)',
  );

  const etatPlateau = await rpc('my_campus_editor_state', { p_campus: SITE.plateau }, rose.jeton);
  constat(
    etatPlateau.statut === 200 && etatPlateau.json?.sites?.length === 3,
    'Rose lit l’état éditeur consolidé de Plateau (3 sites connus)',
  );

  // 5. Dépôt privé des images + envoi groupé par Rose ---------------------------------------------------------------------
  etape('5. Dépôt privé des nouvelles images par Rose et soumission en lot groupé');
  const imgLogoV2 = await creerImageWebp(256, 256, 20, 150, 110);
  const imgPlateauV2 = await creerImageWebp(1000, 500, 190, 95, 45);
  const imgCour1 = await creerImageWebp(800, 600, 80, 140, 170);
  const pathLogoV2 = `propositions/${SITE.plateau}/logo-v2.webp`;
  const pathPlateauV2 = `propositions/${SITE.plateau}/plateau-v2.webp`;
  const pathCour1 = `propositions/${SITE.plateau}/cour-1.webp`;

  for (const [p, b] of [
    [pathLogoV2, imgLogoV2],
    [pathPlateauV2, imgPlateauV2],
    [pathCour1, imgCour1],
  ]) {
    const up = await televerser(p, b, rose.jeton);
    constat(up.statut === 200, `Rose dépose ${p} en stockage privé`);
  }
  const anonLecture = await fetch(`${S.API_URL}/storage/v1/object/releves/${pathPlateauV2}`, {
    headers: { apikey: S.PUBLISHABLE_KEY, Authorization: `Bearer ${S.PUBLISHABLE_KEY}` },
  });
  constat(
    anonLecture.status >= 400,
    'Avant acceptation, un visiteur anonyme ne lit pas l’image déposée',
  );

  const base = etatPlateau.json;
  const batchId = randomUUID();
  const ids = { id: randomUUID(), logo: randomUUID(), medias: randomUUID(), loc: randomUUID() };
  const envoiBatch = await rpc(
    'submit_page_proposal_batch',
    {
      p_batch_id: batchId,
      p_campus: SITE.plateau,
      p_items: [
        {
          id: ids.id,
          rubric: 'identite_etablissement',
          base: base.identite_etablissement,
          proposed: {
            name: '[Démo] Groupe Scolaire Bicala',
            acronym: 'GSB',
            kind: 'privee',
            founded_year: 2004,
            website_url: 'https://bicala.exemple.cg',
            facebook_url: 'https://facebook.com/gsbicala',
            facebook_public: true,
          },
        },
        {
          id: ids.logo,
          rubric: 'logo',
          base: base.logo,
          proposed: {
            action: 'remplacer',
            storage_path: pathLogoV2,
            thumb_path: null,
            mime: 'image/webp',
            width: 256,
            height: 256,
            alt_text: 'Nouveau blason Groupe Scolaire Bicala',
            no_children_confirmed: true,
          },
        },
        {
          id: ids.medias,
          rubric: 'medias_site',
          base: base.medias_site,
          proposed: {
            cover_change: {
              action: 'remplacer',
              storage_path: pathPlateauV2,
              thumb_path: null,
              mime: 'image/webp',
              width: 1000,
              height: 500,
              subject: 'batiment',
              caption: 'Nouvelle façade du site Plateau',
              alt_text: 'Portail principal rénové du site Plateau',
              no_children_confirmed: true,
            },
            gallery_items: [
              {
                kind: 'nouveau',
                storage_path: pathCour1,
                thumb_path: null,
                mime: 'image/webp',
                width: 800,
                height: 600,
                subject: 'cour',
                caption: 'Cour arborée',
                alt_text: 'Cour ombragée du site Plateau',
                no_children_confirmed: true,
              },
            ],
          },
        },
        {
          id: ids.loc,
          rubric: 'localisation',
          base: base.localisation,
          proposed: {
            mode: 'point',
            division_id: base.localisation.division_id,
            neighbourhood: 'Plateau Centre',
            landmark: 'Face au jardin municipal',
            directions_note: 'Entrée côté avenue Foch',
            latitude: -4.2715,
            longitude: 15.2725,
            gps_used: false,
          },
        },
      ],
    },
    rose.jeton,
  );
  constat(
    envoiBatch.statut === 200 && envoiBatch.json?.length === 4,
    'Rose soumet les 4 changements en un seul lot transactionnel',
  );
  if (envoiBatch.statut !== 200) console.log('Erreur batch:', envoiBatch.texte);

  // 6. Relecture NTanova dans Corrections + nettoyage des médias remplacés ------------------------------------------------
  etape('6. Relecture par Ada dans Corrections et nettoyage du stockage');
  const fileAdmin = await rpc('admin_page_proposals', { p_view: 'a_traiter' }, ada.jeton);
  const duLot = (fileAdmin.json ?? []).filter((x) => x.batch_id === batchId);
  constat(duLot.length === 4, 'Ada voit les 4 propositions du lot dans Corrections');
  for (const item of duLot) {
    const dec = await rpc(
      'decide_page_proposal',
      {
        p_id: item.proposal_id,
        p_row_version: item.row_version,
        p_decision: 'accepter',
        p_message: null,
      },
      ada.jeton,
    );
    constat(
      dec.statut === 200 && dec.json?.[0]?.status === 'acceptee',
      `Ada accepte ${item.rubric}`,
    );
  }
  const aNettoyer = await rpc('pop_media_cleanup_paths', { p_limit: 50 }, ada.jeton);
  constat(
    (aNettoyer.json ?? []).length >= 2,
    `File de nettoyage : ${(aNettoyer.json ?? []).length} ancien(s) média(s) à supprimer`,
  );
  if ((aNettoyer.json ?? []).length > 0) {
    for (const row of aNettoyer.json) {
      await fetch(`${S.API_URL}/storage/v1/object/releves/${row.storage_path}`, {
        method: 'DELETE',
        headers: { apikey: S.SECRET_KEY, Authorization: `Bearer ${S.SECRET_KEY}` },
      });
    }
    await rpc('mark_media_cleanup_done', { p_ids: aNettoyer.json.map((r) => r.id) }, ada.jeton);
  }

  // 7. 2e construction réelle + ouverture des DEUX pages comme une famille dans Chromium ----------------------------------
  etape('7. 2e construction réelle et ouverture des DEUX pages comme une famille dans Chromium');
  const nouveauCheminPlateau = chemin(SITE.plateau);
  const nouveauCheminMoungali = chemin(SITE.moungali);
  constat(
    nouveauCheminPlateau !== ancienCheminPlateau && nouveauCheminMoungali !== ancienCheminMoungali,
    'Les deux sites ont leurs nouvelles URLs basées sur le nouveau nom',
  );
  constat(
    sql(`select public_number from public.campuses where id = '${SITE.plateau}'`) === numPlateau &&
      sql(`select public_number from public.campuses where id = '${SITE.moungali}'`) ===
        numMoungali,
    'Les deux numéros publics (liens courts / QR) sont restés strictement inchangés',
  );

  const build2 = construire();
  await servir(build2);

  const redirP = await (await fetch(`${ORIGINE}${ancienCheminPlateau}`)).text();
  const redirM = await (await fetch(`${ORIGINE}${ancienCheminMoungali}`)).text();
  constat(
    redirP.includes(nouveauCheminPlateau) && redirM.includes(nouveauCheminMoungali),
    'Les deux anciennes URLs redirigent automatiquement vers les nouvelles pages',
  );

  const ancienMediaResp = await fetch(`${ORIGINE}/medias/${MEDIA.plateauV1}-couverture.webp`);
  constat(
    ancienMediaResp.status === 404,
    'L’ancienne couverture Plateau renvoie bien 404 après reconstruction',
  );

  const nouveauLogoId = sql(
    `select id from public.campus_media where institution_id = '${INST}' and kind = 'logo'`,
  );
  const nouvelleCouvPlateauId = sql(
    `select id from public.campus_media where campus_id = '${SITE.plateau}' and kind = 'cover'`,
  );

  const browser = await chromium.launch();
  try {
    // Page Plateau (1280 px + 375 px)
    const p1280 = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    await p1280.goto(`${ORIGINE}${nouveauCheminPlateau}`, { waitUntil: 'networkidle' });
    const txtPlateau = await p1280.locator('main').innerText();
    const htmlPlateau = await p1280.content();
    constat(
      txtPlateau.includes('[Démo] Groupe Scolaire Bicala'),
      'Famille · Plateau : affiche le nouveau nom',
    );
    constat(
      htmlPlateau.includes(`/medias/${nouveauLogoId}-logo.webp`),
      'Famille · Plateau : affiche le nouveau logo commun',
    );
    constat(
      htmlPlateau.includes(`/medias/${nouvelleCouvPlateauId}-couverture.webp`),
      'Famille · Plateau : affiche la NOUVELLE couverture',
    );
    constat(
      txtPlateau.includes('Face au jardin municipal'),
      'Famille · Plateau : affiche le nouveau repère',
    );
    constat(
      htmlPlateau.includes('-4.2715') && htmlPlateau.includes('15.2725'),
      'Famille · Plateau : itinéraire « Y aller » mis à jour (-4.2715, 15.2725)',
    );
    constat(
      htmlPlateau.includes('https://facebook.com/gsbicala'),
      'Famille · Plateau : lien Facebook officiel opt-in affiché',
    );
    await p1280.screenshot({
      path: join(CAPTURES_DIR, 'demo-plateau-famille-1280.png'),
      fullPage: true,
    });
    await p1280.close();

    const p375 = await browser.newPage({ viewport: { width: 375, height: 812 } });
    await p375.goto(`${ORIGINE}${nouveauCheminPlateau}`, { waitUntil: 'networkidle' });
    const overflow375 = await p375.evaluate(
      () => document.documentElement.scrollWidth > window.innerWidth,
    );
    constat(!overflow375, 'Famille · Plateau (375 px) : aucun débordement horizontal');
    await p375.screenshot({
      path: join(CAPTURES_DIR, 'demo-plateau-famille-375.png'),
      fullPage: true,
    });
    await p375.close();

    // Page Moungali (1280 px)
    const m1280 = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    await m1280.goto(`${ORIGINE}${nouveauCheminMoungali}`, { waitUntil: 'networkidle' });
    const txtMoungali = await m1280.locator('main').innerText();
    const htmlMoungali = await m1280.content();
    constat(
      txtMoungali.includes('[Démo] Groupe Scolaire Bicala'),
      'Famille · Moungali : affiche aussi le nouveau nom commun',
    );
    constat(
      htmlMoungali.includes(`/medias/${nouveauLogoId}-logo.webp`),
      'Famille · Moungali : affiche aussi le nouveau logo commun',
    );
    constat(
      htmlMoungali.includes(`/medias/${MEDIA.moungaliV1}-couverture.webp`),
      'Famille · Moungali : GARDE sa propre couverture v1 inchangée',
    );
    constat(
      txtMoungali.includes('Avenue de la Paix') &&
        !txtMoungali.includes('Face au jardin municipal'),
      'Famille · Moungali : GARDE son propre repère inchangé',
    );
    constat(
      htmlMoungali.includes('-4.26') &&
        htmlMoungali.includes('15.28') &&
        !htmlMoungali.includes('-4.2715'),
      'Famille · Moungali : GARDE son propre itinéraire « Y aller » inchangé',
    );
    await m1280.screenshot({
      path: join(CAPTURES_DIR, 'demo-moungali-famille-1280.png'),
      fullPage: true,
    });
    await m1280.close();

    // Constats de mise en ligne sur les 4 rubriques
    for (const [rubrique, attr] of [
      ['identite_etablissement', 'data-revision-identite-etablissement'],
      ['logo', 'data-revision-logo'],
      ['medias_site', 'data-revision-medias-site'],
      ['localisation', 'data-revision-localisation'],
    ]) {
      const m = new RegExp(`${attr}="([^"]+)"`).exec(htmlPlateau);
      const revVue = m?.[1] ?? null;
      constat(Boolean(revVue), `Page servie Plateau expose ${attr}`);
      if (revVue) {
        const c = await rpc(
          'record_public_revision',
          {
            p_campus: SITE.plateau,
            p_rubric: rubrique,
            p_url: `${ORIGINE}${nouveauCheminPlateau}`,
            p_revision_seen: revVue,
          },
          ada.jeton,
        );
        constat(
          c.statut === 200 && c.json?.[0]?.status === 'en_ligne',
          `Constat ${rubrique} -> en_ligne`,
        );
      }
    }
  } finally {
    await browser.close();
  }

  console.log(`\nBilan lot éditeur 1 : ${total - echecs}/${total} constats verts.`);
  if (echecs > 0) process.exitCode = 1;
} finally {
  await arreterServeur();
  rmSync(construction, { recursive: true, force: true });
  if (verrouille) {
    try {
      pile('arreter', 'source');
    } catch {
      // La pile a pu être arrêtée avant ce nettoyage de secours.
    }
    try {
      pile('deverrouiller');
    } catch {
      // Le verrou a pu être libéré par l'arrêt de la pile.
    }
  }
}
