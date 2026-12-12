#!/usr/bin/env node
// La publication ciblée des fiches (ticket 311), par la VRAIE API, sur la pile ÉPHÉMÈRE `source`, avec des comptes et des
// écoles fictifs : les mêmes écoles, le même relais, les mêmes valeurs et les mêmes latences que l'exercice du rendu à la
// demande, pour comparer. À la main, jamais en CI :
//
//   node outils/recette/exercice-publication.mjs [--mesures chemin.json]
//
// `NTANOVA_JOURNAL=<fichier>` garde le journal de Wrangler.
//
// Le Worker ne lit la base qu'à travers un relais local qui compte les requêtes et sait la ralentir, la retenir ou la
// couper. Le script montre la fiche construite qui ne bouge pas, puis la publication d'une seule fiche : la même page que la
// construction, vingt corrections mesurées, un refus, l'ordre inversé à cache chaud, les pannes (base, écriture, arrêt
// brutal), les retraits (pendant un calcul, à cache chaud), le retour à la construction complète et les coûts. La pile, les
// serveurs et les constructions sont effacés à la fin.
import { spawn, spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import {
  closeSync,
  existsSync,
  mkdtempSync,
  openSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { gzipSync } from 'node:zlib';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
const WRANGLER = join(RACINE, 'node_modules/.bin/wrangler');
const PORT_SITE = 4491;
const PORT_RELAIS = 4492;
const PORT_INSPECTEUR = 9491;
// La construction avec publication a son dossier : le `dist` du serveur local, s'il y en a un, n'est jamais touché.
const CONSTRUIT = join(RACINE, '.publication');
const ORIGINE = `http://127.0.0.1:${PORT_SITE}`;
const BASE_RELAIS = `http://127.0.0.1:${PORT_RELAIS}`;
const SECRET = randomUUID();
// Courts pour l'exercice (réels : 2, 10, 30, 120, 600 s) : cinq essais en une quinzaine de secondes.
const DELAIS = '1,2,4,8';
const ESSAIS = 20;
const ATTENTE_MAX_MS = 60_000;
const LATENCE_SIMULEE_MS = 150;
const PAS_MS = 50;
const sortieMesures = process.argv.includes('--mesures')
  ? process.argv[process.argv.indexOf('--mesures') + 1]
  : null;

const env = {
  ...process.env,
  NTANOVA_RECETTE_JETON: randomUUID(),
  NTANOVA_RECETTE_PID: String(process.pid),
};
const travail = mkdtempSync(join(tmpdir(), 'ntanova-publication-'));
const mesures = { essais: [], couts: {}, pannes: {}, constats: [] };

let echecs = 0;
const constat = (vrai, texte) => {
  mesures.constats.push({ ok: Boolean(vrai), texte });
  if (!vrai) echecs += 1;
  console.log(`${vrai ? 'OK    ' : 'ÉCHEC '} ${texte}`);
};
const limite = (texte) => {
  (mesures.limites ??= []).push(texte);
  console.log(`LIMITE ${texte}`);
};
const etape = (titre) => console.log(`\n— ${titre}`);
const pile = (args, entree) => {
  const r = spawnSync(PILE, args, { encoding: 'utf8', env, input: entree });
  if (r.status !== 0) throw new Error(`pile-ephemere ${args[0]} : ${(r.stderr ?? '').trim()}`);
  return (r.stdout ?? '').trim();
};
const sql = (requete) => pile(['psql', 'source', '-Atc', requete]);
const pause = (ms) => new Promise((r) => setTimeout(r, ms));
const tri = (v) => [...v].sort((a, b) => a - b);
const mediane = (v) => tri(v)[Math.floor((v.length - 1) / 2)];
const centile95 = (v) => tri(v)[Math.ceil(v.length * 0.95) - 1];
const sansDate = (html) => html.replaceAll(/ data-construite-le="[^"]*"/g, '');
const premierEcart = (attendu, servi) => {
  let i = 0;
  while (i < attendu.length && attendu[i] === servi[i]) i += 1;
  return `\n       construite : …${attendu.slice(Math.max(0, i - 80), i + 120)}\n       calculée   : …${servi.slice(Math.max(0, i - 80), i + 120)}`;
};

// L'oracle des horaires visibles, écrit à part du code éprouvé.
const LIBELLE = {
  matin: 'Le matin',
  apres_midi: 'L’après-midi',
  journee: 'Toute la journée',
  soir: 'Le soir',
};
const libellesAttendus = (valeurs) => {
  const ordre = Object.keys(LIBELLE).filter((h) => valeurs.includes(h));
  if (ordre.length === 1 && (ordre[0] === 'matin' || ordre[0] === 'apres_midi'))
    return `${LIBELLE[ordre[0]]} seulement`;
  return ordre.map((h) => LIBELLE[h]).join(' | ');
};
const TOUS_LES_LIBELLES = new Set(Object.values(LIBELLE).flatMap((l) => [l, `${l} seulement`]));
const libellesVisibles = (html) =>
  [...html.matchAll(/<li class="etiquette-type"[^>]*>\s*([^<]*?)\s*<\/li>/g)]
    .map((m) => m[1])
    .filter((t) => TOUS_LES_LIBELLES.has(t))
    .join(' | ');

// Le relais devant la base : il compte, ralentit, retient ou coupe ; les décisions de NTanova passent à côté de lui.
const relais = {
  journal: [],
  octets: 0,
  latence: 0,
  coupee: false,
  retenir: null,
  /** @type {Promise<unknown> | null} */
  liberer: null,
  retenues: 0,
};
const serveurRelais = createServer(async (req, res) => {
  const morceaux = [];
  for await (const m of req) morceaux.push(m);
  relais.journal.push(req.url);
  if (relais.coupee) {
    res.writeHead(503, { 'Content-Type': 'application/json' });
    res.end('{"message":"base coupée (essai)"}');
    return;
  }
  const entetes = Object.fromEntries(
    Object.entries(req.headers).filter(([n]) =>
      ['apikey', 'authorization', 'content-type', 'prefer', 'range', 'accept'].includes(n),
    ),
  );
  const amont = await fetch(`${relais.cible}${req.url}`, {
    method: req.method,
    headers: entetes,
    ...(morceaux.length ? { body: Buffer.concat(morceaux) } : {}),
  });
  const octets = Buffer.from(await amont.arrayBuffer());
  relais.octets += octets.length;
  if (relais.latence) await pause(relais.latence);
  if (relais.retenir && req.url.includes(relais.retenir)) {
    relais.retenues += 1;
    relais.retenir = null;
    await relais.liberer;
  }
  if (res.destroyed) return;
  res.writeHead(amont.status, {
    'Content-Type': amont.headers.get('content-type') ?? 'application/json',
  });
  res.end(octets);
});
/** Retient la prochaine réponse qui contient `motif` ; rend le geste qui la libère. La donnée est déjà lue. */
const retenirLaProchaine = (motif) => {
  let liberer;
  relais.liberer = new Promise((r) => (liberer = r));
  relais.retenues = 0;
  relais.retenir = motif;
  return liberer;
};
// La lecture de vérification d'un calcul : la dernière avant l'écriture.
const VERIFICATION = 'select=slug,shifts,shifts_revision';

let serveur = null;
const arreterServeur = async (signal = 'SIGTERM') => {
  if (!serveur) return;
  const enfant = serveur;
  serveur = null;
  process.kill(-enfant.pid, signal);
  await new Promise((r) => enfant.once('close', r));
};
const demarrerServeur = async (configuration, options = []) => {
  await arreterServeur();
  const journal = process.env.NTANOVA_JOURNAL ? openSync(process.env.NTANOVA_JOURNAL, 'a') : null;
  // Son propre groupe de processus : l'arrêt ne touche que ce que ce script a lancé.
  serveur = spawn(
    WRANGLER,
    ['dev', '-c', configuration, '--ip', '127.0.0.1', '--port', String(PORT_SITE), ...options],
    {
      cwd: RACINE,
      env: { ...process.env, WRANGLER_SEND_METRICS: 'false' },
      stdio: journal ? ['ignore', journal, journal] : 'ignore',
      detached: true,
    },
  );
  if (journal) closeSync(journal);
  for (let i = 0; i < 90; i += 1) {
    if (
      await fetch(`${ORIGINE}/robots.txt`).then(
        (r) => r.ok,
        () => false,
      )
    )
      return;
    await pause(1000);
  }
  throw new Error('Wrangler ne répond pas');
};
const demarrerPublication = (droits, etatDir, options = []) =>
  demarrerServeur(join(CONSTRUIT, 'server/wrangler.json'), [
    '--persist-to',
    etatDir,
    '--inspector-port',
    String(PORT_INSPECTEUR),
    '--var',
    `PUBLICATION_SECRET:${SECRET}`,
    '--var',
    `PUBLICATION_DROITS:${droits}`,
    '--var',
    'PUBLICATION_ESSAI:oui',
    '--var',
    `PUBLICATION_DELAIS:${DELAIS}`,
    ...options,
  ]);

/** Le temps CPU (secondes) cumulé par les processus `workerd` de ce serveur, et d'eux seuls. */
const cpuDuWorker = () => {
  const pids = spawnSync('pgrep', ['-g', String(serveur.pid), 'workerd'], {
    encoding: 'utf8',
  }).stdout.trim();
  if (!pids) throw new Error('Processus workerd introuvable.');
  const temps = spawnSync('ps', ['-o', 'time=', '-p', pids.split('\n').join(',')], {
    encoding: 'utf8',
  }).stdout;
  return temps
    .trim()
    .split('\n')
    .reduce(
      (somme, t) =>
        somme +
        t
          .trim()
          .split(':')
          .reduce((s, x) => s * 60 + Number(x), 0),
      0,
    );
};

const lire = async (chemin, options = {}) => {
  const debut = performance.now();
  const r = await fetch(`${ORIGINE}${chemin}`, { redirect: 'manual', ...options });
  const html = await r.text();
  return {
    statut: r.status,
    html,
    ms: performance.now() - debut,
    origine: r.headers.get('x-ntanova-fiche'),
    entetes: r.headers,
    revision: /data-revision-horaires="([^"]*)"/.exec(html)?.[1] ?? null,
    libelles: libellesVisibles(html),
  };
};
const administration = async (chemin, { methode = 'GET', corps, secret = SECRET } = {}) => {
  const r = await fetch(`${ORIGINE}/_publication/${chemin}`, {
    method: methode,
    headers: secret ? { Authorization: `Bearer ${secret}` } : {},
    ...(corps === undefined ? {} : { body: JSON.stringify(corps) }),
  });
  const texte = await r.text();
  return {
    statut: r.status,
    json: r.headers.get('content-type')?.includes('json') ? JSON.parse(texte) : null,
  };
};
const evenement = async (type, numero) => {
  const r = await administration('evenements', { methode: 'POST', corps: { type, numero } });
  if (r.statut !== 202) throw new Error(`événement ${type} ${numero} : ${r.statut}`);
  return r.json;
};
const etatRegistre = async () => (await administration('etat')).json;
const jusqua = async (quoi, condition, delaiMs = ATTENTE_MAX_MS) => {
  const debut = performance.now();
  for (;;) {
    const v = await condition();
    if (v) return v;
    if (performance.now() - debut > delaiMs) throw new Error(`Attente dépassée : ${quoi}`);
    await pause(PAS_MS);
  }
};
const tache = async (id) => (await etatRegistre()).taches.find((t) => t.id === id);
const tacheFinie = (id) =>
  jusqua(`tâche ${id}`, async () => {
    const t = await tache(id);
    return t && !['attente', 'en_cours'].includes(t.etat) ? t : null;
  });

