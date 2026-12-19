import {
  openSync,
  existsSync,
  closeSync,
  readFileSync,
  mkdirSync,
  unlinkSync,
  writeFileSync,
  renameSync,
  realpathSync,
  lstatSync,
} from 'node:fs';
import { spawn } from 'node:child_process';
import { join } from 'node:path';
import { setTimeout as attendre } from 'node:timers/promises';
import https from 'node:https';
import {
  outils,
  dossier,
  espace,
  laravel,
  version,
  pilote,
  racine,
  arreterBase,
  environnement,
  chrome,
  optionsChrome,
  preparer,
  noms,
  lire,
  fichier,
  executer,
  baseActive,
  ports,
  instance,
  systeme,
} from './environnement.mjs';

for (const chemin of [espace, dossier]) {
  if (existsSync(chemin) && (realpathSync(chemin) !== chemin || lstatSync(chemin).mode & 0o077)) {
    throw new Error('Dossier local privé requis.');
  }
}

function pid() {
  if (!existsSync(fichier('frontal.pid'))) return null;
  const id = Number(lire('frontal.pid'));
  if (!Number.isSafeInteger(id) || id < 2) throw new Error('Numéro de processus invalide.');
  try {
    if (executer('ps', ['-p', String(id), '-o', 'command=']).includes(join(pilote, 'frontal.mjs')))
      return id;
  } catch {
    return null;
  }
  return null;
}
function verifier(servername) {
  return new Promise((resolve) => {
    const req = https.get(
      {
        hostname: '127.0.0.1',
        headers: { host: servername },
        servername,
        port: ports.https,
        ca: lire('cert.pem'),
        path: '/up',
        timeout: 1500,
      },
      (res) => {
        res.resume();
        resolve(
          res.statusCode === 200 && (!version || res.headers['x-ntanova-version'] === version),
        );
      },
    );
    req.on('timeout', () => req.destroy());
    req.on('error', () => resolve(false));
  });
}
async function sante() {
  if (!pid() || !baseActive()) return false;
  return (await Promise.all(noms.map(verifier))).every(Boolean);
}
async function demarrer() {
  if (!pid()) {
    if (
      ['reprise', 'demonstration'].includes(instance) &&
      !existsSync(fichier('restauration.json'))
    )
      throw new Error('Contrôle de la restauration requis.');
    if (version) (await import('./paquet.mjs')).verifierVersion(version);
    if (instance !== 'atelier' && !existsSync(fichier('acces')))
      throw new Error(
        'Données de démonstration absentes. Restaurer ou initialiser avant le démarrage.',
      );
    preparer();
    if (existsSync(fichier('frontal.pid'))) unlinkSync(fichier('frontal.pid'));
    const journal = openSync(fichier('frontal.log'), 'a');
    const proc = spawn(process.execPath, [join(pilote, 'frontal.mjs'), instance], {
      cwd: pilote,
      env: { ...systeme, NTANOVA_INSTANCE: instance },
      detached: true,
      stdio: ['ignore', journal, journal],
    });
    proc.unref();
    closeSync(journal);
  }
  for (let i = 0; i < 60; i++) {
    if (await sante()) {
      console.log('Prêt sur ce Mac · ' + noms.map((h) => 'https://' + h + '/').join(' · '));
      return;
    }
    await attendre(100);
  }
  throw new Error('Démarrage incomplet. Vérifiez les ports et ' + fichier('frontal.log'));
}
async function arreter() {
  const id = pid();
  if (id) {
    process.kill(id, 'SIGTERM');
    for (let i = 0; pid() && i < 50; i++) await attendre(100);
    if (pid()) throw new Error('Le frontal tourne toujours.');
  }
  arreterBase();
  console.log('Arrêt local · ' + instance);
}
switch (process.argv[2]) {
  case 'initialiser':
    if (!['atelier', 'recette'].includes(instance))
      throw new Error('La source fictive est réservée à l’atelier et à la recette.');
    preparer();
    console.log(
      executer('php', [join(outils, 'jeu.php')], {
        cwd: join(racine, 'apps/laravel'),
        env: {
          ...environnement(),
          APP_PACKAGES_CACHE: fichier('fixtures-packages.php'),
          APP_SERVICES_CACHE: fichier('fixtures-services.php'),
          NTANOVA_JEU: 'fictif',
        },
      }),
    );
    break;
  case 'version':
    if (!process.argv[3]) {
      console.log(version ?? 'atelier');
      break;
    }
    if (pid() || baseActive())
      throw new Error('Arrêtez cette instance avant de changer de version.');
    if (instance === 'atelier') throw new Error('L’atelier ne sert que le code du clone.');
    {
      const { verifierVersion } = await import('./paquet.mjs');
      const { revision } = verifierVersion(process.argv[3]);
      mkdirSync(fichier(), { recursive: true });
      if (existsSync(fichier('pg/PG_VERSION')) && !existsSync(fichier('acces')))
        throw new Error('Installation incomplète.');
      writeFileSync(fichier('version.tmp'), revision, { flag: 'wx' });
      renameSync(fichier('version.tmp'), fichier('version'));
      console.log('Version choisie · ' + revision.slice(0, 8));
    }
    break;
  case 'reinitialiser': {
    if (instance !== 'demonstration')
      throw new Error('Seule la démonstration fictive peut être réinitialisée.');
    const { id } = JSON.parse(readFileSync(join(espace, 'demo.json'), 'utf8'));
    await arreter();
    const { remiseAZero } = await import('./copie.mjs');
    const bilan = remiseAZero(id);
    console.log(
      'Jeu fictif restauré et contrôlé · ' +
        bilan.lignes +
        ' lignes et ' +
        bilan.photos +
        ' photos privées. Ancienne démonstration rangée hors du site.',
    );
    executer(process.execPath, [join(outils, 'commande.mjs'), 'demarrer'], {
      env: { ...systeme, NTANOVA_INSTANCE: instance },
      stdio: 'inherit',
    });
    break;
  }
  case 'acces':
    if (!existsSync(fichier('acces'))) throw new Error('Données de démonstration absentes.');
    console.log('Mot de passe des comptes fictifs sur ce Mac · ' + lire('acces'));
    break;
  case 'demarrer':
    await demarrer();
    break;
  case 'ouvrir': {
    await demarrer();
    // Un profil encore ouvert ne doit jamais être déplacé par une remise à zéro de la base.
    const { X509Certificate } = await import('node:crypto');
    const empreinte = new X509Certificate(lire('cert.pem')).fingerprint256.replaceAll(':', '');
    const profil = join(espace, 'chrome-' + instance + '-' + empreinte);
    mkdirSync(profil, { recursive: true });
    if (realpathSync(profil) !== profil || lstatSync(profil).mode & 0o077)
      throw new Error('Profil privé requis.');
    spawn(
      chrome,
      [...optionsChrome(), '--user-data-dir=' + profil, '--new-window', 'https://' + noms[0] + '/'],
      { detached: true, stdio: 'ignore' },
    ).unref();
    break;
  }
  case 'arreter':
    await arreter();
    break;
  case 'code':
    if (!baseActive()) throw new Error('Démarrez la démonstration locale.');
    console.log(
      'Compte fictif admin · ' +
        executer('php', [join(outils, 'code.php')], {
          cwd: laravel,
          env: { ...environnement(), NTANOVA_JEU: 'fictif' },
        }).trim() +
        ' · code renouvelé toutes les 30 secondes',
    );
    break;
  case 'etat':
    if (!(await sante())) {
      console.error('Instance arrêtée ou incomplète.');
      process.exitCode = 1;
    } else
      console.log(
        'PostgreSQL et trois hôtes disponibles · ' + (version?.slice(0, 8) ?? 'atelier') + '.',
      );
    break;
  default:
    console.error(
      'Utilisation : outils/espaces/ntanova initialiser | version | demarrer | ouvrir | acces | code | etat | arreter | reinitialiser',
    );
    process.exitCode = 2;
}
