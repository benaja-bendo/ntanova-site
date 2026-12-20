import { useSyncExternalStore } from 'react';

function abonnerReseau(rappel: () => void) {
  addEventListener('online', rappel);
  addEventListener('offline', rappel);
  return () => {
    removeEventListener('online', rappel);
    removeEventListener('offline', rappel);
  };
}

/** Le téléphone a-t-il du réseau ? */
export function useEnLigne(): boolean {
  return useSyncExternalStore(abonnerReseau, () => navigator.onLine);
}

function abonnerInstallation(rappel: () => void) {
  navigator.serviceWorker?.addEventListener('controllerchange', rappel);
  return () => navigator.serviceWorker?.removeEventListener('controllerchange', rappel);
}

/** Le formulaire est chargé à la demande. La connexion seule ne garantit pas sa présence sur l’appareil. */
export function useApplicationInstallee(): boolean {
  return useSyncExternalStore(abonnerInstallation, () => !!navigator.serviceWorker?.controller);
}
