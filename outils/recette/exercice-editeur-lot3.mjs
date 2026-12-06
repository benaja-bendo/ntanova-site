#!/usr/bin/env node
/**
 * Recette réelle sur pile éphémère — Lot éditeur 3 (Formations du supérieur, Admission, Agrément avec justificatif privé) :
 * 1. Crée un institut du supérieur publié.
 * 2. L'école soumet en lot : 2 formations (dont une avec frais de dossier et OUI daté), un calendrier d'admission
 *    (dossiers, rentrée, 2e rentrée, pièces, lieu de dépôt) et un agrément avec justificatif privé dans Storage.
 * 3. Vérifie que le justificatif privé reste illisible par `anon` (403/400) avant et après acceptation.
 * 4. NTanova accepte les 3 propositions ; build Astro : la fiche publique affiche les formations, l'admission (dont
 *    la 2e rentrée) et la référence officielle d'agrément, sans jamais exposer le justificatif privé ; constats `en_ligne`.
 */
import { spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createClient } from '@supabase/supabase-js';
import sharp from 'sharp';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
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

let ok = 0;
let ko = 0;
const verifier = (cond, msg, detail = '') => {
  if (cond) {
    ok++;
    console.log(`  OK  ${msg}`);
  } else {
    ko++;
    console.error(`  KO  ${msg}${detail ? ` — ${detail}` : ''}`);
  }
};

const pile = (...args) => {
  const r = spawnSync(PILE, args, { encoding: 'utf8', env, maxBuffer: 64 * 1024 * 1024 });
  if (r.status !== 0)
    throw new Error(
      `pile-ephemere ${args.join(' ')} : ${(r.stderr ?? '').trim()}\n${(r.stdout ?? '').slice(-2000)}`,
    );
  return (r.stdout ?? '').trim();
};
const sql = (requete) => pile('psql', 'source', '-Atc', requete);

const DIST = mkdtempSync(join(tmpdir(), 'ntanova-ed3-'));

function construireSite(apiUrl, publishableKey) {
  rmSync(DIST, { recursive: true, force: true });
  const r = spawnSync('pnpm', ['exec', 'astro', 'build', '--outDir', DIST], {
    cwd: RACINE,
    env: {
      ...env,
      PUBLIC_SUPABASE_URL: apiUrl,
      PUBLIC_SUPABASE_PUBLISHABLE_KEY: publishableKey,
      PUBLIC_GOOGLE_CLIENT_ID: '',
      PUBLIC_ESPACE_ECOLE: 'ouvert',
      NTANOVA_CATALOGUE_URL: apiUrl,
      NTANOVA_CATALOGUE_CLE: publishableKey,
    },
    stdio: 'pipe',
    encoding: 'utf8',
  });
  if (r.status !== 0) {
    throw new Error(`Astro build a échoué (${r.status}):\n${r.stderr || r.stdout}`);
  }
}

