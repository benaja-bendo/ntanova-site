/**
 * Le calcul d'une fiche au moment de sa publication (ticket 311, essai) : la route `fiche.astro`, puis la vérification de la
 * révision et des horaires visibles contre la base. Rien n'est écrit ici : le registre décide. Et celui de la page « Les
 * écoles », des lieux, de l'accueil et de « Toutes les villes » à chaque visite (ticket 316) : `liste.astro`, `lieu.astro`,
 * `accueil.astro` et `villes.astro`.
 */
import { handle } from '@astrojs/cloudflare/handler';
import { PUBLIC_SUPABASE_PUBLISHABLE_KEY, PUBLIC_SUPABASE_URL } from 'astro:env/client';
import { obtenirLecturesDeFiche, type Base } from '../infra/index';
import { ecartAvecLaBase, type PageDeCompteurs } from '../modele/publication';
import { ORIGINE_INTERNE, perimetreDe, type EnvPublication, type EtatObjet } from './environnement';
import { brancher, lireManifeste } from './manifeste';
import { avecLesStylesDe } from './styles';

/** Les fiches retirées, que la page calculée ne doit jamais montrer. */
export const ENTETE_SANS = 'x-ntanova-sans';
/** Posé par la route : la réponse vient bien d'un calcul, pas d'un fichier construit. */
export const ENTETE_CALCUL = 'x-ntanova-calcul';
/** Le lieu demandé à la route `lieu.astro` (`pointe-noire/tie-tie`). */
export const ENTETE_LIEU = 'x-ntanova-lieu';
/** Jeton interne de la galerie déjà filtrée à rendre par `photos.astro` (ticket 316). */
export const ENTETE_GALERIE = 'x-ntanova-galerie';
/** Le périmètre réglé (`aucun`, `fiches` ou `tout`), dit à la route : hors de `tout`, une fiche ne cite que les lieux construits. */
export const ENTETE_PERIMETRE = 'x-ntanova-perimetre';
/** Jeton interne des contrôles stockage déjà effectués pendant cette visite, réutilisés par `fiche.astro` (ticket 316). */
export const ENTETE_CONTROLES = 'x-ntanova-controles';
/** Les routes de calcul (`outils/publication.mjs`) : sous `/_publication/`, aucune visite ne les atteint. */
const ROUTE_LISTE = '/_publication/liste';
const ROUTE_LIEU = '/_publication/lieu';
const ROUTE_PHOTOS = '/_publication/photos';
const ROUTE_DE: Readonly<Record<PageDeCompteurs, string>> = {
  accueil: '/_publication/accueil',
  villes: '/_publication/villes',
};

export interface GaleriePourRendu {
  numero: number;
  slug: string;
  nom: string;
  photos: readonly {
    id: string;
    legende: string | null;
    sujet: string;
    prisLe: string | null;
  }[];
}

const galeriesEnCours = new Map<string, GaleriePourRendu>();
const controlesEnCours = new Map<string, Map<string, boolean>>();

/** Consomme la galerie déposée pour ce rendu interne, une seule fois. */
export function prendreGalerie(jeton: string): GaleriePourRendu | null {
  const g = galeriesEnCours.get(jeton) ?? null;
  if (g) galeriesEnCours.delete(jeton);
  return g;
}

/** Consomme les résultats de contrôles stockage de la visite courante, une seule fois. */
export function prendreControles(jeton: string): Map<string, boolean> | undefined {
  const c = controlesEnCours.get(jeton);
  if (c) controlesEnCours.delete(jeton);
  return c;
}

/** Par lecture : le calcul entier est borné par le registre. */
const DELAI_DE_LA_BASE_MS = 10_000;

export const base = (): Base | null =>
  PUBLIC_SUPABASE_URL && PUBLIC_SUPABASE_PUBLISHABLE_KEY
    ? { url: PUBLIC_SUPABASE_URL, cle: PUBLIC_SUPABASE_PUBLISHABLE_KEY }
    : null;

export interface FicheCalculee {
  chemin: string;
  html: string;
  revision: string | null;
}

/** Une route de calcul, appelée comme une page. */
async function appeler(
  env: EnvPublication,
  contexte: { waitUntil(promesse: Promise<unknown>): void },
  chemin: string,
  entetes: Record<string, string> = {},
): Promise<Response> {
  return (await handle(
    new Request(new URL(chemin, ORIGINE_INTERNE), {
      headers: { [ENTETE_PERIMETRE]: perimetreDe(env), ...entetes },
    }) as unknown as Parameters<typeof handle>[0],
    env as unknown as Parameters<typeof handle>[1],
    {
      waitUntil: (p: Promise<unknown>) => contexte.waitUntil(p),
      passThroughOnException: () => {},
    } as unknown as Parameters<typeof handle>[2],
  )) as unknown as Response;
}

