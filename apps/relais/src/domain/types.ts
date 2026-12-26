/**
 * Les types que l'espace relais échange avec le serveur : ce qu'il lit (profil, secteur, relevés, paie) et ce qu'il envoie
 * (relevés, photos, contacts, erreurs). Du TypeScript pur : aucun appel réseau, aucun composant.
 * Les contrats (les opérations) sont dans `src/api/contrats.ts`, les erreurs dans `./erreurs.ts`.
 */
import type { Point, MultiPolygone } from '@/domain/geo';
import type { LuSur } from '@/domain/contacts';
import type { Valeur } from '@/domain/listes';

/** La réponse à un envoi : un second envoi du même identifiant répond « déjà reçu ». */
export type Reponse = 'recu' | 'deja_recu';

export interface Utilisateur {
  id: string;
  email: string | null;
}

/**
 * Le compte connecté, vu de l'espace relais. `sans_candidature` (lot 1 SaaS, ticket 254) : un compte qui n'est pas
 * relais. Il le devient en le demandant (`devenirRelais`), puis NTanova l'active ; un compte n'est plus relais d'office.
 */
export interface Profil {
  id: string;
  prenom: string;
  statut: Valeur<'statut_relais'> | 'sans_candidature';
  lotId: string | null;
}

export interface Lot {
  id: string;
  nom: string;
  essai: boolean;
  aRendreLe: string | null;
  /** Le contour du lot, ou celui de son arrondissement quand le lot le couvre en entier. */
  contour: MultiPolygone | null;
}

/**
 * Une école déjà connue autour du lot : son nom et sa position, rien d'autre. Le téléphone la garde pour prévenir
 * d'un doublon à moins de 40 m, même sans réseau. `genre` : un campus connu, ou un relevé pas encore accepté.
 */
export interface EcoleProche extends Point {
  id: string;
  nom: string;
  genre?: 'campus' | 'releve';
  /** v2 (13/11) : le sigle, l'école (institution) et son nombre de sites, pour « Déjà sur NTanova ? ». */
  sigle?: string | null;
  institutionId?: string | null;
  sites?: number;
  /**
   * Lot F (13/11) : le chemin de la vignette publique de l'école (jamais une photo privée), pour « Vous la reconnaissez ? ».
   * Le téléphone garde le chemin, jamais l'image : elle se charge seulement quand il capte.
   */
  vignette?: string | null;
}

/** v2 (13/11) : la liste nationale légère des écoles, gardée par le téléphone pour « Même nom, ailleurs ». */
export interface EcoleDuPays {
  id: string;
  nom: string;
  sigle: string | null;
  ville: string | null;
  sites: number;
}

/** Une formation d'un établissement (série, filière) : lue sur l'enseigne ou cochée sur place par le relais. */
export interface FormationSaisie {
  cycle: Valeur<'niveau'>;
  titre: string;
  /** L'adresse du domaine (`informatique`, `gestion`, `btp`, `sante`…). */
  domaine: string | null;
  serie: Valeur<'bac_track'> | null;
  diplome: Valeur<'diploma_kind'> | null;
  rythmes: Valeur<'study_rhythm'>[];
  /** Le détail venu d'un import, avec le jour où l'école l'a dit. */
  dureeAnnees?: number | null | undefined;
  niveauDemande?: string | null | undefined;
  ditLe?: string | null | undefined;
}

/**
 * Ce que le relais relit de ses relevés : tout ce qu'ils contiennent (de quoi corriger sans tout ressaisir), jamais
 * le contact de la direction ni le chemin d'une photo.
 *
 * Les niveaux et le type sont dits tels que la base les a : une valeur que ce téléphone ne connaît pas encore est
 * possible, et la correction ne reprend que ce qu'il connaît. Le téléphone garde ces lignes : celles d'avant la
 * mise à jour n'ont pas les derniers champs, et se relisent avec des valeurs par défaut.
 */
