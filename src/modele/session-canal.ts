/**
 * Canal entre onglets pour la session unique de l'appareil (`BroadcastChannel`).
 *
 * Tous les espaces (`/mon-compte/`, `/mon-ecole/`, `/admin/`, `/relais/`) et l'en-tête du site public partagent
 * la même session sur l'appareil (`ntanova-session`). Ce canal prévient immédiatement les autres onglets quand :
 * - la personne se déconnecte (`fin`) : tous les onglets ouverts se ferment aussitôt, même hors ligne ;
 * - un compte se connecte (`connexion`) : les onglets ouverts sur un autre compte se vident sans mêler deux identités.
 */

export const CANAL_SESSION = 'ntanova-session-canal';

export type EvenementSession = { type: 'fin' } | { type: 'connexion'; compte: string };

/** Prévient les autres onglets du même navigateur ; silencieux si `BroadcastChannel` est absent ou refusé. */
export function diffuserSession(evenement: EvenementSession): void {
  if (typeof BroadcastChannel === 'undefined') return;
  try {
    const canal = new BroadcastChannel(CANAL_SESSION);
    canal.postMessage(evenement);
    canal.close();
  } catch {
    // Contexte sans canal entre onglets : l'onglet courant continue normalement.
  }
}

/** S'abonne aux changements de session venus d'un autre onglet ; rend la fonction de désabonnement. */
export function ecouterSession(rappel: (evenement: EvenementSession) => void): () => void {
  if (typeof BroadcastChannel === 'undefined') return () => {};
  try {
    const canal = new BroadcastChannel(CANAL_SESSION);
    canal.onmessage = (ev: MessageEvent<EvenementSession>) => {
      const d = ev.data;
      if (!d || typeof d !== 'object') return;
      if (d.type === 'fin' || (d.type === 'connexion' && typeof d.compte === 'string')) rappel(d);
    };
    return () => canal.close();
  } catch {
    return () => {};
  }
}
