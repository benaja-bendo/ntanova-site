#!/usr/bin/env node
// Le rendu à la demande des fiches (ticket 311), par la VRAIE API, sur la pile ÉPHÉMÈRE `source`, avec des comptes et des
// écoles fictifs. À la main, jamais en CI :
//
//   node outils/recette/exercice-a-la-demande.mjs [--mesures chemin.json]
//
// `NTANOVA_ECARTS=<dossier>` garde, pour les comparer, les pages calculées qui diffèrent de la construction.
//
// Le Worker ne lit la base qu'à travers un relais local qui compte les requêtes et sait la ralentir ou la couper. Le script
// montre la limite d'aujourd'hui (la fiche construite ne bouge pas), puis la fiche calculée à la visite : la même page,
// vingt corrections mesurées, un refus, deux révisions en ordre inversé, la base coupée, un retrait à cache chaud et le
// retour à la construction complète. La pile, les serveurs et les constructions sont effacés à la fin.
import { spawn, spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import {
  cpSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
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
// La construction à la demande a son dossier : le `dist` du serveur local, s'il y en a un, n'est jamais touché.
const CONSTRUIT_A_LA_DEMANDE = join(RACINE, '.a-la-demande');
const ORIGINE = `http://127.0.0.1:${PORT_SITE}`;
const BASE_RELAIS = `http://127.0.0.1:${PORT_RELAIS}`;
const ESSAIS = 20;
// Au-delà, une correction est comptée comme non visible.
const ATTENTE_MAX_MS = 60_000;
const LATENCE_SIMULEE_MS = 150;
const sortieMesures = process.argv.includes('--mesures')
  ? process.argv[process.argv.indexOf('--mesures') + 1]
  : null;

const env = {
  ...process.env,
  NTANOVA_RECETTE_JETON: randomUUID(),
  NTANOVA_RECETTE_PID: String(process.pid),
};
const travail = mkdtempSync(join(tmpdir(), 'ntanova-a-la-demande-'));
const mesures = { essais: [], couts: {} };

let echecs = 0;
let total = 0;
const constat = (vrai, texte) => {
  total += 1;
  if (!vrai) echecs += 1;
  console.log(`${vrai ? 'OK    ' : 'ÉCHEC '} ${texte}`);
};
const etape = (titre) => console.log(`\n— ${titre}`);
const pile = (args, entree) => {
  const r = spawnSync(PILE, args, { encoding: 'utf8', env, input: entree });
  if (r.status !== 0) throw new Error(`pile-ephemere ${args[0]} : ${(r.stderr ?? '').trim()}`);
  return (r.stdout ?? '').trim();
};
const sql = (requete) => pile(['psql', 'source', '-Atc', requete]);
const pause = (ms) => new Promise((r) => setTimeout(r, ms));
const mediane = (v) => [...v].sort((a, b) => a - b)[Math.floor((v.length - 1) / 2)];
const centile95 = (v) => [...v].sort((a, b) => a - b)[Math.ceil(v.length * 0.95) - 1];
const sansDate = (html) => html.replaceAll(/ data-construite-le="[^"]*"/g, '');
/** Le premier endroit où deux pages diffèrent, pour le journal. */
const premierEcart = (attendu, servi) => {
  let i = 0;
  while (i < attendu.length && attendu[i] === servi[i]) i += 1;
  return `\n       construite : …${attendu.slice(Math.max(0, i - 80), i + 120)}\n       calculée   : …${servi.slice(Math.max(0, i - 80), i + 120)}`;
};

// Le relais devant la base : il compte, ralentit, retient ou coupe ; les décisions de NTanova passent à côté de lui.
const relais = {
  journal: [],
  octets: 0,
  latence: 0,
  coupee: false,
  retenir: null,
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
    await relais.liberer;
  }
  res.writeHead(amont.status, {
    'Content-Type': amont.headers.get('content-type') ?? 'application/json',
  });
  res.end(octets);
});