const construire = async (dossier, publication) => {
  const debut = Date.now();
  const enfant = spawn('pnpm', ['exec', 'astro', 'build', '--outDir', dossier], {
    cwd: RACINE,
    env: {
      ...process.env,
      FICHES_GENEREES: publication ? 'oui' : '',
      PUBLIC_ADAPTATEUR: 'supabase',
      PUBLIC_SUPABASE_URL: BASE_RELAIS,
      PUBLIC_SUPABASE_PUBLISHABLE_KEY: relais.cle,
      PUBLIC_WHATSAPP: '242000000000',
      ASTRO_TELEMETRY_DISABLED: '1',
    },
  });
  let sortie = '';
  enfant.stdout.on('data', (d) => (sortie += d));
  enfant.stderr.on('data', (d) => (sortie += d));
  const code = await new Promise((r) => enfant.on('close', r));
  // La construction avec adaptateur laisserait `wrangler deploy` pointer sur elle : la redirection est retirée aussitôt.
  rmSync(join(RACINE, '.wrangler/deploy'), { recursive: true, force: true });
  if (code !== 0) throw new Error(`Construction : ${sortie.slice(-1200)}`);
  return Math.round((Date.now() - debut) / 1000);
};
const servirStatique = async (dossier) => {
  const configuration = join(travail, 'statique.json');
  writeFileSync(
    configuration,
    JSON.stringify({
      name: 'ntanova-recette-statique',
      compatibility_date: '2026-10-15',
      assets: {
        directory: dossier,
        not_found_handling: '404-page',
        html_handling: 'auto-trailing-slash',
      },
    }),
  );
  await demarrerServeur(configuration, ['--persist-to', join(travail, 'etat-statique')]);
};

