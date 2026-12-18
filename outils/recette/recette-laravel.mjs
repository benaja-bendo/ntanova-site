#!/usr/bin/env node
// La recette à la main de Laravel sur la pile éphémère locale (lot 10 bis), après
// `node outils/recette/donnees-laravel.mjs --garder` :
//
//   node outils/recette/recette-laravel.mjs            les comptes fictifs, leurs mots de passe et le code d'Ada du moment
//   node outils/recette/recette-laravel.mjs code       le seul code TOTP d'Ada (« code secours » : son facteur de secours)
//   node outils/recette/recette-laravel.mjs serveur    Laravel (PHP et Vite) branché sur la pile : http://127.0.0.1:8010/connexion
//   node outils/recette/recette-laravel.mjs portable   même serveur, comptes de la copie PostgreSQL, sans Supabase Auth
//   node outils/recette/recette-laravel.mjs arreter    la pile effacée avec ses identifiants, le verrou rendu
//
// Les identifiants n'existent que dans le dossier de la pile (`identifiants-recette.json`, lisible par ce seul compte
// du Mac) : ils disparaissent avec elle. Rien de ceci ne touche Laravel : aucune connexion de secours, aucun compte ni
// mot de passe dans le code, et Laravel refuse toute Data API hors de cette machine.
import { spawnSync, spawn } from 'node:child_process';
import { existsSync, readFileSync, statSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { IDENTIFIANTS, PERSONNES } from './recette-commun.mjs';
import { totp as codeTotp } from './totp.mjs';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
const LARAVEL = 'http://127.0.0.1:8010';
const arreter = (message) => {
  console.error(message);
  process.exit(1);
};

const lire = () => {
  let infos;
  try {
    infos = statSync(IDENTIFIANTS);
  } catch {
    arreter(`Aucune pile de recette gardée : node outils/recette/donnees-laravel.mjs --garder`);
  }
  if ((infos.mode & 0o077) !== 0 || infos.uid !== process.getuid())
    arreter(`${IDENTIFIANTS} est lisible par d'autres comptes : refusé.`);
  const fichier = JSON.parse(readFileSync(IDENTIFIANTS, 'utf8'));
  const u = new URL(fichier.laravel.NTANOVA_DONNEES_URL);
  if (u.protocol !== 'http:' || u.hostname !== '127.0.0.1' || !u.port.startsWith('564'))
    arreter(`${u.host} n'est pas la pile éphémère locale : refusé.`);
  return fichier;
};

const pile = (jeton, ...args) =>
  spawnSync(PILE, args, {
    encoding: 'utf8',
    env: { ...process.env, NTANOVA_RECETTE_JETON: jeton },
  });

// La pile répond-elle encore, et est-ce bien celle de ces identifiants (même verrou, même jeton) ?
const verifierLaPile = (fichier) => {
  const r = pile(fichier.jeton, 'etat', 'source');
  if (r.status !== 0)
    arreter(`La pile de ces identifiants ne répond plus : ${(r.stderr ?? '').trim()}`);
};

const ada = (fichier) => fichier.comptes.find((c) => c.cle === 'ada');
const resteDuCode = () => 30 - (Math.floor(Date.now() / 1000) % 30);

const commande = process.argv[2] ?? 'identifiants';
const fichier = lire();

if (commande === 'identifiants') {
  verifierLaPile(fichier);
  console.log(`Comptes fictifs de cette pile seulement (${LARAVEL}/connexion) :\n`);
  for (const c of fichier.comptes) {
    console.log(`  ${c.courriel.padEnd(24)} ${c.motDePasse}`);
    console.log(`  ${''.padEnd(24)} ${PERSONNES[c.cle]?.role ?? ''}\n`);
  }
  const a = ada(fichier);
  if (a?.totp)
    console.log(
      `Code d'Ada maintenant : ${codeTotp(a.totp)} (encore ${resteDuCode()} s). Ensuite : node outils/recette/recette-laravel.mjs code`,
    );
} else if (commande === 'code') {
  const a = ada(fichier);
  const secret = process.argv[3] === 'secours' ? a?.totpSecours : a?.totp;
  if (!secret) arreter('Ada n’a pas de facteur dans ces identifiants.');
  console.log(`${codeTotp(secret)} (encore ${resteDuCode()} s)`);
} else if (commande === 'serveur' || commande === 'portable') {
  verifierLaPile(fichier);
  console.log(
    `Laravel sur la pile éphémère : ${LARAVEL}/connexion (Ctrl-C pour arrêter le serveur, la pile reste).`,
  );
  // `--no-reload` : sans lui, `artisan serve` retire au serveur PHP les variables qui ne sont pas dans sa liste et relit
  // seulement apps/laravel/.env ; Laravel ne verrait pas la pile.
  const env = { ...process.env, ...fichier.laravel };
  if (commande === 'portable') {
    const copie = join(dirname(IDENTIFIANTS), 'portable.json');
    if (!existsSync(copie)) {
      const r = spawnSync(join(RACINE, 'outils/recette/cloner-comptes-laravel.sh'), [], {
        env: { ...process.env, NTANOVA_RECETTE_JETON: fichier.jeton },
        stdio: 'inherit',
      });
      if (r.status !== 0) arreter('Copie des comptes interrompue.');
    }
    Object.assign(env, JSON.parse(readFileSync(copie, 'utf8')), { NTANOVA_COMPTES: 'laravel' });
  }
  const laravel = join(RACINE, 'apps/laravel');
  const enfants = [
    spawn('php', ['artisan', 'serve', '--host=127.0.0.1', '--port=8010', '--no-reload'], {
      cwd: laravel,
      stdio: 'inherit',
      env,
    }),
    spawn('pnpm', ['--dir', laravel, 'run', 'dev:vite'], { stdio: 'inherit', env }),
  ];
  const fin = () => {
    for (const e of enfants) e.kill('SIGTERM');
  };
  process.on('SIGINT', fin);
  process.on('SIGTERM', fin);
  for (const e of enfants)
    e.on('exit', (code) => {
      fin();
      process.exitCode = code ?? 0;
    });
} else if (commande === 'arreter') {
  const r = pile(fichier.jeton, 'liberer');
  process.stdout.write(r.stdout ?? '');
  process.stderr.write(r.stderr ?? '');
  process.exit(r.status ?? 1);
} else {
  arreter('Commandes : identifiants (par défaut), code [secours], serveur, arreter.');
}
