/** Les mots affichés pour chaque valeur des listes fermées (src/modele/listes.ts). */
import type { Valeur } from '@/domain/listes';

/** Dans l'ordre de l'écran Ajouter 2/3 : de la crèche au supérieur, la case de sortie en dernier. */
export const libelleNiveau: Record<Valeur<'niveau'>, string> = {
  creche: 'Crèche ou garderie',
  maternelle: 'Maternelle',
  primaire: 'Primaire',
  college: 'Collège',
  lycee: 'Lycée',
  technique: 'Technique ou professionnel',
  superieur: 'Supérieur',
  autre_formation: 'Autre formation',
};

/** Dans l'ordre de l'écran Ajouter 2/3 : les deux cases de sortie en dernier. */
export const libelleTypeEcole: Record<Valeur<'type_ecole'>, string> = {
  privee: 'Privée',
  publique: 'Publique',
  confessionnelle: 'Confessionnelle',
  communautaire: 'Communautaire',
  autre: 'Autre',
  non_indique: 'Pas indiqué',
};

/**
 * Un type qui dit quelque chose au visiteur. « Pas indiqué » (rien n'est écrit) et « Autre »
 * (c'est écrit, mais ça ne rentre dans aucune case) ne s'écrivent pas sur la fiche : ils
 * rejoignent « Pas encore sur la fiche ».
 */
export function typeInformatif(type: Valeur<'type_ecole'>): boolean {
  return type !== 'non_indique' && type !== 'autre';
}

/** L'intitulé du document officiel d'une école ou d'une filière (ticket 148). */
export const libelleGenreAgrement: Record<Valeur<'accreditation_kind'>, string> = {
  agrement: 'Agrément',
  autorisation_ouverture: 'Autorisation d’ouverture',
  reconnaissance: 'Reconnaissance',
  autre: 'Autre intitulé',
};

export const libelleFonction: Record<Valeur<'fonction_direction'>, string> = {
  promoteur: 'Promoteur ou promotrice',
  directeur_general: 'Directeur général (DG)',
  directeur: 'Directeur ou directrice',
  gestionnaire_comptable: 'Gestionnaire ou comptable',
  secretariat: 'Secrétariat',
  autre: 'Autre',
  enseignant: 'Enseignant ou enseignante',
};

/** La forme courte, pour « Contact : confirmé · promoteur ». */
export const libelleFonctionCourt: Record<Valeur<'fonction_direction'>, string> = {
  promoteur: 'promoteur',
  directeur_general: 'DG',
  directeur: 'directeur',
  gestionnaire_comptable: 'gestionnaire',
  secretariat: 'secrétariat',
  autre: 'autre fonction',
  enseignant: 'enseignant',
};

export const libelleDirection: Record<Valeur<'direction_vue'>, string> = {
  vue: 'Oui',
  absente: 'Personne',
  refus: 'Refus',
};

export const libelleStatutReleve: Record<Valeur<'statut_releve'>, string> = {
  a_valider: 'À valider par NTanova',
  a_corriger: 'À corriger',
  accepte: 'Acceptée',
  refuse: 'Refusée',
};

export const libelleMotif: Record<Valeur<'motif_decision'>, string> = {
  photo_floue: 'La photo est floue.',
  // Une ancienne demande : le lot n'est plus une limite, mais la position reste à reprendre.
  hors_lot: "La position est à reprendre devant l'entrée.",
  doublon: "L'école est déjà relevée.",
  enfant_sur_photo: 'Un enfant est sur la photo.',
  autre: 'Une information est à revoir.',
  position_imprecise: "La position n'est pas celle de l'entrée.",
};

/** Les motifs que l'administration propose, dans cet ordre. `hors_lot` n'y est plus : il ne sert qu'à relire. */
export const motifsProposes: Valeur<'motif_decision'>[] = [
  'photo_floue',
  'position_imprecise',
  'doublon',
  'enfant_sur_photo',
  'autre',
];

