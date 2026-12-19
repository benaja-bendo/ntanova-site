import { openSync, existsSync, closeSync } from 'node:fs';
import { spawn } from 'node:child_process';
import { join } from 'node:path';
import { setTimeout as attendre } from 'node:timers/promises';
import https from 'node:https';
import {
  outils,
  environnement,
  laravel,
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
    if (executer('ps', ['-p', String(id), '-o', 'command=']).includes(join(outils, 'frontal.mjs')))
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
        resolve(res.statusCode === 200);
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
    preparer();
    const journal = openSync(fichier('frontal.log'), 'a');
    const proc = spawn(process.execPath, [join(outils, 'frontal.mjs')], {
      cwd: outils,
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
  if (baseActive()) executer('pg_ctl', ['-D', fichier('pg'), '-m', 'fast', '-w', 'stop']);
  console.log('Arrêt local · ' + instance);
}
switch (process.argv[2]) {
  case 'initialiser':
    preparer();
    console.log(
      executer('php', [join(outils, 'jeu.php')], {
        cwd: laravel,
        env: { ...environnement(), NTANOVA_JEU: 'fictif' },
      }),
    );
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
