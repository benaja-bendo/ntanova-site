import {
  obtenirMedia,
  obtenirPhotoPublique,
  obtenirSourceMedia,
  obtenirSourcePhotoPublique,
  obtenirVersionMedia,
  obtenirVersionPhotoPublique,
  obtenirVersionsMedia,
  obtenirVersionsPhotosPubliques,
  verifierSourceMedia,
  verifierSourcePhotoPublique,
} from '../infra/index';
import { declinerMedia, miniatureSuffit, preparerEnseignes } from './photos';
import {
  depotDeLEnvironnement,
  inscrireControleFinal,
  preparerVariantes,
  type Rendue,
} from './variantes';

// Uniquement les routes statiques. En développement, relire à chaque requête, sans dépôt.
// Lot 3a (ticket 314) : `NTANOVA_VARIANTES` (chemin absolu) garde les variantes d'une version autorisée d'une construction à l'autre ;
// sans lui, rien ne change. Chaque rendu relit la version publique pour la fiche qui attend l'image, en développement aussi (une
// construction sous `NODE_ENV=test` passe par là), et chaque image rendue est suivie pour le contrôle final
// (outils/controle-variantes.mjs).
const depot = import.meta.env.DEV ? null : depotDeLEnvironnement();

const suiviEnseignes = new Map<string, Rendue>();
const enseignes = (avecDepot: boolean) =>
  preparerEnseignes(obtenirPhotoPublique, {
    depot: avecDepot ? depot : null,
    version: obtenirVersionPhotoPublique,
    versions: obtenirVersionsPhotosPubliques,
    verifierSource: verifierSourcePhotoPublique,
    sourceLue: obtenirSourcePhotoPublique,
    suivi: suiviEnseignes,
  });
const toutesLesEnseignes = enseignes(true);
/** Les trois WebP d'une enseigne et son orientation, pour la fiche de son site (`attendu`, voir `rattacheAuSite`). */
export const enseigne = import.meta.env.DEV
  ? (id: string, attendu: string) => enseignes(false)(id, attendu)
  : toutesLesEnseignes;

const suiviMedias = new Map<string, Rendue>();
const medias = () =>
  preparerVariantes({
    genre: 'medias',
    depot,
    version: obtenirVersionMedia,
    versions: obtenirVersionsMedia,
    verifierSource: verifierSourceMedia,
    sourceLue: obtenirSourceMedia,
    lire: (id, formats, version) => obtenirMedia(id, miniatureSuffit(formats), version),
    decliner: declinerMedia,
    suivi: suiviMedias,
  });
const tousLesMedias = medias();
/**
 * Les variantes d'une image publique (logo, couverture, galerie, nouvelle), toutes depuis une seule lecture, pour la fiche qui
 * l'attend (`attendu`, voir `modele/rattachement-images.ts`).
 */
export const media = import.meta.env.DEV
  ? (id: string, formats: readonly string[], attendu: string) => medias()(id, formats, attendu)
  : tousLesMedias;

// Une fois toutes les pages écrites, chaque image rendue est contrôlée de nouveau, et seuls les fichiers de ses variantes confirmées
// restent dans la construction. Les suivis sont communs aux préparateurs. Les chemins sont ceux des routes : `photos/[id].webp`,
// `photos/vignettes/[fichier].webp` et `medias/[fichier].webp`.
inscrireControleFinal('enseignes', toutesLesEnseignes.preparateur, (id, forme) =>
  forme === 'fiche' ? `photos/${id}.webp` : `photos/vignettes/${id}-${forme}.webp`,
);
inscrireControleFinal('medias', tousLesMedias, (id, format) => `medias/${id}-${format}.webp`);

/** Après lecture du catalogue : le dépôt oublie les images qui ne sont plus publiques. Sans dépôt, rien. */
export async function oublierLesRetirees(
  genre: 'enseignes' | 'medias',
  publiques: Iterable<string>,
) {
  if (depot) await depot.elaguer(genre, new Set(publiques));
}
