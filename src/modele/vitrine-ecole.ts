/**
 * Lot 2 SaaS (ticket 258) : proposer une correction de la page d'un site depuis `/mon-ecole/`, en commençant par les
 * horaires. TypeScript pur : les règles que l'écran applique avant d'appeler la base et les mots de l'écran. C'est la base
 * qui décide (`supabase/schema.md`, « Les propositions de page ») : le mandat est relu à chaque appel, la version de départ
 * est comparée à la fiche, un même envoi rejoué ne fait qu'une proposition.
 */
import type {
  EnvoiEquipements,
  PageEquipements,
  PropositionEquipements,
} from './equipements-proposes';
import type { EnvoiContact, PageContact, PropositionContact } from './contact-propose';
import type { DivisionOption, EtatEditeurSite, PropositionGenerique } from './editeur-page';
import type { ImagePreparee } from './fiche-admin';
import type { EnvoiMot, PageMot, PropositionMot } from './mot-propose';
import { listes, type Valeur } from './listes';
import type { PageServie } from './page-servie';
import type { EcolePubliee } from './ports';
import { dateLongue } from './pointe-noire';

export type Horaire = Valeur<'study_shift'>;

/** `public.statut_proposition` (recopié dans `listes.ts`, comparé à la base par `listes.test.ts`). */
export type StatutProposition = Valeur<'statut_proposition'>;

/** `public.rubrique_vitrine` : les rubriques que l'école corrige depuis « Ma page » (lot 3 : les équipements ; lot C2-a :
 *  le mot de la direction, commun à l'établissement). */
export type RubriqueVitrine = Valeur<'rubrique_vitrine'>;

export const libelleRubrique: Record<RubriqueVitrine, string> = {
  horaires: 'Horaires',
  equipements: 'Équipements et services',
  mot: 'Mot de la direction',
  contact: 'Contact et inscriptions',
  identite_etablissement: 'Nom, sigle et liens officiels',
  identite_site: 'Nom du site',
  logo: 'Logo de l’établissement',
  medias_site: 'Couverture et photos du site',
  localisation: 'Adresse, repère et point sur la carte',
  enseignement: 'Niveaux, langues et séries',
  places_effectifs: 'Places disponibles et effectifs',
  formations_superieur: 'Formations du supérieur',
  admission: 'Admission et calendrier',
  agrement: 'Agrément et références officielles',
  frais: 'Frais de scolarité',
  nouvelles: 'Nouvelles de l’école',
};

/** Les rubriques communes à tout l'établissement (exigent un mandat de portée établissement). */
export const RUBRIQUES_COMMUNES: readonly RubriqueVitrine[] = [
  'mot',
  'identite_etablissement',
  'logo',
];

export const estRubriqueCommune = (r: RubriqueVitrine): boolean => RUBRIQUES_COMMUNES.includes(r);

/** Les mots d'une rubrique dans les phrases du suivi. */
const MOTS: Record<RubriqueVitrine, { acceptes: string; des: string; vos: string; leur: string }> =
  {
    horaires: {
      acceptes: 'Horaires acceptés',
      des: 'des horaires',
      vos: 'Vos horaires sont',
      leur: 'leur',
    },
    equipements: {
      acceptes: 'Équipements acceptés',
      des: 'des équipements',
      vos: 'Vos équipements sont',
      leur: 'leur',
    },
    mot: { acceptes: 'Mot accepté', des: 'du mot', vos: 'Votre mot est', leur: 'sa' },
    contact: {
      acceptes: 'Contact et inscriptions acceptés',
      des: 'du contact et des inscriptions',
      vos: 'Votre contact et vos inscriptions sont',
      leur: 'leur',
    },
    identite_etablissement: {
      acceptes: 'Identité de l’établissement acceptée',
      des: 'de l’identité de l’établissement',
      vos: 'L’identité de votre établissement est',
      leur: 'sa',
    },
    identite_site: {
      acceptes: 'Nom du site accepté',
      des: 'du nom du site',
      vos: 'Le nom de votre site est',
      leur: 'sa',
    },
    logo: {
      acceptes: 'Logo accepté',
      des: 'du logo',
      vos: 'Votre logo est',
      leur: 'sa',
    },
    medias_site: {
      acceptes: 'Images du site acceptées',
      des: 'des images du site',
      vos: 'Les images de votre site sont',
      leur: 'leur',
    },
    localisation: {
      acceptes: 'Adresse et position acceptées',
      des: 'de l’adresse et de la position',
      vos: 'Votre adresse et votre position sont',
      leur: 'leur',
    },
    enseignement: {
      acceptes: 'Niveaux et enseignement acceptés',
      des: 'de l’enseignement',
      vos: 'Vos niveaux et séries sont',
      leur: 'leur',
    },
    places_effectifs: {
      acceptes: 'Places et effectifs acceptés',
      des: 'des places et effectifs',
      vos: 'Vos places et effectifs sont',
      leur: 'leur',
    },
    formations_superieur: {
      acceptes: 'Formations du supérieur acceptées',
      des: 'des formations du supérieur',
      vos: 'Vos formations du supérieur sont',
      leur: 'leur',
    },
    admission: {
      acceptes: 'Admission acceptée',
      des: 'de l’admission',
      vos: 'Votre calendrier d’admission est',
      leur: 'sa',
    },
    agrement: {
      acceptes: 'Agrément accepté',
      des: 'de l’agrément',
      vos: 'Vos références d’agrément sont',
      leur: 'leur',
    },
    frais: {
      acceptes: 'Frais acceptés',
      des: 'des frais',
      vos: 'Vos frais sont',
      leur: 'leur',
    },
    nouvelles: {
      acceptes: 'Nouvelles acceptées',
      des: 'des nouvelles',
      vos: 'Vos nouvelles sont',
      leur: 'leur',
    },
  };

