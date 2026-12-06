/**
 * Lot C2-b de « Mon école » : le contact public et les dates limites d'inscription proposés depuis « Ma page ».
 * TypeScript pur : les types du port, les règles partagées avec la fiche publique (`FicheEcole.astro`), et les contrôles
 * avant envoi. C'est la base qui décide (`supabase/migrations/20261209100000_contact_propose_par_l_ecole.sql`).
 *
 * Contact et inscriptions relèvent du SITE (`proposer_site` pour la lecture et les dates limites d'inscription seules ;
 * `autoriser_contact` — mandat `responsable` ou délégation explicite sur `tient_la_page` — pour ajouter, corriger ou
 * retirer le numéro public). Les règles d'affichage famille sont uniques et partagées entre la prévisualisation de
 * « Ma page » et la page publique :
 * - « Appeler » utilise le contact public, puis le numéro lu sur l'enseigne en repli ;
 * - « WhatsApp » exige un contact public ET une page confirmée par la direction (`etat === 'verifiee'`) ;
 * - le retrait du contact public laisse intact le numéro de l'enseigne (tenu par NTanova) comme repli.
 *
 * Accord daté du contact : tout ajout ou correction de numéro public demande la confirmation explicite `accord = true`
 * (« Je peux publier ce numéro au nom de l’école. »), datée du jour de l'envoi et liée au numéro normalisé.
 */
import type { ContactPublic } from './contact-public';
import { jourDuCongo } from './date-declaration';
import type { ContactServi, InscriptionServie } from './page-servie';
import { dateLongue } from './pointe-noire';
import { messageEcole } from './presentation-fiche';
import { afficherTelephone, normaliserTelephone, numeroCongolaisSuspect } from './telephone';
import type { MessageProposition, StatutProposition } from './vitrine-ecole';
import { lienWhatsApp } from './whatsapp';

/** Une date limite d'inscription telle que la base la rend dans la version de départ (`base.deadlines`). */
export interface InscriptionContact {
  anneeScolaire: string;
  limite: string;
  declareeLe: string;
}

/** L'état de la rubrique Contact et inscriptions dans le catalogue (version de départ ou état courant). */
export interface BaseContact {
  telephonePublic: string | null;
  accordLe: string | null;
  inscriptions: InscriptionContact[];
}

/** Changement proposé sur le téléphone public ; `telephone: null` est un retrait explicite (`accord: false`). */
export interface ChangementTelephone {
  telephone: string | null;
  /** Hypothèse isolée (décision ouverte « Accord daté du contact ») : requis pour tout numéro non nul. */
  accord: boolean;
}

/** Changement proposé sur une date limite d'inscription ; `limite: null` retire l'année scolaire. */
export interface ChangementInscription {
  anneeScolaire: string;
  limite: string | null;
}

/** Le contenu normalisé d'une proposition de la rubrique `contact`. */
export interface ProposeContact {
  telephone: ChangementTelephone | null;
  inscriptions: ChangementInscription[];
}

/** La rubrique Contact et inscriptions d'un site, telle que le catalogue la dit (`my_campus_contact`). */
export interface PageContact {
  siteId: string;
  etablissementId: string;
  etablissement: string;
  site: string;
  numeroPublic: string | null;
  publie: boolean;
  /** La fiche est confirmée par la direction (`verification_state = 'verifiee'`) : condition du bouton WhatsApp. */
  confirme: boolean;
  telephonePublic: string | null;
  accordLe: string | null;
  /** Qui a fait entrer le numéro public : l'école (depuis « Ma page ») ou NTanova. */
  sourceTelephone: 'ecole' | 'administration' | null;
  /** Le numéro lu sur l'enseigne, tenu par NTanova : repli en lecture seule quand aucun contact public n'est publié. */
  numeroEnseigne: string | null;
  inscriptions: InscriptionContact[];
  /** La version de départ, telle que la base l'a rendue : renvoyée sans y toucher avec la proposition. */
  base: unknown;
  entreesOuvertes: boolean;
  /** Vrai si ce compte peut proposer ou retirer le numéro public (responsable ou délégation explicite, relu par la base). */
  peutAutoriserTelephone: boolean;
}

