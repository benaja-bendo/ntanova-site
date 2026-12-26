/**
 * La fiche d'une école telle que le relais la remplit, étape par étape, dans son
 * téléphone. Elle part ensuite en trois envois : le relevé, le contact, les photos (le contact ne dépend pas des
 * photos : une photo qui ne part pas ne l'arrête plus, ticket #94).
 */
import { z } from '@/domain/zod';
import { listes, niveauxConnus, typeConnu, type Valeur } from '@/domain/listes';
import { formationsDesNiveaux, lireFormationsVues } from '@/domain/formations-rapides';
import { lirePositionRelais } from '@/domain/coordonnees';
import type { Point } from '@/domain/geo';
import type {
  ContactAEnvoyer,
  EcoleACompleter,
  FormationSaisie,
  PhotoAEnvoyer,
  ReleveAEnvoyer,
  ReleveRecu,
} from '@/domain/types';
import { PERSONNES_MAX, erreursPersonne } from '@/domain/contacts';
import type { EcoleAVoir } from '@/domain/pres-de-vous';
import {
  tachesDeLaCorrection,
  tachesDeLaMission,
  tachesEnPassant,
  type Taches,
} from '@/domain/taches';
import { normaliserTelephone } from '@/domain/telephone';

export interface ContactSaisi {
  fonction: Valeur<'fonction_direction'> | null;
  nom: string;
  whatsapp: string;
  accord: boolean;
  accordLe: string | null;
  /** « Ce qu'on vous a dit », en cas de refus. */
  note: string;
  /** « Autre : … » : de quoi il s'agit (propriétaire, enseignant…). Absent des fiches d'avant. */
  precision?: string;
}

/**
 * Une personne de plus à contacter, en plus de la direction (ticket #96) : un secrétariat, un propriétaire, un
 * enseignant. Son identifiant est créé sur le téléphone : l'envoi se rejoue sans doublon.
 */
export interface AutrePersonne extends ContactSaisi {
  id: string;
}

/** Une photo gardée dans le téléphone (IndexedDB), déjà allégée à moins de 200 Ko. */
export interface PhotoLocale {
  /** Créé sur le téléphone : l'envoi se rejoue sans doublon. */
  id: string;
  role: Valeur<'photo_role'>;
  /** Ses octets, effacés du téléphone dès que la base les a reçus. Jamais un `Blob` : voir `fichierDeLaPhoto`. */
  contenu: ArrayBuffer | null;
  /** Une photo d'avant la version 5, que le téléphone n'a pas encore su relire. Elle reste là : il réessaie à l'ouverture. */
  blob?: Blob | null;
  mime: 'image/webp' | 'image/jpeg';
  octets: number;
  largeur: number;
  hauteur: number;
  prisLe: string;
  envoyee: boolean;
  /** Lot I : « On y voit » (photo de l'étape 1) — ce que le relais dit voir dessus. Absent : pas dit. */
  onYVoit?: CeQuOnVoit[];
}

/** Lot I : ce que la photo de l'étape 1 peut montrer, dans l'ordre des puces. */
export type CeQuOnVoit = 'signboard' | 'entrance' | 'building';
export const ON_Y_VOIT: readonly { valeur: CeQuOnVoit; libelle: string }[] = [
  { valeur: 'signboard', libelle: 'L’enseigne' },
  { valeur: 'entrance', libelle: 'Le portail' },
  { valeur: 'building', libelle: 'Le bâtiment' },
];

/** Un toucher sur une puce « On y voit » : elle se coche ou se décoche, sur la photo de l'enseigne seulement. */
export function basculerCeQuOnVoit(fiche: FicheLocale, cle: CeQuOnVoit): FicheLocale {
  return {
    ...fiche,
    photos: fiche.photos.map((p) => {
      if (p.role !== 'signboard') return p;
      const avant = p.onYVoit ?? [];
      const apres = avant.includes(cle) ? avant.filter((x) => x !== cle) : [...avant, cle];
      return { ...p, onYVoit: ON_Y_VOIT.map((o) => o.valeur).filter((v) => apres.includes(v)) };
    }),
  };
}