/** Un site où le compte connecté peut proposer une correction, à cet instant (`my_proposable_sites`). */
export interface SiteProposable {
  siteId: string;
  etablissementId: string;
  etablissement: string;
  site: string;
  /** Le numéro de la fiche publique (`/ecoles/<numéro>/`) ; nul tant qu'elle n'en a pas. */
  numeroPublic: string | null;
  publie: boolean;
}

/** La rubrique Horaires d'un site, telle que la fiche la dit (`my_campus_page`). */
export interface PageHoraires {
  siteId: string;
  etablissement: string;
  site: string;
  numeroPublic: string | null;
  publie: boolean;
  horaires: Horaire[];
  source: 'ecole' | 'administration' | null;
  ditLe: string | null;
  /** La version de départ, telle que la base l'a rendue : renvoyée sans y toucher avec la proposition. */
  base: unknown;
  entreesOuvertes: boolean;
}

/** Un message du dialogue d'une proposition : la question ou le refus de NTanova, la réponse de l'école. */
export interface MessageProposition {
  id: string;
  le: string;
  auteur: 'ntanova' | 'ecole';
  genre: 'precision' | 'reponse' | 'refus';
  texte: string;
}

/** Une proposition d'horaires d'un site (`my_page_proposals`). */
export interface PropositionHoraires {
  id: string;
  statut: StatutProposition;
  depart: Horaire[];
  propose: Horaire[];
  envoyeeLe: string;
  changeeLe: string;
  /** La phrase de NTanova (précision demandée, refus) ; jamais un motif interne. */
  message: string | null;
  mienne: boolean;
  version: number;
  /** Lot 2, deuxième PR : le moment de l'acceptation et celui du constat à l'URL publique. */
  accepteeLe: string | null;
  enLigneLe: string | null;
  /** Le dialogue, dans l'ordre : question de NTanova, réponse de l'école, refus. */
  dialogue: MessageProposition[];
}

/** Une réponse de l'école à une précision demandée. L'identifiant est tiré par l'écran et gardé tant que le texte ne
 *  change pas : un double appui ou une réponse perdue ne l'écrit qu'une fois. */
export interface ReponseEcole {
  id: string;
  propositionId: string;
  version: number;
  texte: string;
}

export interface EnvoiHoraires {
  /** Tiré par l'écran avant le premier essai et gardé tant que le contenu ne change pas : un double appui ou une réponse
   *  perdue rejoue la même proposition. */
  id: string;
  siteId: string;
  base: unknown;
  horaires: Horaire[];
}

export interface PropositionEnvoyee {
  id: string;
  statut: StatutProposition;
  /** La base avait déjà reçu cet envoi (une réponse perdue, un double appui). */
  rejouee: boolean;
}

