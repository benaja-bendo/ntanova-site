/**
 * L'espace école (lot 1 SaaS, ticket 254, troisième étape) : l'invitation nominative, la connexion, l'acceptation et la
 * lecture des mandats. TypeScript pur : les règles que l'écran applique avant d'appeler la base, et les contrats des deux
 * côtés (le compte de l'école, l'administration). C'est la base qui décide (`supabase/schema.md`, « Les mandats d'école ») :
 * rien ici n'ouvre un droit.
 *
 * Le jeton d'invitation voyage dans le FRAGMENT de l'adresse (`/mon-ecole/#invitation=…`) : un navigateur n'envoie jamais
 * le fragment au serveur, ni dans une requête, ni dans un en-tête `Referer`. L'écran le lit une fois, le retire de
 * l'adresse et ne le garde qu'en mémoire.
 */
import type { PortSession, Utilisateur } from './ports';
import type { PortVitrineEcole } from './vitrine-ecole';
import { niveauxEnMots } from './ligne-ecole';
import type { Valeur } from './listes';

/** `public.role_ecole` (P11 : seuls les libellés changeront). */
export type RoleEcole = 'responsable' | 'tient_la_page';
/** `public.statut_mandat` : un mandat retiré ne se lit plus côté école. */
export type StatutMandat = 'actif' | 'suspendu' | 'retire';
export type StatutInvitation = 'en_attente' | 'acceptee' | 'annulee' | 'expiree' | 'refusee';
/** `public.canal_verification` (P12). */
export type CanalVerification = 'appel' | 'sur_place' | 'ecrit' | 'autre';
/** Les gestes que `school_membership_allows` connaît. `engager_frais` reste fermé (P10). */
export type GesteEcole =
  'proposer_site' | 'proposer_commun' | 'autoriser_contact' | 'engager_frais';

export const ROLES_ECOLE: readonly RoleEcole[] = ['responsable', 'tient_la_page'];
export const CANAUX_VERIFICATION: readonly CanalVerification[] = [
  'appel',
  'sur_place',
  'ecrit',
  'autre',
];
export const GESTES_ECOLE: readonly GesteEcole[] = [
  'proposer_site',
  'proposer_commun',
  'autoriser_contact',
  'engager_frais',
];

export const libelleRoleEcole: Record<RoleEcole, string> = {
  responsable: 'Responsable',
  tient_la_page: 'Tient la page',
};
export const libelleCanal: Record<CanalVerification, string> = {
  appel: 'Appel à l’établissement',
  sur_place: 'Rencontre sur place',
  ecrit: 'Désignation écrite vérifiée',
  autre: 'Autre',
};
export const libelleGeste: Record<GesteEcole, string> = {
  proposer_site: 'Proposer une correction de la page du site',
  proposer_commun: 'Proposer une correction commune à l’établissement (le mot de la direction)',
  autoriser_contact: 'Autoriser, corriger ou retirer le numéro public du site',
  engager_frais: 'Engager l’école sur les frais',
};

/** Un mandat ouvert du compte connecté (`my_school_memberships`), aux noms d'aujourd'hui. */
export interface MandatEcole {
  id: string;
  etablissementId: string;
  etablissement: string;
  /** Nul : portée établissement (tous ses sites). */
  siteId: string | null;
  site: string | null;
  role: RoleEcole;
  statut: 'actif' | 'suspendu';
  accordeLe: string;
  /** Délégation explicite pour autoriser/retirer le numéro public (rôle `tient_la_page` ; un responsable l'a par son rôle). */
  delegationContact?: boolean;
}

/** Ce qu'un mandat permet à cet instant, relu par la base pour un site donné. */
export type Permissions = Record<GesteEcole, boolean>;

/** Le résultat d'une acceptation : le mandat ouvert (ou déjà ouvert par la même personne : la base rejoue). */
export interface MandatAccepte {
  mandatId: string;
  etablissementId: string;
  siteId: string | null;
  role: RoleEcole;
}

