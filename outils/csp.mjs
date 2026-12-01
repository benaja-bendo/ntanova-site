// La politique de sécurité du contenu (CSP) du site (lot 0, volet 3, ticket 248), posée dans les en-têtes statiques de
// Cloudflare (`_headers`) à la fin de chaque construction : le navigateur refuse tout script, connexion, image ou cadre qui
// n'est pas listé ici. Elle est BLOQUANTE (`Content-Security-Policy`, pas `-Report-Only`).
//
// Chaque origine a sa raison :
//   script-src  le site lui-même ; les scripts en ligne d'Astro, un par un, par leur empreinte (calculée ici sur les pages
//               construites, jamais 'unsafe-inline') ; le script de connexion Google (Google Identity Services).
//   style-src   'unsafe-inline' : Astro intègre le CSS des petites pages, React/Radix, MapLibre et Google posent des
//               styles. Un style ne s'exécute pas ; c'est l'exception assumée de cette politique.
//   img-src     data: (code QR de la double vérification, icônes en ligne), blob: (photos prises par le relais avant
//               l'envoi), la base (liens signés des photos pour l'administration et le relais), les tuiles
//               d'OpenStreetMap (carte de position).
//   connect-src la base (API, Auth, Storage) ; les tuiles vectorielles (`tuiles.ntanova.com`) ; Google Identity Services.
//   frame-src   le cadre du bouton Google.
//   worker-src  le service worker du relais ('self') et le worker de MapLibre (blob:).
//   form-action le site, et WhatsApp (le code de la fiche de liaison part sans JavaScript dans un message).
// Le reste est fermé : aucun objet, aucun cadre autour du site, `<base>` vers le site seulement.
import { createHash } from 'node:crypto';
import { readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

export const MARQUE_CSP = '  Content-Security-Policy: (posée à la construction, outils/csp.mjs)';

const GOOGLE = 'https://accounts.google.com';
const TUILES_VECTORIELLES = 'https://tuiles.ntanova.com';
const TUILES_OSM = 'https://tile.openstreetmap.org';

/** L'origine de la base, ou rien (construction sur le faux catalogue). */
export function origineDeLaBase(adresse) {
  if (!adresse) return null;
  const u = new URL(adresse);
  if (u.protocol !== 'https:' && u.hostname !== '127.0.0.1' && u.hostname !== 'localhost') {
    throw new Error(`CSP : une base distante doit être en https (${u.origin}).`);
  }
  return u.origin;
}

/**
 * @param {{ base: string | null, empreintes: string[] }} p
 * @returns {string}
 */
export function politiqueCsp({ base, empreintes }) {
  const baseSi = base ? [base] : [];
  const directives = [
    ['default-src', "'self'"],
    ['script-src', "'self'", ...empreintes.map((e) => `'sha256-${e}'`), `${GOOGLE}/gsi/client`],
    ['style-src', "'self'", "'unsafe-inline'", `${GOOGLE}/gsi/style`],
    ['img-src', "'self'", 'data:', 'blob:', ...baseSi, TUILES_OSM],
    ['font-src', "'self'"],
    ['connect-src', "'self'", ...baseSi, TUILES_VECTORIELLES, `${GOOGLE}/gsi/`],
    ['frame-src', `${GOOGLE}/gsi/`],
    ['worker-src', "'self'", 'blob:'],
    ['manifest-src', "'self'"],
    ['media-src', "'self'", 'blob:'],
    ['object-src', "'none'"],
    ['base-uri', "'self'"],
    // La fiche de liaison (« Pour les écoles ») s'envoie sans JavaScript vers WhatsApp, par un formulaire.
    ['form-action', "'self'", 'https://wa.me'],
    ['frame-ancestors', "'none'"],
  ];
  // Une base locale (recette) en http : pas de mise à niveau forcée, elle casserait ses appels.
  if (!base || base.startsWith('https:')) directives.push(['upgrade-insecure-requests']);
  return directives.map((d) => d.join(' ')).join('; ');
}

function* pages(dossier) {
  for (const e of readdirSync(dossier, { withFileTypes: true })) {
    const chemin = join(dossier, e.name);
    if (e.isDirectory()) yield* pages(chemin);
    else if (e.name.endsWith('.html')) yield chemin;
  }
}

/** Les empreintes (sha256, base64) de chaque script exécutable écrit dans une page, triées, sans doublon. */
export function empreintesDesScripts(dossier) {
  const vues = new Set();
  for (const page of pages(dossier)) {
    const html = readFileSync(page, 'utf8');
    for (const m of html.matchAll(/<script(\s[^>]*)?>([\s\S]*?)<\/script>/g)) {
      const attributs = m[1] ?? '';
      if (/\ssrc\s*=/.test(attributs)) continue;
      const type = /\stype\s*=\s*"([^"]*)"/.exec(attributs)?.[1]?.toLowerCase() ?? '';
      // Seuls les scripts exécutables : les données (JSON-LD…) ne s'exécutent pas et n'ont pas à être permises.
      if (type && !['module', 'text/javascript', 'application/javascript'].includes(type)) continue;
      vues.add(
        createHash('sha256')
          .update(m[2] ?? '', 'utf8')
          .digest('base64'),
      );
    }
  }
  return [...vues].sort();
}