/** L'enseigne est la seule photo obligatoire ; on peut en ajouter trois autres au plus. */
/**
 * Cinq photos au plus en plus de l'enseigne (base du 13/11, M2) : des lieux vides pour la page de l'école, et des photos de
 * travail pour NTanova (prospectus, affiche d'inscription, programmes), jamais publiées (règle écrite dans la base).
 */
export const PHOTOS_FACULTATIVES_MAX = 5;

/** Les photos du bonus, en deux groupes (canevas « Espace relais », 12/11) : ce qui peut paraître, et ce qui reste à NTanova. */
export const ROLES_POUR_LA_PAGE = [
  'building',
  'courtyard',
  'room_empty',
  'sports_ground',
  'entrance',
] as const;
export const ROLES_DE_TRAVAIL = ['brochure', 'enrollment_poster', 'programs_board'] as const;

/** Les niveaux pour lesquels l'enseigne ou un panneau annonce des séries, des filières ou des formations. */
export const NIVEAUX_AVEC_FORMATIONS: readonly Valeur<'niveau'>[] = [
  'lycee',
  'technique',
  'superieur',
  'autre_formation',
];

export interface FicheLocale {
  id: string;
  creeeLe: string;
  type: 'releve' | 'correction' | 'contre_visite';
  corrigeReleveId: string | null;
  lotId: string | null;
  /**
   * Le compte du relais qui l'a commencée. Un téléphone peut servir à deux relais : ses fiches non envoyées ne sont ni
   * vues ni envoyées sous un autre compte. Les anciennes fiches sans auteur restent à identifier.
   */
  compteId?: string | null;
  /**
   * Ce que NTanova attend du relais sur cette fiche, quand elle complète une école connue ou en corrige une :
   * photo, position, informations, direction. Gardé dans la fiche au moment où le relais la commence, pour que
   * l'écran ne dépende pas du réseau. Absent d'une école nouvelle (tout est demandé) et des fiches d'avant.
   */
  taches?: Taches | null;
  /**
   * Ce que NTanova a déjà de la fiche qu'on corrige, tel qu'il était à l'ouverture de la correction : la position
   * (pour la montrer sur une carte, même sans réseau), sa précision, la date, et les rôles des photos arrivées. Les
   * images elles-mêmes se relisent chez NTanova (`mesPhotos`). Absent d'un relevé neuf, d'une contre-visite et des
   * fiches d'avant (ticket #72).
   */
  dejaRecu?: {
    position: Point | null;
    precisionM: number | null;
    prisLe: string;
    photos: Valeur<'photo_role'>[];
  } | null;

  // 1/3 : photos et position
  /**
   * L'enseigne (obligatoire) et jusqu'à trois autres photos : panneau des formations, prospectus,
   * vue du bâtiment. Absente des fiches d'avant : la base du téléphone la remplit à la mise à jour.
   */
  photos: PhotoLocale[];
  position: Point | null;
  precisionM: number | null;
  prisLe: string | null;
  /**
   * Comment la position est saisie sur ce brouillon : par le GPS sur place (défaut, absent des fiches d'avant),
   * ou à distance (coordonnées / lien Google Maps collé, ou sans position). Gardé dans le brouillon pour que le
   * GPS ne se relance pas tout seul si le navigateur recharge l'onglet au retour de Google Maps.
   */
  modePosition?: 'gps' | 'a_distance';
  /** Le texte collé dans le champ de position à distance, gardé dans le brouillon. */
  positionTexte?: string;
  /** L'école publiée (ou la fiche du téléphone, sans identifiant d'école) relevée à moins de 40 m. */
  doublonPropose: { ecoleId: string | null; nom: string } | null;
  reponseDoublon: Valeur<'reponse_doublon'> | null;

