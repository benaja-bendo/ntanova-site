/**
 * La fiche d'une école dans l'administration, v2 (lot D du ticket 165, canevas « Fiche d'école », planches admin) : ce qui
 * manque et qui peut le donner, les demandes faites, les images de l'école. Pur : ni DOM, ni réseau.
 */
import { libelleDiplome } from './libelles';
import type { Valeur } from './listes';

/** Un manque : ce qui manque au site (calculé par la base, ou une demande précisée), qui peut le donner, et sa demande. */
export interface Manque {
  sujet: Valeur<'request_topic'>;
  detail: string | null;
  quiPeut: Valeur<'request_target'>[];
  demandeLe: string | null;
  demandeA: Valeur<'request_target'> | null;
  demandeId: string | null;
}

export const libelleSujetDemande: Record<Valeur<'request_topic'>, string> = {
  logo: 'Logo',
  frais: 'Frais',
  agrement: 'Agrément',
  photos: 'Photos',
  contact: 'Contact',
  admission: 'Admission',
  horaires: 'Horaires et langue',
  visite: 'Visite sur place',
  autre: 'Autre',
};

/** Ce qu'un relais doit faire pour un manque, prérempli dans la mission (le fondateur le corrige). */
export const tacheDuManque: Partial<Record<Valeur<'request_topic'>, string>> = {
  frais: 'Photographier le prospectus des frais, en entier.',
  photos: 'Photographier la cour et une salle vides, sans enfant.',
  contact: 'Demander le contact de la direction, avec son accord.',
  admission: 'Photographier l’affiche des inscriptions ou de l’admission.',
  // 17/11 : une école ajoutée par NTanova ; le passage du relais rend son épingle pleine.
  visite: 'Passer à l’école : photographier l’enseigne et vérifier sa position sur la carte.',
};

/**
 * Pourquoi le relais y retourne, en une phrase vouvoyée, déduite des manques (planche « Une mission » : « Pourquoi : la ligne
 * de la 3e était illisible… »). Le détail d'un manque (« Frais de la 3e : illisible sur le prospectus ») passe en premier ;
 * sinon, le libellé de ce qui manque sur la fiche. Le fondateur peut la réécrire avant de confier.
 */
export function raisonDesManques(manques: Pick<Manque, 'sujet' | 'detail'>[]): string {
  const morceaux = manques.map((m) =>
    m.detail?.trim()
      ? m.detail.trim()
      : `${libelleSujetDemande[m.sujet].toLowerCase()} manque sur la fiche`,
  );
  const uniques = [...new Set(morceaux)];
  if (uniques.length === 0) return '';
  const phrase = uniques.join(' ; ');
  return phrase.charAt(0).toUpperCase() + phrase.slice(1) + '.';
}

/** « Logo : demandé à l'école le 13 nov. » ; « Frais : à faire ». */
export function etatDuManque(m: Manque, dateCourte: (j: string) => string): string {
  if (m.demandeLe && m.demandeA === 'ecole')
    return `demandé à l’école le ${dateCourte(m.demandeLe)}`;
  if (m.demandeLe && m.demandeA === 'relais')
    return `confié à un relais le ${dateCourte(m.demandeLe)}`;
  return 'à faire';
}

/** Le message WhatsApp à l'école : une seule phrase, qui nomme l'école et ce qui manque ; jamais un lien privé. */
export function messageALEcole(nom: string, manques: Manque[]): string {
  const sujets = manques.map((m) =>
    m.detail ? m.detail : libelleSujetDemande[m.sujet].toLowerCase(),
  );
  const liste =
    sujets.length <= 1
      ? (sujets[0] ?? '')
      : `${sujets.slice(0, -1).join(', ')} et ${sujets.at(-1)}`;
  return `Bonjour, c’est NTanova. Pour compléter la fiche de ${nom}, pourriez-vous nous envoyer : ${liste} ? Merci.`;
}

/** Une image de l'école, vue par l'administration. */
export interface MediaAdmin {
  id: string;
  genre: Valeur<'media_kind'>;
  sujet: Valeur<'media_subject'>;
  legende: string | null;
  /** Une adresse signée, le temps de la relire (jamais publiée). */
  adresse: string | null;
  controleLe: string | null;
  publique: boolean;
  source: Valeur<'media_source'>;
  /** Ticket 205 (A34) : d'où vient l'image (un lien, la page Facebook…), privé ; nul : pas dit. */
  origine?: string | null;
  /** Ticket 236 : la photo d'un relevé que l'image reprend telle quelle ; nul pour un fichier ajouté. */
  photoDuReleve?: string | null;
}

