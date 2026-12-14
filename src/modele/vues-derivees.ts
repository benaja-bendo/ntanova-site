/**
 * Les trois fichiers que lisent la recherche et la carte, calculés depuis les écoles et les zones publiées. La construction les
 * écrit (`src/pages/`) ; la publication ciblée les recalcule à chaque visite (ticket 316). Un seul calcul, donc les mêmes octets
 * pour les mêmes données.
 */
import { MENTION_ODBL } from './carte/donnees';
import { pointsDeLaCarte, zonesDeLaCarte } from './carte/instantane';
import type { DivisionPublique, EcolePubliee } from './ports';
import type { VueDerivee } from './publication';
import { lignesDeRecherche } from './recherche';

export interface DonneesDeVue {
  divisions: readonly DivisionPublique[];
  ecoles: readonly EcolePubliee[];
}

export function corpsDeLaVue(vue: VueDerivee, site: DonneesDeVue): string {
  if (vue === 'recherche') return JSON.stringify(lignesDeRecherche(site.ecoles, site.divisions));
  if (vue === 'points') return JSON.stringify(pointsDeLaCarte(site));
  return JSON.stringify({ ...zonesDeLaCarte(site), ...MENTION_ODBL });
}
