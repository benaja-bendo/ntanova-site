/**
 * Les fonctions de la base données au service, et elles seules : réserver, marquer, pour les alertes puis pour les invitations.
 * Par l'API, avec la clé secrète du service. Une erreur ne reprend jamais le corps d'une réponse.
 */
import { lireReservationInvitations, type RegistreInvitations } from './invitations.ts';
import { lireReservation, type Registre } from './service.ts';

export interface ReglagesRegistre {
  url: string;
  cle: string;
  delaiMs?: number;
}

function appelant(r: ReglagesRegistre, appel: typeof fetch) {
  return  async (nom: string, parametres: Record<string, unknown>, signal?: AbortSignal): Promise<unknown> => {
    const reponse = await appel(`${r.url.replace(/\/+$/, '')}/rest/v1/rpc/${nom}`, {
      method: 'POST',
      headers: {
        'content-type': 'application/json',
        apikey: r.cle,
        // Une clé `sb_secret_…` n'est pas un jeton : elle ne va que dans `apikey`. Une ancienne clé (locale) est un jeton.
        ...(r.cle.startsWith('sb_') ? {} : { authorization: `Bearer ${r.cle}` }),
      },
      body: JSON.stringify(parametres),
      signal: AbortSignal.any([AbortSignal.timeout(r.delaiMs ?? 10_000), ...(signal ? [signal] : [])]),
    });
    if (!reponse.ok) {
      await reponse.body?.cancel();
      throw new Error(`registre ${reponse.status}`);
    }
    return reponse.json();
  };
}

export function creerRegistre(r: ReglagesRegistre, appel: typeof fetch = fetch): Registre {
  const rpc = appelant(r, appel);
  return {
    async reserver(nombre, signal) {
      return lireReservation(await rpc('claim_public_request_notices', { p_limit: nombre }, signal));
    },
    async marquer(bail, resultat, signal) {
      return (
        (await rpc('report_public_request_notice', { p_lease: bail, p_result: resultat }, signal)) === true
      );
    },
  };
}

export function creerRegistreInvitations(
  r: ReglagesRegistre,
  appel: typeof fetch = fetch,
): RegistreInvitations {
  const rpc = appelant(r, appel);
  return {
    async reserver(nombre, signal) {
      return lireReservationInvitations(await rpc('claim_school_invitation_mails', { p_limit: nombre }, signal));
    },
    async marquer(bail, resultat, signal) {
      return (
        (await rpc('report_school_invitation_mail', { p_lease: bail, p_result: resultat }, signal)) === true
      );
    },
  };
}
