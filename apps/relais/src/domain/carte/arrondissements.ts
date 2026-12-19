/**
 * Les arrondissements de Pointe-Noire dessinés (OpenStreetMap, ODbL) : de quoi retrouver celui où se trouve une position,
 * pour la mini-carte de l'espace relais. Rien d'autre : aucune bibliothèque de cartes n'est embarquée.
 */
import { dansContour, type MultiPolygone, type Point } from '@/domain/geo';
import donnees from '@/domain/carte/pointe-noire.json';

export interface ArrondissementDessine {
  slug: string;
  nom: string;
  /** « Arrondissement 3 », comme on le dit sur place. */
  numero: number;
  contour: MultiPolygone;
}

/**
 * Les six arrondissements de Pointe-Noire, dessinés d'un même trait. Les contours viennent
 * d'OpenStreetMap (© les contributeurs d'OpenStreetMap, licence ODbL), simplifiés pour le dessin :
 * à 10 m près, invisible à l'écran. Le contrôle « hors du lot » lit ceux de la base, plus précis.
 */
export const arrondissementsDessines: readonly ArrondissementDessine[] = donnees.arrondissements;

/** L'arrondissement dessiné qui contient la position, ou null (hors de Pointe-Noire). */
export function arrondissementDeLaPosition(position: Point): ArrondissementDessine | null {
  return arrondissementsDessines.find((a) => dansContour(position, a.contour)) ?? null;
}
