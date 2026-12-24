// Perdre toute une instance fictive, puis la retrouver. À lancer à la main, dans un dossier temporaire neuf :
// NTANOVA_ESPACE=/private/tmp/<dossier neuf> node outils/espaces/exercice-perte.mjs
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash, randomUUID } from 'node:crypto';
import http from 'node:http';
import net from 'node:net';
import { homedir, tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { setImmediate as laisserPasser } from 'node:timers/promises';
import {
  existsSync,
  lstatSync,
  mkdirSync,
  readFileSync,
  readdirSync,
  realpathSync,
  renameSync,
  rmSync,
  writeFileSync,
} from 'node:fs';

// Sans Node 24, les programmes voisins ne font rien et ne le disent pas.
if (import.meta.main === undefined) throw new Error('Node 24 requis : nvm use.');
process.umask(0o077);
const ici = import.meta.dirname;
const lire = (chemin) => readFileSync(chemin, 'utf8').trim();
const empreinte = (octets) => createHash('sha256').update(octets).digest('hex');
// Le site de test du chantier sert de modèle. Il est seulement lu et copié.
const modele = join(homedir(), '.ntanova-test/.local/share/ntanova-espaces');
const ports = {
  NTANOVA_PORT_ALIAS: '2227',
  NTANOVA_PORT_PHP: '2228',
  NTANOVA_PORT_HTTPS: '2643',
  NTANOVA_PORT_SMTP: '2725',
  NTANOVA_PGPORT: '56333',
};
for (const nom of Object.keys(ports)) ports[nom] = process.env[nom] || ports[nom];

// Ce que le fondateur compare. Un accord : une page, une famille, des frais ou un numéro acceptés à une date.
const comptes = {
  ecoles: 'select count(*) from institutions',
  sites: 'select count(*) from campuses',
  demandes:
    'select (select count(*) from public_requests)+(select count(*) from school_enquiries)+(select count(*) from page_proposals)+(select count(*) from program_proposals)+(select count(*) from campus_section_proposals)+(select count(*) from representation_requests)+(select count(*) from relay_applications)',
  photos:
    'select (select count(*) from school_report_photos)+(select count(*) from campus_media where storage_path is not null)',
  comptes: 'select count(*) from users',
  accords:
    'select (select count(*) from publication_agreements)+(select count(*) from family_authorizations)+(select count(*) from campus_fees where confirmed_on is not null)+(select count(*) from campuses where public_phone_agreed_on is not null)',
  historique: 'select count(*) from activity_log',
};

/** Lancé pour une instance précise : l'environnement ne se choisit qu'une fois par programme. */
async function relever(reference) {
  const { baseActive, preparerBase, arreterBase, fichier } = await import('./environnement.mjs');
  const { sql, inventorierBase, listerFichiers, rapprocherOctets } =
    await import('./inventaire.mjs');
  const active = baseActive();
  if (!active) preparerBase();
  try {
    if (reference) assert.match(reference, /^[A-Z0-9-]{4,20}$/);
    rapprocherOctets();
    return {
      nombres: Object.fromEntries(Object.entries(comptes).map(([nom, q]) => [nom, Number(sql(q))])),
      base: inventorierBase(),
      fichiers: listerFichiers(fichier('stockage/app/private')),
      demandePresente: reference
        ? sql("select count(*) from public_requests where id='" + reference + "'") === '1'
        : null,
      image: sql(
        "select c.public_number || '|' || m.public_code || '|' || m.sha256 from campus_media m join campuses c on c.id=m.campus_id where c.publication='publiee' and m.retired_at is null order by c.public_number limit 1",
      ).split('|'),
    };
  } finally {
    if (!active) arreterBase();
  }
}

/** La connexion entre les trois adresses du site mémorise le port de la copie d'origine. */
async function adapterLePort() {
  const { preparerBase, arreterBase, ports: ici } = await import('./environnement.mjs');
  const { sql, verifierCible } = await import('./inventaire.mjs');
  preparerBase();
  try {
    verifierCible();
    sql(
      "update oauth_clients set redirect_uris=regexp_replace(redirect_uris,'localhost:[0-9]+','localhost:" +
        ici.alias +
        "','g')",
    );
  } finally {
    arreterBase();
  }
}

async function exercice() {
  const demande = process.env.NTANOVA_ESPACE;
  if (!demande || resolve(demande) !== demande)
    throw new Error('NTANOVA_ESPACE : le chemin complet d’un dossier neuf est requis.');
  const espace = demande;
  if (!['/private/tmp', realpathSync(tmpdir())].some((t) => espace.startsWith(t + '/')))
    throw new Error('L’exercice efface tout : il ne se joue que dans un dossier temporaire.');
  mkdirSync(dirname(espace), { recursive: true });
  if (realpathSync(dirname(espace)) !== dirname(espace))
    throw new Error('Le dossier temporaire passe par un lien : donnez son vrai chemin.');
  if (existsSync(espace) && (!lstatSync(espace).isDirectory() || readdirSync(espace).length))
    throw new Error('Ce dossier n’est pas vide : rien n’y est touché.');
  if (join(espace, 'reprise/.s.PGSQL.' + ports.NTANOVA_PGPORT).length > 103)
    throw new Error('Chemin trop long pour PostgreSQL : choisissez un dossier plus court.');
  for (const nom of Object.keys(ports)) await exigerLibre(Number(ports[nom]), nom);

  mkdirSync(espace, { recursive: true, mode: 0o700 });
  const marque = join(espace, 'exercice-perte.json');
  const id = randomUUID();
  writeFileSync(marque, JSON.stringify({ usage: 'exercice-perte', id }) + '\n', { flag: 'wx' });
  const recette = join(espace, 'recette');
  const reprise = join(espace, 'reprise');

  const lancer = (instance, script, ...args) => {
    try {
      return execFileSync(process.execPath, [join(ici, script), ...args], {
        cwd: ici,
        encoding: 'utf8',
        stdio: ['ignore', 'pipe', 'pipe'],
        maxBuffer: 1 << 26,
        env: {
          HOME: homedir(),
          LANG: 'en_US.UTF-8',
          PATH: '/opt/homebrew/opt/postgresql@17/bin:/opt/homebrew/bin:' + process.env.PATH,
          ...ports,
          NTANOVA_ESPACE: espace,
          NTANOVA_INSTANCE: instance,
        },
      }).trim();
    } catch (e) {
      const motif = /^(?:\w*Error[^:]*|Error): .+$/m.exec(e.stderr ?? '')?.[0] ?? e.message;
      const detail = /stdout: '(.+?)\\n'/.exec(e.stderr ?? '')?.[1] ?? '';
      throw new Error([script, args[0], motif, detail].join(' · ').slice(0, 600), { cause: e });
    }
  };
  const relever = (instance, reference = '') =>
    JSON.parse(lancer(instance, 'exercice-perte.mjs', 'relever', reference));
  const copie = (instance, ...args) => JSON.parse(lancer(instance, 'copie.mjs', ...args));
  const demarrer = (instance) => {
    const debut = performance.now();
    try {
      lancer(instance, 'commande.mjs', 'demarrer');
    } catch (e) {
      // Le tout premier démarrage peut dépasser l'attente prévue : le second appel la reprend.
      if (!/Démarrage incomplet/.test(e.message)) throw e;
      lancer(instance, 'commande.mjs', 'demarrer');
    }
    return Math.round(performance.now() - debut);
  };
  const arreter = (instance) => lancer(instance, 'commande.mjs', 'arreter');

  /** Le seul effacement du programme : l'espace marqué par cette exécution, ou une instance arrêtée dedans. */
  const effacer = (chemin) => {
    assert.ok(chemin === espace || chemin === recette, 'Effacement hors de l’espace jetable.');
    assert.equal(realpathSync(chemin), chemin);
    assert.equal(JSON.parse(lire(marque)).id, id, 'Espace d’une autre exécution.');
    for (const instance of [recette, reprise])
      assert.ok(!existsSync(join(instance, 'pg/postmaster.pid')), 'Base encore en marche.');
    rmSync(chemin, { recursive: true });
  };

  let interruption;
  const noter = (signal) => (interruption = signal);
  for (const signal of ['SIGINT', 'SIGTERM', 'SIGHUP']) process.on(signal, noter);
  const suite = async () => {
    await laisserPasser();
    if (interruption) throw new Error('Exercice interrompu.');
  };

  const depart = performance.now();
  try {
    // 1. Une copie du site de test, avec ses propres ports.
    const version = lire(join(modele, 'recette/version'));
    assert.match(version, /^[a-f0-9]{40}$/);
    mkdirSync(join(espace, 'versions'));
    execFileSync('cp', ['-Rc', join(modele, 'depart-recette'), recette]);
    execFileSync('cp', ['-Rc', join(modele, 'versions', version), join(espace, 'versions')]);
    writeFileSync(join(recette, 'version'), version);
    writeFileSync(
      join(recette, 'pg/postgresql.auto.conf'),
      `listen_addresses = ''\nunix_socket_directories = '${recette}'\nport = ${ports.NTANOVA_PGPORT}\n`,
    );
    lancer('recette', 'exercice-perte.mjs', 'adapter');
    demarrer('recette');
    arreter('recette');
    await suite();

    // 2 et 3. L'état de départ, la sauvegarde, puis une demande qu'elle ne contient pas.
    const avant = relever('recette');
    const sauvegarde = copie('recette', 'sauvegarder');
    await suite();
    demarrer('recette');
    const reference = await ecrireUneDemande();
    arreter('recette');
    const auMomentDeLaPerte = relever('recette', reference);
    assert.equal(auMomentDeLaPerte.demandePresente, true);
    assert.equal(auMomentDeLaPerte.nombres.demandes, avant.nombres.demandes + 1);
    await suite();

    // 4. La perte : base, photos, clés et réglages de l'instance.
    effacer(recette);
    assert.ok(!existsSync(recette));

    // 6. D'abord ce qui doit échouer, sans rien laisser derrière.
    const copieGardee = join(espace, 'sauvegardes', sauvegarde.id);
    const refuser = (motif) => {
      assert.throws(() => copie('reprise', 'restaurer', sauvegarde.id), motif);
      return motif.source;
    };
    const archive = join(copieGardee, 'base.dump');
    const octets = readFileSync(archive);
    const abimee = Buffer.from(octets);
    abimee[abimee.length >> 1] ^= 1;
    writeFileSync(archive, abimee);
    const refus = { sauvegardeAbimee: refuser(/Sauvegarde PostgreSQL modifiée/) };
    assert.ok(!existsSync(reprise), 'Restauration à moitié faite.');
    writeFileSync(archive, octets);
    const photo = join(
      copieGardee,
      'prive',
      Object.keys(avant.fichiers).find((f) => f.startsWith('releves/')),
    );
    renameSync(photo, join(espace, 'photo-ecartee'));
    refus.photoManquante = refuser(/Photo manquante/);
    assert.ok(!existsSync(reprise), 'Restauration à moitié faite.');
    renameSync(join(espace, 'photo-ecartee'), photo);
    await suite();

    // 5. La vraie restauration, comparée ligne par ligne et fichier par fichier.
    const restauration = copie('reprise', 'restaurer', sauvegarde.id);
    refus.cibleDejaRemplie = refuser(/cible vierge/);
    const retrouve = relever('reprise', reference);
    assert.deepEqual(retrouve.base, avant.base, 'Une ligne de la base a changé.');
    assert.deepEqual(retrouve.fichiers, avant.fichiers, 'Un fichier a changé.');
    assert.equal(retrouve.demandePresente, false);
    await suite();
    const redemarrageMs = demarrer('reprise');
    const [numero, code, sha256] = avant.image;
    assert.equal((await appeler('/')).statut, 200);
    const fiche = await appeler('/ecoles/' + numero + '/', { suivre: true });
    assert.equal(fiche.statut, 200);
    const adresse = '/medias/' + numero + '/' + code + '/';
    assert.ok(fiche.corps.toString().includes(adresse), 'La fiche ne montre plus sa photo.');
    const image = await appeler(adresse + 'grand.webp');
    assert.equal(image.statut, 200);
    assert.equal(empreinte(image.corps), sha256, 'La photo servie a changé.');
    const apres = relever('reprise').nombres;
    assert.deepEqual(apres, avant.nombres);

    const { transitoires } = await import('./inventaire.mjs');
    return {
      resultat: 'tout est retrouvé',
      donnees: 'fictives, sur ce Mac',
      version,
      avant: avant.nombres,
      apres,
      lignesIdentiques: avant.base.nombre,
      fichiersIdentiques: Object.keys(avant.fichiers).length,
      pagesOuvertes: ['accueil', 'fiche ' + numero, 'photo ' + numero],
      dureesMs: {
        sauvegarde: sauvegarde.dureeMs,
        restauration: restauration.dureeMs,
        redemarrage: redemarrageMs,
        exercice: Math.round(performance.now() - depart),
      },
      octets: { base: sauvegarde.dump, copie: sauvegarde.octets },
      perdu: {
        demandesEcritesApresLaSauvegarde:
          auMomentDeLaPerte.nombres.demandes - retrouve.nombres.demandes,
        jamaisSauvegarde: transitoires,
      },
      refus,
    };
  } finally {
    // Rien n'est effacé tant qu'un programme lancé ici tourne encore.
    for (const instance of ['recette', 'reprise'])
      if (existsSync(join(espace, instance, 'pg/PG_VERSION'))) arreter(instance);
    effacer(espace);
    for (const signal of ['SIGINT', 'SIGTERM', 'SIGHUP']) process.off(signal, noter);
  }
}

function exigerLibre(port, nom) {
  return new Promise((ok, refuser) => {
    const prise = net.connect({ host: '127.0.0.1', port });
    prise.on('connect', () => {
      prise.destroy();
      refuser(new Error('Port déjà pris : ' + nom + '=' + port));
    });
    prise.on('error', () => ok());
  });
}

async function appeler(chemin, { corps, cookies, suivre } = {}) {
  const hote = 'ntanova.localhost:' + ports.NTANOVA_PORT_ALIAS;
  const reponse = await new Promise((ok, refuser) => {
    const req = http.request(
      {
        host: '127.0.0.1',
        port: ports.NTANOVA_PORT_ALIAS,
        path: chemin,
        method: corps ? 'POST' : 'GET',
        timeout: 15_000,
        headers: {
          host: hote,
          ...(cookies ? { cookie: cookies } : {}),
          ...(corps
            ? {
                'content-type': 'application/x-www-form-urlencoded',
                'content-length': Buffer.byteLength(corps),
                origin: 'http://' + hote,
              }
            : {}),
        },
      },
      (res) => {
        const morceaux = [];
        res.on('data', (m) => morceaux.push(m));
        res.on('error', refuser);
        res.on('end', () =>
          ok({
            statut: res.statusCode,
            corps: Buffer.concat(morceaux),
            versAdresse: res.headers.location,
            cookies: (res.headers['set-cookie'] ?? []).map((c) => c.split(';')[0]).join('; '),
          }),
        );
      },
    );
    req.on('timeout', () => req.destroy(new Error('Le site ne répond pas : ' + chemin)));
    req.on('error', refuser);
    req.end(corps);
  });
  if (!suivre || !reponse.versAdresse) return reponse;
  return appeler(new URL(reponse.versAdresse, 'http://' + hote).pathname);
}

/** Par le vrai formulaire, comme une famille. Rend la référence affichée. */
async function ecrireUneDemande() {
  const page = await appeler('/contact/', { suivre: true });
  assert.equal(page.statut, 200);
  const champs = new URLSearchParams();
  for (const [balise] of page.corps.toString().matchAll(/<input[^>]*type="hidden"[^>]*>/g)) {
    const nom = /name="([^"]*)"/.exec(balise)?.[1];
    if (nom) champs.set(nom, /value="([^"]*)"/.exec(balise)?.[1] ?? '');
  }
  champs.set('sujet', 'autre');
  champs.set('message', 'Message fictif, écrit entre la sauvegarde et la perte.');
  champs.set('reponse', 'non');
  const recu = await appeler('/contact', { corps: String(champs), cookies: page.cookies });
  assert.equal(recu.statut, 200, 'La demande n’est pas passée.');
  const reference = /référence <strong>([^<]+)<\/strong>/.exec(recu.corps.toString())?.[1];
  assert.ok(reference, 'Référence de la demande absente.');
  return reference;
}

if (import.meta.main) {
  const [action, reference] = process.argv.slice(2);
  if (action === 'relever') console.log(JSON.stringify(await relever(reference)));
  else if (action === 'adapter') await adapterLePort();
  else if (action) throw new Error('Cet exercice ne prend pas d’option.');
  else {
    try {
      console.log(JSON.stringify(await exercice(), null, 2));
    } catch (e) {
      console.error('Exercice arrêté · ' + e.message.split('\n')[0]);
      process.exitCode = 1;
    }
  }
}
