/**
 * Lot 2 SaaS, deuxième PR (ticket 258) : la relecture par NTanova des corrections de page proposées par les écoles, puis la
 * mise en ligne constatée. TypeScript pur : les types, le port et les règles de l'écran. C'est la base qui décide
 * (`supabase/schema.md`, « Les propositions de page ») : l'acceptation n'écrit que la rubrique et relit la fiche ; « en
 * ligne » suppose d'avoir lu, à l'URL publique de la fiche, la révision exacte acceptée.
 */
import { contactApres, memeBaseContact, type ContactARelire } from './contact-propose';
import type { ContactServi } from './page-servie';
import {
  apercuApres,
  memesLignes,
  type ChangementEquipement,
  type LigneEquipement,
} from './equipements-proposes';
import type {
  StatutProposition,
  Horaire,
  MessageProposition,
  RubriqueVitrine,
} from './vitrine-ecole';

/** Les files de l'écran « Corrections ». */
export type FileRelecture = 'a_traiter' | 'attente_ecole' | 'a_publier' | 'closes';

export const FILES_RELECTURE: { file: FileRelecture; libelle: string }[] = [
  { file: 'a_traiter', libelle: 'À relire' },
  { file: 'attente_ecole', libelle: 'Chez l’école' },
  { file: 'a_publier', libelle: 'À mettre en ligne' },
  { file: 'closes', libelle: 'Traitées' },
];

/** Une proposition telle que l'administration la relit (`admin_page_proposals`). */
export interface PropositionARelire {
  id: string;
  statut: StatutProposition;
  /** Lot 3 : la rubrique corrigée. Les champs d'horaires sont vides pour les équipements, et inversement. */
  rubrique: RubriqueVitrine;
  etablissementId: string;
  etablissement: string;
  siteId: string;
  site: string;
  /** Le site a changé d'établissement, a été fusionné ou mis à la corbeille depuis l'envoi : plus d'acceptation. */
  siteParti: boolean;
  sitePublie: boolean;
  /** `/ecoles/<slug>-<numéro>/` : l'adresse canonique de la fiche ; nulle si le site a disparu. */
  cheminPublic: string | null;
  auteur: string | null;
  depart: Horaire[];
  propose: Horaire[];
  /** Les horaires du catalogue à cet instant (ils ont pu changer depuis l'envoi). */
  catalogue: Horaire[];
  /** Lot 3 : les équipements vus par l'école, ses changements et les équipements du catalogue à cet instant. */
  departEquipements: LigneEquipement[];
  changements: ChangementEquipement[];
  catalogueEquipements: LigneEquipement[];
  /** La révision de la rubrique au catalogue (horaires, ou équipements). */
  revisionCatalogue: string | null;
  revisionAcceptee: string | null;
  envoyeeLe: string;
  changeeLe: string;
  motif: string | null;
  accepteeLe: string | null;
  /** La fin du prochain jour ouvré après l'acceptation (heure de Brazzaville). */
  echeance: string | null;
  enLigneLe: string | null;
  adresseEnLigne: string | null;
  /** Lot D des retours du 03/12 : le moment de construction lu dans la page servie lors du constat ; nul s'il manquait. */
  construiteLe: string | null;
  version: number;
  dialogue: MessageProposition[];
  /** Lot C2-a : pour le mot de la direction (commun à l'établissement), ce que l'école a vu et propose, le mot du catalogue
   *  à cet instant et les pages de l'établissement où il paraît ; nul pour une autre rubrique. */
  mot?: MotARelire | null;
  /** Lot C2-b : pour contact et inscriptions (portée site), départ, changements, catalogue, confirmation et enseigne. */
  contact?: ContactARelire | null;
  /** Lot 1 éditeur complet : identifiant de lot groupé, retrait urgent et instantanés génériques. */
  batchId?: string | null;
  urgent?: boolean;
  motifUrgent?: string | null;
  departGenerique?: unknown;
  proposeGenerique?: unknown;
  catalogueGenerique?: unknown;
  sitesAffectes?: PageDuMotARelire[];
}

/** Une page de l'établissement, et si elle montre le mot (publiée ET confirmée par la direction). */
export interface PageDuMotARelire {
  siteId: string;
  site: string;
  cheminPublic: string | null;
  publie: boolean;
  confirme: boolean;
  montreLeMot: boolean;
}

