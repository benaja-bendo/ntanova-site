// La publication ciblée des fiches (ticket 311, essai) : branchée seulement avec `FICHES_GENEREES=oui`, sinon le site est
// construit comme aujourd'hui. Les pages construites restent : c'est la version complète servie tant qu'aucun calcul plus
// récent ne la remplace. L'intégration ajoute la route de calcul (`src/publication/fiche.astro`, jamais visitée) et écrit le
// manifeste que lisent le Worker et son registre (`src/publication/manifeste.ts`).
import { readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { join, relative, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import {
  aUnePreuveDeSource,
  cheminsImagesDuHtml,
  cleDImage,
  empreinteDeGalerie,
  galerieLieeDuHtml,
  imageDuFichier,
  partageDuHtml,
} from '../src/modele/image-servie.ts';
import { fichesLiees } from '../src/modele/liens-de-fiches.ts';
import { numerosSansVersion } from '../src/modele/version-publique.ts';

const IMAGES = /^\/(medias|photos|partage)\//;
// Les fiches, leurs liens courts, leurs photos et les pages de renvoi de leurs anciennes adresses.
const PAGE_D_UNE_FICHE =
  /^\/ecoles\/(?!\d{6}\/photos)(?:([a-z0-9-]+)-)?([1-9]\d{5})(\/photos)?\/index\.html$/;
const PAGE_SOUS_ECOLES = /^\/ecoles\/([a-z0-9-]+(?:\/[a-z0-9-]+)*)\/index\.html$/;
const CONTACT_CONSTRUIT = /^\/contact\/fiche\/([1-9]\d{5})\/index\.html$/;
const CONTRIBUTION_CONSTRUITE = /^\/contribuer\/fiche\/([1-9]\d{5})\.json$/;
const QR_CONSTRUIT = /^\/partage\/qr\/([1-9]\d{5})\.svg$/;
const AFFICHE_CONSTRUITE = /^\/partage\/affiche\/([1-9]\d{5})\/index\.html$/;
const IMAGE_PARTAGE_CONSTRUITE = /^\/partage\/ecoles\/([a-z0-9-]+)-([1-9]\d{5})\.png$/;
const REGISTRE_VERSIONS = Symbol.for('ntanova.publication-versions');
const REGISTRE_IDENTITES = Symbol.for('ntanova.publication-identites');
const REGISTRE_IMAGES = Symbol.for('ntanova.publication-images');
const FICHIER_D_IMAGE = /^\/(medias|photos)\//;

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

/** Ce que le manifeste retient d'une page sous `/ecoles/` : sa fiche, son genre, les fiches et les médias qu'elle montre. */
export function pageConstruite(chemin, html) {
  const m = PAGE_D_UNE_FICHE.exec(chemin);
  if (!m) return null;
  const [, slug, numero, photos] = m;
  const genre = photos ? 'photos' : slug ? 'fiche' : 'lienCourt';
  const images = cheminsImagesDuHtml(html);
  const partage = partageDuHtml(html);
  const galerie = genre === 'fiche' ? galerieLieeDuHtml(html) : null;
  return [
    chemin.slice(0, -'index.html'.length),
    {
      numero: Number(numero),
      genre,
      renvoi: html.includes('http-equiv="refresh"'),
      montre: fichesLiees(html),
      ...(images.length > 0 ? { images } : {}),
      ...(partage ? { partage } : {}),
      ...(galerie ? { galerie } : {}),
    },
  ];
}

/**
 * Le chemin d'un lieu construit, ou de l'un de ses anciens liens (`pointe-noire/tie-tie`, ticket 316) ; `null` pour toute autre page,
 * une des `fiches` de cette construction, ses photos ou un renvoi qui y mène. Les adresses sont comparées en entier : leur forme ne
 * dit pas si `/ecoles/bloc-123456/` est une fiche ou une ville.
 */
export function lieuConstruit(chemin, html, fiches) {
  const page = PAGE_SOUS_ECOLES.exec(chemin)?.[1];
  const vers = /http-equiv="refresh" content="0; url=([^"]*)"/.exec(html)?.[1];
  return page && !fiches.has(vers ?? `/ecoles/${page.replace(/\/photos$/, '')}/`) ? page : null;
}

/**
 * Une adresse sans numéro qui renvoie à l'une des `fiches` de cette construction (celle d'avant le 08/11, `tie-tie/<nom>`, ticket
 * 316) : son chemin, écrit comme un lieu, et le numéro de la fiche ; `null` pour toute autre page.
 */
