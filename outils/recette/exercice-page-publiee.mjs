#!/usr/bin/env node
// « Ma page » lit la version publiée d'un site (lot C1 de Mon école) : `PortVitrineEcole.pagePubliee`, branché sur
// `creerCatalogue(...).ecoleDuSite(site)`, la même correspondance que la construction du site, bornée à un site. Cet
// exercice la passe par la VRAIE API, avec la clé publishable (droits d'un visiteur), sur la pile ÉPHÉMÈRE `source`
// seulement, avec des données fictives. À la main, jamais en CI :
//
//   node outils/recette/exercice-page-publiee.mjs
//
//   1. une recette à la fois : verrou, pile `source` neuve (toutes les migrations du dépôt) ;
//   2. une école `[Exemple]` à deux sites (l'un publié, fiche confirmée, frais confirmés, mot de la direction, logo de
//      l'établissement ; l'autre en brouillon), plus une autre école publiée dont rien ne doit déborder ;
//   3. l'adaptateur lui-même (`src/infra/supabase/catalogue.ts`, chargé par jiti) lit chaque site ;
//   4. la pile effacée, vérifié.
import { spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
const JITI = join(RACINE, 'node_modules/.bin/jiti');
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
  const r = spawnSync(PILE, args, { encoding: 'utf8', env });
  if (r.status !== 0)
    throw new Error(`pile-ephemere ${args.join(' ')} : ${(r.stderr ?? '').trim()}`);
  return (r.stdout ?? '').trim();
};
const sql = (requete) => pile('psql', 'source', '-Atc', requete);

// L'adaptateur est en TypeScript : un petit lecteur, chargé par jiti, l'appelle et rend du JSON.
const dossier = mkdtempSync(join(tmpdir(), 'ntanova-page-publiee-'));
const LECTEUR = join(dossier, 'lire.ts');
writeFileSync(
  LECTEUR,
  `import { creerCatalogue } from ${JSON.stringify(join(RACINE, 'src/infra/supabase/catalogue.ts'))};
const [url, cle, ...sites] = process.argv.slice(2);
const catalogue = creerCatalogue(url, cle);
const sortie: Record<string, unknown> = {};
for (const s of sites) sortie[s] = await catalogue.ecoleDuSite(s);
process.stdout.write(JSON.stringify(sortie));
`,
);
const lire = (S, ...sites) => {
  const r = spawnSync(JITI, [LECTEUR, S.API_URL, S.PUBLISHABLE_KEY, ...sites], {
    encoding: 'utf8',
    cwd: RACINE,
  });
  if (r.status !== 0) throw new Error(`Lecture : ${(r.stderr ?? '').trim()}`);
  return JSON.parse(r.stdout);
};

const I = {
  ecole: 'a0000000-0000-4000-8000-00000000c101',
  autre: 'a0000000-0000-4000-8000-00000000c102',
};
const E = {
  publie: 'b0000000-0000-4000-8000-00000000c101',
  brouillon: 'b0000000-0000-4000-8000-00000000c102',
  autre: 'b0000000-0000-4000-8000-00000000c103',
  inconnu: 'b0000000-0000-4000-8000-00000000c1ff',
};
const ENSEIGNE_BROUILLON = '242060000101';