export interface MotARelire {
  depart: { texte: string | null; ditLe: string | null };
  /** Nul : l'école propose le retrait du mot. */
  propose: string | null;
  catalogue: { texte: string | null; ditLe: string | null };
  pages: PageDuMotARelire[];
}

export type DecisionRelecture = 'preciser' | 'refuser' | 'accepter';

export interface DecisionRendue {
  statut: StatutProposition;
  version: number;
  /** La base avait déjà pris cette décision (double appui, réponse perdue) : rien n'a été réécrit. */
  rejouee: boolean;
}

export interface ConstatMiseEnLigne {
  /** La révision lue dans la page servie ; nulle si la page n'en porte pas. */
  revisionVue: string | null;
  /** Le moment de construction lu dans la page servie ; nul si la page n'en porte pas. */
  construiteLe: string | null;
  /** Chaque proposition acceptée du site et ce qu'elle devient. */
  resultats: { propositionId: string; statut: StatutProposition }[];
  /** Lot C2-b : le contact et les dates d'inscription lus sur la page servie lors du constat. */
  contactServi?: ContactServi | null;
}

export interface PortRelectureVitrine {
  /** `GET /admin/propositions?file=…` */
  propositionsARelire(file: FileRelecture): Promise<PropositionARelire[]>;
  /** `POST /admin/propositions/{id}/decision` : lève `ErreurDecision` (état ou fiche changés) ou `ErreurIntrouvable`. */
  deciderProposition(
    id: string,
    version: number,
    decision: DecisionRelecture,
    message: string | null,
  ): Promise<DecisionRendue>;
  /**
   * Lit la fiche servie à `adresse` (l'URL publique, sans cache) et fait constater par la base la révision qu'elle porte.
   * Lève `ErreurReseau` si la page ne se lit pas, `ErreurDecision` si la base refuse l'adresse.
   */
  constaterMiseEnLigne(
    siteId: string,
    adresse: string,
    rubrique?: RubriqueVitrine,
  ): Promise<ConstatMiseEnLigne>;
  /** Lot 1 éditeur complet : URL signée temporaire pour prévisualiser un média proposé en relecture admin. */
  urlMediaProposition?(storagePath: string): Promise<string | null>;
  /** Lot 1 éditeur complet : nettoie les fichiers de stockage retirés ou refusés après décision. */
  nettoyerMediasRetires?(): Promise<number>;
}

/** La phrase d'une décision, contrôlée avant l'appel ; vide : elle peut partir. */
export function erreurDecision(decision: DecisionRelecture, message: string): string | null {
  if (decision === 'accepter') return null;
  const t = message.trim();
  if (t.length < 3) return 'Écris la phrase que l’école lira.';
  if (t.length > 500) return 'La phrase dépasse 500 caractères.';
  return null;
}

/** Le jour de Brazzaville (UTC+1, sans heure d'été) d'un moment : celui que l'acceptation donne à la déclaration. */
export const jourDeBrazzaville = (moment: string): string =>
  new Date(Date.parse(moment) + 3_600_000).toISOString().slice(0, 10);