export function ancienneAdresseConstruite(chemin, html, fiches) {
  const page = PAGE_SOUS_ECOLES.exec(chemin)?.[1];
  if (!page || PAGE_D_UNE_FICHE.test(chemin)) return null;
  const vers = /http-equiv="refresh" content="0; url=([^"]*)"/.exec(html)?.[1];
  const numero = vers && fiches.has(vers) ? /-([1-9]\d{5})\/$/.exec(vers)?.[1] : undefined;
  return numero ? [page, Number(numero)] : null;
}

/**
 * Ce que le manifeste retient des images et des pages de photos construites (ticket 316) : pour chaque image, la version et le
 * rattachement confirmés par le contrôle final et les écoles qui la montrent ; pour chaque page de photos, l'empreinte de ce
 * qu'elle montre. Un fichier qu'on ne saurait pas juger à la visite arrête la construction.
 *
 * @param {string[]} chemins
 * @param {number[]} numerosDesGaleries
 * @param {{ versions: Map<string, { attendu: string, version: string }>, ecoles: Map<string, number[]>, galeries: Map<string, import('../src/modele/image-servie.ts').GalerieMontree>, sources?: Map<string, { plein?: string, mini?: string }> } | undefined} releve
 * @returns {Promise<{ images: Record<string, import('../src/publication/manifeste.ts').ImageConstruite>, galeries: Record<string, string> }>}
 */
