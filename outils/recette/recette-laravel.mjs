#!/usr/bin/env node
// La recette à la main de Laravel sur la pile éphémère locale (lot 10 bis), après
// `node outils/recette/donnees-laravel.mjs --garder` :
//
//   node outils/recette/recette-laravel.mjs            les comptes fictifs, leurs mots de passe et le code d'Ada du moment
//   node outils/recette/recette-laravel.mjs code       le seul code TOTP d'Ada (« code secours » : son facteur de secours)
//   node outils/recette/recette-laravel.mjs serveur    Laravel (PHP et Vite) branché sur la pile : http://127.0.0.1:8010/connexion
//   node outils/recette/recette-laravel.mjs portable   serveur sur PostgreSQL autonome, source arrêtée
//   node outils/recette/recette-laravel.mjs tester-portable   tests autonomes sur une copie jetable (56632), puis effacée
//   node outils/recette/recette-laravel.mjs portable-essai    serveur sur une copie jetable, effacée à l'arrêt, avec une
//                                                             question de NTanova en attente sur le site Centre
//   node outils/recette/recette-laravel.mjs parcours-portable parcours privés à 360 px sans JS sur la même copie
//   node outils/recette/recette-laravel.mjs arreter    la pile effacée avec ses identifiants, le verrou rendu
//
// Les identifiants n'existent que dans le dossier de la pile (`identifiants-recette.json`, lisible par ce seul compte
// du Mac) : ils disparaissent avec elle. Rien de ceci ne touche Laravel : aucune connexion de secours, aucun compte ni
// mot de passe dans le code, et Laravel refuse toute Data API hors de cette machine.
import { spawnSync, spawn } from 'node:child_process';
import { readFileSync, lstatSync } from 'node:fs';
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

// Le mot de passe du superutilisateur de la copie jetable ne sert qu'aux tests HTTP (`postgres-laravel.sh essai-http`) :
// ni ce script, ni le serveur, ni Vite, ni Playwright ne doivent le recevoir.
if ('NTANOVA_ESSAI_SUPER_MDP' in process.env)
  arreter('Mot de passe du superutilisateur de la copie présent : refusé.');

