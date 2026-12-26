/**
 * Les contrats entre l'application et le serveur (le patron « dépôt » ou « port ») : les écrans, les stores et les services
 * n'appellent que ces interfaces. Chaque pilote de `src/api/` (Supabase aujourd'hui, Laravel demain, le faux serveur des
 * essais) les implémente ; `src/api/index.ts` choisit le pilote. Chaque opération porte en commentaire la route REST
 * qu'elle deviendra.
 */
import type { EcoleAVoir } from '@/domain/pres-de-vous';
import type { NumeroDePaie, OperateurMobileMoney } from '@/domain/numero-de-paie';
import type { Valeur } from '@/domain/listes';
import type {
  ContactAEnvoyer,
  EcoleACompleter,
  EcoleDuPays,
  EcoleProche,
  ErreurAEnvoyer,
  Lot,
  MaPaie,
  PhotoPrete,
  PhotoRecue,
  Profil,
  ReleveAEnvoyer,
  ReleveRecu,
  Reponse,
  Utilisateur,
} from '@/domain/types';

/**
 * - `pret` : un envoi peut partir ;
 * - `hors_ligne` : pas de réseau pour renouveler le jeton, on réessaiera ;
 * - `reconnecter` : la session est perdue, le relais doit se reconnecter avec Google.
 */
export type EtatSession = 'pret' | 'hors_ligne' | 'reconnecter';

export interface PortSession {
  /** Ouvre la session avec le serveur du compte personnel, ou reprend la liaison locale sans réseau. */
  ouvrir?(): Promise<Utilisateur | null>;
  fermerSiOuverte?(reference: string): Promise<void>;
  resoudreFermeture?(): Promise<boolean>;
  motifDeFermeture?(): string | null;
  adresses?(): { compte: string; site: string };
  /** L'utilisateur gardé sur le téléphone, même hors ligne et même si son jeton a expiré. `GET /moi` */
  utilisateur(): Promise<Utilisateur | null>;
  /** `POST /auth/google` */
  connecterAvecGoogle(jetonGoogle: string, nonce: string): Promise<Utilisateur>;
  deconnecter(): Promise<void>;
  /** Renouvelle le jeton s'il le faut : à appeler avant chaque série d'envois. */
  etat(): Promise<EtatSession>;
}

export interface PortRelais {
  /** `GET /moi` : un compte sans ligne relais rend `sans_candidature`, sans erreur. */
  monProfil(): Promise<Profil>;
  /**
   * Lot 1 SaaS : le compte connecté demande à devenir relais. Rend le statut qui en résulte : `en_attente` pour une
   * demande nouvelle ; un relais existant garde le sien. Rejouable. `POST /moi/candidature-relais`
   */
  devenirRelais(): Promise<Valeur<'statut_relais'>>;
  /** `GET /moi/lot` */
  monLot(): Promise<Lot | null>;
  /**
   * Les écoles connues des zones ouvertes aux relais et du secteur du relais, s'il en a un (campus et relevés pas
   * encore acceptés, de tous les relais) : nom et position, pour que l'alerte « doublon possible à moins de 40 m »
   * marche sans réseau, où que le relais se trouve. `GET /moi/lieux-connus`
   */
  lieuxConnus(): Promise<EcoleProche[]>;
  /** v2 (13/11) : `GET /moi/ecoles-du-pays`, la liste nationale légère (nom, sigle, ville, sites). */
  ecolesDuPays(): Promise<EcoleDuPays[]>;
  /**
   * Le nom des zones ouvertes aux relais, par ordre alphabétique : de quoi dire où relever à un relais qui n'a pas
   * de secteur. `GET /zones-ouvertes`
   */
  zonesOuvertes(): Promise<string[]>;
  /** `GET /moi/releves` */
  mesReleves(): Promise<ReleveRecu[]>;
  /**
   * Les photos que NTanova a reçues pour une de ses fiches, avec une adresse de lecture temporaire : de quoi montrer
   * au relais qui corrige ce qui est déjà chez NTanova. Liste vide quand la base ne les lui laisse pas relire (règle
   * pas encore appliquée) : l'écran dit alors seulement quels rôles sont arrivés. `GET /moi/releves/{id}/photos`
   */
  mesPhotos(releveId: string): Promise<PhotoRecue[]>;
  /**
   * Lot F (13/11) : une adresse de lecture temporaire (dix minutes) de la vignette publique d'une école connue, ou nul si
   * elle ne se lit pas. Jamais gardée. `GET /vignettes/{chemin}`
   */
  adresseDeVignette(chemin: string): Promise<string | null>;
  /** Les écoles confiées au relais (ses missions ouvertes). `GET /moi/missions` */
  mesMissions(): Promise<EcoleACompleter[]>;
  /** Des pages en ligne à qui il manque une chose visible de la rue (Laravel seulement). `GET /moi/ecoles-a-completer` */
  ecolesAVoir?(): Promise<EcoleAVoir[]>;
  /** v2 (13/11) : `POST /moi/missions/{id}/pas-pu`, « Je n'ai pas pu » : la mission se ferme sans paie, avec son motif. */
  missionPasPu(
    missionId: string,
    motif: Valeur<'mission_blocker'>,
    note: string | null,
  ): Promise<void>;
  /** Sa paie : ce qui lui est acquis, et les semaines closes. `GET /moi/paie` */
  maPaie(): Promise<MaPaie>;
  /** Lot H : son numéro Mobile Money (le sien seulement), ou null. `my_payment_details` */
  monNumeroDePaie(): Promise<NumeroDePaie | null>;
  /** Lot H : pose ou change son numéro Mobile Money. `set_my_payment_details` */
  enregistrerMonNumeroDePaie(
    operateur: OperateurMobileMoney,
    numero: string,
    /** Lot I : « Au nom de ». */
    titulaire: string,
  ): Promise<void>;
  /** `POST /releves` */
  envoyerReleve(releve: ReleveAEnvoyer, auteur?: string): Promise<Reponse>;
  /** Dépose le fichier au chemin `<relevé>/<photo>.<webp|jpg>`, puis l'enregistre. `PUT /photos/{releve}/{photo}` */
  envoyerPhoto(releveId: string, photo: PhotoPrete, auteur?: string): Promise<Reponse>;
  /** `POST /contacts` */
  envoyerContact(contact: ContactAEnvoyer, auteur?: string): Promise<Reponse>;
  /** `POST /erreurs` */
  signalerErreur(erreur: ErreurAEnvoyer, auteur?: string): Promise<Reponse>;
}

// L'administration -----------------------------------------------------------

/** Tout ce que l'application demande au serveur : la session, puis les opérations du relais. */
export interface Api {
  /** Le nom du pilote branché (pour le journal et les essais). */
  nom: 'supabase' | 'faux' | 'laravel';
  session: PortSession;
  relais: PortRelais;
}