export async function imagesConstruites(chemins, numerosDesGaleries, releve) {
  const images = {};
  const galeries = {};
  const sansPreuve = [];
  for (const c of chemins.filter((c) => FICHIER_D_IMAGE.test(c))) {
    const image = imageDuFichier(c);
    const lue = releve?.versions.get(c.slice(1));
    const numeros = lue && releve?.ecoles.get(lue.attendu);
    if (!image || !lue?.version || !numeros?.length) sansPreuve.push(c);
    else {
      const cle = cleDImage(image);
      const source = releve?.sources?.get(cle);
      images[cle] = {
        attendu: lue.attendu,
        version: lue.version,
        numeros,
        ...(aUnePreuveDeSource(source) ? { source } : {}),
      };
    }
  }
  for (const n of numerosDesGaleries) {
    const g = releve?.galeries.get(String(n));
    if (g) galeries[n] = await empreinteDeGalerie(g);
    else sansPreuve.push(`galerie ${n}`);
  }
  if (sansPreuve.length > 0)
    throw new Error(
      `Publication ciblée : ${sansPreuve.length} image(s) ou galerie(s) sans version de construction : ${sansPreuve.slice(0, 5).join(', ')}.`,
    );
  return { images, galeries };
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

const teteDe = (html) => html.slice(0, html.indexOf('</head>'));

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
        globalThis[REGISTRE_IDENTITES] = new Map();
        globalThis[REGISTRE_IMAGES] = {
          versions: new Map(),
          ecoles: new Map(),
          galeries: new Map(),
          sources: new Map(),
          sourcesInvalides: new Set(),
          etendues: {},
        };
        injectRoute({
          pattern: '/ecoles/[fiche]',
          entrypoint: './src/publication/fiche.astro',
          prerender: false,
        });
        // La page « Les écoles », recalculée à chaque visite par le Worker (ticket 316) ; `/ecoles/` reste construite.
        injectRoute({
          pattern: '/_publication/liste',
          entrypoint: './src/publication/liste.astro',
          prerender: false,
        });
        // De même pour un lieu et ses anciens liens.
        injectRoute({
          pattern: '/_publication/lieu',
          entrypoint: './src/publication/lieu.astro',
          prerender: false,
        });
        // De même pour la galerie d'une école lorsqu'une photo change depuis la construction (ticket 316).
        injectRoute({
          pattern: '/_publication/photos',
          entrypoint: './src/publication/photos.astro',
          prerender: false,
        });
        // De même pour l'accueil et « Toutes les villes » ; `/` et `/villes/` restent construites.
        for (const page of ['accueil', 'villes'])
          injectRoute({
            pattern: `/_publication/${page}`,
            entrypoint: `./src/publication/${page}.astro`,
            prerender: false,
          });
      },
      // Après la CSP (`outils/csp.mjs`), dont les en-têtes sont repris, et après le contrôle final des images, dont les versions
      // sont reprises (`outils/controle-variantes.mjs`).
      'astro:build:done': async ({ dir, logger }) => {
        const racine = fileURLToPath(dir);
        const chemins = [...fichiers(racine)].map(
          (f) => `/${relative(racine, f).split(sep).join('/')}`,
        );
        const releve = globalThis[REGISTRE_IMAGES];
        delete globalThis[REGISTRE_IMAGES];
        const fiches = new Set(
          [...(releve?.galeries ?? [])].map(([numero, { slug }]) => `/ecoles/${slug}-${numero}/`),
        );
        const pages = {};
        const lieux = [];
        const anciennes = {};
        const ressources = [];
        const affichesLogo = {};
        let teteDeFiche;
        for (const c of chemins) {
          const ressource = ressourceConstruite(c);
          if (ressource) {
            ressources.push(ressource);
            const affiche = AFFICHE_CONSTRUITE.exec(c);
            if (affiche) {
              const htmlAffiche = readFileSync(join(racine, c), 'utf8');
              const logo = cheminsImagesDuHtml(htmlAffiche).find((p) => p.endsWith('-logo.webp'));
              const image = logo ? imageDuFichier(logo) : null;
              affichesLogo[affiche[1]] = image ? cleDImage(image) : null;
            }
          }
          if (!PAGE_SOUS_ECOLES.test(c)) continue;
          const html = readFileSync(join(racine, c), 'utf8');
          // Les fiches, les lieux et les renvois sortent d'une même route, avec les mêmes styles.
          teteDeFiche ??= teteDe(html);
          const lieu = lieuConstruit(c, html, fiches);
          if (lieu) lieux.push(lieu);
          const page = lieu ? null : pageConstruite(c, html);
          if (page) pages[page[0]] = page[1];
          const ancienne = lieu || page ? null : ancienneAdresseConstruite(c, html, fiches);
          // Les écoles qui la revendiquaient, chacune par son numéro, et non celle où mène le renvoi : un doublon fusionné reste
          // lui-même, une adresse disputée le reste (ticket 316). Aucune : elle ne mènera nulle part.
          if (ancienne) anciennes[ancienne[0]] = releve?.titulaires?.get(ancienne[0]) ?? [];
        }
        ressources.sort();
        const versionsLues = globalThis[REGISTRE_VERSIONS];
        delete globalThis[REGISTRE_VERSIONS];
        const versions =
          versionsLues instanceof Map ? Object.fromEntries(versionsLues.entries()) : {};
        // L'identité que Contact, Contribution et le QR ont écrite (ticket 316) : sans elle, seule la date juge ces ressources.
        const identitesLues = globalThis[REGISTRE_IDENTITES];
        delete globalThis[REGISTRE_IDENTITES];
        const identites =
          identitesLues instanceof Map ? Object.fromEntries(identitesLues.entries()) : {};
        const sansVersion = numerosSansVersion(ressources, versions);
        if (sansVersion.length > 0)
          throw new Error(
            `Publication ciblée : version de construction absente ou invalide pour ${sansVersion.length} école(s) : ${sansVersion.slice(0, 5).join(', ')}.`,
          );
        const { images, galeries } = await imagesConstruites(
          chemins,
          Object.values(pages)
            .filter((p) => p.genre === 'photos' && !p.renvoi)
            .map((p) => p.numero),
          releve,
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
            teteDeListe: teteDe(readFileSync(join(racine, 'ecoles/index.html'), 'utf8')),
            tetes: {
              accueil: teteDe(readFileSync(join(racine, 'index.html'), 'utf8')),
              villes: teteDe(readFileSync(join(racine, 'villes/index.html'), 'utf8')),
            },
            lieux: lieux.sort(),
            anciennes,
            etendues: releve?.etendues ?? {},
            pages,
            ressources,
            versions,
            ...(Object.keys(identites).length > 0 ? { identites } : {}),
            images,
            galeries,
            ...(Object.keys(affichesLogo).length > 0 ? { affichesLogo } : {}),
          }),
        );
        logger.info(
          `${Object.keys(pages).length} page(s) de fiche, ${lieux.length} lieu(x) ou ancien(s) lien(s), ${Object.keys(anciennes).length} adresse(s) d'avant d'une école (${Object.values(anciennes).filter((t) => t.length !== 1).length} disputée(s) ou sans titulaire), ${ressources.length} ressource(s) numérotée(s) et ${Object.keys(images).length} image(s) au manifeste.`,
        );
      },
    },
  };
}
