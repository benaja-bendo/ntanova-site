import { ErreurRejet, ErreurReseau, ErreurSession } from '@/domain/erreurs';
import { fermerSiOuverte } from './liaison';

export interface Preuve {
  csrf: string;
  reference: string;
}
export interface SessionVerifiee extends Preuve {
  id: string;
}

let autorisation: SessionVerifiee | null = null;
/** Simple preuve du formulaire gardée en mémoire. Le cookie HttpOnly est inaccessible à l'application. */
export function autoriser(session: SessionVerifiee | null) {
  autorisation = session;
}

interface OptionsAppel {
  methode?: 'GET' | 'POST' | 'PUT';
  json?: unknown;
  octets?: { contenu: ArrayBuffer; type: string };
  entetes?: Record<string, string>;
  delaiMs?: number;
  fermeture?: Preuve;
  auteur?: string | undefined;
}

export interface ReponseLaravel<T> {
  statut: number;
  donnees: T;
}

/** Aucun hôte fourni par une fiche, un paramètre ou une variable publique ne peut recevoir les requêtes. */
export async function appeler<T>(
  chemin: string,
  options: OptionsAppel = {},
): Promise<ReponseLaravel<T>> {
  if (!/^[a-zA-Z0-9_/-]+$/.test(chemin)) throw new Error('Chemin de collecte non reconnu.');
  const methode = options.methode ?? (options.json === undefined ? 'GET' : 'POST');
  const headers: Record<string, string> = { Accept: 'application/json', ...options.entetes };
  const preuve = options.fermeture ?? autorisation;
  if (methode !== 'GET') {
    if (!preuve || (!options.fermeture && (!autorisation || options.auteur !== autorisation.id))) {
      throw new ErreurSession('Le compte a changé.');
    }
    headers['X-CSRF-TOKEN'] = preuve.csrf;
    if (autorisation && !options.fermeture) headers['X-Relais-Auteur'] = autorisation.id;
  }
  let body: BodyInit | undefined;
  if (options.octets) {
    headers['Content-Type'] = options.octets.type;
    body = options.octets.contenu;
  } else if (options.json !== undefined) {
    headers['Content-Type'] = 'application/json';
    body = JSON.stringify(options.json);
  }
  const controle = new AbortController();
  const minuterie = setTimeout(() => controle.abort(), options.delaiMs ?? 20_000);
  let reponse: Response;
  let texte: string;
  try {
    reponse = await fetch('/api/v1/' + chemin, {
      method: methode,
      credentials: 'same-origin',
      mode: 'same-origin',
      cache: 'no-store',
      redirect: 'error',
      // Ouverte depuis le téléphone, la page peut porter « no-referrer » : Safari enverrait « Origin: null », refusé.
      referrerPolicy: 'same-origin',
      headers,
      ...(body === undefined ? {} : { body }),
      signal: controle.signal,
    });
    texte = await reponse.text();
  } catch {
    throw new ErreurReseau('Le serveur ne répond pas. Vos fiches restent sur ce téléphone.');
  } finally {
    clearTimeout(minuterie);
  }
  const statut = reponse.status;
  async function interrompreSession() {
    if (!preuve || options.fermeture) return;
    if (autorisation?.reference === preuve.reference) autoriser(null);
    await fermerSiOuverte(preuve.reference);
  }
  if (statut === 401 || statut === 419) {
    await interrompreSession();
    throw new ErreurSession('Reconnectez-vous au compte de cette fiche.');
  }
  if (statut !== 204 && !reponse.headers.get('content-type')?.includes('application/json')) {
    throw new Error('Le service de collecte est indisponible.');
  }
  const donnees: unknown = texte ? JSON.parse(texte) : null;
  if (reponse.ok) return { statut, donnees: donnees as T };
  const erreur = donnees as { message?: string; code?: string } | null;
  if (statut === 403 && erreur?.code === 'acces_inactif') {
    await interrompreSession();
    throw new ErreurSession('Accès relais suspendu.');
  }
  if ([403, 404, 409, 413, 422].includes(statut)) {
    const message =
      statut === 409
        ? 'Cet identifiant correspond à un envoi différent. Contactez NTanova.'
        : statut === 404
          ? 'La fiche associée est introuvable pour ce compte.'
          : erreur?.message || 'Vérifiez les informations de la fiche.';
    throw new ErreurRejet(erreur?.code ?? String(statut), message);
  }
  throw new Error('Service de collecte indisponible (' + statut + ').');
}
