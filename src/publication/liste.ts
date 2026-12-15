/**
 * Ce que montre la page « Les écoles » en ce moment (ticket 316) : les lectures de la visite, comptées et rangées par les fonctions
 * de la construction. De la dernière construction, seulement les images qui existent et l'étendue des zones.
 */
import { obtenirLecturesDeFiche, type Base } from '../infra/index';
import { avecContoursConstruits } from '../modele/carte/instantane';
import { construireArbre } from '../modele/geo-divisions';
import { isolerLesLieuxAmbigus } from '../modele/lieux-distincts';
import { lignesDeRecherche } from '../modele/recherche';
import { DELAI_DE_LA_VISITE_MS } from './environnement';
import { sansImagesAbsentes, sourcesVerifieesParLot } from './images';
import { lireManifeste, lireZonesConstruites } from './manifeste';

export async function lireLaListe(base: Base) {
  const [lu, { fichiers, images }, zones] = await Promise.all([
    obtenirLecturesDeFiche().then((l) =>
      l.lireDonneesDeListe(base, AbortSignal.timeout(DELAI_DE_LA_VISITE_MS)),
    ),
    lireManifeste(),
    lireZonesConstruites(),
  ]);
  const verification = {
    fichiers,
    images,
    versions: lu.versionsImages,
    sourcesVerifiees: sourcesVerifieesParLot(lu.versionsImages, images),
  };
  const ecoles = lu.ecoles.map((e) => sansImagesAbsentes(e, verification));
  return {
    divisions: avecContoursConstruits(lu.divisions, zones),
    ecoles,
    domaines: lu.domaines,
    arbre: isolerLesLieuxAmbigus(construireArbre(lu.divisions, ecoles), lu.divisions),
    recherche: lignesDeRecherche(ecoles, lu.divisions),
  };
}
