/**
 * Le calcul d'une fiche au moment de sa publication (ticket 311, essai) : la route `fiche.astro`, puis la vérification de la
 * révision et des horaires visibles contre la base. Rien n'est écrit ici : le registre décide.
 */
import { handle } from '@astrojs/cloudflare/handler';
import { PUBLIC_SUPABASE_PUBLISHABLE_KEY, PUBLIC_SUPABASE_URL } from 'astro:env/client';
import { obtenirLecturesDeFiche, type Base } from '../infra/index';
import { ecartAvecLaBase } from '../modele/publication';
import { ORIGINE_INTERNE, type EnvPublication, type EtatObjet } from './environnement';
import { brancher, lireManifeste } from './manifeste';
import { avecLesStylesDe } from './styles';

/** Les fiches retirées, que la page calculée ne doit jamais montrer. */
export const ENTETE_SANS = 'x-ntanova-sans';
/** Posé par la route : la réponse vient bien d'un calcul, pas d'un fichier construit. */
export const ENTETE_CALCUL = 'x-ntanova-calcul';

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
  const reponse = (await handle(
    new Request(new URL(chemin, ORIGINE_INTERNE), {
      headers: { [ENTETE_SANS]: retirees.join(',') },
    }) as unknown as Parameters<typeof handle>[0],
    env as unknown as Parameters<typeof handle>[1],
    {
      waitUntil: (p: Promise<unknown>) => etat.waitUntil(p),
      passThroughOnException: () => {},
    } as unknown as Parameters<typeof handle>[2],
  )) as unknown as Response;
  if (reponse.status !== 200 || reponse.headers.get(ENTETE_CALCUL) !== 'oui')
    throw new Error(`rendu : ${reponse.status}`);
  const html = avecLesStylesDe(await reponse.text(), (await lireManifeste()).teteDeFiche);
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
