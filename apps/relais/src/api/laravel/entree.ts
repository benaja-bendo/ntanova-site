import { creerApiLaravel } from './index';
export type { Api, PortRelais, PortSession, EtatSession } from '../contrats';

const api = creerApiLaravel();
export async function obtenirApi() {
  return api;
}