export interface ReleveRecu {
  id: string;
  type: Valeur<'type_releve'>;
  nomEnseigne: string;
  prisLe: string;
  statut: Valeur<'statut_releve'>;
  motif: Valeur<'motif_decision'> | null;
  messageAuRelais: string | null;
  direction: Valeur<'direction_vue'> | null;
  ficheLiaisonRemise: boolean;
  repasser: string | null;
  contactConfirmeLe: string | null;
  contactFonction: Valeur<'fonction_direction'> | null;
  campusId: string | null;
  niveaux: string[];
  typeEcole: string;
  programme: string | null;
  /** Les séries ou filières lues sur l'enseigne, et si elles sont en photo. */
  programmesVus: string | null;
  programmesEnPhoto: boolean;
  /** Les séries et filières que le relais avait cochées. Absent d'une lecture d'avant le 09/11/2026 : lu comme une liste vide. */
  formationsVues?: FormationSaisie[];
  repere: string | null;
  numeroEnseigne: string | null;
  position: Point | null;
  precisionM: number | null;
  /** Les rôles des photos arrivées chez NTanova (jamais leur chemin). */
  photos: Valeur<'photo_role'>[];
  /** Celles que NTanova a retenues et que la page montre aujourd'hui. Absent d'une lecture d'avant : on ne sait pas. */
  photosSurLaPage?: Valeur<'photo_role'>[];
  /**
   * Le contact de la direction est arrivé chez NTanova (sans le lire). Il reste attaché à la fiche qui l'a reçu : une
   * correction n'a le sien que si le relais l'a redonné.
   */
  aContact: boolean;
  /**
   * La fiche que celle-ci corrige, quand c'en est une correction : de quoi suivre la chaîne jusqu'à la fiche qui porte
   * le contact (ticket #94). Absent des lignes gardées avant la mise à jour du téléphone.
   */
  corrigeReleveId?: string | null;
  /**
   * Lot F (13/11) : le numéro public de l'école quand sa page est en ligne (`/ecoles/<numéro>/`), sinon nul. Absent d'une
   * lecture d'avant la mise à jour : lu comme « pas en ligne ».
   */
  pageEnLigne?: number | null;
}

/**
 * Une photo que NTanova a reçue pour une fiche du relais, à relire (ticket #72). `url` est une adresse de lecture
 * temporaire (une heure) : elle ne se garde jamais, ni dans le téléphone ni dans la base.
 */
export interface PhotoRecue {
  id: string;
  role: Valeur<'photo_role'>;
  url: string;
}

/** Une photo prête à partir : déjà allégée (moins de 200 Ko, WebP ou JPEG), avec son identifiant créé sur le téléphone. */
export interface PhotoAEnvoyer {
  id: string;
  role: Valeur<'photo_role'>;
  contenu: ArrayBuffer | null;
  /** Une photo d'avant la version 5 de la base du téléphone, pas encore convertie. */
  blob?: Blob;
  mime: 'image/webp' | 'image/jpeg';
  octets: number;
  largeur: number;
  hauteur: number;
  prisLe: string;
  /** Lot I : « On y voit » (l'enseigne, le portail, le bâtiment). */
  onYVoit?: ('signboard' | 'entrance' | 'building')[];
}

/**
 * Une photo dont les octets sont déjà lus en mémoire : ce sont eux qui partent, jamais le fichier de la base du téléphone
 * (ticket #74 : un fichier relu dans IndexedDB et envoyé en multipart échoue sur iPhone, sans qu'une requête parte).
 */
export interface PhotoPrete extends PhotoAEnvoyer {
  contenu: ArrayBuffer;
}

export interface ReleveAEnvoyer {
  id: string;
  lotId: string | null;
  type: Valeur<'type_releve'>;
  corrigeReleveId: string | null;
  position: Point | null;
  precisionM: number | null;
  prisLe: string;
  reponseDoublon: Valeur<'reponse_doublon'> | null;
  doublonDe: string | null;
  nomEnseigne: string;
  niveaux: Valeur<'niveau'>[];
  typeEcole: Valeur<'type_ecole'>;
  /** Une ligne libre, facultative : « programme français-congolais, bilingue ». */
  programme: string | null;
  /** Les séries ou filières lues sur l'enseigne (lycée, technique, supérieur, autre formation). */
  programmesVus: string | null;
  /** Elles sont sur un panneau, une affiche ou un prospectus pris en photo. */
  programmesEnPhoto: boolean;
  /**
   * Les séries et filières cochées sur place (puces) : elles préremplissent « À valider », rien ne se publie seul.
   * Seulement celles d'un niveau coché qui en annonce.
   */
  formationsVues: FormationSaisie[];
  repere: string | null;
  numeroEnseigne: string | null;
  direction: Valeur<'direction_vue'> | null;
  repasser: string | null;
  /** v2 (13/11) : le sigle, la remarque du relais, le bonus (vu sur place, clôture), l'école dont c'est « un autre site ». */
  sigle?: string | null;
  remarque?: string | null;
  vusSurPlace?: Valeur<'equipment_key'>[];
  cloture?: 'oui' | 'non' | null;
  autreSiteDe?: string | null;
}

