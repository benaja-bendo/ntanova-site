import Dexie, { type Table } from 'dexie';
import { diffuserSession } from '@/domain/session-canal';

/** Ni mot de passe, ni jeton de session, ni adresse personnelle. Seul l'auteur peut retrouver ses brouillons. */
export type Liaison =
  | { cle: 'courante'; etat: 'ouverte'; id: string; reference: string }
  | { cle: 'courante'; etat: 'fermeture'; reference: string };

const db = new Dexie('ntanova-relais-connexion') as Dexie & { liaison: Table<Liaison, string> };
db.version(1).stores({ liaison: 'cle' });
export const lireLiaison = () => db.liaison.get('courante');
// Une réponse ancienne ne remplace ni un verrou, ni la connexion gagnante d'un autre onglet.
export function ouvrirLiaison(id: string, reference: string, avant: Liaison | undefined) {
  return db.transaction('rw', db.liaison, async () => {
    const courante = await lireLiaison();
    if (courante?.etat === 'fermeture') return false;
    if (courante?.reference === reference) return courante.id === id;
    if (courante?.reference !== avant?.reference) return false;
    await db.liaison.put({ cle: 'courante', etat: 'ouverte', id, reference });
    return true;
  });
}
export function verrouiller(reference: string, attendreServeur: boolean) {
  return db.transaction('rw', db.liaison, async () => {
    const actif = await lireLiaison();
    if (actif?.reference !== reference) return false;
    if (attendreServeur) await db.liaison.put({ cle: 'courante', etat: 'fermeture', reference });
    else await db.liaison.delete('courante');
    return true;
  });
}

/** Une réponse à une ancienne requête ne confirme jamais une déconnexion différée. */
export async function fermerSiOuverte(reference: string) {
  const fermee = await db.transaction('rw', db.liaison, async () => {
    const active = await lireLiaison();
    if (active?.etat !== 'ouverte' || active.reference !== reference) return false;
    await db.liaison.delete('courante');
    return true;
  });
  if (fermee) diffuserSession({ type: 'fin' });
}
