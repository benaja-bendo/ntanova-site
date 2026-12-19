/**
 * L'état de la synchronisation : relire le serveur et envoyer ce qui attend. Lancée à l'ouverture, quand le réseau revient,
 * toutes les trois minutes tant que l'application est ouverte (voir `hooks/useCycleDeSynchro.ts`), après chaque fiche
 * enregistrée et par le bouton « Envoyer maintenant ».
 */
import { create } from 'zustand';
import { journaliser } from '@/db/journal';
import type { BilanEnvoi } from '@/domain/envoi';
import { bilanDuDernierEnvoi, type ResultatEnvoi } from '@/services/file-envoi';
import { synchroniser as synchroniserTout } from '@/services/synchro';
import { useSession } from '@/stores/session';

export type EtatEnvoi = ResultatEnvoi | 'en_cours' | null;

interface EtatSynchro {
  /** Le résultat du dernier envoi : « reconnecter » affiche le bandeau de connexion. */
  envoi: EtatEnvoi;
  /** Ce que le dernier essai d'envoi a fait (fiches parties, fiches en échec) : « Envoyer maintenant » le dit. */
  bilan: BilanEnvoi | null;
  /** Vrai après la première lecture du serveur (réussie ou non). */
  premiereLecture: boolean;
  /** Lance un essai sans changer l'état affiché pendant qu'il tourne (ouverture, réseau, minuterie). */
  lancer: () => void;
  /** Le bouton « Envoyer maintenant » : montre « en cours », puis lance. */
  synchroniser: () => void;
  reinitialiser: () => void;
}

export const useSynchro = create<EtatSynchro>()((set, get) => ({
  envoi: null,
  bilan: null,
  premiereLecture: false,

  lancer: () => {
    const api = useSession.getState().api;
    if (!api) return;
    synchroniserTout(api)
      .then((resultat) => {
        if (api.nom === 'laravel') {
          const { utilisateur, surDeconnexion } = useSession.getState();
          if (!utilisateur) return;
          if (resultat === 'reconnecter') {
            surDeconnexion();
            return;
          }
        }
        set({ envoi: resultat, bilan: bilanDuDernierEnvoi() });
      })
      .catch((e: unknown) => {
        set({ envoi: 'erreur' });
        void journaliser('synchro', 'inattendue', e);
      })
      .finally(() => set({ premiereLecture: true }));
  },

  synchroniser: () => {
    set({ envoi: 'en_cours' });
    get().lancer();
  },

  reinitialiser: () => set({ envoi: null, bilan: null, premiereLecture: false }),
}));
