/**
 * Une fiche calculée à la publication ne montre que les images que la dernière construction a écrites : une image posée depuis
 * attend la construction suivante, comme aujourd'hui, plutôt que de laisser un cadre vide. Pur.
 */
import { cheminMedia } from '../modele/vitrine';
import { cheminPhotoPublique } from '../modele/photos-publiques';
import type { EcolePubliee } from '../modele/ports';

export function sansImagesAbsentes(e: EcolePubliee, fichiers: ReadonlySet<string>): EcolePubliee {
  const medias = e.medias;
  return {
    ...e,
    photo: e.photo && fichiers.has(cheminPhotoPublique(e.photo)) ? e.photo : null,
    ...(medias
      ? {
          medias: {
            logo:
              medias.logo && fichiers.has(cheminMedia(medias.logo, 'logo')) ? medias.logo : null,
            couverture:
              medias.couverture && fichiers.has(cheminMedia(medias.couverture, 'couverture'))
                ? medias.couverture
                : null,
            galerie: medias.galerie.filter((m) => fichiers.has(cheminMedia(m, 'vignette'))),
          },
        }
      : {}),
    ...(e.nouvelles
      ? {
          nouvelles: e.nouvelles.map((n) =>
            n.media && !fichiers.has(cheminMedia(n.media, 'vignette')) ? { ...n, media: null } : n,
          ),
        }
      : {}),
  };
}