/** Une proposition de contact et inscriptions d'un site (`my_page_proposals`, rubrique `contact`). */
export interface PropositionContact {
  id: string;
  statut: StatutProposition;
  depart: BaseContact;
  propose: ProposeContact;
  envoyeeLe: string;
  changeeLe: string;
  message: string | null;
  mienne: boolean;
  version: number;
  accepteeLe: string | null;
  enLigneLe: string | null;
  dialogue: MessageProposition[];
}

export interface EnvoiContact {
  /** Tiré par l'écran avant le premier essai et gardé tant que le contenu ne change pas. */
  id: string;
  siteId: string;
  base: unknown;
  propose: ProposeContact;
}

/** Les données de contact d'une proposition relue dans « Corrections ». */
export interface ContactARelire {
  depart: BaseContact;
  propose: ProposeContact;
  catalogue: BaseContact;
  confirme: boolean;
  numeroEnseigne: string | null;
}

// Règles famille partagées entre la page publique (`FicheEcole.astro`) et l'aperçu de « Ma page » ---------------------

export interface ActionsContactFamille {
  /** Le numéro appelé par « Appeler » : contact public, sinon numéro lu sur l'enseigne en repli. */
  numeroAppel: string | null;
  /** D'où vient le bouton « Appeler ». */
  sourceAppel: 'public' | 'enseigne' | null;
  /** Le lien WhatsApp de la page famille : seulement avec un contact public ET une page confirmée. */
  whatsapp: string | null;
  /** Phrase factuelle expliquant pourquoi WhatsApp n'apparaît pas (ou ce qui paraît), pour l'aperçu école. */
  noteWhatsapp: string | null;
}

/**
 * Les règles exactes de la barre d'actions famille (`FicheEcole.astro` et prévisualisation de « Ma page ») :
 * - « Appeler » utilise `contactPublic.numero`, puis `numeroEnseigne` en repli ;
 * - « WhatsApp » exige `contactPublic` ET une page confirmée (`confirmee === true`).
 */
export function actionsContactFamille(p: {
  nomEcole: string;
  contactPublic: Pick<ContactPublic, 'numero'> | null | undefined;
  numeroEnseigne: string | null | undefined;
  confirmee: boolean;
}): ActionsContactFamille {
  const publicNum = p.contactPublic?.numero ?? null;
  const enseigneNum = p.numeroEnseigne ?? null;
  const numeroAppel = publicNum ?? enseigneNum;
  const sourceAppel = publicNum ? 'public' : enseigneNum ? 'enseigne' : null;
  const whatsapp =
    p.confirmee && publicNum ? lienWhatsApp(publicNum, messageEcole(p.nomEcole)) : null;
  let noteWhatsapp: string | null = null;
  if (publicNum && !p.confirmee) {
    noteWhatsapp =
      'Votre page n’est pas encore confirmée par la direction : le bouton WhatsApp n’apparaîtra qu’après confirmation.';
  } else if (!publicNum && enseigneNum) {
    noteWhatsapp =
      'Sans numéro public, les familles verront uniquement « Appeler » avec le numéro lu sur l’enseigne (pas de bouton WhatsApp).';
  } else if (!publicNum && !enseigneNum) {
    noteWhatsapp =
      'Sans numéro public ni numéro d’enseigne, aucun bouton d’appel ni WhatsApp ne paraît.';
  }
  return { numeroAppel, sourceAppel, whatsapp, noteWhatsapp };
}

