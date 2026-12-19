import { openSync, existsSync, closeSync } from 'node:fs';
import { spawn } from 'node:child_process';
import { join } from 'node:path';
import { setTimeout as attendre } from 'node:timers/promises';
import https from 'node:https';
import {
  outils,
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
    if (version) (await import('./paquet.mjs')).verifierVersion(version);
    if (instance !== 'atelier' && !existsSync(fichier('acces')))
      throw new Error(
        'Données de démonstration absentes. Restaurer ou initialiser avant le démarrage.',
      );
    preparer();
    const journal = openSync(fichier('frontal.log'), 'a');
    const proc = spawn(process.execPath, [join(pilote, 'frontal.mjs')], {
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
      const { mkdirSync, writeFileSync, renameSync } = await import('node:fs');
      const { revision } = verifierVersion(process.argv[3]);
      mkdirSync(fichier(), { recursive: true });
      if (existsSync(fichier('pg/PG_VERSION')) && !existsSync(fichier('acces')))
        throw new Error('Installation incomplète.');
      writeFileSync(fichier('version.tmp'), revision);
      renameSync(fichier('version.tmp'), fichier('version'));
      console.log('Version choisie · ' + revision.slice(0, 8));
    }
    break;
  case 'demarrer':
    await demarrer();
    break;
  case 'ouvrir':
    await demarrer();
    spawn(
      chrome,
      [
        ...optionsChrome(),
        '--user-data-dir=' + fichier('profil-chrome'),
        'https://' + noms[0] + '/',
      ],
      { detached: true, stdio: 'ignore' },
    ).unref();
    break;
  case 'arreter':
    await arreter();
    break;
  case 'code':
    if (!baseActive()) throw new Error('Démarrez la démonstration locale.');
    console.log(
      'Compte fictif admin · ' +
        (await import('./admin.mjs')).code() +
        ' · code renouvelé toutes les 30 secondes',
    );
    break;
  case 'etat':
    if (!(await sante())) {
      console.error('Instance arrêtée ou incomplète.');
      process.exitCode = 1;
    } else console.log('PostgreSQL et trois hôtes disponibles.');
    break;
  default:
    console.error(
      'Utilisation : outils/espaces/ntanova initialiser | demarrer | ouvrir | code | etat | arreter',
    );
    process.exitCode = 2;
}
