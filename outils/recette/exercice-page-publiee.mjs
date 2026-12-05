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
//   4. le circuit de bout en bout, horaires puis équipements, par la vraie API : l'école propose par l'adaptateur de
//      Mon école (`src/infra/supabase/espace-ecole.ts`, sa vraie session) ; un autre compte école et un compte sans mandat
//      sont refusés ; NTanova accepte (`decide_page_proposal`) ; la projection porte B aussitôt, le constat d'une lecture
//      d'avant (révision de A) laisse la correction acceptée, et l'école lit B « Acceptée, en attente de mise en ligne »
//      (`blocsDesCircuits`, la fonction de l'écran) ; une nouvelle lecture de la projection donne la révision acceptée, son
//      constat met la correction en ligne. Ce que sert une page réellement construite (A, C, B) :
//      `exercice-suivi-correction.mjs` ;
//   5. la pile effacée, vérifié.
import { spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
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

// L'adaptateur de Mon école, avec une vraie session (jetons d'un compte connecté par mot de passe sur la pile) : `astro:env`
// est remplacé par la pile ; la connexion Google est remplacée par `setSession`, le reste est le code de l'écran.
const SUPABASE_JS = createRequire(join(RACINE, 'package.json')).resolve('@supabase/supabase-js');
const ENV_ASTRO = join(dossier, 'astro-env.ts');
writeFileSync(
  ENV_ASTRO,
  `export const PUBLIC_SUPABASE_URL = process.env.RECETTE_URL;
export const PUBLIC_SUPABASE_PUBLISHABLE_KEY = process.env.RECETTE_CLE;
`,
);
const ECOLE = join(dossier, 'ecole.ts');
writeFileSync(
  ECOLE,
  `import { randomUUID } from 'node:crypto';
import { createClient } from ${JSON.stringify(SUPABASE_JS)};
import { creerEspaceEcole } from ${JSON.stringify(join(RACINE, 'src/infra/supabase/espace-ecole.ts'))};
import { blocsDesCircuits } from ${JSON.stringify(join(RACINE, 'src/modele/apercu-page.ts'))};
const [action, site, donnees] = process.argv.slice(2);
const env = process.env as Record<string, string>;
const port = creerEspaceEcole((stockage) => {
  const c = createClient(env.RECETTE_URL, env.RECETTE_CLE, {
    auth: { storage: stockage, persistSession: true, autoRefreshToken: false, detectSessionInUrl: false },
  });
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  (c.auth as any).signInWithIdToken = () =>
    c.auth.setSession({ access_token: env.RECETTE_ACCES, refresh_token: env.RECETTE_RENOUVEL });
  return c;
});
await port.session.connecterAvecGoogle('recette', 'recette');
const essai = async (geste: () => Promise<unknown>) => {
  try {
    const r = await geste();
    return { ok: true, n: Array.isArray(r) ? r.length : null };
  } catch (e) {
    return { ok: false, erreur: e instanceof Error ? e.name + ':' + ((e as { refus?: string }).refus ?? e.message) : String(e) };
  }
};
let sortie: unknown;
if (action === 'proposer-horaires') {
  const page = await port.pageHoraires(site);
  sortie = await port.proposerHoraires({ id: randomUUID(), siteId: site, base: page.base, horaires: JSON.parse(donnees) });
} else if (action === 'proposer-equipements') {
  const page = await port.pageEquipements(site);
  sortie = await port.proposerEquipements({ id: randomUUID(), siteId: site, base: page.base, changements: JSON.parse(donnees) });
} else if (action === 'lire') {
  const publiee = await port.pagePubliee(site);
  const propositions = await port.propositions(site);
  const propositionsEquipements = await port.propositionsEquipements(site);
  sortie = {
    publiee: publiee && {
      horaires: publiee.horaires ?? [],
      equipements: (publiee.equipements ?? []).map((q) => q.cle + ':' + q.etat).sort(),
      revisionHoraires: publiee.revisionHoraires ?? null,
      revisionEquipements: publiee.revisionEquipements ?? null,
    },
    statuts: [...propositions, ...propositionsEquipements].map((p) => p.statut),
    // La page servie n'est pas lue ici (pas de construction) : l'exercice du suivi la lit.
    blocs: blocsDesCircuits({ publiee, propositions, propositionsEquipements, saisies: [], servie: 'lecture' }),
  };
} else if (action === 'refus') {
  // Ce que l'écran de Mon école tenterait pour un site qui n'est pas le sien.
  sortie = {
    pageHoraires: await essai(() => port.pageHoraires(site)),
    pageEquipements: await essai(() => port.pageEquipements(site)),
    propositions: await essai(() => port.propositions(site)),
    proposer: await essai(() => port.proposerHoraires({ id: randomUUID(), siteId: site, base: JSON.parse(donnees), horaires: ['soir'] })),
  };
}
process.stdout.write(JSON.stringify(sortie));
`,
);
const ecole = (S, p, action, site, donnees) => {
  const r = spawnSync(
    JITI,
    [ECOLE, action, site, ...(donnees === undefined ? [] : [JSON.stringify(donnees)])],
    {
      encoding: 'utf8',
      cwd: RACINE,
      env: {
        ...process.env,
        JITI_ALIAS: JSON.stringify({ 'astro:env/client': ENV_ASTRO }),
        RECETTE_URL: S.API_URL,
        RECETTE_CLE: S.PUBLISHABLE_KEY,
        RECETTE_ACCES: p.jeton,
        RECETTE_RENOUVEL: p.renouvel,
      },
    },
  );
  if (r.status !== 0)
    throw new Error(`Mon école (${action}) : ${(r.stderr ?? '').trim().slice(-600)}`);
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
const ORIGINE = 'https://essai.recette.invalid';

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
  // 4. Le circuit, par la vraie API ----------------------------------------------------------------------------------------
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

  etape('Comptes, mandats et origine publique');
  sql(`
    update public.campuses set shifts = '{matin}', shifts_source = 'administration', shifts_declared_on = '2026-11-18'
    where id = '${E.publie}';
    insert into public.campus_facts (campus_id, key, value, source, observed_on) values
      ('${E.publie}', 'eau', 'present', 'terrain', '2026-11-18'),
      ('${E.publie}', 'cantine', 'absent', 'ecole', '2026-11-18');
    update prive.reglages_vitrine set origine_publique = '${ORIGINE}';
  `);
  const personnes = {};
  for (const cle of ['ada', 'directrice', 'voisine', 'passante']) {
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
  const { ada, directrice, voisine, passante } = personnes;
  sql(`insert into prive.admins (id) values ('${ada.id}');`);
  for (const p of Object.values(personnes)) {
    const r = await appel('/auth/v1/token?grant_type=password', {
      methode: 'POST',
      corps: { email: p.courriel, password: p.motDePasse },
    });
    if (r.statut !== 200) throw new Error(`Connexion de ${p.cle} : ${r.statut}`);
    p.jeton = r.json.access_token;
    p.renouvel = r.json.refresh_token;
  }
  const ouvrir = async (p, institution, site) => {
    const i = await rpc(
      'invite_school_member',
      {
        p_institution: institution,
        p_campus: site,
        p_scope: 'site',
        p_role: 'tient_la_page',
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
  };
  await ouvrir(directrice, I.ecole, E.publie);
  await ouvrir(voisine, I.autre, E.autre);
  console.log(
    'La directrice tient la page du site Centre ; la voisine, celle de l’autre école ; la passante n’a aucun mandat.',
  );

  const adresse = `${ORIGINE}${sql(`select '/ecoles/' || slug || '-' || public_number || '/' from public.campuses where id = '${E.publie}'`)}`;
  const statut = (id) => sql(`select status from prive.page_proposals where id = '${id}'`);
  const versionDe = (id) =>
    Number(sql(`select row_version from prive.page_proposals where id = '${id}'`));
  const accepter = (id) =>
    rpc(
      'decide_page_proposal',
      { p_id: id, p_row_version: versionDe(id), p_decision: 'accepter', p_message: null },
      ada.jeton,
    );
  const constater = (rubrique, revision) =>
    rpc(
      'record_public_revision',
      { p_campus: E.publie, p_rubric: rubrique, p_url: adresse, p_revision_seen: revision },
      ada.jeton,
    );
  const empreinte = () =>
    sql(`select concat_ws(' / ', (select shifts::text from public.campuses where id = '${E.publie}'),
           (select string_agg(key || ':' || value, ',' order by key) from public.campus_facts where campus_id = '${E.publie}'),
           (select count(*) from prive.page_proposals))`);

  // Une rubrique de bout en bout : `proposer` envoie B par l'adaptateur, `revision` lit la révision servie de la rubrique.
  const circuit = async ({ rubrique, nom, bloc, proposer, revision, attendu }) => {
    etape(`Le circuit des ${nom}`);
    const servie = ecole(S, directrice, 'lire', E.publie);
    const avant = servie.blocs[bloc];
    constat(
      avant.pastille === 'Publié' &&
        avant.famille === null &&
        avant.enregistre?.legende === 'Version publiée' &&
        !!avant.enregistre.texte,
      `Avant : « ${avant.enregistre?.texte} », publié (la projection lue, révision ${revision(servie.publiee).slice(0, 8)}…)`,
    );
    const texteA = avant.enregistre?.texte;
    const envoi = proposer();
    constat(
      envoi.statut === 'envoyee' && statut(envoi.id) === 'envoyee',
      'L’école propose par l’adaptateur de Mon école : envoyée',
    );
    const enRelecture = ecole(S, directrice, 'lire', E.publie).blocs[bloc];
    const texteB = enRelecture.correction?.texte;
    constat(
      enRelecture.pastille === 'Correction proposée' &&
        enRelecture.enregistre?.texte === texteA &&
        !!texteB &&
        texteB !== texteA,
      `L’école lit « Correction proposée » : « ${texteB} » chez NTanova, la version publiée inchangée`,
    );

    const a = await accepter(envoi.id);
    constat(
      a.statut === 200 && statut(envoi.id) === 'acceptee',
      'NTanova accepte (`decide_page_proposal`)',
    );
    const apres = ecole(S, directrice, 'lire', E.publie);
    constat(
      attendu(apres.publiee) && revision(apres.publiee) !== revision(servie.publiee),
      `La projection publique porte B aussitôt, avec une révision nouvelle (${JSON.stringify(apres.publiee?.[rubrique === 'horaires' ? 'horaires' : 'equipements'])}, ${revision(apres.publiee).slice(0, 8)}…)`,
    );
    const c0 = await constater(rubrique, revision(servie.publiee));
    constat(
      c0.statut === 200 && statut(envoi.id) === 'acceptee',
      'La page servie (construite avant) porte encore A : son constat laisse la correction acceptée',
    );
    const b = apres.blocs[bloc];
    constat(
      apres.statuts.includes('acceptee') &&
        b.pastille === 'Acceptée, en attente de mise en ligne' &&
        b.famille === null &&
        b.enregistre === null &&
        b.correction?.texte === texteB,
      `L’école lit B acceptée en attente (« ${b.correction?.texte} ») ; sans page servie lue, rien n’est donné pour la page`,
    );

    // La construction suivante lit la projection : la page servie porte B et sa révision.
    const reconstruite = ecole(S, directrice, 'lire', E.publie);
    const c1 = await constater(rubrique, revision(reconstruite.publiee));
    constat(
      c1.statut === 200 && statut(envoi.id) === 'en_ligne',
      'Après la mise à jour, le constat lit la révision acceptée : en ligne',
    );
    const fin = ecole(S, directrice, 'lire', E.publie).blocs[bloc];
    constat(
      fin.pastille === 'Sur votre page' &&
        fin.famille?.legende === 'Constaté sur votre page par NTanova' &&
        fin.famille.texte === texteB &&
        fin.correction === null,
      `L’école lit « Sur votre page » : « ${fin.famille?.texte} »`,
    );
  };

  // Les refus : un compte école d'une autre école, un compte sans mandat. Ni lecture, ni envoi, ni décision.
  etape('Les refus des droits');
  const baseDirectrice = (
    await rpc('my_campus_page', { p_campus: E.publie, p_rubric: 'horaires' }, directrice.jeton)
  ).json?.[0]?.base;
  constat(!!baseDirectrice, 'La directrice lit la base de ses horaires');
  const avantRefus = empreinte();
  for (const p of [voisine, passante]) {
    const lu = await rpc('my_campus_page', { p_campus: E.publie, p_rubric: 'horaires' }, p.jeton);
    const suivi = await rpc('my_page_proposals', { p_campus: E.publie }, p.jeton);
    const envoi = await rpc(
      'submit_page_proposal',
      {
        p_id: randomUUID(),
        p_campus: E.publie,
        p_rubric: 'horaires',
        p_base: baseDirectrice,
        p_proposed: { shifts: ['soir'] },
      },
      p.jeton,
    );
    const envoiE = await rpc(
      'submit_page_proposal',
      {
        p_id: randomUUID(),
        p_campus: E.publie,
        p_rubric: 'equipements',
        p_base: (
          await rpc(
            'my_campus_page',
            { p_campus: E.publie, p_rubric: 'equipements' },
            directrice.jeton,
          )
        ).json?.[0]?.base,
        p_proposed: { changes: [{ key: 'electricite', value: 'present' }] },
      },
      p.jeton,
    );
    const refuse = (r) => r.statut >= 400 || (Array.isArray(r.json) && r.json.length === 0);
    constat(
      refuse(lu) && refuse(suivi) && envoi.statut >= 400 && envoiE.statut >= 400,
      `${p.cle === 'voisine' ? 'Un autre compte école' : 'Un compte sans mandat'} ne lit ni la page ni le suivi, n’envoie rien (${[lu, suivi, envoi, envoiE].map((r) => `${r.statut} ${r.json?.code ?? ''}`.trim()).join(', ')})`,
    );
    const parLEcran = ecole(S, p, 'refus', E.publie, baseDirectrice);
    constat(
      !parLEcran.pageHoraires.ok &&
        !parLEcran.pageEquipements.ok &&
        !parLEcran.proposer.ok &&
        (!parLEcran.propositions.ok || parLEcran.propositions.n === 0),
      `Par l’adaptateur de Mon école, même refus (${Object.entries(parLEcran)
        .map(([k, v]) => `${k} ${v.ok ? `ok ${v.n}` : v.erreur}`)
        .join(', ')})`,
    );
  }
  constat(
    empreinte() === avantRefus,
    'Rien n’a changé : ni horaires, ni équipements, ni proposition',
  );

  await circuit({
    rubrique: 'horaires',
    nom: 'horaires',
    bloc: 'horaires',
    proposer: () => ecole(S, directrice, 'proposer-horaires', E.publie, ['matin', 'apres_midi']),
    revision: (p) => p?.revisionHoraires ?? '',
    // La projection garde l'ordre de la base ; l'écran remet les horaires dans l'ordre de la journée.
    attendu: (p) =>
      JSON.stringify([...(p?.horaires ?? [])].sort()) === JSON.stringify(['apres_midi', 'matin']),
  });

  // Une décision d'un compte école sur une proposition ouverte : refusée, elle reste à relire.
  etape('Une décision hors administration');
  const ouverte = ecole(S, directrice, 'proposer-equipements', E.publie, [
    { cle: 'cantine', nom: null, etat: 'present', precision: 'Repas chauds' },
    { cle: 'electricite', nom: null, etat: 'present', precision: null },
  ]);
  const decisions = [];
  for (const p of [directrice, voisine, passante]) {
    decisions.push(
      await rpc(
        'decide_page_proposal',
        {
          p_id: ouverte.id,
          p_row_version: versionDe(ouverte.id),
          p_decision: 'accepter',
          p_message: null,
        },
        p.jeton,
      ),
    );
  }
  constat(
    decisions.every((r) => r.statut === 401 || r.statut === 403) &&
      statut(ouverte.id) === 'envoyee',
    `La directrice, la voisine et la passante ne décident pas (${decisions.map((r) => r.statut).join(', ')}) : la proposition reste envoyée`,
  );
  // Retirée par la directrice : le circuit des équipements repart d'une page sans proposition ouverte.
  const retrait = await rpc(
    'withdraw_page_proposal',
    { p_id: ouverte.id, p_row_version: versionDe(ouverte.id) },
    directrice.jeton,
  );
  if (retrait.statut !== 200)
    throw new Error(`Retrait : ${retrait.statut} ${JSON.stringify(retrait.json)}`);

  await circuit({
    rubrique: 'equipements',
    nom: 'équipements et services',
    bloc: 'equipements',
    proposer: () =>
      ecole(S, directrice, 'proposer-equipements', E.publie, [
        { cle: 'cantine', nom: null, etat: 'present', precision: 'Repas chauds' },
        { cle: 'electricite', nom: null, etat: 'present', precision: null },
      ]),
    revision: (p) => p?.revisionEquipements ?? '',
    attendu: (p) =>
      JSON.stringify(p?.equipements) ===
      JSON.stringify(['cantine:present', 'eau:present', 'electricite:present']),
  });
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