/**
 * Pourquoi la base refuse, dans les termes de l'écran :
 * - `sans_mandat` (`42501`) : pas, ou plus, de mandat actif sur ce site ;
 * - `a_relire` (`PT409`) : la page ou la proposition a changé depuis la lecture ;
 * - `deja_en_attente` (`23505`) : une correction de la rubrique attend déjà la relecture ;
 * - `suspendu` (`PT423`) : NTanova a suspendu les nouvelles corrections ;
 * - `saisie` (`22023`) : rien ne change, ou une valeur refusée ;
 * - `introuvable` (`PT404`).
 */
export type RefusProposition =
  'sans_mandat' | 'a_relire' | 'deja_en_attente' | 'suspendu' | 'saisie' | 'introuvable';

export class ErreurProposition extends Error {
  override name = 'ErreurProposition';
  refus: RefusProposition;
  constructor(refus: RefusProposition, message?: string) {
    super(message ?? refus);
    this.refus = refus;
  }
}

/** Le refus selon le code de la base ; `null` : ce n'est pas un refus (réseau, panne, session). */
export function refusPropositionSelonCode(code: string | undefined): RefusProposition | null {
  switch (code) {
    case '42501':
      return 'sans_mandat';
    case 'PT409':
      return 'a_relire';
    case '23505':
      return 'deja_en_attente';
    case 'PT423':
      return 'suspendu';
    case '22023':
      return 'saisie';
    case 'PT404':
      return 'introuvable';
    default:
      return null;
  }
}

export const phraseRefusProposition: Record<RefusProposition, string> = {
  sans_mandat:
    'Votre accès ne permet plus de proposer une correction pour ce site. Vos accès ont été relus.',
  a_relire: 'La page a changé depuis votre lecture. Relisez-la avant d’envoyer.',
  // Lot 3 : les mêmes phrases valent pour toutes les rubriques (horaires, équipements).
  deja_en_attente:
    'Une correction de cette rubrique attend déjà la relecture de NTanova. Suivez-la ci-dessous.',
  suspendu: 'NTanova a suspendu les nouvelles corrections pour le moment. Réessayez plus tard.',
  saisie: 'Cette correction ne peut pas partir : vérifiez ce que vous avez choisi.',
  introuvable: 'Cette proposition est introuvable. Relisez la page.',
};

/** Ce que l'école lit d'une proposition : le mot porte l'état (planche « Ma page », 29/11). */
export const libelleStatutProposition: Record<StatutProposition, string> = {
  envoyee: 'Chez NTanova · rien à faire',
  precision_demandee: 'À reprendre · NTanova a une question',
  refusee: 'Non retenue',
  acceptee: 'Acceptée · en attente de mise en ligne',
  en_ligne: 'Sur votre page',
  retiree: 'Retirée',
  a_reverifier: 'Chez NTanova · vérification en cours',
  remplacee: 'Remplacée par une version plus récente',
};

/** Les propositions qui attendent encore quelque chose (de NTanova ou de l'école) : la plus récente se suit en haut. */
export const EN_COURS: readonly StatutProposition[] = [
  'envoyee',
  'precision_demandee',
  'a_reverifier',
  'acceptee',
];

/** Les horaires dans l'ordre de la journée (la base les rend dans l'ordre alphabétique) ; une valeur inconnue est tue. */
export function horairesDansLOrdre(valeurs: readonly string[] | null | undefined): Horaire[] {
  return listes.study_shift.filter((h) => (valeurs ?? []).includes(h));
}

/** Coche ou décoche un horaire, en gardant l'ordre de la journée. */
export function basculerHoraire(choix: readonly Horaire[], h: Horaire): Horaire[] {
  return choix.includes(h)
    ? choix.filter((x) => x !== h)
    : listes.study_shift.filter((x) => x === h || choix.includes(x));
}

/** Ce qui ne peut pas partir, dit avant l'appel ; vide : la proposition peut partir. */
export function erreurHoraires(page: PageHoraires, choix: readonly Horaire[]): string | null {
  if (choix.length === 0) return 'Choisissez au moins un horaire.';
  const memes =
    choix.length === page.horaires.length && choix.every((h) => page.horaires.includes(h));
  if (memes) return 'Rien ne change : ces horaires sont déjà enregistrés dans le catalogue.';
  return null;
}

/** Le même contenu ? (Le même identifiant d'envoi ne se rejoue que pour le même contenu.) */
export function memeEnvoi(
  a: Pick<EnvoiHoraires, 'siteId' | 'horaires'>,
  b: Pick<EnvoiHoraires, 'siteId' | 'horaires'>,
): boolean {
  return (
    a.siteId === b.siteId &&
    a.horaires.length === b.horaires.length &&
    a.horaires.every((h) => b.horaires.includes(h))
  );
}