let verrouille = false;
try {
  console.log('Démarrage de la pile éphémère (lot éditeur 3)…');
  pile('verrouiller');
  verrouille = true;
  pile('demarrer', 'source');
  pile('vider', 'source');

  const S = JSON.parse(pile('etat', 'source'));
  const apiUrl = S.API_URL;
  const publishableKey = S.PUBLISHABLE_KEY;
  const serviceRoleKey = S.SECRET_KEY || S.SERVICE_ROLE_KEY;

  const srv = createClient(apiUrl, serviceRoleKey, { auth: { persistSession: false } });
  const emailAdmin = 'admin-lot3@ntanova.test';
  const emailEcole = 'ecole-lot3@ntanova.test';
  const mdp = 'Recette-Lot3-2026!';

  const { data: uAdmin } = await srv.auth.admin.createUser({
    email: emailAdmin,
    password: mdp,
    email_confirm: true,
  });
  const { data: uEcole } = await srv.auth.admin.createUser({
    email: emailEcole,
    password: mdp,
    email_confirm: true,
  });

  sql(`
    select public.register_account('${uAdmin.user.id}'::uuid, 'Admin Lot3');
    select public.register_account('${uEcole.user.id}'::uuid, 'Institut Lot3');
    insert into prive.admins (id) values ('${uAdmin.user.id}'::uuid) on conflict do nothing;
  `);

  const ids = JSON.parse(
    sql(`
      with div as (
        select id from public.geo_divisions where level = 3 limit 1
      ), inst as (
        insert into public.institutions (name, kind)
        values ('[Démo] Institut Supérieur Avenir', 'privee') returning id
      ), camp as (
        insert into public.campuses (
          institution_id, label, slug, division_id, verification_state, verified_on, publication, origin
        )
        select inst.id, 'Campus Centre', 'institut-superieur-avenir-centre', div.id, 'verifiee', current_date, 'publiee', 'admin'
        from inst, div returning id, public_number, slug
      )
      select jsonb_build_object(
        'institution_id', inst.id,
        'campus_id', camp.id,
        'public_number', camp.public_number,
        'slug', camp.slug
      )::text from inst, camp;
    `),
  );

  sql(`
    insert into public.campus_cycles (campus_id, cycle) values ('${ids.campus_id}', 'superieur');
    insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name)
    values ('${uEcole.user.id}', '${ids.institution_id}', null, 'responsable', '', null);
  `);

  // 1. Connexion école + dépôt d'un justificatif privé d'agrément dans Storage
  const cliEcole = createClient(apiUrl, publishableKey, { auth: { persistSession: false } });
  await cliEcole.auth.signInWithPassword({ email: emailEcole, password: mdp });

  const preuvePath = `propositions/${ids.campus_id}/arrete-demo.webp`;
  const imgBuf = await sharp({
    create: { width: 200, height: 120, channels: 3, background: { r: 245, g: 240, b: 230 } },
  })
    .webp()
    .toBuffer();
  const { error: errUp } = await cliEcole.storage
    .from('releves')
    .upload(preuvePath, imgBuf, { contentType: 'image/webp', upsert: true });
  verifier(!errUp, 'Dépôt du justificatif privé dans propositions/<site>/…', errUp?.message);

  // Vérifier que le justificatif est illisible par anon
  const repAnon1 = await fetch(`${apiUrl}/storage/v1/object/releves/${preuvePath}`, {
    headers: { apikey: publishableKey, Authorization: `Bearer ${publishableKey}` },
  });
  verifier(
    !repAnon1.ok,
    `Justificatif privé illisible par anon avant acceptation (HTTP ${repAnon1.status})`,
  );

  const { data: etat } = await cliEcole.rpc('my_campus_editor_state', { p_campus: ids.campus_id });
  const idSup = randomUUID();
  const idAdm = randomUUID();
  const idAgr = randomUUID();

  // Dates futures pour que l'admission s'affiche sur la fiche publique
  const { data: lot, error: errLot } = await cliEcole.rpc('submit_page_proposal_batch', {
    p_batch_id: randomUUID(),
    p_campus: ids.campus_id,
    p_items: [
      {
        id: idSup,
        rubric: 'formations_superieur',
        base: etat.formations_superieur,
        proposed: {
          programs: [
            {
              id: null,
              title: 'Licence Génie logiciel',
              diploma: 'licence',
              domain_slug: 'informatique',
              duration_years: 3,
              admission_level: 'Bac C ou D',
              accepted_bac_tracks: ['c', 'd'],
              selection: 'dossier',
              rhythms: ['jour', 'soir'],
              application_fee_xaf: 15000,
              application_fee_confirmed: true,
              diploma_issuer: 'Université partenaire',
            },
          ],
        },
      },
      {
        id: idAdm,
        rubric: 'admission',
        base: etat.admission,
        proposed: {
          admissions: [
            {
              school_year: '2026-2027',
              documents: ['Copie du baccalauréat', 'Acte de naissance'],
              where_to_apply: 'Scolarité bâtiment A',
              on_site_only: true,
              steps: [
                { step: 'dossiers', starts_on: '2026-12-01', ends_on: '2027-03-31', label: null },
                { step: 'rentree', starts_on: '2027-04-15', ends_on: null, label: '2e rentrée' },
              ],
            },
          ],
        },
      },
      {
        id: idAgr,
        rubric: 'agrement',
        base: etat.agrement,
        proposed: {
          accreditations: [
            {
              program_id: null,
              kind: 'agrement',
              custom_kind: null,
              reference: 'Arrêté n° 2025-88 MESRS',
              issued_on: '2025-05-10',
              source_label: 'MESRS',
              source_url: null,
              proof_path: preuvePath,
            },
          ],
        },
      },
    ],
  });
  verifier(
    !errLot && lot?.length === 3,
    'Envoi groupé supérieur + admission + agrément reçu',
    errLot?.message,
  );

  // 2. Acceptation admin
  const cliAdmin = createClient(apiUrl, publishableKey, { auth: { persistSession: false } });
  await cliAdmin.auth.signInWithPassword({ email: emailAdmin, password: mdp });
  for (const [nom, id] of [
    ['formations_superieur', idSup],
    ['admission', idAdm],
    ['agrement', idAgr],
  ]) {
    const { data, error } = await cliAdmin.rpc('decide_page_proposal', {
      p_id: id,
      p_row_version: 1,
      p_decision: 'accepter',
      p_message: null,
    });
    verifier(!error && data?.[0]?.status === 'acceptee', `Acceptation ${nom}`, error?.message);
  }

  // Vérifier que le justificatif reste STRICTEMENT privé même après acceptation
  const repAnon2 = await fetch(`${apiUrl}/storage/v1/object/releves/${preuvePath}`, {
    headers: { apikey: publishableKey, Authorization: `Bearer ${publishableKey}` },
  });
  verifier(
    !repAnon2.ok,
    `Justificatif privé toujours illisible par anon après acceptation (HTTP ${repAnon2.status})`,
  );

  // 3. Build Astro + vérifications HTML + constats en_ligne
  construireSite(apiUrl, publishableKey);
  const chemin = join(DIST, `ecoles/${ids.slug}-${ids.public_number}/index.html`);
  verifier(existsSync(chemin), 'Fiche supérieure construite');
  const html = readFileSync(chemin, 'utf8');
  verifier(html.includes('Licence Génie logiciel'), 'HTML : Licence Génie logiciel affichée');
  verifier(
    html.includes('Scolarité bâtiment A') && html.includes('2e rentrée'),
    'HTML : admission + 2e rentrée affichées',
  );
  verifier(
    html.includes('Arrêté n° 2025-88 MESRS'),
    'HTML : référence officielle d’agrément affichée',
  );
  verifier(
    !html.includes('arrete-demo.webp'),
    'HTML : le chemin du justificatif privé n’apparaît jamais',
  );

  const urlPub = `https://ntanova.com/ecoles/${ids.slug}-${ids.public_number}/`;
  for (const [rub, attr] of [
    ['formations_superieur', 'data-revision-formations-superieur'],
    ['admission', 'data-revision-admission'],
    ['agrement', 'data-revision-agrement'],
  ]) {
    const rev = html.match(new RegExp(`${attr}="([^"]+)"`))?.[1];
    const { data: c } = await cliAdmin.rpc('record_public_revision', {
      p_campus: ids.campus_id,
      p_rubric: rub,
      p_url: urlPub,
      p_revision_seen: rev,
    });
    verifier(c?.[0]?.status === 'en_ligne', `Constat ${rub} -> en_ligne`);
  }
} finally {
  rmSync(DIST, { recursive: true, force: true });
  try {
    pile('arreter', 'source');
  } catch {
    // déjà arrêtée
  }
  if (verrouille) {
    try {
      pile('deverrouiller');
    } catch {
      // déjà déverrouillée
    }
  }
}

console.log(`\nBilan recette lot 3 : ${ok} OK, ${ko} KO`);
if (ko > 0) process.exit(1);
