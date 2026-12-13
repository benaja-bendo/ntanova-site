/**
 * Le relevé des intentions de publication (ticket 311, essai) : les décisions de NTanova écrivent l'intention dans la base,
 * la publication ciblée vient la lire puis la clore. Clé publique et jeton de relevé ; aucune donnée d'école ne passe ici.
 */
import type { Intention, IssueDIntention } from '../../modele/publication';
import type { Base } from './fiche-ciblee';

const DELAI_MS = 5000;

async function rpc(base: Base, nom: string, corps: unknown): Promise<unknown> {
  const r = await fetch(`${base.url}/rest/v1/rpc/${nom}`, {
    method: 'POST',
    headers: {
      apikey: base.cle,
      Authorization: `Bearer ${base.cle}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify(corps),
    redirect: 'manual',
    cache: 'no-store',
    signal: AbortSignal.timeout(DELAI_MS),
  });
  if (!r.ok) throw new Error(`Lecture de la base refusée (${r.status}).`);
  return r.status === 204 ? null : r.json();
}

export async function lireIntentions(base: Base, jeton: string): Promise<Intention[]> {
  const lignes = (await rpc(base, 'read_publication_intentions', { p_jeton: jeton })) as {
    id: string;
    public_number: number;
    rang: number;
    shifts_revision: string | null;
    genre: Intention['genre'];
  }[];
  return lignes.map((l) => ({
    id: l.id,
    numero: l.public_number,
    rang: l.rang,
    genre: l.genre,
    revision: l.shifts_revision,
  }));
}

export async function cloreIntention(
  base: Base,
  jeton: string,
  id: string,
  issue: IssueDIntention,
  erreur: string | null,
): Promise<void> {
  await rpc(base, 'close_publication_intention', {
    p_jeton: jeton,
    p_id: id,
    p_outcome: issue,
    p_error: erreur,
  });
}