let verrouille = false;
try {
  etape('Verrou et pile éphémère');
  console.log(pile('verrouiller'));
  verrouille = true;
  console.log(pile('demarrer', 'source'));
  const S = JSON.parse(pile('etat', 'source'));
  for (const a of [S.API_URL, S.DB_URL]) {
    const u = new URL(a);
    if (u.hostname !== '127.0.0.1' || !u.port.startsWith('564'))
      throw new Error(`Cible refusée : ${u.host}`);
  }
  console.log(
    `Pile : ${S.API_URL}, dernière migration ${sql('select max(version) from supabase_migrations.schema_migrations')}`,
  );

  etape('Données fictives');
  sql(`
    insert into public.institutions (id, name, kind) values
      ('${I.ecole}', '[Exemple] École à deux sites', 'privee'),
      ('${I.autre}', '[Exemple] Autre école', 'privee');
    insert into public.campuses (id, institution_id, slug, label, division_id, publication, origin, sign_phone,
                                 verification_state, verified_on)
    select v.id::uuid, v.inst::uuid, v.slug, v.label, d.id, v.pub, 'admin', v.enseigne, v.etat, v.le::date
    from (values
      ('${E.publie}', '${I.ecole}', 'ecole-a-deux-sites-centre', 'Centre', 'publiee', null, 'verifiee', current_date::text),
      ('${E.brouillon}', '${I.ecole}', 'ecole-a-deux-sites-nord', 'Nord', 'brouillon', '${ENSEIGNE_BROUILLON}', 'relevee', null),
      ('${E.autre}', '${I.autre}', 'autre-ecole', null, 'publiee', null, 'relevee', null)
    ) v(id, inst, slug, label, pub, enseigne, etat, le)
    cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;
    insert into public.campus_cycles (campus_id, cycle) values
      ('${E.publie}', 'primaire'), ('${E.brouillon}', 'college'), ('${E.autre}', 'primaire');
    insert into public.campus_fees (campus_id, cycle, minimum, maximum, period, registration, school_year, declared_on, confirmed_on) values
      ('${E.publie}', 'primaire', 15000, 15000, 'mois', 10000, '2026-2027', current_date, current_date),
      ('${E.brouillon}', 'college', 99000, 99000, 'mois', null, '2026-2027', current_date, current_date),
      ('${E.autre}', 'primaire', 77000, 77000, 'mois', null, '2026-2027', current_date, current_date);
    insert into public.institution_statements (institution_id, body, stated_on) values
      ('${I.ecole}', '[Exemple] Bienvenue dans notre école.', current_date);
    insert into public.campus_media (institution_id, kind, subject, storage_path, source, is_public, child_free_checked_at) values
      ('${I.ecole}', 'logo', 'logo', 'ecoles/exemple/logo-deux-sites.webp', 'administration', true, now()),
      ('${I.autre}', 'logo', 'logo', 'ecoles/exemple/logo-autre.webp', 'administration', true, now());
  `);
  console.log('Deux écoles, trois sites : publié, brouillon, autre école publiée.');

  etape('Lecture par l’adaptateur, clé publishable');
  const lu = lire(S, E.publie, E.brouillon, E.autre, E.inconnu, 'pas-un-uuid');
  const p = lu[E.publie];
  constat(
    p?.id === E.publie && p?.etiquette === 'Centre',
    'Le site publié est rendu, avec son nom de site',
  );
  constat(
    p?.etat === 'verifiee' && p?.motDirection?.texte === '[Exemple] Bienvenue dans notre école.',
    'Fiche confirmée : le mot de la direction (commun à l’école) est lu',
  );
  constat(
    p?.frais?.length === 1 && p.frais[0].minimum === 15000 && p.frais[0].inscription === 10000,
    'Ses frais confirmés, et seulement les siens (ni 99 000 du brouillon, ni 77 000 de l’autre école)',
  );
  const logo = (inst) => sql(`select id from public.campus_media where institution_id = '${inst}'`);
  constat(p?.medias?.logo?.id === logo(I.ecole), 'Le logo de l’établissement accompagne le site');
  constat(!JSON.stringify(p).includes(logo(I.autre)), 'Le logo de l’autre école n’y est pas');
  constat(
    lu[E.brouillon] === null,
    'Le site en brouillon : rien (ni son numéro d’enseigne, ni ses frais)',
  );
  constat(
    lu[E.autre]?.id === E.autre && lu[E.autre]?.frais?.[0]?.minimum === 77000,
    'L’autre école publiée se lit à part, avec ses propres frais',
  );
  constat(lu[E.inconnu] === null, 'Un site inconnu : rien');
  constat(lu['pas-un-uuid'] === null, 'Un identifiant qui n’est pas un uuid : refusé sans appel');
  constat(
    !JSON.stringify(lu).includes(ENSEIGNE_BROUILLON),
    'Aucun numéro du brouillon dans aucune réponse',
  );
} catch (e) {
  echecs += 1;
  console.error(`\nArrêt : ${e instanceof Error ? e.message : e}`);
} finally {
  rmSync(dossier, { recursive: true, force: true });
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
