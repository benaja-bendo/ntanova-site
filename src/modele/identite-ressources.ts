/**
 * Ce que Contact prérempli, la donnée de Contribution et le QR écrivent d'une école (ticket 316, publication ciblée) : son numéro
 * public et son identifiant, son nom et son étiquette, son lieu (quartier et divisions), son adresse (le `slug`) et si sa fiche est
 * vérifiée (le motif que Contact propose d'abord). Rien d'autre : ni horaires, ni numéro public de contact, ni équipements, ni logo.
 * Ces trois ressources se prouvent donc à jour par cette seule identité, même quand `updated_at` a avancé pour une autre raison.
 * L'image de partage et l'affiche en disent davantage (preuve de la fiche, niveaux, frais, plan, logo) : elles restent jugées par
 * la seule date. Pur, sans dépendance : la construction, le calcul d'une page et la visite l'appliquent aux mêmes colonnes.
 */

/** Les colonnes de la vue publique que lit l'identité : la lecture de la visite (`lireIdentitesPubliees`) les demande, ni plus ni moins. */
export interface LigneDIdentite {
  id: string;
  public_number: number;
  institution_name: string;
  label: string | null;
  slug: string;
  neighbourhood: string | null;
  division_id: string;
  division_names: readonly string[] | null;
  verification_state: string;
}

/** L'identité d'une ligne publique, écrite pour être comparée octet pour octet. */
export function identiteDeLigne(l: LigneDIdentite): string {
  return JSON.stringify([
    l.public_number,
    l.id,
    l.institution_name,
    l.label ?? null,
    l.slug,
    l.neighbourhood ?? null,
    l.division_id,
    l.division_names ?? [],
    // Le seul usage de l'état : le motif de Contact (« mettre à jour » pour une fiche vérifiée, sinon « compléter »).
    l.verification_state === 'verifiee',
  ]);
}

/** Ce que le manifeste garde d'une identité : son empreinte SHA-256, tronquée à 128 bits (32 signes). */
export async function empreinteDIdentite(identite: string): Promise<string> {
  const h = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(identite));
  return [...new Uint8Array(h).slice(0, 16)].map((o) => o.toString(16).padStart(2, '0')).join('');
}

/** Le registre peut survivre à une construction. Le choix du lien dépend aussi du manifeste courant.
 * La date distingue deux versions de la page même quand les ressources d'identité restent valides.
 * Seule l'empreinte est inscrite dans le HTML calculé. */
export function preuveDeFiche(
  identite: string,
  miseAJour: string | null,
  contactPrerempli: boolean,
): Promise<string> {
  return empreinteDIdentite(JSON.stringify([identite, miseAJour, contactPrerempli]));
}
