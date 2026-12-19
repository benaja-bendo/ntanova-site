import { dateDeclareeValide, jourDuCongo } from '@/domain/date-declaration';
import { listes, type Valeur } from '@/domain/listes';
export const libelleEquipement: Record<Valeur<'equipment_key'>, string> = {
  electricite: 'Électricité',
  eau: 'Eau',
  cantine: 'Cantine',
  transport: 'Transport scolaire',
  bibliotheque: 'Bibliothèque',
  informatique: 'Salle informatique',
  terrain_sport: 'Terrain de sport',
  cloture: 'Clôture',
  autre: 'Autre équipement',
  toilettes: 'Toilettes',
};
export const libelleEtatEquipement: Record<Valeur<'equipment_state'>, string> = {
  present: 'Présent',
  absent: 'Absent selon l’école',
  non_precise: 'Non précisé',
};
export interface EquipementASaisir {
  cle: Valeur<'equipment_key'>;
  precision: string | null;
  etat: Valeur<'equipment_state'>;
  source: Valeur<'fact_source'>;
  constateLe: string;
  note: string | null;
}
export interface Equipement extends EquipementASaisir {
  id: string;
}
export interface SaisieEquipement {
  cle: string;
  precision: string;
  etat: string;
  source: string;
  constateLe: string;
  note: string;
  confirme: boolean;
}
export const saisieEquipementVide = (): SaisieEquipement => ({
  cle: '',
  precision: '',
  etat: '',
  source: '',
  constateLe: '',
  note: '',
  confirme: false,
});
export const saisieDeEquipement = (e: Equipement): SaisieEquipement => ({
  ...e,
  precision: e.precision ?? '',
  note: e.note ?? '',
  confirme: false,
});
/**
 * Ce que le terrain peut affirmer (base du 13/11, M2, règle de `campus_facts` et de `set_school_fact`) : « vu » pour tout
 * équipement ; « absent » seulement pour la clôture, qui se voit de la rue. Les autres absences restent des déclarations
 * de l'école. Avant le 13/11, le code limitait le terrain à la clôture, au terrain de sport et à « autre ».
 */
export function constatDuTerrainPermis(cle: string, etat: string): boolean {
  return etat === 'present' || (etat === 'absent' && cle === 'cloture');
}
export function lireEquipement(
  s: SaisieEquipement,
  aujourdHui = jourDuCongo(),
): { equipement: EquipementASaisir | null; erreur: string | null } {
  let erreur: string | null = null;
  if (!listes.equipment_key.includes(s.cle as Valeur<'equipment_key'>))
    erreur = 'Choisis l’équipement concerné.';
  else if (s.cle === 'autre' && !s.precision.trim()) erreur = 'Précise cet autre équipement.';
  else if (
    !listes.equipment_state.includes(s.etat as Valeur<'equipment_state'>) ||
    !listes.fact_source.includes(s.source as Valeur<'fact_source'>)
  )
    erreur = 'Indique l’état et la source de cette information.';
  else if (s.source === 'terrain' && !constatDuTerrainPermis(s.cle, s.etat))
    erreur =
      'Le terrain dit ce qu’il a vu. Une absence ne se dit que pour la clôture ; les autres sont déclarées par l’école.';
  else if (!dateDeclareeValide(s.constateLe, aujourdHui))
    erreur = 'Indique la date réelle de déclaration ou d’observation, pas une date future.';
  else if (!s.confirme)
    erreur = 'Confirme la provenance de cette information avant de l’enregistrer.';
  else if (s.precision.trim().length > 80 || s.note.trim().length > 300)
    erreur = 'Raccourcis le nom ou la précision de cet équipement.';
  return {
    erreur,
    equipement: erreur
      ? null
      : {
          cle: s.cle as Valeur<'equipment_key'>,
          precision: s.cle === 'autre' ? s.precision.trim() : null,
          etat: s.etat as Valeur<'equipment_state'>,
          source: s.source as Valeur<'fact_source'>,
          constateLe: s.constateLe,
          note: s.note.trim() || null,
        },
  };
}
export const nomEquipement = (e: Pick<EquipementASaisir, 'cle' | 'precision'>): string =>
  e.cle === 'autre'
    ? (e.precision ?? libelleEquipement.autre)
    : (libelleEquipement[e.cle] ?? 'Équipement à préciser');
/** Ticket 207 (A26) : le nom d'un équipement dans une phrase (« clôture, électricité ») ; un « autre » garde son libellé saisi. */
export const nomEquipementCourt = (e: Pick<EquipementASaisir, 'cle' | 'precision'>): string =>
  e.cle === 'autre' && e.precision ? e.precision : nomEquipement(e).toLocaleLowerCase('fr');
export function etatPublicEquipement(e: { source: string; etat: string }): string {
  if (e.source === 'terrain')
    return e.etat === 'present' ? 'Observé sur place' : 'Constat à préciser';
  if (e.source !== 'ecole') return 'Source non précisée';
  return e.etat === 'present'
    ? 'Présence déclarée par l’école'
    : e.etat === 'absent'
      ? 'Absence déclarée par l’école'
      : e.etat === 'non_precise'
        ? 'Non précisé par l’école'
        : 'État non précisé';
}

/**
 * Les équipements d'une fiche publique, rangés par ce qu'on en sait : même état, même source, même date (ticket 148). Chaque
 * groupe garde sa source et sa date ; rien ne se fusionne entre « observé » et « déclaré », ni entre deux dates.
 */
export function groupesEquipementsPublics<
  E extends Pick<Equipement, 'source' | 'etat' | 'constateLe'>,
>(equipements: readonly E[]): { source: string; etat: string; constateLe: string; liste: E[] }[] {
  const groupes = new Map<
    string,
    { source: string; etat: string; constateLe: string; liste: E[] }
  >();
  for (const e of equipements) {
    const cle = `${e.source}|${e.etat}|${e.constateLe}`;
    const groupe = groupes.get(cle) ?? {
      source: e.source,
      etat: e.etat,
      constateLe: e.constateLe,
      liste: [],
    };
    groupe.liste.push(e);
    groupes.set(cle, groupe);
  }
  return [...groupes.values()];
}
