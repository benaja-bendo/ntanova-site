/**
 * Le kit du rendez-vous (étape 6 du chantier « page de l'école », D1, ticket 252) : ce que NTanova remet ou montre à une école
 * pendant le rendez-vous, sans compte : le lien de sa page, son QR, l'affiche A4 et un message prêt. Pur : ni DOM, ni réseau.
 *
 * Le lien du kit est le lien court `/ecoles/<numéro>/` : il survit à un changement de nom ou de lieu (ticket 147), ce qu'exige
 * un QR imprimé. Il vise toujours le site public, même construit pour essai.
 */

/** L'adresse du site public, celle d'`astro.config.mjs` (`site`) : un test les compare. */
export const ADRESSE_DU_SITE = 'https://ntanova.com';

/** `https://ntanova.com/ecoles/482913/` : le lien canonique et stable d'une page, celui du QR et de l'affiche. */
export function lienDeLaPage(numero: string | number, site: string = ADRESSE_DU_SITE): string {
  return `${site.replace(/\/+$/, '')}/ecoles/${numero}/`;
}

/** Le QR d'une page publiée, construit avec le site (SVG). */
export const cheminDuQr = (numero: string | number): string => `/partage/qr/${numero}.svg`;

/** L'affiche A4 d'une page confirmée, construite avec le site (une page à imprimer, sans JavaScript). */
export const cheminDeLAffiche = (numero: string | number): string => `/partage/affiche/${numero}/`;

/** L'état de confirmation d'une page, tel que la base l'écrit (`verification_state`, `verified_on`). */
export interface Confirmation {
  etat: string | null | undefined;
  verifieeLe: string | null | undefined;
}

/**
 * L'affiche parle au nom de l'école (« Retrouvez notre école ») : elle reste un cadeau pour une page confirmée par la direction
 * (registre, 29/10 et 09/11). La planche « Kit du rendez-vous » du 29/11 la montre sur une page mince : renversement soumis au
 * fondateur (ticket 252, question 6), non appliqué.
 *
 * Un seul critère, celui de la construction, pour l'admin et pour le site : l'état « verifiee » **et** sa date. Le kit ne
 * propose donc jamais une affiche que la construction ne fera pas.
 */
export const afficheDisponible = (c: Confirmation): boolean =>
  c.etat === 'verifiee' && !!c.verifieeLe;

/**
 * Ce que le kit sait de l'affiche d'une page confirmée : la construction la sert-elle déjà ? Une page confirmée à l'instant
 * n'a son affiche qu'après la prochaine mise à jour du site ; d'ici là, le kit le dit au lieu de donner un lien mort.
 */
export type EtatDeLAffiche = 'reservee' | 'verification' | 'servie' | 'en_attente';

/**
 * Le message prêt qui envoie à la direction le lien de sa page. On ne vous demande rien pour votre page (D2, 29/11). Jamais un
 * lien privé : seulement l'adresse publique.
 */
export function messageDeLaPage(nom: string, lien: string): string {
  return (
    `Bonjour, c’est NTanova. Voici la page de ${nom} sur NTanova\u00a0: ${lien}\n` +
    'Vous pouvez envoyer ce lien aux parents qui vous demandent vos informations. ' +
    'Une information manque ou est fausse\u00a0? Répondez à ce message\u00a0: nous la relisons avant de la publier. ' +
    'On ne vous demande rien pour votre page.'
  );
}

/** Ce que montre la page, d'après la construction : l'affiche ne promet que cela. */
export interface ContenuDeLaPage {
  frais: boolean;
  inscriptions: boolean;
  plan: boolean;
  photos: boolean;
}

/** Les lignes cochées de l'affiche, dans l'ordre de la planche ; une rubrique absente de la page n'y est jamais promise. */
export function elementsDeLAffiche(c: ContenuDeLaPage): string[] {
  return [
    c.frais && 'Nos frais',
    c.inscriptions && 'Nos dates d’inscription',
    c.plan && 'Notre adresse et le plan',
    c.photos && 'Nos photos',
  ].filter((x): x is string => typeof x === 'string');
}

/** Le déroulé du rendez-vous, rappelé dans le kit (planche du 29/11, cadrage, § 7). */
export const DEROULE_DU_RENDEZ_VOUS = [
  'Montrer sa page, sur son téléphone.',
  'Faire corriger une vraie information.',
  '« Montrez-moi le dernier dossier incomplet : comment l’avez-vous traité ? »',
] as const;