  // 2/3 : ce qui se voit de la rue (public)
  nomEnseigne: string;
  niveaux: Valeur<'niveau'>[];
  typeEcole: Valeur<'type_ecole'>;
  /**
   * Une ligne libre : le programme, les langues, une mention écrite sur l'enseigne.
   * Absente des fiches faites avant le ticket 12, qui restent valables : toujours lue
   * avec `?? ''`.
   */
  programme?: string;
  /**
   * Les séries, filières ou formations lues sur l'enseigne (« séries C et D, BTS gestion »), pour un lycée,
   * un établissement technique ou professionnel, du supérieur ou une autre formation. Facultatif.
   */
  programmesVus?: string;
  /** Les formations sont sur un panneau, une affiche ou un prospectus pris en photo. */
  programmesEnPhoto?: boolean;
  /**
   * Les séries et filières **cochées** sur place (puces, sans clavier) : elles préremplissent « À valider », rien ne
   * se publie seul. Facultatif : un brouillon écrit avant le 09/11/2026 n'a pas le champ, toujours lu par
   * `lireFormationsVues` (qui rend une liste vide). Le texte libre ci-dessus reste, pour ce que les puces ne disent pas.
   */
  formationsVues?: FormationSaisie[];
  repere: string;
  numeroEnseigne: string;
  /** v2 (13/11) : le sigle écrit sur l'enseigne (« CSLP »), facultatif. Absent des fiches d'avant. */
  sigle?: string;
  /**
   * v2 (13/11) : la réponse à « Déjà sur NTanova ? » quand le relais dit « un autre site de [école] » : l'école choisie,
   * comme un indice pour l'administration. Absent des fiches d'avant.
   */
  autreSiteDe?: { institutionId: string; nom: string } | null;

  // Le bonus (v2, 13/11) : facultatif, il ne bloque jamais l'envoi et n'est pas payé.
  /** Les équipements vus sur place : « vu » seulement, jamais « absent ». */
  vusSurPlace?: Valeur<'equipment_key'>[];
  /** La clôture se voit de la rue : oui, non, ou rien (pas vu). */
  cloture?: 'oui' | 'non' | null;
  /** Une remarque libre du relais (« Inscriptions ouvertes »), privée. */
  remarque?: string;

  // 3/3 : la direction (privé)
  direction: Valeur<'direction_vue'> | null;
  /** Effacé du téléphone dès que la base l'a reçu. */
  contact: ContactSaisi | null;
  /**
   * Les personnes en plus de la direction (deux au plus), chacune effacée du téléphone dès que la base l'a reçue.
   * Absent des fiches d'avant.
   */
  autresPersonnes?: AutrePersonne[];
  repasser: string;

  // L'envoi
  /**
   * `refusee` : la base a refusé la fiche ; elle est sortie de la file avec sa raison (`rejet`) et attend le relais
   * (réessayer, modifier, retirer). Absent des fiches d'avant, qui n'en ont pas besoin.
   */
  etat: 'brouillon' | 'a_envoyer' | 'refusee' | 'envoyee';
  envoyes: { releve: boolean; photo: boolean; contact: boolean };
  dernierEssai: string | null;
  /** Le refus de la base, tant que la fiche attend une décision du relais. Absent des fiches d'avant. */
  rejet?: Rejet | null;
  /** Les envois ratés de suite sans que la base ait répondu (panne, serveur). Absent des fiches d'avant. */
  essais?: number;
  /**
   * Le dernier essai d'envoi qui n'a pas abouti faute de connexion : l'étape, ce que le navigateur a dit, quand.
   * « Mes fiches » le dit au relais ; effacé quand le relais modifie ou relance la fiche (ticket #74).
   */
  dernierEchec?: { etape: EtapeEnvoi; message: string; le: string } | null;
}

/** Les trois temps de l'envoi d'une fiche : le relevé, le contact, puis ses photos. */
export type EtapeEnvoi = 'releve' | 'photo' | 'contact';

/** Ce que la base a refusé : son code, son message (sans le détail de la ligne), à quelle étape, quand. */
export interface Rejet {
  code: string;
  message: string;
  etape: EtapeEnvoi;
  le: string;
}

