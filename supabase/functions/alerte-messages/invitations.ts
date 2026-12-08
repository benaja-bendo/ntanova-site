/**
 * Le courrier d'une invitation à l'espace école (retours d'essai du 02/12, session 3) : pur, sans Deno ni réseau.
 *
 * Ce qu'il dit : l'établissement, le site, le rôle, la date limite, l'adresse invitée, où se connecter et qu'on peut refuser
 * (lot B des retours du 03/12 ; la relance est le même courrier). Il ne porte AUCUN
 * jeton : la preuve est l'adresse confirmée par Google au moment d'accepter. Une relance ne change donc pas de lien, et rien de
 * secret n'attend dans une boîte. Le journal ne reçoit que des nombres et des codes, jamais l'adresse.
 */
import {
  DOMAINE,
  envoyerGroupes,
  PAR_PASSAGE,
  sousLimite,
  borner,
  UUID,
  type Bilan,
  type CodeEchec,
  type Courrier,
  type Groupe,
  type Transport,
} from './service.ts';

export const ROLES = { responsable: 'Responsable', tient_la_page: 'Tient la page' } as const;
export type Role = keyof typeof ROLES;

export interface CourrierInvitation {
  bail: string;
  messageId: string;
  origine: string;
  email: string;
  etablissement: string;
  /** Nul : tout l'établissement. */
  site: string | null;
  role: Role;
  expireLe: Date;
}

export interface ReservationInvitations {
  courriers: CourrierInvitation[];
  illisibles: string[];
}

/** Les deux fonctions de la base pour les invitations. */
export interface RegistreInvitations {
  reserver(nombre: number, signal?: AbortSignal): Promise<ReservationInvitations>;
  marquer(bail: string, resultat: 'envoyee' | CodeEchec, signal?: AbortSignal): Promise<boolean>;
}

/** Une adresse sans espace, chevron, virgule ni fin de ligne : rien ne peut se glisser dans `RCPT TO` ni dans `To:`. */
export const ADRESSE = /^[^\s@<>()",;:\\]+@[a-z0-9-]+(\.[a-z0-9-]+)+$/i;
const ORIGINE = /^https?:\/\/[a-z0-9.:-]+$/;
/** Un nom affichable : ni vide, ni trop long, sans aucun caractère de contrôle (une fin de ligne glisserait un en-tête). */
const NOM = (v: unknown): v is string =>
  typeof v === 'string' &&
  v.trim().length > 0 &&
  v.length <= 200 &&
  [...v].every((c) => c.charCodeAt(0) >= 0x20 && c.charCodeAt(0) !== 0x7f);

/** Ce que la base rend, lu sans rien supposer : une ligne hors de la forme attendue n'est jamais envoyée. */
export function lireReservationInvitations(brut: unknown): ReservationInvitations {
  const o = (typeof brut === 'object' && brut !== null ? brut : {}) as Record<string, unknown>;
  if (!Array.isArray(o.mails)) throw new Error('reservation');
  const courriers: CourrierInvitation[] = [];
  const illisibles: string[] = [];
  for (const m of o.mails as Record<string, unknown>[]) {
    const bail = typeof m?.lease === 'string' && UUID.test(m.lease) ? m.lease : null;
    if (bail === null) continue;
    const { message_id: messageId, origin, email, institution, campus, role, expires_at: expire } = m;
    const expireLe = typeof expire === 'string' ? new Date(expire) : null;
    if (
      typeof messageId === 'string' &&
      UUID.test(messageId) &&
      typeof origin === 'string' &&
      ORIGINE.test(origin) &&
      typeof email === 'string' &&
      email.length <= 254 &&
      ADRESSE.test(email) &&
      NOM(institution) &&
      (campus === null || NOM(campus)) &&
      typeof role === 'string' &&
      Object.hasOwn(ROLES, role) &&
      expireLe !== null &&
      !Number.isNaN(expireLe.getTime())
    ) {
      courriers.push({
        bail,
        messageId,
        origine: origin,
        email,
        etablissement: institution.trim(),
        site: campus === null ? null : (campus as string).trim(),
        role: role as Role,
        expireLe,
      });
    } else {
      illisibles.push(bail);
    }
  }
  return { courriers, illisibles };
}

const dateLongue = (d: Date) =>
  d.toLocaleDateString('fr-FR', {
    timeZone: 'Africa/Brazzaville',
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  });

/** Le courrier, en texte simple. */
export function composerInvitation(c: CourrierInvitation): Courrier {
  const compte = `${c.origine}/mon-compte/`;
  return {
    destinataire: c.email,
    objet: `NTanova · invitation à l’espace école de ${c.etablissement}`,
    corps: [
      'Bonjour,',
      '',
      'Après vérification auprès de votre établissement, NTanova vous invite à ouvrir son espace école.',
      '',
      `Établissement : ${c.etablissement}`,
      `Site : ${c.site ?? 'tout l’établissement'}`,
      `Rôle : ${ROLES[c.role]}`,
      `À accepter avant le ${dateLongue(c.expireLe)}`,
      '',
      'Vous êtes libre d’accepter ou de refuser : rien ne s’ouvre sans votre réponse.',
      '',
      'Pour répondre :',
      `1. Ouvrez ${compte}`,
      `2. Connectez-vous avec Google, avec cette adresse : ${c.email}`,
      '   Pas encore de compte NTanova ? « Créer mon compte » le crée avec cette adresse.',
      '3. Dans « Mes espaces », l’invitation montre l’établissement, le site et le rôle : touchez « Accepter » ou « Refuser ».',
      '',
      'Déjà connecté à NTanova sur cet appareil ? L’invitation s’affiche directement dans Mon compte.',
      '',
      `L’invitation ne vaut que pour ${c.email}. Si cette adresse n’ouvre pas de compte Google, écrivez-nous depuis ${c.origine}/contact/ : NTanova vous invitera à une autre adresse.`,
      '',
      'Vous n’attendiez pas ce courrier ? Refusez l’invitation, ou ignorez-la : elle expire d’elle-même.',
      '',
      'NTanova',
      '',
    ].join('\n'),
    // Le même à chaque essai automatique ; une relance de l'administration en tire un nouveau dans la base.
    messageId: `invitation-${c.messageId}@${DOMAINE}`,
  };
}

/** Un passage des invitations, sous sa propre limite de durée. */
export async function passerInvitations(
  registre: RegistreInvitations,
  transport: Transport,
  options: { maintenant?: () => number; dureeMaxMs?: number } = {},
): Promise<Bilan> {
  return sousLimite(options, async (signal) => {
    const r = await borner(registre.reserver(PAR_PASSAGE, signal), signal);
    const groupes: Groupe[] = r.courriers.map((c) => ({ baux: [c.bail], courrier: composerInvitation(c) }));
    return envoyerGroupes(
      groupes,
      r.illisibles,
      transport,
      (bail, resultat) => registre.marquer(bail, resultat, signal),
      options,
      signal,
    );
  });
}
