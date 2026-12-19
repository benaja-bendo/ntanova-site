/**
 * Un téléphone peut servir à deux relais (ticket #55). Les fiches non envoyées d'un relais restent sur le téléphone
 * quand il se déconnecte, mais ne sont ni vues ni envoyées sous le nom d'un autre : une fiche envoyée sous le mauvais
 * compte attribuerait la paie au mauvais relais. Des fonctions pures : la file, les écrans et le compte les appellent.
 */
import type { FicheLocale } from '@/domain/fiche';

/** Une fiche sans auteur identifié reste en attente sur l’appareil, sans attribution automatique. */
export function appartientAuCompte(
  fiche: Pick<FicheLocale, 'compteId'>,
  compteId: string | null,
): boolean {
  return Boolean(compteId) && fiche.compteId === compteId;
}

/** Le brouillon d'un compte : le plus récent des siens, jamais celui d'un autre. Le téléphone en garde un par compte. */
export function duBrouillon<T extends Pick<FicheLocale, 'etat' | 'compteId' | 'creeeLe'>>(
  fiches: readonly T[],
  compteId: string | null,
): T | undefined {
  return fiches
    .filter((f) => f.etat === 'brouillon' && appartientAuCompte(f, compteId))
    .sort((a, b) => b.creeeLe.localeCompare(a.creeeLe))[0];
}

export interface ResteSurLeTelephone {
  brouillons: number;
  aEnvoyer: number;
  refusees: number;
  total: number;
}

/** Ce que NTanova n'a pas encore reçu des fiches de ce compte : un brouillon, des fiches en file, des fiches refusées. */
export function ceQuiResteSurLeTelephone(
  fiches: readonly Pick<FicheLocale, 'etat' | 'compteId'>[],
  compteId: string | null,
): ResteSurLeTelephone {
  const siennes = fiches.filter((f) => appartientAuCompte(f, compteId));
  const brouillons = siennes.filter((f) => f.etat === 'brouillon').length;
  const aEnvoyer = siennes.filter((f) => f.etat === 'a_envoyer').length;
  const refusees = siennes.filter((f) => f.etat === 'refusee').length;
  return { brouillons, aEnvoyer, refusees, total: brouillons + aEnvoyer + refusees };
}

/** Les phrases qui précèdent « Se déconnecter » : ce qui reste sur le téléphone, et ce que la déconnexion change. */
export function avertissementDeDeconnexion(reste: ResteSurLeTelephone, enLigne: boolean): string[] {
  const phrases: string[] = [];
  if (reste.total === 0) {
    phrases.push('Toutes vos fiches sont reçues par NTanova.');
  } else {
    const detail = [
      reste.brouillons > 0 && `${reste.brouillons} brouillon${reste.brouillons > 1 ? 's' : ''}`,
      reste.aEnvoyer > 0 && `${reste.aEnvoyer} à envoyer`,
      reste.refusees > 0 && `${reste.refusees} refusée${reste.refusees > 1 ? 's' : ''}`,
    ].filter(Boolean);
    const pluriel = reste.total > 1;
    phrases.push(
      `${reste.total} fiche${pluriel ? 's ne sont' : ' n’est'} pas encore reçue${pluriel ? 's' : ''} par NTanova (${detail.join(', ')}).`,
    );
    phrases.push(
      'Vos fiches non reçues restent sur ce téléphone, mais ne partiront qu’à votre prochaine connexion avec ce compte.',
    );
  }
  if (!enLigne) {
    phrases.push(
      'Vous êtes hors ligne : sans réseau, vous ne pourrez pas vous reconnecter. Attendez d’avoir du réseau.',
    );
  }
  return phrases;
}

/**
 * Ce que dit l'écran de connexion des fiches restées dans le téléphone (de n'importe quel compte), pour que personne
 * ne les croie perdues : null quand il n'y en a aucune.
 */
export function phraseFichesEnAttente(nombre: number, sansAuteur = 0): string | null {
  if (nombre <= 0) return null;
  const bilan =
    nombre === 1 ? '1 fiche reste sur ce téléphone.' : `${nombre} fiches restent sur ce téléphone.`;
  const suite =
    nombre > sansAuteur
      ? ' Connectez-vous avec le compte utilisé pour le relevé pour vérifier son état.'
      : '';
  const alerte =
    sansAuteur > 0
      ? ' Les fiches sans auteur identifié ne peuvent pas être envoyées. Contactez NTanova.'
      : '';
  return bilan + suite + alerte;
}

/**
 * Le message qu'un relais en attente envoie à NTanova (ticket #78). NTanova n'a pas son numéro : il ne peut pas le
 * « prévenir sur WhatsApp ». C'est le relais qui écrit, avec l'adresse de son compte, que l'administration retrouve dans
 * « Relais » pour l'activer. Rien d'autre : ni prix, ni promesse.
 */
export function messageDActivation(email: string | null): string {
  return email
    ? `Bonjour, je viens de me connecter à l’espace relais avec l’adresse ${email}. Pouvez-vous activer mon compte ?`
    : 'Bonjour, je viens de me connecter à l’espace relais. Pouvez-vous activer mon compte ?';
}