export function nouvelleFiche(
  id: string,
  maintenant: string,
  lotId: string | null,
  corrige: { releveId: string; nomEnseigne: string } | null = null,
): FicheLocale {
  return {
    id,
    creeeLe: maintenant,
    type: corrige ? 'correction' : 'releve',
    corrigeReleveId: corrige?.releveId ?? null,
    lotId,
    photos: [],
    position: null,
    precisionM: null,
    prisLe: null,
    doublonPropose: null,
    reponseDoublon: null,
    nomEnseigne: corrige?.nomEnseigne ?? '',
    niveaux: [],
    // Comme la base : tant que le relais n'a rien lu sur l'enseigne, c'est « Pas indiqué ».
    // Jamais « Privée » d'avance : un relais pressé déclarerait privée une école publique.
    typeEcole: 'non_indique',
    programme: '',
    programmesVus: '',
    programmesEnPhoto: false,
    formationsVues: [],
    repere: '',
    numeroEnseigne: '',
    direction: null,
    contact: null,
    repasser: '',
    etat: 'brouillon',
    envoyes: { releve: false, photo: false, contact: false },
    dernierEssai: null,
  };
}

/**
 * La contre-visite d'une école connue, confiée au relais : ce qu'on sait déjà est
 * prérempli, le relais le vérifie sur place, et la fiche dit quelle école elle visite.
 * Elle ne reprend que ce que cette version connaît : un type ou un niveau ajouté à la base
 * depuis la dernière mise à jour du téléphone devient « Pas indiqué » ou disparaît, et ne
 * bloque jamais l'étape 2/3.
 */
export function nouvelleContreVisite(
  id: string,
  maintenant: string,
  lotId: string | null,
  ecole: EcoleACompleter,
): FicheLocale {
  return {
    ...nouvelleFiche(id, maintenant, lotId),
    type: 'contre_visite',
    doublonPropose: { ecoleId: ecole.id, nom: ecole.nom },
    reponseDoublon: 'la_meme',
    nomEnseigne: ecole.nom,
    niveaux: niveauxConnus(ecole.niveaux),
    typeEcole: typeConnu(ecole.typeEcole),
    programme: ecole.programme ?? '',
    repere: ecole.repere ?? '',
    numeroEnseigne: ecole.numeroEnseigne ? `+${ecole.numeroEnseigne}` : '',
    taches: tachesDeLaMission(ecole),
  };
}

/** Une école en ligne devant laquelle le relais passe : la même contre-visite, sans consigne ni rencontre imposée. */
export function nouvelleVisiteLibre(
  id: string,
  maintenant: string,
  ecole: EcoleAVoir,
): FicheLocale {
  return {
    ...nouvelleContreVisite(id, maintenant, null, {
      ...ecole,
      programme: null,
      numeroEnseigne: null,
      note: null,
      genre: 'complete',
      etatVerification: 'relevee',
      photos: [],
      contactConfirme: false,
    }),
    taches: tachesEnPassant(ecole.manque),
  };
}

/**
 * La correction d'une fiche que NTanova a renvoyée : tout ce que le relais avait saisi revient, et la fiche dit
 * ce qui est à refaire d'après le motif (une photo floue : la photo, pas le reste). Elle part comme une fiche
 * neuve liée à l'ancienne, avec tout son contenu : une correction dit la vérité entière.
 * Une ligne gardée avant la mise à jour du téléphone n'a pas les derniers champs : elle se lit avec des valeurs par
 * défaut, et un type ou un niveau inconnu devient « Pas indiqué » ou disparaît.
 */
export function nouvelleCorrection(
  id: string,
  maintenant: string,
  lotId: string | null,
  recu: ReleveRecu,
  autres: readonly ReleveRecu[] = [],
): FicheLocale {
  return {
    ...nouvelleFiche(id, maintenant, lotId),
    type: 'correction',
    corrigeReleveId: recu.id,
    nomEnseigne: recu.nomEnseigne,
    niveaux: niveauxConnus(recu.niveaux ?? []),
    typeEcole: typeConnu(recu.typeEcole ?? ''),
    programme: recu.programme ?? '',
    programmesVus: recu.programmesVus ?? '',
    programmesEnPhoto: recu.programmesEnPhoto ?? false,
    // Corriger une fiche, c'est la retrouver cochée : ce que le relais avait coché revient, sans rien redemander.
    formationsVues: lireFormationsVues(recu.formationsVues, niveauxConnus(recu.niveaux ?? [])),
    repere: recu.repere ?? '',
    numeroEnseigne: recu.numeroEnseigne ? `+${recu.numeroEnseigne}` : '',
    direction: recu.direction ?? null,
    repasser: recu.repasser ?? '',
    taches: tachesDeLaCorrection(recu, autres),
    dejaRecu: {
      position: recu.position ?? null,
      precisionM: recu.precisionM ?? null,
      prisLe: recu.prisLe,
      photos: recu.photos ?? [],
    },
  };
}

