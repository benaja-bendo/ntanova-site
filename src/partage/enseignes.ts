import {
  obtenirMedia,
  obtenirPhotoPublique,
  obtenirVersionMedia,
  obtenirVersionPhotoPublique,
} from '../infra/index';
import { declinerMedia, miniatureSuffit, preparerEnseignes } from './photos';
import { depotDeLEnvironnement, preparerVariantes } from './variantes';

// Uniquement les routes statiques. En développement, relire à chaque requête, sans dépôt.
// Lot 3a (ticket 314) : `NTANOVA_VARIANTES` (chemin absolu) garde les variantes d'une version autorisée d'une construction à l'autre ;
// sans lui, rien ne change.
const depot = import.meta.env.DEV ? null : depotDeLEnvironnement();

export const enseigne = import.meta.env.DEV
  ? (id: string) => preparerEnseignes(obtenirPhotoPublique)(id)
  : preparerEnseignes(obtenirPhotoPublique, { depot, version: obtenirVersionPhotoPublique });

const medias = () =>
  preparerVariantes({
    genre: 'medias',
    depot,
    version: obtenirVersionMedia,
    lire: (id, formats) => obtenirMedia(id, miniatureSuffit(formats)),
    decliner: declinerMedia,
  });
const tousLesMedias = medias();
/** Les variantes d'une image publique (logo, couverture, galerie, nouvelle), toutes depuis une seule lecture. */
export const media = import.meta.env.DEV
  ? (id: string, formats: readonly string[]) => medias()(id, formats)
  : tousLesMedias;

/** Après lecture du catalogue : le dépôt oublie les images qui ne sont plus publiques. Sans dépôt, rien. */
export async function oublierLesRetirees(
  genre: 'enseignes' | 'medias',
  publiques: Iterable<string>,
) {
  if (depot) await depot.elaguer(genre, new Set(publiques));
}
