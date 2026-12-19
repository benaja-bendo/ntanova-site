/**
 * Le petit client HTTP du pilote Laravel : un `fetch` avec limite de temps, le jeton de la session, et la traduction des
 * réponses du serveur dans les erreurs que la file d'envoi sait traiter (`ErreurReseau`, `ErreurSession`, `ErreurRejet`).
 * C'est le seul fichier du pilote qui connaît HTTP.
 *
 * Contrat d'erreur attendu du serveur Laravel (JSON `{ "code"?: string, "message": string }`) :
 * - 401 : la session est perdue ;
 * - 403 et 422 : le serveur refuse, rejouer ne sert à rien ;
 * - 409 : « déjà reçu » (un envoi rejoué) ;
 * - 5xx et tout le reste : une panne dont on ne sait rien, la fiche reste en file.
 */
import { env } from '@/config/env';
import { ErreurRejet, ErreurReseau, ErreurSession } from '@/domain/erreurs';
import { stockageSession } from '@/api/commun/stockage-session';

/** La session gardée sur le téléphone (IndexedDB) : le jeton de l'API et l'utilisateur, relus sans réseau. */
export const CLE_SESSION_LARAVEL = 'ntanova-session-laravel';

export interface SessionLaravel {
  jeton: string;
  utilisateur: { id: string; email: string | null };
}

export async function lireSessionLaravel(): Promise<SessionLaravel | null> {
  try {
    const brut = await stockageSession.getItem(CLE_SESSION_LARAVEL);
    const session = brut ? (JSON.parse(brut) as Partial<SessionLaravel>) : null;
    return session?.jeton && session.utilisateur?.id ? (session as SessionLaravel) : null;
  } catch {
    return null;
  }
}

export const ecrireSessionLaravel = (session: SessionLaravel): Promise<void> =>
  stockageSession.setItem(CLE_SESSION_LARAVEL, JSON.stringify(session));

export const effacerSessionLaravel = (): Promise<void> =>
  stockageSession.removeItem(CLE_SESSION_LARAVEL);

export interface OptionsAppel {
  methode?: 'GET' | 'POST' | 'PUT' | 'DELETE';
  /** Un corps JSON. */
  json?: unknown;
  /** Un corps brut (les octets d'une photo) et son type. */
  octets?: { contenu: ArrayBuffer; type: string };
  /** Des en-têtes en plus (les métadonnées d'une photo). */
  entetes?: Record<string, string>;
  /** La limite de temps de l'appel, en millisecondes. */
  delaiMs?: number;
  /** Sans jeton (la connexion). */
  public?: boolean;
}

export interface ReponseLaravel<T> {
  statut: number;
  donnees: T;
}

const DELAI_PAR_DEFAUT_MS = 20_000;

/** L'adresse d'une route de l'API. */
export function adresseApi(chemin: string): string {
  if (!env.laravelUrl) throw new Error('VITE_LARAVEL_URL manque (voir .env.example).');
  return `${env.laravelUrl.replace(/\/+$/, '')}/api/v1/${chemin.replace(/^\/+/, '')}`;
}

interface CorpsErreur {
  code?: string;
  message?: string;
}

async function lireCorps(reponse: Response): Promise<unknown> {
  if (reponse.status === 204) return null;
  const texte = await reponse.text().catch(() => '');
  if (!texte) return null;
  try {
    return JSON.parse(texte) as unknown;
  } catch {
    return null;
  }
}

/** Appelle l'API. Rend `{ statut, donnees }` pour un succès (2xx) et pour 409 (« déjà reçu »), sinon lève l'erreur traduite. */
export async function appeler<T>(
  chemin: string,
  options: OptionsAppel = {},
): Promise<ReponseLaravel<T>> {
  const entetes: Record<string, string> = { Accept: 'application/json', ...options.entetes };
  if (!options.public) {
    const session = await lireSessionLaravel();
    if (!session) throw new ErreurSession('Pas de session.');
    entetes['Authorization'] = `Bearer ${session.jeton}`;
  }
  let corps: BodyInit | undefined;
  if (options.octets) {
    entetes['Content-Type'] = options.octets.type;
    corps = options.octets.contenu;
  } else if (options.json !== undefined) {
    entetes['Content-Type'] = 'application/json';
    corps = JSON.stringify(options.json);
  }

  const controle = new AbortController();
  const minuterie = setTimeout(() => controle.abort(), options.delaiMs ?? DELAI_PAR_DEFAUT_MS);
  let reponse: Response;
  try {
    reponse = await fetch(adresseApi(chemin), {
      method: options.methode ?? (corps === undefined ? 'GET' : 'POST'),
      headers: entetes,
      ...(corps === undefined ? {} : { body: corps }),
      signal: controle.signal,
    });
  } catch (e) {
    // Réseau coupé, serveur injoignable, limite de temps dépassée : la fiche reste en file.
    throw new ErreurReseau(e instanceof Error ? e.message : 'réseau');
  } finally {
    clearTimeout(minuterie);
  }

  const donnees = (await lireCorps(reponse)) as T;
  if (reponse.ok || reponse.status === 409) return { statut: reponse.status, donnees };

  const erreur = (donnees ?? {}) as CorpsErreur;
  const message = erreur.message ?? '';
  if (reponse.status === 401) throw new ErreurSession(message || 'session');
  if (reponse.status === 403 || reponse.status === 422) {
    throw new ErreurRejet(erreur.code ?? String(reponse.status), message);
  }
  throw new Error(`${reponse.status} : ${message || reponse.statusText}`);
}
