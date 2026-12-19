import { useEffect } from 'react';
import { ecouterSession } from '@/domain/session-canal';
import { useSession } from '@/stores/session';

/**
 * Déconnexion ou changement de compte dans un autre onglet (`BroadcastChannel`) : l'écran se ferme ou se rouvre, sans
 * jamais toucher aux fiches locales.
 */
export function useSessionPartagee(): void {
  const api = useSession((s) => s.api);
  useEffect(() => {
    if (!api) return;
    return ecouterSession((ev) => {
      const { utilisateur: moi, surDeconnexion, surConnexion } = useSession.getState();
      if (ev.type === 'fin') {
        if (moi) surDeconnexion();
      } else if (moi && ev.compte !== moi.id) {
        surDeconnexion();
      } else if (moi === null) {
        surConnexion();
      }
    });
  }, [api]);
}
