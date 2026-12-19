/**
 * Les portes vers Contact et l'annuaire (refonte publique, lot 3C ; centralisation sur Contact, 02/12/2026).
 * - Contact (`/contact/`) regroupe toujours les moyens de joindre NTanova (formulaire quand il est ouvert, WhatsApp, e-mail).
 * - L'annuaire (`/contribuer/`) suit `PUBLIC_FORMULAIRES` : fermé par défaut (WhatsApp), ouvert à la recette.
 *
 * Une adresse ne porte que des codes d'une liste fermée, le numéro public d'une fiche ou un code de liaison à 4 chiffres :
 * jamais un nom, un numéro de téléphone, une adresse e-mail, un diagnostic relais, une recherche ou un texte écrit.
 */
import type { MotifContact } from '@/domain/contact-contexte';
import type { Origine } from '@/domain/envoi-public';
import type { Valeur } from '@/domain/listes';

export const PAGE_CONTACT = '/contact/';
export const PAGE_CONTRIBUER = '/contribuer/';
export const PAGES_DES_FORMULAIRES = [PAGE_CONTACT, PAGE_CONTRIBUER] as const;

export interface Arrivee {
  vers: 'contact' | 'manque' | 'erreur' | 'retrait' | 'annuaire';
  depuis: Origine;
  /** Contact seulement. */
  sujet?: Valeur<'public_request_subject'>;
  /** Contact seulement : le geste d'où l'on vient (liste fermée). */
  motif?: MotifContact;
  /** Le numéro public de la fiche d'où l'on vient (annuaire ou Contact). */
  ecole?: string;
}

export function adresseDArrivee(a: Arrivee): string {
  const p = new URLSearchParams();
  if (a.vers !== 'contact' && a.vers !== 'annuaire') p.set('type', a.vers);
  if (a.vers === 'contact' && a.sujet) p.set('sujet', a.sujet);
  if (a.vers === 'contact' && a.motif) p.set('motif', a.motif);
  if (a.vers !== 'contact' && a.ecole) p.set('ecole', a.ecole);
  p.set('depuis', a.depuis);
  const chemin =
    a.vers !== 'contact'
      ? PAGE_CONTRIBUER
      : a.ecole
        ? `${PAGE_CONTACT}fiche/${a.ecole}/`
        : a.motif === 'liaison'
          ? `${PAGE_CONTACT}liaison/`
          : PAGE_CONTACT;
  return `${chemin}?${p}`;
}

/** Raccourci vers `/contact/` avec des codes fermés et, au besoin, le numéro public de la fiche. */
export const lienContact = (a: Omit<Arrivee, 'vers'>): string =>
  adresseDArrivee({ vers: 'contact', ...a });

/**
 * Le même geste vers Contact quand la page préremplie de l'école n'est pas servie (ticket 316) : Contact tout court, avec les mêmes
 * codes fermés. Le numéro public reste dans l'adresse : le formulaire préremplit l'école s'il lit son fichier, sinon la personne la
 * désigne. Un lien qui aboutit toujours, jamais une page absente ou indisponible.
 */
export function lienContactSansFiche(a: Omit<Arrivee, 'vers'>): string {
  const p = new URLSearchParams();
  if (a.sujet) p.set('sujet', a.sujet);
  if (a.motif) p.set('motif', a.motif);
  if (a.ecole) p.set('ecole', a.ecole);
  p.set('depuis', a.depuis);
  return `${PAGE_CONTACT}?${p}`;
}

export interface PorteVersNtanova {
  href: string;
  parFormulaire: boolean;
}

/**
 * La porte selon le réglage. Contact mène toujours à `/contact/` (qui regroupe formulaire, WhatsApp et e-mail) ; l'annuaire
 * suit `PUBLIC_FORMULAIRES` et se replie sur WhatsApp quand il est fermé (ou rien sans numéro configuré).
 */
export function porte(
  ouverts: boolean,
  arrivee: Arrivee,
  whatsapp: string | null,
): PorteVersNtanova | null {
  if (arrivee.vers === 'contact' || ouverts) {
    return { href: adresseDArrivee(arrivee), parFormulaire: true };
  }
  return whatsapp ? { href: whatsapp, parFormulaire: false } : null;
}

export { cheminFicheConcernee } from '@/domain/envoi-public';