/** Ce que l'administration envoie pour une image : déjà réduite dans le navigateur, avec sa miniature. */
export interface ImagePreparee {
  plein: Blob;
  miniature: Blob;
  mime: 'image/webp' | 'image/jpeg';
  largeur: number;
  hauteur: number;
}

export interface NouveauMedia {
  genre: Valeur<'media_kind'>;
  sujet: Valeur<'media_subject'>;
  legende: string | null;
  /** « Sans enfant ni personne reconnaissable », coché par l'administration : sans lui, rien n'est public. */
  controle: boolean;
  publique: boolean;
  /** Une photo d'un relevé (reprise telle quelle), ou un fichier envoyé. */
  photoDuReleve?: string;
  image?: ImagePreparee;
  /** Ticket 205 (A34) : d'où vient l'image, privé. */
  origine?: string | null;
}

export const GALERIE_MAX = 12;

/** Les longueurs que la base admet pour une image (`campus_media_caption_check`, `campus_media_source_note_check`). */
export const LEGENDE_AU_PLUS = 60;
export const SOURCE_AU_PLUS = 300;
/** Compté comme la base : des caractères, une fois les bords enlevés. */
export const depasse = (texte: string, auPlus: number) => [...texte.trim()].length > auPlus;
/** Ce que l'écran et l'adaptateur disent d'un texte trop long. */
export const legendeTropLongue = (fichier?: string) =>
  `La légende${fichier ? ` de ${fichier}` : ''} dépasse ${LEGENDE_AU_PLUS} caractères : raccourcis-la.`;
export const SOURCE_TROP_LONGUE = `« D’où vient l’image ? » dépasse ${SOURCE_AU_PLUS} caractères : raccourcis ce texte.`;

/** Ce qu'on peut ajouter : un logo par école, une couverture par site, douze images de galerie au plus. */
export function placesLibres(medias: MediaAdmin[]): Record<Valeur<'media_kind'>, boolean> {
  return {
    logo: !medias.some((m) => m.genre === 'logo'),
    cover: !medias.some((m) => m.genre === 'cover'),
    gallery: medias.filter((m) => m.genre === 'gallery').length < GALERIE_MAX,
    // Ticket 205 (A6) : les documents (prospectus, tarifs) ne sont pas comptés.
    document: true,
  };
}

/** Une mission confiée avec ce qu'il faut faire, pourquoi, la date limite et le montant (base du 13/11, M1). */
export interface DetailsMission {
  tache: string | null;
  raison: string | null;
  avantLe: string | null;
  paieXaf: number | null;
}

/** Une nouvelle, vue par l'administration ; l'accord de l'école (qui, canal, date) reste privé. */
export interface NouvelleAdmin {
  id: string;
  genre: Valeur<'post_kind'>;
  titre: string;
  texte: string;
  publieeLe: string;
  fournieParLEcole: boolean;
  etat: Valeur<'post_state'>;
}

export interface NouvelleASaisir {
  genre: Valeur<'post_kind'>;
  titre: string;
  texte: string;
  publieeLe: string;
  fournieParLEcole: boolean;
  accord: {
    qui: Valeur<'fonction_direction'>;
    canal: 'whatsapp' | 'appel' | 'sur_place' | 'autre' | 'fondateur';
    le: string;
  } | null;
}

/** Ce qui manque à une nouvelle avant de la publier, dit près du bouton ; `null` quand elle peut partir. */
export function raisonDeNePasPublier(n: NouvelleASaisir, aujourdhui: string): string | null {
  if (!n.titre.trim() || n.titre.trim().length > 80) return 'Un titre, 80 caractères au plus.';
  if (!n.texte.trim() || n.texte.trim().length > 400) return 'Un texte, 400 caractères au plus.';
  if (!n.accord || !n.accord.le)
    return 'L’accord daté de l’école manque : sans lui, rien ne paraît.';
  if (n.accord.le > aujourdhui) return 'La date de l’accord ne peut pas être dans le futur.';
  return null;
}

