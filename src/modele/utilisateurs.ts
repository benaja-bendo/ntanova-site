/**
 * « Utilisateurs » dans l'administration (lot C des retours du 03/12/2026) : retrouver une personne par son nom ou son
 * adresse, et lire sur une seule fiche son compte, sa candidature relais et ses accès aux écoles.
 *
 * Une ligne par profil (compte NTanova), profil sans accès compris ; les droits sont réunis par identifiant de compte :
 * une personne relais et mandatée par deux écoles est UNE ligne. Recherche, filtre et pagination se font dans la base
 * (`admin_accounts`, `admin_account`), qui exige l'administration ET une session en `aal2` : données nominatives.
 * La recherche et les adresses restent dans l'écran (jamais dans l'adresse de la page ni dans un journal).
 */
import type { Valeur } from './listes';
import type { RoleEcole, StatutMandat } from './espace-ecole';
import { ErreurAcces, ErreurDecision, ErreurSecondFacteur } from './ports';

/** Les filtres de la liste. Une personne peut être dans plusieurs : relais actif ET avec école, par exemple. */
export const FILTRES_UTILISATEURS = [
  'sans_acces',
  'candidatures',
  'relais_actifs',
  'avec_ecole',
  'administration',
] as const;
export type FiltreUtilisateurs = (typeof FILTRES_UTILISATEURS)[number];

export const libelleFiltre: Record<FiltreUtilisateurs | 'tous', string> = {
  tous: 'Tous',
  sans_acces: 'Sans accès',
  candidatures: 'Candidatures relais',
  relais_actifs: 'Relais actifs',
  avec_ecole: 'Avec école',
  administration: 'Administration',
};

/**
 * D'où vient une inscription relais. `candidature` : la personne l'a demandée (« Devenir relais »), à une date connue.
 * `a_verifier` : inscrite à sa première connexion, avant que la candidature soit exigée (bascule du 02/12/2026 à 22 h 38
 * UTC) ; sa date ne dit pas qui a voulu le rôle.
 */
export type OrigineRelais = 'candidature' | 'a_verifier';

export interface LigneUtilisateur {
  id: string;
  /** Le nom d'affichage du profil, vide s'il n'en a pas. */
  nom: string;
  /** L'adresse de connexion, lue chez le serveur d'identité ; nulle si elle n'est pas connue. */
  email: string | null;
  admin: boolean;
  relais: Valeur<'statut_relais'> | null;
  /** Nul sans relais. */
  origine: OrigineRelais | null;
  /** Le prénom connu de l'espace relais, s'il diffère du nom. */
  prenomRelais: string | null;
  /** Les établissements où la personne a un accès ouvert (actif ou suspendu). */
  ecoles: number;
  /** Parmi eux, ceux où tous ses accès sont suspendus : aucune école active là. */
  ecolesSuspendues: number;
}

export interface PageUtilisateurs {
  /** Le nombre de personnes trouvées avec ce filtre. */
  total: number;
  /** Pour chaque filtre, le nombre de personnes trouvées par la même recherche. */
  compteurs: Record<FiltreUtilisateurs | 'tous', number>;
  lignes: LigneUtilisateur[];
}

export interface RechercheUtilisateurs {
  /** Un nom, un prénom ou une partie d'adresse ; vide : tout le monde. 120 caractères au plus. */
  texte: string;
  filtre: FiltreUtilisateurs | null;
  /** À partir de 0. */
  page: number;
}

export const TAILLE_PAGE_UTILISATEURS = 30;

export interface MandatDeLUtilisateur {
  id: string;
  etablissementId: string;
  etablissement: string;
  /** Nul : tout l'établissement. */
  siteId: string | null;
  site: string | null;
  role: RoleEcole;
  statut: StatutMandat;
  accordeLe: string;
  changeLe: string;
  retireLe: string | null;
  /** Le site à ouvrir dans « Écoles » pour gérer cet accès ; nul s'il n'en reste aucun. */
  siteAOuvrir: string | null;
}

export interface InvitationDeLUtilisateur {
  id: string;
  etablissementId: string;
  etablissement: string;
  siteId: string | null;
  site: string | null;
  role: RoleEcole;
  creeeLe: string;
  expireLe: string;
  echue: boolean;
  siteAOuvrir: string | null;
}

export interface RelaisDeLUtilisateur {
  statut: Valeur<'statut_relais'>;
  prenom: string;
  lotId: string | null;
  lot: string | null;
  /** La création de la ligne relais (à la première connexion, ou par la candidature). */
  inscritLe: string;
  /** La date du geste volontaire « Devenir relais » ; nulle : origine à vérifier. */
  candidatureLe: string | null;
  activeLe: string | null;
  /** Les relevés reçus de ce relais. */
  fiches: number;
}

export interface FicheUtilisateur {
  id: string;
  nom: string;
  email: string | null;
  /** La création du compte chez le serveur d'identité ; nulle si elle n'est pas connue. */
  compteCreeLe: string | null;
  derniereConnexion: string | null;
  admin: boolean;
  relais: RelaisDeLUtilisateur | null;
  /** Ouverts (actifs, suspendus) d'abord, puis retirés et quittés. */
  mandats: MandatDeLUtilisateur[];
  /** Les invitations en attente adressées à son adresse. */
  invitations: InvitationDeLUtilisateur[];
}

