// Construit hors du clone depuis une révision locale. Les dépendances sont déjà installées et verrouillées.
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { join, dirname, basename, relative } from 'node:path';
import {
  readFileSync,
  writeFileSync,
  realpathSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  renameSync,
  cpSync,
  rmSync,
  symlinkSync,
  readdirSync,
  lstatSync,
} from 'node:fs';
import { espace, racine, systeme, executer } from './environnement.mjs';

const versions = join(espace, 'versions');
const lire = (chemin) => readFileSync(chemin, 'utf8');
const digest = (chemin) => createHash('sha256').update(readFileSync(chemin)).digest('hex');
const options = (cwd, env = {}) => ({ cwd, env: { ...systeme, ...env } });
const git = (args) => executer('git', args, options(racine)).trim();

function journaliser(cwd, programme, args, env = {}) {
  try {
    return executer(programme, args, options(cwd, env));
  } catch (e) {
    console.error((e.stdout || '').slice(-650), (e.stderr || '').slice(-680));
    throw e;
  }
}

// L'installateur de courrier ne copie que la fermeture des dépendances de smtp-server du verrou pnpm.
function ajouterCourrier(cible) {
  const versionsInstallees = new Map();
  function ajouter(nom, origine, attendue) {
    const source = realpathSync(join(origine, 'node_modules', nom));
    const paquet = JSON.parse(lire(join(source, 'package.json')));
    assert.equal(paquet.version, attendue);
    if (versionsInstallees.has(nom)) {
      assert.equal(versionsInstallees.get(nom), attendue);
      return;
    }
    versionsInstallees.set(nom, attendue);
    cpSync(source, join(cible, 'node_modules', nom), {
      recursive: true,
      filter: (f) => basename(f) !== 'node_modules',
    });
    for (const [dep, v] of Object.entries(paquet.dependencies || {}))
      ajouter(dep, dirname(dirname(source)), v);
  }
  const paquet = JSON.parse(lire(join(racine, 'package.json')));
  ajouter(
    'smtp-server',
    racine,
    paquet.devDependencies?.['smtp-server'] ?? paquet.dependencies?.['smtp-server'],
  );
  return Object.fromEntries(versionsInstallees);
}

export function inventorier(dossier) {
  const somme = createHash('sha256');
  let nombre = 0,
    octets = 0;
  function parcourir(parent) {
    for (const nom of readdirSync(parent).sort()) {
      const chemin = join(parent, nom);
      const info = lstatSync(chemin);
      if (info.isDirectory()) {
        parcourir(chemin);
        continue;
      }
      assert.ok(info.isFile(), 'Fichier ordinaire requis · ' + relative(dossier, chemin));
      assert.ok(
        !/^(\.env(?:\..*)?|oauth-.*\.key|cert\.pem|tls\.key|acces|cle)$/.test(nom),
        'Configuration privée dans la version',
      );
      if (chemin === join(dossier, 'version.json')) continue;
      nombre++;
      octets += info.size;
      somme.update(JSON.stringify([relative(dossier, chemin), digest(chemin)]) + '\n');
    }
  }
  parcourir(dossier);
  return { nombre, octets, sha256: somme.digest('hex') };
}

export function verifierVersion(revision) {
  assert.match(revision, /^[a-f0-9]{40}$/);
  const chemin = join(versions, revision);
  const bilan = JSON.parse(lire(join(chemin, 'version.json')));
  assert.equal(bilan.revision, revision);
  assert.deepEqual(inventorier(chemin), bilan.contenu);
  return bilan;
}

