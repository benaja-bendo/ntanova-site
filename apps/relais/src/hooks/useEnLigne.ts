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
