#!/usr/bin/env node
/**
 * Recette réelle sur pile éphémère — Lot éditeur 4 (Délégation P10 Frais + Nouvelles avec image + Build Astro) :
 * 1. Vérifie qu'un compte `tient_la_page` muni de la délégation téléphone MAIS sans délégation frais (P10) est
 *    REFUSÉ (42501) lorsqu'il tente de soumettre des frais.
 * 2. NTanova accorde explicitement la délégation P10 (`set_school_membership_fee_delegation`) ; le compte soumet
 *    alors des frais avec accord daté + une nouvelle avec photo sans enfant (en lot).
 * 3. NTanova accepte ; build Astro : la fiche publique affiche les frais (dont cantine et mois facturés) et la
 *    nouvelle avec son image, et les constats `record_public_revision` passent à `en_ligne`.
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

const DIST = mkdtempSync(join(tmpdir(), 'ntanova-ed4-'));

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
  console.log('Démarrage de la pile éphémère (lot éditeur 4)…');
  pile('verrouiller');
  verrouille = true;
  pile('demarrer', 'source');
  pile('vider', 'source');

  const S = JSON.parse(pile('etat', 'source'));
  const apiUrl = S.API_URL;
  const publishableKey = S.PUBLISHABLE_KEY;
  const serviceRoleKey = S.SECRET_KEY || S.SERVICE_ROLE_KEY;

  const srv = createClient(apiUrl, serviceRoleKey, { auth: { persistSession: false } });
  const emailAdmin = 'admin-lot4@ntanova.test';
  const emailSec = 'sec-lot4@ntanova.test';
  const mdp = 'Recette-Lot4-2026!';

  const { data: uAdmin } = await srv.auth.admin.createUser({
    email: emailAdmin,
    password: mdp,
    email_confirm: true,
  });
  const { data: uSec } = await srv.auth.admin.createUser({
    email: emailSec,
    password: mdp,
    email_confirm: true,
  });

  sql(`
    select public.register_account('${uAdmin.user.id}'::uuid, 'Admin Lot4');
    select public.register_account('${uSec.user.id}'::uuid, 'Secretaire Lot4');
    insert into prive.admins (id) values ('${uAdmin.user.id}'::uuid) on conflict do nothing;
  `);

  const ids = JSON.parse(
    sql(`
      with div as (
        select id from public.geo_divisions where level = 3 limit 1
      ), inst as (
        insert into public.institutions (name, kind)
        values ('[Démo] Complexe Horizon', 'privee') returning id
      ), camp as (
        insert into public.campuses (
          institution_id, label, slug, division_id, verification_state, verified_on, publication, origin
        )
        select inst.id, 'Centre', 'complexe-horizon-centre', div.id, 'verifiee', current_date, 'publiee', 'admin'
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

  const mandatId = sql(`
    insert into public.campus_cycles (campus_id, cycle) values ('${ids.campus_id}', 'primaire');
    insert into public.school_memberships (
      account_id, institution_id, campus_id, role, institution_name, campus_name, can_authorize_public_phone
    ) values (
      '${uSec.user.id}', '${ids.institution_id}', '${ids.campus_id}', 'tient_la_page', '', '', true
    ) returning id;
  `);

  // 1. Secrétaire avec délégation téléphone MAIS sans P10 frais -> refusée (42501) sur frais
  const cliSec = createClient(apiUrl, publishableKey, { auth: { persistSession: false } });
  await cliSec.auth.signInWithPassword({ email: emailSec, password: mdp });

  const { data: etatAvant } = await cliSec.rpc('my_campus_editor_state', {
    p_campus: ids.campus_id,
  });
  verifier(
    etatAvant?.can_authorize_public_phone === true && etatAvant?.can_authorize_fees === false,
    'P10 : can_authorize_public_phone=true mais can_authorize_fees=false par défaut',
  );

  const fraisPayload = {
    consent: true,
    fees: [
      {
        cycle: 'primaire',
        level_label: 'CP1 à CM2',
        program_id: null,
        school_year: '2026-2027',
        minimum: 18000,
        maximum: 18000,
        period: 'mois',
        period_detail: null,
        billed_months: 9,
        registration: 12000,
        re_registration: 6000,
        canteen: 25000,
        canteen_period: 'mois',
        note: 'Tenue non comprise',
      },
    ],
  };

  const { error: errRefusP10 } = await cliSec.rpc('submit_page_proposal', {
    p_id: randomUUID(),
    p_campus: ids.campus_id,
    p_rubric: 'frais',
    p_base: etatAvant.frais,
    p_proposed: fraisPayload,
  });
  verifier(
    errRefusP10?.code === '42501',
    `P10 : soumission frais refusée sans délégation (${errRefusP10?.code})`,
  );

  // 2. NTanova accorde explicitement la délégation P10 frais
  const cliAdmin = createClient(apiUrl, publishableKey, { auth: { persistSession: false } });
  await cliAdmin.auth.signInWithPassword({ email: emailAdmin, password: mdp });
  const { error: errDel } = await cliAdmin.rpc('set_school_membership_fee_delegation', {
    p_membership: mandatId,
    p_allowed: true,
    p_reason: 'Accord écrit de la direction pour publier les tarifs 2026-2027.',
  });
  verifier(!errDel, 'Admin accorde la délégation P10 frais', errDel?.message);

  // 3. Dépôt photo sans enfant + soumission groupée frais + nouvelles
  const imgPath = `propositions/${ids.campus_id}/nouvelle-rentree.webp`;
  const imgBuf = await sharp({
    create: { width: 400, height: 240, channels: 3, background: { r: 30, g: 110, b: 85 } },
  })
    .webp()
    .toBuffer();
  const { error: errUp } = await cliSec.storage
    .from('releves')
    .upload(imgPath, imgBuf, { contentType: 'image/webp', upsert: true });
  verifier(!errUp, 'Upload privé de l’image de la nouvelle', errUp?.message);

  const idFrais = randomUUID();
  const idNouv = randomUUID();
  const aujourdhui = new Date().toISOString().slice(0, 10);
  const { data: lot, error: errLot } = await cliSec.rpc('submit_page_proposal_batch', {
    p_batch_id: randomUUID(),
    p_campus: ids.campus_id,
    p_items: [
      { id: idFrais, rubric: 'frais', base: etatAvant.frais, proposed: fraisPayload },
      {
        id: idNouv,
        rubric: 'nouvelles',
        base: etatAvant.nouvelles,
        proposed: {
          posts: [
            {
              id: null,
              kind: 'inscriptions',
              title: 'Rentrée 2026-2027 ouverte',
              body: 'Les inscriptions sont ouvertes du lundi au vendredi de 8h à 15h au secrétariat.',
              published_on: aujourdhui,
              media_id: null,
              new_media_path: imgPath,
              new_media_thumb_path: null,
              media_caption: 'Bâtiment principal',
              no_children_confirmed: true,
            },
          ],
        },
      },
    ],
  });
  verifier(
    !errLot && lot?.length === 2,
    'Envoi groupé frais + nouvelles reçu après délégation P10',
    errLot?.message,
  );

  // 4. Acceptation admin
  for (const [nom, id] of [
    ['frais', idFrais],
    ['nouvelles', idNouv],
  ]) {
    const { data, error } = await cliAdmin.rpc('decide_page_proposal', {
      p_id: id,
      p_row_version: 1,
      p_decision: 'accepter',
      p_message: null,
    });
    verifier(!error && data?.[0]?.status === 'acceptee', `Acceptation ${nom}`, error?.message);
  }

  // 5. Build Astro + vérifications HTML + constats en_ligne
  construireSite(apiUrl, publishableKey);
  const chemin = join(DIST, `ecoles/${ids.slug}-${ids.public_number}/index.html`);
  verifier(existsSync(chemin), 'Fiche construite');
  const html = readFileSync(chemin, 'utf8');
  verifier(
    /18[\s\u00a0\u202f]000/.test(html) && /25[\s\u00a0\u202f]000/.test(html),
    'HTML : frais 18 000 FCFA et cantine 25 000 FCFA affichés',
  );
  verifier(html.includes('Rentrée 2026-2027 ouverte'), 'HTML : nouvelle publiée affichée');

  const urlPub = `https://ntanova.com/ecoles/${ids.slug}-${ids.public_number}/`;
  for (const [rub, attr] of [
    ['frais', 'data-revision-frais'],
    ['nouvelles', 'data-revision-nouvelles'],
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

console.log(`\nBilan recette lot 4 : ${ok} OK, ${ko} KO`);
if (ko > 0) process.exit(1);
