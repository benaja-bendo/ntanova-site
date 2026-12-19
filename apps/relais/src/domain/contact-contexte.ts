/**
 * Le contexte d'une arrivée sur `/contact/` (retours d'essai du 02/12/2026) : quel geste amène la personne, quelle fiche
 * publiée est concernée, ou quel code de liaison à 4 chiffres elle transmet.
 *
 * Pur : ni réseau, ni écran. Seuls des codes d'une liste fermée, le numéro public d'une fiche et un code de liaison à
 * quatre chiffres passent dans l'adresse. Jamais un nom, un numéro privé, un courriel, un diagnostic relais ou un texte écrit.
 */
import type { Valeur } from '@/domain/listes';
import type { FicheConcernee } from '@/domain/envoi-public';

export const MOTIFS_CONTACT = [
  'completer',
  'maj',
  'prospectus',
  'confirmer',
  'frais',
  'photos',
  'mot',
  'liaison',
  'raconter',
  'relais',
  'relais-activation',
  'relais-compte',
  'relais-position',
  'relais-tests',
] as const;

export type MotifContact = (typeof MOTIFS_CONTACT)[number];

export interface InfoMotif {
  readonly titre: string;
  readonly aide: string;
  readonly sujetParDefaut: Valeur<'public_request_subject'>;
  /** Vrai quand le geste implique l'envoi de photos ou d'un document que le formulaire ne reçoit pas. */
  readonly piecesJointes?: boolean;
}

export const INFO_MOTIF: Readonly<Record<MotifContact, InfoMotif>> = {
  completer: {
    titre: 'Compléter cette fiche',
    aide: 'Précisez ce que vous souhaitez ajouter ou confirmer (horaires, frais, contact, photos). Pour envoyer des photos, choisissez WhatsApp ou l’e-mail.',
    sujetParDefaut: 'ecole',
  },
  maj: {
    titre: 'Mettre à jour cette fiche',
    aide: 'Indiquez ce qui a changé sur cette fiche. Pour envoyer des photos, choisissez WhatsApp ou l’e-mail.',
    sujetParDefaut: 'ecole',
  },
  prospectus: {
    titre: 'Envoyer un prospectus',
    aide: 'Le formulaire du site ne reçoit pas de photo. Envoyez la photo du prospectus sur WhatsApp ou par e-mail (le numéro de la fiche est gardé), ou écrivez-nous ici.',
    sujetParDefaut: 'ecole',
    piecesJointes: true,
  },
  confirmer: {
    titre: 'Confirmer la fiche de mon école',
    aide: 'Indiquez le nom de l’école, sa localité et votre fonction. Un accord se confirme ensuite avec une personne de NTanova.',
    sujetParDefaut: 'ecole',
  },
  frais: {
    titre: 'Confirmer les frais de mon école',
    aide: 'Indiquez le nom de l’école, vos frais par cycle et la période. Les frais ne paraissent qu’avec votre OUI daté.',
    sujetParDefaut: 'ecole',
  },
  photos: {
    titre: 'Envoyer des photos ou un contact',
    aide: 'Le formulaire du site ne reçoit pas de pièce jointe. Envoyez vos photos sur WhatsApp ou par e-mail en nommant l’école, ou écrivez-nous ici pour convenir de l’envoi.',
    sujetParDefaut: 'ecole',
    piecesJointes: true,
  },
  mot: {
    titre: 'Remettre le mot de la direction',
    aide: 'Écrivez le texte souhaité avec le nom de l’école et votre fonction, ou envoyez-le sur WhatsApp ou par e-mail.',
    sujetParDefaut: 'ecole',
  },
  liaison: {
    titre: 'Code de fiche de liaison',
    aide: 'Ce code n’ouvre aucun accès et ne confirme rien : transmettez-le par le formulaire, sur WhatsApp ou par e-mail pour relire la fiche avec NTanova.',
    sujetParDefaut: 'ecole',
  },
  raconter: {
    titre: 'Raconter votre dernière rentrée',
    aide: 'Ce qui a pris du temps ou coincé, sans nom ni document d’élève. Cela n’engage à rien.',
    sujetParDefaut: 'outils',
  },
  relais: {
    titre: 'Question de relais',
    aide: 'Expliquez votre question ou votre souci avec l’application ou une fiche.',
    sujetParDefaut: 'autre',
  },
  'relais-activation': {
    titre: 'Activer mon compte relais',
    aide: 'Indiquez l’adresse Google avec laquelle vous êtes connecté : nous retrouvons votre compte et l’activons après votre formation.',
    sujetParDefaut: 'site',
  },
  'relais-compte': {
    titre: 'Compte relais suspendu',
    aide: 'Indiquez l’adresse Google de votre compte pour que l’équipe vous réponde.',
    sujetParDefaut: 'site',
  },
  'relais-position': {
    titre: 'Position bloquée (espace relais)',
    aide: 'Indiquez votre téléphone, votre navigateur et le message affiché, ou collez le détail copié depuis l’application.',
    sujetParDefaut: 'site',
  },
  'relais-tests': {
    titre: 'Test du téléphone (espace relais)',
    aide: 'Indiquez quel test a échoué, votre téléphone et votre navigateur, ou collez le détail copié depuis l’application.',
    sujetParDefaut: 'site',
  },
};

