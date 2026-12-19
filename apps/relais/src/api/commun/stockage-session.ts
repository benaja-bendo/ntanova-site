/**
 * Où le client Supabase garde la session unique de connexion sur l'appareil : dans IndexedDB, jamais dans `localStorage`.
 * Tous les espaces (Mon compte, Mon école, espace relais, administration) partagent cette session ; le téléphone la
 * relit sans réseau (le relais reste connecté hors ligne, même si son jeton a expiré).
 *
 * Une session ouverte par la version d'avant dans `localStorage` est reprise une seule fois, puis retirée de là.
 * C'est le seul endroit du code qui touche encore `localStorage`. En cas d'IndexedDB indisponible (navigation très
 * restreinte), un repli en mémoire évite de bloquer la connexion.
 */
import Dexie, { type EntityTable } from 'dexie';

interface Ligne {
  cle: string;
  valeur: string;
}

const base = new Dexie('ntanova-session') as Dexie & { lignes: EntityTable<Ligne, 'cle'> };
base.version(1).stores({ lignes: 'cle' });
const memoire = new Map<string, string>();

async function reprendreLAncienne(cle: string): Promise<string | null> {
  try {
    if (typeof localStorage === 'undefined') return null;
    const ancienne = localStorage.getItem(cle);
    if (ancienne === null) return null;
    try {
      await base.lignes.put({ cle, valeur: ancienne });
    } catch {
      memoire.set(cle, ancienne);
    }
    localStorage.removeItem(cle);
    return ancienne;
  } catch {
    return null;
  }
}

/** Le contrat de stockage du client d'authentification (asynchrone). */
export const stockageSession = {
  async getItem(cle: string): Promise<string | null> {
    try {
      const ligne = await base.lignes.get(cle);
      return ligne ? ligne.valeur : reprendreLAncienne(cle);
    } catch {
      return memoire.get(cle) ?? reprendreLAncienne(cle);
    }
  },
  async setItem(cle: string, valeur: string): Promise<void> {
    try {
      await base.lignes.put({ cle, valeur });
      memoire.delete(cle);
    } catch {
      memoire.set(cle, valeur);
    }
  },
  async removeItem(cle: string): Promise<void> {
    memoire.delete(cle);
    try {
      await base.lignes.delete(cle);
    } catch {
      // Rien.
    }
  },
};
