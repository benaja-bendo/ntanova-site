import {
  obtenirMedia,
  obtenirPhotoPublique,
  obtenirVersionMedia,
  obtenirVersionPhotoPublique,
} from '../infra/index';
import { declinerMedia, miniatureSuffit, preparerEnseignes } from './photos';
import { depotDeLEnvironnement, inscrireControleFinal, preparerVariantes } from './variantes';

// Uniquement les routes statiques. En développement, relire à chaque requête, sans dépôt.
// Lot 3a (ticket 314) : `NTANOVA_VARIANTES` (chemin absolu) garde les variantes d'une version autorisée d'une construction à l'autre ;
// sans lui, rien ne change. Chaque rendu relit la version publique, en développement aussi (une construction sous
// `NODE_ENV=test` passe par là), et chaque image rendue est suivie pour le contrôle final (outils/controle-variantes.mjs).
const depot = import.meta.env.DEV ? null : depotDeLEnvironnement();

const suiviEnseignes = new Map<string, Set<string>>();
const enseignes = (avecDepot: boolean) =>
  preparerEnseignes(obtenirPhotoPublique, {
    depot: avecDepot ? depot : null,
    version: obtenirVersionPhotoPublique,
    suivi: suiviEnseignes,
  });
const toutesLesEnseignes = enseignes(true);
export const enseigne = import.meta.env.DEV
  ? (id: string) => enseignes(false)(id)
  : toutesLesEnseignes;

const suiviMedias = new Map<string, Set<string>>();
const medias = () =>
  preparerVariantes({
    genre: 'medias',
    depot,
    version: obtenirVersionMedia,
    lire: (id, formats) => obtenirMedia(id, miniatureSuffit(formats)),
    decliner: declinerMedia,
    suivi: suiviMedias,
  });
const tousLesMedias = medias();
/** Les variantes d'une image publique (logo, couverture, galerie, nouvelle), toutes depuis une seule lecture. */
export const media = import.meta.env.DEV
  ? (id: string, formats: readonly string[]) => medias()(id, formats)
  : tousLesMedias;

// Une fois toutes les pages écrites, chaque image rendue est contrôlée de nouveau. Les suivis sont communs aux préparateurs.
inscrireControleFinal('enseignes', toutesLesEnseignes.preparateur);
inscrireControleFinal('medias', tousLesMedias);

/** Après lecture du catalogue : le dépôt oublie les images qui ne sont plus publiques. Sans dépôt, rien. */
export async function oublierLesRetirees(
  genre: 'enseignes' | 'medias',
  publiques: Iterable<string>,
) {
  if (depot) await depot.elaguer(genre, new Set(publiques));
}