/** La mention de source du téléphone, partagée entre `ProprietesEcole.astro` et la prévisualisation de « Ma page ». */
export function sourceTelephoneFamille(p: {
  contactPublic: { numero: string; accordLe: string | null } | null | undefined;
  numeroEnseigne: string | null | undefined;
}): string | null {
  if (p.contactPublic) {
    const meme = p.numeroEnseigne === p.contactPublic.numero ? ' Également lu sur l’enseigne.' : '';
    return p.contactPublic.accordLe
      ? `Numéro communiqué par l’école, publication autorisée le ${dateLongue(p.contactPublic.accordLe)}.${meme}`
      : `Numéro communiqué par l’école (accord daté à l’envoi).${meme}`;
  }
  if (p.numeroEnseigne) return 'Numéro relevé sur l’enseigne.';
  return null;
}

// Années scolaires et validation --------------------------------------------------------------------------------------

const JOUR_ISO = /^\d{4}-\d{2}-\d{2}$/;

/** L'année scolaire par défaut au Congo (de mai à décembre : année en cours → suivante ; janvier à avril : précédente → en cours). */
export function anneeScolaireParDefaut(aujourdHui = jourDuCongo()): string {
  const [anneeTxt = '2026', moisTxt = '10'] = aujourdHui.split('-');
  const annee = Number(anneeTxt);
  const mois = Number(moisTxt);
  return mois >= 5 ? `${annee}-${annee + 1}` : `${annee - 1}-${annee}`;
}

/** Les deux années scolaires proposées en choix rapide dans le formulaire d'inscriptions. */
export function anneesScolairesSuggerees(aujourdHui = jourDuCongo()): string[] {
  const courante = anneeScolaireParDefaut(aujourdHui);
  const debut = Number(courante.split('-')[0]);
  return [courante, `${debut + 1}-${debut + 2}`];
}

function dateIsoValide(valeur: string): boolean {
  if (!JOUR_ISO.test(valeur)) return false;
  const [a, m, j] = valeur.split('-').map(Number);
  if (!a || !m || !j) return false;
  const d = new Date(Date.UTC(a, m - 1, j));
  return d.getUTCFullYear() === a && d.getUTCMonth() === m - 1 && d.getUTCDate() === j;
}

/** Contrôle du format seul (sans exiger la case d'accord), pour la validation au sortir du champ. */
export function erreurFormatTelephone(saisie: string): {
  numero: string | null;
  erreur: string | null;
} {
  const numero = normaliserTelephone(saisie);
  if (!numero) return { numero: null, erreur: 'Indiquez un numéro valide (ex. 06 123 45 67).' };
  const suspect = numeroCongolaisSuspect(numero);
  if (suspect)
    return {
      numero: null,
      erreur: `Un numéro congolais compte 9 chiffres après +242 (vous en avez saisi ${suspect.chiffres}).`,
    };
  return { numero, erreur: null };
}

/** Contrôle d'un numéro saisi avant ajout ou correction (retourne le numéro normalisé ou une erreur claire). */
export function lireTelephonePropose(
  saisie: string,
  accord: boolean,
): { numero: string | null; erreur: string | null } {
  const { numero, erreur } = erreurFormatTelephone(saisie);
  if (erreur) return { numero: null, erreur };
  if (!accord)
    return {
      numero: null,
      erreur: 'Confirmez que vous pouvez publier ce numéro au nom de l’école.',
    };
  return { numero, erreur: null };
}

/** État de saisie du téléphone dans « Ma page » : l'accord reste attaché au numéro normalisé confirmé. */
export interface EtatSaisieTelephone {
  saisie: string;
  accord: boolean;
  /** Le numéro normalisé pour lequel la case a été cochée ; nul tant qu'aucun numéro valide n'est confirmé. */
  numeroAccorde: string | null;
}

/**
 * Quand la personne modifie la saisie du numéro :
 * - un simple changement d'espaces, de tirets ou de format (`06 …` vs `+242 06 …`) conserve l'accord si le numéro
 *   normalisé reste identique ;
 * - tout autre changement (numéro normalisé différent ou saisie incomplète) réinitialise la case et exige un nouvel accord.
 */
