import { useEffect } from 'react';
import { useSession } from '@/stores/session';
import { useSynchro } from '@/stores/synchro';

const INTERVALLE_MS = 3 * 60_000;

/** Relit le serveur et envoie ce qui attend : à l'ouverture, au retour du réseau, puis toutes les trois minutes. */
export function useCycleDeSynchro(): void {
  const api = useSession((s) => s.api);
  const utilisateur = useSession((s) => s.utilisateur);
  const lancer = useSynchro((s) => s.lancer);
  useEffect(() => {
    if (!api || !utilisateur) return;
    lancer();
    addEventListener('online', lancer);
    const minuterie = setInterval(lancer, INTERVALLE_MS);
    return () => {
      removeEventListener('online', lancer);
      clearInterval(minuterie);
    };
  }, [api, utilisateur, lancer]);
}
