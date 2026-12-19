import type { Api } from '@/api/contrats';
import { relaisFaux } from './relais';
import { sessionFausse } from './session';

/** Le pilote « faux » : des données fictives gardées dans le navigateur, pour travailler et tester sans base ni réseau. */
export function creerApiFausse(): Api {
  return { nom: 'faux', session: sessionFausse, relais: relaisFaux };
}
