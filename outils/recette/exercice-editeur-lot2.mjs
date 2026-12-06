#!/usr/bin/env node
/**
 * Recette réelle sur pile éphémère — Lot éditeur 2 (Enseignement, Places 30 j et Effectifs par classe) :
 * 1. Vérifie que les places/effectifs existants restent masqués par défaut sur la page publique (opt-in = false).
 * 2. L'école soumet en lot : ajout du cycle lycée + série C + langues + activation publique de places & effectifs.
 * 3. NTanova accepte dans la vraie base ; 2e build Astro : la fiche publique affiche la série C, les langues et
 *    le nouveau bloc « Places disponibles et effectifs », avec constat `en_ligne`.
 * 4. Vieillissement à 31 jours d'une annonce de places -> disparaît automatiquement de `public_campus_openings`.
 */
import { spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createClient } from '@supabase/supabase-js';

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

const DIST = mkdtempSync(join(tmpdir(), 'ntanova-ed2-'));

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
  console.log('Démarrage de la pile éphémère (lot éditeur 2)…');
  pile('verrouiller');
  verrouille = true;
  pile('demarrer', 'source');
  pile('vider', 'source');

  const S = JSON.parse(pile('etat', 'source'));
  const apiUrl = S.API_URL;
  const publishableKey = S.PUBLISHABLE_KEY;
  const serviceRoleKey = S.SECRET_KEY || S.SERVICE_ROLE_KEY;

  const srv = createClient(apiUrl, serviceRoleKey, { auth: { persistSession: false } });
  const emailAdmin = 'admin-lot2@ntanova.test';
  const emailEcole = 'ecole-lot2@ntanova.test';
  const mdp = 'Recette-Lot2-2026!';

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
    select public.register_account('${uAdmin.user.id}'::uuid, 'Admin Lot2');
    select public.register_account('${uEcole.user.id}'::uuid, 'Ecole Lot2');
    insert into prive.admins (id) values ('${uAdmin.user.id}'::uuid) on conflict do nothing;
  `);

  const ids = JSON.parse(
    sql(`
      with div as (
        select id from public.geo_divisions where level = 3 limit 1
      ), inst as (
        insert into public.institutions (name, kind)
        values ('[Démo] Collège Lumière', 'privee') returning id
      ), camp as (
        insert into public.campuses (
          institution_id, label, slug, division_id, verification_state, verified_on, publication, origin
        )
        select inst.id, 'Centre', 'college-lumiere-centre', div.id, 'verifiee', current_date, 'publiee', 'admin'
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
    insert into public.campus_cycles (campus_id, cycle) values ('${ids.campus_id}', 'college');
    insert into public.campus_openings (campus_id, cycle, level_label, state, said_on)
    values ('${ids.campus_id}', 'college', '6e', 'disponibles', current_date);
    insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name)
    values ('${uEcole.user.id}', '${ids.institution_id}', null, 'responsable', '', null);
  `);

  // 1. Build avant : l'annonce existante est masquée (opt-in = false par défaut)
  construireSite(apiUrl, publishableKey);
  const chemin = join(DIST, `ecoles/${ids.slug}-${ids.public_number}/index.html`);
  verifier(existsSync(chemin), 'Fiche construite (build 1)');
  const html1 = readFileSync(chemin, 'utf8');
  verifier(
    !html1.includes('Places disponibles'),
    'Build 1 : les places existantes ne paraissent pas tant que l’opt-in est désactivé',
  );

  // 2. Connexion école + soumission en lot (enseignement + places_effectifs)
  const cliEcole = createClient(apiUrl, publishableKey, { auth: { persistSession: false } });
  await cliEcole.auth.signInWithPassword({ email: emailEcole, password: mdp });
  const { data: etat, error: errEtat } = await cliEcole.rpc('my_campus_editor_state', {
    p_campus: ids.campus_id,
  });
  verifier(
    !errEtat && etat?.enseignement && etat?.places_effectifs,
    'my_campus_editor_state renvoie enseignement & places_effectifs',
    errEtat?.message,
  );

  const idEns = randomUUID();
  const idPe = randomUUID();
  const { data: lot, error: errLot } = await cliEcole.rpc('submit_page_proposal_batch', {
    p_batch_id: randomUUID(),
    p_campus: ids.campus_id,
    p_items: [
      {
        id: idEns,
        rubric: 'enseignement',
        base: etat.enseignement,
        proposed: {
          cycles: ['college', 'lycee'],
          curriculum_note: 'Programme congolais renforcé',
          teaching_languages: ['francais', 'anglais'],
          series: [
            {
              cycle: 'lycee',
              title: 'Série C',
              bac_track: 'c',
              diploma: 'bac',
              rhythms: ['jour'],
            },
          ],
        },
      },
      {
        id: idPe,
        rubric: 'places_effectifs',
        base: etat.places_effectifs,
        proposed: {
          show_openings_public: true,
          show_class_sizes_public: true,
          openings: [
            {
              cycle: 'lycee',
              level_label: 'Seconde C',
              state: 'disponibles',
              detail: 'Inscriptions ouvertes',
            },
          ],
          class_sizes: [
            {
              cycle: 'college',
              level_label: '6e',
              band: '20_a_34',
              detail: null,
            },
          ],
        },
      },
    ],
  });
  verifier(
    !errLot && Array.isArray(lot) && lot.length === 2,
    'Envoi groupé enseignement + places_effectifs reçu',
    errLot?.message,
  );

  // 3. Relecture et acceptation admin
  const cliAdmin = createClient(apiUrl, publishableKey, { auth: { persistSession: false } });
  await cliAdmin.auth.signInWithPassword({ email: emailAdmin, password: mdp });
  const { data: d1, error: ed1 } = await cliAdmin.rpc('decide_page_proposal', {
    p_id: idEns,
    p_row_version: 1,
    p_decision: 'accepter',
    p_message: null,
  });
  const { data: d2, error: ed2 } = await cliAdmin.rpc('decide_page_proposal', {
    p_id: idPe,
    p_row_version: 1,
    p_decision: 'accepter',
    p_message: null,
  });
  verifier(!ed1 && d1?.[0]?.status === 'acceptee', 'Acceptation enseignement', ed1?.message);
  verifier(!ed2 && d2?.[0]?.status === 'acceptee', 'Acceptation places_effectifs', ed2?.message);

  // 4. 2e build Astro et vérification du HTML généré + constat en_ligne
  construireSite(apiUrl, publishableKey);
  const html2 = readFileSync(chemin, 'utf8');
  verifier(html2.includes('Série C'), 'Build 2 : la série C paraît sur la fiche publique');
  verifier(
    html2.includes('Places disponibles et effectifs'),
    'Build 2 : le bloc Places & effectifs paraît',
  );
  verifier(
    html2.includes('Seconde C') && html2.includes('20 à 34 élèves'),
    'Build 2 : annonce Seconde C et tranche 20 à 34 élèves présentes',
  );

  const revEns = html2.match(/data-revision-enseignement="([^"]+)"/)?.[1];
  const revPe = html2.match(/data-revision-places-effectifs="([^"]+)"/)?.[1];
  verifier(
    Boolean(revEns) && Boolean(revPe),
    'Build 2 : attributs data-revision-enseignement et data-revision-places-effectifs présents',
  );

  const urlPub = `https://ntanova.com/ecoles/${ids.slug}-${ids.public_number}/`;
  const { data: c1, error: ec1 } = await cliAdmin.rpc('record_public_revision', {
    p_campus: ids.campus_id,
    p_rubric: 'enseignement',
    p_url: urlPub,
    p_revision_seen: revEns,
  });
  const { data: c2, error: ec2 } = await cliAdmin.rpc('record_public_revision', {
    p_campus: ids.campus_id,
    p_rubric: 'places_effectifs',
    p_url: urlPub,
    p_revision_seen: revPe,
  });
  verifier(
    !ec1 && c1?.[0]?.status === 'en_ligne',
    'Constat enseignement -> en_ligne',
    ec1?.message,
  );
  verifier(
    !ec2 && c2?.[0]?.status === 'en_ligne',
    'Constat places_effectifs -> en_ligne',
    ec2?.message,
  );

  // 5. Expiration 30 jours : vieillissement -> la vue publique masque automatiquement
  sql(
    `update public.campus_openings set said_on = current_date - 31 where campus_id = '${ids.campus_id}';`,
  );
  const restant = Number(
    sql(`select count(*) from public.public_campus_openings where campus_id = '${ids.campus_id}';`),
  );
  verifier(
    restant === 0,
    'Après 31 jours, l’annonce disparaît automatiquement de public_campus_openings',
  );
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

console.log(`\nBilan recette lot 2 : ${ok} OK, ${ko} KO`);
if (ko > 0) process.exit(1);
