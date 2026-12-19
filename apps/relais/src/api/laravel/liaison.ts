import Dexie, { type Table } from 'dexie';

/** Ni mot de passe, ni jeton de session, ni adresse personnelle. Seul l'auteur peut retrouver ses brouillons. */
export type Liaison =
  | { cle: 'courante'; etat: 'ouverte'; id: string; reference: string }
  | { cle: 'courante'; etat: 'fermeture'; reference: string };

const db = new Dexie('ntanova-relais-connexion') as Dexie & { liaison: Table<Liaison, string> };
db.version(1).stores({ liaison: 'cle' });
export const lireLiaison = () => db.liaison.get('courante');
export const ouvrirLiaison = (id: string, reference: string) =>
  db.liaison.put({ cle: 'courante', etat: 'ouverte', id, reference });
export function verrouiller(reference: string, attendreServeur: boolean) {
  return db.transaction('rw', db.liaison, async () => {
    const actif = await lireLiaison();
    if (actif?.reference !== reference) return;
    if (attendreServeur) await db.liaison.put({ cle: 'courante', etat: 'fermeture', reference });
    else await db.liaison.delete('courante');
  });
}
