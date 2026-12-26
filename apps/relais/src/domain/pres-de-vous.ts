/**
 * « Près de vous, si vous passez devant » : des pages en ligne à qui il manque une chose qu'on voit depuis la rue. Rien n'est
 * confié au relais. Tout se calcule dans le téléphone : sa position ne part jamais chez NTanova.
 */
import { distanceMetres, type Point } from '@/domain/geo';

export type ManqueVisible = 'photo' | 'repere' | 'position';

export interface EcoleAVoir {
  /** L'identifiant du site. */
  id: string;
  nom: string;
  etiquette: string | null;
  ville: string | null;
  quartier: string | null;
  typeEcole: string;
  niveaux: string[];
  repere: string | null;
  position: Point | null;
  manque: ManqueVisible[];
}

export interface EcoleProposee {
  ecole: EcoleAVoir;
  /** En mètres ; `null` sans la position du relais ou celle de l'école. */
  distance: number | null;
}

/** Cinq au plus : de quoi choisir d'un regard. */
export const MAXIMUM_PRES_DE_VOUS = 5;

/** Au-delà, ce n'est plus « près de vous ». */
export const RAYON_PRES_DE_VOUS_M = 10_000;

/** Autour du relais, la plus proche d'abord ; une école sans position vient après, si elle est dans la même ville. */
export function autourDeMoi(ecoles: readonly EcoleAVoir[], ici: Point): EcoleProposee[] {
  const situees = ecoles
    .flatMap((ecole) =>
      ecole.position ? [{ ecole, distance: distanceMetres(ici, ecole.position) }] : [],
    )
    .filter((e) => e.distance <= RAYON_PRES_DE_VOUS_M)
    .sort((a, b) => a.distance - b.distance);
  const ville = situees[0]?.ecole.ville;
  const sansPosition = ecoles
    .filter((e) => !e.position && ville && e.ville === ville)
    .map((ecole) => ({ ecole, distance: null }));
  return [...situees, ...sansPosition].slice(0, MAXIMUM_PRES_DE_VOUS);
}

export function dansLaVille(ecoles: readonly EcoleAVoir[], ville: string): EcoleProposee[] {
  return ecoles
    .filter((e) => e.ville === ville)
    .slice(0, MAXIMUM_PRES_DE_VOUS)
    .map((ecole) => ({ ecole, distance: null }));
}

export function villesDe(ecoles: readonly EcoleAVoir[]): string[] {
  return [...new Set(ecoles.map((e) => e.ville).filter((v): v is string => !!v))].sort((a, b) =>
    a.localeCompare(b, 'fr'),
  );
}

const mots: Record<ManqueVisible, string> = {
  photo: 'une photo',
  repere: 'un repère écrit',
  position: 'sa position',
};

/** « Il manque une photo et un repère écrit. » */
export function phraseDuManque(manque: readonly ManqueVisible[]): string {
  const dits = manque.map((m) => mots[m]);
  return `Il manque ${dits.length > 1 ? `${dits.slice(0, -1).join(', ')} et ${dits.at(-1)}` : dits[0]}.`;
}

/** « à 350 m », « à 1,2 km ». */
export function direDistance(metres: number): string {
  if (metres < 995) return `à ${Math.max(10, Math.round(metres / 10) * 10)} m`;
  return `à ${(metres / 1000).toLocaleString('fr-FR', { maximumFractionDigits: 1 })} km`;
}
