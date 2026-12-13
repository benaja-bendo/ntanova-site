/**
 * La source des intentions de publication (ticket 311, essai) : la base, par le relevé. Sans jeton ou sans base, il n'y en
 * a pas et le registre ne relève rien.
 */
import { obtenirRelevePublication } from '../infra/index';
import type { Intention, IssueDIntention } from '../modele/publication';
import type { EnvPublication } from './environnement';
import { base } from './rendu';

export interface SourceDesIntentions {
  lire(): Promise<Intention[]>;
  clore(id: string, issue: IssueDIntention, erreur: string | null): Promise<void>;
}

export function sourceDe(env: EnvPublication): SourceDesIntentions | null {
  const jeton = env.PUBLICATION_RELEVE_JETON;
  const b = base();
  if (!jeton || !b) return null;
  return {
    lire: async () => (await obtenirRelevePublication()).lireIntentions(b, jeton),
    clore: async (id, issue, erreur) =>
      (await obtenirRelevePublication()).cloreIntention(b, jeton, id, issue, erreur),
  };
}
