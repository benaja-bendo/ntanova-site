/**
 * État de navigation propre à l'onglet (`sessionStorage`) pour « Mon compte » et « Mon école » :
 * - le site sélectionné et la rubrique ouverte dans `/mon-ecole/` (rattachés à `compteId`, ignorés pour un autre compte) ;
 * - le jeton d'une invitation pas encore acceptée (effacé dès l'acceptation, l'abandon ou la déconnexion ; gardé lors de
 *   « Changer de compte » pour que la personne invitée puisse se connecter avec la bonne adresse).
 *
 * Jamais `localStorage` ni IndexedDB : rien ne passe dans un autre onglet. Attention : un navigateur de téléphone qui
 * restaure ses onglets restaure aussi leur `sessionStorage` ; seul « Se déconnecter » garantit l'effacement.
 */

/** Les destinations de « Mon école » (lot E) : Accueil · Ma page · Suivi, « Accès et options » et « Mon profil » depuis le compte, « Quelle école, quel site ? » depuis le sélecteur. */
export type RubriqueEcole = 'accueil' | 'page' | 'suivi' | 'acces' | 'profil' | 'choisir';

export interface EtatOngletEcole {
  compteId: string;
  siteId: string | null;
  rubrique: RubriqueEcole;
}

export const CLE_ETAT_ONGLET = 'ntanova-ecole-etat';
export const CLE_INVITATION_ONGLET = 'ntanova-ecole-invitation';
export const CANAL_SESSION_ECOLE = 'ntanova-ecole';

export type MessageCanalEcole = { type: 'fin' } | { type: 'connexion'; compte: string };

const JETON = /^[0-9a-f]{64}$/;
export const RUBRIQUES_ECOLE: readonly RubriqueEcole[] = [
  'accueil',
  'page',
  'suivi',
  'acces',
  'profil',
  'choisir',
];
/** Un onglet ouvert avant le lot E garde sa place : « Vue complète » devient l'Accueil, « Horaires » Ma page. */
const ANCIENNES: Record<string, RubriqueEcole> = { tout: 'accueil', horaires: 'page' };

/** Une rubrique lue (onglet, adresse), ou `null`. */
export function rubriqueLue(brut: unknown): RubriqueEcole | null {
  if (typeof brut !== 'string') return null;
  if (RUBRIQUES_ECOLE.includes(brut as RubriqueEcole)) return brut as RubriqueEcole;
  return ANCIENNES[brut] ?? null;
}

function stockage(): Storage | null {
  try {
    return typeof sessionStorage !== 'undefined' ? sessionStorage : null;
  } catch {
    return null;
  }
}

export function lireEtatOnglet(compteId: string): {
  siteId: string | null;
  rubrique: RubriqueEcole;
} {
  try {
    const brut = stockage()?.getItem(CLE_ETAT_ONGLET);
    if (!brut) return { siteId: null, rubrique: 'accueil' };
    const lu = JSON.parse(brut) as Partial<EtatOngletEcole> | null;
    if (!lu || lu.compteId !== compteId) return { siteId: null, rubrique: 'accueil' };
    const siteId = typeof lu.siteId === 'string' && lu.siteId ? lu.siteId : null;
    return { siteId, rubrique: rubriqueLue(lu.rubrique) ?? 'accueil' };
  } catch {
    return { siteId: null, rubrique: 'accueil' };
  }
}

export function ecrireEtatOnglet(
  compteId: string,
  etat: { siteId: string | null; rubrique: RubriqueEcole },
): void {
  try {
    stockage()?.setItem(
      CLE_ETAT_ONGLET,
      JSON.stringify({
        compteId,
        siteId: etat.siteId,
        rubrique: etat.rubrique,
      } satisfies EtatOngletEcole),
    );
  } catch {
    // Stockage refusé : l'écran continue en mémoire.
  }
}

export function effacerEtatOnglet(): void {
  try {
    stockage()?.removeItem(CLE_ETAT_ONGLET);
  } catch {
    // Rien.
  }
}

export function lireInvitationOnglet(): string | null {
  try {
    const brut = stockage()?.getItem(CLE_INVITATION_ONGLET);
    if (!brut) return null;
    const j = brut.trim().toLowerCase();
    return JETON.test(j) ? j : null;
  } catch {
    return null;
  }
}

export function ecrireInvitationOnglet(jeton: string): void {
  if (!JETON.test(jeton)) return;
  try {
    stockage()?.setItem(CLE_INVITATION_ONGLET, jeton);
  } catch {
    // Rien.
  }
}

export function effacerInvitationOnglet(): void {
  try {
    stockage()?.removeItem(CLE_INVITATION_ONGLET);
  } catch {
    // Rien.
  }
}