/**
 * Le titre de l'écran : ce que le relais fait. Il ajoute une école nouvelle, il corrige une fiche que NTanova
 * a renvoyée, il complète une école que NTanova connaît déjà (c'est le mot du bouton qu'il vient de toucher).
 */
const titres: Record<FicheLocale['type'], string> = {
  releve: 'Ajouter une école',
  correction: 'Corriger une fiche',
  contre_visite: 'Compléter une école',
};

export function titreDeLEcran(type: FicheLocale['type']): string {
  return titres[type];
}

// Les photos ---------------------------------------------------------------------

/**
 * Une photo qu'on peut encore envoyer (son fichier est dans le téléphone) ou qui est déjà partie (son fichier s'efface
 * du téléphone une fois reçue). Une ligne dont le fichier a disparu sans être partie n'est plus une photo (ticket #72).
 */
export function photoUtilisable(p: Pick<PhotoLocale, 'contenu' | 'blob' | 'envoyee'>): boolean {
  return p.envoyee || surLeTelephone(p);
}

/** Le fichier de cette photo est encore sur le téléphone. */
export function surLeTelephone(p: Pick<PhotoLocale, 'contenu' | 'blob'>): boolean {
  return p.contenu != null || p.blob != null;
}

/**
 * Le fichier à montrer, refait à partir des octets. Safari ne sait plus lire un `Blob` relu dans IndexedDB dès que sa
 * ligne est réécrite (NotFoundError), et annule l'écriture d'après : on ne garde donc que des octets.
 */
export function fichierDeLaPhoto(p: Pick<PhotoLocale, 'contenu' | 'blob' | 'mime'>): Blob | null {
  return p.contenu ? new Blob([p.contenu], { type: p.mime }) : (p.blob ?? null);
}

/** La photo de l'enseigne, la seule obligatoire. */
export function photoEnseigne(fiche: FicheLocale): PhotoLocale | undefined {
  return fiche.photos.find((p) => p.role === 'signboard');
}

/** Les photos en plus de l'enseigne. */
export function photosFacultatives(fiche: FicheLocale): PhotoLocale[] {
  return fiche.photos.filter((p) => p.role !== 'signboard');
}

export function peutAjouterPhoto(fiche: FicheLocale): boolean {
  return photosFacultatives(fiche).length < PHOTOS_FACULTATIVES_MAX;
}

/** Ajoute une photo ; une seconde « enseigne » remplace la première ; au plus trois photos en plus. */
export function avecPhoto(fiche: FicheLocale, photo: PhotoLocale): FicheLocale {
  if (photo.role === 'signboard') {
    return { ...fiche, photos: [photo, ...fiche.photos.filter((p) => p.role !== 'signboard')] };
  }
  if (!peutAjouterPhoto(fiche)) return fiche;
  return { ...fiche, photos: [...fiche.photos, photo] };
}

export function sansPhoto(fiche: FicheLocale, id: string): FicheLocale {
  return { ...fiche, photos: fiche.photos.filter((p) => p.id !== id) };
}

/** Faut-il demander les séries et filières ? Seulement si un niveau coché en annonce. */
export function demandeLesFormations(niveaux: readonly Valeur<'niveau'>[]): boolean {
  return niveaux.some((n) => NIVEAUX_AVEC_FORMATIONS.includes(n));
}

export function contactVide(): ContactSaisi {
  return { fonction: null, nom: '', whatsapp: '', accord: false, accordLe: null, note: '' };
}

// Les contrôles de chaque étape -----------------------------------------------

/** Les messages d'erreur, champ par champ. Vide : l'étape est complète. */
export type Erreurs = Partial<Record<string, string>>;