export function modifierSaisieTelephone(
  precedent: EtatSaisieTelephone,
  nouvelleSaisie: string,
): EtatSaisieTelephone {
  if (!precedent.accord) {
    return { saisie: nouvelleSaisie, accord: false, numeroAccorde: null };
  }
  const norm = normaliserTelephone(nouvelleSaisie);
  if (norm !== null && precedent.numeroAccorde !== null && norm === precedent.numeroAccorde) {
    return { saisie: nouvelleSaisie, accord: true, numeroAccorde: precedent.numeroAccorde };
  }
  return { saisie: nouvelleSaisie, accord: false, numeroAccorde: null };
}

/** Coche ou décoche la case d'accord en mémorisant le numéro normalisé courant. */
export function basculerAccordTelephone(
  precedent: EtatSaisieTelephone,
  coche: boolean,
): EtatSaisieTelephone {
  if (!coche) return { ...precedent, accord: false, numeroAccorde: null };
  return {
    ...precedent,
    accord: true,
    numeroAccorde: normaliserTelephone(precedent.saisie),
  };
}

/** Contrôle d'une date limite d'inscription avant envoi. */
export function erreurDateLimiteProposee(
  anneeScolaire: string,
  limite: string,
  aujourdHui = jourDuCongo(),
): string | null {
  const annee = anneeScolaire.trim();
  if (!annee || annee.length > 30) return 'Indiquez l’année scolaire (30 caractères au plus).';
  if (!dateIsoValide(limite)) return 'Indiquez une date limite valide.';
  if (limite < aujourdHui) return 'La date limite ne peut pas être déjà passée.';
  return null;
}

// Décodage / normalisation des structures JSON de la base -------------------------------------------------------------

/** Lit la version de départ rendue par `prive.contact_du_site` (`{ public_phone, agreed_on, deadlines }`). */
export function contactDeLaBase(base: unknown): BaseContact {
  const b = base as {
    public_phone?: unknown;
    agreed_on?: unknown;
    deadlines?: unknown;
  } | null;
  const inscriptions = Array.isArray(b?.deadlines)
    ? (b.deadlines as { school_year?: unknown; deadline?: unknown; declared_on?: unknown }[])
        .filter(
          (d): d is { school_year: string; deadline: string; declared_on: string } =>
            typeof d?.school_year === 'string' &&
            typeof d?.deadline === 'string' &&
            typeof d?.declared_on === 'string',
        )
        .map((d) => ({
          anneeScolaire: d.school_year,
          limite: d.deadline,
          declareeLe: d.declared_on,
        }))
        .sort((a, b2) => a.anneeScolaire.localeCompare(b2.anneeScolaire))
    : [];
  return {
    telephonePublic:
      typeof b?.public_phone === 'string' && b.public_phone !== '' ? b.public_phone : null,
    accordLe: typeof b?.agreed_on === 'string' ? b.agreed_on : null,
    inscriptions,
  };
}

/** Lit le contenu normalisé d'une proposition (`{ phone_change, deadline_changes }`). */
export function changementsContactDeLaProposition(propose: unknown): ProposeContact {
  const p = propose as {
    phone_change?: { phone?: unknown; consent?: unknown } | null;
    deadline_changes?: unknown;
  } | null;
  const telephone: ChangementTelephone | null =
    p?.phone_change && typeof p.phone_change === 'object'
      ? {
          telephone: typeof p.phone_change.phone === 'string' ? p.phone_change.phone : null,
          accord: p.phone_change.consent === true,
        }
      : null;
  const inscriptions = Array.isArray(p?.deadline_changes)
    ? (p.deadline_changes as { school_year?: unknown; deadline?: unknown }[])
        .filter(
          (d): d is { school_year: string; deadline: string | null } =>
            typeof d?.school_year === 'string',
        )
        .map((d) => ({
          anneeScolaire: d.school_year,
          limite: typeof d.deadline === 'string' ? d.deadline : null,
        }))
        .sort((a, b) => a.anneeScolaire.localeCompare(b.anneeScolaire))
    : [];
  return { telephone, inscriptions };
}

