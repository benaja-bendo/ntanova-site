/**
 * Filtrer la file « À valider » (audit de l'administration, 06/11/2026). Seize envois à la fois, de trois relais :
 * l'administrateur doit pouvoir ne garder que ceux d'un relais, ou ceux qui demandent une attention (sans position,
 * doublon possible). Des règles pures : aucun appel réseau, aucune lecture de l'heure.
 */

export type TypeDeFiche = 'releve' | 'correction' | 'contre_visite';
export type IndiceDeFiche = 'sans_position' | 'doublon_possible';

/** Ce que la file sait d'une fiche : un sous-ensemble de `ReleveAValider`. */
export interface FicheDeFile {
  id: string;
  type: TypeDeFiche;
  relais: string;
  /** Posée avec la position, toujours : nulle seulement quand le relais n'a pas pu la prendre. */
  precisionM: number | null;
  doublonPossible: boolean;
}

export interface CriteresDeFile {
  type?: TypeDeFiche | 'tout';
  relais?: string | null;
  indice?: IndiceDeFiche | null;
}

/** Le relais n'a pas pu prendre la position (permission refusée, saisie depuis un ordinateur) : l'école n'aura pas de point sur la carte. */
export const sansPosition = (f: Pick<FicheDeFile, 'precisionM'>) => f.precisionM === null;

export function filtrerFile<T extends FicheDeFile>(
  fiches: readonly T[],
  { type = 'tout', relais = null, indice = null }: CriteresDeFile,
): T[] {
  return fiches.filter(
    (f) =>
      (type === 'tout' || f.type === type) &&
      (relais === null || f.relais === relais) &&
      (indice === null || (indice === 'sans_position' ? sansPosition(f) : f.doublonPossible)),
  );
}

export function relaisDeLaFile(
  fiches: readonly Pick<FicheDeFile, 'relais'>[],
): { relais: string; fiches: number }[] {
  const nombres = new Map<string, number>();
  for (const f of fiches) nombres.set(f.relais, (nombres.get(f.relais) ?? 0) + 1);
  return [...nombres]
    .map(([relais, n]) => ({ relais, fiches: n }))
    .sort((a, b) => a.relais.localeCompare(b.relais, 'fr'));
}

/**
 * Les onglets de « À valider » ont chacun leur adresse (ticket 292) : la carte « Fiches renvoyées aux relais » d'Aujourd'hui
 * ouvrait « À traiter », et un rechargement ou le retour du navigateur y ramenait, l'onglet n'étant qu'un état de l'écran.
 * `#valider` et `#valider/<id>` gardent leur sens (« À traiter ») ; `#valider/renvoyees` et `#valider/decidees` ouvrent
 * les deux autres, la fiche ouverte dessous (`#valider/renvoyees/<id>`). L'onglet se lit avant la fiche : un identifiant
 * de fiche est un UUID, il ne s'écrit jamais comme un onglet.
 */
export type OngletDeFile = 'a_traiter' | 'renvoyees' | 'decidees';

const ECRAN_DE_LA_FILE = 'valider';

/** L'onglet et la fiche ouverte, d'après les segments de l'adresse (`useAdresse()` : `['valider', …]`). */
export function lireAdresseDeFile(segments: readonly string[]): {
  onglet: OngletDeFile;
  fiche: string | null;
} {
  const [, second = null, troisieme = null] = segments;
  if (second === 'renvoyees' || second === 'decidees') return { onglet: second, fiche: troisieme };
  return { onglet: 'a_traiter', fiche: second };
}

/** L'adresse d'un onglet, et d'une fiche dans cet onglet (sans le dièse). */
export function adresseDeFile(onglet: OngletDeFile, fiche: string | null = null): string {
  const liste = onglet === 'a_traiter' ? ECRAN_DE_LA_FILE : `${ECRAN_DE_LA_FILE}/${onglet}`;
  return fiche === null ? liste : `${liste}/${fiche}`;
}

export function compterIndices(
  fiches: readonly Pick<FicheDeFile, 'precisionM' | 'doublonPossible'>[],
) {
  return {
    sansPosition: fiches.filter(sansPosition).length,
    doublonPossible: fiches.filter((f) => f.doublonPossible).length,
  };
}
