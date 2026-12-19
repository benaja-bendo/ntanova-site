/**
 * Le seul point d'entrée de `src/api/` pour le reste de l'application : il choisit le pilote qui parle au serveur
 * (`VITE_API_DRIVER`) et rend l'`Api` du contrat. Passer de Supabase à Laravel, c'est changer cette variable : les écrans,
 * les stores et les services ne connaissent que `contrats.ts`.
 *
 * Ajouter un pilote : un dossier dans `src/api/<nom>/` qui rend une `Api`, une ligne dans `PILOTES`, une valeur dans
 * `config/env.ts`. Chaque pilote est chargé à la demande : le build n'emporte que celui qu'on ouvre.
 */
import { env } from '@/config/env';
import type { Api } from './contrats';

export type { Api, PortRelais, PortSession, EtatSession } from './contrats';

const PILOTES: Record<typeof env.pilote, () => Promise<Api>> = {
  supabase: () => import('./supabase').then((m) => m.creerApiSupabase()),
  faux: () => import('./faux').then((m) => m.creerApiFausse()),
  laravel: () => import('./laravel').then((m) => m.creerApiLaravel()),
};

let api: Promise<Api> | null = null;

/** L'API de l'application, créée une seule fois. */
export function obtenirApi(): Promise<Api> {
  api ??= PILOTES[env.pilote]();
  return api;
}