export interface ContactAEnvoyer {
  releveId: string;
  /**
   * L'identifiant de la personne, créé sur le téléphone, pour une personne en plus de la direction (ticket #96) :
   * l'envoi se rejoue sans doublon. Absent pour la direction, dont l'identifiant est le numéro de la fiche.
   */
  contactId?: string;
  /** « Autre : … » : de quoi il s'agit, quand la fonction est « autre ». */
  precisionFonction?: string | null;
  fonction: Valeur<'fonction_direction'> | null;
  nom: string | null;
  whatsapp: string | null;
  accord: boolean;
  accordLe: string | null;
  note: string | null;
}

export interface ErreurAEnvoyer {
  compteId?: string | null;
  id: string;
  survenueLe: string;
  ecran: string | null;
  code: string;
  detail: string | null;
  versionApp: string | null;
  appareil: string | null;
}

/**
 * Une école connue, confiée au relais pour qu'il la situe et la complète sur place.
 * Le type et les niveaux sont dits tels que la base les a : une valeur que ce téléphone ne
 * connaît pas encore est possible, et la contre-visite ne reprend que ce qu'il connaît.
 */
export interface EcoleACompleter {
  /** L'identifiant du campus. */
  id: string;
  nom: string;
  /** L'implantation (« Campus de Loandjili »), quand l'institution en a plusieurs. */
  etiquette?: string | null;
  quartier: string | null;
  typeEcole: string;
  niveaux: string[];
  programme: string | null;
  repere: string | null;
  numeroEnseigne: string | null;
  /** Ce que NTanova demande de vérifier. */
  note: string | null;
  /** Ce qu'on attend du relais : vérifier l'école, la situer, ou compléter sa fiche. */
  genre: Valeur<'mission_kind'>;
  /** La position que NTanova connaît de l'école, quand elle en a une. */
  position: Point | null;
  /** « relevee » ou « verifiee » : un relevé ne modifie plus une école vérifiée par la direction. */
  etatVerification: string;
  /** Les rôles des photos que NTanova a déjà de l'école (jamais leur chemin). */
  photos: Valeur<'photo_role'>[];
  /** Le contact de la direction est déjà confirmé. */
  contactConfirme: boolean;
  /**
   * v2 (13/11) : la mission elle-même, quand NTanova l'a écrite (« Compléter ») : son identifiant, ce qu'il faut faire et
   * pourquoi, la date limite, et le montant fixé par NTanova en la confiant. Absents d'une mission d'avant.
   */
  missionId?: string | null;
  tache?: string | null;
  raison?: string | null;
  avantLe?: string | null;
  paieXaf?: number | null;
  /** Lot I : quand NTanova l'a confiée (« Confiée par NTanova le … »). */
  confieeLe?: string | null;
}

/**
 * Une ligne de « Ma paie » : l'acquis du prochain vendredi, ou une semaine close. Le calcul est fait par la base (les
 * mêmes règles que l'administration) ; ici, rien que de l'affichage.
 */
export interface LigneDeMaPaie {
  /** Le vendredi de paie (AAAA-MM-JJ). */
  vendredi: string;
  /** `acquis` : pas encore clos ; `a_payer` : clos, pas encore payé ; `paye` : payé, avec la référence. */
  etat: 'acquis' | 'a_payer' | 'paye';
  fiches: number;
  contacts: number;
  /** 1 quand l'essai (trois fiches validées) est dû. */
  essais: number;
  /** v2 (13/11) : les missions faites, payées à leur montant (la fiche qui les ferme n'est pas payée en plus). */
  missions?: number;
  totalXaf: number;
  /**
   * Lot F (13/11) : une ligne par genre et par tarif (« 2 × 500 FCFA »), avec les fiches qu'elle paie. Absente d'une base
   * d'avant la migration M10, ou d'une paie gardée par le téléphone avant la mise à jour : l'écran dit alors les quantités.
   */
  lignes?: LigneDeFacture[];
  /** Fiches acceptées mais non payables (une école déjà relevée par un autre relais). */
  nonPayables: number;
  payeLe: string | null;
  reference: string | null;
  /**
   * 19/11 : sur la ligne de l'acquis seulement, le solde (gagné − reçu), les versements reçus (jamais les annulés) et les
   * fiches qu'ils couvrent, les plus anciennes d'abord. Absents d'une base d'avant la migration ou d'une paie gardée par le
   * téléphone avant la mise à jour : l'écran revient alors à l'acquis.
   */
  solde?: SoldeDuRelais;
}

