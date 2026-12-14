/**
 * Le plan du site et `llms.txt` de ce que la base publie en ce moment (ticket 316) : les générateurs de la construction, sur les
 * mêmes lieux que les pages calculées. Rien n'est repris de la dernière construction.
 */
import { obtenirLecturesDeFiche, type Base } from '../infra/index';
import { llmsTxt } from '../modele/fichiers-standards';
import { construireArbre } from '../modele/geo-divisions';
import { isolerLesLieuxAmbigus } from '../modele/lieux-distincts';
import { entreesDuPlan, planDuSite } from '../modele/plan-du-site';
import type { IndexPublic } from '../modele/publication';
import { formulairesOuverts } from '../ui/formulaires/ouverture';
import { DELAI_DE_LA_VISITE_MS, ORIGINE_INTERNE } from './environnement';

export async function corpsDeLIndex(base: Base, index: IndexPublic): Promise<string> {
  const { divisions, ecoles } = await (
    await obtenirLecturesDeFiche()
  ).lireDonneesDIndex(base, AbortSignal.timeout(DELAI_DE_LA_VISITE_MS));
  const { tous } = isolerLesLieuxAmbigus(construireArbre(divisions, ecoles), divisions);
  return index === 'plan'
    ? planDuSite(ORIGINE_INTERNE, entreesDuPlan(tous, ecoles, formulairesOuverts))
    : llmsTxt(ORIGINE_INTERNE, tous, ecoles, formulairesOuverts);
}
