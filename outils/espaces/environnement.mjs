import { execFileSync } from 'node:child_process';
import { homedir } from 'node:os';
import { randomBytes, X509Certificate, createHash } from 'node:crypto';
import { join, resolve } from 'node:path';
import { existsSync, mkdirSync, readFileSync, writeFileSync, lstatSync } from 'node:fs';

process.umask(0o077);
export const outils = import.meta.dirname;
export const racine = resolve(outils, '../..');
const portEnv = (nom, defaut) => {
  const brut = process.env[nom];
  if (!brut) return defaut;
  const n = Number(brut);
  if (!Number.isInteger(n) || n < 1024 || n > 65535) throw new Error('Port invalide : ' + nom);
  return n;
};
export const espace = process.env.NTANOVA_ESPACE ? resolve(process.env.NTANOVA_ESPACE) : join(homedir(), '.local/share/ntanova-espaces');
export const instance = process.env.NTANOVA_INSTANCE || 'atelier';
if (!['atelier', 'recette', 'demonstration', 'reprise'].includes(instance))
  throw new Error('Instance inconnue.');
export const dossier = join(espace, instance);
const temoin = join(dossier, 'version');
export const version = existsSync(temoin) ? readFileSync(temoin, 'utf8').trim() : null;
if (version !== null && !/^[a-f0-9]{40}$/.test(version))
  throw new Error('Révision locale illisible.');
const serveur = version ? join(espace, 'versions', version) : racine;
export const pilote = join(serveur, 'outils/espaces');
// Le serveur de développement ne sert jamais le dist réécrit par les parcours sur faux pilote.
export const relaisPublic = join(serveur, 'apps/relais', version ? 'dist' : 'dist-laravel');
export const laravel = join(serveur, 'apps/laravel');
export const noms = ['ntanova.test', 'ecole.ntanova.test', 'relais.ntanova.test'];
export const ports = {
  https: portEnv('NTANOVA_PORT_HTTPS', 18443),
  alias: portEnv('NTANOVA_PORT_ALIAS', 18081),
  php: portEnv('NTANOVA_PORT_PHP', 18082),
  smtp: portEnv('NTANOVA_PORT_SMTP', 18525),
};
export const chrome = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
export const fichier = (...noms) => join(dossier, ...noms);
export const lire = (...noms) => readFileSync(fichier(...noms), 'utf8').trim();
const surcharges = Object.fromEntries(
  ['NTANOVA_ESPACE', 'NTANOVA_PORT_HTTPS', 'NTANOVA_PORT_ALIAS', 'NTANOVA_PORT_PHP', 'NTANOVA_PORT_SMTP', 'NTANOVA_PGPORT', 'NTANOVA_SANS_BROTLI']
    .filter((k) => process.env[k] !== undefined)
    .map((k) => [k, process.env[k]]),
);
export const systeme = {
  HOME: homedir(),
  PATH: process.env.PATH,
  LANG: 'en_US.UTF-8',
  TZ: 'UTC',
  ...surcharges,
  PGHOST: dossier,
  PGPORT: String(portEnv('NTANOVA_PGPORT', 56317)),
  PGUSER: 'espaces',
  PGDATABASE: 'ntanova_fictive',
};
export function executer(programme, args, options = {}) {
  return execFileSync(programme, args, {
    cwd: dossier,
    env: systeme,
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'pipe'],
    ...options,
  });
}

export function environnement() {
  const storage = fichier('stockage');
  const moteur = fichier('moteur', version ?? 'atelier');
  return {
    ...systeme,
    APP_NAME: 'NTanova',
    APP_ENV: 'local',
    NTANOVA_ENV_DIR: dossier,
    APP_DEBUG: 'false',
    APP_URL: 'https://' + noms[0],
    APP_KEY: 'base64:' + lire('cle'),
    APP_LOCALE: 'fr',
    ESPACES_SITE: noms[0],
    ESPACES_ECOLE: noms[1],
    ESPACES_RELAIS: noms[2],
    DB_CONNECTION: 'pgsql',
    DB_HOST: dossier,
    DB_PORT: systeme.PGPORT,
    DB_USERNAME: systeme.PGUSER,
    DB_PASSWORD: '',
    DB_DATABASE: systeme.PGDATABASE,
    DB_URL: '',
    DB_SSLMODE: 'disable',
    REPRISE_SOURCE_URL: '',
    QUEUE_CONNECTION: 'sync',
    NTANOVA_SIMULATION: 'fictive',
    MAIL_MAILER: 'smtp',
    MAIL_HOST: '127.0.0.1',
    MAIL_PORT: String(ports.smtp),
    MAIL_SCHEME: 'smtp',
    MAIL_EHLO_DOMAIN: 'ntanova.test',
    MAIL_FROM_ADDRESS: 'courrier@ntanova.test',
    MAIL_FROM_NAME: 'NTanova',
    LOG_CHANNEL: 'single',
    LOG_LEVEL: 'warning',
    BROADCAST_CONNECTION: 'null',
    SESSION_DRIVER: 'database',
    SESSION_ENCRYPT: 'true',
    SESSION_DOMAIN: 'null',
    SESSION_SECURE_COOKIE: 'true',
    SESSION_COOKIE: '__Host-ntanova-site',
    SESSION_HTTP_ONLY: 'true',
    CACHE_STORE: 'database',
    GOOGLE_LOGIN_ENABLED: 'false',
    GOOGLE_CLIENT_ID: '',
    GOOGLE_CLIENT_SECRET: '',
    FILESYSTEM_DISK: 'local',
    LARAVEL_STORAGE_PATH: storage,
    RELAIS_PUBLIC_PATH: relaisPublic,
    VIEW_COMPILED_PATH: join(storage, 'framework/views'),
    APP_CONFIG_CACHE: join(moteur, 'config.php'),
    APP_ROUTES_CACHE: join(moteur, 'routes.php'),
    APP_EVENTS_CACHE: join(moteur, 'events.php'),
    APP_PACKAGES_CACHE: join(moteur, 'packages.php'),
    APP_SERVICES_CACHE: join(moteur, 'services.php'),
    ASSET_URL: '',
    BOOST_ENABLED: 'false',
    SCOLARITE_FICTIVE: 'true',
    ESSAI_ETUDIANT: 'true',
    ESSAI_FAMILLE: 'true',
    ESSAI_ARCHIVES: 'true',
    ESSAI_PROFESSEUR: 'true',
  };
}

