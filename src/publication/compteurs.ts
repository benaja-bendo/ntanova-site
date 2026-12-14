/**
 * Ce que comptent l'accueil et « Toutes les villes » en ce moment (ticket 316) : les lectures de la visite, rangées par l'arbre même de
 * la construction. Rien n'est repris de la dernière construction.
 */
import { obtenirLecturesDeFiche, type Base } from '../infra/index';
import type { EcoleSituee } from '../modele/carte-accueil';
import { construireArbre } from '../modele/geo-divisions';
import { isolerLesLieuxAmbigus } from '../modele/lieux-distincts';
import type { DivisionPublique } from '../modele/ports';
import { DELAI_DE_LA_VISITE_MS } from './environnement';

/**
 * Les deux lectures ne sont pas du même instant : une école peut désigner un lieu créé après celle des divisions. Elle compterait dans
 * le total et dans aucune ville ; mieux vaut aucune page, jusqu'à la visite suivante.
 */
function ranger<E extends EcoleSituee>(lu: { divisions: DivisionPublique[]; ecoles: E[] }) {
  const connues = new Set(lu.divisions.map((d) => d.id));
  if (!lu.ecoles.every((e) => connues.has(e.divisionId)))
    throw new Error('Une école désigne un lieu créé pendant la lecture.');
  return {
    ...lu,
    arbre: isolerLesLieuxAmbigus(construireArbre(lu.divisions, lu.ecoles), lu.divisions),
  };
}

const delai = () => AbortSignal.timeout(DELAI_DE_LA_VISITE_MS);

export const lireLAccueil = async (base: Base) =>
  ranger(await (await obtenirLecturesDeFiche()).lireDonneesDeLAccueil(base, delai()));

export const lireLesVilles = async (base: Base) =>
  ranger(await (await obtenirLecturesDeFiche()).lireDonneesDesVilles(base, delai()));