/** Les lectures de l'administration (`POST /admin/comptes/recherche`, `GET /admin/comptes/{id}`). */
export interface PortUtilisateursAdmin {
  /** Refusé sans second facteur vérifié dans cette session : `ErreurSecondFacteur`. */
  utilisateurs(recherche: RechercheUtilisateurs): Promise<PageUtilisateurs>;
  /** `ErreurIntrouvable` pour un compte inconnu ; `ErreurSecondFacteur` sans second facteur. */
  utilisateur(id: string): Promise<FicheUtilisateur>;
}

export const origineDuRelais = (r: Pick<RelaisDeLUtilisateur, 'candidatureLe'>): OrigineRelais =>
  r.candidatureLe ? 'candidature' : 'a_verifier';

/** La recherche telle qu'elle part : espaces réduits, 120 caractères au plus (la base refuse au-delà). */
export const texteCherche = (texte: string): string =>
  texte.trim().replace(/\s+/g, ' ').slice(0, 120);

/** Le nom à montrer : le nom d'affichage, sinon le prénom du relais, sinon rien de plus que « Sans nom ». */
export const nomAffiche = (u: { nom: string; prenomRelais?: string | null }): string =>
  u.nom.trim() || u.prenomRelais?.trim() || 'Sans nom';

export type PastilleAcces = {
  texte: string;
  ton: 'succes' | 'attention' | 'danger' | 'neutre';
};

const libelleStatutRelais: Record<Valeur<'statut_relais'>, string> = {
  actif: 'Relais actif',
  en_attente: 'Candidature relais',
  suspendu: 'Relais suspendu',
};

/** Ce qu'une ligne dit des accès d'une personne, dans l'ordre : administration, relais, écoles ; « Sans accès » sinon. */
export function pastillesAcces(
  u: Pick<LigneUtilisateur, 'admin' | 'relais' | 'origine' | 'ecoles' | 'ecolesSuspendues'>,
): PastilleAcces[] {
  const p: PastilleAcces[] = [];
  if (u.admin) p.push({ texte: 'Administration', ton: 'neutre' });
  if (u.relais) {
    p.push({
      // Un ancien compte inscrit d'office n'a rien demandé : il n'est pas dit « Candidature relais » (PR 285, 05/12).
      texte:
        u.relais === 'en_attente' && u.origine === 'a_verifier'
          ? 'Relais en attente'
          : libelleStatutRelais[u.relais],
      ton: u.relais === 'actif' ? 'succes' : u.relais === 'suspendu' ? 'danger' : 'attention',
    });
    if (u.relais === 'en_attente' && u.origine === 'a_verifier')
      p.push({ texte: 'Origine à vérifier', ton: 'attention' });
  }
  const actives = u.ecoles - u.ecolesSuspendues;
  if (actives > 0)
    p.push({ texte: actives === 1 ? '1 école' : `${actives} écoles`, ton: 'succes' });
  if (u.ecolesSuspendues > 0)
    p.push({
      texte:
        u.ecolesSuspendues === 1
          ? '1 école (suspendue)'
          : `${u.ecolesSuspendues} écoles (suspendues)`,
      ton: 'attention',
    });
  if (p.length === 0) p.push({ texte: 'Sans accès', ton: 'neutre' });
  return p;
}

/**
 * Le geste attendu de l'administration pour un relais en attente (PR 285, 05/12) : une candidature datée s'active ; un
 * ancien compte inscrit d'office se vérifie d'abord avec la personne, puis s'active ou s'écarte. Nul pour les autres.
 */
export function gesteAttendu(u: Pick<LigneUtilisateur, 'relais' | 'origine'>): string | null {
  if (u.relais !== 'en_attente') return null;
  return u.origine === 'a_verifier' ? 'À faire : vérifier l’origine' : 'À faire : activer';
}

/**
 * La page à lire après une réponse vide : de retour d'une fiche, le total a pu baisser (31 personnes devenues 30) et la
 * page gardée n'a plus de lignes. On revient à la dernière page qui en a ; sinon la page ne bouge pas.
 */
export function pageApresReponse(page: number, total: number, lignes: number): number {
  if (lignes > 0 || page === 0) return page;
  return Math.max(0, Math.floor((total - 1) / TAILLE_PAGE_UTILISATEURS));
}

/** Ce que l'écran dit d'un geste qui n'a pas abouti : un refus n'est pas une panne du réseau. */
export function messageDuGeste(e: unknown): string {
  if (e instanceof ErreurSecondFacteur)
    return 'Ce geste demande la double vérification : saisis le code de ton application, puis recommence.';
  if (e instanceof ErreurAcces)
    return 'Ton compte n’a pas le droit de faire ce geste. Reconnecte-toi avec le compte de l’administration.';
  if (e instanceof ErreurDecision) return e.message;
  return 'La base ne répond pas : rien n’est confirmé. Vérifie le réseau, puis réessaie.';
}
