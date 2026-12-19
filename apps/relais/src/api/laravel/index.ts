import type { Api } from '@/api/contrats';
import { relaisLaravel } from '@/api/laravel/relais';
import { sessionLaravel } from '@/api/laravel/session';

/** Le pilote Laravel : le contrat de `src/api/contrats.ts` parlé à l'API REST `/api/v1` (voir `src/api/README.md`). */
export function creerApiLaravel(): Api {
  return { nom: 'laravel', session: sessionLaravel, relais: relaisLaravel };
}
