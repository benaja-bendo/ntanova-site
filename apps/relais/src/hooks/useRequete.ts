import { useLiveQuery } from 'dexie-react-hooks';

/** Une requête sur la base du téléphone (IndexedDB), relancée à chaque changement ; `undefined` avant la première lecture. */
export function useRequete<T>(
  requete: () => Promise<T>,
  dependances: unknown[] = [],
): T | undefined {
  return useLiveQuery(requete, dependances);
}