let verrouille = false;
try {
  etape('Verrou, pile éphémère et écoles fictives');
  console.log(pile(['verrouiller']));
  verrouille = true;
  console.log(pile(['demarrer', 'source']));
  const S = JSON.parse(pile(['etat', 'source']));
  for (const a of [S.API_URL, S.DB_URL]) {
    const u = new URL(a);
    if (u.hostname !== '127.0.0.1' || !u.port.startsWith('564'))
      throw new Error(`Cible refusée : ${u.host}`);
  }
  relais.cible = S.API_URL;
  relais.cle = S.PUBLISHABLE_KEY;
  await new Promise((r) => serveurRelais.listen(PORT_RELAIS, '127.0.0.1', r));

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
    return { statut: r.status, json: texte ? JSON.parse(texte) : null };
  };
  const rpc = async (fonction, corps, jeton) => {
    const r = await appel(`/rest/v1/rpc/${fonction}`, { methode: 'POST', corps, jeton });
    if (r.statut >= 300) throw new Error(`${fonction} : ${r.statut} ${JSON.stringify(r.json)}`);
    return r.json;
  };

  const INSTITUTION = {
    palmiers: 'a3000000-0000-4000-8000-00000000d001',
    manguiers: 'a3000000-0000-4000-8000-00000000d002',
    fleuve: 'a3000000-0000-4000-8000-00000000d003',
    lointaine: 'a3000000-0000-4000-8000-00000000d004',
    neuve: 'a3000000-0000-4000-8000-00000000d005',
  };
  // La cible (Palmiers), son autre site, le témoin (Manguiers), une voisine (Fleuve) et une école à plus de cinq kilomètres.
  const SITE = {
    cible: 'b3000000-0000-4000-8000-00000000d011',
    annexe: 'b3000000-0000-4000-8000-00000000d012',
    temoin: 'b3000000-0000-4000-8000-00000000d021',
    voisine: 'b3000000-0000-4000-8000-00000000d031',
    loin: 'b3000000-0000-4000-8000-00000000d041',
    jamaisVue: 'b3000000-0000-4000-8000-00000000d051',
  };
  sql(`
    insert into public.institutions (id, name, kind) values
      ('${INSTITUTION.palmiers}', '[Exemple] École des Palmiers', 'privee'),
      ('${INSTITUTION.manguiers}', '[Exemple] Complexe scolaire Les Manguiers', 'privee'),
      ('${INSTITUTION.fleuve}', '[Exemple] Groupe scolaire du Fleuve', 'privee'),
      ('${INSTITUTION.lointaine}', '[Exemple] École Lointaine', 'privee'),
      ('${INSTITUTION.neuve}', '[Exemple] École Jamais Visitée', 'privee');
    insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication, position, surveyed_at,
      neighbourhood, landmark, shifts, shifts_source, shifts_declared_on, teaching_languages, languages_source, languages_declared_on)
    select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, 'publiee',
      extensions.st_setsrid(extensions.st_makepoint(v.lon, v.lat), 4326), '2026-11-02 09:00+00',
      'Quartier exemple', 'Près du marché exemple', '{matin}', 'administration', '2026-11-18', '{francais}', 'ecole', '2026-11-18'
    from (values
      ('${SITE.cible}', '${INSTITUTION.palmiers}', 'exemple-palmiers', 'Centre', 11.8700, -4.7900),
      ('${SITE.annexe}', '${INSTITUTION.palmiers}', 'exemple-palmiers-annexe', 'Annexe', 11.8900, -4.8000),
      ('${SITE.temoin}', '${INSTITUTION.manguiers}', 'exemple-manguiers', null, 11.8710, -4.7910),
      ('${SITE.voisine}', '${INSTITUTION.fleuve}', 'exemple-fleuve', null, 11.8720, -4.7880),
      ('${SITE.loin}', '${INSTITUTION.lointaine}', 'exemple-lointaine', null, 11.9700, -4.7900),
      ('${SITE.jamaisVue}', '${INSTITUTION.neuve}', 'exemple-jamais-visitee', null, 11.7700, -4.7900)
    ) v(id, inst, slug, label, lon, lat)
    cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;
    insert into public.campus_cycles (campus_id, cycle)
    select id, 'primaire' from public.campuses where id::text like 'b3000000-%';`);

  const personnes = {};
  for (const cle of ['ada', 'rose']) {
    const p = { courriel: `${cle}@recette.invalid`, motDePasse: `recette-${randomUUID()}` };
    const r = await appel('/auth/v1/admin/users', {
      methode: 'POST',
      cle: S.SECRET_KEY,
      jeton: S.SECRET_KEY,
      corps: {
        email: p.courriel,
        password: p.motDePasse,
        email_confirm: true,
        user_metadata: { full_name: cle },
      },
    });
    if (r.statut !== 200) throw new Error(`Compte ${cle} : ${r.statut}`);
    p.id = r.json.id;
    const s = await appel('/auth/v1/token?grant_type=password', {
      methode: 'POST',
      corps: { email: p.courriel, password: p.motDePasse },
    });
    p.jeton = s.json.access_token;
    personnes[cle] = p;
  }
  const { ada, rose } = personnes;
  sql(`insert into prive.admins (id) values ('${ada.id}');`);
  const [invitation] = await rpc(
    'invite_school_member',
    {
      p_institution: INSTITUTION.palmiers,
      p_campus: SITE.cible,
      p_scope: 'site',
      p_role: 'tient_la_page',
      p_email: rose.courriel,
      p_channel: 'appel',
      p_verified_at: new Date(Date.now() - 3_600_000).toISOString(),
      p_function: 'Secrétaire',
    },
    ada.jeton,
  );
  await rpc('accept_school_invitation', { p_token: invitation.token }, rose.jeton);
  sql(`update prive.reglages_vitrine set origine_publique = '${ORIGINE}'`);

  const champ = (site, colonne) =>
    sql(`select ${colonne} from public.campuses where id = '${site}'`);
  const CHEMIN = Object.fromEntries(
    Object.entries(SITE).map(([k, id]) => [
      k,
      `/ecoles/${champ(id, "slug || '-' || public_number")}/`,
    ]),
  );
  const NUMERO = Object.fromEntries(
    Object.entries(SITE).map(([k, id]) => [k, Number(champ(id, 'public_number'))]),
  );
  // La révision acceptée, lue par l'API et non par le relais, et sans le coût d'un `docker exec`.
  const revision = async (site) =>
    (
      await appel(
        `/rest/v1/public_campuses?select=shifts_revision&public_number=eq.${NUMERO[site]}`,
      )
    ).json[0]?.shifts_revision ?? null;
  const versionDe = (id) =>
    Number(sql(`select row_version from prive.page_proposals where id = '${id}'`));
  const statut = (id) => sql(`select status from prive.page_proposals where id = '${id}'`);
  const proposer = async (shifts) => {
    const [page] = await rpc(
      'my_campus_page',
      { p_campus: SITE.cible, p_rubric: 'horaires' },
      rose.jeton,
    );
    const id = randomUUID();
    await rpc(
      'submit_page_proposal',
      {
        p_id: id,
        p_campus: SITE.cible,
        p_rubric: 'horaires',
        p_base: page.base,
        p_proposed: { shifts },
      },
      rose.jeton,
    );
    return id;
  };
  const decider = async (id, decision, message = null) => {
    const v = versionDe(id);
    await rpc(
      'decide_page_proposal',
      { p_id: id, p_row_version: v, p_decision: decision, p_message: message },
      ada.jeton,
    );
    return performance.now();
  };
  const constater = (vue) =>
    rpc(
      'record_public_revision',
      {
        p_campus: SITE.cible,
        p_rubric: 'horaires',
        p_url: `${ORIGINE}${CHEMIN.cible}`,
        p_revision_seen: vue,
      },
      ada.jeton,
    );
  const retirer = (site) =>
    rpc(
      'retire_campus',
      { p_campus: SITE[site], p_reason: 'demande_ecole', p_note: null },
      ada.jeton,
    );
  const publier = (site) => evenement('publication', NUMERO[site]);
  const publierEtAttendre = async (site) => {
    const { tache: id } = await publier(site);
    const t = await tacheFinie(id);
    if (t.etat !== 'faite') throw new Error(`Publication ${site} : ${t.etat} ${t.erreur}`);
    return t;
  };
  // 1. Aujourd'hui, et les deux constructions ------------------------------------------------------------------------------
  etape('Aujourd’hui : la fiche construite ne bouge pas sans nouvelle construction');
  const avant = join(travail, 'statique-avant');
  console.log(`construction complète : ${await construire(avant, false)} s`);
  console.log(`construction avec publication : ${await construire(CONSTRUIT, true)} s`);
  const client = join(CONSTRUIT, 'client');
  const changes = ['cible', 'temoin', 'annexe', 'voisine', 'loin', 'jamaisVue'].filter((k) => {
    const x = sansDate(readFileSync(join(avant, CHEMIN[k], 'index.html'), 'utf8'));
    const y = sansDate(readFileSync(join(client, CHEMIN[k], 'index.html'), 'utf8'));
    if (x !== y) console.log(`       ${k}${premierEcart(x, y)}`);
    return x !== y;
  });
  constat(
    changes.length === 0,
    `Avec le réglage, les fiches construites restent les fichiers d’aujourd’hui, à l’heure de construction près (${changes.length} écart(s))`,
  );
  await servirStatique(avant);
  const rev0 = await revision('cible');
  const p0 = await proposer(['matin', 'soir']);
  await decider(p0, 'accepter');
  const revP0 = await revision('cible');
  const fige = await lire(CHEMIN.cible);
  constat(
    revP0 !== rev0 && fige.revision === rev0 && statut(p0) === 'acceptee',
    'Correction acceptée : le fichier garde l’ancienne révision, rien n’est « en ligne »',
  );
  const reference = join(travail, 'statique-reference');
  await construire(reference, false);

  // 2. La même page, calculée à la publication -----------------------------------------------------------------------------
  etape('La même adresse, calculée à la publication (réglage « base »)');
  const etatDir = join(travail, 'etat');
  await demarrerPublication('base', etatDir);
  const avantEvenement = await lire(CHEMIN.cible);
  constat(
    avantEvenement.statut === 200 &&
      avantEvenement.origine === 'construite' &&
      avantEvenement.revision === rev0,
    'Sans événement, le fichier construit est servi tel quel',
  );
  const t0Premier = performance.now();
  await publier('cible');
  const premiere = await jusqua('première publication', async () => {
    const l = await lire(CHEMIN.cible);
    return l.revision === revP0 ? l : null;
  });
  mesures.couts.premierePublicationMs = Math.round(performance.now() - t0Premier);
  constat(
    premiere.origine === 'calculee' && premiere.libelles === libellesAttendus(['matin', 'soir']),
    `La révision acceptée est servie à l’adresse normale, sans construction (${mesures.couts.premierePublicationMs} ms, instance froide)`,
  );
  const [enLigne] = await constater(premiere.revision);
  constat(
    enLigne?.status === 'en_ligne' && statut(p0) === 'en_ligne',
    'Constat de la révision lue : « en ligne »',
  );
  for (const k of ['temoin', 'annexe', 'voisine', 'loin']) await publierEtAttendre(k);
  for (const k of ['cible', 'temoin', 'annexe', 'voisine', 'loin']) {
    const attendu = sansDate(readFileSync(join(reference, CHEMIN[k], 'index.html'), 'utf8'));
    const l = await lire(CHEMIN[k]);
    const servi = sansDate(l.html);
    constat(
      l.origine === 'calculee' && servi === attendu,
      `${k} : le HTML calculé est celui de la construction, à l’heure de construction près${servi === attendu ? '' : premierEcart(attendu, servi)}`,
    );
  }
  const calculee = await lire(CHEMIN.cible);
  const statique = await lire('/ecoles/');
  const EN_TETES = [
    'content-security-policy',
    'x-frame-options',
    'x-content-type-options',
    'referrer-policy',
    'permissions-policy',
  ];
  const statiqueCsp = /Content-Security-Policy: (.*)/.exec(
    readFileSync(join(reference, '_headers'), 'utf8'),
  )?.[1];
  constat(
    calculee.entetes.get('content-security-policy') === statiqueCsp &&
      calculee.entetes.get('x-frame-options') === 'DENY' &&
      calculee.entetes.get('cache-control') === 'public, max-age=0, must-revalidate' &&
      EN_TETES.slice(1, 4).every((n) => calculee.entetes.get(n) === statique.entetes.get(n)),
    'Mêmes en-têtes de sécurité (CSP comprise) et même règle de cache navigateur que les fichiers',
  );
  const manifestes = [];
  for (const v of ['/_publication.json', '/_publication%2Ejson', '/%5Fpublication.json']) {
    let r = await lire(v);
    const location = r.entetes.get('location');
    if (location) r = await lire(new URL(location, `${ORIGINE}${v}`).pathname);
    manifestes.push(r);
  }
  const sansSecret = await administration('etat', { secret: null });
  const mauvaisSecret = await administration('evenements', {
    methode: 'POST',
    secret: 'x',
    corps: { type: 'retrait', numero: NUMERO.cible },
  });
  const mauvaisCorps = await administration('evenements', {
    methode: 'POST',
    corps: { type: 'effacer', numero: 1 },
  });
  constat(
    manifestes.every((r) => r.statut === 404 && !r.html.includes('construitLe')) &&
      sansSecret.statut === 401 &&
      mauvaisSecret.statut === 401 &&
      mauvaisCorps.statut === 400,
    `Manifeste non servi ; administration fermée sans secret (${sansSecret.statut}, ${mauvaisSecret.statut}) et corps refusé (${mauvaisCorps.statut})`,
  );
  const court = await lire(`/ecoles/${NUMERO.cible}/`);
  const sansBarre = await lire(CHEMIN.cible.slice(0, -1));
  constat(
    court.statut === 200 &&
      court.html.includes(CHEMIN.cible) &&
      statique.statut === 200 &&
      !statique.origine &&
      sansBarre.statut === 307 &&
      sansBarre.entetes.get('location') === CHEMIN.cible,
    'Lien court, liste en fichiers ; sans la barre finale, redirection vers l’adresse canonique',
  );
  relais.journal.length = 0;
  const lue = await lire(CHEMIN.cible);
  const requetesVisite = relais.journal.length;
  const etag = lue.entetes.get('etag');
  const inchangee = await lire(CHEMIN.cible, { headers: { 'If-None-Match': etag } });
  const tete = await lire(CHEMIN.cible, { method: 'HEAD' });
  constat(
    requetesVisite === 1 && inchangee.statut === 304 && tete.statut === 200 && tete.html === '',
    `Visite d’une page calculée : une seule lecture (le droit de servir), aucun calcul ; 304 avec l’ETag ; HEAD sans corps (${requetesVisite})`,
  );

  // 3. Vingt corrections ---------------------------------------------------------------------------------------------------
  etape(`${ESSAIS} corrections : délai de la validation à la révision servie`);
  const VALEURS = [['matin'], ['apres_midi'], ['soir'], ['journee'], ['matin', 'apres_midi']];
  const revTemoin = await revision('temoin');
  const temoinAvant = sansDate((await lire(CHEMIN.temoin)).html);
  for (let i = 0; i < ESSAIS; i += 1) {
    relais.latence = i % 2 === 1 ? LATENCE_SIMULEE_MS : 0;
    const valeurs = VALEURS[i % VALEURS.length];
    const p = await proposer(valeurs);
    await lire(CHEMIN.cible); // la page d'avant, déjà servie
    const t0 = await decider(p, 'accepter');
    const { tache: id } = await publier('cible');
    const attendue = await revision('cible');
    let l = await lire(CHEMIN.cible);
    let t1 = performance.now();
    while (l.revision !== attendue && t1 - t0 < ATTENTE_MAX_MS) {
      await pause(PAS_MS);
      l = await lire(CHEMIN.cible);
      t1 = performance.now();
    }
    const temoin = await lire(CHEMIN.temoin);
    const juste =
      l.statut === 200 && l.revision === attendue && l.libelles === libellesAttendus(valeurs);
    if (juste) await constater(l.revision);
    const t = await tacheFinie(id);
    mesures.essais.push({
      essai: i + 1,
      valeur: valeurs.join('+'),
      latenceSimulee: relais.latence,
      attendue,
      lue: l.revision,
      visibles: l.libelles,
      delaiMs: Math.round(t1 - t0),
      publicationMs: Date.parse(t.fini_le) - Date.parse(t.cree_le),
      calculMs: t.rendu_ms,
      essaisDeLaTache: t.essais,
      origine: l.origine,
      temoinInchange:
        temoin.statut === 200 &&
        temoin.revision === revTemoin &&
        sansDate(temoin.html) === temoinAvant,
      etat: statut(p),
    });
  }
  relais.latence = 0;
  console.log(
    'essai  valeur              +latence  attendue / lue                        délai  calcul  témoin     état',
  );
  for (const e of mesures.essais)
    console.log(
      `${String(e.essai).padStart(5)}  ${e.valeur.padEnd(18)}  ${String(e.latenceSimulee).padStart(8)}  ${e.attendue === e.lue ? e.lue : `${e.attendue} / ${e.lue}`}  ${String(e.delaiMs).padStart(5)}  ${String(e.calculMs).padStart(6)}  ${e.temoinInchange ? 'inchangé' : 'CHANGÉ  '}   ${e.etat}`,
    );
  const reussis = mesures.essais.filter((e) => e.lue === e.attendue && e.delaiMs < ATTENTE_MAX_MS);
  const delais = mesures.essais.map((e) => e.delaiMs);
  mesures.delais = {
    reussis: reussis.length,
    mediane: mediane(delais),
    p95: centile95(delais),
    max: Math.max(...delais),
    calculMediane: mediane(mesures.essais.map((e) => e.calculMs)),
  };
  constat(
    reussis.length === ESSAIS &&
      mesures.essais.every((e) => e.temoinInchange && e.etat === 'en_ligne'),
    `${reussis.length}/${ESSAIS} corrections visibles en moins de 60 s ; médiane ${mesures.delais.mediane} ms, p95 ${mesures.delais.p95} ms ; témoin inchangé ; chacune « en ligne » après lecture`,
  );

  // 4. Un refus ------------------------------------------------------------------------------------------------------------
  etape('Une correction refusée');
  const avantRefus = await lire(CHEMIN.cible);
  const pRefus = await proposer(['journee', 'soir']);
  await decider(pRefus, 'refuser', 'Horaires à préciser.');
  await publierEtAttendre('cible'); // un événement de trop ne publie que ce que la base a accepté
  const apresRefus = await lire(CHEMIN.cible);
  constat(
    statut(pRefus) === 'refusee' &&
      apresRefus.revision === avantRefus.revision &&
      apresRefus.libelles === avantRefus.libelles &&
      !apresRefus.libelles.includes('Toute la journée') &&
      !apresRefus.libelles.includes('Le soir'),
    `Refusée : la fiche garde sa révision et ses horaires visibles (« ${apresRefus.libelles} »)`,
  );

  // 5. Les coûts (avant tout retrait) --------------------------------------------------------------------------------------
  etape('Coût d’une visite et d’une publication (sur cette machine)');
  const serie = async (chemin, latence, n = 40) => {
    relais.latence = latence;
    relais.journal.length = 0;
    relais.octets = 0;
    const temps = [];
    let inattendues = 0;
    for (let i = 0; i < n; i += 1) {
      const r = await lire(chemin);
      temps.push(r.ms);
      if (r.statut !== 200) inattendues += 1;
    }
    relais.latence = 0;
    return {
      msMediane: Math.round(mediane(temps)),
      msP95: Math.round(centile95(temps)),
      requetesParVisite: relais.journal.length / n,
      octetsBaseParVisite: Math.round(relais.octets / n),
      inattendues,
    };
  };
  const cpuParVisite = async (chemin, n = 40) => {
    const debut = cpuDuWorker();
    for (let i = 0; i < n; i += 1) await lire(chemin);
    await pause(300);
    return Number((((cpuDuWorker() - debut) / n) * 1000).toFixed(1));
  };
  const foule = async (chemin) => {
    relais.journal.length = 0;
    const reponses = await Promise.all(Array.from({ length: 20 }, () => lire(chemin)));
    return {
      visiteurs: 20,
      servies: reponses.filter((r) => r.statut === 200).length,
      requetesBase: relais.journal.length,
      msMax: Math.round(Math.max(...reponses.map((r) => r.ms))),
    };
  };
  const lignesParVisite = async (chemin, n = 40) => {
    const avant = (await etatRegistre()).compte;
    for (let i = 0; i < n; i += 1) await lire(chemin);
    const apres = (await etatRegistre()).compte;
    return {
      lues: (apres.lignesLues - avant.lignesLues) / n,
      ecrites: (apres.lignesEcrites - avant.lignesEcrites) / n,
    };
  };
  const visites = async (droits) => {
    const r = {
      registreParVisiteCalculee: await lignesParVisite(CHEMIN.temoin),
      registreParVisiteConstruite: await lignesParVisite(CHEMIN.jamaisVue),
      calculeeSansLatence: await serie(CHEMIN.temoin, 0),
      calculeeAvecLatence: await serie(CHEMIN.temoin, LATENCE_SIMULEE_MS, 12),
      construiteSansLatence: await serie(CHEMIN.jamaisVue, 0),
      cpuCalculeeMs: await cpuParVisite(CHEMIN.temoin),
      cpuConstruiteMs: await cpuParVisite(CHEMIN.jamaisVue),
      foule: await foule(CHEMIN.temoin),
    };
    constat(
      r.foule.servies === 20 && r.calculeeSansLatence.inattendues === 0,
      `Réglage « ${droits} » : vingt visites simultanées toutes servies (${r.foule.requetesBase} lectures de la base)`,
    );
    return r;
  };
  mesures.couts.base = await visites('base');
  // Une publication, dix fois : la base lue, ce qui est écrit, le calcul.
  const avantCompte = (await etatRegistre()).compte;
  relais.journal.length = 0;
  relais.octets = 0;
  const debutCpu = cpuDuWorker();
  const ids = [];
  // Sans relire l'état entre deux : la mesure de CPU ne compte que les publications.
  for (let i = 0; i < 10; i += 1) {
    ids.push((await publier('temoin')).tache);
    await pause(2000);
  }
  const cpuPublications = cpuDuWorker() - debutCpu;
  const etatApres = await etatRegistre();
  const apresCompte = etatApres.compte;
  const publications = etatApres.taches.filter((t) => ids.includes(t.id));
  constat(
    publications.length === 10 && publications.every((t) => t.etat === 'faite'),
    'Dix publications d’affilée de la même fiche : toutes faites',
  );
  const fiche = (await lire(CHEMIN.temoin)).html;
  mesures.couts.publication = {
    publicationMsMediane: mediane(
      publications.map((t) => Date.parse(t.fini_le) - Date.parse(t.cree_le)),
    ),
    publicationMsP95: centile95(
      publications.map((t) => Date.parse(t.fini_le) - Date.parse(t.cree_le)),
    ),
    calculMsMediane: mediane(publications.map((t) => t.rendu_ms)),
    requetesBase: relais.journal.length / 10,
    octetsBase: Math.round(relais.octets / 10),
    cpuProcessusMs: Number(((cpuPublications / 10) * 1000).toFixed(1)),
    lignesRegistreEcrites: (apresCompte.lignesEcrites - avantCompte.lignesEcrites) / 10,
    lignesRegistreLues: (apresCompte.lignesLues - avantCompte.lignesLues) / 10,
    octetsEcrits: Math.round((apresCompte.octetsEcrits - avantCompte.octetsEcrits) / 10),
    htmlOctets: Buffer.byteLength(fiche),
    htmlGzip: gzipSync(fiche).length,
  };
  mesures.couts.stockage = (await etatRegistre()).pages.map((p) => ({
    numero: p.numero,
    octets: p.octets,
  }));

  // 6. Ordre inversé à cache chaud (séquence du pilote) --------------------------------------------------------------------
  const sequenceOrdre = async (droits) => {
    etape(
      `A retenue, B publiée, A libérée, base coupée avant toute relecture (réglage « ${droits} »)`,
    );
    const pA = await proposer(['matin']);
    await decider(pA, 'accepter');
    const revA = await revision('cible');
    const liberer = retenirLaProchaine(VERIFICATION);
    const { tache: idA } = await publier('cible');
    await jusqua('A retenue', () => relais.retenues > 0);
    const pB = await proposer(['apres_midi']);
    await decider(pB, 'accepter');
    const revB = await revision('cible');
    await publier('cible');
    await jusqua('B servie', async () => (await lire(CHEMIN.cible)).revision === revB);
    liberer();
    relais.coupee = true;
    const finA = await tacheFinie(idA);
    const horsBase = await lire(CHEMIN.cible);
    relais.coupee = false;
    const ensuite = await lire(CHEMIN.cible);
    constat(
      finA.etat === 'ecartee' && finA.erreur === 'depassee',
      `Le calcul de A, fini après B, est écarté (${finA.etat}, ${finA.erreur})`,
    );
    const attenduHorsBase =
      droits === 'base'
        ? horsBase.statut === 503 && horsBase.revision === null
        : horsBase.statut === 200 && horsBase.revision === revB && horsBase.origine === 'calculee';
    constat(
      attenduHorsBase && horsBase.revision !== revA && ensuite.revision === revB,
      `Base coupée : ${horsBase.statut} ${horsBase.revision === revB ? 'B' : horsBase.revision === revA ? 'A' : 'sans contenu'} — jamais A ; au retour, B`,
    );
    await constater(ensuite.revision);
    constat(
      statut(pB) === 'en_ligne' && statut(pA) !== 'en_ligne',
      `B « en ligne » après lecture ; A ne l’est pas (${statut(pA)})`,
    );
    return {
      statut: horsBase.statut,
      revision: horsBase.revision === revB ? 'B' : (horsBase.revision ?? 'aucune'),
    };
  };
  mesures.pannes.ordreBase = await sequenceOrdre('base');

  // 7. Base injoignable, puis de retour ------------------------------------------------------------------------------------
  etape('Base injoignable pendant une publication, puis de retour (réglage « base »)');
  const servieAvant = await lire(CHEMIN.cible);
  const pPanne = await proposer(['soir']);
  await decider(pPanne, 'accepter');
  const revPanne = await revision('cible');
  relais.coupee = true;
  const { tache: idPanne } = await publier('cible');
  const enEchec = await jusqua('deux essais', async () => {
    const t = await tache(idPanne);
    return t.essais >= 2 && t.erreur ? t : null;
  });
  const pendant = await lire(CHEMIN.cible);
  relais.coupee = false;
  const tRetour = performance.now();
  const apres = await jusqua('publiée', async () => {
    const l = await lire(CHEMIN.cible);
    return l.revision === revPanne ? l : null;
  });
  mesures.pannes.repriseMs = Math.round(performance.now() - tRetour);
  constat(
    pendant.statut === 503 && pendant.revision === null && /refusée \(503\)/.test(enEchec.erreur),
    `Pendant la coupure : 503 sans contenu, l’échec se lit dans l’état du registre (essai ${enEchec.essais} : ${enEchec.erreur})`,
  );
  constat(
    apres.libelles === libellesAttendus(['soir']) && apres.statut === 200,
    `Au retour, la reprise publie seule (${mesures.pannes.repriseMs} ms après)`,
  );
  await constater(revPanne);
  const pLongue = await proposer(['journee']);
  await decider(pLongue, 'accepter');
  const revLongue = await revision('cible');
  relais.coupee = true;
  const tDebut = performance.now();
  const { tache: idLongue } = await publier('cible');
  const abandon = await tacheFinie(idLongue);
  mesures.pannes.abandonApresMs = Math.round(performance.now() - tDebut);
  relais.coupee = false;
  const toujours = await lire(CHEMIN.cible);
  constat(
    abandon.etat === 'echec' &&
      abandon.essais === 5 &&
      toujours.revision === revPanne &&
      toujours.revision !== servieAvant.revision,
    `Coupure plus longue que le budget : abandon observable après ${abandon.essais} essais (${mesures.pannes.abandonApresMs} ms), l’ancienne version complète reste`,
  );
  await publierEtAttendre('cible');
  constat(
    (await lire(CHEMIN.cible)).revision === revLongue,
    'Événement renvoyé : la correction paraît',
  );
  await constater(revLongue);
  relais.latence = 5000;
  const lente = await lire(CHEMIN.cible);
  relais.latence = 0;
  await pause(2500);
  constat(
    lente.statut === 503 && lente.ms < 4500,
    `Base trop lente (5 s) : droit de servir inconnu, 503 au bout du délai (${Math.round(lente.ms)} ms)`,
  );

  // 8. Panne pendant l'écriture --------------------------------------------------------------------------------------------
  etape('Panne pendant l’écriture, puis arrêt brutal pendant un calcul');
  const avantEcriture = await lire(CHEMIN.cible);
  const pEcriture = await proposer(['matin']);
  await decider(pEcriture, 'accepter');
  const revEcriture = await revision('cible');
  await administration('essai', { methode: 'POST', corps: { panne: 'ecriture' } });
  const { tache: idEcriture } = await publier('cible');
  const rate = await jusqua('échec d’écriture', async () => {
    const t = await tache(idEcriture);
    return t.erreur ? t : null;
  });
  const intacte = await lire(CHEMIN.cible);
  const finEcriture = await tacheFinie(idEcriture);
  const ecrite = await lire(CHEMIN.cible);
  constat(
    /écriture/.test(rate.erreur) &&
      intacte.revision === avantEcriture.revision &&
      sansDate(intacte.html) === sansDate(avantEcriture.html),
    `Écriture interrompue : la transaction est annulée, l’ancienne version complète reste (« ${rate.erreur} »)`,
  );
  constat(
    finEcriture.etat === 'faite' && finEcriture.essais === 2 && ecrite.revision === revEcriture,
    `La reprise écrit la page entière (essai ${finEcriture.essais})`,
  );
  await constater(revEcriture);
  const pArret = await proposer(['apres_midi']);
  await decider(pArret, 'accepter');
  const revArret = await revision('cible');
  const libererArret = retenirLaProchaine(VERIFICATION);
  const { tache: idArret } = await publier('cible');
  await jusqua('calcul retenu', () => relais.retenues > 0);
  await arreterServeur('SIGKILL');
  libererArret();
  const tArret = performance.now();
  await demarrerPublication('base', etatDir);
  const apresArret = await lire(CHEMIN.cible);
  const reprise = await jusqua(
    'reprise',
    async () => {
      const t = await tache(idArret);
      return t && t.etat === 'faite' ? t : null;
    },
    90_000,
  );
  mesures.pannes.repriseApresArretMs = Math.round(performance.now() - tArret);
  const enfin = await lire(CHEMIN.cible);
  constat(
    apresArret.statut === 200 && apresArret.revision === revEcriture,
    'Arrêt brutal pendant le calcul : au redémarrage, l’ancienne version complète est servie',
  );
  constat(
    enfin.revision === revArret && reprise.essais === 2,
    `La tâche interrompue reprend sans événement nouveau (${Math.round(mesures.pannes.repriseApresArretMs / 1000)} s après l’arrêt)`,
  );
  await constater(revArret);

  // 9. Retrait pendant une tâche -------------------------------------------------------------------------------------------
  etape('Retrait pendant un calcul');
  const libererLoin = retenirLaProchaine(VERIFICATION);
  const { tache: idLoin } = await publier('loin');
  await jusqua('calcul retenu', () => relais.retenues > 0);
  await retirer('loin');
  await evenement('retrait', NUMERO.loin);
  libererLoin();
  const finLoin = await tacheFinie(idLoin);
  await pause(300);
  const loin = await lire(CHEMIN.loin);
  const pageLoin = (await etatRegistre()).pages.find((p) => p.numero === NUMERO.loin);
  constat(
    finLoin.etat === 'annulee' &&
      loin.statut === 404 &&
      !loin.html.includes('Lointaine') &&
      pageLoin?.octets === null,
    `Retirée pendant le calcul : tâche ${finLoin.etat}, 404, aucune page gardée`,
  );
  const refusee = await publier('loin');
  constat(
    refusee.refus === 'retiree',
    'Un événement de publication après le retrait est refusé : seul un rétablissement le lève',
  );

  // 10. Réglage « registre » : disponibilité, ordre, retrait en panne et contournement -------------------------------------
  await demarrerPublication('registre', etatDir);
  mesures.pannes.ordreRegistre = await sequenceOrdre('registre');
  etape('Base coupée, réglage « registre »');
  relais.coupee = true;
  const horsCalculee = await lire(CHEMIN.cible);
  const horsConstruite = await lire(CHEMIN.jamaisVue);
  relais.coupee = false;
  constat(
    horsCalculee.statut === 200 &&
      horsCalculee.origine === 'calculee' &&
      horsConstruite.statut === 200,
    'Base coupée : la page calculée et le fichier construit restent servis (tout retrait passe par le registre)',
  );
  mesures.couts.registre = await visites('registre');
  etape('Retrait de la voisine quand la base devient illisible (réglage « registre »)');
  await lire(CHEMIN.voisine);
  await lire(CHEMIN.temoin);
  relais.coupee = true;
  await retirer('voisine');
  await evenement('retrait', NUMERO.voisine);
  const voisine = await lire(CHEMIN.voisine);
  const voisineCourt = await lire(`/ecoles/${NUMERO.voisine}/`);
  const temoinCoupe = await lire(CHEMIN.temoin);
  relais.coupee = false;
  constat(
    voisine.statut === 404 &&
      voisineCourt.statut === 404 &&
      !voisine.html.includes('Fleuve') &&
      temoinCoupe.statut === 503 &&
      !temoinCoupe.html.includes(CHEMIN.voisine),
    `Fiche et lien court : 404 ; le témoin qui la montrait : ${temoinCoupe.statut}, sans contenu`,
  );
  const temoinRepare = await jusqua('témoin recalculé', async () => {
    const l = await lire(CHEMIN.temoin);
    return l.statut === 200 ? l : null;
  });
  constat(
    temoinRepare.origine === 'calculee' &&
      !temoinRepare.html.includes(CHEMIN.voisine) &&
      !temoinRepare.html.includes('Fleuve'),
    'Au retour, le témoin se recalcule sans la retirée',
  );
  etape('Contournement : un retrait sans événement');
  await retirer('jamaisVue');
  const contourneeRegistre = await lire(CHEMIN.jamaisVue);
  if (contourneeRegistre.statut === 200)
    limite(
      'Réglage « registre » : un retrait fait sans événement (SQL, écran non relié) reste servi.',
    );
  await demarrerPublication('base', etatDir);
  const contourneeBase = await lire(CHEMIN.jamaisVue);
  constat(
    contourneeBase.statut === 404,
    `Réglage « base » : le même retrait sans événement donne ${contourneeBase.statut}`,
  );
  mesures.pannes.contournement = {
    registre: contourneeRegistre.statut,
    base: contourneeBase.statut,
  };

  // 11. Retrait de la cible à cache chaud, coupure avant la première visite (séquence du pilote) ----------------------------
  const sequenceRetrait = async (droits) => {
    etape(`Retrait de la cible, base coupée avant la première visite (réglage « ${droits} »)`);
    await publierEtAttendre('cible');
    await lire(CHEMIN.cible);
    const temoinAvecCible = await lire(CHEMIN.temoin);
    constat(
      temoinAvecCible.html.includes(CHEMIN.cible),
      'La fiche du témoin montre la cible parmi les écoles proches',
    );
    await retirer('cible');
    await evenement('retrait', NUMERO.cible);
    relais.coupee = true;
    const retiree = await lire(CHEMIN.cible);
    const retireeCourt = await lire(`/ecoles/${NUMERO.cible}/`);
    const voisin = await lire(CHEMIN.temoin);
    relais.coupee = false;
    constat(
      retiree.statut !== 200 &&
        !retiree.html.includes('Palmiers') &&
        retireeCourt.statut !== 200 &&
        !retireeCourt.html.includes('Palmiers') &&
        !voisin.html.includes(CHEMIN.cible) &&
        !voisin.html.includes(`/ecoles/${NUMERO.cible}/`),
      `Base coupée : fiche ${retiree.statut}, lien court ${retireeCourt.statut}, témoin ${voisin.statut} sans la retirée`,
    );
    const voisinRetabli = await jusqua('témoin', async () => {
      const l = await lire(CHEMIN.temoin);
      return l.statut === 200 ? l : null;
    });
    const encore = await lire(CHEMIN.cible);
    constat(
      encore.statut === 404 &&
        !voisinRetabli.html.includes(CHEMIN.cible) &&
        (await lire(`/ecoles/${NUMERO.cible}/`)).statut === 404,
      'Au retour : la retirée reste absente (404), le témoin recalculé ne la montre plus',
    );
    return { fiche: retiree.statut, court: retireeCourt.statut, temoin: voisin.statut };
  };
  mesures.pannes.retraitBase = await sequenceRetrait('base');
  etape('Rétablissement explicite');
  sql(
    `update public.campuses set publication = 'publiee', retired_at = null, retirement_reason = null, retirement_note = null where id = '${SITE.cible}'`,
  );
  await evenement('retablissement', NUMERO.cible);
  const revenue = await jusqua('rétablie', async () => {
    const l = await lire(CHEMIN.cible);
    return l.statut === 200 ? l : null;
  });
  constat(
    revenue.origine === 'calculee',
    'Rétablie : la fiche ne revient que recalculée, jamais le fichier d’avant',
  );
  await demarrerPublication('registre', etatDir);
  mesures.pannes.retraitRegistre = await sequenceRetrait('registre');

  etape('Autres écritures de l’adresse d’une fiche retirée (réglage « registre »)');
  const slug = CHEMIN.cible.slice('/ecoles/'.length, -1);
  const chiffres = String(NUMERO.cible);
  const encode = slug.replace(
    chiffres,
    `%${chiffres.charCodeAt(0).toString(16)}${chiffres.slice(1)}`,
  );
  const variantes = [
    `/ecoles/${slug}`,
    `/ecoles/${slug}/index.html`,
    `/ecoles/${slug}/index`,
    `/ecoles/${encode}/`,
    `//ecoles/${slug}/`,
    `/ecoles//${slug}/`,
    `/ecoles%2F${slug}/`,
    `/%65coles/${slug}/`,
    `/%65%63oles/${slug}`,
    `/ECOLES/${slug}/`,
    `/ecoles/${NUMERO.cible}`,
    `/ecoles/${slug}/photos/`,
    `/ecoles/${slug}.html`,
  ];
  const vues = [];
  for (const v of variantes) {
    const r = await lire(v);
    const location = r.entetes.get('location');
    const cible = location ? new URL(location, `${ORIGINE}${v}`) : null;
    const suite = cible ? await lire(`${cible.pathname}${cible.search}`) : null;
    vues.push({
      chemin: v,
      statut: r.statut,
      location,
      apres: suite?.statut ?? null,
      contenu: r.html.includes('Palmiers') || Boolean(suite?.html.includes('Palmiers')),
    });
  }
  mesures.pannes.variantes = vues;
  constat(
    vues.every((v) => !v.contenu),
    `Aucune autre écriture ne ressert la retirée : ${vues.map((v) => `${v.statut}${v.apres ? `→${v.apres}` : ''}`).join(' ')}`,
  );
  for (const v of vues.filter((v) => v.contenu)) console.log(`       resservie : ${v.chemin}`);

  // 12. Retour à la construction complète ----------------------------------------------------------------------------------
  etape('Retour arrière : la construction complète, avec les données d’aujourd’hui');
  await arreterServeur();
  const retour = join(travail, 'statique-retour');
  await construire(retour, false);
  await servirStatique(retour);
  const retourRetiree = await lire(CHEMIN.cible);
  const retourCourt = await lire(`/ecoles/${NUMERO.cible}/`);
  const retourTemoin = await lire(CHEMIN.temoin);
  constat(
    retourRetiree.statut === 404 &&
      retourCourt.statut === 404 &&
      retourTemoin.statut === 200 &&
      !retourTemoin.html.includes(CHEMIN.cible),
    'Reconstruit sans le registre : la retirée reste absente (404), le témoin est servi sans elle',
  );
  constat(
    existsSync(join(client, CHEMIN.cible, 'index.html')),
    'L’ancienne construction, elle, contient encore la retirée : sans le Worker, ne jamais la remettre en ligne',
  );
  await arreterServeur();
} catch (e) {
  echecs += 1;
  console.error(`\nArrêt : ${e instanceof Error ? e.stack : e}`);
} finally {
  await arreterServeur().catch(() => {});
  serveurRelais.close();
  serveurRelais.closeAllConnections();
  rmSync(CONSTRUIT, { recursive: true, force: true });
  rmSync(join(RACINE, '.wrangler/deploy'), { recursive: true, force: true });
  rmSync(travail, { recursive: true, force: true });
  if (verrouille) {
    etape('Nettoyage');
    try {
      console.log(pile(['liberer']));
    } catch (e) {
      echecs += 1;
      console.error(e instanceof Error ? e.message : e);
    }
  }
  if (sortieMesures) writeFileSync(sortieMesures, JSON.stringify(mesures, null, 2));
  const verifies = mesures.constats.filter((c) => c.ok).length;
  console.log(
    `\n${verifies} / ${mesures.constats.length} constats vérifiés${echecs ? `, ${echecs} échec(s)` : ''}.`,
  );
  process.exitCode = echecs ? 1 : 0;
}
