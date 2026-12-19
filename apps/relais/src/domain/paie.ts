/**
 * La paie des relais : les dates et les montants, tels que l'administration les lit. Le calcul de ce qui est
 * dû est fait par la base (`payout_preview`), qui est la seule source : ici, rien que de l'affichage.
 */

import type { Valeur } from '@/domain/listes';
import type { LigneDeFacture } from '@/domain/types';

/** Le fuseau de Brazzaville et de Pointe-Noire (UTC+1, pas d'heure d'été) : la semaine se clôt là-bas. */
const FUSEAU = 'Africa/Brazzaville';

/** Le jour (AAAA-MM-JJ) à Brazzaville pour un instant donné. */
export function jourABrazzaville(instant: Date): string {
  const parties = new Intl.DateTimeFormat('en-CA', {
    timeZone: FUSEAU,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).format(instant);
  return parties; // en-CA écrit AAAA-MM-JJ
}

/** Le vendredi de la semaine en cours : aujourd'hui s'il l'est, sinon le prochain (comme la base). */
export function prochainVendredi(instant = new Date()): string {
  const [a = 0, m = 1, j = 1] = jourABrazzaville(instant).split('-').map(Number);
  const jourUtc = new Date(Date.UTC(a, m - 1, j));
  const decalage = (5 - jourUtc.getUTCDay() + 7) % 7; // 5 = vendredi
  jourUtc.setUTCDate(jourUtc.getUTCDate() + decalage);
  return jourUtc.toISOString().slice(0, 10);
}

/** Est-ce un vendredi ? (La base refuse une clôture un autre jour.) */
export function estUnVendredi(jour: string): boolean {
  const [a = 0, m = 1, j = 1] = jour.split('-').map(Number);
  return new Date(Date.UTC(a, m - 1, j)).getUTCDay() === 5;
}

/** « 1 500 FCFA », avec des espaces insécables : le montant ne se coupe pas en fin de ligne. */
export function francs(montant: number): string {
  return `${new Intl.NumberFormat('fr-FR').format(montant).replace(/[\u202f\u00a0\s]/g, '\u00a0')}\u00a0FCFA`;
}

/** « vendredi 6 novembre » */
export function vendrediLong(jour: string): string {
  const [a = 0, m = 1, j = 1] = jour.split('-').map(Number);
  return new Intl.DateTimeFormat('fr-FR', {
    weekday: 'long',
    day: 'numeric',
    month: 'long',
    timeZone: 'UTC',
  }).format(new Date(Date.UTC(a, m - 1, j)));
}

// « Ma paie » : ce que le relais lit de sa propre paie (ticket #55) -----------------------------------------------------

const s = (n: number) => (n > 1 ? 's' : '');

/** Ce qui compte dans une ligne de paie, en clair : « 3 fiches acceptées », « 1 contact de direction confirmé »… */
export function detailDeLaPaie(ligne: {
  fiches: number;
  contacts: number;
  essais: number;
  missions?: number;
}): string[] {
  const lignes: string[] = [];
  if (ligne.fiches > 0)
    lignes.push(`${ligne.fiches} fiche${s(ligne.fiches)} acceptée${s(ligne.fiches)}`);
  const missions = ligne.missions ?? 0;
  if (missions > 0) lignes.push(`${missions} mission${s(missions)} faite${s(missions)}`);
  if (ligne.contacts > 0) {
    lignes.push(
      `${ligne.contacts} contact${s(ligne.contacts)} de direction confirmé${s(ligne.contacts)}`,
    );
  }
  if (ligne.essais > 0) lignes.push('L’essai validé');
  return lignes;
}

export interface CompteDesFiches {
  envoyees: number;
  acceptees: number;
  enAttente: number;
  aCorriger: number;
  refusees: number;
}

/**
 * Combien de fiches le relais a envoyées à NTanova, et ce qu'elle en a fait. Une correction n'est pas une fiche de plus :
 * la fiche qu'elle corrige est celle qui compte (et qui se paie).
 */
export function compteDesFiches(
  releves: readonly { statut: Valeur<'statut_releve'>; type?: Valeur<'type_releve'> }[],
): CompteDesFiches {
  const fiches = releves.filter((r) => r.type !== 'correction');
  const de = (statut: Valeur<'statut_releve'>) => fiches.filter((r) => r.statut === statut).length;
  return {
    envoyees: fiches.length,
    acceptees: de('accepte'),
    enAttente: de('a_valider'),
    aCorriger: de('a_corriger'),
    refusees: de('refuse'),
  };
}

// Lot F (13/11) : la paie comme une facture claire, « N × tarif = sous-total » ----------------------------------------------------

/** Une ligne de facture, prête à écrire : « 2 fiches acceptées », « 2 × 500 FCFA », « 1 000 FCFA ». */
export interface LigneEcrite {
  libelle: string;
  /** « 2 × 500 FCFA » ; nul quand la base n'a pas dit le tarif (paie gardée avant la mise à jour). */
  calcul: string | null;
  sousTotal: number | null;
}

const libelleDeLaLigne = (genre: LigneDeFacture['genre'], n: number): string =>
  genre === 'fiche'
    ? `${n} fiche${s(n)} acceptée${s(n)}`
    : genre === 'mission'
      ? `${n} mission${s(n)} faite${s(n)}`
      : genre === 'contact'
        ? `${n} contact${s(n)} de direction confirmé${s(n)}`
        : 'L’essai validé';

/**
 * Les lignes de la paie, façon facture : une par genre et par tarif, dans l'ordre fiches, missions, contacts, essai. Sans
 * le détail de la base (paie gardée par le téléphone avant la mise à jour), les quantités seules, comme avant.
 */
export function factureDeLaPaie(ligne: {
  fiches: number;
  contacts: number;
  essais: number;
  missions?: number;
  lignes?: readonly LigneDeFacture[];
}): LigneEcrite[] {
  if (!ligne.lignes)
    return detailDeLaPaie(ligne).map((libelle) => ({ libelle, calcul: null, sousTotal: null }));
  const ordre: LigneDeFacture['genre'][] = ['fiche', 'mission', 'contact', 'essai'];
  return [...ligne.lignes]
    .filter((l) => l.nombre > 0)
    .sort((a, b) => ordre.indexOf(a.genre) - ordre.indexOf(b.genre) || b.tarifXaf - a.tarifXaf)
    .map((l) => ({
      libelle: libelleDeLaLigne(l.genre, l.nombre),
      calcul: l.genre === 'essai' && l.nombre === 1 ? null : `${l.nombre} × ${francs(l.tarifXaf)}`,
      sousTotal: l.nombre * l.tarifXaf,
    }));
}

/** Ce qu'une fiche rapporte, d'après la paie : acquis pour vendredi, à payer, ou payé. Nul si elle n'est dans aucune ligne. */
export interface PaieDUneFiche {
  montantXaf: number;
  /** 19/11 : `du` = comptée dans le solde, pas encore couverte par un versement. */
  etat: 'acquis' | 'a_payer' | 'paye' | 'du';
  vendredi: string;
  payeLe: string | null;
  /** « fiche » : la fiche elle-même ; « mission » : la mission qu'elle ferme ; « contact » : le contact confirmé. */
  genres: LigneDeFacture['genre'][];
}

export function paieDeLaFiche(
  paie: {
    acquis: {
      vendredi: string;
      etat: 'acquis' | 'a_payer' | 'paye';
      payeLe: string | null;
      lignes?: readonly LigneDeFacture[];
      solde?: { fichesPayees: readonly string[] };
    };
    historique: readonly {
      vendredi: string;
      etat: 'acquis' | 'a_payer' | 'paye';
      payeLe: string | null;
      lignes?: readonly LigneDeFacture[];
    }[];
  },
  releveId: string,
): PaieDUneFiche | null {
  for (const semaine of [paie.acquis, ...paie.historique]) {
    const siennes = (semaine.lignes ?? []).filter((l) => l.fiches.includes(releveId));
    if (siennes.length === 0) continue;
    // 19/11 : avec le solde, une fiche de l'acquis est payée quand les versements la couvrent, sinon due.
    const solde = semaine === paie.acquis ? paie.acquis.solde : undefined;
    return {
      montantXaf: siennes.reduce((t, l) => t + l.tarifXaf, 0),
      etat: solde ? (solde.fichesPayees.includes(releveId) ? 'paye' : 'du') : semaine.etat,
      vendredi: semaine.vendredi,
      payeLe: semaine.payeLe,
      genres: siennes.map((l) => l.genre),
    };
  }
  return null;
}

// v2, planche « Ma paie » (13/11) : la facture courte, « Fiches acceptées · 5 × 500 · 2 500 » ---------------------------------------

/** Un montant sans l'unité, pour une colonne de chiffres (« 2 500 ») ; l'unité est dite une fois, sur le total. */
export const chiffres = (montant: number): string => francs(montant).replace(/\s*FCFA$/, '');

const libelleCourt: Record<LigneDeFacture['genre'], (n: number) => string> = {
  fiche: () => 'Fiches acceptées',
  mission: (n) => (n > 1 ? 'Missions' : 'Mission'),
  contact: (n) => (n > 1 ? 'Contacts de direction' : 'Contact de direction'),
  essai: () => 'Essai validé',
};

/**
 * La facture de la planche : une ligne par genre et par tarif, le libellé sans le nombre, le calcul (« 5 × 500 ») et le
 * sous-total, en chiffres. Sans le détail de la base (paie gardée avant la mise à jour) : les quantités seules.
 */
export function factureCourte(ligne: {
  fiches: number;
  contacts: number;
  essais: number;
  missions?: number;
  lignes?: readonly LigneDeFacture[];
}): LigneEcrite[] {
  if (!ligne.lignes)
    return detailDeLaPaie(ligne).map((libelle) => ({ libelle, calcul: null, sousTotal: null }));
  const ordre: LigneDeFacture['genre'][] = ['fiche', 'mission', 'contact', 'essai'];
  return [...ligne.lignes]
    .filter((l) => l.nombre > 0)
    .sort((a, b) => ordre.indexOf(a.genre) - ordre.indexOf(b.genre) || b.tarifXaf - a.tarifXaf)
    .map((l) => ({
      libelle: libelleCourt[l.genre](l.nombre),
      calcul:
        l.genre === 'essai' && l.nombre === 1 ? null : `${l.nombre} × ${chiffres(l.tarifXaf)}`,
      sousTotal: l.nombre * l.tarifXaf,
    }));
}

/** Ce qu'une semaine payée a compté, en quelques mots (« 4 fiches », « 2 fiches · 1 mission », « Essai »). */
export function resumeDeLaSemaine(ligne: {
  fiches: number;
  contacts: number;
  essais: number;
  missions?: number;
}): string {
  const morceaux: string[] = [];
  if (ligne.fiches > 0) morceaux.push(`${ligne.fiches} fiche${s(ligne.fiches)}`);
  const missions = ligne.missions ?? 0;
  if (missions > 0) morceaux.push(`${missions} mission${s(missions)}`);
  if (ligne.contacts > 0) morceaux.push(`${ligne.contacts} contact${s(ligne.contacts)}`);
  if (ligne.essais > 0) morceaux.push(morceaux.length ? 'essai' : 'Essai');
  return morceaux.join(' · ');
}

// 19/11 : un solde et des versements -------------------------------------------------------------------------------------------------------

const formatJour = (options: Intl.DateTimeFormatOptions) => (jour: string) => {
  const [a = 0, m = 1, j = 1] = jour.slice(0, 10).split('-').map(Number);
  return new Intl.DateTimeFormat('fr-FR', { ...options, timeZone: 'UTC' }).format(
    new Date(Date.UTC(a, m - 1, j)),
  );
};
/** « 19 nov. » */
export const jourCourt = formatJour({ day: 'numeric', month: 'short' });
/** « 19 novembre » */
export const jourLong = formatJour({ day: 'numeric', month: 'long' });

/** Un montant tapé (« 5 000 », « 5000 FCFA ») en francs entiers ; nul s'il n'en est pas un. */
export function lireMontant(texte: string): number | null {
  const chiffres_ = texte.replace(/fcfa/i, '').replace(/[\s\u00a0\u202f.]/g, '');
  if (!/^\d{1,8}$/.test(chiffres_)) return null;
  return Number(chiffres_);
}