/**
 * Les messages à garder à l'écran après un « Suivant » refusé : un champ corrigé perd le sien tout de suite, les autres
 * gardent le leur, et aucun message nouveau ne paraît pendant que le relais écrit.
 */
export function erreursRestantes(montrees: Erreurs, actuelles: Erreurs): Erreurs {
  return Object.fromEntries(Object.entries(actuelles).filter(([champ]) => montrees[champ]));
}

export function erreursDe(resultat: z.ZodSafeParseResult<unknown>): Erreurs {
  if (resultat.success) return {};
  const erreurs: Erreurs = {};
  for (const probleme of resultat.error.issues) {
    const champ = String(probleme.path[0] ?? 'fiche');
    erreurs[champ] ??= probleme.message;
  }
  return erreurs;
}

const etape1 = z
  .object({
    // Seule l'enseigne est obligatoire ; les autres photos sont facultatives.
    // Une enseigne dont le fichier a disparu du téléphone sans être partie n'est pas une photo (ticket #72).
    photos: z.custom<PhotoLocale[]>(
      (v) =>
        Array.isArray(v) &&
        v.some((p: PhotoLocale) => p.role === 'signboard' && photoUtilisable(p)),
      { message: "Ajoutez la photo de l'enseigne." },
    ),
    doublonPropose: z.unknown(),
    reponseDoublon: z.unknown(),
  })
  .refine((f) => f.doublonPropose == null || f.reponseDoublon != null, {
    message: 'Dites si c’est la même école.',
    path: ['reponseDoublon'],
  });

/**
 * La position n'est pas exigée : si le GPS échoue, le relais peut continuer, et NTanova le voit.
 * L'enseigne l'est, sauf quand NTanova l'a déjà et que le relais n'a pas à la reprendre (voir `Taches`).
 */
export function erreursEtape1(fiche: FicheLocale): Erreurs {
  const erreurs = erreursDe(etape1.safeParse(fiche));
  const enseigneExigee = fiche.taches?.photo ?? true;
  // L'erreur de l'enseigne s'affiche sous la photo, qui s'appelait `photo` avant les photos multiples.
  if (erreurs.photos) {
    if (enseigneExigee) erreurs.photo = erreurs.photos;
    delete erreurs.photos;
  }
  if (fiche.modePosition === 'a_distance' && (fiche.positionTexte ?? '').trim() !== '') {
    const lecture = lirePositionRelais(fiche.positionTexte ?? '');
    if (lecture.erreur) erreurs.position = lecture.erreur;
  }
  return erreurs;
}

const telephoneFacultatif = (message: string) =>
  z.string().refine((v) => v.trim() === '' || normaliserTelephone(v) !== null, { message });

const etape2 = z.object({
  nomEnseigne: z
    .string()
    .trim()
    .min(1, "Écrivez le nom qui est sur l'enseigne.")
    .max(200, 'Ce nom est trop long.'),
  // Ces deux listes ne bloquent personne : rien n'y est obligatoire. Une valeur que la
  // version ne connaît pas dit pourquoi, en français, à l'endroit où le relais la voit.
  niveaux: z.array(z.enum(listes.niveau, { message: 'Choisissez les niveaux dans la liste.' })),
  typeEcole: z.enum(listes.type_ecole, { message: 'Choisissez un type d’école dans la liste.' }),
  programme: z.string().max(200, 'Cette ligne est trop longue.').optional(),
  programmesVus: z.string().max(600, 'Cette liste est trop longue.').optional(),
  repere: z.string().max(300, 'Ce repère est trop long.'),
  numeroEnseigne: telephoneFacultatif('Ce numéro ne semble pas complet.'),
});

export function erreursEtape2(fiche: FicheLocale): Erreurs {
  return erreursDe(etape2.safeParse(fiche));
}

