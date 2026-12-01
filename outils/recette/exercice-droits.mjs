#!/usr/bin/env node
// Les droits SQL par la VRAIE API (lot 0, volet 2, ticket 248), sur la pile ÉPHÉMÈRE `source` seulement, avec des comptes
// et des données fictifs. À la main, jamais en CI :
//
//   node outils/recette/exercice-droits.mjs
//
// pgTAP prouve les droits dans la base (`supabase/tests/lot_0_droits.test.sql`) ; cet exercice prouve ce que PostgREST
// et Auth en font réellement, rôle par rôle, puis construit le site contre la projection publique réelle :
//   1. une recette à la fois : verrou, pile `source` neuve (toutes les migrations du dépôt) ;
//   2. quatre comptes Auth (Ada administratrice, Rémi relais actif, Sara relais suspendue, Néo compte neuf, donc relais en
//      attente) ; trois écoles `[Exemple]` (contact autorisé, numéro d'enseigne seul, brouillon) ; deux relevés ;
//   3. lectures et écritures permises et refusées : visiteur, compte neuf, relais actif, relais suspendu, administration,
//      service (clé secrète) ;
//   4. une construction du site dans un dossier temporaire, contre la projection : la fiche au numéro autorisé, la fiche au
//      repli de l'enseigne, et aucun numéro brut ni auteur de position dans aucun fichier produit ;
//   5. la pile effacée, vérifié.
import { execFileSync, spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { mkdtempSync, readFileSync, readdirSync, rmSync } from 'node:fs';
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

// Les colonnes que l'administration lit vraiment (`src/infra/supabase/administration.ts`), recopiées de la source.
const colonnesDe = (nom) => {
  const texte = readFileSync(join(RACINE, 'src/infra/supabase/administration.ts'), 'utf8');
  const bloc = new RegExp(`const ${nom} =([\\s\\S]*?);\\n`).exec(texte)?.[1] ?? '';
  const morceaux = [...bloc.matchAll(/'([^']*)'/g)].map((m) => m[1]);
  if (morceaux.length === 0)
    throw new Error(`${nom} introuvable dans l'adaptateur de l'administration.`);
  return morceaux.join('').replace(/\s+/g, '');
};

const construction = mkdtempSync(join(tmpdir(), 'ntanova-droits-'));
let verrouille = false;
try {
  // 1. La pile ---------------------------------------------------------------------------------------------------------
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
  const rpc = (fonction, corps, jeton, cle) =>
    appel(`/rest/v1/rpc/${fonction}`, { methode: 'POST', corps, jeton, cle });
  const refuse = (r) => r.statut >= 400 && r.json?.code === '42501';
  const lignes = (r) => (r.statut === 200 && Array.isArray(r.json) ? r.json : null);

  // 2. Comptes et données fictives -------------------------------------------------------------------------------------
  etape('Comptes et données fictives');
  const personnes = Object.fromEntries(
    ['ada', 'remi', 'sara', 'neo'].map((k) => [
      k,
      { cle: k, courriel: `${k}@recette.invalid`, motDePasse: `recette-${randomUUID()}` },
    ]),
  );
  for (const p of Object.values(personnes)) {
    const r = await appel('/auth/v1/admin/users', {
      methode: 'POST',
      cle: S.SECRET_KEY,
      jeton: S.SECRET_KEY,
      corps: {
        email: p.courriel,
        password: p.motDePasse,
        email_confirm: true,
        user_metadata: { given_name: p.cle },
      },
    });
    if (r.statut !== 200) throw new Error(`Compte ${p.cle} : ${r.statut}`);
    p.id = r.json.id;
  }
  const { ada, remi, sara, neo } = personnes;
  const E = {
    contact: 'b0000000-0000-4000-8000-00000000d001',
    enseigne: 'b0000000-0000-4000-8000-00000000d002',
    brouillon: 'b0000000-0000-4000-8000-00000000d003',
  };
  const N = {
    enseigneDuContact: '242060000301',
    contact: '242060000311',
    enseigneSeule: '242060000302',
    brouillon: '242060000303',
  };
  const FICHE_REMI = 'c0000000-0000-4000-8000-00000000d001';
  const FICHE_SARA = 'c0000000-0000-4000-8000-00000000d002';
  sql(`
    insert into prive.admins (id) values ('${ada.id}');
    select public.activer_relais(r.id, (select id from public.lots where nom = 'Tié-Tié'))
      from public.relais r where r.id in ('${remi.id}', '${sara.id}');
    update public.relais set statut = 'suspendu' where id = '${sara.id}';
    insert into public.institutions (id, name, kind) values
      ('a0000000-0000-4000-8000-00000000d001', '[Exemple] École au contact autorisé', 'privee'),
      ('a0000000-0000-4000-8000-00000000d002', '[Exemple] École au numéro d''enseigne', 'privee'),
      ('a0000000-0000-4000-8000-00000000d003', '[Exemple] École en brouillon', 'privee');
    insert into public.campuses (id, institution_id, slug, division_id, publication, origin, sign_phone, public_phone,
                                 public_phone_agreed_on, position, located_at, located_by, position_source)
    select v.id::uuid, v.inst::uuid, v.slug, d.id, v.pub, 'admin', v.enseigne, v.contact, v.accord::date,
           extensions.st_setsrid(extensions.st_makepoint(11.86, -4.79), 4326), now(), '${ada.id}', 'carte_en_ligne'
    from (values
      ('${E.contact}', 'a0000000-0000-4000-8000-00000000d001', 'ecole-au-contact', 'publiee', '${N.enseigneDuContact}', '${N.contact}', current_date::text),
      ('${E.enseigne}', 'a0000000-0000-4000-8000-00000000d002', 'ecole-a-l-enseigne', 'publiee', '${N.enseigneSeule}', null, null),
      ('${E.brouillon}', 'a0000000-0000-4000-8000-00000000d003', 'ecole-en-brouillon', 'brouillon', '${N.brouillon}', null, null)
    ) v(id, inst, slug, pub, enseigne, contact, accord)
    cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;
    insert into public.campus_cycles (campus_id, cycle) values ('${E.contact}', 'primaire'), ('${E.enseigne}', 'college'), ('${E.brouillon}', 'lycee');
    insert into public.field_submissions (id, relay_id, taken_at, sign_name) values
      ('${FICHE_REMI}', '${remi.id}', now(), '[Exemple] Relevé de Rémi'),
      ('${FICHE_SARA}', '${sara.id}', now(), '[Exemple] Relevé de Sara');
    insert into prive.direction_contacts (submission_id, role, name, whatsapp, contact_agreement)
      values ('${FICHE_REMI}', 'directeur', '[Exemple] Nom', '242060000321', true);`);
  const jeton = {};
  for (const p of Object.values(personnes)) {
    const r = await appel('/auth/v1/token?grant_type=password', {
      methode: 'POST',
      corps: { email: p.courriel, password: p.motDePasse },
    });
    if (r.statut !== 200) throw new Error(`Connexion de ${p.cle} : ${r.statut}`);
    jeton[p.cle] = r.json.access_token;
  }
  constat(
    sql(`select statut from public.relais where id = '${neo.id}'`) === 'en_attente',
    'Le compte neuf est un relais en attente',
  );

  // 3. Rôle par rôle ---------------------------------------------------------------------------------------------------
  const projection = async (j) =>
    lignes(await appel('/rest/v1/public_campuses?select=*&order=id', { jeton: j }));
  const sansColonneBrute = (l) => l.every((x) => !('sign_phone' in x) && !('located_by' in x));

  etape('Visiteur (clé publishable)');
  constat(
    refuse(await appel('/rest/v1/campuses?select=id')),
    'La table des campus est refusée (42501)',
  );
  constat(
    refuse(await appel(`/rest/v1/campuses?select=sign_phone&id=eq.${E.enseigne}`)),
    'Le numéro d’enseigne brut est refusé',
  );
  const pv = await projection();
  constat(
    pv?.length === 2 && sansColonneBrute(pv),
    'La projection rend les deux écoles publiées, sans numéro brut ni auteur de position',
  );
  const parId = Object.fromEntries((pv ?? []).map((x) => [x.id, x]));
  constat(
    parId[E.contact]?.public_phone === N.contact && parId[E.contact]?.signboard_phone === null,
    'École au contact autorisé : le contact, et pas le numéro de l’enseigne',
  );
  constat(
    parId[E.enseigne]?.public_phone === null &&
      parId[E.enseigne]?.signboard_phone === N.enseigneSeule,
    'École sans contact autorisé : le repli, le numéro de l’enseigne',
  );
  constat(
    (await appel('/rest/v1/public_campuses?select=sign_phone')).statut === 400,
    'Demander `sign_phone` à la projection : la colonne n’existe pas (400)',
  );
  constat(
    lignes(await appel('/rest/v1/campus_cycles?select=cycle'))?.length === 2,
    'Les cycles : publiés seulement',
  );
  constat(
    lignes(await appel('/rest/v1/institutions?select=id'))?.length === 2,
    'Les institutions : celles qui ont une école publiée',
  );
  constat(
    lignes(await rpc('search_campuses', { p_query: '[Exemple]' }))?.length === 2,
    'La recherche : publiées seulement',
  );
  constat(
    refuse(await rpc('contact_received', { p_submission: FICHE_REMI })),
    '« Contact reçu » : refusé',
  );
  constat(refuse(await rpc('exiger_admin_session', {})), 'La garde d’administration : refusée');
  constat(
    refuse(await rpc('session_de_maintenance', {})) ||
      (await rpc('session_de_maintenance', {})).statut === 404,
    'Le chemin de maintenance n’est pas une fonction de l’API',
  );

  for (const [qui, j, texte] of [
    ['neo', jeton.neo, 'Compte neuf (relais en attente)'],
    ['remi', jeton.remi, 'Relais actif'],
    ['sara', jeton.sara, 'Relais suspendu'],
  ]) {
    etape(texte);
    constat(
      lignes(await appel('/rest/v1/campuses?select=id', { jeton: j }))?.length === 0,
      'La table des campus : aucune ligne',
    );
    const pr = await projection(j);
    constat(pr?.length === 2 && sansColonneBrute(pr), 'La projection publique, comme un visiteur');
    constat(
      lignes(await appel('/rest/v1/campus_cycles?select=cycle', { jeton: j }))?.length === 2,
      'Les cycles publiés',
    );
    const vus = lignes(await appel('/rest/v1/field_submissions?select=id', { jeton: j }));
    constat(
      vus?.length === (qui === 'neo' ? 0 : 1),
      `Ses relevés seulement (${vus?.length ?? 'refusé'})`,
    );
    const autre = qui === 'remi' ? FICHE_SARA : FICHE_REMI;
    constat(
      refuse(await rpc('contact_received', { p_submission: autre }, j)),
      '« Contact reçu » d’un relevé d’un autre : refusé',
    );
    if (qui !== 'neo') {
      const sien = await rpc(
        'contact_received',
        { p_submission: qui === 'remi' ? FICHE_REMI : FICHE_SARA },
        j,
      );
      constat(
        sien.statut === 200 && sien.json === (qui === 'remi'),
        `« Contact reçu » de son relevé : ${JSON.stringify(sien.json)}`,
      );
    }
    constat(
      refuse(await rpc('accept_submission', { p_submission: FICHE_REMI }, j)),
      'Accepter un relevé : refusé',
    );
    constat(
      refuse(await rpc('exiger_admin_session', {}, j)),
      'La garde d’administration : refusée',
    );
    const ecrire = await appel(`/rest/v1/campuses?id=eq.${E.contact}`, {
      methode: 'PATCH',
      jeton: j,
      corps: { slug: 'x' },
    });
    constat(
      ecrire.statut >= 400 || lignes(ecrire)?.length === 0 || ecrire.statut === 204,
      `Modifier un campus : sans effet (HTTP ${ecrire.statut})`,
    );
  }
  constat(
    sql(`select slug from public.campuses where id = '${E.contact}'`) === 'ecole-au-contact',
    '… aucun campus n’a changé',
  );
  const mesFiches = await rpc('my_submissions', {}, jeton.remi);
  constat(
    mesFiches.statut === 200 && Array.isArray(mesFiches.json) && mesFiches.json.length === 1,
    'Le relais actif relit ses fiches (my_submissions)',
  );
  constat(
    refuse(await rpc('send_contact', { p_submission: FICHE_SARA }, jeton.sara)),
    'Le relais suspendu n’envoie pas de contact',
  );

  etape('Administration');
  const tous = lignes(
    await appel(
      `/rest/v1/campuses?select=${encodeURIComponent(colonnesDe('COLONNES_CAMPUS'))}&order=id`,
      { jeton: jeton.ada },
    ),
  );
  constat(
    tous?.filter((x) => x.id.startsWith('b0000000')).length === 3,
    'Lit les trois écoles avec les colonnes de l’écran (brouillon compris)',
  );
  constat(
    tous?.find((x) => x.id === E.contact)?.sign_phone === N.enseigneDuContact,
    'Lit le numéro d’enseigne de la fiche',
  );
  const detail = await appel(
    `/rest/v1/field_submissions?select=${encodeURIComponent(colonnesDe('COLONNES_DETAIL'))}&id=eq.${FICHE_REMI}`,
    { jeton: jeton.ada },
  );
  constat(
    lignes(detail)?.length === 1,
    `Lit le détail d’un relevé avec ses liens vers les campus (HTTP ${detail.statut})`,
  );
  const file = lignes(
    await appel('/rest/v1/submissions_to_review?select=id,contact_received&order=id', {
      jeton: jeton.ada,
    }),
  );
  constat(
    JSON.stringify(file?.map((x) => x.contact_received)) === '[true,false]',
    'La file des relevés : « contact reçu » pour chaque relevé',
  );
  constat(
    (await rpc('contact_received', { p_submission: FICHE_SARA }, jeton.ada)).json === false,
    '« Contact reçu » de n’importe quel relevé',
  );
  constat(
    (await rpc('admin_overview', { p_days: 7 }, jeton.ada)).statut === 200,
    'La vue d’ensemble (fonction d’administration)',
  );
  const modif = await appel(`/rest/v1/campuses?id=eq.${E.brouillon}`, {
    methode: 'PATCH',
    jeton: jeton.ada,
    corps: { landmark: '[Exemple] Repère' },
  });
  constat(
    modif.statut === 204 &&
      sql(`select landmark from public.campuses where id = '${E.brouillon}'`) ===
        '[Exemple] Repère',
    `Modifie une école (HTTP ${modif.statut})`,
  );

  etape('Service (clé secrète)');
  constat(
    refuse(await rpc('exiger_admin_session', {}, S.SECRET_KEY, S.SECRET_KEY)),
    'La garde d’administration : refusée',
  );
  constat(
    refuse(await rpc('contact_received', { p_submission: FICHE_REMI }, S.SECRET_KEY, S.SECRET_KEY)),
    '« Contact reçu » : refusé',
  );

  // 4. Une construction contre la projection réelle ---------------------------------------------------------------------
  etape('Construction du site contre la projection');
  const sortie = join(construction, 'site');
  execFileSync('pnpm', ['exec', 'astro', 'build', '--outDir', sortie], {
    cwd: RACINE,
    env: {
      ...process.env,
      PUBLIC_ADAPTATEUR: 'supabase',
      PUBLIC_SUPABASE_URL: S.API_URL,
      PUBLIC_SUPABASE_PUBLISHABLE_KEY: S.PUBLISHABLE_KEY,
      PUBLIC_WHATSAPP: '242000000000',
    },
    stdio: ['ignore', 'ignore', 'inherit'],
  });
  const fichiers = [];
  const parcourir = (d) => {
    for (const e of readdirSync(d, { withFileTypes: true })) {
      const c = join(d, e.name);
      if (e.isDirectory()) parcourir(c);
      else fichiers.push(c);
    }
  };
  parcourir(sortie);
  const textes = fichiers
    .filter((f) => /\.(html|json|xml|txt|js|geojson)$/.test(f))
    .map((f) => [f, readFileSync(f, 'utf8')]);
  // La fiche d'une école : `/ecoles/<slug>-<numéro>/` (l'adresse longue n'en est que le renvoi).
  const fiche = (slug) => {
    const page = textes.find(([f]) => new RegExp(`/ecoles/${slug}-\\d+/index\\.html$`).test(f));
    if (page) {
      const appels = [...new Set(page[1].match(/tel:\+?[0-9]+/g) ?? [])].join(' ');
      const sources = page[1].match(/Numéro (communiqué|relevé)[^<.]*/g) ?? [];
      console.log(
        `  fiche ${page[0].slice(sortie.length)} : ${appels || 'aucun appel'} ; ${sources.join(' / ') || 'aucune source'}`,
      );
    }
    return page?.[1] ?? '';
  };
  const ficheContact = fiche('ecole-au-contact');
  const ficheEnseigne = fiche('ecole-a-l-enseigne');
  constat(ficheContact !== '' && ficheEnseigne !== '', 'Les deux fiches publiées sont construites');
  constat(
    ficheContact.includes(`tel:+${N.contact}`) &&
      ficheContact.includes('Numéro communiqué par l’école'),
    'Fiche au numéro autorisé : « Appeler » et le téléphone visent le contact autorisé, avec sa source',
  );
  constat(
    ficheEnseigne.includes(`tel:+${N.enseigneSeule}`) &&
      ficheEnseigne.includes('Numéro relevé sur l’enseigne.'),
    'Fiche sans contact autorisé : le repli de l’enseigne, sa provenance écrite',
  );
  const fuite = (valeur) =>
    textes.filter(([, t]) => t.includes(valeur)).map(([f]) => f.slice(sortie.length));
  constat(
    fuite(N.enseigneDuContact).length === 0,
    'Le numéro d’enseigne d’une école au contact autorisé : dans aucun fichier produit',
  );
  constat(
    fuite(N.brouillon).length === 0 && fuite('École en brouillon').length === 0,
    'L’école en brouillon : nulle part',
  );
  constat(fuite(ada.id).length === 0, 'L’auteur de la position : nulle part');
} catch (e) {
  echecs += 1;
  console.error(`\nArrêt : ${e instanceof Error ? e.message : e}`);
} finally {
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