/** La fiche a-t-elle changé depuis l'envoi ? (Alors l'acceptation sera refusée par la base.) */
export function ficheChangee(
  p: Pick<PropositionARelire, 'depart' | 'catalogue' | 'propose'> &
    Partial<
      Pick<
        PropositionARelire,
        | 'rubrique'
        | 'departEquipements'
        | 'changements'
        | 'catalogueEquipements'
        | 'envoyeeLe'
        | 'mot'
        | 'contact'
        | 'urgent'
        | 'departGenerique'
        | 'proposeGenerique'
        | 'catalogueGenerique'
      >
    >,
): boolean {
  if (p.urgent) return false;
  if (
    p.rubrique &&
    p.rubrique !== 'horaires' &&
    p.rubrique !== 'equipements' &&
    p.rubrique !== 'mot' &&
    p.rubrique !== 'contact'
  ) {
    if (p.catalogueGenerique === undefined || p.departGenerique === undefined) return false;
    const cat = JSON.stringify(p.catalogueGenerique);
    const dep = JSON.stringify(p.departGenerique);
    const prop = JSON.stringify(p.proposeGenerique);
    return cat !== dep && cat !== prop;
  }
  if (p.rubrique === 'contact') {
    const c = p.contact;
    if (!c) return false;
    const apres = contactApres(c.depart, c.propose, jourDeBrazzaville(p.envoyeeLe ?? ''));
    return !memeBaseContact(c.catalogue, c.depart) && !memeBaseContact(c.catalogue, apres);
  }
  if (p.rubrique === 'mot') {
    // Le mot de l'établissement au catalogue : ni celui que l'école a vu, ni celui qu'elle propose.
    const m = p.mot;
    if (!m) return false;
    return m.catalogue.texte !== m.depart.texte && m.catalogue.texte !== m.propose;
  }
  if (p.rubrique === 'equipements') {
    const catalogue = p.catalogueEquipements ?? [];
    const depart = p.departEquipements ?? [];
    const apres = apercuApres(depart, p.changements ?? [], jourDeBrazzaville(p.envoyeeLe ?? ''));
    return !memesLignes(catalogue, depart) && !memesLignes(catalogue, apres);
  }
  const meme = (a: readonly string[], b: readonly string[]) =>
    a.length === b.length && a.every((x) => b.includes(x));
  return !meme(p.catalogue, p.depart) && !meme(p.catalogue, p.propose);
}

/** L'adresse publique de la fiche, sur l'origine où tourne l'administration (la base vérifie que c'est la bonne). */
export function adressePublique(origine: string, chemin: string): string {
  return `${origine.replace(/\/$/, '')}${chemin}`;
}

/** Une durée en mots : « 45 min », « 27 h 05 », « 3 j 2 h ». */
function enMots(minutes: number): string {
  return minutes < 60
    ? `${minutes} min`
    : minutes < 48 * 60
      ? `${Math.floor(minutes / 60)} h ${String(minutes % 60).padStart(2, '0')}`
      : `${Math.floor(minutes / 1440)} j ${Math.floor((minutes % 1440) / 60)} h`;
}

/** Le délai, en mots : depuis l'acceptation jusqu'au constat, ou jusqu'à maintenant. */
export function delaiDeMiseEnLigne(
  p: Pick<PropositionARelire, 'accepteeLe' | 'echeance' | 'enLigneLe'>,
  maintenant: Date,
): { duree: string; enRetard: boolean } | null {
  if (!p.accepteeLe) return null;
  const debut = Date.parse(p.accepteeLe);
  const fin = p.enLigneLe ? Date.parse(p.enLigneLe) : maintenant.getTime();
  const duree = enMots(Math.max(0, Math.round((fin - debut) / 60_000)));
  const enRetard = p.echeance ? fin > Date.parse(p.echeance) : false;
  return { duree, enRetard };
}

/**
 * Lot D des retours du 03/12 : les trois temps d'une correction, relevés séparément pour mesurer (aucun n'est promis à
 * l'école) : la relecture (envoi → acceptation), l'attente de la construction qui l'inclut (acceptation → construction de
 * la page servie) et la mise en ligne (construction → constat). `null` : pas encore relevé, ou pas mesurable (une page
 * construite avant l'acceptation, quand les horaires étaient déjà ceux proposés).
 */
export function mesuresDeMiseEnLigne(
  p: Pick<PropositionARelire, 'envoyeeLe' | 'accepteeLe' | 'construiteLe' | 'enLigneLe'>,
): { libelle: string; duree: string | null }[] {
  const entre = (debut: string | null, fin: string | null) => {
    if (!debut || !fin) return null;
    const minutes = Math.round((Date.parse(fin) - Date.parse(debut)) / 60_000);
    return Number.isFinite(minutes) && minutes >= 0 ? enMots(minutes) : null;
  };
  const construite = p.enLigneLe ? p.construiteLe : null;
  return [
    { libelle: 'Envoi → acceptation', duree: entre(p.envoyeeLe, p.accepteeLe) },
    { libelle: 'Acceptation → construction', duree: entre(p.accepteeLe, construite) },
    { libelle: 'Construction → constat', duree: entre(construite, p.enLigneLe) },
  ];
}
