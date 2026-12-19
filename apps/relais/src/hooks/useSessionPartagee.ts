import { useEffect } from 'react';
import { ecouterSession } from '@/domain/session-canal';
import { useSession } from '@/stores/session';

/**
 * Déconnexion ou changement de compte dans un autre onglet (`BroadcastChannel`) : l'écran se ferme ou se rouvre, sans
 * jamais toucher aux fiches locales.
 */
export function useSessionPartagee(): void {
  const api = useSession((s) => s.api);
  const utilisateur = useSession((s) => s.utilisateur);
  useEffect(() => {
    if (!utilisateur || api?.nom !== 'laravel') return;
    // Un retour arrière ne doit pas montrer l'ancien dossier pendant la revalidation.
    let actif = true;
    let generation = 0;
    const masquer = () => {
      generation++;
      document.body.inert = true;
      document.body.style.visibility = 'hidden';
    };
    const montrer = () => {
      document.body.inert = false;
      document.body.style.visibility = '';
    };
    const verifier = async () => {
      if (document.hidden) return;
      const demande = ++generation;
      const etat = await api.session.etat().catch(() => 'reconnecter');
      if (!actif || generation !== demande) return;
      if (etat === 'reconnecter') useSession.getState().surDeconnexion();
      else montrer();
    };
    const visibilite = () => {
      if (document.hidden) masquer();
      else void verifier();
    };
    const retour = (ev: PageTransitionEvent) => {
      if (ev.persisted) void verifier();
    };
    document.addEventListener('visibilitychange', visibilite);
    window.addEventListener('pagehide', masquer);
    window.addEventListener('pageshow', retour);
    return () => {
      actif = false;
      document.removeEventListener('visibilitychange', visibilite);
      window.removeEventListener('pagehide', masquer);
      window.removeEventListener('pageshow', retour);
      montrer();
    };
  }, [api, utilisateur]);

  useEffect(() => {
    if (!api) return;
    return ecouterSession((ev) => {
      const { utilisateur: moi, surDeconnexion, surConnexion } = useSession.getState();
      if (api.nom === 'laravel') {
        if (moi) surDeconnexion();
        return;
      }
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
