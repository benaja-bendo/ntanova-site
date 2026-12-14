/**
 * Ce que la carte interactive lit : les zones et les écoles du même instantané que les pages (ticket 103). Un seul endroit
 * les construit pour la page `/carte/` (la liste, le cadre) et pour les fichiers que l'îlot charge.
 */
import type { DivisionPublique, EcolePubliee } from '../ports';
import type { MultiPolygone } from '../geo';
import { cheminDeDivision, lienDivision } from '../geo-divisions';
import { boiteDes, cadreParDefaut } from './cadrage';
import type { Fenetre } from './fond';
import { ecolesGeoJSON, zonesGeoJSON, type FeatureZone } from './donnees';
import { arrondissementDeLApercu, arrondissementDessine, vuesSurPlace } from './plan';

interface DonneesDuSite {
  divisions: readonly DivisionPublique[];
  ecoles: readonly EcolePubliee[];
}

export function zonesDeLaCarte(site: DonneesDuSite) {
  return zonesGeoJSON({
    divisions: site.divisions,
    ecoles: site.ecoles,
    // Le contour est celui de la base (`d.contour`, ticket 113). Ce repli est le dessin embarqué de Pointe-Noire, pour ce que
    // la base n'a pas (le faux serveur des parcours) ; les autres zones n'ont pas d'autre contour.
    contourDe: (d) =>
      d.adresse.join('/').startsWith('congo/pointe-noire/')
        ? (arrondissementDessine(d.slug)?.contour ?? null)
        : null,
  });
}

export function pointsDeLaCarte(site: DonneesDuSite) {
  const parId = new Map(site.divisions.map((d) => [d.id, d]));
  return ecolesGeoJSON(site.ecoles, (e) => {
    const d = parId.get(e.divisionId);
    return d ? (cheminDeDivision(d, parId)[0] ?? null) : null;
  });
}

export function donneesDeLaCarte(site: DonneesDuSite) {
  const zones = zonesDeLaCarte(site);
  const ecoles = pointsDeLaCarte(site);
  return { zones, ecoles, cadre: cadreParDefaut(zones.features, ecoles.features) };
}

/** Un rectangle : assez pour cadrer la carte sur un lieu dont on ne garde que l'étendue. */
export function contourDeLEtendue([o, s, e, n]: Fenetre): MultiPolygone {
  return [
    [
      [
        [o, s],
        [e, s],
        [e, n],
        [o, n],
        [o, s],
      ],
    ],
  ];
}

/**
 * Ces divisions, lues sans leurs contours, avec ceux du fichier des zones de la construction (ticket 316) : assez pour cadrer la
 * carte, sans relire des milliers de points à chaque visite. Seule l'étendue est gardée : un rectangle la dit en entier. Un contour
 * ne change que par une migration, donc avec une construction ; les écoles et l'état des zones, eux, viennent de la base.
 */
export function avecContoursConstruits(
  divisions: readonly DivisionPublique[],
  zones: readonly FeatureZone[],
): DivisionPublique[] {
  const etendues = new Map<string, MultiPolygone>();
  for (const { geometry: g, properties } of zones) {
    const boite = g.type === 'MultiPolygon' ? boiteDes(g.coordinates.flat(2)) : null;
    if (!boite) continue;
    etendues.set(properties.lien, contourDeLEtendue(boite));
  }
  const parId = new Map(divisions.map((d) => [d.id, d]));
  return divisions.map((d) => ({
    ...d,
    contour: d.contour ?? etendues.get(lienDivision(cheminDeDivision(d, parId))) ?? null,
  }));
}

/**
 * L'arrondissement de Pointe-Noire que montre le repli de la carte (le dessin de l'accueil, ticket 42) : celui qui a le plus
 * d'écoles sur la carte. Rien quand aucun arrondissement dessiné n'est ouvert : le repli est alors un simple texte.
 */
export function arrondissementDuRepli(site: {
  divisions: readonly DivisionPublique[];
  ecoles: readonly EcolePubliee[];
}) {
  const ouverts = site.divisions
    .filter(
      (d) => d.niveau === 3 && d.ouverte && d.adresse.join('/').startsWith('congo/pointe-noire/'),
    )
    .map((d) => ({ slug: d.slug }));
  const dePointeNoire = site.ecoles.filter((e) =>
    e.adresse.join('/').startsWith('congo/pointe-noire/'),
  );
  const tete = arrondissementDeLApercu(ouverts, vuesSurPlace(dePointeNoire));
  return {
    tete,
    ecoles: tete ? dePointeNoire.filter((e) => e.arrondissement === tete.slug) : [],
  };
}
