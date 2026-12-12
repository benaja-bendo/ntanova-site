// Le rendu à la demande des fiches (ticket 311, essai) : branché seulement avec `FICHES_A_LA_DEMANDE=oui`, sinon le site
// est construit comme aujourd'hui. Il ajoute la route des fiches, retire leurs pages statiques (une fiche retirée ne doit
// rester servie nulle part) et écrit le manifeste que lit le Worker (`src/a-la-demande/construit.ts`).
import { readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { join, relative, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const IMAGES = /^\/(medias|photos|partage)\//;
// `/ecoles/<slug>-<numero>/` : les fiches, et les pages de renvoi de leurs anciennes adresses.
const PAGE_DE_FICHE = /^\/ecoles\/[a-z0-9-]+-[1-9]\d{5}\/index\.html$/;

function* fichiers(dossier) {
  for (const e of readdirSync(dossier, { withFileTypes: true })) {
    const chemin = join(dossier, e.name);
    if (e.isDirectory()) yield* fichiers(chemin);
    else yield chemin;
  }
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

export default function integrationALaDemande() {
  return {
    name: 'ntanova-a-la-demande',
    hooks: {
      'astro:config:setup': ({ injectRoute }) => {
        injectRoute({
          pattern: '/ecoles/[fiche]',
          entrypoint: './src/a-la-demande/fiche.astro',
          prerender: false,
        });
      },
      // Après la CSP (`outils/csp.mjs`) : les empreintes des scripts ont été calculées sur les fiches avant leur retrait.
      'astro:build:done': ({ dir, logger }) => {
        const racine = fileURLToPath(dir);
        const chemins = [...fichiers(racine)].map(
          (f) => `/${relative(racine, f).split(sep).join('/')}`,
        );
        const retirees = chemins.filter((c) => PAGE_DE_FICHE.test(c));
        // La tête d'une fiche construite, gardée avant le retrait : ses styles servent aussi aux fiches calculées.
        let teteDeFiche;
        for (const c of retirees) {
          const html = readFileSync(join(racine, c), 'utf8');
          if (!teteDeFiche && !html.includes('http-equiv="refresh"'))
            teteDeFiche = html.slice(0, html.indexOf('</head>'));
          rmSync(join(racine, c));
        }
        const entetes = entetesDeToutLeSite(readFileSync(join(racine, '_headers'), 'utf8'));
        if (!entetes['Content-Security-Policy']?.startsWith('default-src'))
          throw new Error('Rendu à la demande : en-têtes du site introuvables dans `_headers`.');
        const maintenant = new Date();
        writeFileSync(
          join(racine, '_a-la-demande.json'),
          JSON.stringify({
            construitLe: maintenant.toISOString(),
            jour: jourAuCongo(maintenant),
            entetes,
            fichiers: chemins.filter((c) => IMAGES.test(c)),
            teteDeFiche,
          }),
        );
        logger.info(
          `${retirees.length} page(s) de fiche retirée(s) : elles sont calculées à la visite.`,
        );
      },
    },
  };
}
