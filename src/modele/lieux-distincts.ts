/**
 * Les lieux que leur adresse ne désigne pas, dans la publication ciblée (ticket 316, essai). Rien n'empêche une ville de s'appeler
 * `400001` ou `ecole-exemple-400001` : son adresse serait alors le lien court ou la fiche d'une école, et l'y envoyer tromperait la
 * famille. `index` s'écrit comme le dossier au-dessus, et deux lieux peuvent demander la même adresse. Pur.
 */
import { lienDivision, parNom, type ArbrePublic, type PageDivision } from './geo-divisions';
import { demandeDe } from './publication';

/** Le Worker reconnaît-il ce lieu à son adresse, et rien d'autre ? */
function designeParSonAdresse({ chemin }: PageDivision): boolean {
  const lien = lienDivision(chemin);
  const demande = demandeDe(lien);
  return demande.genre === 'lieu' && demande.canonique === lien;
}

/** Une ville, un arrondissement ou un quartier sans page : aucun lien « les écoles de… » n'y mène. Jamais sur le site statique. */
export const lieuIsole = ({ chemin, division }: PageDivision): boolean =>
  chemin.length === 0 && division.niveau > 1;

/**
 * Un tel lieu n'a pas de page, comme un département : son `chemin` est vide, et ce qu'il contient remonte d'un rang. Aucun lien n'y
 * mène, aucune école ne se perd, et les lieux qu'il contient gardent leur adresse. Change l'arbre, qui vient d'être construit.
 */
export function isolerLesLieuxAmbigus(arbre: ArbrePublic): ArbrePublic {
  const demandes = new Map<string, number>();
  for (const { chemin } of arbre.tous)
    demandes.set(lienDivision(chemin), (demandes.get(lienDivision(chemin)) ?? 0) + 1);
  const ambigus = arbre.tous.filter(
    (p) =>
      p.chemin.length > 0 &&
      (!designeParSonAdresse(p) || demandes.get(lienDivision(p.chemin))! > 1),
  );
  // Du plus large au plus fin (`tous`) : le parent d'un lieu ambigu est déjà celui où il faut remonter.
  for (const p of ambigus) {
    p.chemin = [];
    for (const enfant of p.enfants) enfant.parent = p.parent;
    if (!p.parent) continue;
    p.parent.enfants = p.parent.enfants.flatMap((x) => (x === p ? p.enfants : [x]));
    p.parent.ecoles = [...p.parent.ecoles, ...p.ecoles].sort(parNom);
  }
  return arbre;
}