export type EtatEtape = 'fait' | 'encours' | 'avenir';

/**
 * « Où en est votre correction » : envoyée, relue par NTanova, mise en ligne constatée. Lot D des retours du 03/12 : une
 * acceptation ne promet rien (« à la prochaine mise en ligne » était faux après une construction échouée) ; seule la
 * révision exacte constatée à l'adresse publique de la fiche fait « Sur votre page ».
 */
export function etapesDuSuivi(p: Pick<PropositionHoraires, 'statut'>): {
  titre: string;
  etat: EtatEtape;
}[] {
  const relue = (['acceptee', 'en_ligne', 'refusee', 'remplacee'] as StatutProposition[]).includes(
    p.statut,
  );
  return [
    { titre: 'Envoyée', etat: 'fait' },
    {
      titre:
        p.statut === 'precision_demandee'
          ? 'NTanova attend votre réponse'
          : p.statut === 'refusee'
            ? 'Relue par NTanova : non retenue'
            : 'Relue par NTanova',
      etat: relue ? 'fait' : p.statut === 'retiree' ? 'avenir' : 'encours',
    },
    {
      titre:
        p.statut === 'acceptee'
          ? 'Mise en ligne à confirmer par NTanova'
          : p.statut === 'remplacee'
            ? 'Remplacée avant la mise en ligne par une version plus récente'
            : 'Sur votre page',
      etat: p.statut === 'en_ligne' ? 'fait' : p.statut === 'acceptee' ? 'encours' : 'avenir',
    },
  ];
}

/**
 * Qui doit agir, et la phrase qui le dit (lot D des retours du 03/12). `ecole` : la personne a quelque chose à faire
 * (répondre) ; `ntanova` : rien à faire de son côté ; `personne` : la correction est close. Aucun délai : il n'y en a pas
 * de fixe entre l'acceptation et la mise en ligne.
 */
export interface SuiviCorrection {
  qui: 'ecole' | 'ntanova' | 'personne';
  /** La pastille. */
  titre: string;
  phrase: string;
}

export function suiviDeLaCorrection(
  p: Pick<PropositionHoraires, 'statut' | 'dialogue'> &
    Partial<Pick<PropositionHoraires, 'enLigneLe'>>,
  page?: Pick<PageHoraires, 'publie'>,
  rubrique: RubriqueVitrine = 'horaires',
): SuiviCorrection {
  const mots = MOTS[rubrique];
  switch (p.statut) {
    case 'envoyee':
    case 'a_reverifier':
      return {
        qui: 'ntanova',
        titre: 'Chez NTanova · rien à faire',
        phrase:
          p.dialogue.at(-1)?.auteur === 'ecole'
            ? 'Votre réponse est partie. NTanova relit votre correction.'
            : 'Envoyée à NTanova pour relecture.',
      };
    case 'precision_demandee':
      return {
        qui: 'ecole',
        titre: 'À vous de répondre',
        phrase: 'NTanova a une question sur votre correction. Répondez-lui ci-dessous.',
      };
    case 'acceptee':
      return {
        qui: 'ntanova',
        titre: 'Acceptée · rien à faire',
        phrase: `${mots.acceptes}. NTanova doit encore confirmer ${mots.leur} mise en ligne.`,
      };
    case 'en_ligne':
      // Constatée, puis la fiche a quitté la publication : les horaires ont été servis, la fiche ne l'est plus.
      if (page?.publie === false)
        return {
          qui: 'personne',
          titre: 'Page retirée',
          phrase: `NTanova a confirmé la mise en ligne ${mots.des}${p.enLigneLe ? ` le ${dateLongue(p.enLigneLe)}` : ''}. Votre page est actuellement retirée.`,
        };
      return { qui: 'personne', titre: 'Sur votre page', phrase: `${mots.vos} sur votre page.` };
    case 'remplacee':
      return {
        qui: 'personne',
        titre: 'Remplacée',
        phrase: `Une version plus récente ${mots.des} a été mise en ligne à sa place.`,
      };
    case 'refusee':
      return {
        qui: 'personne',
        titre: 'Non retenue',
        phrase: 'NTanova n’a pas retenu cette correction.',
      };
    case 'retiree':
      return { qui: 'personne', titre: 'Retirée', phrase: 'Cette correction a été retirée.' };
  }
}