/**
 * Pourquoi une invitation n'ouvre rien, dans les termes de l'écran. La base distingue plus de cas qu'elle n'en dit par
 * ses codes ; l'écran n'en dit pas plus, pour ne rien apprendre à qui tient un lien transféré.
 * - `inconnue` : aucun lien de ce nom (`PT404`), ou un lien mal recopié ;
 * - `close` : expirée, annulée ou dont le site n'est plus actif (`PT410`) ;
 * - `autre_compte` : envoyée à une autre adresse, déjà servie, ou une adresse de connexion non confirmée (`42501`) ;
 * - `suspendu` : le même mandat existe déjà, suspendu par NTanova (`PT409`) ;
 * - `acceptee` : refuser une invitation déjà acceptée par ce compte (`PT409` au refus) : on quitte l'école (lot B).
 */
export type RefusInvitation = 'inconnue' | 'close' | 'autre_compte' | 'suspendu' | 'acceptee';

export class ErreurInvitation extends Error {
  override name = 'ErreurInvitation';
  refus: RefusInvitation;
  constructor(refus: RefusInvitation) {
    super(refus);
    this.refus = refus;
  }
}

/**
 * Le refus d'une invitation selon le code de la base ; `null` : ce n'est pas un refus (réseau, panne). `geste` : au refus
 * (lot B), `PT409` veut dire « déjà acceptée par vous ».
 */
export function refusSelonCode(
  code: string | undefined,
  geste: 'accepter' | 'refuser' = 'accepter',
): RefusInvitation | null {
  if (geste === 'refuser' && code === 'PT409') return 'acceptee';
  switch (code) {
    case 'PT404':
      return 'inconnue';
    case 'PT410':
      return 'close';
    case '42501':
      return 'autre_compte';
    case 'PT409':
      return 'suspendu';
    default:
      return null;
  }
}

const JETON = /^[0-9a-f]{64}$/;
const CLE_FRAGMENT = 'invitation';

/**
 * Le jeton d'invitation porté par le fragment de l'adresse (`#invitation=<64 signes>`). Rend `null` sans fragment ;
 * `'invalide'` pour un fragment d'invitation mal formé (un lien coupé par une messagerie, par exemple).
 */
export function lireJetonDuFragment(fragment: string): string | 'invalide' | null {
  const brut = fragment.startsWith('#') ? fragment.slice(1) : fragment;
  if (!brut) return null;
  const valeur = new URLSearchParams(brut).get(CLE_FRAGMENT);
  if (valeur === null) return null;
  const jeton = valeur.trim().toLowerCase();
  return JETON.test(jeton) ? jeton : 'invalide';
}

/** Le lien que l'administration remet à la personne invitée : le jeton dans le fragment, jamais dans le chemin ni la requête. */
export function lienInvitation(origine: string, jeton: string): string {
  if (!JETON.test(jeton)) throw new Error('Jeton d’invitation mal formé.');
  return `${new URL('/mon-ecole/', origine).href}#${CLE_FRAGMENT}=${jeton}`;
}

/** Une école de la personne et ses accès ouverts (actifs ou suspendus) : ce que « Quitter cette école » retire en une fois. */
export interface EcoleDesMandats {
  etablissementId: string;
  etablissement: string;
  mandats: MandatEcole[];
}

/** Les mandats regroupés par établissement, dans l'ordre de leur première ouverture. */
export function ecolesDesMandats(mandats: readonly MandatEcole[]): EcoleDesMandats[] {
  const ecoles = new Map<string, EcoleDesMandats>();
  for (const m of mandats) {
    const e = ecoles.get(m.etablissementId);
    if (e) e.mandats.push(m);
    else
      ecoles.set(m.etablissementId, {
        etablissementId: m.etablissementId,
        etablissement: m.etablissement,
        mandats: [m],
      });
  }
  return [...ecoles.values()];
}

/** Ce que « Quitter cette école » a fait (`leave_school`) : rejoué, il rend `dejaParti`. */
export interface DepartEcole {
  etablissement: string;
  accesFermes: number;
  dejaParti: boolean;
}

/** Le départ refusé parce que ce compte n'a, ou n'a plus, aucun accès à cette école (`PT404`). */
export class ErreurDepart extends Error {
  override name = 'ErreurDepart';
}

// Le nom d'un site, lisible ------------------------------------------------------------------------------------------

/** Le libellé d'un site sans nom (ticket 291). */
export const SITE_SANS_NOM = 'Site sans nom';

/**
 * Le nom d'un site tel qu'il s'écrit, ou rien quand il manque. Un site sans libellé arrive vide de l'adaptateur, qui lit
 * `campus_label` (`nomDuSiteLu`, `20261208100000_libelle_du_site.sql`) : sa forme ne décide jamais (« annexe » est un nom).
 */