export interface AdmissionASaisir {
  anneeScolaire: string;
  pieces: string[];
  ouDeposer: string | null;
  surPlaceSeulement: boolean;
  declareeLe: string;
  /** Ticket 205 (A25) : une rentrée de plus porte un libellé (« 2e rentrée », « Master »). */
  etapes: {
    etape: Valeur<'admission_step'>;
    debut: string;
    fin: string | null;
    libelle?: string | null;
  }[];
}

/** Ticket 205 (A25) : cinq rentrées au plus dans une année, la principale comprise. */
export const RENTREES_MAX = 5;

/** Une étape dont la fin précède le début ne part pas : la phrase le dit, étape par étape. */
export function erreurDuCalendrier(a: AdmissionASaisir): string | null {
  for (const e of a.etapes)
    if (e.fin && e.fin < e.debut) return 'Une étape finit avant de commencer : vérifie ses dates.';
  const autres = a.etapes.filter(
    (e) => e.etape === 'rentree' && e.libelle !== undefined && e.libelle !== null,
  );
  if (autres.some((e) => !e.libelle!.trim() || e.libelle!.trim().length > 40))
    return 'Une rentrée de plus porte un libellé (« 2e rentrée », « Master »), 40 caractères au plus.';
  if (autres.some((e) => !e.debut)) return 'Une rentrée de plus a sa date.';
  const libelles = autres.map((e) => e.libelle!.trim().toLocaleLowerCase('fr'));
  if (new Set(libelles).size !== libelles.length) return 'Deux rentrées portent le même libellé.';
  if (a.etapes.filter((e) => e.etape === 'rentree').length > RENTREES_MAX)
    return `${RENTREES_MAX} rentrées au plus dans une année.`;
  if (!a.anneeScolaire.trim() || !a.declareeLe)
    return 'L’année scolaire et la date où l’école l’a dit sont requises.';
  if (a.pieces.length > 10) return 'Dix pièces au plus.';
  return null;
}

// Lot F (13/11) : le détail des formations du supérieur ---------------------------------------------------------------------------

/**
 * Le détail d'une formation, dit par l'école (planche « Sup · formation ») : durée, niveau demandé, sélection, frais de
 * dossier, « Diplôme délivré par » (mot exact à confirmer auprès d'une école, choix C6). Tout est facultatif ; ce qui est
 * dit porte la date où l'école l'a dit. Mêmes règles que `set_program_details`.
 */
export interface DetailsFormation {
  dureeAnnees: number | null;
  niveauDemande: string | null;
  selection: Valeur<'selection_kind'> | null;
  fraisDossier: number | null;
  delivrePar: string | null;
  /** Le jour où l'école l'a dit ; obligatoire dès qu'un détail est rempli. */
  ditLe: string | null;
  /** Ticket 199 (A1) : le jour du OUI de l'école sur le frais de dossier (lu seulement ; nul : il n'est pas public). */
  fraisDossierConfirmeLe?: string | null;
}

export interface FormationDuSuperieur {
  id: string;
  titre: string;
  cycle: Valeur<'niveau'>;
  details: DetailsFormation;
  /** Lot 2 (14/11), planche « Licence en droit des affaires » : le reste de la formation. */
  diplome?: Valeur<'diploma_kind'> | null;
  /** L'adresse du domaine (`droit`, `gestion`…). */
  domaine?: string | null;
  rythmes?: Valeur<'study_rhythm'>[];
  /** Les frais par an (FCFA), une ligne « par an » liée à la formation. */
  fraisParAn?: number | null;
  autorisation?: AutorisationFormation | null;
  /** Lot 2 du site public (15/11) : les séries du bac que la formation admet, dites par l'école ; vide ou nul : pas dit. */
  seriesAdmises?: Valeur<'bac_track'>[] | null;
}

/** L'autorisation d'une formation : la référence de l'arrêté, sa date, et sur quoi NTanova l'a vue. */
export interface AutorisationFormation {
  /** Connu à la relecture : l'identifiant de l'agrément, pour y joindre la photo de l'arrêté. */
  id?: string;
  reference: string;
  le: string;
  preuve: GenrePreuve;
}