/** Ce que NTanova doit au relais : tout ce qu'il a gagné, moins ce qu'il a reçu. */
export interface SoldeDuRelais {
  gagneXaf: number;
  recuXaf: number;
  resteXaf: number;
  versements: { verseLe: string; montantXaf: number; reference: string | null }[];
  /** Les fiches (relevés) couvertes par les versements. */
  fichesPayees: string[];
  /** Les gains ajoutés par NTanova pour un travail fait hors de l'application, avec leur motif. */
  gains?: { gagneLe: string; montantXaf: number; motif: string }[];
}

/** Une ligne de la paie : le genre, le tarif unitaire, la quantité, et les fiches qu'elle paie (aucune pour l'essai). */
export interface LigneDeFacture {
  genre: 'fiche' | 'mission' | 'contact' | 'essai';
  tarifXaf: number;
  nombre: number;
  fiches: string[];
}

/** La paie du relais connecté, en lecture seule : jamais le numéro Mobile Money, seulement si NTanova l'a. */
export interface MaPaie {
  /** L'acquis du prochain vendredi, toujours une ligne (même à zéro). */
  acquis: LigneDeMaPaie;
  /** Les semaines closes, la plus récente d'abord. */
  historique: LigneDeMaPaie[];
  /** NTanova a-t-elle le numéro Mobile Money du relais ? */
  numeroConnu: boolean;
}

// Les personnes à contacter (privées) -----------------------------------------------------------

/**
 * Une personne à contacter pour une fiche (ticket #96) : la direction, un secrétariat, un propriétaire, un enseignant…
 * Une fiche en a trois au plus. Privée : jamais publiée, jamais relue par le relais.
 */
export interface ContactDirection {
  /** L'identifiant de la personne. Pour celle d'un téléphone d'avant, c'est le numéro de sa fiche. */
  id: string;
  fonction: Valeur<'fonction_direction'> | null;
  /** « Autre : … » : de quoi il s'agit (propriétaire, enseignant…). Nul pour une autre fonction. */
  precisionFonction: string | null;
  /** Qui l'a notée : le relais sur place, ou l'administration (un numéro reçu par WhatsApp, par exemple). */
  source: 'relais' | 'administration';
  nom: string | null;
  whatsapp: string | null;
  accord: boolean;
  accordLe: string | null;
  note: string | null;
  recuLe: string;
  /**
   * La fiche qui porte ce contact : celle qu'on regarde, ou la fiche qu'elle corrige quand le contact est arrivé avec
   * elle (ticket #94). C'est de cette fiche-là que le contact s'efface.
   */
  releveId?: string;
}

/**
 * Une personne à contacter, vue depuis la fiche de l'école (16/11) : celles de toutes les fiches de relais du site
 * (d'origine, corrections, contre-visites) et celles que l'administration note sur le site. Privée.
 */
export interface ContactEcole extends Omit<ContactDirection, 'releveId'> {
  /** La fiche du relais qui l'a reçue ; nul pour une personne notée par l'administration sur le site. */
  releveId: string | null;
  /** Le jour de cette fiche (la prise de vue sur place). */
  releveLe: string | null;
  /** Le prénom du relais qui l'a rencontrée. */
  relais: string | null;
  /**
   * Ticket 205 (A8, A19) : une personne, ou le numéro de l'école lu sur un document (privé, sans accord de personne) ;
   * ticket 236 : son adresse e-mail, privée elle aussi.
   */
  genre?: 'personne' | 'numero_ecole' | 'email_ecole';
  luSur?: LuSur | null;
  email?: string | null;
  /** Le numéro est illisible en partie : la lecture est dans `note`. */
  illisible?: boolean;
}

/** Ce que l'administration saisit pour une personne qu'elle ajoute ou corrige. Le numéro est déjà au format de la base. */
export interface ContactASaisir {
  fonction: Valeur<'fonction_direction'> | null;
  precisionFonction: string | null;
  nom: string | null;
  whatsapp: string | null;
  accord: boolean;
  note: string | null;
}