/** Les décisions qui closent une correction et restent suivies en haut tant qu'aucune autre n'est envoyée. */
const TRANCHEES: readonly StatutProposition[] = ['en_ligne', 'remplacee', 'refusee'];

/**
 * La correction suivie en haut de « Ma page » : la plus récente qui attend encore quelque chose ; sinon la dernière
 * envoyée, si NTanova l'a tranchée (en ligne, remplacée, non retenue). Une correction retirée rend la main au formulaire.
 * `propositions` : de la plus récente à la plus ancienne, comme la base les rend.
 */
export function propositionSuivie<P extends Pick<PropositionHoraires, 'statut'>>(
  propositions: readonly P[],
): P | null {
  const enCours = propositions.find((p) => EN_COURS.includes(p.statut));
  if (enCours) return enCours;
  const derniere = propositions[0];
  return derniere && TRANCHEES.includes(derniere.statut) ? derniere : null;
}

/**
 * « Voir la page publique » : seulement quand NTanova a constaté la correction sur la fiche servie et que la fiche est
 * encore publiée dans le catalogue. Le lien mène à la fiche que les familles consultent, sur l'origine de PRODUCTION
 * (`origine`, tirée de `site` dans `astro.config.mjs`), même depuis l'espace école d'essai, qui peut servir d'autres
 * horaires ; le lien court `/ecoles/<numéro>/` renvoie à l'adresse de la fiche d'aujourd'hui.
 */
export function lienPagePublique(
  p: Pick<PropositionHoraires, 'statut'>,
  page: Pick<PageHoraires, 'publie' | 'numeroPublic'>,
  origine: string,
): string | null {
  return p.statut === 'en_ligne' ? lienFichePublique(page, origine) : null;
}

/**
 * La fiche publique du site, si elle existe (lot E, « Ma page ») : publiée dans le catalogue, avec son numéro, sur l'origine
 * de production. Elle montre la version de la dernière mise en ligne, pas la correction en relecture.
 */
export function lienFichePublique(
  page: Pick<PageHoraires, 'publie' | 'numeroPublic'>,
  origine: string,
): string | null {
  if (!page.publie || !page.numeroPublic) return null;
  if (!/^[0-9]+$/.test(page.numeroPublic) || !/^https?:\/\/[a-z0-9.:-]+$/.test(origine))
    return null;
  return `${origine}/ecoles/${page.numeroPublic}/`;
}

/**
 * Une correction ouverte chez NTanova (envoyée, précision demandée, à revérifier, acceptée sans constat) : « Ma page »
 * n'offre pas de nouvel envoi, la base le refuserait ; elle mène au suivi (revue du fondateur, 03/12).
 */
export const correctionOuverte = (p: Pick<PropositionHoraires, 'statut'> | null): boolean =>
  p !== null && EN_COURS.includes(p.statut);

/** Où en sont les horaires du catalogue sur la fiche publique (revue du fondateur, 03/12). */
export type EtatPublication =
  'publies' | 'a_confirmer' | 'fiche_visible' | 'fiche_retiree' | 'aucune_fiche';

/**
 * Le catalogue et la fiche ne disent pas la même chose (lot E, revue du fondateur) : les horaires du catalogue sont ceux
 * que NTanova a acceptés ; ils ne sont « publiés sur la fiche » que si NTanova a constaté la mise en ligne (lot D). Acceptés
 * sans constat, la fiche peut montrer encore les anciens. Sans constat, l'écran ne dit pas ce que lisent les familles :
 * il invite à ouvrir la fiche (consigne du fondateur, 03/12). Une fiche retirée (ou jamais publiée) : aucune fiche n'est
 * visible des familles. Les phrases reprennent celles de `suiviDeLaCorrection`.
 */
