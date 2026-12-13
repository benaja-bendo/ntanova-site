import { obtenirPhotoPublique } from '../infra/index';
import { preparerEnseignes } from './photos';

// Uniquement les routes statiques. En développement, relire à chaque requête.
export const enseigne = import.meta.env.DEV
  ? (id: string) => preparerEnseignes(obtenirPhotoPublique)(id)
  : preparerEnseignes(obtenirPhotoPublique);