/** Normalise une proposition avant envoi ou comparaison (ordre canonique par année scolaire). */
export function normaliserProposeContact(p: ProposeContact): ProposeContact {
  const telephone = p.telephone
    ? {
        telephone: p.telephone.telephone === null ? null : p.telephone.telephone.trim(),
        accord: p.telephone.telephone === null ? false : p.telephone.accord,
      }
    : null;
  const inscriptions = [...p.inscriptions]
    .map((d) => ({
      anneeScolaire: d.anneeScolaire.trim(),
      limite: d.limite === null ? null : d.limite.trim(),
    }))
    .sort((a, b) => a.anneeScolaire.localeCompare(b.anneeScolaire));
  return { telephone, inscriptions };
}

/** Ce qui ne peut pas partir, dit avant l'appel ; nul : la proposition peut partir. */
export function erreurContact(
  page: Pick<PageContact, 'telephonePublic' | 'inscriptions'>,
  propose: ProposeContact,
  aujourdHui = jourDuCongo(),
): string | null {
  const norm = normaliserProposeContact(propose);
  if (!norm.telephone && norm.inscriptions.length === 0)
    return 'Modifiez le numéro public ou une date limite d’inscription avant d’envoyer.';
  if (norm.telephone) {
    if (norm.telephone.telephone === null) {
      if (page.telephonePublic === null) return 'Aucun numéro public n’est enregistré à retirer.';
    } else {
      const { numero, erreur } = lireTelephonePropose(
        norm.telephone.telephone,
        norm.telephone.accord,
      );
      if (erreur) return erreur;
      if (numero === page.telephonePublic)
        return 'Rien ne change : ce numéro est déjà le numéro public du site.';
    }
  }
  const vues = new Set<string>();
  for (const ch of norm.inscriptions) {
    if (vues.has(ch.anneeScolaire)) return 'Une même année scolaire est proposée deux fois.';
    vues.add(ch.anneeScolaire);
    const existante = page.inscriptions.find((d) => d.anneeScolaire === ch.anneeScolaire);
    if (ch.limite === null) {
      if (!existante)
        return `Aucune date limite n’est enregistrée pour l’année ${ch.anneeScolaire}.`;
    } else {
      const err = erreurDateLimiteProposee(ch.anneeScolaire, ch.limite, aujourdHui);
      if (err) return err;
      if (existante && existante.limite === ch.limite)
        return `Cette date limite est déjà enregistrée pour l’année ${ch.anneeScolaire}.`;
    }
  }
  return null;
}

/** L'état du contact et des inscriptions après application d'une proposition le jour `jour`. */
export function contactApres(
  depart: BaseContact,
  propose: ProposeContact,
  jour: string,
): BaseContact {
  const norm = normaliserProposeContact(propose);
  const telephonePublic = norm.telephone ? norm.telephone.telephone : depart.telephonePublic;
  const accordLe = norm.telephone
    ? norm.telephone.telephone !== null
      ? jour
      : null
    : depart.accordLe;
  const touchees = new Set(norm.inscriptions.map((d) => d.anneeScolaire));
  const inscriptions = [
    ...depart.inscriptions.filter((d) => !touchees.has(d.anneeScolaire)),
    ...norm.inscriptions
      .filter((d): d is { anneeScolaire: string; limite: string } => d.limite !== null)
      .map((d) => ({ anneeScolaire: d.anneeScolaire, limite: d.limite, declareeLe: jour })),
  ].sort((a, b) => a.anneeScolaire.localeCompare(b.anneeScolaire));
  return { telephonePublic, accordLe, inscriptions };
}