export function publicationDesHoraires(
  page: Pick<PageHoraires, 'publie' | 'horaires'>,
  suivie:
    | (Pick<PropositionHoraires, 'statut' | 'propose' | 'dialogue'> &
        Partial<Pick<PropositionHoraires, 'enLigneLe'>>)
    | null,
): { etat: EtatPublication; phrase: string } {
  const constatee =
    suivie?.statut === 'en_ligne' &&
    horairesDansLOrdre(suivie.propose).join() === horairesDansLOrdre(page.horaires).join();
  if (!page.publie)
    return constatee
      ? {
          etat: 'fiche_retiree',
          phrase: `Votre page n’est pas visible des familles. ${suiviDeLaCorrection(suivie, page).phrase}`,
        }
      : {
          etat: 'aucune_fiche',
          phrase:
            'Votre page n’est pas visible des familles : ces horaires restent dans le catalogue.',
        };
  if (constatee)
    return {
      etat: 'publies',
      phrase: suivie.enLigneLe
        ? `Les familles voient ces horaires sur votre page : NTanova a constaté leur mise en ligne le ${dateLongue(suivie.enLigneLe)}.`
        : 'Les familles voient ces horaires sur votre page : NTanova a constaté leur mise en ligne.',
    };
  if (suivie?.statut === 'acceptee')
    return {
      etat: 'a_confirmer',
      phrase:
        'Horaires acceptés. NTanova doit encore confirmer leur mise en ligne : votre page peut montrer les anciens.',
    };
  return {
    etat: 'fiche_visible',
    phrase: 'Ouvrez votre page pour vérifier les horaires affichés.',
  };
}

/** Le seul geste principal de l'Accueil de « Mon école » (lot E). */
export type GestePrincipal = 'gerer' | 'repondre' | 'suivre';

/**
 * L'Accueil propose un geste à la fois : « Répondre à NTanova » si une précision attend l'école, « Suivre ma correction »
 * tant qu'une correction est chez NTanova (envoyée, acceptée sans constat), sinon « Gérer ma page ».
 */
export function gestePrincipal(
  propositions: readonly Pick<PropositionHoraires, 'statut'>[],
): GestePrincipal {
  const p = propositionSuivie(propositions);
  if (p?.statut === 'precision_demandee') return 'repondre';
  // Envoyée, à revérifier ou acceptée en attente de mise en ligne : NTanova a la main, l'école suit.
  if (p && EN_COURS.includes(p.statut)) return 'suivre';
  return 'gerer';
}

/**
 * Les cases du formulaire quand la fiche se relit (retour sur l'écran, réseau revenu, refus « a_relire ») : si personne
 * n'a commencé de saisie (`choix` = la fiche sur laquelle elles ont été posées), elles reprennent la fiche relue — après
 * une acceptation, les horaires acceptés. Une saisie en cours reste ; `ficheChangee` dit que la fiche a changé sous elle.
 */
export function choixApresRelecture(
  choix: readonly Horaire[],
  poseesSur: readonly Horaire[],
  relue: readonly Horaire[],
): { choix: Horaire[]; ficheChangee: boolean } {
  const memes = (a: readonly Horaire[], b: readonly Horaire[]) =>
    a.length === b.length && a.every((h) => b.includes(h));
  if (memes(choix, poseesSur) || memes(choix, relue))
    return { choix: [...relue], ficheChangee: false };
  return { choix: [...choix], ficheChangee: !memes(poseesSur, relue) };
}

/** NTanova attend une réponse de l'école. */
export const peutRepondre = (p: Pick<PropositionHoraires, 'statut'>): boolean =>
  p.statut === 'precision_demandee';

/** Ce qui empêche une réponse de partir ; vide : elle peut partir (la base contrôle aussi : 3 à 1 000 caractères). */
export function erreurReponse(texte: string): string | null {
  const t = texte.trim();
  if (t.length < 3) return 'Écrivez votre réponse.';
  if (t.length > 1000) return 'Votre réponse dépasse 1 000 caractères.';
  return null;
}

/** Une révision tirée par la base : un identifiant au format uuid, rien d'autre. */
const REVISION = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

/** L'attribut de la fiche construite qui porte la révision servie de chaque rubrique. */
export const ATTRIBUT_REVISION: Record<RubriqueVitrine, string> = {
  horaires: 'data-revision-horaires',
  equipements: 'data-revision-equipements',
  mot: 'data-revision-mot',
  contact: 'data-revision-contact',
  identite_etablissement: 'data-revision-identite-etablissement',
  identite_site: 'data-revision-identite-site',
  logo: 'data-revision-logo',
  medias_site: 'data-revision-medias-site',
  localisation: 'data-revision-localisation',
  enseignement: 'data-revision-enseignement',
  places_effectifs: 'data-revision-places-effectifs',
  formations_superieur: 'data-revision-formations-superieur',
  admission: 'data-revision-admission',
  agrement: 'data-revision-agrement',
  frais: 'data-revision-frais',
  nouvelles: 'data-revision-nouvelles',
};