export function estMotifContact(v: unknown): v is MotifContact {
  return (MOTIFS_CONTACT as readonly unknown[]).includes(v);
}

/** Un code de fiche de liaison : exactement quatre chiffres, rien d'autre. */
export function lireCodeLiaison(v: unknown): string | null {
  return typeof v === 'string' && /^\d{4}$/.test(v) ? v : null;
}

export interface ContexteContact {
  fiche: FicheConcernee | null;
  motif: MotifContact | null;
  code: string | null;
}

export function aUnContexteContact(ctx: ContexteContact): boolean {
  return ctx.fiche !== null || ctx.motif !== null || ctx.code !== null;
}

/** Une ligne courte qui résume le contexte (confirmation, en-tête du message envoyé, copie). */
export function enTeteContexteContact(ctx: ContexteContact): string {
  const morceaux: string[] = [];
  if (ctx.fiche) morceaux.push(`Fiche : ${ctx.fiche.nom} (n° ${ctx.fiche.numero})`);
  if (ctx.code) morceaux.push(`Code de fiche de liaison : ${ctx.code}`);
  else if (ctx.motif) morceaux.push(INFO_MOTIF[ctx.motif].titre);
  return morceaux.join(' · ');
}

const LIEU_A_DIRE = 'Nom : … Ville ou localité : …';

/**
 * Le message prérempli pour WhatsApp (et le corps de l'e-mail), construit à partir du seul contexte public : jamais ce que la
 * personne a saisi dans le formulaire, ni coordonnée privée, ni diagnostic relais.
 */
export function messageCanalContact(ctx: ContexteContact, origineSite: string): string {
  const { fiche, motif, code } = ctx;
  const urlFiche = fiche ? `${origineSite.replace(/\/$/, '')}${fiche.lien}` : '';
  const lieu = fiche?.lieu ? ` (${fiche.lieu})` : '';

  if (fiche) {
    if (motif === 'maj') {
      return `Bonjour NTanova, je dirige ${fiche.nom}${lieu}, et je souhaite mettre à jour sa fiche (n° ${fiche.numero}) : ${urlFiche}`;
    }
    if (motif === 'prospectus') {
      return `Bonjour NTanova, voici la photo du prospectus de ${fiche.nom}${lieu} (n° ${fiche.numero}, ${urlFiche}) : `;
    }
    if (motif === 'completer') {
      return `Bonjour NTanova, je dirige ${fiche.nom}${lieu}, et je souhaite compléter sa fiche (n° ${fiche.numero}) : ${urlFiche}`;
    }
    return `Bonjour NTanova, au sujet de la fiche ${fiche.nom}${lieu} (n° ${fiche.numero}, ${urlFiche}) : `;
  }

  if (motif === 'liaison' || code) {
    return code
      ? `Bonjour NTanova, voici le code de ma fiche de liaison : ${code}`
      : 'Bonjour NTanova, j’ai un code de fiche de liaison : ';
  }

  switch (motif) {
    case 'confirmer':
      return `Bonjour NTanova, je dirige un établissement au Congo-Brazzaville et je souhaite relire et confirmer sa fiche. ${LIEU_A_DIRE} Ma fonction : …`;
    case 'frais':
      return `Bonjour NTanova, je souhaite confirmer les frais de mon école. ${LIEU_A_DIRE} Période : …`;
    case 'photos':
      return `Bonjour NTanova, je souhaite envoyer des photos ou le contact de mon école. ${LIEU_A_DIRE}`;
    case 'mot':
      return `Bonjour NTanova, je souhaite remettre le mot de la direction pour la fiche de mon école. ${LIEU_A_DIRE}`;
    case 'raconter':
      return 'Bonjour NTanova, je dirige ou travaille dans une école et je souhaite vous raconter notre dernière rentrée : ';
    case 'relais':
      return 'Bonjour NTanova, je suis relais et j’ai une question : ';
    case 'relais-activation':
      return 'Bonjour NTanova, je viens de me connecter à l’espace relais et je souhaite activer mon compte. Adresse Google : ';
    case 'relais-compte':
      return 'Bonjour NTanova, mon compte relais est suspendu et je souhaite en savoir plus. Adresse Google : ';
    case 'relais-position':
      return 'Bonjour NTanova, la position est bloquée dans l’espace relais. Téléphone et navigateur : ';
    case 'relais-tests':
      return 'Bonjour NTanova, un test du téléphone a échoué dans l’espace relais. Téléphone, navigateur et résultat : ';
    default:
      return 'Bonjour NTanova, ';
  }
}

/** L'objet d'un e-mail `mailto:` quand un contexte est connu. */
export function objetMailContact(ctx: ContexteContact): string {
  const resume = enTeteContexteContact(ctx);
  return resume ? `NTanova · ${resume}` : 'NTanova · Contact';
}

/** Le lien `mailto:` avec son objet et son corps quand un contexte est connu ; l'adresse nue sinon. */
export function lienMailtoContact(
  courriel: string,
  ctx: ContexteContact,
  origineSite: string,
): string {
  if (!aUnContexteContact(ctx)) return `mailto:${courriel}`;
  const objet = encodeURIComponent(objetMailContact(ctx));
  const corps = encodeURIComponent(messageCanalContact(ctx, origineSite));
  return `mailto:${courriel}?subject=${objet}&body=${corps}`;
}