export function nomHumainDuSite(brut: string | null | undefined): string | null {
  return brut?.trim() || null;
}

/** « Site Plateau » ; un nom qui commence déjà par « Site » reste tel quel (jamais « Site Site ») ; sans nom, « Site sans nom ». */
export function siteEnMots(brut: string | null | undefined): string {
  const nom = nomHumainDuSite(brut);
  if (!nom) return SITE_SANS_NOM;
  return /^site(?![\p{L}\p{N}])/iu.test(nom) ? nom : `Site ${nom}`;
}

/** Le nom court d'un site dans une énumération (« Paraîtra sur : Plateau, Site sans nom »). */
export const nomCourtDuSite = (brut: string | null | undefined) =>
  nomHumainDuSite(brut) ?? SITE_SANS_NOM;

const sansAccent = (t: string) => t.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
/** Un nom de site qui nomme un cycle (« Site Lycée », « Primaire ») : il peut contredire les niveaux lus. */
const NOMME_UN_CYCLE =
  /(^|[^\p{L}])(creches?|garderies?|maternelles?|primaires?|colleges?|lycees?|techniques?|professionnel(le)?s?|superieurs?)(?![\p{L}])/u;

/**
 * Les cycles d'un site en mots (« Maternelle et primaire »), lus sur la page publiée de CE site. Rien quand ils manquent,
 * ni quand le nom du site nomme lui-même un cycle : « Site Lycée · De la maternelle au lycée » se contredit, et l'écran
 * ne choisit pas entre le nom et la donnée (ticket 291).
 */
export function cyclesDuSite(
  brut: string | null | undefined,
  niveaux: readonly Valeur<'niveau'>[] | null | undefined,
): string | null {
  if (!niveaux?.length) return null;
  const nom = nomHumainDuSite(brut);
  if (nom && NOMME_UN_CYCLE.test(sansAccent(nom))) return null;
  return niveauxEnMots(niveaux) || null;
}

/** « Lycée X · Centre » ou « Lycée X · tout l’établissement » ; un site sans nom : « Lycée X · Site sans nom ». */
export function perimetreDuMandat(
  m: Pick<MandatEcole, 'etablissement' | 'siteId' | 'site'>,
): string {
  return m.siteId
    ? `${m.etablissement} · ${nomCourtDuSite(m.site)}`
    : `${m.etablissement} · tout l’établissement`;
}

/**
 * Ce qu'un accès permet et ne permet pas, selon sa portée (ticket 291, planche `Cn-compte-ecole-tel`). La base reste juge
 * (`school_membership_allows`, relu par « Ce que cet accès permet ») : ces phrases ne font que dire la règle en clair.
 */
export function porteeDuMandat(m: Pick<MandatEcole, 'siteId' | 'site'>): {
  portee: string;
  permet: string[];
  nePermetPas: string[];
} {
  const communs = [
    'Publier sans relecture : NTanova relit chaque correction avant qu’elle paraisse',
    'Modifier d’ici les frais, la présentation ou les photos : écrivez à NTanova',
  ];
  if (m.siteId)
    return {
      portee: `Ce site seulement : ${siteEnMots(m.site)}`,
      permet: [
        'Proposer une correction des horaires, des équipements et des services de ce site',
        'Lire le mot de la direction',
      ],
      nePermetPas: [
        'Proposer le mot de la direction, commun à tout l’établissement',
        'Agir sur les autres sites de l’établissement',
        ...communs,
      ],
    };
  return {
    portee: 'Tout l’établissement : chacun de ses sites',
    permet: [
      'Proposer une correction des horaires, des équipements et des services de chaque site',
      'Proposer le mot de la direction, commun à tout l’établissement',
    ],
    nePermetPas: communs,
  };
}

/** Une clé stable d'un mandat tel qu'il est lu : un changement de statut ou de périmètre change la clé. */
const cleMandat = (m: MandatEcole) => `${m.id}:${m.statut}`;

/**
 * Ce qui a changé entre deux lectures des mandats (une relecture au retour sur l'écran) : les mandats disparus (retirés,
 * ou dont le site a changé d'établissement) et ceux qui ont changé de statut. L'écran le dit à la personne.
 */
