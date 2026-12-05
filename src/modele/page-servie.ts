/**
 * Lot C1 de « Mon école », reprise du 05/12 : ce que la page SERVIE d'un site montre aux familles, pour les deux rubriques
 * à circuit (horaires, équipements et services). TypeScript pur.
 *
 * Trois valeurs ne se confondent pas : la valeur servie (la fiche construite, que lisent les familles), la valeur au
 * catalogue (la projection publique, que la prochaine construction reprendra) et la correction acceptée. La fiche construite
 * porte ses valeurs dans deux attributs (`data-horaires-servis`, `data-equipements-servis`) ; « Ma page » lit la fiche à son
 * adresse publique, sur le même site web, et ne dit « Sur votre page » que d'une valeur lue là.
 */
import { listes } from './listes';

export const ATTRIBUT_HORAIRES_SERVIS = 'data-horaires-servis';
export const ATTRIBUT_EQUIPEMENTS_SERVIS = 'data-equipements-servis';
/** Lot C2-a (ticket 288) : le mot de la direction que la fiche montre (encodé ; vide : elle n'en montre pas). */
export const ATTRIBUT_MOT_SERVI = 'data-mot-servi';

/** Une ligne d'équipement servie : la clé, le nom d'un « autre », l'état. */
export interface LigneServie {
  cle: (typeof listes.equipment_key)[number];
  nom: string | null;
  etat: (typeof listes.equipment_state)[number];
}

export interface ValeursServies {
  horaires: (typeof listes.study_shift)[number][];
  equipements: LigneServie[];
  /** Lot C2-a : le mot de la direction affiché ; nul : la fiche n'en montre pas ; absent : la fiche ne le dit pas
   *  (construction d'avant ce lot). */
  mot?: string | null;
}

/** `absente` : l'adresse publique ne sert pas encore de fiche (site publié depuis la dernière construction). */
export type PageServie = ({ etat: 'lue' } & ValeursServies) | { etat: 'absente' };

// Un nom libre dans un attribut : rien qui demande un échappement HTML, rien qui coupe la liste.
const encoder = (n: string) =>
  encodeURIComponent(n).replace(
    /[!'()*~]/g,
    (c) => `%${c.charCodeAt(0).toString(16).toUpperCase()}`,
  );

/** La valeur de `data-horaires-servis` : les horaires du site, séparés par une espace. */
export function encoderHorairesServis(horaires: readonly string[] | null | undefined): string {
  return (horaires ?? []).join(' ');
}

/** La valeur de `data-equipements-servis` : `cle:etat` (et `:nom` pour un « autre »), séparés par une espace. */
export function encoderEquipementsServis(
  equipements:
    readonly { cle: string; etat: string; precision?: string | null }[] | null | undefined,
): string {
  return (equipements ?? [])
    .map((q) =>
      [q.cle, q.etat, q.cle === 'autre' && q.precision ? encoder(q.precision) : null]
        .filter((x) => x !== null)
        .join(':'),
    )
    .join(' ');
}

/** La valeur de `data-mot-servi` : le mot affiché, encodé ; vide quand la fiche n'en montre pas. */
export function encoderMotServi(texte: string | null | undefined): string {
  return texte ? encoder(texte) : '';
}

// Un attribut vide est écrit sans valeur par Astro (`data-horaires-servis`, sans `=""`) : il vaut la chaîne vide.
const occurrences = (html: string, attribut: string) =>
  [...html.matchAll(new RegExp(`\\s${attribut}(?:="([^"]*)")?(?=[\\s/>])`, 'g'))].map(
    (m) => m[1] ?? '',
  );

const unSeul = (html: string, attribut: string): string | null => {
  const vues = new Set(occurrences(html, attribut));
  if (vues.size !== 1) return null;
  const [v] = vues;
  return v ?? null;
};

/**
 * Les valeurs que porte une fiche servie ; `null` : rien de sûr (construction d'avant ce lot, deux valeurs différentes,
 * un mot inconnu). Une liste vide se lit : la fiche n'en dit rien.
 */
export function lireValeursServies(html: string): ValeursServies | null {
  const h = unSeul(html, ATTRIBUT_HORAIRES_SERVIS);
  const q = unSeul(html, ATTRIBUT_EQUIPEMENTS_SERVIS);
  if (h === null || q === null) return null;
  const horaires: ValeursServies['horaires'] = [];
  for (const mot of h.split(' ').filter(Boolean)) {
    if (!(listes.study_shift as readonly string[]).includes(mot)) return null;
    horaires.push(mot as ValeursServies['horaires'][number]);
  }
  const equipements: LigneServie[] = [];
  for (const mot of q.split(' ').filter(Boolean)) {
    const [cle, etat, nom, ...reste] = mot.split(':');
    if (
      reste.length ||
      !(listes.equipment_key as readonly string[]).includes(cle ?? '') ||
      !(listes.equipment_state as readonly string[]).includes(etat ?? '')
    )
      return null;
    let nomLu: string | null = null;
    if (nom !== undefined) {
      try {
        nomLu = decodeURIComponent(nom);
      } catch {
        return null;
      }
    }
    equipements.push({
      cle: cle as LigneServie['cle'],
      etat: etat as LigneServie['etat'],
      nom: cle === 'autre' ? nomLu : null,
    });
  }
  const valeurs: ValeursServies = { horaires, equipements };
  if (occurrences(html, ATTRIBUT_MOT_SERVI).length > 0) {
    const m = unSeul(html, ATTRIBUT_MOT_SERVI);
    if (m === null) return null;
    try {
      valeurs.mot = m === '' ? null : decodeURIComponent(m);
    } catch {
      return null;
    }
  }
  return valeurs;
}

/** Le chemin vers lequel renvoie la page courte `/ecoles/<numéro>/` (son `meta refresh`) ; `null` : ce n'en est pas une. */
export function cheminDuRenvoi(html: string): string | null {
  const m = /<meta http-equiv="refresh" content="0; url=(\/ecoles\/[a-z0-9-]+\/)"/.exec(html);
  return m?.[1] ?? null;
}