export function memeBaseContact(a: BaseContact, b: BaseContact): boolean {
  return (
    a.telephonePublic === b.telephonePublic &&
    a.accordLe === b.accordLe &&
    a.inscriptions.length === b.inscriptions.length &&
    a.inscriptions.every(
      (d, i) =>
        d.anneeScolaire === b.inscriptions[i]?.anneeScolaire &&
        d.limite === b.inscriptions[i]?.limite &&
        d.declareeLe === b.inscriptions[i]?.declareeLe,
    )
  );
}

/** Une révision plus récente porte-t-elle encore exactement les changements d'une proposition acceptée ? */
export function contactEncoreServi(
  actuel: BaseContact,
  propose: ProposeContact,
  jour: string,
): boolean {
  const norm = normaliserProposeContact(propose);
  if (norm.telephone) {
    if (actuel.telephonePublic !== norm.telephone.telephone) return false;
    if (norm.telephone.telephone !== null && actuel.accordLe !== jour) return false;
  }
  for (const ch of norm.inscriptions) {
    const trouvee = actuel.inscriptions.find((d) => d.anneeScolaire === ch.anneeScolaire);
    if (ch.limite === null) {
      if (trouvee) return false;
    } else {
      if (!trouvee || trouvee.limite !== ch.limite || trouvee.declareeLe !== jour) return false;
    }
  }
  return true;
}

export function memeEnvoiContact(
  a: Pick<EnvoiContact, 'siteId' | 'propose'>,
  b: Pick<EnvoiContact, 'siteId' | 'propose'>,
): boolean {
  return (
    a.siteId === b.siteId &&
    JSON.stringify(normaliserProposeContact(a.propose)) ===
      JSON.stringify(normaliserProposeContact(b.propose))
  );
}

/** Répartition des dates limites d'inscription selon la règle unique de la fiche famille (une seule échéance affichée). */
export interface RepartitionInscriptions<T extends { anneeScolaire: string; limite: string }> {
  /** La seule échéance affichée sur la fiche famille : la plus proche >= aujourd'hui. */
  visible: T | null;
  /** Les autres échéances à venir enregistrées au catalogue (paraîtront une fois la précédente passée). */
  autresAVenir: T[];
  /** Les échéances passées encore présentes au catalogue (ne paraissent plus sur la fiche famille). */
  passees: T[];
}

export function repartirInscriptions<T extends { anneeScolaire: string; limite: string }>(
  inscriptions: readonly T[],
  aujourdHui = jourDuCongo(),
): RepartitionInscriptions<T> {
  const aVenir = inscriptions
    .filter((d) => d.limite >= aujourdHui)
    .sort(
      (a, b) => a.limite.localeCompare(b.limite) || a.anneeScolaire.localeCompare(b.anneeScolaire),
    );
  const passees = inscriptions
    .filter((d) => d.limite < aujourdHui)
    .sort(
      (a, b) => a.limite.localeCompare(b.limite) || a.anneeScolaire.localeCompare(b.anneeScolaire),
    );
  return {
    visible: aVenir[0] ?? null,
    autresAVenir: aVenir.slice(1),
    passees,
  };
}

/** Phrase factuelle distinguant l'échéance visible sur la fiche famille des autres dates enregistrées. */
export function resumeInscriptionsPourFamille(
  inscriptions: readonly { anneeScolaire: string; limite: string }[],
  aujourdHui = jourDuCongo(),
): { visible: string | null; autres: string | null } {
  const { visible, autresAVenir } = repartirInscriptions(inscriptions, aujourdHui);
  const txtVisible = visible
    ? `${visible.anneeScolaire} jusqu’au ${dateLongue(visible.limite)}`
    : null;
  const txtAutres =
    autresAVenir.length > 0
      ? autresAVenir.map((d) => `${d.anneeScolaire} jusqu’au ${dateLongue(d.limite)}`).join(', ')
      : null;
  return { visible: txtVisible, autres: txtAutres };
}