const etape3 = z.discriminatedUnion('direction', [
  z.object({
    direction: z.literal('vue'),
    contact: z
      .object({
        fonction: z.enum(listes.fonction_direction, { message: 'Choisissez sa fonction.' }),
        nom: z.string().max(120, 'Ce nom est trop long.'),
        accord: z.boolean(),
        whatsapp: z.string(),
      })
      .refine((c) => c.accord || c.whatsapp.trim() === '', {
        message: 'Sans son accord, ne notez pas son numéro.',
        path: ['whatsapp'],
      })
      .refine((c) => c.whatsapp.trim() === '' || normaliserTelephone(c.whatsapp) !== null, {
        message: 'Ce numéro ne semble pas complet.',
        path: ['whatsapp'],
      }),
  }),
  z.object({ direction: z.literal('absente'), repasser: z.string().max(200) }),
  z.object({
    direction: z.literal('refus'),
    contact: z.object({ note: z.string().max(1000, 'Ce texte est trop long.') }).nullable(),
  }),
]);

export function erreursEtape3(fiche: FicheLocale): Erreurs {
  // Le contact de la direction est déjà confirmé, ou déjà parti avec la fiche qu'on corrige : rien à refaire ici.
  if (fiche.taches && !fiche.taches.direction) return {};
  if (fiche.direction === null) return { direction: 'Dites si vous avez vu la direction.' };
  const resultat = etape3.safeParse(fiche);
  // Les erreurs du contact portent le nom du champ du contact (fonction, whatsapp…).
  const erreurs: Erreurs = {};
  if (!resultat.success) {
    for (const probleme of resultat.error.issues) {
      const champ = String(probleme.path.at(-1) ?? 'fiche');
      erreurs[champ] ??= probleme.message;
    }
  }
  // Les autres personnes : leurs erreurs portent le rang de la personne (`personne0.fonction`).
  if (fiche.direction === 'vue') {
    (fiche.autresPersonnes ?? []).forEach((p, i) => {
      for (const [champ, message] of Object.entries(
        erreursPersonne({
          fonction: p.fonction,
          precision: p.precision ?? '',
          nom: p.nom,
          whatsapp: p.whatsapp,
          accord: p.accord,
          note: '',
        }),
      )) {
        if (message) erreurs[`personne${i}.${champ}`] = message;
      }
    });
  }
  return erreurs;
}

/** Ajoute une personne à contacter, vide, si la fiche n'en a pas déjà trois (la direction comprise). */
export function ajouterUnePersonne(fiche: FicheLocale, id: string): FicheLocale {
  const autres = fiche.autresPersonnes ?? [];
  if (autres.length + 1 >= PERSONNES_MAX) return fiche;
  return { ...fiche, autresPersonnes: [...autres, { ...contactVide(), id }] };
}

export function retirerUnePersonne(fiche: FicheLocale, id: string): FicheLocale {
  return { ...fiche, autresPersonnes: (fiche.autresPersonnes ?? []).filter((p) => p.id !== id) };
}

// Ce qui part vers la base ----------------------------------------------------

const vide = (texte: string) => (texte.trim() === '' ? null : texte.trim());

export function versReleve(fiche: FicheLocale): ReleveAEnvoyer {
  return {
    id: fiche.id,
    lotId: fiche.lotId,
    type: fiche.type,
    corrigeReleveId: fiche.corrigeReleveId,
    position: fiche.position,
    precisionM: fiche.precisionM === null ? null : Math.round(fiche.precisionM),
    prisLe: fiche.prisLe ?? fiche.creeeLe,
    reponseDoublon: fiche.reponseDoublon,
    doublonDe: fiche.reponseDoublon === 'la_meme' ? (fiche.doublonPropose?.ecoleId ?? null) : null,
    nomEnseigne: fiche.nomEnseigne.trim(),
    niveaux: fiche.niveaux,
    typeEcole: fiche.typeEcole,
    programme: vide(fiche.programme ?? ''),
    // Les séries ou filières ne se gardent que si un niveau coché en annonce : une fiche corrigée ne traîne pas
    // une note devenue sans objet.
    programmesVus: demandeLesFormations(fiche.niveaux) ? vide(fiche.programmesVus ?? '') : null,
    programmesEnPhoto: demandeLesFormations(fiche.niveaux) && (fiche.programmesEnPhoto ?? false),
    // Un brouillon d'avant n'a pas la liste (lue vide) ; on ne garde que les filières d'un niveau coché : la base refuse
    // d'accepter une filière dont le cycle n'est pas dans les niveaux de la fiche.
    formationsVues: demandeLesFormations(fiche.niveaux)
      ? formationsDesNiveaux(lireFormationsVues(fiche.formationsVues), fiche.niveaux)
      : [],
    repere: vide(fiche.repere),
    numeroEnseigne: normaliserTelephone(fiche.numeroEnseigne),
    direction: fiche.direction,
    repasser: fiche.direction === 'absente' ? vide(fiche.repasser) : null,
    sigle: vide(fiche.sigle ?? ''),
    remarque: vide(fiche.remarque ?? ''),
    vusSurPlace: [...new Set(fiche.vusSurPlace ?? [])],
    cloture: fiche.cloture ?? null,
    autreSiteDe:
      fiche.reponseDoublon === 'autre_site' ? (fiche.autreSiteDe?.institutionId ?? null) : null,
  };
}

