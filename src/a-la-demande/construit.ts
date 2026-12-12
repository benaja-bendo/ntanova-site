/**
 * Ce que la dernière construction a écrit, pour le rendu à la demande (ticket 311) : le jour annoncé au pied des pages, les
 * en-têtes de `_headers` (que Cloudflare ne pose pas sur les réponses d'un Worker) et les images qui existent. Écrit par
 * `outils/a-la-demande.mjs`, lu par le Worker et par la page.
 */
export const CHEMIN_CONSTRUIT = '/_a-la-demande.json';

export interface Liaison {
  fetch(entree: string | Request): Promise<Response>;
}

export interface Construit {
  construitLe: string;
  /** AAAA-MM-JJ, au Congo. */
  jour: string;
  entetes: Readonly<Record<string, string>>;
  fichiers: ReadonlySet<string>;
  /** La tête d'une fiche construite (ses styles) ; absente si aucune fiche n'était publiée à la construction. */
  teteDeFiche?: string;
}

let fichiersStatiques: Liaison | null = null;
let garde: Construit | null = null;

export function brancher(liaison: Liaison): void {
  fichiersStatiques = liaison;
}

export async function construit(origine: string): Promise<Construit> {
  if (garde) return garde;
  const r = await lireStatique(origine, CHEMIN_CONSTRUIT);
  if (!r.ok) throw new Error(`Manifeste de construction illisible (${r.status}).`);
  const lu = (await r.json()) as Omit<Construit, 'fichiers'> & { fichiers: string[] };
  garde = { ...lu, fichiers: new Set(lu.fichiers) };
  return garde;
}

/** Un fichier construit, tel que la liaison `ASSETS` le sert. */
export function lireStatique(origine: string, chemin: string): Promise<Response> {
  if (!fichiersStatiques) throw new Error('Fichiers construits non branchés.');
  return fichiersStatiques.fetch(new URL(chemin, origine).href);
}