/**
 * La révision d'une rubrique que porte une fiche servie (`data-revision-horaires`, lot 3 : `data-revision-equipements`,
 * lot C2-a : `data-revision-mot`, de la fiche construite) ; `null` : la page n'en porte pas (construction d'avant ce lot,
 * site sans révision, mot hors d'une fiche confirmée). Deux marqueurs différents : rien de sûr, `null`.
 */
export function revisionServie(
  html: string,
  rubrique: RubriqueVitrine = 'horaires',
): string | null {
  const attribut = ATTRIBUT_REVISION[rubrique];
  const vues = new Set(
    [...html.matchAll(new RegExp(`${attribut}="([^"]*)"`, 'g'))].map((m) => m[1]!.toLowerCase()),
  );
  if (vues.size !== 1) return null;
  const [r] = vues;
  return r && REVISION.test(r) ? r : null;
}

/**
 * Le moment de construction que porte une fiche servie (`data-construite-le`, lot D des retours du 03/12) : il sépare,
 * dans les mesures de l'administration, l'attente de la construction et le délai entre construction et constat. `null` :
 * la page n'en porte pas (construction d'avant ce lot) ou en porte deux différents.
 */
export function construiteLeServie(html: string): string | null {
  const vues = new Set([...html.matchAll(/data-construite-le="([^"]*)"/g)].map((m) => m[1]!));
  if (vues.size !== 1) return null;
  const [d] = vues;
  return d &&
    /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{3})?Z$/.test(d) &&
    !Number.isNaN(Date.parse(d))
    ? d
    : null;
}

/** L'auteur peut retirer sa proposition tant que NTanova ne l'a pas tranchée. */
export const peutRetirer = (p: Pick<PropositionHoraires, 'statut' | 'mienne'>): boolean =>
  p.mienne && (p.statut === 'envoyee' || p.statut === 'precision_demandee');

/**
 * La phrase que NTanova a écrite pour l'école en refusant : le dernier refus du dialogue (après un échange, la question
 * d'avant n'en est pas un), sinon la phrase servie avec la proposition refusée (`status_reason`). Rien pour une autre
 * décision : le motif d'un changement de périmètre reste interne.
 */
export function phraseDuRefus(
  p: Pick<PropositionHoraires, 'statut' | 'message' | 'dialogue'>,
): string | null {
  if (p.statut !== 'refusee') return null;
  return p.dialogue.filter((m) => m.genre === 'refus').at(-1)?.texte ?? p.message;
}

