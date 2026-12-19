/**
 * Le faux serveur : un serveur en mémoire, gardé dans le navigateur (`localStorage`), pour travailler et tester sans réseau
 * ni base. Il parle comme le vrai : mêmes contrats, mêmes réponses « reçu » / « déjà reçu », même latence qu'une 3G qui traîne.
 *
 * Réglages d'essai, dans `localStorage` :
 * - `ntanova-faux-latence` : la réponse met tant de millisecondes (50 par défaut) ;
 * - `ntanova-faux-statut` : `actif` (par défaut), `en_attente`, `suspendu` ou `sans_candidature` ;
 * - `ntanova-faux-sans-secteur` = `1` : un relais actif à qui NTanova n'a donné aucun secteur ;
 * - `ntanova-faux-panne-lecture` : la lecture du compte échoue (une panne dont on ne sait rien) ;
 * - `ntanova-faux-panne` : chaque envoi échoue par une panne dont on ne sait rien (503) ;
 * - `ntanova-faux-rejet` = `code|message` : chaque envoi de relevé est refusé (le refus est compté dans `ntanova-faux-refus`) ;
 * - `ntanova-faux-reseau-photo` : l'envoi d'une photo échoue comme un réseau qui lâche ;
 * - `ntanova-faux-vignette` = `cassee` ou `aucune` : l'adresse des vignettes ;
 * - `ntanova-faux-mission` : un JSON ajouté aux missions.
 */
import { ErreurReseau } from '@/domain/erreurs';
import type { ContactAEnvoyer, ErreurAEnvoyer, ReleveAEnvoyer } from '@/domain/types';
import type { NumeroDePaie } from '@/domain/numero-de-paie';
import type { Valeur } from '@/domain/listes';

export const CLE_ETAT = 'ntanova-faux-serveur';

/** Le compte du faux serveur : le même identifiant partout, comme un vrai compte. */
export const ID_RELAIS = '00000000-0000-4000-8000-00000000000a';

export interface EtatFaux {
  statut: Valeur<'statut_relais'> | 'sans_candidature';
  releves: Record<string, ReleveAEnvoyer>;
  photos: Record<
    string,
    { releveId: string; role: Valeur<'photo_role'>; octets: number; mime: string }
  >;
  contacts: Record<string, ContactAEnvoyer>;
  erreurs: ErreurAEnvoyer[];
  /** Les missions fermées par « Je n'ai pas pu ». */
  missionsFermees: string[];
  numeroDePaie: NumeroDePaie | null;
}

const initial = (): EtatFaux => ({
  statut: 'actif',
  releves: {},
  photos: {},
  contacts: {},
  erreurs: [],
  missionsFermees: [],
  numeroDePaie: null,
});

export function lireEtat(): EtatFaux {
  const garde = localStorage.getItem(CLE_ETAT);
  const base = initial();
  if (garde) Object.assign(base, JSON.parse(garde) as Partial<EtatFaux>);
  const statut = localStorage.getItem('ntanova-faux-statut');
  if (statut) base.statut = statut as EtatFaux['statut'];
  return base;
}

export function ecrire(modifier: (etat: EtatFaux) => void): void {
  const etat = lireEtat();
  modifier(etat);
  localStorage.setItem(CLE_ETAT, JSON.stringify(etat));
}

/** Une réponse du faux serveur : la latence, et l'erreur de réseau si le téléphone n'en a pas. */
export async function reseau(): Promise<void> {
  const latence = Number(localStorage.getItem('ntanova-faux-latence') ?? 50);
  await new Promise((fin) => setTimeout(fin, latence));
  if (!navigator.onLine) throw new ErreurReseau('hors ligne');
}

export const sansSecteur = (): boolean => localStorage.getItem('ntanova-faux-sans-secteur') === '1';