const commande = process.argv[2] ?? 'identifiants';
const autonome = [
  'portable',
  'tester-portable',
  'codes-portables',
  'code-portable',
  'portable-essai',
  'parcours-portable',
].includes(commande);
const dossier = '/tmp/ntanova-laravel-autonome';
// Ces commandes créent leur copie jetable par `postgres-laravel.sh essai`, `essai-parcours` (la même, avec une question
// de NTanova préparée par le circuit SQL existant) ou `essai-http`, qui leur passe les secrets de cette copie.
// La base en cours (56622) n'est ni lue ni modifiée.
const surCopieJetable = ['tester-portable', 'portable-essai', 'parcours-portable'].includes(
  commande,
);
// Dans la copie jetable, le serveur reçoit ses réglages de `postgres-laravel.sh essai`.
const dansLaCopie = process.env.NTANOVA_COMPTES_PORT === '56632';
const ESSAI = join(RACINE, 'outils/recette/postgres-laravel.sh');
const lirePrive = (chemin) => {
  let infos;
  try {
    infos = lstatSync(chemin);
  } catch {
    arreter(`Recette absente : ${chemin}`);
  }
  if (!infos.isFile() || (infos.mode & 0o077) !== 0 || infos.uid !== process.getuid())
    arreter(`${chemin} est lisible par d'autres comptes : refusé.`);
  return JSON.parse(readFileSync(chemin, 'utf8'));
};
const lire = () => {
  if (autonome) {
    const infos = lstatSync(dossier);
    if (!infos.isDirectory() || infos.uid !== process.getuid() || (infos.mode & 0o077) !== 0)
      arreter('Dossier de recette non privé.');
    const { NTANOVA_COMPTES_MDP, NTANOVA_COMPTES_CLE, NTANOVA_ANNUAIRE_MOT_DE_PASSE } = dansLaCopie
      ? process.env
      : surCopieJetable
        ? {}
        : lirePrive(join(dossier, 'portable.json'));
    return {
      comptes: lirePrive(join(dossier, 'recette.json')).comptes,
      laravel: {
        NTANOVA_COMPTES_MDP,
        NTANOVA_COMPTES_CLE,
        NTANOVA_ANNUAIRE_MOT_DE_PASSE,
        NTANOVA_COMPTES: 'laravel',
        NTANOVA_CATALOGUE: 'postgres',
        NTANOVA_ANNUAIRE_HOTE: '127.0.0.1',
        NTANOVA_ANNUAIRE_BASE: 'comptes_laravel',
        NTANOVA_ANNUAIRE_PORT: dansLaCopie ? '56632' : '56622',
        NTANOVA_COMPTES_PORT: dansLaCopie ? '56632' : '56622',
        NTANOVA_ANNUAIRE_UTILISATEUR: 'ntanova_laravel_lecture',
        NTANOVA_DONNEES_URL: '',
        NTANOVA_DONNEES_CLE_PUBLIQUE: '',
        NTANOVA_RECETTE_JETON: '',
        NTANOVA_RECETTE_AUTONOME: 'oui',
        APP_DEBUG: 'false',
      },
    };
  }
  const fichier = lirePrive(IDENTIFIANTS);
  fichier.laravel.NTANOVA_COMPTES = 'supabase';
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

const fichier = lire();

// Une commande lancée dans une copie jetable restaurée avec le SQL de recette du dépôt, effacée ensuite.
const dansUneCopie = (mode, cwd, ...args) => {
  // Sans secret de la base en cours : la copie jetable fournit les siens.
  const publics = Object.fromEntries(
    Object.entries(fichier.laravel).filter(([, valeur]) => valeur !== undefined),
  );
  const r = spawnSync(ESSAI, [mode, ...args], {
    cwd,
    stdio: 'inherit',
    env: { ...process.env, ...publics },
  });
  process.exitCode = r.status ?? 1;
};

if (commande === 'tester-portable') {
  // Mode `essai-http` : commande de test fixe, seule à recevoir le mot de passe du superutilisateur de la copie.
  // Par exemple `--log-junit <fichier>` pour garder la liste des essais et leur état.
  dansUneCopie('essai-http', join(RACINE, 'apps/laravel'), ...process.argv.slice(3));
} else if (commande === 'portable-essai') {
  dansUneCopie('essai-parcours', RACINE, 'node', 'outils/recette/recette-laravel.mjs', 'portable');
} else if (commande === 'parcours-portable') {
  const vite = spawnSync('pnpm', ['--filter', '@ntanova/laravel', 'build'], {
    cwd: RACINE,
    stdio: 'inherit',
  });
  if (vite.status !== 0) arreter('Construction des feuilles de Laravel impossible.');
  dansUneCopie(
    'essai-parcours',
    RACINE,
    'pnpm',
    'exec',
    'playwright',
    'test',
    '-c',
    'playwright.laravel-compte.config.ts',
  );
} else if (commande === 'identifiants' || commande === 'codes-portables') {
  if (!autonome) verifierLaPile(fichier);
  console.log(`Comptes fictifs de cette pile seulement (${LARAVEL}/connexion) :\n`);
  for (const c of fichier.comptes) {
    console.log(`  ${c.courriel.padEnd(24)} ${c.motDePasse}`);
    console.log(`  ${''.padEnd(24)} ${PERSONNES[c.cle]?.role ?? ''}\n`);
  }
  const a = ada(fichier);
  if (a?.totp)
    console.log(
      `Code d'Ada maintenant : ${codeTotp(a.totp)} (encore ${resteDuCode()} s). Ensuite : node outils/recette/recette-laravel.mjs ${autonome ? 'code-portable' : 'code'}`,
    );
} else if (commande === 'code' || commande === 'code-portable') {
  const a = ada(fichier);
  const secret = process.argv[3] === 'secours' ? a?.totpSecours : a?.totp;
  if (!secret) arreter('Ada n’a pas de facteur dans ces identifiants.');
  console.log(`${codeTotp(secret)} (encore ${resteDuCode()} s)`);
} else if (commande === 'serveur' || commande === 'portable') {
  if (commande === 'portable' && dansLaCopie)
    console.log('Base : copie jetable sur 127.0.0.1:56632, effacée à l’arrêt du serveur.');
  if (!autonome) verifierLaPile(fichier);
  console.log(
    `Laravel sur la pile éphémère : ${LARAVEL}/connexion (Ctrl-C pour arrêter le serveur, la pile reste).`,
  );
  // `--no-reload` : sans lui, `artisan serve` retire au serveur PHP les variables qui ne sont pas dans sa liste et relit
  // seulement apps/laravel/.env ; Laravel ne verrait pas la pile.
  const env = { ...process.env, ...fichier.laravel };
  const laravel = join(RACINE, 'apps/laravel');
  // SMTP et boîte de test sur la boucle locale. Le conteneur disparaît à l’arrêt du serveur.
  let boite;
  if (autonome) {
    const r = spawnSync(
      'docker',
      [
        'run',
        '--rm',
        '-d',
        '--name',
        'ntanova-mailpit-autonome',
        '-p',
        '127.0.0.1:56625:1025',
        '-p',
        '127.0.0.1:56626:8025',
        'axllent/mailpit@sha256:ed9b00c609e77e99c79b93f1178255ebc271868920f2c69a8d166bd5634ed10d',
      ],
      { encoding: 'utf8' },
    );
    if (r.status !== 0) arreter(`Boîte fictive indisponible : ${r.stderr}`);
    boite = r.stdout.trim();
    console.log('Courriers fictifs : http://127.0.0.1:56626');
  }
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
    if (boite) {
      spawnSync('docker', ['stop', boite]);
      boite = undefined;
    }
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
  arreter(
    'Commandes : identifiants (par défaut), code [secours], serveur, arreter, portable, portable-essai, codes-portables, code-portable [secours], tester-portable, parcours-portable.',
  );
}
