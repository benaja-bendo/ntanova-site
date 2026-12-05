/**
 * Lot C2-a (ticket 288) : le mot de la direction proposé depuis « Ma page ». TypeScript pur : les types du port, les règles
 * que l'écran applique avant d'appeler la base et les pages où le mot paraît. C'est la base qui décide
 * (`supabase/migrations/20261207100000_mot_propose_par_l_ecole.sql`, `supabase/schema.md`, « Le mot proposé par l'école »).
 *
 * Le mot est COMMUN à l'établissement : il paraît sur chaque fiche confirmée par la direction de ses sites. Seul un mandat
 * de portée établissement le propose (`proposer_commun`) ; un mandat de site le lit sans pouvoir le proposer. Accepté par
 * NTanova, il devient une parole de l'école datée du jour de l'envoi (à Brazzaville), avec un accord gardé en privé.
 */
import { LONGUEUR_MAX_MOT } from './mot-direction';
import type { MessageProposition, StatutProposition } from './vitrine-ecole';

export { LONGUEUR_MAX_MOT };

/** Un site de l'établissement, et si sa fiche montre le mot (publiée ET confirmée par la direction). */
export interface SiteDuMot {
  siteId: string;
  site: string;
  numeroPublic: string | null;
  publie: boolean;
  confirme: boolean;
  montreLeMot: boolean;
}

/** Le mot de l'établissement d'un site, tel que le catalogue le dit (`my_institution_statement`). */
export interface PageMot {
  siteId: string;
  etablissementId: string;
  etablissement: string;
  site: string;
  numeroPublic: string | null;
  publie: boolean;
  /** Le mot au catalogue ; nul : l'établissement n'en a pas. */
  texte: string | null;
  ditLe: string | null;
  /** Qui l'a fait entrer : l'école (par « Ma page ») ou l'administration (recueilli par NTanova). */
  source: 'ecole' | 'administration' | null;
  /** La version de départ, telle que la base l'a rendue : renvoyée sans y toucher avec la proposition. */
  base: unknown;
  entreesOuvertes: boolean;
  /** Le mandat est de portée établissement : il peut proposer le mot (`proposer_commun`). */
  peutProposer: boolean;
  /** Les sites de l'établissement (sauf retirés ou à la corbeille). */
  sites: SiteDuMot[];
}

/** Une proposition du mot (`my_page_proposals`, rubrique `mot`). `propose` nul : le retrait du mot. */
export interface PropositionMot {
  id: string;
  statut: StatutProposition;
  /** Le mot que la personne a vu en préparant sa proposition. */
  depart: { texte: string | null; ditLe: string | null };
  propose: string | null;
  envoyeeLe: string;
  changeeLe: string;
  message: string | null;
  mienne: boolean;
  version: number;
  accepteeLe: string | null;
  enLigneLe: string | null;
  dialogue: MessageProposition[];
}

export interface EnvoiMot {
  /** Tiré par l'écran avant le premier essai et gardé tant que le contenu ne change pas. */
  id: string;
  siteId: string;
  base: unknown;
  /** Le nouveau texte ; nul : proposer le retrait du mot. */
  texte: string | null;
}

/** Des signes, comme la base les compte (`char_length`) : un emoji vaut un signe, pas deux. */
export const signes = (t: string): number => [...t].length;

/** Le texte tel qu'il part : sans espace autour ; vide, il ne part pas. */
export const texteDuMot = (t: string): string => t.trim();

/** Le mot de la version de départ que la base a rendue (`{ body, stated_on }`). */
export function motDeLaBase(base: unknown): { texte: string | null; ditLe: string | null } {
  const b = base as { body?: unknown; stated_on?: unknown } | null;
  return {
    texte: typeof b?.body === 'string' && b.body !== '' ? b.body : null,
    ditLe: typeof b?.stated_on === 'string' ? b.stated_on : null,
  };
}

/** Le texte d'une proposition (`{ body }`) ; nul : un retrait. */
export function texteDeLaProposition(propose: unknown): string | null {
  const b = (propose as { body?: unknown } | null)?.body;
  return typeof b === 'string' && b !== '' ? b : null;
}

/** Ce qui ne peut pas partir, dit avant l'appel ; nul : la proposition peut partir. `texte` nul : un retrait. */
export function erreurMot(
  page: Pick<PageMot, 'texte' | 'peutProposer'>,
  texte: string | null,
): string | null {
  if (!page.peutProposer)
    return 'Le mot de la direction est commun à tout l’établissement : seul un accès à tout l’établissement peut le proposer.';
  if (texte === null) return page.texte === null ? 'Il n’y a pas de mot à retirer.' : null;
  const t = texteDuMot(texte);
  if (!t) return 'Écrivez le mot de la direction, ou proposez son retrait.';
  if (signes(t) > LONGUEUR_MAX_MOT)
    return `Le mot de la direction tient en ${LONGUEUR_MAX_MOT} signes au plus.`;
  if (t === page.texte) return 'Rien ne change : ce mot est déjà celui du catalogue.';
  return null;
}

/** Le même contenu ? (Le même identifiant d'envoi ne se rejoue que pour le même contenu.) */
export const memeEnvoiMot = (
  a: Pick<EnvoiMot, 'siteId' | 'texte'>,
  b: Pick<EnvoiMot, 'siteId' | 'texte'>,
): boolean =>
  a.siteId === b.siteId &&
  (a.texte === null ? null : texteDuMot(a.texte)) ===
    (b.texte === null ? null : texteDuMot(b.texte));

/**
 * Où le mot paraîtra une fois accepté et mis en ligne : chaque fiche publiée ET confirmée par la direction ; les autres
 * sites ne le montrent pas (fiche non publiée, ou pas encore confirmée). À dire avant l'envoi.
 */
export function ouLeMotParait(sites: readonly SiteDuMot[]): {
  parait: SiteDuMot[];
  neParaitPas: SiteDuMot[];
} {
  return {
    parait: sites.filter((s) => s.montreLeMot),
    neParaitPas: sites.filter((s) => !s.montreLeMot),
  };
}

/** Un mot accepté sans page où paraître reste modifiable : la mise en ligne dépend d’abord d’une confirmation. */
export const motAttendUneConfirmation = (
  statut: StatutProposition | undefined,
  sites: readonly SiteDuMot[],
): boolean => statut === 'acceptee' && !sites.some((site) => site.montreLeMot);