const estUnCalcul = (r: Response) => r.headers.get(ENTETE_CALCUL) === 'oui';

/** La page d'une route de calcul, avec les styles de sa page construite. Toute difficulté est une erreur. */
async function pageDe(reponse: Response, tete: string | undefined): Promise<string> {
  if (reponse.status !== 200 || !estUnCalcul(reponse)) throw new Error(`rendu : ${reponse.status}`);
  return avecLesStylesDe(await reponse.text(), tete);
}

/** La page « Les écoles » de ce que la base publie en ce moment. */
export async function rendreListe(
  env: EnvPublication,
  contexte: { waitUntil(promesse: Promise<unknown>): void },
): Promise<string> {
  return pageDe(await appeler(env, contexte, ROUTE_LISTE), (await lireManifeste()).teteDeListe);
}

/** L'accueil ou « Toutes les villes », sur ce que la base publie en ce moment. */
export async function rendrePage(
  env: EnvPublication,
  contexte: { waitUntil(promesse: Promise<unknown>): void },
  page: PageDeCompteurs,
): Promise<string> {
  return pageDe(
    await appeler(env, contexte, ROUTE_DE[page]),
    (await lireManifeste()).tetes?.[page],
  );
}

/** La page d'un lieu ou le renvoi d'un ancien lien, en ce moment ; `null` si cette adresse n'est ni l'un ni l'autre. */
export async function rendreLieu(
  env: EnvPublication,
  contexte: { waitUntil(promesse: Promise<unknown>): void },
  chemin: string,
): Promise<string | null> {
  const r = await appeler(env, contexte, ROUTE_LIEU, { [ENTETE_LIEU]: chemin });
  if (r.status === 404 && estUnCalcul(r)) return null;
  return pageDe(r, (await lireManifeste()).teteDeFiche);
}

/** La page des photos d'une école recalculée sur les seules photos encore servables (ticket 316). */
export async function rendrePhotos(
  env: EnvPublication,
  contexte: { waitUntil(promesse: Promise<unknown>): void },
  galerie: GaleriePourRendu,
): Promise<string> {
  const jeton = crypto.randomUUID();
  galeriesEnCours.set(jeton, galerie);
  try {
    return await pageDe(
      await appeler(env, contexte, ROUTE_PHOTOS, { [ENTETE_GALERIE]: jeton }),
      (await lireManifeste()).teteDeFiche,
    );
  } finally {
    galeriesEnCours.delete(jeton);
  }
}

/** La fiche recalculée à la visite quand ses médias, sa galerie ou son image de partage ont changé depuis la construction. */
export async function rendreFicheALaVisite(
  env: EnvPublication,
  contexte: { waitUntil(promesse: Promise<unknown>): void },
  slug: string,
  numero: number,
  controles?: Map<string, boolean>,
): Promise<string | null> {
  const jeton = controles ? crypto.randomUUID() : null;
  if (jeton && controles) controlesEnCours.set(jeton, controles);
  try {
    const r = await appeler(env, contexte, `/ecoles/${slug}-${numero}/`, {
      [ENTETE_SANS]: '',
      ...(jeton ? { [ENTETE_CONTROLES]: jeton } : {}),
    });
    if (r.status === 404) return null;
    return await pageDe(r, (await lireManifeste()).teteDeFiche);
  } finally {
    if (jeton) controlesEnCours.delete(jeton);
  }
}

/** La fiche calculée et vérifiée ; `null` si la base ne la publie plus. Toute autre difficulté est une erreur. */
export async function rendreFiche(
  env: EnvPublication,
  etat: EtatObjet,
  numero: number,
  retirees: readonly number[],
): Promise<FicheCalculee | null> {
  const b = base();
  if (!b) throw new Error('Base non réglée.');
  brancher(env.ASSETS);
  const lectures = await obtenirLecturesDeFiche();
  const slug = await lectures.lireSlug(b, numero, AbortSignal.timeout(DELAI_DE_LA_BASE_MS));
  if (slug === null) return null;
  const chemin = `/ecoles/${slug}-${numero}/`;
  const html = await pageDe(
    await appeler(env, etat, chemin, { [ENTETE_SANS]: retirees.join(',') }),
    (await lireManifeste()).teteDeFiche,
  );
  const publies = await lectures.lireHorairesPublies(
    b,
    numero,
    AbortSignal.timeout(DELAI_DE_LA_BASE_MS),
  );
  if (!publies) return null;
  const ecart = publies.slug === slug ? ecartAvecLaBase(html, publies) : 'adresse';
  if (ecart) throw new Error(`vérification : ${ecart}`);
  return { chemin, html, revision: publies.revision };
}
