/**
 * Les lieux que leur adresse ne désigne pas, dans la publication ciblée (ticket 316, essai). Rien n'empêche une ville de s'appeler
 * `400001` ou `ecole-exemple-400001` : son adresse serait alors le lien court ou la fiche d'une école, et l'y envoyer tromperait la
 * famille. `index` s'écrit comme le dossier au-dessus, et deux lieux peuvent demander la même adresse. Pur.
 *
 * Deux lieux se comparent sur toute la géographie connue, jamais sur les seuls lieux qui ont une page en ce moment : publier ou
 * retirer une école ne fait pas passer un lien partagé d'une ville à son homonyme.
 */
import { PREMIERS_ARRONDISSEMENTS } from './adresses-ecoles';
import {
  construireArbre,
  lienDivision,
  parNom,
  type ArbrePublic,
  type EcoleRangee,
  type PageDivision,
} from './geo-divisions';
import type { DivisionPublique } from './ports';
import { demandeDe } from './publication';

/** Le Worker reconnaît-il ce lieu à son adresse, et rien d'autre ? */
function designeParSonAdresse({ chemin }: PageDivision<EcoleRangee>): boolean {
  const lien = lienDivision(chemin);
  const demande = demandeDe(lien);
  return demande.genre === 'lieu' && demande.canonique === lien;
}

/** Une ville, un arrondissement ou un quartier sans page : aucun lien « les écoles de… » n'y mène. Jamais sur le site statique. */
export const lieuIsole = ({ chemin, division }: PageDivision): boolean =>
  chemin.length === 0 && division.niveau > 1;

/**
 * Un quartier du nom de son arrondissement, parmi d'autres : sa page serait celle de l'arrondissement, qui le contient. Ce n'est pas un
 * homonyme : l'adresse reste au plus large.
 */
const dansSonHomonyme = ({ chemin, parent }: PageDivision<EcoleRangee>): boolean =>
  chemin.length > 0 && parent !== null && lienDivision(chemin) === lienDivision(parent.chemin);

/** Qui demande chaque adresse, par identifiant : celle d'aujourd'hui et celles d'avant, page ou non en ce moment. */
function demandes(divisions: readonly DivisionPublique[]) {
  const actuelles = new Map<string, Set<string>>();
  const anciennes = new Map<string, Set<string>>();
  const ajouter = (par: Map<string, Set<string>>, adresse: string, { division }: PageDivision) =>
    par.set(adresse, (par.get(adresse) ?? new Set()).add(division.id));
  // Toutes ouvertes : chacune a sa page.
  const connus = construireArbre(
    divisions.map((d) => ({ ...d, ouverte: true })),
    [],
  );
  for (const p of connus.tous) {
    if (dansSonHomonyme(p)) continue;
    ajouter(actuelles, p.chemin.join('/'), p);
    ajouter(anciennes, p.adresse.join('/'), p);
  }
  for (const a of PREMIERS_ARRONDISSEMENTS) {
    const p = connus.parAdresse.get(`congo/pointe-noire/${a}`);
    if (p) for (const adresse of [a, `${a}/carte`]) ajouter(anciennes, adresse, p);
  }
  return { actuelles, anciennes };
}

/**
 * Un tel lieu n'a pas de page, comme un département : son `chemin` est vide, et ce qu'il contient remonte d'un rang. Aucun lien n'y
 * mène, aucune école ne se perd, et les lieux qu'il contient gardent leur adresse. Il cède aussi son adresse à l'ancien lien d'un autre
 * lieu, déjà partagé. Change les pages de l'arbre, qui vient d'être construit.
 */
export function isolerLesLieuxAmbigus<E extends EcoleRangee>(
  arbre: ArbrePublic<E>,
  divisions: readonly DivisionPublique[],
): ArbrePublic<E> {
  const { actuelles, anciennes } = demandes(divisions);
  const ambigu = (p: PageDivision<E>): boolean => {
    const adresse = p.chemin.join('/');
    const par = [...(actuelles.get(adresse) ?? []), ...(anciennes.get(adresse) ?? [])];
    return !designeParSonAdresse(p) || new Set(par).size > 1;
  };
  const contenus = new Set(arbre.tous.filter(dansSonHomonyme));
  const tous = arbre.tous.filter((p) => !contenus.has(p));
  const ambigus = tous.filter((p) => p.chemin.length > 0 && ambigu(p));
  const remonter = (p: PageDivision<E>) => {
    for (const enfant of p.enfants) enfant.parent = p.parent;
    if (!p.parent) return;
    p.parent.enfants = p.parent.enfants.flatMap((x) => (x === p ? p.enfants : [x]));
    p.parent.ecoles = [...p.parent.ecoles, ...p.ecoles].sort(parNom);
  };
  // Du plus fin au plus large : chacun se fond dans celui qui le contient. Puis l'inverse (`tous`) : le parent d'un lieu ambigu est
  // déjà celui où il faut remonter.
  for (const p of [...contenus].reverse()) remonter(p);
  for (const p of ambigus) {
    p.chemin = [];
    remonter(p);
  }
  const hote = (p: PageDivision<E>): PageDivision<E> =>
    contenus.has(p) && p.parent ? hote(p.parent) : p;
  const partagees = new Set([...anciennes].filter(([, par]) => par.size > 1).map(([a]) => a));
  return {
    racines: arbre.racines,
    tous,
    parId: new Map([...arbre.parId].map(([id, p]) => [id, hote(p)])),
    parAdresse: new Map(
      tous.map((p) => {
        const ancienne = p.adresse.join('/');
        return [partagees.has(ancienne) ? p.chemin.join('/') : ancienne, p];
      }),
    ),
    partagees,
  };
}
