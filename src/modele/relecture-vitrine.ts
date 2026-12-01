/**
 * Lot 2 SaaS, deuxième PR (ticket 258) : la relecture par NTanova des corrections de page proposées par les écoles, puis la
 * mise en ligne constatée. TypeScript pur : les types, le port et les règles de l'écran. C'est la base qui décide
 * (`supabase/schema.md`, « Les propositions de page ») : l'acceptation n'écrit que la rubrique et relit la fiche ; « en
 * ligne » suppose d'avoir lu, à l'URL publique de la fiche, la révision exacte acceptée.
 */
import type { StatutProposition, Horaire, MessageProposition } from './vitrine-ecole';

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
  version: number;
  dialogue: MessageProposition[];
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
  /** Chaque proposition acceptée du site et ce qu'elle devient. */
  resultats: { propositionId: string; statut: StatutProposition }[];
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
  constaterMiseEnLigne(siteId: string, adresse: string): Promise<ConstatMiseEnLigne>;
}

/** La phrase d'une décision, contrôlée avant l'appel ; vide : elle peut partir. */
export function erreurDecision(decision: DecisionRelecture, message: string): string | null {
  if (decision === 'accepter') return null;
  const t = message.trim();
  if (t.length < 3) return 'Écris la phrase que l’école lira.';
  if (t.length > 500) return 'La phrase dépasse 500 caractères.';
  return null;
}

/** La fiche a-t-elle changé depuis l'envoi ? (Alors l'acceptation sera refusée par la base.) */
export function ficheChangee(
  p: Pick<PropositionARelire, 'depart' | 'catalogue' | 'propose'>,
): boolean {
  const meme = (a: readonly string[], b: readonly string[]) =>
    a.length === b.length && a.every((x) => b.includes(x));
  return !meme(p.catalogue, p.depart) && !meme(p.catalogue, p.propose);
}

/** L'adresse publique de la fiche, sur l'origine où tourne l'administration (la base vérifie que c'est la bonne). */
export function adressePublique(origine: string, chemin: string): string {
  return `${origine.replace(/\/$/, '')}${chemin}`;
}

/** Le délai, en mots : depuis l'acceptation jusqu'au constat, ou jusqu'à maintenant. */
export function delaiDeMiseEnLigne(
  p: Pick<PropositionARelire, 'accepteeLe' | 'echeance' | 'enLigneLe'>,
  maintenant: Date,
): { duree: string; enRetard: boolean } | null {
  if (!p.accepteeLe) return null;
  const debut = Date.parse(p.accepteeLe);
  const fin = p.enLigneLe ? Date.parse(p.enLigneLe) : maintenant.getTime();
  const minutes = Math.max(0, Math.round((fin - debut) / 60_000));
  const duree =
    minutes < 60
      ? `${minutes} min`
      : minutes < 48 * 60
        ? `${Math.floor(minutes / 60)} h ${String(minutes % 60).padStart(2, '0')}`
        : `${Math.floor(minutes / 1440)} j ${Math.floor((minutes % 1440) / 60)} h`;
  const enRetard = p.echeance ? fin > Date.parse(p.echeance) : false;
  return { duree, enRetard };
}
