/**
 * La session de l'appareil : l'API branchée, le compte connecté et ce qui suit une connexion ou une déconnexion.
 * `utilisateur` : `undefined` avant la première lecture, `null` sans compte.
 *
 * Avec Laravel, seul le serveur relie les sessions des différents espaces. La liaison locale permet le travail hors ligne.
 * Une déconnexion ou un changement de compte dans un autre onglet ferme l'écran sans toucher aux fiches gardées dans le
 * téléphone (`ntanova-relais`).
 */
import { create } from 'zustand';
import { obtenirApi, type Api } from '@/api';
import { isolerMemoire, lireMemoire, oublierLeCompteDAvant } from '@/db/base-locale';
import { journaliser } from '@/db/journal';
import type { Utilisateur } from '@/domain/types';
import { aller } from '@/lib/navigation';
import { useSynchro } from '@/stores/synchro';

interface EtatSession {
  api: Api | null;
  utilisateur: Utilisateur | null | undefined;
  /** Charge l'API et lit le compte gardé sur le téléphone (il sert aussi hors ligne). */
  demarrer: () => Promise<void>;
  /** Après une connexion réussie (ici ou dans un autre onglet). */
  surConnexion: () => void;
  /** Après « Se déconnecter » (la session est déjà fermée) : l'écran de connexion, sans état du compte d'avant. */
  surDeconnexion: () => void;
}

/** Garde les fiches locales, mais oublie les données lues sur le serveur pour un autre compte. */
async function preparerMemoire(utilisateur: Utilisateur | null): Promise<void> {
  const ancien = await lireMemoire('profil');
  if (ancien && utilisateur && ancien.id !== utilisateur.id) await oublierLeCompteDAvant();
}

export const useSession = create<EtatSession>()((set, get) => ({
  api: null,
  utilisateur: undefined,

  demarrer: async () => {
    try {
      const api = await obtenirApi();
      set({ api });
      const compte = await (api.session.ouvrir?.() ?? api.session.utilisateur());
      if (api.nom === 'laravel') isolerMemoire(compte?.id ?? null);
      else await preparerMemoire(compte);
      set({ utilisateur: compte });
    } catch (e) {
      set({ utilisateur: null });
      void journaliser('demarrage', 'api', e);
    }
  },

  surConnexion: () => {
    const { api } = get();
    if (!api) return;
    void (async () => {
      const nouveau = await api.session.utilisateur();
      await preparerMemoire(nouveau);
      set({ utilisateur: nouveau });
      useSynchro.getState().synchroniser();
    })();
  },

  surDeconnexion: () => {
    if (get().api?.nom === 'laravel') isolerMemoire(null);
    aller('missions');
    useSynchro.getState().reinitialiser();
    set({ utilisateur: null });
  },
}));