export function artisan(args, env = {}) {
  return executer('php', ['artisan', ...args, '--no-interaction'], {
    cwd: laravel,
    env: { ...environnement(), ...env },
  });
}

export function baseActive() {
  if (!existsSync(fichier('pg/postmaster.pid'))) return false;
  try {
    executer('pg_ctl', ['-D', fichier('pg'), 'status']);
    return true;
  } catch {
    return false;
  }
}

export function preparerBase() {
  mkdirSync(dossier, { recursive: true });
  if (lstatSync(espace).isSymbolicLink() || lstatSync(espace).mode & 0o077)
    throw new Error('Racine de démonstration non privée.');
  if (lstatSync(dossier).isSymbolicLink() || lstatSync(dossier).mode & 0o077)
    throw new Error('Répertoire de démonstration non privé.');
  if (!executer('pg_ctl', ['--version']).includes(' 17.')) throw new Error('PostgreSQL 17 requis.');
  mkdirSync(fichier('moteur', version ?? 'atelier'), { recursive: true });
  for (const sous of [
    'app/private',
    'logs',
    'framework/cache/data',
    'framework/sessions',
    'framework/views',
  ]) {
    mkdirSync(fichier('stockage', sous), { recursive: true });
  }
  if (!existsSync(fichier('cle')))
    writeFileSync(fichier('cle'), randomBytes(32).toString('base64'), { flag: 'wx' });
  if (
    !existsSync(fichier('cert.pem')) ||
    Date.parse(new X509Certificate(lire('cert.pem')).validTo) < Date.now() + 86_400_000
  ) {
    const openssl = existsSync('/opt/homebrew/bin/openssl')
      ? '/opt/homebrew/bin/openssl'
      : 'openssl';
    executer(openssl, [
      'req',
      '-x509',
      '-newkey',
      'rsa:2048',
      '-nodes',
      '-days',
      '60',
      '-keyout',
      'tls.key',
      '-out',
      'cert.pem',
      '-subj',
      '/CN=ntanova.test',
      '-addext',
      'subjectAltName=' + noms.map((h) => 'DNS:' + h).join(','),
      '-addext',
      'basicConstraints=critical,CA:FALSE',
      '-addext',
      'extendedKeyUsage=serverAuth',
    ]);
  }
  if (!existsSync(fichier('pg/PG_VERSION'))) {
    executer('initdb', [
      '--locale=C',
      '--encoding=UTF8',
      '-D',
      fichier('pg'),
      '-U',
      systeme.PGUSER,
      '--auth-host=reject',
      '--auth-local=trust',
    ]);
    writeFileSync(
      fichier('pg/postgresql.auto.conf'),
      "listen_addresses = ''\nunix_socket_directories = '" +
        dossier.replaceAll("'", "''") +
        "'\nport = " +
        systeme.PGPORT +
        '\n',
    );
  }
  if (!baseActive())
    executer('pg_ctl', ['-D', fichier('pg'), '-l', fichier('postgres.log'), '-w', 'start']);
  if (
    executer('psql', [
      '-XAt',
      '-d',
      'postgres',
      '-c',
      "select 1 from pg_database where datname='ntanova_fictive'",
    ]).trim() !== '1'
  ) {
    executer('createdb', [systeme.PGDATABASE]);
  }
}
export function arreterBase() {
  if (baseActive()) executer('pg_ctl', ['-D', fichier('pg'), '-m', 'fast', '-w', 'stop']);
}

export function preparer() {
  preparerBase();
  artisan(['migrate', '--force']);
  if (!existsSync(fichier('stockage/oauth-private.key')))
    artisan(['passport:keys', '--length=3072']);
  artisan(['espaces:clients']);
  artisan(['espaces:clients'], {
    APP_URL: 'http://ntanova.localhost:' + ports.alias,
    ESPACES_SITE: 'ntanova.localhost',
    ESPACES_ECOLE: 'ecole.ntanova.localhost',
    ESPACES_RELAIS: 'relais.ntanova.localhost',
  });
}
export function optionsChrome() {
  const cle = new X509Certificate(lire('cert.pem')).publicKey.export({
    format: 'der',
    type: 'spki',
  });
  const empreinte = createHash('sha256').update(cle).digest('base64');
  return [
    '--host-resolver-rules=' +
      noms.map((h) => 'MAP ' + h + ':443 127.0.0.1:' + ports.https).join(', ') +
      ', MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1',
    '--ignore-certificate-errors-spki-list=' + empreinte,
    '--no-proxy-server',
    '--no-first-run',
    '--disable-sync',
    '--no-default-browser-check',
    '--disable-background-networking',
    '--disable-default-apps',
  ];
}
