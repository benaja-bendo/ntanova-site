/**
 * La navigation hors des composants (les services, les stores) : le routeur s'enregistre au démarrage
 * (`app/router.tsx`), `aller` s'en sert. Dans un composant, préférer `useNavigate` et `<Link>`.
 *
 * Les adresses vivent après le dièse (`#/ajouter/2`) : une page unique, la seule à mettre en cache, qui survit à la
 * fermeture de l'onglet pendant la photo et à un rechargement.
 */
import type { DataRouter } from 'react-router';

let routeur: DataRouter | null = null;

export function enregistrerRouteur(r: DataRouter): void {
  routeur = r;
}

/** Ouvre un écran : `aller('fiches')`, `aller('ajouter/2')`. `remplacer` : sans ajouter une entrée à l'historique. */
export function aller(chemin: string, remplacer = false): void {
  void routeur?.navigate(`/${chemin.replace(/^\/+/, '')}`, { replace: remplacer });
}
