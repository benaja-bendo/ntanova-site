/**
 * Ce qu'est une adresse de lieu en ce moment (ticket 316) : sa page, le renvoi d'un ancien lien, ou rien. Les lectures de la visite,
 * jugées par la règle même de la construction. De la dernière construction, seulement l'étendue des contours.
 */
import { obtenirLecturesDeFiche, type Base } from '../infra/index';
import { adressesDesEcoles, designeUnLieu } from '../modele/adresses-ecoles';
import { contourDeLEtendue } from '../modele/carte/instantane';
import { construireArbre, type PageDivision } from '../modele/geo-divisions';
import { isolerLesLieuxAmbigus } from '../modele/lieux-distincts';
import { DELAI_DE_LA_VISITE_MS } from './environnement';
import { lireManifeste } from './manifeste';

export type Lieu = { page: PageDivision } | { vers: string };

/** `chemin` : sans `/ecoles/` ni barre finale. `null` : ni un lieu qui a sa page, ni l'ancien lien d'un tel lieu. */
export async function lireLeLieu(base: Base, chemin: string): Promise<Lieu | null> {
  const { lieux, etendues } = await lireManifeste();
  if (!lieux || !etendues) throw new Error('Manifeste sans les lieux.');
  const lectures = (await obtenirLecturesDeFiche()).lecturesDesLieux(
    base,
    AbortSignal.timeout(DELAI_DE_LA_VISITE_MS),
  );
  // Une adresse inconnue de la construction ne lit les écoles que si c'est celle d'une division : un lieu a pu recevoir sa
  // première école depuis.
  const [lues, deja] = await Promise.all([
    lectures.divisions(),
    lieux.has(chemin) ? lectures.ecoles() : null,
  ]);
  if (!deja && !designeUnLieu(chemin, lues)) return null;
  const ecoles = deja ?? (await lectures.ecoles());
  const divisions = lues.map((d) => {
    const etendue = etendues[d.id];
    return etendue ? { ...d, contour: contourDeLEtendue(etendue) } : d;
  });
  const arbre = isolerLesLieuxAmbigus(construireArbre(divisions, ecoles), divisions);
  const cas = adressesDesEcoles({ arbre, ecoles, redirections: [], anciennesAdresses: [] }).get(
    chemin,
  );
  if (cas?.genre === 'renvoi') return { vers: cas.vers };
  const page = cas?.genre === 'zone' ? arbre.parAdresse.get(cas.cle) : undefined;
  return page ? { page } : null;
}
