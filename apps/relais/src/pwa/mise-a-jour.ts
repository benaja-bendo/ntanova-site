/**
 * La mise à jour de l'application installée. Le service worker (généré par vite-plugin-pwa, `registerType: 'prompt'`)
 * installe la nouvelle version en attente : la page ouverte garde son code jusqu'à ce que le relais décide de recharger.
 * Jamais de rechargement tout seul : une saisie ne se coupe pas.
 */
import { create } from 'zustand';
import { registerSW } from 'virtual:pwa-register';

/** Un téléphone resté ouvert demande de temps en temps s'il existe une nouvelle version. */
const VERIFICATION_MS = 15 * 60_000;

interface EtatMiseAJour {
  /** Vrai quand une nouvelle version est installée et attend le relais. */
  disponible: boolean;
  /** Active la nouvelle version et recharge la page. */
  appliquer: () => void;
}

export const useMiseAJour = create<EtatMiseAJour>(() => ({
  disponible: false,
  appliquer: () => location.reload(),
}));

/** Enregistre le service worker. Sans effet en développement, où il n'y en a pas. */
export function demarrerLaMiseAJour(): void {
  if (!import.meta.env.PROD || !('serviceWorker' in navigator)) return;

  const activer = registerSW({
    onNeedRefresh() {
      useMiseAJour.setState({ disponible: true });
    },
    onRegisteredSW(_adresse, inscription) {
      if (!inscription) return;
      // Le navigateur ne cherche une nouvelle version qu'à l'ouverture d'une page : on la demande aussi quand
      // le réseau revient, quand l'application repasse devant, et de temps en temps. Sans réseau, rien ne se passe.
      const verifier = () => void inscription.update().catch(() => undefined);
      addEventListener('online', verifier);
      document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') verifier();
      });
      setInterval(verifier, VERIFICATION_MS);
    },
  });

  useMiseAJour.setState({ appliquer: () => void activer(true) });
}
