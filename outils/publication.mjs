// La publication ciblée des fiches (ticket 311, essai) : branchée seulement avec `FICHES_GENEREES=oui`, sinon le site est
// construit comme aujourd'hui. Les pages construites restent : c'est la version complète servie tant qu'aucun calcul plus
// récent ne la remplace. L'intégration ajoute la route de calcul (`src/publication/fiche.astro`, jamais visitée) et écrit le
// manifeste que lisent le Worker et son registre (`src/publication/manifeste.ts`).
import { readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { join, relative, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { fichesLiees } from '../src/modele/liens-de-fiches.ts';
import { numerosSansVersion } from '../src/modele/version-publique.ts';

const IMAGES = /^\/(medias|photos|partage)\//;
// Les fiches, leurs liens courts, leurs photos et les pages de renvoi de leurs anciennes adresses.
const PAGE_D_UNE_FICHE = /^\/ecoles\/(?:([a-z0-9-]+)-)?([1-9]\d{5})(\/photos)?\/index\.html$/;
const CONTACT_CONSTRUIT = /^\/contact\/fiche\/([1-9]\d{5})\/index\.html$/;
const CONTRIBUTION_CONSTRUITE = /^\/contribuer\/fiche\/([1-9]\d{5})\.json$/;
const QR_CONSTRUIT = /^\/partage\/qr\/([1-9]\d{5})\.svg$/;
const AFFICHE_CONSTRUITE = /^\/partage\/affiche\/([1-9]\d{5})\/index\.html$/;
const IMAGE_PARTAGE_CONSTRUITE = /^\/partage\/ecoles\/([a-z0-9-]+)-([1-9]\d{5})\.png$/;
const REGISTRE_VERSIONS = Symbol.for('ntanova.publication-versions');

function* fichiers(dossier) {
  for (const e of readdirSync(dossier, { withFileTypes: true })) {
    const chemin = join(dossier, e.name);
    if (e.isDirectory()) yield* fichiers(chemin);
    else yield chemin;
  }
}

/** L'adresse canonique de l'une des cinq ressources numérotées construites, ou `null` pour tout autre fichier (ticket 316). */
export function ressourceConstruite(chemin) {
  const contact = CONTACT_CONSTRUIT.exec(chemin);
  if (contact) return `/contact/fiche/${contact[1]}/`;
  if (CONTRIBUTION_CONSTRUITE.test(chemin)) return chemin;
  if (QR_CONSTRUIT.test(chemin)) return chemin;
  const affiche = AFFICHE_CONSTRUITE.exec(chemin);
  if (affiche) return `/partage/affiche/${affiche[1]}/`;
  if (IMAGE_PARTAGE_CONSTRUITE.test(chemin)) return chemin;
  return null;
}

/** Ce que le manifeste retient d'une page sous `/ecoles/` : sa fiche, son genre et les fiches qu'elle montre. */
export function pageConstruite(chemin, html) {
  const m = PAGE_D_UNE_FICHE.exec(chemin);
  if (!m) return null;
  const [, slug, numero, photos] = m;
  const genre = photos ? 'photos' : slug ? 'fiche' : 'lienCourt';
  return [
    chemin.slice(0, -'index.html'.length),
    {
      numero: Number(numero),
      genre,
      renvoi: html.includes('http-equiv="refresh"'),
      montre: fichesLiees(html),
    },
  ];
}

/** Les en-têtes du bloc `/*` de `_headers` : ceux de toutes les pages, à poser aussi sur une page calculée. */
export function entetesDeToutLeSite(texte) {
  const entetes = {};
  let dansLeBloc = false;
  for (const ligne of texte.split('\n')) {
    if (ligne.startsWith('#') || ligne.trim() === '') continue;
    if (!/^\s/.test(ligne)) {
      dansLeBloc = ligne.trim() === '/*';
      continue;
    }
    const m = dansLeBloc ? /^\s+([A-Za-z0-9-]+):\s*(.+?)\s*$/.exec(ligne) : null;
    if (m) entetes[m[1]] = m[2];
  }
  return entetes;
}

/** Le jour au Congo (AAAA-MM-JJ) : celui que le pied des pages annonce. */
const jourAuCongo = (quand) =>
  new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Brazzaville' }).format(quand);

export default function integrationPublication() {
  // Avant la première lecture de la base : une page calculée après ce moment l'emporte sur les fichiers.
  let debut;
  return {
    name: 'ntanova-publication',
    hooks: {
      'astro:config:setup': ({ injectRoute }) => {
        debut = new Date();
        globalThis[REGISTRE_VERSIONS] = new Map();
        injectRoute({
          pattern: '/ecoles/[fiche]',
          entrypoint: './src/publication/fiche.astro',
          prerender: false,
        });
      },
      // Après la CSP (`outils/csp.mjs`), dont les en-têtes sont repris.
      'astro:build:done': ({ dir, logger }) => {
        const racine = fileURLToPath(dir);
        const chemins = [...fichiers(racine)].map(
          (f) => `/${relative(racine, f).split(sep).join('/')}`,
        );
        const pages = {};
        const ressources = [];
        let teteDeFiche;
        for (const c of chemins) {
          const ressource = ressourceConstruite(c);
          if (ressource) ressources.push(ressource);
          if (!PAGE_D_UNE_FICHE.test(c)) continue;
          const html = readFileSync(join(racine, c), 'utf8');
          const [canonique, page] = pageConstruite(c, html);
          pages[canonique] = page;
          if (!teteDeFiche && page.genre === 'fiche' && !page.renvoi)
            teteDeFiche = html.slice(0, html.indexOf('</head>'));
        }
        ressources.sort();
        const versionsLues = globalThis[REGISTRE_VERSIONS];
        delete globalThis[REGISTRE_VERSIONS];
        const versions =
          versionsLues instanceof Map ? Object.fromEntries(versionsLues.entries()) : {};
        const sansVersion = numerosSansVersion(ressources, versions);
        if (sansVersion.length > 0)
          throw new Error(
            `Publication ciblée : version de construction absente ou invalide pour ${sansVersion.length} école(s) : ${sansVersion.slice(0, 5).join(', ')}.`,
          );
        const entetes = entetesDeToutLeSite(readFileSync(join(racine, '_headers'), 'utf8'));
        if (!entetes['Content-Security-Policy']?.startsWith('default-src'))
          throw new Error('Publication ciblée : en-têtes du site introuvables dans `_headers`.');
        writeFileSync(
          join(racine, '_publication.json'),
          JSON.stringify({
            construitLe: debut.toISOString(),
            jour: jourAuCongo(debut),
            entetes,
            fichiers: chemins.filter((c) => IMAGES.test(c)),
            teteDeFiche,
            pages,
            ressources,
            versions,
          }),
        );
        logger.info(
          `${Object.keys(pages).length} page(s) de fiche et ${ressources.length} ressource(s) numérotée(s) au manifeste.`,
        );
      },
    },
  };
}