/**
 * Résumé déterministe de Contact et inscriptions pour la vue d'ensemble de « Ma page » (`BlocACircuit`) et la comparaison
 * entre page servie (A), catalogue (C) et proposition (B). `null` : ni numéro ni date limite à montrer.
 * Distingue la seule échéance visible sur la fiche famille des autres échéances à venir enregistrées.
 */
export function texteDuContact(
  p: {
    telephonePublic: string | null;
    numeroEnseigne: string | null;
    confirme: boolean;
    inscriptions: readonly { anneeScolaire: string; limite: string }[];
  },
  aujourdHui = jourDuCongo(),
): string | null {
  const morceaux: string[] = [];
  if (p.telephonePublic) {
    morceaux.push(
      `${afficherTelephone(p.telephonePublic)}${p.confirme ? ' (Appel et WhatsApp)' : ' (Appel)'}`,
    );
  } else if (p.numeroEnseigne) {
    morceaux.push(`${afficherTelephone(p.numeroEnseigne)} (lu sur l’enseigne)`);
  }
  const { visible, autresAVenir } = repartirInscriptions(p.inscriptions, aujourdHui);
  if (visible) {
    if (autresAVenir.length > 0) {
      const listeAutres = autresAVenir
        .map((d) => `${d.anneeScolaire} jusqu’au ${dateLongue(d.limite)}`)
        .join(', ');
      morceaux.push(
        `Affichée : inscriptions ${visible.anneeScolaire} jusqu’au ${dateLongue(visible.limite)}`,
        `${autresAVenir.length > 1 ? 'Autres dates enregistrées (non affichées)' : 'Autre date enregistrée (non affichée)'} : ${listeAutres}`,
      );
    } else {
      morceaux.push(
        `Inscriptions ${visible.anneeScolaire} : jusqu’au ${dateLongue(visible.limite)}`,
      );
    }
  }
  return morceaux.length ? morceaux.join(' · ') : null;
}

export const ECHEANCE_SERVIE_NON_VERIFIEE =
  'Cette ancienne fiche ne précise pas l’échéance d’inscription affichée : l’échéance affichée n’a pas pu être vérifiée.';

/** Répartition figée des dates portées par une fiche statique servie (ne dépend jamais du jour de consultation). */
export type RepartitionInscriptionsServies =
  | {
      verifiee: true;
      affichee: InscriptionServie | null;
      autresEnregistrees: InscriptionServie[];
    }
  | {
      verifiee: false;
      affichee: null;
      autresEnregistrees: InscriptionServie[];
    };

export function repartirInscriptionsServies(
  contact: Pick<ContactServi, 'inscriptions' | 'inscriptionAffichee'>,
): RepartitionInscriptionsServies {
  if (contact.inscriptionAffichee === undefined) {
    return {
      verifiee: false,
      affichee: null,
      autresEnregistrees: [...contact.inscriptions].sort(
        (a, b) =>
          a.limite.localeCompare(b.limite) || a.anneeScolaire.localeCompare(b.anneeScolaire),
      ),
    };
  }
  const affichee = contact.inscriptionAffichee;
  if (!affichee) {
    return { verifiee: true, affichee: null, autresEnregistrees: [] };
  }
  const autresEnregistrees = contact.inscriptions
    .filter(
      (d) =>
        (d.anneeScolaire !== affichee.anneeScolaire || d.limite !== affichee.limite) &&
        d.limite >= affichee.limite,
    )
    .sort(
      (a, b) => a.limite.localeCompare(b.limite) || a.anneeScolaire.localeCompare(b.anneeScolaire),
    );
  return { verifiee: true, affichee, autresEnregistrees };
}

/**
 * Résumé déterministe de ce que sert réellement la fiche statique (`data-contact-servi`) : s'appuie uniquement sur
 * `inscriptionAffichee` transmise par la fiche construite, jamais recalculée au jour de la consultation.
 */