export function changementsDesMandats(
  avant: readonly MandatEcole[],
  apres: readonly MandatEcole[],
): { finis: MandatEcole[]; suspendus: MandatEcole[]; retablis: MandatEcole[] } {
  const ids = new Map(apres.map((m) => [m.id, m]));
  const cles = new Set(apres.map(cleMandat));
  const finis = avant.filter((m) => !ids.has(m.id));
  const changes = avant.filter((m) => ids.has(m.id) && !cles.has(cleMandat(m)));
  return {
    finis,
    suspendus: changes.filter((m) => ids.get(m.id)?.statut === 'suspendu'),
    retablis: changes.filter((m) => ids.get(m.id)?.statut === 'actif'),
  };
}

/** Une invitation en attente à l'adresse confirmée du compte connecté (`my_school_invitations`), aux noms d'aujourd'hui. */
export interface InvitationRecue {
  id: string;
  etablissementId: string;
  etablissement: string;
  /** Nul : portée établissement (tous ses sites). */
  siteId: string | null;
  site: string | null;
  role: RoleEcole;
  creeeLe: string;
  expireLe: string;
}

/** Ce qu'un lien à jeton montre avant « Accepter » (`preview_school_invitation`). */
export interface ApercuInvitation {
  id: string;
  etablissement: string;
  site: string | null;
  role: RoleEcole;
  expireLe: string;
  /** Déjà acceptée par ce compte : il n'y a plus rien à accepter. */
  dejaAcceptee: boolean;
}

/** Un statut relais lu sur le compte connecté (`public.relais.statut`), ou `null` pour un profil neutre. */
export type StatutRelaisCompte = 'en_attente' | 'actif' | 'suspendu';

/** Ce que l'écran « Mon compte » lit du serveur pour la personne connectée. */
export interface ResumeCompte {
  /** Nom d'affichage (`public.profiles.display_name`) ; jamais un droit. */
  nom: string;
  /** Statut relais si le compte a une ligne dans `public.relais`, sinon `null`. */
  relais: StatutRelaisCompte | null;
  /** Vrai si le compte figure dans `prive.admins` (l'accès admin demande toujours `/admin/` et la double vérification). */
  admin: boolean;
  /** La création du profil (`public.profiles.created_at`), si elle est lue ; jamais une preuve. */
  creeLe: string | null;
}

/** Le nom affiché (`profiles_display_name`) : 80 caractères au plus, après le nettoyage que fait la base. */
export const NOM_AFFICHE_MAX = 80;

/** Le nom tel que la base l'écrira (`profiles_avant_ecriture`) : contrôles et suites d'espaces ramenés à un espace. */
export function nettoyerNom(brut: string): string {
  // eslint-disable-next-line no-control-regex
  return brut.replace(/[\u0000-\u001f\u007f\s]+/g, ' ').trim();
}

/** Pourquoi le nom ne part pas, ou `null`. Vide refusé : la personne efface autrement que par un nom blanc. */
export function erreurNom(brut: string): string | null {
  const nom = nettoyerNom(brut);
  if (!nom) return 'Écrivez le nom à afficher.';
  if ([...nom].length > NOM_AFFICHE_MAX)
    return `Le nom compte ${NOM_AFFICHE_MAX} caractères au plus.`;
  return null;
}

/**
 * Les initiales du rond (option A de la proposition « Mon profil ») : la première lettre des deux premiers mots du nom,
 * sinon de l'adresse ; « ? » faute de mieux. Le rond est décoratif : le nom est toujours écrit à côté.
 */