/** Le bonus est commencé : un équipement vu, la clôture dite, une remarque ou une photo en plus. */
export function bonusCommence(fiche: FicheLocale): boolean {
  return (
    (fiche.vusSurPlace ?? []).length > 0 ||
    (fiche.cloture ?? null) !== null ||
    (fiche.remarque ?? '').trim() !== '' ||
    photosFacultatives(fiche).length > 0
  );
}

/** Les photos qui attendent encore d'être envoyées, l'enseigne d'abord. */
export function versPhotos(fiche: FicheLocale): PhotoAEnvoyer[] {
  return [...fiche.photos]
    .sort((a, b) => Number(b.role === 'signboard') - Number(a.role === 'signboard'))
    .flatMap((p) =>
      p.envoyee || !surLeTelephone(p)
        ? []
        : [
            {
              id: p.id,
              role: p.role,
              contenu: p.contenu,
              ...(p.blob ? { blob: p.blob } : {}),
              mime: p.mime,
              octets: p.octets,
              largeur: p.largeur,
              hauteur: p.hauteur,
              prisLe: p.prisLe,
              ...(p.onYVoit ? { onYVoit: p.onYVoit } : {}),
            },
          ],
    );
}

/** Le contact à envoyer, ou null s'il n'y a rien à envoyer. */
export function versContact(fiche: FicheLocale): ContactAEnvoyer | null {
  const c = fiche.contact;
  if (c === null) return null;
  if (fiche.direction === 'vue') {
    return {
      releveId: fiche.id,
      fonction: c.fonction,
      precisionFonction: c.fonction === 'autre' ? vide(c.precision ?? '') : null,
      nom: vide(c.nom),
      whatsapp: c.accord ? normaliserTelephone(c.whatsapp) : null,
      accord: c.accord,
      accordLe: c.accord ? c.accordLe : null,
      note: null,
    };
  }
  if (fiche.direction === 'refus' && vide(c.note) !== null) {
    return {
      releveId: fiche.id,
      fonction: null,
      nom: null,
      whatsapp: null,
      accord: false,
      accordLe: null,
      note: vide(c.note),
    };
  }
  return null;
}

/** Les personnes en plus de la direction, chacune avec son identifiant. Rien quand la direction n'a pas été vue. */
export function versAutresPersonnes(fiche: FicheLocale): ContactAEnvoyer[] {
  if (fiche.direction !== 'vue') return [];
  return (fiche.autresPersonnes ?? []).map((p) => ({
    releveId: fiche.id,
    contactId: p.id,
    fonction: p.fonction,
    precisionFonction: p.fonction === 'autre' ? vide(p.precision ?? '') : null,
    nom: vide(p.nom),
    whatsapp: p.accord ? normaliserTelephone(p.whatsapp) : null,
    accord: p.accord,
    accordLe: p.accord ? p.accordLe : null,
    note: null,
  }));
}

/** La fiche est-elle entièrement partie ? */
export function toutEnvoye(fiche: FicheLocale): boolean {
  return (
    fiche.envoyes.releve &&
    fiche.envoyes.photo &&
    fiche.envoyes.contact &&
    (fiche.autresPersonnes ?? []).length === 0 &&
    fiche.photos.every((p) => p.envoyee)
  );
}
