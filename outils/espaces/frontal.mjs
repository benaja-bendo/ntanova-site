import http from 'node:http';
import { constants as zlibConstants, createBrotliCompress, createGzip } from 'node:zlib';
import { createReadStream } from 'node:fs';
import { ouvrirCourrier } from './courrier.mjs';
import https from 'node:https';
import { randomBytes } from 'node:crypto';
import { spawn } from 'node:child_process';
import { join, extname } from 'node:path';
import { readFileSync, existsSync, unlinkSync, writeFileSync } from 'node:fs';
import {
  outils,
  instance,
  version,
  laravel,
  relaisPublic,
  noms,
  lire,
  fichier,
  ports,
  environnement,
} from './environnement.mjs';

const cle = randomBytes(32).toString('base64url');
const php = spawn(
  'php',
  // Une photo de 12 Mo passe, comme le formulaire l'annonce.
  [
    '-d',
    'display_errors=0',
    '-d',
    'upload_max_filesize=12M',
    '-d',
    'post_max_size=16M',
    '-S',
    '127.0.0.1:' + ports.php,
    join(outils, 'routeur.php'),
  ],
  {
    cwd: laravel,
    // Plusieurs requêtes à la fois : le contrôle d'une page ne fait attendre personne.
    env: { ...environnement(), NTANOVA_FRONTAL: cle, PHP_CLI_SERVER_WORKERS: '4' },
    stdio: ['ignore', 'ignore', 'inherit'],
    // Un groupe à lui : l'arrêt emporte aussi ses ouvriers.
    detached: true,
  },
);
const types = {
  '.js': 'text/javascript',
  '.mjs': 'text/javascript',
  '.css': 'text/css',
  '.webp': 'image/webp',
  '.pbf': 'application/x-protobuf',
  '.woff2': 'font/woff2',
  '.svg': 'image/svg+xml',
  '.ico': 'image/x-icon',
  '.html': 'text/html; charset=UTF-8',
  '.png': 'image/png',
  '.webmanifest': 'application/manifest+json',
};
const securite = {
  'content-security-policy':
    "default-src 'self'; base-uri 'none'; frame-ancestors 'none'; object-src 'none'; form-action 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'",
  'referrer-policy': 'no-referrer',
  'x-content-type-options': 'nosniff',
  'x-robots-tag': 'noindex, nofollow',
  'x-ntanova-version': version ?? 'atelier',
  // Le profil interactif ne doit jamais relever la position réelle du Mac.
  ...(instance === 'demonstration' ? { 'permissions-policy': 'geolocation=()' } : {}),
  'cache-control': 'private, no-store',
};
const compressible =
  /^(?:text\/(?:html|css|javascript|plain)|application\/(?:json|geo\+json|x-protobuf|javascript)|image\/svg\+xml)\b/i;
const autoriserBrotli = process.env.NTANOVA_SANS_BROTLI !== '1';
function encodage(req, type) {
  if (req.method !== 'GET' || !type || !compressible.test(type)) return null;
  const accept = req.headers['accept-encoding'] ?? '';
  if (autoriserBrotli && /\bbr\b/i.test(accept)) return 'br';
  if (/\bgzip\b/i.test(accept)) return 'gzip';
  return null;
}
function compresseur(mode) {
  return mode === 'br'
    ? createBrotliCompress({ params: { [zlibConstants.BROTLI_PARAM_QUALITY]: 5 } })
    : createGzip({ level: 6 });
}
function ajouterVary(existant) {
  if (!existant) return 'Accept-Encoding';
  return /\baccept-encoding\b/i.test(String(existant)) ? existant : `${existant}, Accept-Encoding`;
}

