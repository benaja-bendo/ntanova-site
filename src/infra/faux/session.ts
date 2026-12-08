/**
 * Session unique du faux serveur (partagée par `/mon-compte/`, `/mon-ecole/`, `/admin/` et `/relais/`),
 * comme `ntanova-session` en production.
 *
 * - La source de vérité du faux serveur reste `utilisateur` dans `localStorage['ntanova-faux-serveur']`, pour rester
 *   compatible avec les parcours existants.
 * - Chaque écriture est aussi reflétée dans IndexedDB (`ntanova-session`, magasin `lignes`, clé `ntanova-session`) afin
 *   que l'en-tête public (`PagePublique.astro`) lise exactement le même stockage qu'en production, sans aucun code du faux
 *   serveur dans le site public.
 */
import Dexie, { type EntityTable } from 'dexie';
import type { Utilisateur } from '../../modele/ports';
import { diffuserSession } from '../../modele/session-canal';
import { repartirEnAal1 } from './double-verification';

export const CLE_FAUX_SERVEUR = 'ntanova-faux-serveur';
const CLE_IDB = 'ntanova-session';

interface Ligne {
  cle: string;
  valeur: string;
}

let base: (Dexie & { lignes: EntityTable<Ligne, 'cle'> }) | null = null;
function baseSession() {
  if (!base) {
    base = new Dexie(CLE_IDB) as Dexie & { lignes: EntityTable<Ligne, 'cle'> };
    base.version(1).stores({ lignes: 'cle' });
  }
  return base;
}

/** Le compte relais et administrateur du faux serveur garde son identifiant : l'administration et le relais le reconnaissent. */
export const ID_RELAIS_ADMIN = '00000000-0000-4000-8000-00000000000a';

/** Un identifiant stable par adresse : la même personne retrouve le même compte partout. */
export const idDuCompte = (email: string): string =>
  email.toLowerCase() === 'relais@exemple.test'
    ? ID_RELAIS_ADMIN
    : `00000000-0000-4000-9000-${[...email]
        .reduce((h, c) => (h * 31 + c.charCodeAt(0)) >>> 0, 7)
        .toString(16)
        .padStart(12, '0')
        .slice(-12)}`;

export function lireSessionFausse(): Utilisateur | null {
  try {
    const brut = localStorage.getItem(CLE_FAUX_SERVEUR);
    if (!brut) return null;
    const e = JSON.parse(brut) as { utilisateur?: { id?: unknown; email?: unknown } | null } | null;
    const u = e?.utilisateur;
    return typeof u?.id === 'string' && u.id
      ? { id: u.id, email: typeof u.email === 'string' ? u.email : null }
      : null;
  } catch {
    return null;
  }
}

async function refleterDansIndexedDb(u: Utilisateur | null): Promise<void> {
  if (typeof indexedDB === 'undefined') return;
  try {
    const db = baseSession();
    if (u) await db.lignes.put({ cle: CLE_IDB, valeur: JSON.stringify({ user: u }) });
    else await db.lignes.delete(CLE_IDB);
  } catch {
    // Environnement sans IndexedDB (tests unitaires Node) : silencieux.
  }
}

export async function ecrireSessionFausse(u: Utilisateur | null): Promise<void> {
  try {
    const brut = localStorage.getItem(CLE_FAUX_SERVEUR);
    const e = brut ? (JSON.parse(brut) as Record<string, unknown>) : {};
    e.utilisateur = u;
    localStorage.setItem(CLE_FAUX_SERVEUR, JSON.stringify(e));
  } catch {
    // Rien.
  }
  await refleterDansIndexedDb(u);
}

/** Ouvre la session unique sur le faux serveur et prévient les autres onglets. */
export async function connecterFaux(emailParDefaut: string): Promise<Utilisateur> {
  const email = localStorage.getItem('ntanova-faux-ecole-compte') ?? emailParDefaut;
  const utilisateur: Utilisateur = { id: idDuCompte(email), email };
  await ecrireSessionFausse(utilisateur);
  repartirEnAal1();
  diffuserSession({ type: 'connexion', compte: utilisateur.id });
  return utilisateur;
}

/** Ferme la session unique sur le faux serveur et prévient tous les onglets. */
export async function deconnecterFaux(): Promise<void> {
  await ecrireSessionFausse(null);
  repartirEnAal1();
  diffuserSession({ type: 'fin' });
}

/** Réinitialise la session sans diffuser (au chargement d'un scénario fictif neuf comme `?scenario=bicala`). */
export function reinitialiserSessionFausse(): void {
  try {
    const brut = localStorage.getItem(CLE_FAUX_SERVEUR);
    if (brut) {
      const e = JSON.parse(brut) as Record<string, unknown>;
      e.utilisateur = null;
      localStorage.setItem(CLE_FAUX_SERVEUR, JSON.stringify(e));
    }
  } catch {
    // Rien.
  }
  void refleterDansIndexedDb(null);
}
