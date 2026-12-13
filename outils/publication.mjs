// La publication ciblée des fiches (ticket 311, essai) : branchée seulement avec `FICHES_GENEREES=oui`, sinon le site est
// construit comme aujourd'hui. Les pages construites restent : c'est la version complète servie tant qu'aucun calcul plus
// récent ne la remplace. L'intégration ajoute la route de calcul (`src/publication/fiche.astro`, jamais visitée) et écrit le
// manifeste que lisent le Worker et son registre (`src/publication/manifeste.ts`).
import { readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { join, relative, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { fichesLiees } from '../src/modele/liens-de-fiches.ts';

const IMAGES = /^\/(medias|photos|partage)\//;
// Les fiches, leurs liens courts, leurs photos et les pages de renvoi de leurs anciennes adresses.
const PAGE_D_UNE_FICHE = /^\/ecoles\/(?:([a-z0-9-]+)-)?([1-9]\d{5})(\/photos)?\/index\.html$/;

function* fichiers(dossier) {
  for (const e of readdirSync(dossier, { withFileTypes: true })) {
    const chemin = join(dossier, e.name);
    if (e.isDirectory()) yield* fichiers(chemin);
    else yield chemin;
  }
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
        let teteDeFiche;
        for (const c of chemins) {
          if (!PAGE_D_UNE_FICHE.test(c)) continue;
          const html = readFileSync(join(racine, c), 'utf8');
          const [canonique, page] = pageConstruite(c, html);
          pages[canonique] = page;
          if (!teteDeFiche && page.genre === 'fiche' && !page.renvoi)
            teteDeFiche = html.slice(0, html.indexOf('</head>'));
        }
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
          }),
        );
        logger.info(`${Object.keys(pages).length} page(s) de fiche au manifeste.`);
      },
    },
  };
}