/** Le port de la page de l'école, ajouté à celui de l'espace école. */
export interface PortVitrineEcole {
  /** `GET /ecole/sites` : les sites où proposer, relus à chaque appel. */
  sitesProposables(): Promise<SiteProposable[]>;
  /** `GET /ecole/sites/{site}/page/horaires` */
  pageHoraires(siteId: string): Promise<PageHoraires>;
  /** `GET /ecole/sites/{site}/propositions` */
  propositions(siteId: string): Promise<PropositionHoraires[]>;
  /** `POST /ecole/propositions` : lève `ErreurProposition`. */
  proposerHoraires(envoi: EnvoiHoraires): Promise<PropositionEnvoyee>;
  /** Lot 3 : `GET /ecole/sites/{site}/page/equipements` */
  pageEquipements(siteId: string): Promise<PageEquipements>;
  /** Lot 3 : les propositions d'équipements du site, de la plus récente à la plus ancienne. */
  propositionsEquipements(siteId: string): Promise<PropositionEquipements[]>;
  /** Lot 3 : `POST /ecole/propositions` (rubrique `equipements`) : lève `ErreurProposition`. */
  proposerEquipements(envoi: EnvoiEquipements): Promise<PropositionEnvoyee>;
  /** Lot C2-a : `GET /ecole/sites/{site}/page/mot` : le mot de l'établissement du site, lisible par tout mandat du site. */
  pageMot(siteId: string): Promise<PageMot>;
  /** Lot C2-a : les propositions du mot de l'établissement (vide sans portée établissement), la plus récente d'abord. */
  propositionsMot(siteId: string): Promise<PropositionMot[]>;
  /** Lot C2-a : `POST /ecole/propositions` (rubrique `mot`) : lève `ErreurProposition` ; `sans_mandat` pour un mandat de site. */
  proposerMot(envoi: EnvoiMot): Promise<PropositionEnvoyee>;
  /** Lot C2-b : `GET /ecole/sites/{site}/page/contact` : contact public, repli enseigne et dates limites du site. */
  pageContact(siteId: string): Promise<PageContact>;
  /** Lot C2-b : les propositions de contact et inscriptions du site, de la plus récente à la plus ancienne. */
  propositionsContact(siteId: string): Promise<PropositionContact[]>;
  /** Lot C2-b : `POST /ecole/propositions` (rubrique `contact`) : lève `ErreurProposition` (`proposer_site`). */
  proposerContact(envoi: EnvoiContact): Promise<PropositionEnvoyee>;
  /**
   * Lot C1 : `GET /public/sites/{site}` : la page du site telle que NTanova l'a publiée, lue dans la projection publique
   * (`public_campuses` et les vues `public_*`), avec les droits d'un visiteur, comme la construction du site. `null` : rien
   * n'est publié pour ce site. Ce n'est ni la base ni la page servie : la page en ligne la reprend à sa construction.
   */
  pagePubliee(siteId: string): Promise<EcolePubliee | null>;
  /**
   * Lot C1, reprise du 05/12 : la fiche SERVIE de ce site, lue à son adresse publique (`/ecoles/<numéro>/`) sur le site web
   * qui sert cet écran, sans cache : ce que lisent les familles. `absente` : aucune fiche à cette adresse. Lève
   * `ErreurReseau` si la fiche ne se lit pas ou ne dit pas ses valeurs (construction d'avant ce lot).
   */
  pageServie(numeroPublic: string): Promise<PageServie>;
  /** `POST /ecole/propositions/{id}/retirer` : lève `ErreurProposition`. */
  retirerProposition(id: string, version: number): Promise<StatutProposition>;
  /** `POST /ecole/propositions/{id}/reponses` : lève `ErreurProposition`. */
  repondreProposition(
    reponse: ReponseEcole,
  ): Promise<{ statut: StatutProposition; version: number; rejouee: boolean }>;
  /** Lot 1 éditeur complet : état consolidé du site (identité, logo, médias, localisation, droits, sites affectés). */
  etatEditeur?(siteId: string): Promise<EtatEditeurSite>;
  /** Lot 1 éditeur complet : toutes les propositions du site (et communes si habilité), toutes rubriques confondues. */
  propositionsSite?(siteId: string): Promise<PropositionGenerique[]>;
  /** Lot 1 éditeur complet : soumission générique d'une rubrique. */
  proposerRubrique?(envoi: {
    id: string;
    siteId: string;
    rubrique: RubriqueVitrine;
    base: unknown;
    propose: unknown;
  }): Promise<PropositionEnvoyee>;
  /** Lot 1 éditeur complet : soumission groupée transactionnelle multi-rubriques (`submit_page_proposal_batch`). */
  proposerLot?(envoi: {
    batchId: string;
    siteId: string;
    items: { id: string; rubrique: RubriqueVitrine; base: unknown; propose: unknown }[];
  }): Promise<
    { id: string; rubrique: RubriqueVitrine; statut: StatutProposition; rejouee: boolean }[]
  >;
  /** Lot 1 éditeur complet : retrait urgent prioritaire (numéro public ou image du site). */
  proposerRetraitUrgent?(envoi: {
    id: string;
    siteId: string;
    rubrique: 'contact' | 'medias_site';
    base: unknown;
    propose: unknown;
    motif: string;
  }): Promise<PropositionEnvoyee>;
  /** Lot 1 éditeur complet : téléversement privé d'une image préparée sous `propositions/<site>/…`. */
  televerserImageEcole?(
    siteId: string,
    image: ImagePreparee,
  ): Promise<{ storagePath: string; thumbPath: string; apercuUrl: string }>;
  /** Lot 1 éditeur complet : supprime des fichiers brouillons non soumis dans `propositions/<site>/…`. */
  supprimerBrouillonsImages?(chemins: string[]): Promise<void>;
  /** Lot 1 éditeur complet : URL signée temporaire d'une image privée de l'école. */
  urlImagePrivee?(storagePath: string): Promise<string | null>;
  /** Lot 1 éditeur complet : divisions géographiques pour le sélecteur de localité. */
  divisionsGeographiques?(): Promise<DivisionOption[]>;
}