/** Pose la politique dans `<dossier>/_headers`, à la place de la marque laissée dans `public/_headers`. */
export function poserCsp(dossier, adresseDeLaBase) {
  const fichier = join(dossier, '_headers');
  const texte = readFileSync(fichier, 'utf8');
  if (!texte.includes(MARQUE_CSP))
    throw new Error('CSP : la marque de `public/_headers` est introuvable.');
  const politique = politiqueCsp({
    base: origineDeLaBase(adresseDeLaBase),
    empreintes: empreintesDesScripts(dossier),
  });
  writeFileSync(fichier, texte.replace(MARQUE_CSP, `  Content-Security-Policy: ${politique}`));
  return politique;
}

/**
 * L'adresse de la base TELLE QUE LA CONSTRUCTION L'A RÉSOLUE. Astro (`astro:env`) et Vite chargent les variables
 * publiques par `loadEnv(mode, envDir)` : l'environnement, puis `.env.[mode].local`, `.env.[mode]`, `.env.local`, `.env`,
 * selon le mode réel (`astro build --mode recette`, par exemple). Plutôt que de refaire ce chargement à côté (et de le
 * rater pour un mode personnalisé), on lit la configuration résolue par Vite, `config.env`, celle que le site embarque.
 * La valeur retenue est celle de la dernière configuration résolue (Astro en résout une par construction, toutes égales).
 */
export function pluginAdresseResolue(recevoir) {
  return {
    name: 'ntanova-csp-adresse',
    configResolved(config) {
      recevoir({ mode: config.mode, adresse: config.env?.PUBLIC_SUPABASE_URL || null });
    },
  };
}

/** L'intégration Astro : la politique est posée après chaque construction, ou la construction échoue. */
export default function integrationCsp() {
  let resolu = null;
  return {
    name: 'ntanova-csp',
    hooks: {
      'astro:config:setup': ({ updateConfig }) => {
        updateConfig({ vite: { plugins: [pluginAdresseResolue((r) => (resolu = r))] } });
      },
      'astro:build:done': ({ dir, logger }) => {
        if (!resolu) throw new Error('CSP : la configuration résolue par Vite est introuvable.');
        const politique = poserCsp(fileURLToPath(dir), resolu.adresse);
        logger.info(
          `CSP posée (mode ${resolu.mode}, base ${origineDeLaBase(resolu.adresse) ?? 'aucune'}, ${politique.length} caractères, ${(politique.match(/'sha256-/g) ?? []).length} scripts en ligne).`,
        );
      },
    },
  };
}