export function initiales(nom: string, email: string | null): string {
  const lettres = (t: string) =>
    t
      .split(/[\s'’.\-_@]+/u)
      .map((m) => [...m].find((c) => /\p{L}|\p{N}/u.test(c)))
      .filter((c): c is string => Boolean(c));
  const duNom = lettres(nettoyerNom(nom));
  const source = duNom.length ? duNom : lettres((email ?? '').split('@')[0] ?? '');
  return source.slice(0, 2).join('').toLocaleUpperCase('fr-FR') || '?';
}

/**
 * Après « Accepter » (revue du fondateur, 03/12) : l'entrée de « Mes espaces » qui prend le focus. Seule une entrée qui
 * vient d'apparaître compte : le site de l'invitation, sinon le premier site nouveau de son école. `null` : rien de nouveau
 * (site déjà géré, lecture en panne), le titre de la section prend le focus.
 */
export function siteOuvertParLInvitation(
  apres: readonly { siteId: string; etablissementId: string }[],
  avant: ReadonlySet<string>,
  invitation: { etablissementId: string; siteId: string | null },
): string | null {
  const nouveaux = apres.filter((s) => !avant.has(s.siteId));
  return (
    nouveaux.find((s) => invitation.siteId !== null && s.siteId === invitation.siteId)?.siteId ??
    nouveaux.find((s) => s.etablissementId === invitation.etablissementId)?.siteId ??
    null
  );
}

/**
 * Le port du compte et de l'espace école. Sa session vit dans cet onglet seulement (`sessionStorage`, jamais en stockage
 * persistant ni IndexedDB) : elle survit à l'actualisation (F5) et au passage entre « Mon compte » et « Mon école », mais ne se partage pas
 * avec un autre onglet et s'efface à la fermeture de l'onglet/navigateur ou à la déconnexion (même hors ligne). Il ne touche
 * jamais la session ni les fiches de l'espace relais (IndexedDB). Lot 2 SaaS : il porte aussi la page de l'école (`PortVitrineEcole`).
 */
export interface PortEspaceEcole extends PortVitrineEcole {
  /** La session, au format des autres espaces (le bouton de connexion la reçoit). `utilisateur` lit la mémoire. */
  session: PortSession;
  /** Le compte en mémoire, sans appel réseau. */
  compte(): Utilisateur | null;
  /** Restaure la session déjà présente dans cet onglet (`sessionStorage`), ou `null` si aucune. */
  restaurer(): Promise<Utilisateur | null>;
  /** Appelé quand la session prend fin sans geste de l'écran (jeton expiré, session close par le serveur). */
  surFinDeSession(rappel: () => void): () => void;
  /** Oublie la session de cet onglet sans appel réseau (un autre compte s'est connecté ailleurs, ou fermeture d'onglet). */
  oublier(): void;
  /** `GET` profil neutre et statuts réels du compte connecté. */
  monCompte(): Promise<ResumeCompte>;
  /**
   * `PATCH /compte/profil` (`update profiles set display_name`, son seul profil, droit par colonne) : rend le nom tel que la
   * base l'a écrit. Lève `ErreurReseau` sans réseau, `ErreurSession` sans session.
   */
  changerNom(nom: string): Promise<string>;
  /**
   * `POST /relais/candidature` (`apply_as_relay`) : le compte connecté demande à devenir relais, par son seul geste
   * (lot A, 03/12). Rejouable : un double appui ou un relais existant ne crée rien de plus et rend le statut actuel.
   */
  devenirRelais(): Promise<StatutRelaisCompte>;
  /** `POST /ecole/invitations/accepter` : consomme l'invitation et ouvre le mandat. Lève `ErreurInvitation`. */
  accepterInvitation(jeton: string): Promise<MandatAccepte>;
  /** `GET /ecole/invitations` : les invitations en attente à l'adresse confirmée du compte connecté. */
  mesInvitations(): Promise<InvitationRecue[]>;
  /** `GET /ecole/invitations/apercu` (jeton dans le corps) : ce que l'invitation ouvrirait. Lève `ErreurInvitation`. */
  apercuInvitation(jeton: string): Promise<ApercuInvitation>;
  /** `POST /ecole/invitations/{id}/accepter` : les mêmes refus que le lien. Lève `ErreurInvitation`. */
  accepterMonInvitation(invitationId: string): Promise<MandatAccepte>;
  /**
   * `POST /ecole/invitations/{id}/refuser` (lot B) : le destinataire clôt l'invitation, sans justification. Rejouable. Lève
   * `ErreurInvitation` (`acceptee` si ce compte l'a déjà acceptée).
   */
  refuserMonInvitation(invitationId: string): Promise<void>;
  /** `POST /ecole/invitations/refuser` (jeton dans le corps) : le même refus, depuis le lien de secours. */
  refuserInvitation(jeton: string): Promise<void>;
  /**
   * `POST /ecole/etablissements/{id}/quitter` (lot B) : retire tous les accès ouverts de ce compte dans l'établissement,
   * suspendus compris. Rejouable. Lève `ErreurDepart` si le compte n'y a aucun accès.
   */
  quitterEcole(etablissementId: string): Promise<DepartEcole>;
  /** `GET /ecole/mandats` */
  mesMandats(): Promise<MandatEcole[]>;
  /** `GET /ecole/sites/{site}/permissions` : relu à chaque appel. */
  permissions(siteId: string): Promise<Permissions>;
}

// --- L'administration ----------------------------------------------------------------------------------------------------

/** L'état du courrier d'une invitation (`prive.school_invitation_mails`). */
export type EtatCourrier = 'a_envoyer' | 'en_cours' | 'envoyee' | 'echec' | 'sans_objet';
/** Les codes du service, jamais le texte du serveur de courrier. */
export type CodeCourrier =
  | 'connexion'
  | 'authentification'
  | 'refus_temporaire'
  | 'refus_definitif'
  | 'delai'
  | 'configuration';

export interface CourrierInvitationAdmin {
  etat: EtatCourrier;
  demandeLe: string;
  partiLe: string | null;
  erreur: CodeCourrier | null;
  essais: number;
  origine: string;
}

export interface InvitationAdmin {
  /** Nul : invitation d'avant la file des courriers ; aucun courrier n'est parti. */
  courrier?: CourrierInvitationAdmin | null;
  id: string;
  email: string;
  siteId: string | null;
  site: string | null;
  role: RoleEcole;
  statut: StatutInvitation;
  /** En attente mais échue : elle ne s'accepte plus. */
  echue: boolean;
  creeeLe: string;
  expireLe: string;
  canal: CanalVerification;
  verifieeLe: string;
  fonction: string;
  accepteeLe: string | null;
  mandatId: string | null;
  fermeeLe: string | null;
  motifFermeture: string | null;
  /** Délégation explicite pour le numéro public (rôle `tient_la_page`). */
  delegationContact?: boolean;
  /** Délégation P10 explicite pour les frais (rôle `tient_la_page`). */
  delegationFrais?: boolean;
}

/** Les quatre états que l'administration distingue, plus les fins d'une invitation. */
export type EtapeInvitation =
  'creee' | 'pris_en_charge' | 'parti' | 'echec' | 'acceptee' | 'annulee' | 'expiree' | 'refusee';

export const libelleEtape: Record<EtapeInvitation, string> = {
  creee: 'Invitation créée, aucun courrier',
  pris_en_charge: 'Envoi pris en charge',
  parti: 'Courrier parti',
  echec: 'Envoi échoué',
  acceptee: 'Invitation acceptée',
  annulee: 'Invitation annulée',
  expiree: 'Invitation expirée',
  refusee: 'Refusée par le destinataire',
};

/** Pourquoi un envoi a échoué, en mots : l'adresse, ou le service (à revoir côté NTanova). */
export const libelleCodeCourrier: Record<CodeCourrier, string> = {
  refus_definitif: 'le serveur de courrier refuse cette adresse : la vérifier avec l’établissement',
  refus_temporaire: 'le serveur de courrier a demandé de réessayer plus tard',
  connexion: 'le serveur de courrier ne répondait pas',
  delai: 'le serveur de courrier a mis trop de temps',
  authentification: 'la boîte d’envoi de NTanova a refusé ses identifiants',
  configuration: 'le service de courrier est mal réglé',
};

/** L'étape d'une invitation, telle que l'administration la lit : son état d'abord, puis celui de son courrier. */
export function etapeDeLInvitation(
  i: Pick<InvitationAdmin, 'statut' | 'echue' | 'courrier'>,
): EtapeInvitation {
  if (i.statut === 'acceptee') return 'acceptee';
  if (i.statut === 'annulee') return 'annulee';
  if (i.statut === 'refusee') return 'refusee';
  if (i.statut === 'expiree' || i.echue) return 'expiree';
  switch (i.courrier?.etat) {
    case 'a_envoyer':
    case 'en_cours':
      return 'pris_en_charge';
    case 'envoyee':
      return 'parti';
    case 'echec':
      return 'echec';
    default:
      return 'creee';
  }
}

/** Une invitation en attente dont le courrier n'est pas en route : l'administration peut (r)envoyer. */
export const peutRelancer = (i: Pick<InvitationAdmin, 'statut' | 'echue' | 'courrier'>): boolean =>
  ['creee', 'parti', 'echec'].includes(etapeDeLInvitation(i));

export interface MandatAdmin {
  id: string;
  compteId: string;
  /** Le nom d'affichage du profil, s'il est connu. */
  nom: string | null;
  /** L'adresse de l'invitation acceptée ; nulle pour un mandat rouvert après une restauration. */
  email: string | null;
  siteId: string | null;
  site: string | null;
  role: RoleEcole;
  statut: StatutMandat;
  accordeLe: string;
  /** Délégation explicite pour le numéro public (rôle `tient_la_page`). */
  delegationContact?: boolean;
  /** Délégation P10 explicite pour les frais (rôle `tient_la_page`). */
  delegationFrais?: boolean;
}

export interface EvenementMandat {
  le: string;
  action:
    | 'invitation_creee'
    | 'invitation_acceptee'
    | 'invitation_annulee'
    | 'invitation_expiree'
    | 'invitation_refusee'
    | 'mandat_ouvert'
    | 'mandat_suspendu'
    | 'mandat_retabli'
    | 'mandat_retire'
    | 'mandat_quitte'
    | 'delegation_contact_accordee'
    | 'delegation_contact_retiree'
    | 'delegation_frais_accordee'
    | 'delegation_frais_retiree'
    | 'ecole_a_reprendre'
    | 'ecole_reprise';
  compte: string | null;
  etablissement: string;
  site: string | null;
  role: RoleEcole;
  motif: string | null;
}

export const libelleEvenement: Record<EvenementMandat['action'], string> = {
  invitation_creee: 'Invitation créée',
  invitation_acceptee: 'Invitation acceptée',
  invitation_annulee: 'Invitation annulée',
  invitation_expiree: 'Invitation expirée',
  mandat_ouvert: 'Accès ouvert',
  mandat_suspendu: 'Accès suspendu',
  mandat_retabli: 'Accès rétabli',
  mandat_retire: 'Accès retiré',
  invitation_refusee: 'Refusée par le destinataire',
  mandat_quitte: 'Accès quitté par la personne',
  delegation_contact_accordee: 'Délégation numéro public accordée',
  delegation_contact_retiree: 'Délégation numéro public retirée',
  delegation_frais_accordee: 'Délégation frais (P10) accordée',
  delegation_frais_retiree: 'Délégation frais (P10) retirée',
  ecole_a_reprendre: 'École à reprendre : le dernier responsable est parti',
  ecole_reprise: 'École reprise',
};

/** Une école dont le dernier responsable est parti de lui-même (lot B) : NTanova vérifie le prochain contact. */
export interface EcoleAReprendre {
  etablissementId: string;
  etablissement: string;
  /** Un site actif de l'établissement, pour ouvrir sa fiche ; nul s'il n'en reste aucun. */
  siteId: string | null;
  signaleeLe: string;
  /** Le nom du profil parti en dernier, s'il est connu. */
  partiPar: string | null;
}

export interface SaisieInvitation {
  etablissementId: string;
  /** Vide : portée établissement, choisie explicitement (`portee`). */
  siteId: string;
  portee: 'site' | 'etablissement' | '';
  role: RoleEcole | '';
  email: string;
  canal: CanalVerification | '';
  /** `AAAA-MM-JJ`, jour de la vérification ; jamais pré-rempli. */
  verifieeLe: string;
  fonction: string;
  note: string;
  jours: string;
  /** Délégation explicite pour autoriser/retirer le numéro public (rôle `tient_la_page` seulement). */
  delegationContact?: boolean;
}

export const saisieInvitationVide = (etablissementId: string): SaisieInvitation => ({
  etablissementId,
  siteId: '',
  portee: '',
  role: '',
  email: '',
  canal: '',
  verifieeLe: '',
  fonction: '',
  note: '',
  jours: '7',
  delegationContact: false,
});

const ADRESSE = /^[^@\s]+@[^@\s]+\.[^@\s]+$/;

/** Les mêmes règles que `invite_school_member`, dites avant l'appel. `aujourdhui` : `AAAA-MM-JJ`. */
export function erreursInvitation(s: SaisieInvitation, aujourdhui: string): Record<string, string> {
  const e: Record<string, string> = {};
  const email = s.email.trim().toLowerCase();
  if (!email) e['email'] = 'L’adresse de connexion de la personne.';
  else if (email.length > 254 || !ADRESSE.test(email)) e['email'] = 'Adresse invalide.';
  if (!s.role) e['role'] = 'Choisir le rôle.';
  if (!s.portee) e['portee'] = 'Choisir la portée : un site, ou tout l’établissement.';
  else if (s.portee === 'site' && !s.siteId) e['portee'] = 'Choisir le site.';
  if (s.role === 'tient_la_page' && s.portee === 'etablissement')
    e['portee'] = 'Tenir la page se fait sur un site : choisir lequel.';
  if (!s.canal) e['canal'] = 'Dire comment la désignation a été vérifiée.';
  if (s.canal === 'autre' && s.note.trim().length < 3) e['note'] = 'Décrire le canal.';
  if (s.note.trim().length > 500) e['note'] = '500 caractères au plus.';
  if (!/^\d{4}-\d{2}-\d{2}$/.test(s.verifieeLe)) e['verifieeLe'] = 'Le jour de la vérification.';
  else if (s.verifieeLe > aujourdhui) e['verifieeLe'] = 'Pas dans le futur.';
  const fonction = s.fonction.trim();
  if (fonction.length < 2 || fonction.length > 80)
    e['fonction'] = 'La fonction de la personne (2 à 80 caractères).';
  const jours = Number(s.jours);
  if (!Number.isInteger(jours) || jours < 1 || jours > 30) e['jours'] = 'De 1 à 30 jours.';
  return e;
}

/**
 * Le moment de la vérification à partir de son jour (`AAAA-MM-JJ`) : midi au Congo (UTC+1), ramené à maintenant si midi
 * n'est pas encore passé ce jour-là. La base refuse une vérification datée dans le futur.
 */
export function momentDeVerification(jour: string, maintenant = new Date()): string {
  const midi = new Date(`${jour}T11:00:00.000Z`);
  return (midi > maintenant ? maintenant : midi).toISOString();
}

/** L'invitation créée : le jeton n'est rendu qu'une fois, l'écran le montre une fois. */
export interface InvitationCreee {
  invitationId: string;
  jeton: string;
  expireLe: string;
}

/** Les gestes de l'administration sur les mandats (garde `exiger_admin_session`, donc `aal2` quand le MFA est exigé). */
export interface PortMandatsAdmin {
  /** `GET /admin/etablissements/{id}/invitations` */
  invitationsDeLEtablissement(etablissementId: string): Promise<InvitationAdmin[]>;
  /** `GET /admin/etablissements/{id}/mandats` : ouverts et retirés. */
  mandatsDeLEtablissement(etablissementId: string): Promise<MandatAdmin[]>;
  /** `GET /admin/etablissements/{id}/mandats/historique` */
  historiqueDesMandats(etablissementId: string): Promise<EvenementMandat[]>;
  /** `POST /admin/invitations` : `origine` est celle que le courrier citera (essai ou production), contrôlée par la base. */
  inviterUnePersonne(saisie: SaisieInvitation, origine?: string): Promise<InvitationCreee>;
  /** `POST /admin/invitations/{id}/courrier` : renvoie le courrier, sans toucher à l'invitation ni au mandat. */
  relancerCourrier(invitationId: string, origine?: string): Promise<void>;
  /** `POST /admin/invitations/{id}/annuler` */
  annulerInvitation(invitationId: string, motif: string): Promise<void>;
  /** `GET /admin/ecoles-a-reprendre` (lot B) : toutes, ou celle d'un établissement. */
  ecolesAReprendre(etablissementId?: string): Promise<EcoleAReprendre[]>;
  /** `POST /admin/etablissements/{id}/reprise` : NTanova a repris l'école autrement qu'en invitant, avec une note. */
  noterReprise(etablissementId: string, note: string): Promise<void>;
  /** `POST /admin/mandats/{id}/{geste}` : vaut dès l'appel suivant du compte, session ouverte comprise. */
  changerMandat(
    mandatId: string,
    geste: 'suspendre' | 'retablir' | 'retirer',
    motif: string,
  ): Promise<void>;
  /** `POST /admin/mandats/{id}/delegation-contact` : accorde ou retire la délégation explicite sur le numéro public. */
  changerDelegationContact(mandatId: string, autorise: boolean, motif: string): Promise<void>;
  /** `POST /admin/mandats/{id}/delegation-frais` : accorde ou retire la délégation P10 explicite sur les frais. */
  changerDelegationFrais?(mandatId: string, autorise: boolean, motif: string): Promise<void>;
}