let serveur = null;
const arreterServeur = async () => {
  if (!serveur) return;
  const enfant = serveur;
  serveur = null;
  process.kill(-enfant.pid);
  await new Promise((r) => enfant.once('close', r));
};
const demarrerServeur = async (configuration, options = []) => {
  await arreterServeur();
  // Son propre groupe de processus : l'arrêt ne touche que ce que ce script a lancé.
  serveur = spawn(
    WRANGLER,
    ['dev', '-c', configuration, '--ip', '127.0.0.1', '--port', String(PORT_SITE), ...options],
    {
      cwd: RACINE,
      env: { ...process.env, WRANGLER_SEND_METRICS: 'false' },
      stdio: 'ignore',
      detached: true,
    },
  );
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
  };
};

// Lancée sans bloquer : la construction lit la base par le relais, que ce processus sert.
const construire = async (dossier, aLaDemande) => {
  const debut = Date.now();
  const enfant = spawn('pnpm', ['exec', 'astro', 'build', '--outDir', dossier], {
    cwd: RACINE,
    env: {
      ...process.env,
      ...(aLaDemande ? { FICHES_A_LA_DEMANDE: 'oui' } : { FICHES_A_LA_DEMANDE: '' }),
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
  // La construction à la demande laisserait `wrangler deploy` pointer sur elle : la redirection est retirée aussitôt.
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

// Le temps de calcul (CPU) passé dans le Worker pendant `travailler`, par le profileur de l'inspecteur local.
const tempsDeCalcul = async (travailler) => {
  const cibles = await (await fetch(`http://127.0.0.1:${PORT_INSPECTEUR}/json`)).json();
  // L'inspecteur de Wrangler n'accepte que les origines locales (option de `WebSocket` propre à Node).
  const ws = new WebSocket(cibles[0].webSocketDebuggerUrl, {
    headers: { Origin: 'http://127.0.0.1' },
  });
  const attentes = new Map();
  let numero = 0;
  ws.addEventListener('message', ({ data }) => {
    const m = JSON.parse(data);
    attentes.get(m.id)?.(m.result);
  });
  await new Promise((resoudre, rejeter) => {
    ws.addEventListener('open', resoudre);
    ws.addEventListener('error', () => rejeter(new Error('Inspecteur injoignable')));
  });
  const envoyer = (method, params = {}) =>
    new Promise((resoudre) => {
      numero += 1;
      attentes.set(numero, resoudre);
      ws.send(JSON.stringify({ id: numero, method, params }));
    });
  await envoyer('Profiler.enable');
  await envoyer('Profiler.setSamplingInterval', { interval: 100 });
  await envoyer('Profiler.start');
  await travailler();
  const { profile } = await envoyer('Profiler.stop');
  ws.close();
  const inactifs = new Set(
    profile.nodes.filter((n) => n.callFrame.functionName === '(idle)').map((n) => n.id),
  );
  return (
    profile.samples.reduce((s, id, i) => s + (inactifs.has(id) ? 0 : profile.timeDeltas[i]), 0) /
    1000
  );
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
    // Jamais visitée avant la coupure : aucune copie ne l'attend.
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

  const chemin = (site) =>
    sql(
      `select '/ecoles/' || slug || '-' || public_number || '/' from public.campuses where id = '${site}'`,
    );
  const CHEMIN = Object.fromEntries(Object.entries(SITE).map(([k, id]) => [k, chemin(id)]));
  const revision = (site) =>
    sql(`select coalesce(shifts_revision::text, '') from public.campuses where id = '${site}'`);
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

  // 1. Aujourd'hui -----------------------------------------------------------------------------------------------------------
  etape('Aujourd’hui : la fiche construite ne bouge pas sans nouvelle construction');
  const avant = join(travail, 'statique-avant');
  console.log(`construction complète : ${await construire(avant, false)} s`);
  await servirStatique(avant);
  const rev0 = revision(SITE.cible);
  constat(
    (await lire(CHEMIN.cible)).revision === rev0,
    'La fiche construite porte la révision de ses horaires',
  );
  const PAGES_FICHIERS = ['/ecoles/', '/ecoles/pointe-noire/tie-tie/'];
  const EN_TETES = [
    'content-security-policy',
    'permissions-policy',
    'x-frame-options',
    'x-content-type-options',
    'referrer-policy',
  ];
  const entetesDe = async (p) => {
    const r = await lire(p);
    return JSON.stringify(EN_TETES.map((n) => r.entetes.get(n)));
  };
  const entetesAttendus = await Promise.all(PAGES_FICHIERS.map(entetesDe));
  const p0 = await proposer(['matin', 'soir']);
  await decider(p0, 'accepter');
  const revAcceptee = revision(SITE.cible);
  const apresAccord = await lire(CHEMIN.cible);
  constat(
    revAcceptee !== rev0 && apresAccord.revision === rev0 && statut(p0) === 'acceptee',
    'Correction acceptée : la page servie garde l’ancienne révision, rien n’est « en ligne »',
  );
  const reference = join(travail, 'statique-reference');
  await construire(reference, false);
  await arreterServeur();

  // 2. La même page, calculée à la visite -----------------------------------------------------------------------------------
  etape('La même adresse, calculée à la visite');
  const construitDemande = CONSTRUIT_A_LA_DEMANDE;
  console.log(`construction à la demande : ${await construire(construitDemande, true)} s`);
  constat(
    ['cible', 'temoin', 'annexe', 'voisine'].every(
      (k) => !existsSync(join(construitDemande, 'client', CHEMIN[k], 'index.html')),
    ),
    'Aucune page de fiche n’est plus un fichier',
  );
  const configuration = join(construitDemande, 'server/wrangler.json');
  await demarrerServeur(configuration, [
    '--inspector-port',
    String(PORT_INSPECTEUR),
    '--persist-to',
    join(travail, 'etat'),
  ]);
  const froid = await lire(CHEMIN.cible);
  constat(
    froid.statut === 200 && froid.origine === 'rendu' && froid.revision === revAcceptee,
    `La révision acceptée est servie à l’adresse normale, sans construction (premier rendu ${Math.round(froid.ms)} ms)`,
  );
  const [en_ligne] = await constater(froid.revision);
  constat(
    en_ligne?.status === 'en_ligne' && statut(p0) === 'en_ligne',
    'Constat de la révision lue : « en ligne »',
  );
  for (const k of ['cible', 'temoin', 'annexe', 'voisine', 'loin']) {
    const attendu = sansDate(readFileSync(join(reference, CHEMIN[k], 'index.html'), 'utf8'));
    const servi = sansDate((await lire(CHEMIN[k])).html);
    if (servi !== attendu && process.env.NTANOVA_ECARTS) {
      const dossier = process.env.NTANOVA_ECARTS;
      mkdirSync(dossier, { recursive: true });
      writeFileSync(join(dossier, `${k}-construite.html`), attendu);
      writeFileSync(join(dossier, `${k}-calculee.html`), servi);
      cpSync(join(reference, '_astro'), join(dossier, 'construite-astro'), { recursive: true });
      cpSync(join(construitDemande, 'client/_astro'), join(dossier, 'calculee-astro'), {
        recursive: true,
      });
    }
    constat(
      servi === attendu,
      `${k} : le HTML calculé est celui de la construction, à l’heure de construction près${servi === attendu ? '' : premierEcart(attendu, servi)}`,
    );
  }
  const statiqueCsp = /Content-Security-Policy: (.*)/.exec(
    readFileSync(join(reference, '_headers'), 'utf8'),
  )?.[1];
  const entetesFiche = (await lire(CHEMIN.cible)).entetes;
  constat(
    entetesFiche.get('content-security-policy') === statiqueCsp &&
      entetesFiche.get('x-frame-options') === 'DENY' &&
      entetesFiche.get('cache-control') === 'public, max-age=0, must-revalidate',
    'Mêmes en-têtes de sécurité (CSP comprise) et même règle de cache navigateur que les fichiers',
  );
  const manifeste = await lire('/_a-la-demande.json');
  constat(
    manifeste.statut === 404 && !manifeste.html.includes('construitLe'),
    `Le manifeste du Worker n’est pas servi au public (${manifeste.statut})`,
  );
  const liste = await lire('/ecoles/');
  const lieu = await lire('/ecoles/pointe-noire/tie-tie/');
  const entetesVus = await Promise.all(PAGES_FICHIERS.map(entetesDe));
  constat(
    liste.statut === 200 &&
      !liste.origine &&
      lieu.statut === 200 &&
      !lieu.origine &&
      entetesVus.every((v, i) => v === entetesAttendus[i]) &&
      entetesAttendus[0].includes('geolocation=(self)'),
    `La liste et les lieux restent des fichiers, sans calcul, avec les mêmes en-têtes qu’aujourd’hui${entetesVus.every((v, i) => v === entetesAttendus[i]) ? '' : ` : ${entetesVus.join(' / ')} au lieu de ${entetesAttendus.join(' / ')}`}`,
  );
  const numero = CHEMIN.cible.match(/-(\d{6})\/$/)[1];
  const court = await lire(`/ecoles/${numero}/`);
  const sansBarre = await lire(CHEMIN.cible.slice(0, -1));
  constat(
    court.statut === 200 &&
      court.html.includes(CHEMIN.cible) &&
      sansBarre.statut === 307 &&
      sansBarre.entetes.get('location') === CHEMIN.cible,
    'Le lien court mène à la fiche ; sans la barre finale, redirection vers l’adresse canonique',
  );

  // 3. Cache chaud -----------------------------------------------------------------------------------------------------------
  etape('Cache chaud');
  relais.journal.length = 0;
  const chaud = await lire(CHEMIN.cible);
  const requetesCopie = relais.journal.length;
  const etag = chaud.entetes.get('etag');
  const inchangee = await lire(CHEMIN.cible, { headers: { 'If-None-Match': etag } });
  const tete = await lire(CHEMIN.cible, { method: 'HEAD' });
  constat(
    chaud.origine === 'copie' &&
      requetesCopie === 1 &&
      inchangee.statut === 304 &&
      tete.statut === 200 &&
      tete.html === '',
    `Deuxième visite : la copie, après une seule lecture de vérification (${requetesCopie}) ; 304 avec l’ETag ; HEAD sans corps`,
  );

  // 4. Vingt corrections ---------------------------------------------------------------------------------------------------
  etape(`${ESSAIS} corrections : délai de la validation à la révision servie`);
  const VALEURS = [['matin'], ['apres_midi'], ['soir'], ['journee'], ['matin', 'apres_midi']];
  const revTemoin = revision(SITE.temoin);
  for (let i = 0; i < ESSAIS; i += 1) {
    relais.latence = i % 2 === 1 ? LATENCE_SIMULEE_MS : 0;
    const p = await proposer(VALEURS[i % VALEURS.length]);
    await lire(CHEMIN.cible); // une copie chaude de la révision d'avant
    const t0 = await decider(p, 'accepter');
    let lue = await lire(CHEMIN.cible);
    let t1 = performance.now();
    const attendue = revision(SITE.cible);
    while (lue.revision !== attendue && t1 - t0 < ATTENTE_MAX_MS) {
      await pause(500);
      lue = await lire(CHEMIN.cible);
      t1 = performance.now();
    }
    const temoin = await lire(CHEMIN.temoin);
    await constater(lue.revision);
    mesures.essais.push({
      essai: i + 1,
      valeur: VALEURS[i % VALEURS.length].join('+'),
      latenceSimulee: relais.latence,
      attendue: attendue.slice(0, 8),
      lue: (lue.revision ?? '').slice(0, 8),
      delaiMs: Math.round(t1 - t0),
      origine: lue.origine,
      temoinInchange: temoin.statut === 200 && temoin.revision === revTemoin,
      etat: statut(p),
    });
  }
  relais.latence = 0;
  console.log(
    'essai  valeur              +latence  attendue  lue       délai (ms)  témoin     état',
  );
  for (const e of mesures.essais)
    console.log(
      `${String(e.essai).padStart(5)}  ${e.valeur.padEnd(18)}  ${String(e.latenceSimulee).padStart(8)}  ${e.attendue}  ${e.lue}  ${String(e.delaiMs).padStart(10)}  ${e.temoinInchange ? 'inchangé' : 'CHANGÉ  '}   ${e.etat}`,
    );
  const reussis = mesures.essais.filter((e) => e.lue === e.attendue && e.delaiMs < ATTENTE_MAX_MS);
  const delais = mesures.essais.map((e) => e.delaiMs);
  mesures.delais = {
    reussis: reussis.length,
    mediane: mediane(delais),
    p95: centile95(delais),
    max: Math.max(...delais),
  };
  constat(
    reussis.length === ESSAIS &&
      mesures.essais.every((e) => e.temoinInchange && e.etat === 'en_ligne'),
    `${reussis.length}/${ESSAIS} corrections visibles en moins de 60 s ; médiane ${mesures.delais.mediane} ms, p95 ${mesures.delais.p95} ms ; témoin inchangé ; chacune « en ligne » après lecture`,
  );

  // 5. Un refus ------------------------------------------------------------------------------------------------------------
  etape('Une correction refusée');
  const avantRefus = (await lire(CHEMIN.cible)).revision;
  const pRefus = await proposer(['journee', 'soir']);
  await decider(pRefus, 'refuser', 'Horaires à préciser.');
  const apresRefus = await lire(CHEMIN.cible);
  constat(
    statut(pRefus) === 'refusee' &&
      apresRefus.revision === avantRefus &&
      apresRefus.revision === revision(SITE.cible),
    'Refusée : la fiche garde sa révision, rien du contenu proposé ne paraît',
  );

  // 6. Deux révisions rapprochées, rendues en ordre inversé -----------------------------------------------------------------
  etape('Deux révisions rapprochées, la plus ancienne rendue en dernier');
  const pA = await proposer(['matin']);
  await decider(pA, 'accepter');
  const revA = revision(SITE.cible);
  let liberer;
  relais.liberer = new Promise((r) => (liberer = r));
  relais.retenues = 0;
  relais.retenir = 'public_campus_programs';
  const lente = lire(CHEMIN.cible);
  while (relais.retenues === 0) await pause(20);
  relais.retenir = null;
  const pB = await proposer(['apres_midi']);
  await decider(pB, 'accepter');
  const revB = revision(SITE.cible);
  const rapide = await lire(CHEMIN.cible);
  liberer();
  const enRetard = await lente;
  const ensuite = await lire(CHEMIN.cible);
  const [constatA] = await constater(revA).then((l) => l.filter((x) => x.proposal_id === pA));
  const apresConstatPerime = statut(pB);
  await constater(ensuite.revision);
  constat(
    rapide.revision === revB && enRetard.revision === revA && ensuite.revision === revB,
    `La visite partie avant reçoit A, les suivantes B ; le rendu en retard n’écrase pas B (${ensuite.origine})`,
  );
  // Le constat fait foi de la révision lue (règle de la base, inchangée) : relu en retard, A est noté ; jamais B.
  constat(
    constatA?.proposal_id === pA && apresConstatPerime === 'acceptee' && statut(pB) === 'en_ligne',
    'Un constat d’une lecture en retard (A) ne publie pas B ; B passe « en ligne » une fois lue',
  );

  // 7. Base coupée, puis rétablie ------------------------------------------------------------------------------------------
  etape('Base injoignable, puis de retour');
  const copieCible = await lire(CHEMIN.cible);
  relais.coupee = true;
  const secours = await lire(CHEMIN.cible);
  const sansCopie = await lire(CHEMIN.jamaisVue);
  const listeCoupee = await lire('/ecoles/');
  const pPanne = await proposer(['soir']);
  await decider(pPanne, 'accepter');
  const pendant = await lire(CHEMIN.cible);
  relais.coupee = false;
  const retabli = await lire(CHEMIN.cible);
  await constater(retabli.revision);
  constat(
    secours.statut === 200 &&
      secours.origine === 'secours' &&
      secours.revision === copieCible.revision &&
      pendant.revision === copieCible.revision,
    'Fiche déjà en copie (moins de 5 min) : servie telle quelle, ancienne révision, « secours »',
  );
  constat(
    sansCopie.statut === 503 &&
      sansCopie.entetes.get('retry-after') === '30' &&
      !sansCopie.html.includes('Visitée'),
    `Fiche sans copie : 503 « momentanément indisponible », aucune donnée (${sansCopie.statut})`,
  );
  constat(listeCoupee.statut === 200, 'La liste et les lieux (fichiers) restent servis');
  constat(
    retabli.revision === revision(SITE.cible) && statut(pPanne) === 'en_ligne',
    'Base de retour : la correction acceptée pendant la coupure paraît à la visite suivante, puis « en ligne »',
  );
  relais.latence = 5000;
  const lenteBase = await lire(CHEMIN.cible);
  relais.latence = 0;
  constat(
    lenteBase.origine === 'secours' && lenteBase.ms < 4500,
    `Base trop lente (5 s) : la copie répond au bout du délai d’attente (${Math.round(lenteBase.ms)} ms)`,
  );
  // Laisser finir les lectures abandonnées avant la suite.
  await pause(5500);
  // La base répond à la vérification puis se tait pendant le rendu, alors qu'une copie périmée existe.
  sql(`update public.campuses set updated_at = now() where id = '${SITE.voisine}'`);
  let reprendre;
  relais.liberer = new Promise((r) => (reprendre = r));
  relais.retenir = 'public_campus_programs';
  const figee = await lire(CHEMIN.voisine);
  relais.retenir = null;
  reprendre();
  constat(
    figee.statut === 503 && figee.ms > 9000 && figee.ms < 13_000 && !figee.html.includes('Fleuve'),
    `Base muette pendant le rendu : 503 au bout du délai, ni copie périmée ni page partielle (${figee.statut}, ${Math.round(figee.ms)} ms)`,
  );

  // 8. Retrait à cache chaud -----------------------------------------------------------------------------------------------
  etape('Retrait d’une fiche à cache chaud');
  const temoinAvant = await lire(CHEMIN.temoin);
  await lire(CHEMIN.temoin);
  await lire(CHEMIN.cible);
  constat(
    temoinAvant.html.includes(CHEMIN.cible),
    'La fiche du témoin montre la cible parmi les écoles proches',
  );
  await rpc(
    'retire_campus',
    { p_campus: SITE.cible, p_reason: 'demande_ecole', p_note: null },
    ada.jeton,
  );
  const retiree = await lire(CHEMIN.cible);
  const courtRetiree = await lire(`/ecoles/${numero}/`);
  const temoinApres = await lire(CHEMIN.temoin);
  constat(
    retiree.statut === 404 && !retiree.html.includes('Palmiers') && courtRetiree.statut === 404,
    `Fiche et lien court : 404 à la visite suivante, malgré la copie chaude (${retiree.statut}, ${courtRetiree.statut})`,
  );
  constat(
    temoinApres.statut === 200 &&
      !temoinApres.html.includes(CHEMIN.cible) &&
      temoinApres.origine === 'rendu',
    'La fiche du témoin se recalcule aussitôt : la retirée n’y figure plus',
  );
  relais.coupee = true;
  const retireeSansBase = await lire(CHEMIN.cible);
  relais.coupee = false;
  constat(
    retireeSansBase.statut === 503,
    `Base coupée après le retrait : la copie effacée ne revient pas (${retireeSansBase.statut})`,
  );
  const encoreStatique = ['cible'].some((k) =>
    existsSync(join(construitDemande, 'client', CHEMIN[k], 'index.html')),
  );
  constat(
    !encoreStatique,
    'Aucun fichier de la retirée ne peut être resservi par la construction à la demande',
  );

  // 9. Retour à la construction complète -----------------------------------------------------------------------------------
  etape('Retour arrière : la construction complète, avec les données d’aujourd’hui');
  await arreterServeur();
  const retour = join(travail, 'statique-retour');
  await construire(retour, false);
  await servirStatique(retour);
  const retourRetiree = await lire(CHEMIN.cible);
  const retourTemoin = await lire(CHEMIN.temoin);
  constat(
    retourRetiree.statut === 404 &&
      retourTemoin.statut === 200 &&
      retourTemoin.revision === revTemoin,
    'Reconstruit : la retirée reste absente (404), le témoin est servi',
  );
  constat(
    existsSync(join(avant, CHEMIN.cible, 'index.html')),
    'L’ancienne construction, elle, contient encore la retirée : ne jamais la remettre en ligne (pas de `wrangler rollback`)',
  );
  await arreterServeur();

  // 10. Ce que coûte une visite ---------------------------------------------------------------------------------------------
  etape('Coût d’une visite (sur cette machine)');
  await demarrerServeur(configuration, [
    '--inspector-port',
    String(PORT_INSPECTEUR),
    '--persist-to',
    join(travail, 'etat-couts'),
  ]);
  const toucher = (site) =>
    sql(`update public.campuses set updated_at = now() where id = '${site}'`);
  try {
    // La toute première visite après le démarrage : instance froide, divisions et manifeste à lire.
    mesures.couts.calculPremierRenduMs = Number(
      (await tempsDeCalcul(() => lire(CHEMIN.temoin))).toFixed(1),
    );
    const calculRendu = [];
    const calculCopie = [];
    for (let i = 0; i < 6; i += 1) {
      toucher(SITE.temoin);
      calculRendu.push(await tempsDeCalcul(() => lire(CHEMIN.temoin)));
      calculCopie.push(await tempsDeCalcul(() => lire(CHEMIN.temoin)));
    }
    mesures.couts.calculRenduMs = Number(mediane(calculRendu).toFixed(1));
    mesures.couts.calculCopieMs = Number(mediane(calculCopie).toFixed(1));
  } catch (e) {
    mesures.couts.calcul = `non mesuré : ${e.message}`;
  }
  const rendus = [];
  const copies = [];
  for (const latence of [0, LATENCE_SIMULEE_MS]) {
    for (let i = 0; i < 6; i += 1) {
      toucher(SITE.temoin);
      relais.latence = latence;
      relais.journal.length = 0;
      relais.octets = 0;
      const r = await lire(CHEMIN.temoin);
      rendus.push({
        latence,
        ms: Math.round(r.ms),
        requetes: relais.journal.length,
        octetsBase: relais.octets,
        html: r.html,
      });
      relais.journal.length = 0;
      relais.octets = 0;
      const c = await lire(CHEMIN.temoin);
      copies.push({
        latence,
        ms: Math.round(c.ms),
        requetes: relais.journal.length,
        octetsBase: relais.octets,
      });
      relais.latence = 0;
    }
  }
  const resume = (liste, latence) => {
    const v = liste.filter((x) => x.latence === latence);
    return {
      msMediane: mediane(v.map((x) => x.ms)),
      msMax: Math.max(...v.map((x) => x.ms)),
      requetes: mediane(v.map((x) => x.requetes)),
      octetsBase: mediane(v.map((x) => x.octetsBase)),
    };
  };
  const html = rendus.at(-1).html;
  mesures.couts = {
    ...mesures.couts,
    renduSansLatence: resume(rendus, 0),
    renduAvecLatence: resume(rendus, LATENCE_SIMULEE_MS),
    copieSansLatence: resume(copies, 0),
    copieAvecLatence: resume(copies, LATENCE_SIMULEE_MS),
    htmlOctets: Buffer.byteLength(html),
    htmlGzip: gzipSync(html).length,
  };
  // Contre-mesure sans profileur (il ralentit) : le temps CPU du processus `workerd`, lu par le système sur quarante visites.
  await demarrerServeur(configuration, ['--persist-to', join(travail, 'etat-cpu')]);
  for (let i = 0; i < 5; i += 1) {
    toucher(SITE.temoin);
    await lire(CHEMIN.temoin);
  }
  // L'écart sur toute la série : le processus ne calcule rien entre deux visites.
  const cpuDe = async (avantChaque) => {
    const debut = cpuDuWorker();
    for (let i = 0; i < 40; i += 1) {
      avantChaque();
      await lire(CHEMIN.temoin);
    }
    await pause(300); // la dernière copie, gardée après la réponse
    return Number((((cpuDuWorker() - debut) / 40) * 1000).toFixed(1));
  };
  mesures.couts.cpuProcessusRenduMs = await cpuDe(() => toucher(SITE.temoin));
  mesures.couts.cpuProcessusCopieMs = await cpuDe(() => {});
  // Vingt visiteurs à la fois sur une fiche dont la copie vient d'expirer.
  toucher(SITE.temoin);
  relais.journal.length = 0;
  const foule = await Promise.all(Array.from({ length: 20 }, () => lire(CHEMIN.temoin)));
  mesures.couts.foule = {
    visiteurs: 20,
    rendus: foule.filter((f) => f.origine === 'rendu').length,
    requetesBase: relais.journal.length,
    msMax: Math.round(Math.max(...foule.map((f) => f.ms))),
  };
  constat(
    foule.every((f) => f.statut === 200),
    'Vingt visites simultanées : toutes servies',
  );
  console.log(JSON.stringify(mesures.couts, null, 1));
} catch (e) {
  echecs += 1;
  console.error(`\nArrêt : ${e instanceof Error ? e.stack : e}`);
} finally {
  await arreterServeur().catch(() => {});
  serveurRelais.close();
  serveurRelais.closeAllConnections();
  rmSync(CONSTRUIT_A_LA_DEMANDE, { recursive: true, force: true });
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
  console.log(
    `\n${total - Math.min(echecs, total)} / ${total} constats vérifiés${echecs ? `, ${echecs} échec(s)` : ''}.`,
  );
  process.exitCode = echecs ? 1 : 0;
}