export function texteDuContactServi(contact: ContactServi): {
  texte: string | null;
  echeanceVerifiee: boolean;
} {
  const morceaux: string[] = [];
  if (contact.telephonePublic) {
    morceaux.push(
      `${afficherTelephone(contact.telephonePublic)}${contact.confirme ? ' (Appel et WhatsApp)' : ' (Appel)'}`,
    );
  } else if (contact.numeroEnseigne) {
    morceaux.push(`${afficherTelephone(contact.numeroEnseigne)} (lu sur l’enseigne)`);
  }
  const rep = repartirInscriptionsServies(contact);
  if (!rep.verifiee) {
    return {
      texte: morceaux.length ? morceaux.join(' · ') : null,
      echeanceVerifiee: false,
    };
  }
  if (rep.affichee) {
    if (rep.autresEnregistrees.length > 0) {
      const listeAutres = rep.autresEnregistrees
        .map((d) => `${d.anneeScolaire} jusqu’au ${dateLongue(d.limite)}`)
        .join(', ');
      morceaux.push(
        `Affichée : inscriptions ${rep.affichee.anneeScolaire} jusqu’au ${dateLongue(rep.affichee.limite)}`,
        `${rep.autresEnregistrees.length > 1 ? 'Autres dates enregistrées (non affichées)' : 'Autre date enregistrée (non affichée)'} : ${listeAutres}`,
      );
    } else {
      morceaux.push(
        `Inscriptions ${rep.affichee.anneeScolaire} : jusqu’au ${dateLongue(rep.affichee.limite)}`,
      );
    }
  }
  return {
    texte: morceaux.length ? morceaux.join(' · ') : null,
    echeanceVerifiee: true,
  };
}

/**
 * Détail des dates d'inscription pour le bandeau de constat admin (`Corrections.tsx`) :
 * lit uniquement l'échéance transmise par la fiche servie (`inscriptionAffichee`), la distingue des autres dates
 * enregistrées et d'une future construction, et signale explicitement une ancienne fiche qui ne la transmet pas.
 */
export function detailInscriptionsConstat(
  contactServi: ContactServi | null | undefined,
  catalogueInscriptions: readonly { anneeScolaire: string; limite: string }[] = [],
  aujourdHui = jourDuCongo(),
): string {
  if (!contactServi || contactServi.inscriptionAffichee === undefined) {
    return ECHEANCE_SERVIE_NON_VERIFIEE;
  }
  const rep = repartirInscriptionsServies(contactServi);
  if (!rep.verifiee) return ECHEANCE_SERVIE_NON_VERIFIEE;
  const future = repartirInscriptions(catalogueInscriptions, aujourdHui);
  const parts: string[] = [];
  if (rep.affichee) {
    parts.push(
      `Échéance affichée sur la fiche : ${rep.affichee.anneeScolaire} jusqu’au ${dateLongue(rep.affichee.limite)}.`,
    );
  } else if (catalogueInscriptions.length > 0 || contactServi.inscriptions.length > 0) {
    parts.push('Aucune échéance affichée sur la fiche.');
  }
  if (rep.autresEnregistrees.length > 0) {
    const liste = rep.autresEnregistrees
      .map((d) => `${d.anneeScolaire} jusqu’au ${dateLongue(d.limite)}`)
      .join(', ');
    parts.push(
      `Autres dates enregistrées (non affichées tant que la précédente n’est pas passée) : ${liste}.`,
    );
  }
  const memeFuture =
    (rep.affichee === null && future.visible === null) ||
    (rep.affichee !== null &&
      future.visible !== null &&
      rep.affichee.anneeScolaire === future.visible.anneeScolaire &&
      rep.affichee.limite === future.visible.limite);
  if (!memeFuture) {
    parts.push(
      future.visible
        ? `Prochaine construction : ${future.visible.anneeScolaire} jusqu’au ${dateLongue(future.visible.limite)}.`
        : 'Prochaine construction : aucune échéance affichée.',
    );
  }
  return parts.join(' ');
}
