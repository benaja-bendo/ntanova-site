/**
 * Le compte choisi dans « Mon compte » au moment d'ouvrir l'administration (lot A, 03/12/2026).
 *
 * « Mon compte » et l'administration ont deux sessions distinctes : la première vit dans l'onglet, la seconde (partagée
 * avec l'espace relais) sur l'appareil. Un autre compte peut donc être déjà ouvert côté administration. « Ouvrir
 * l'administration » note ici, pour cet onglet seulement (`sessionStorage`), le compte d'où part la personne ; à
 * l'entrée, l'administration compare et propose de changer de compte avant de lire la moindre donnée. Ce n'est jamais
 * un droit : l'administration vérifie elle-même son accès et son second facteur.
 */
import type { Utilisateur } from '../../modele/ports';

export const CLE_COMPTE_CHOISI = 'ntanova-compte-choisi';

export interface CompteChoisi {
  id: string;
  email: string | null;
}

function stockage(): Storage | null {
  try {
    return typeof sessionStorage !== 'undefined' ? sessionStorage : null;
  } catch {
    return null;
  }
}

export function noterCompteChoisi(compte: Utilisateur): void {
  try {
    stockage()?.setItem(
      CLE_COMPTE_CHOISI,
      JSON.stringify({ id: compte.id, email: compte.email ?? null } satisfies CompteChoisi),
    );
  } catch {
    // Stockage refusé : l'administration ne pourra pas comparer, elle garde son propre contrôle.
  }
}

export function lireCompteChoisi(): CompteChoisi | null {
  try {
    const brut = stockage()?.getItem(CLE_COMPTE_CHOISI);
    if (!brut) return null;
    const lu = JSON.parse(brut) as Partial<CompteChoisi> | null;
    if (!lu || typeof lu.id !== 'string' || !lu.id) return null;
    return { id: lu.id, email: typeof lu.email === 'string' ? lu.email : null };
  } catch {
    return null;
  }
}

export function oublierCompteChoisi(): void {
  try {
    stockage()?.removeItem(CLE_COMPTE_CHOISI);
  } catch {
    // Rien.
  }
}