/**
 * D'où vient une fiche publiée (ticket #99, décisions du fondateur du 03/11) : confirmée par la
 * direction (l'accord daté), vue sur place par un relais, ou ajoutée par NTanova (aucun relais n'est
 * passé). « Vue sur place » se lit sur la date du relevé (`surveyed_at`), que seule l'acceptation d'un
 * relevé pose : une fiche sans cette date n'est jamais dite vue sur place. Les deux preuves ne se
 * fusionnent pas : la fiche les écrit l'une après l'autre ; une liste n'en montre qu'une, la plus forte.
 */
export type Provenance = 'verifiee' | 'relevee' | 'ajoutee' | 'declaree';

export function provenanceDe(e: {
  origine?: string;
  etat: Valeur<'etat_ecole'>;
  releveeLe: string | null;
  situeeLe: string | null;
}): Provenance {
  if (e.etat === 'verifiee') return 'verifiee';
  if (e.releveeLe !== null) return 'relevee';
  return e.origine === 'school' ? 'declaree' : 'ajoutee';
}

export const libelleProvenance: Record<Provenance, string> = {
  verifiee: 'Confirmée par la direction',
  relevee: 'Vue sur place',
  ajoutee: 'Ajoutée par NTanova',
  declaree: 'Déclarée par l’école',
};

// Le catalogue universel : formations, photos, origine, divisions ------------------------------

/** Les séries du baccalauréat. « f » et « g » : l'enseigne ne dit pas la variante. */
export const libelleSerie: Record<Valeur<'bac_track'>, string> = {
  a: 'Série A',
  c: 'Série C',
  d: 'Série D',
  e: 'Série E',
  f: 'Série F',
  f1: 'Série F1',
  f2: 'Série F2',
  f3: 'Série F3',
  f4: 'Série F4',
  g: 'Série G',
  g1: 'Série G1',
  g2: 'Série G2',
  g3: 'Série G3',
  h: 'Série H',
  autre: 'Autre série',
};

export const libelleDiplome: Record<Valeur<'diploma_kind'>, string> = {
  cepe: 'CEPE',
  bepc: 'BEPC',
  bac: 'Baccalauréat',
  bt: 'BT',
  bts: 'BTS',
  licence: 'Licence',
  master: 'Master',
  doctorat: 'Doctorat',
  cap: 'CAP',
  certificat: 'Certificat',
  autre: 'Autre diplôme',
  ingenieur: 'Diplôme d’ingénieur',
  bachelor: 'Bachelor',
  dut: 'DUT',
  cqp: 'CQP',
};

export const libelleRythme: Record<Valeur<'study_rhythm'>, string> = {
  jour: 'Cours du jour',
  soir: 'Cours du soir',
  weekend: 'Cours du week-end',
};

/** v2 (13/11) : le moment des cours d'un site, dit par l'école (« Le matin »). */
export const libelleHoraire: Record<Valeur<'study_shift'>, string> = {
  matin: 'Le matin',
  apres_midi: 'L’après-midi',
  journee: 'Toute la journée',
  soir: 'Le soir',
};

/** v2 (13/11) : la langue d'enseignement d'un site. */
export const libelleLangue: Record<Valeur<'teaching_language'>, string> = {
  francais: 'Français',
  anglais: 'Anglais',
  lingala: 'Lingala',
  kituba: 'Kituba',
  autre: 'Autre langue',
};

/** v2 (13/11) : ce que montre une image publique d'une école. */
export const libelleSujetMedia: Record<Valeur<'media_subject'>, string> = {
  logo: 'Logo',
  enseigne: 'Enseigne',
  portail: 'Portail',
  batiment: 'Bâtiment',
  cour: 'Cour',
  salle: 'Salle',
  terrain: 'Terrain',
  activite: 'Activité',
  autre: 'Photo',
  prospectus: 'Prospectus',
};

/** v2 (13/11) : le genre d'une nouvelle. */
export const libelleGenreNouvelle: Record<Valeur<'post_kind'>, string> = {
  evenement: 'Événement',
  inscriptions: 'Inscriptions',
  vie_ecole: 'Vie de l’école',
  autre: 'Autre',
};

