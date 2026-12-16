// Le banc partagé des exercices de la publication ciblée (lot 3c, ticket 316) : la pile Supabase ÉPHÉMÈRE `source` (jamais la base
// partagée), un relais local qui compte les appels à la base et sait les ralentir, la construction avec publication, Wrangler en
// local et l'administration du registre. Les exercices (premier relevé, mesure d'une alarme, passage complet, changement de
// consommateur, recette en ligne répétée) l'emploient ; aucun ne touche autre chose que ce que ce banc a lancé.
//
// Un seul verrou de recette à la fois (`pile-ephemere.sh`) : si `NTANOVA_RECETTE_JETON` est déjà posé (une recette la tient), le
// banc le réutilise et ne le rend pas ; sinon il le prend et le rend à la fin.
import { spawn, spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { closeSync, mkdirSync, mkdtempSync, openSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

export const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
export const RPC_LIRE = 'rpc/read_publication_intentions';
export const RPC_CLORE = 'rpc/close_publication_intention';

export const pause = (ms) => new Promise((r) => setTimeout(r, ms));
export const mediane = (v) => {
  if (!v.length) return 0;
  const t = [...v].sort((a, b) => a - b);
  return Math.round((t[Math.floor((t.length - 1) / 2)] + t[Math.ceil((t.length - 1) / 2)]) / 2);
};

/**
 * @param {{ port?: number, portRelais?: number, portInspecteur?: number, latenceMs?: number, nom?: string }} [options]
 */
export function creerBanc(options = {}) {
  const port = options.port ?? 4491;
  const portRelais = options.portRelais ?? 4492;
  const portInspecteur = options.portInspecteur ?? 9491;
  const nom = options.nom ?? 'banc';
  const origine = `http://127.0.0.1:${port}`;
  const baseRelais = `http://127.0.0.1:${portRelais}`;
  const secret = randomUUID();
  const jeton = `${randomUUID()}${randomUUID()}`;
  const jetonRecettePris = Boolean(process.env.NTANOVA_RECETTE_JETON);
  const env = {
    ...process.env,
    NTANOVA_RECETTE_JETON: process.env.NTANOVA_RECETTE_JETON ?? randomUUID(),
    NTANOVA_RECETTE_PID: process.env.NTANOVA_RECETTE_PID ?? String(process.pid),
  };
  const travail = mkdtempSync(join(tmpdir(), `ntanova-${nom}-`));
  // L'arbre où l'on construit et d'où l'on lance Wrangler : par défaut ce dépôt ; l'arbre d'avant le lot, pour comparer.
  const arbre = options.racine ?? RACINE;
  const construits = join(arbre, '.publication');
  mkdirSync(construits, { recursive: true });

  const banc = {
    port,
    origine,
    secret,
    jeton,
    travail,
    construits,
    /** @type {any} */ S: null,
    /** @type {any} */ serveur: null,
    /** @type {any} */ serveurRelais: null,
    relais: {
      /** Les adresses lues par le Worker, hors relevé. */
      journal: /** @type {string[]} */ ([]),
      /** Les appels du relevé et de ses accusés, comptés à part. */
      releves: 0,
      latence: options.latenceMs ?? 0,
      coupee: false,
      cible: '',
      cle: '',
    },
  };

  banc.pile = (args, entree) => {
    const r = spawnSync(PILE, args, { encoding: 'utf8', env, input: entree });
    if (r.status !== 0) throw new Error(`pile-ephemere ${args[0]} : ${(r.stderr ?? '').trim()}`);
    return (r.stdout ?? '').trim();
  };
  banc.sql = (requete) => banc.pile(['psql', 'source', '-Atc', requete]);

  banc.ouvrir = async () => {
    if (!jetonRecettePris) console.log(banc.pile(['verrouiller']));
    console.log(banc.pile(['demarrer', 'source']));
    banc.S = JSON.parse(banc.pile(['etat', 'source']));
    for (const a of [banc.S.API_URL, banc.S.DB_URL]) {
      const u = new URL(a);
      if (u.hostname !== '127.0.0.1' || !u.port.startsWith('564'))
        throw new Error(`Cible refusée : ${u.host}`);
    }
    banc.relais.cible = banc.S.API_URL;
    banc.relais.cle = banc.S.PUBLISHABLE_KEY;
    banc.serveurRelais = createServer(async (req, res) => {
      const morceaux = [];
      for await (const m of req) morceaux.push(m);
      const deReleve = req.url.includes(RPC_LIRE) || req.url.includes(RPC_CLORE);
      if (deReleve) banc.relais.releves += 1;
      else banc.relais.journal.push(req.url);
      if (banc.relais.coupee) {
        res.writeHead(503, { 'Content-Type': 'application/json' });
        res.end('{"message":"base coupée (banc)"}');
        return;
      }
      const entetes = Object.fromEntries(
        Object.entries(req.headers).filter(([n]) =>
          ['apikey', 'authorization', 'content-type', 'prefer', 'range', 'accept'].includes(n),
        ),
      );
      const amont = await fetch(`${banc.relais.cible}${req.url}`, {
        method: req.method,
        headers: entetes,
        ...(morceaux.length ? { body: Buffer.concat(morceaux) } : {}),
      });
      const octets = Buffer.from(await amont.arrayBuffer());
      if (banc.relais.latence) await pause(banc.relais.latence);
      if (res.destroyed) return;
      if (amont.status === 204) {
        res.writeHead(204);
        res.end();
        return;
      }
      res.writeHead(amont.status, {
        'Content-Type': amont.headers.get('content-type') ?? 'application/json',
      });
      res.end(octets);
    });
    await new Promise((r) => banc.serveurRelais.listen(portRelais, '127.0.0.1', r));
    return banc.S;
  };

  /**
   * La construction : `publication` ajoute l'adaptateur et le Worker. Le relais est inscrit comme adresse de la base (le Worker n'ira
   * pas ailleurs). `dossier` est dans le dépôt : un dossier extérieur échoue (paquets introuvables).
   */
  banc.construire = async (dossier, publication, wrangler = './wrangler.publication.jsonc') => {
    const debut = Date.now();
    const enfant = spawn('pnpm', ['exec', 'astro', 'build', '--outDir', dossier], {
      cwd: arbre,
      env: {
        ...process.env,
        FICHES_GENEREES: publication ? 'oui' : '',
        PUBLICATION_WRANGLER: wrangler,
        PUBLIC_ADAPTATEUR: 'supabase',
        PUBLIC_SUPABASE_URL: baseRelais,
        PUBLIC_SUPABASE_PUBLISHABLE_KEY: banc.S.PUBLISHABLE_KEY,
        PUBLIC_WHATSAPP: '242000000000',
        ASTRO_TELEMETRY_DISABLED: '1',
      },
    });
    let sortie = '';
    enfant.stdout.on('data', (d) => (sortie += d));
    enfant.stderr.on('data', (d) => (sortie += d));
    const code = await new Promise((r) => enfant.on('close', r));
    // L'adaptateur laisserait `wrangler deploy` pointer sur cette construction.
    rmSync(join(arbre, '.wrangler/deploy'), { recursive: true, force: true });
    if (code !== 0) throw new Error(`Construction : ${sortie.slice(-1200)}`);
    return Math.round((Date.now() - debut) / 1000);
  };

  banc.arreterServeur = async (signal = 'SIGTERM') => {
    const enfant = banc.serveur;
    if (!enfant) return;
    banc.serveur = null;
    try {
      process.kill(-enfant.pid, signal);
    } catch {
      /* déjà arrêté */
    }
    await new Promise((r) => enfant.once('close', r));
  };
  /** Wrangler en local, dans son propre groupe de processus : l'arrêt ne touche que ce que ce banc a lancé. */
  banc.demarrerServeur = async (
    configuration,
    options = [],
    journalPath = process.env.NTANOVA_JOURNAL,
  ) => {
    await banc.arreterServeur();
    const journal = journalPath ? openSync(journalPath, 'a') : null;
    banc.serveur = spawn(
      join(arbre, 'node_modules/.bin/wrangler'),
      ['dev', '-c', configuration, '--ip', '127.0.0.1', '--port', String(port), ...options],
      {
        cwd: arbre,
        env: { ...process.env, WRANGLER_SEND_METRICS: 'false' },
        stdio: journal ? ['ignore', journal, journal] : 'ignore',
        detached: true,
      },
    );
    if (journal) closeSync(journal);
    for (let i = 0; i < 90; i += 1) {
      if (
        await fetch(`${origine}/robots.txt`).then(
          (r) => r.ok,
          () => false,
        )
      )
        return;
      await pause(1000);
    }
    throw new Error('Wrangler ne répond pas');
  };
  /** Le Worker de publication construit dans `dossier`, avec son état durable dans `etatDir`. */
  banc.demarrerPublication = (dossier, etatDir, vars = {}, supplement = []) => {
    const reglages = {
      PUBLICATION_SECRET: secret,
      PUBLICATION_DROITS: 'base',
      PUBLICATION_ESSAI: 'oui',
      PUBLICATION_DELAIS: '1,2,4,8',
      PUBLICATION_RELEVE_JETON: jeton,
      ...vars,
    };
    return banc.demarrerServeur(join(dossier, 'server/wrangler.json'), [
      '--persist-to',
      etatDir,
      '--inspector-port',
      String(portInspecteur),
      ...Object.entries(reglages).flatMap(([k, v]) => ['--var', `${k}:${v}`]),
      ...supplement,
    ]);
  };
  /** Un site statique (le retour arrière, le site d'avant) servi par Wrangler sur le même port. */
  banc.servirStatique = async (dossier) => {
    const configuration = join(travail, 'statique.json');
    writeFileSync(
      configuration,
      JSON.stringify({
        name: 'ntanova-banc-statique',
        compatibility_date: '2026-10-15',
        assets: {
          directory: dossier,
          not_found_handling: '404-page',
          html_handling: 'auto-trailing-slash',
        },
      }),
    );
    await banc.demarrerServeur(configuration, ['--persist-to', join(travail, 'etat-statique')]);
  };

  banc.lire = async (chemin, options = {}) => {
    const debut = performance.now();
    const r = await fetch(`${origine}${chemin}`, { redirect: 'manual', ...options });
    const html = await r.text();
    return {
      statut: r.status,
      html,
      ms: Math.round(performance.now() - debut),
      origine: r.headers.get('x-ntanova-fiche'),
      entetes: r.headers,
      revision: /data-revision-horaires="([^"]*)"/.exec(html)?.[1] ?? null,
    };
  };
  banc.administration = async (chemin, { methode = 'GET', corps, avec = secret } = {}) => {
    const r = await fetch(`${origine}/_publication/${chemin}`, {
      method: methode,
      headers: avec ? { Authorization: `Bearer ${avec}` } : {},
      ...(corps === undefined ? {} : { body: JSON.stringify(corps) }),
    });
    const texte = await r.text();
    return {
      statut: r.status,
      json: r.headers.get('content-type')?.includes('json') ? JSON.parse(texte) : null,
    };
  };
  banc.etat = async () => (await banc.administration('etat')).json;
  /**
   * Le déclencheur d'une minute de la production (`triggers.crons`), à la main : il réveille le registre, qui relève alors seul.
   * En local, Wrangler ne le lance pas ; sans lui, un Worker que personne ne visite ne relève jamais.
   */
  banc.cron = async () => {
    const r = await fetch(`${origine}/cdn-cgi/local/scheduled`).catch(() => null);
    if (!r?.ok) await banc.etat();
  };
  banc.jusqua = async (quoi, condition, delaiMs = 60_000, pasMs = 50) => {
    const debut = performance.now();
    for (;;) {
      const v = await condition();
      if (v) return v;
      if (performance.now() - debut > delaiMs) throw new Error(`Attente dépassée : ${quoi}`);
      await pause(pasMs);
    }
  };
  /** Le temps CPU (secondes) cumulé par les processus `workerd` de ce serveur, et d'eux seuls. */
  banc.cpuDuWorker = () => {
    const pids = spawnSync('pgrep', ['-g', String(banc.serveur.pid), 'workerd'], {
      encoding: 'utf8',
    }).stdout.trim();
    if (!pids) return 0;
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

  /**
   * `n` écoles fictives, publiées, sur une grille de 1,1 km, une institution chacune. Rien de réel : numéros, noms et adresses
   * n'existent que dans la pile éphémère.
   */
  banc.semerEcoles = (n) => {
    banc.sql(`
      insert into public.institutions (id, name, kind)
      select ('a4000000-0000-4000-8000-' || lpad(to_hex(g), 12, '0'))::uuid, '[Exemple] École n° ' || g, 'privee'
      from generate_series(1, ${n}) g;
      insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication, position, surveyed_at,
        neighbourhood, landmark, shifts, shifts_source, shifts_declared_on, teaching_languages, languages_source, languages_declared_on)
      select ('b4000000-0000-4000-8000-' || lpad(to_hex(g), 12, '0'))::uuid,
             ('a4000000-0000-4000-8000-' || lpad(to_hex(g), 12, '0'))::uuid,
             'exemple-ecole-' || g, d.id, 'admin', null, 'publiee',
             extensions.st_setsrid(extensions.st_makepoint(11.80 + (g % 15) * 0.01, -4.85 - (g / 15) * 0.01), 4326),
             '2026-11-02 09:00+00', 'Quartier exemple', 'Près du marché exemple', '{matin}', 'administration', '2026-11-18',
             '{francais}', 'ecole', '2026-11-18'
      from generate_series(1, ${n}) g
      cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;
      insert into public.campus_cycles (campus_id, cycle)
      select id, 'primaire' from public.campuses where id::text like 'b4000000-%';`);
  };

  banc.fermer = async () => {
    await banc.arreterServeur();
    if (banc.serveurRelais) await new Promise((r) => banc.serveurRelais.close(r));
    banc.serveurRelais?.closeAllConnections?.();
    rmSync(travail, { recursive: true, force: true });
    // Le verrou ne se rend que s'il a été pris ici ; sinon la recette qui le tient s'en charge.
    if (!jetonRecettePris) {
      try {
        banc.pile(['liberer']);
      } catch (e) {
        console.error(`Libération : ${e.message}`);
      }
    }
  };
  return banc;
}
