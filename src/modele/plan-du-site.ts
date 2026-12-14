/**
 * Le plan du site pour les moteurs de recherche, `sitemap.xml` (ticket 146, décision du fondateur du 08/11/2026) : les pages
 * fixes, chaque fiche publiée et chaque page de lieu qui a au moins une fiche. Une page de lieu sans fiche n'y est pas (elle
 * est en `noindex`), ni les renvois, ni l'espace relais, ni l'administration.
 *
 * Pur : ni base, ni Astro. La page `src/pages/sitemap.xml.ts` le construit avec le site.
 */
import { ecolesSous, lienDivision, lienEcole, type PageDivision } from './geo-divisions';
import { PAGES_DES_FORMULAIRES } from './liens-demandes';
import { PAGES_DE_TRANSPARENCE } from './pages-de-confiance';
import type { EcolePubliee } from './ports';

/** Les pages fixes du site public, dans l'ordre du menu, puis les pages de transparence (ticket 149). */
export const PAGES_FIXES = [
  '/',
  '/ecoles/',
  // Refonte publique, lot 2 (24/11) : S'orienter n'est plus une page de passage.
  '/orienter/',
  // Lot 4 (24/11) : Toutes les villes.
  '/villes/',
  '/pour-les-ecoles/',
  // Lot 5 (25/11) : la présentation des outils en préparation.
  '/pour-les-ecoles/outils/',
  '/a-propos/',
  ...PAGES_DE_TRANSPARENCE.map((p) => p.href),
] as const;

/**
 * Ce que le plan du site et `llms.txt` disent d'une école. La publication ciblée ne lit que cela dans la base (ticket 316) : une
 * information de plus dans l'un des deux fichiers s'ajoute ici, donc à cette lecture.
 */
export type EcoleListee = Pick<
  EcolePubliee,
  'divisionId' | 'slug' | 'numero' | 'nom' | 'etiquette' | 'divisionNoms' | 'misAJourLe'
>;

export interface EntreeDuPlan {
  /** L'adresse, depuis la racine du site (`/ecoles/pointe-noire/`). */
  chemin: string;
  /** Le jour de la dernière mise à jour, quand on le connaît (`AAAA-MM-JJ`). */
  misAJourLe: string | null;
}

const jour = (iso: string) => iso.slice(0, 10);
const plusRecent = (dates: readonly string[]) =>
  dates.length > 0 ? dates.reduce((a, b) => (a > b ? a : b)) : null;

/** Les adresses du plan : pages fixes, puis lieux (ceux qui ont une fiche), puis fiches ; jamais deux fois la même. */
export function entreesDuPlan(
  lieux: readonly PageDivision<EcoleListee>[],
  ecoles: readonly EcoleListee[],
  /** Contact et l'annuaire (lot 3C) : seulement quand leurs liens sont ouverts. */
  formulairesOuverts = false,
): EntreeDuPlan[] {
  const entrees: EntreeDuPlan[] = [
    ...PAGES_FIXES,
    ...(formulairesOuverts ? PAGES_DES_FORMULAIRES : []),
  ].map((chemin) => ({ chemin, misAJourLe: null }));
  for (const lieu of lieux) {
    const siennes = ecolesSous(lieu);
    if (siennes.length === 0) continue;
    entrees.push({
      chemin: lienDivision(lieu.chemin),
      misAJourLe: plusRecent(siennes.map((e) => jour(e.misAJourLe))),
    });
  }
  for (const e of ecoles) entrees.push({ chemin: lienEcole(e), misAJourLe: jour(e.misAJourLe) });
  const vus = new Set<string>();
  return entrees.filter((x) => (vus.has(x.chemin) ? false : (vus.add(x.chemin), true)));
}

const echapper = (texte: string) =>
  texte
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&apos;');

/** Le fichier `sitemap.xml` (protocole sitemaps.org 0.9), aux adresses absolues de `base` (`https://ntanova.com`). */
export function planDuSite(base: string, entrees: readonly EntreeDuPlan[]): string {
  const lignes = entrees.map((x) => {
    const adresse = echapper(new URL(x.chemin, base).href);
    const date = x.misAJourLe ? `<lastmod>${x.misAJourLe}</lastmod>` : '';
    return `  <url><loc>${adresse}</loc>${date}</url>`;
  });
  return [
    '<?xml version="1.0" encoding="UTF-8"?>',
    '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">',
    ...lignes,
    '</urlset>',
    '',
  ].join('\n');
}