/** Tout le tiroir « modifier une formation » : enregistré d'un seul geste (`save_program_sheet`). */
export interface FicheFormation extends DetailsFormation {
  titre: string;
  diplome: Valeur<'diploma_kind'> | null;
  domaine: string | null;
  rythmes: Valeur<'study_rhythm'>[];
  fraisParAn: number | null;
  /** Nulle : « Pas encore vue » (une autorisation déjà saisie est retirée). */
  autorisation: AutorisationFormation | null;
  /** Lot 2 (15/11) : les séries du bac admises ; vide : pas dit. Absent : la fiche n'y touche pas. */
  seriesAdmises?: Valeur<'bac_track'>[];
}

/** Ce qui ne va pas dans le tiroir, en une phrase, ou nul. */
export function erreurDeLaFiche(f: FicheFormation, aujourdHui: string): string | null {
  if (!f.titre.trim()) return 'Écris l’intitulé de la formation.';
  if (f.titre.trim().length > 160) return 'L’intitulé tient en 160 caractères.';
  const details = erreurDesDetails(f, aujourdHui);
  if (details) return details;
  if (f.fraisParAn !== null && !(Number.isInteger(f.fraisParAn) && f.fraisParAn >= 0))
    return 'Les frais par an sont un montant en FCFA, sans virgule.';
  if (f.fraisParAn !== null && (!f.ditLe || f.ditLe > aujourdHui))
    return 'Indique le jour où l’école a donné les frais (pas une date future).';
  if (f.autorisation) {
    if (!f.autorisation.reference.trim()) return 'Écris la référence de l’arrêté.';
    // Ticket 205 (A22) : une autorisation citée par l'école se note sans la date de l'arrêté.
    const sansDate = f.autorisation.preuve === 'dit_ecole' && !f.autorisation.le;
    if (
      !sansDate &&
      (!/^\d{4}-\d{2}-\d{2}$/.test(f.autorisation.le) || f.autorisation.le > aujourdHui)
    )
      return 'Indique la date de l’arrêté (pas une date future).';
  }
  return null;
}

export const detailsVides = (): DetailsFormation => ({
  dureeAnnees: null,
  niveauDemande: null,
  selection: null,
  fraisDossier: null,
  delivrePar: null,
  ditLe: null,
});

export function sansDetail(d: DetailsFormation): boolean {
  return (
    d.dureeAnnees === null &&
    !d.niveauDemande?.trim() &&
    d.selection === null &&
    d.fraisDossier === null &&
    !d.delivrePar?.trim()
  );
}

/** Ce qui ne va pas, en une phrase, ou nul. */
export function erreurDesDetails(d: DetailsFormation, aujourdHui: string): string | null {
  if (
    d.dureeAnnees !== null &&
    !(d.dureeAnnees >= 0.5 && d.dureeAnnees <= 8 && (d.dureeAnnees * 2) % 1 === 0)
  )
    return 'La durée se dit en années, de 0,5 à 8 (par demi-année).';
  if (d.niveauDemande && d.niveauDemande.trim().length > 80)
    return 'Le niveau demandé tient en 80 caractères.';
  if (d.fraisDossier !== null && !(Number.isInteger(d.fraisDossier) && d.fraisDossier >= 0))
    return 'Les frais de dossier sont un montant en FCFA, sans virgule.';
  if (d.delivrePar && d.delivrePar.trim().length > 120)
    return '« Diplôme délivré par » tient en 120 caractères.';
  if (!sansDetail(d) && (!d.ditLe || !/^\d{4}-\d{2}-\d{2}$/.test(d.ditLe) || d.ditLe > aujourdHui))
    return 'Indique le jour où l’école l’a dit (pas une date future).';
  return null;
}

// Lot F : la preuve d'une autorisation ---------------------------------------------------------------------------------------------

/** Ce qui prouve la référence d'un agrément : la photo du document, le document vu sur place, ou l'école qui le dit. */
export type GenrePreuve = 'photo' | 'document_vu' | 'dit_ecole';

export const libelleGenrePreuve: Record<GenrePreuve, string> = {
  photo: 'Photo du document',
  document_vu: 'Document vu sur place',
  dit_ecole: 'Dit par l’école, sans document',
};

export interface PreuveAgrement {
  genre: GenrePreuve;
  /** La photo d'un relevé accepté (photo de travail). */
  photoId: string | null;
  /** Le fichier téléversé par l'administration (sous `ecoles/<site>/preuves/`), jamais public. */
  chemin: string | null;
}