export function construire(reference = 'HEAD') {
  assert.match(reference, /^(?:HEAD|[0-9a-f]{7,40})$/);
  const revision = git(['rev-parse', '--verify', reference + '^{commit}']);
  const cible = join(versions, revision);
  if (existsSync(cible)) return verifierVersion(revision);
  mkdirSync(versions, { recursive: true });
  const travail = mkdtempSync(join(versions, '.construction-'));
  const app = join(travail, 'source'),
    paquet = join(travail, 'paquet');
  try {
    mkdirSync(app);
    mkdirSync(paquet);
    git([
      'archive',
      '--format=tar',
      '-o',
      join(travail, 'fichiers.tar'),
      revision,
      'apps/laravel',
      'apps/relais',
      'src/ui/jetons.css',
      'src/modele/carte',
      'src/modele/carte-accueil.ts',
      'src/modele/geo-divisions.ts',
      'src/partage/polices',
      'public/guide-relais',
      'public/polices',
      'public/dessins',
      'public/favicon.svg',
      'public/favicon-48.png',
      'public/apple-touch-icon.png',
      'public/icone.svg',
      'pnpm-lock.yaml',
      'outils/espaces',
      'package.json',
    ]);
    executer('tar', ['-xf', join(travail, 'fichiers.tar')], options(app));
    for (const chemin of ['pnpm-lock.yaml', 'apps/laravel/composer.lock']) {
      assert.equal(
        digest(join(app, chemin)),
        digest(join(racine, chemin)),
        'Reconstruction avec des dépendances différentes interdite.',
      );
    }
    const serveur = join(app, 'apps/laravel'),
      relais = join(app, 'apps/relais');
    symlinkSync(join(racine, 'node_modules'), join(app, 'node_modules'), 'dir');
    for (const partie of ['laravel', 'relais']) {
      symlinkSync(
        join(racine, 'apps', partie, 'node_modules'),
        join(app, 'apps', partie, 'node_modules'),
        'dir',
      );
    }
    // Composer retire les dépendances de développement de la copie. Accès réseau et scripts désactivés.
    cpSync(join(racine, 'apps/laravel/vendor'), join(serveur, 'vendor'), { recursive: true });
    journaliser(
      serveur,
      'composer',
      [
        'install',
        '--no-dev',
        '--prefer-dist',
        '--no-plugins',
        '--no-scripts',
        '--no-interaction',
        '--no-progress',
        '--optimize-autoloader',
      ],
      {
        COMPOSER_DISABLE_NETWORK: '1',
        COMPOSER_HOME: join(espace, 'composer-vierge'),
        COMPOSER_NO_INTERACTION: '1',
      },
    );
    const installes = JSON.parse(lire(join(serveur, 'vendor/composer/installed.json'))).packages;
    const verrou = JSON.parse(lire(join(serveur, 'composer.lock'))).packages;
    const liste = (ps) => ps.map((p) => [p.name, p.version, p.dist?.reference]).sort();
    assert.deepEqual(liste(installes), liste(verrou));
    const variables = {
      GITHUB_SHA: revision,
      VITE_API_DRIVER: 'laravel',
      VITE_BASE: '/',
      VITE_GUIDE_URL: '/#/aide',
      npm_config_offline: 'true',
    };
    const index = join(relais, 'index.html');
    writeFileSync(
      index,
      lire(index).replace(
        '<head>',
        '<head><meta name="version-relais" content="' + revision + '">',
      ),
    );
    journaliser(serveur, 'pnpm', ['build'], variables);
    journaliser(relais, 'pnpm', ['build'], variables);
    for (const entree of [
      'app',
      'artisan',
      'bootstrap',
      'config',
      'database/migrations',
      'database/seeders',
      'lang',
      'public',
      'resources/views',
      'resources/polices',
      'routes',
      'composer.json',
      'composer.lock',
      'vendor',
    ]) {
      cpSync(join(serveur, entree), join(paquet, 'apps/laravel', entree), { recursive: true });
    }
    const dist = join(relais, 'dist');
    for (const f of readdirSync(join(dist, 'assets'))) {
      if (f.endsWith('.js'))
        assert.doesNotMatch(
          lire(join(dist, 'assets', f)),
          /supabase\.co|auth\/v1\/token|signInWithIdToken|ntanova-faux-serveur/,
        );
    }
    cpSync(dist, join(paquet, 'apps/relais/dist'), { recursive: true });
    for (const entree of ['frontal.mjs', 'routeur.php', 'environnement.mjs', 'courrier.mjs']) {
      const chemin = join('outils/espaces', entree);
      cpSync(join(app, chemin), join(paquet, chemin));
    }
    const courrier = ajouterCourrier(paquet);
    const bilan = {
      revision,
      php: installes.length,
      courrier,
      verrouPhp: digest(join(serveur, 'composer.lock')),
      verrouJs: digest(join(app, 'pnpm-lock.yaml')),
      relais: digest(join(dist, 'sw.js')),
      contenu: inventorier(paquet),
    };
    writeFileSync(join(paquet, 'version.json'), JSON.stringify(bilan, null, 2) + '\n');
    renameSync(paquet, cible);
    return bilan;
  } finally {
    rmSync(travail, { recursive: true, force: true });
  }
}

if (import.meta.main) console.log(JSON.stringify(construire(process.argv[2])));