/** v2 (13/11) : comment une formation du supérieur choisit ses étudiants. */
export const libelleSelection: Record<Valeur<'selection_kind'>, string> = {
  dossier: 'Dossier',
  entretien: 'Entretien',
  dossier_entretien: 'Dossier et entretien',
  concours: 'Concours',
  autre: 'Autre sélection',
};

/** v2 (13/11) : les étapes du calendrier d'admission. */
export const libelleEtapeAdmission: Record<Valeur<'admission_step'>, string> = {
  dossiers: 'Dossiers',
  selection: 'Concours ou entretien',
  resultats: 'Résultats',
  rentree: 'Rentrée',
};

/** Ce que montre une photo, dans les mots du relais. */
export const libelleRolePhoto: Record<Valeur<'photo_role'>, string> = {
  signboard: "L'enseigne ou l'entrée",
  programs_board: 'Le panneau ou l’affiche des formations',
  brochure: 'Le prospectus remis par l’école',
  building: 'Une vue du bâtiment (sans enfant)',
  entrance: 'Le portail',
  courtyard: 'La cour, vide',
  room_empty: 'Une salle ou un équipement, vide',
  sports_ground: 'Le terrain de sport',
  enrollment_poster: 'L’affiche d’inscription',
};

/** Les trois usages des photos facultatives, dans les mots de l'écran Ajouter 1/3. */
export const libelleRolePhotoCourt: Record<Valeur<'photo_role'>, string> = {
  signboard: 'Enseigne ou entrée',
  programs_board: 'Panneau ou affiche des formations',
  brochure: "Prospectus remis par l'école",
  building: 'Autre vue du bâtiment (sans enfant)',
  entrance: 'Portail',
  courtyard: 'Cour (vide)',
  room_empty: 'Salle ou équipement (vide)',
  sports_ground: 'Terrain de sport',
  enrollment_poster: "Affiche d'inscription",
};

export const libelleOrigine: Record<Valeur<'origin_kind'>, string> = {
  field: 'Relevée par un relais',
  admin: 'Ajoutée par NTanova',
  import: 'Importée',
  school: 'Déclarée par l’école',
};

export const libelleGenreDivision: Record<Valeur<'geo_kind'>, string> = {
  country: 'Pays',
  department: 'Département',
  region: 'Région',
  city: 'Ville',
  commune: 'Commune',
  district: 'District',
  arrondissement: 'Arrondissement',
  quarter: 'Quartier',
  zone: 'Zone',
};

export const libelleTypeMission: Record<Valeur<'mission_kind'>, string> = {
  verify: 'Vérifier l’école sur place',
  locate: 'Situer l’école (prendre sa position)',
  complete: 'Compléter la fiche',
};

/** Lot 1 du site public (15/11) : les places qu'une école annonce pour une classe. */
export const libelleEtatPlaces: Record<Valeur<'opening_state'>, string> = {
  disponibles: 'Places disponibles',
  peu: 'Peu de places',
  complet: 'Complet',
  autre: 'Autre',
};

/** Lot 1 du site public (15/11) : l'effectif d'une classe, en tranches, jamais le nombre exact. */
export const libelleTrancheEffectif: Record<Valeur<'class_size_band'>, string> = {
  moins_de_20: 'Moins de 20 élèves',
  '20_a_34': '20 à 34 élèves',
  '35_a_49': '35 à 49 élèves',
  '50_et_plus': '50 élèves et plus',
  autre: 'Autre',
};

/** Lot 1 du site public (15/11) : les trois profils du test d'orientation, et la case de sortie. */
export const libelleProfilOrientation: Record<Valeur<'orientation_profile'>, string> = {
  bepc: 'En 3e, ou j’ai le BEPC',
  bac: 'Au lycée, ou j’ai le bac',
  adulte: 'Je travaille, je veux me former',
  autre: 'Autre',
};