/** Ce que l'admin envoie : une photo de relevé, ou un fichier à téléverser, ou rien (document vu, dit par l'école). */
export interface PreuveASaisir {
  genre: GenrePreuve;
  photoId?: string | null;
  image?: ImagePreparee | null;
}

// Lot 3 du cahier : « Est-ce une école connue ? » ------------------------------------------------------------------------------------

/**
 * Un candidat de `similar_schools` : un site (ou un relevé en attente) proche par le nom ou la distance, avec le verdict de la
 * base : `deja_la` (même endroit), `autre_site` (même nom, plus loin), `voisine` (autre nom, tout près). Rien n'est jamais
 * fusionné : l'administration choisit.
 */
export interface EcoleSimilaire {
  genre: 'campus' | 'releve';
  id: string;
  institutionId: string | null;
  nom: string;
  sigle: string | null;
  etat: string;
  distanceM: number | null;
  ressemblance: number;
  verdict: 'deja_la' | 'autre_site' | 'voisine';
  /** Ticket 201 (A18) : l'école a-t-elle une position ? Une mission est-elle ouverte pour elle ? (absents : pas dit) */
  situe?: boolean;
  missionOuverte?: boolean;
}

/** Ticket 201 (A35) : d'où vient la position d'un site ; nul : pas dit. */
export type SourcePosition = 'relais' | 'ecole' | 'carte_en_ligne';
export const libelleSourcePosition: Record<SourcePosition, string> = {
  relais: 'relevée par un relais',
  ecole: 'donnée par l’école',
  carte_en_ligne: 'd’après une carte en ligne',
};

/** Le même verdict que la base (100 m, 500 m, ressemblance 0,45), pour le faux serveur et les tests. */
export function verdictDeProximite(
  distanceM: number | null,
  ressemblance: number,
  situe = true,
): EcoleSimilaire['verdict'] | null {
  // Lot G : un autre nom tout près est une voisine (planche « Est-ce une école connue ? »), plus « déjà dans la base ».
  if (distanceM !== null && distanceM <= 500 && ressemblance >= 0.45) return 'deja_la';
  // Ticket 201 (A18) : une école connue que personne n'a encore située ; le même nom, c'est d'abord elle.
  if (!situe && ressemblance >= 0.45) return 'deja_la';
  if (ressemblance >= 0.45) return 'autre_site';
  if (distanceM !== null && distanceM <= 500) return 'voisine';
  return null;
}

/** Une rubrique de la fiche publique, remplie ou non (lot G : « X rubriques remplies sur Y »). */
export interface RubriqueRemplie {
  titre: string;
  remplie: boolean;
}

export interface CompletudeDeLaFiche {
  rubriques: RubriqueRemplie[];
  remplies: number;
  total: number;
  /** Ce qui manque et que l'école peut donner, sans demande ouverte : « Z à demander ». */
  aDemander: number;
}

/**
 * Lot G (13/11/2026), en-tête de la fiche admin en plein écran : combien de rubriques de la page publique ont un contenu.
 * Neuf pour toutes les écoles (logo, couverture, photos, en bref, sur place, frais, contact, agrément, mot de la direction),
 * plus les formations pour le supérieur et le technique. Les nouvelles n'y sont pas : la page les cache quand il n'y en a
 * aucune, ce n'est pas un manque.
 */
export function completudeDeLaFiche(
  e: Pick<
    import('./ports').EcoleVue,
    | 'niveaux'
    | 'repere'
    | 'equipements'
    | 'frais'
    | 'contactPublic'
    | 'agrements'
    | 'motDirection'
    | 'formations'
  >,
  medias: readonly Pick<MediaAdmin, 'genre' | 'publique'>[],
  manques: readonly Pick<Manque, 'quiPeut' | 'demandeLe'>[],
): CompletudeDeLaFiche {
  const publique = (genre: MediaAdmin['genre']) =>
    medias.some((m) => m.genre === genre && m.publique);
  const rubriques: RubriqueRemplie[] = [
    { titre: 'Logo', remplie: publique('logo') },
    { titre: 'Couverture', remplie: publique('cover') },
    { titre: 'Photos', remplie: publique('gallery') },
    { titre: 'En bref', remplie: e.niveaux.length > 0 && !!e.repere },
    { titre: 'Sur place', remplie: (e.equipements ?? []).length > 0 },
    { titre: 'Frais', remplie: (e.frais ?? []).length > 0 },
    { titre: 'Contact', remplie: !!e.contactPublic },
    { titre: 'Agrément', remplie: (e.agrements ?? []).length > 0 },
    { titre: 'Mot de la direction', remplie: !!e.motDirection },
  ];
  if (e.niveaux.some((n) => n === 'superieur' || n === 'technique'))
    rubriques.push({ titre: 'Formations', remplie: e.formations > 0 });
  const remplies = rubriques.filter((r) => r.remplie).length;
  return {
    rubriques,
    remplies,
    total: rubriques.length,
    aDemander: manques.filter((m) => m.quiPeut.includes('ecole') && !m.demandeLe).length,
  };
}