function repondre(alias) {
  const entrees = alias ? noms.map((h) => h.replace('.test', '.localhost:') + ports.alias) : noms;
  return (req, res) => {
    const erreur = (code) => {
      if (!res.headersSent) res.writeHead(code, securite);
      res.end();
    };
    const hote = req.headers.host;
    if (!entrees.includes(hote) || (!alias && req.socket.servername !== hote)) return erreur(421);
    if (!/^\/(?![\\/])/.test(req.url)) return erreur(400);
    const chemin = req.url.split('?')[0];
    if (
      hote !== entrees[2] &&
      /^\/(?:guide-relais\/captures\/[\w-]+\.webp|dessins\/[\w-]+\.svg|polices\/carte\/NotoSans-Regular\/[0-9-]+\.pbf|polices\/[\w-]+\.woff2|(?:favicon-48|apple-touch-icon)\.png|(?:icone|favicon)\.svg)$/.test(
        chemin,
      )
    ) {
      const fichierPublic = join(laravel, 'public', chemin);
      if (!['GET', 'HEAD'].includes(req.method) || !existsSync(fichierPublic)) return erreur(404);
      const type = types[extname(chemin)];
      const mode = encodage(req, type);
      res.writeHead(200, {
        ...securite,
        'content-type': type,
        vary: 'Accept-Encoding',
        ...(mode ? { 'content-encoding': mode } : {}),
        'cache-control': 'public, max-age=3600',
      });
      if (mode) return createReadStream(fichierPublic).pipe(compresseur(mode)).pipe(res);
      return res.end(readFileSync(fichierPublic));
    }
    if (
      /^\/(?:assets\/[\w.-]+\.(?:css|js|woff2)|polices\/[\w-]+\.woff2|icones\/icone-(?:192|512)\.png|index\.html|sw\.js|registerSW\.js|manifest\.webmanifest|apple-touch-icon\.png|favicon\.svg|workbox-[\w-]+\.js)$/.test(
        chemin,
      )
    ) {
      if (hote !== entrees[2] || !['GET', 'HEAD'].includes(req.method)) return erreur(404);
      const ressource = join(relaisPublic, chemin);
      if (!existsSync(ressource)) return erreur(404);
      res.writeHead(200, {
        ...securite,
        'content-type': types[extname(chemin)],
        'cache-control': chemin.startsWith('/assets/')
          ? 'public, max-age=31536000, immutable'
          : 'no-cache',
      });
      // Seule la coque publique de secours autorise la reprise locale si la connexion est indisponible.
      if (chemin === '/index.html')
        return res.end(
          readFileSync(ressource, 'utf8').replace(
            '<head>',
            '<head><meta name="hors-ligne" content="1">',
          ),
        );
      return res.end(readFileSync(ressource));
    }
    if (chemin.startsWith('/build/') || chemin === '/favicon.ico') {
      if (
        !['GET', 'HEAD'].includes(req.method) ||
        !/^\/(?:build\/assets\/[\w.-]+|favicon\.ico)$/.test(chemin)
      )
        return erreur(404);
      const type = types[extname(chemin)],
        fichierPublic = join(laravel, 'public', chemin);
      if (!type || !existsSync(fichierPublic)) return erreur(404);
      const mode = encodage(req, type);
      res.writeHead(200, {
        ...securite,
        'content-type': type,
        vary: 'Accept-Encoding',
        ...(mode ? { 'content-encoding': mode } : {}),
        'cache-control': 'public, max-age=3600',
      });
      if (mode) return createReadStream(fichierPublic).pipe(compresseur(mode)).pipe(res);
      return res.end(readFileSync(fichierPublic));
    }
    const entetes = Object.fromEntries(
      Object.entries(req.headers).filter(
        ([cle]) =>
          !/^(:|forwarded|x-forwarded|x-ntanova-|connection|proxy-|upgrade|keep-alive)/i.test(cle),
      ),
    );
    entetes['x-ntanova-frontal'] = cle;
    entetes['x-ntanova-alias'] = alias ? '1' : '0';
    const dest = http.request(
      {
        host: '127.0.0.1',
        port: ports.php,
        method: req.method,
        path: req.url,
        headers: entetes,
        timeout: 30_000,
      },
      (retour) => {
        const h = { ...retour.headers, ...securite };
        const destinations = entrees.map((nom) => (alias ? 'http://' : 'https://') + nom).join(' ');
        // La règle de Laravel, celle du site en ligne, sert telle quelle : seules les adresses locales des formulaires s'ajoutent.
        h['content-security-policy'] = (
          retour.headers['content-security-policy'] ?? h['content-security-policy']
        ).replace("form-action 'self'", 'form-action ' + destinations);
        h['referrer-policy'] = retour.headers['referrer-policy'] ?? 'same-origin';
        if (h.location) {
          try {
            const url = new URL(h.location, (alias ? 'http://' : 'https://') + hote);
            if (
              !entrees.includes(url.host) ||
              url.protocol !== (alias ? 'http:' : 'https:') ||
              url.username ||
              url.password
            )
              return erreur(502);
          } catch {
            return erreur(502);
          }
        }
        const mode =
          retour.statusCode === 200 && !h['content-encoding'] && !h['content-range']
            ? encodage(req, h['content-type'])
            : null;
        if (mode) {
          delete h['content-length'];
          h['content-encoding'] = mode;
          h.vary = ajouterVary(h.vary);
        }
        res.writeHead(retour.statusCode, h);
        if (mode) return retour.pipe(compresseur(mode)).pipe(res);
        retour.pipe(res);
      },
    );
    dest.on('timeout', () => dest.destroy());
    dest.on('error', () => erreur(502));
    req.pipe(dest);
  };
}
const serveurs = [
  https.createServer({ key: lire('tls.key'), cert: lire('cert.pem') }, repondre(false)),
  http.createServer(repondre(true)),
];
// Une seule horloge, sur le frontal qui détient le port HTTPS. La file Laravel est synchrone.
let horloge;
let planificateur = null;
let arret = false;
// À côté du serveur, jamais à sa place : le contrôle des publications relit les pages servies ici même.
function planifier() {
  if (planificateur) return;
  const site = 'ntanova.localhost';
  planificateur = spawn('php', ['artisan', 'schedule:run', '--quiet', '--no-interaction'], {
    cwd: laravel,
    env: {
      ...environnement(),
      // L'adresse sans certificat, celle que PHP peut relire.
      APP_URL: 'http://' + site + ':' + ports.alias,
      ESPACES_SITE: site,
      ESPACES_ECOLE: 'ecole.' + site,
      ESPACES_RELAIS: 'relais.' + site,
    },
    stdio: ['ignore', 'ignore', 'inherit'],
    detached: true,
  });
  const fini = (code) => {
    planificateur = null;
    if (code !== 0 && !arret)
      console.error('Échec des tâches planifiées locales : nouvel essai à la minute suivante.');
  };
  planificateur.once('error', () => fini(1));
  planificateur.once('exit', fini);
}
function arreterGroupe(processus) {
  if (!processus?.pid) return;
  try {
    process.kill(-processus.pid, 'SIGTERM');
  } catch {
    // Déjà terminé.
  }
}
function relever() {
  if (arret) return;
  const minute = String(Math.floor(Date.now() / 60000));
  if (!existsSync(fichier('derniere-minute')) || lire('derniere-minute') !== minute) {
    writeFileSync(fichier('derniere-minute'), minute);
    planifier();
  }
  horloge = setTimeout(relever, 60100 - (Date.now() % 60000));
}
serveurs[0].once('listening', relever);
function terminer(code) {
  if (arret) return;
  arret = true;
  clearTimeout(horloge);
  for (const serveur of serveurs) {
    serveur.close();
    serveur.closeAllConnections();
  }
  smtp.close();
  arreterGroupe(planificateur);
  arreterGroupe(php);
  if (existsSync(fichier('frontal.pid')) && lire('frontal.pid') === String(process.pid))
    unlinkSync(fichier('frontal.pid'));
  process.exitCode = code;
}
const smtp = ouvrirCourrier((e) => {
  console.error(e.message);
  terminer(1);
});
php.on('exit', () => {
  if (!arret) terminer(1);
});
process.on('SIGTERM', () => terminer(0));
process.on('SIGINT', () => terminer(0));
for (const [i, s] of serveurs.entries()) {
  s.on('error', (e) => {
    console.error(e.message);
    terminer(1);
  });
  s.listen([ports.https, ports.alias][i], '127.0.0.1');
}
writeFileSync(fichier('frontal.pid'), String(process.pid));