/** « 7 rubriques remplies sur 10 · 3 à demander » (sans « · 0 à demander »). */
export function completudeEnMots(c: CompletudeDeLaFiche): string {
  const base = `${c.remplies} rubrique${c.remplies > 1 ? 's' : ''} remplie${c.remplies > 1 ? 's' : ''} sur ${c.total}`;
  return c.aDemander > 0 ? `${base} · ${c.aDemander} à demander` : base;
}

// Ticket 203 : plusieurs sites -------------------------------------------------------------------------------------------

/** Sans accent, en minuscules, la ponctuation lue comme un espace : « Électricité » = « electricite ». */
const normaliser = (texte: string): string =>
  texte
    .normalize('NFD')
    .replace(/\p{Diacritic}/gu, '')
    .toLowerCase()
    .replace(/[^\p{L}\p{N}\s]+/gu, ' ')
    .replace(/\s+/g, ' ')
    .trim();

/**
 * A13 : le titre de la fiche admin. Le sigle quand l'école en a un (« ESTAM »), le nom complet en dessous ; sinon le nom
 * seul. Le nom du site n'y est pas : il est déjà dans la ligne qui suit.
 */
export function titreDeFiche(e: { nom: string; sigle?: string | null }): {
  titre: string;
  nomComplet: string | null;
} {
  const sigle = e.sigle?.trim();
  if (!sigle || normaliser(sigle) === normaliser(e.nom)) return { titre: e.nom, nomComplet: null };
  return { titre: sigle, nomComplet: e.nom };
}

/**
 * A3 : les formations d'un autre site, avec celles qui sont déjà sur ce site-ci (même intitulé, même cycle, sans tenir
 * compte de la casse ni des accents, comme la base). Une formation déjà là ne se coche pas.
 */
export function formationsACopier<F extends Pick<FormationDuSuperieur, 'id' | 'titre' | 'cycle'>>(
  source: readonly F[],
  cible: readonly Pick<FormationDuSuperieur, 'titre' | 'cycle'>[],
): (F & { dejaLa: boolean })[] {
  const presentes = new Set(cible.map((f) => `${f.cycle}|${normaliser(f.titre)}`));
  return source.map((f) => ({ ...f, dejaLa: presentes.has(`${f.cycle}|${normaliser(f.titre)}`) }));
}

// Ticket 207 : le confort ------------------------------------------------------------------------------------------------

/**
 * A7 : une école répond à la recherche par son nom, son sigle, le nom de son site ou son quartier (sans accent ni casse).
 * Une recherche vide les garde toutes.
 */
export function correspondALaRecherche(
  e: { nom: string; sigle?: string | null; etiquette?: string | null; quartier?: string | null },
  recherche: string,
): boolean {
  const cherche = normaliser(recherche);
  if (!cherche) return true;
  return [e.nom, e.sigle, e.etiquette, e.quartier].some(
    (x) => !!x && normaliser(x).includes(cherche),
  );
}

/** A10 : « Licence · Informatique », la tête du résumé d'une formation ; nul quand ni l'un ni l'autre n'est dit. */
export function teteDeLaFormation(
  f: Pick<FormationDuSuperieur, 'diplome' | 'domaine'>,
  nomDuDomaine: string | null,
): string | null {
  const morceaux = [
    f.diplome ? libelleDiplome[f.diplome] : null,
    f.domaine ? (nomDuDomaine ?? null) : null,
  ];
  return morceaux.filter(Boolean).join(' · ') || null;
}
