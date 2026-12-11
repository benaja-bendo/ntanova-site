/**
 * Ce que la fiche publique d'une école écrit (canevas « Écoles et fiches NTanova », validé le 08/11/2026, ticket 148). Pur : ni
 * DOM, ni Astro.
 */
import type { NomIcone } from './carte/icones';
import {
  libelleDiplome,
  libelleHoraire,
  libelleProvenance,
  libelleRythme,
  type Provenance,
} from './libelles';
import { listes, type Valeur } from './listes';
import { GENRE_DE_LA_MENTION, ICONE_DE_LA_MENTION, mentionsDe } from './mentions';
import { dateCourte, dateLongue } from './pointe-noire';
import type { EcolePubliee, FormationPublique } from './ports';

type Niveau = Valeur<'niveau'>;

/**
 * D'où vient la position, en une phrase sous « Où la trouver » (piste B, décision du fondateur du 11/12/2026 : chaque information
 * dit d'où elle vient et de quand elle date ; elle abroge « le site public n'en montre rien » du 20/11). Rien quand la source n'a
 * jamais été dite : les fiches d'avant ne portent pas de « source non précisée ». La date est celle du relevé pour un relais, celle
 * où l'administration a situé l'école sinon.
 */
export function lignePosition(
  e: Pick<EcolePubliee, 'sourcePosition' | 'situeeLe' | 'releveeLe' | 'latitude' | 'longitude'>,
): string | null {
  if (!e.sourcePosition || e.latitude === null || e.longitude === null) return null;
  const debut = {
    relais: 'Position relevée sur place',
    ecole: 'Position donnée par l’école',
    carte_en_ligne: 'Position prise sur une carte en ligne',
  }[e.sourcePosition];
  const jour = e.sourcePosition === 'relais' ? (e.releveeLe ?? e.situeeLe) : e.situeeLe;
  return `${debut}${jour ? ` le ${dateLongue(jour)}` : ''}.`;
}

/** Le champ historique mêle programme et langues : seuls les noms de langue seuls sont identifiés. */
export function libelleProgramme(programme: string | null): string {
  return /^(français|anglais|lingala|kituba|munukutuba|portugais)$/i.test(programme?.trim() ?? '')
    ? 'Langue d’enseignement'
    : 'Programme et langues';
}

/**
 * Les horaires d'un site, dans l'ordre de la journée (la base les rend dans l'ordre alphabétique). Un seul moment, le matin ou
 * l'après-midi, se dit « seulement » : la question d'une famille de maternelle est « mi-temps ou plein temps ? » (29/11).
 */
export function libellesDesHoraires(horaires: readonly string[] | null | undefined): string[] {
  const dansLOrdre = listes.study_shift.filter((h) => (horaires ?? []).includes(h));
  const [seul] = dansLOrdre;
  if (dansLOrdre.length === 1 && (seul === 'matin' || seul === 'apres_midi'))
    return [`${libelleHoraire[seul]} seulement`];
  return dansLOrdre.map((h) => libelleHoraire[h]);
}

// Les preuves ----------------------------------------------------------------------------------------------------------

export interface PreuveDeFiche {
  /** `direction` : la pastille pleine ; `terrain` et `ecole` : le contour ; `vide` : les pointillés. */
  genre: 'direction' | 'terrain' | 'ecole' | 'vide';
  icone: NomIcone | null;
  texte: string;
}

/**
 * Les preuves d'une fiche, chacune sur sa pastille et jamais fusionnées (décision du 03/11/2026). « Pas encore confirmée »
 * s'ajoute à une école vue ou déclarée ; jamais à « Ajoutée par NTanova », pour ne pas empiler deux mentions négatives
 * (arbitrage du 08/11/2026).
 */
export function preuvesDeLaFiche(
  e: Pick<
    EcolePubliee,
    'etat' | 'verifieeLe' | 'origine' | 'declareeLe' | 'releveeLe' | 'situeeLe'
  >,
): PreuveDeFiche[] {
  // Refonte publique, lot 4 (24/11/2026) : les mentions viennent de `mentionsDe`, la grammaire commune du site ; la fiche garde
  // son ordre et ses pastilles (l'accord d'abord, puis la déclaration, puis le passage).
  const mentions = mentionsDe(e);
  const porte = (m: Provenance) => mentions.find((x) => x.mention === m);
  const date = (jour: string | null) => (jour ? ` · ${dateCourte(`${jour}T12:00:00Z`)}` : '');
  const preuves: PreuveDeFiche[] = [];
  for (const m of ['verifiee', 'declaree', 'relevee'] as const) {
    const mention = porte(m);
    if (mention)
      preuves.push({
        genre: GENRE_DE_LA_MENTION[m] as PreuveDeFiche['genre'],
        icone: ICONE_DE_LA_MENTION[m],
        texte: `${mention.libelle}${date(mention.jour)}`,
      });
  }
  if (porte('ajoutee'))
    preuves.push({
      genre: 'vide',
      icone: null,
      // 17/11 : la mention de l'épingle en tirets ; elle part dès qu'un relais passe.
      texte: `${libelleProvenance.ajoutee} · pas encore vue sur place`,
    });
  else if (!porte('verifiee'))
    preuves.push({
      genre: 'vide',
      icone: 'bouclierVide',
      texte: 'Pas encore confirmée par la direction',
    });
  return preuves;
}

// Les mots qui dépendent du nom -----------------------------------------------------------------------------------------

/** Le premier mot d'un nom d'établissement, quand il est masculin (« Institut Horizon », « Centre de formation »…). */
const NOM_MASCULIN =
  /^[^\p{L}]*(institut|centre|complexe|groupe|lyc[ée]e|coll[èe]ge|cours|[ée]tablissement|jardin|p[ôo]le|s[ée]minaire|cfa|cetp|ctp)(?=[^\p{L}]|$)/iu;

/** « Où la trouver » pour une école, « Où le trouver » pour un institut. */
export const titreOuTrouver = (nom: string): string =>
  NOM_MASCULIN.test(nom) ? 'Où le trouver' : 'Où la trouver';

/** « école » pour une école, « établissement » pour un institut, un centre, un complexe… */
export const motDeLEtablissement = (nom: string): 'école' | 'établissement' =>
  NOM_MASCULIN.test(nom) ? 'établissement' : 'école';

/** « Vous dirigez cette école ? » pour une école, « cet établissement » pour le reste. */
export const invitationDirection = (nom: string): string =>
  `Vous dirigez ${motDeLEtablissement(nom) === 'établissement' ? 'cet établissement' : 'cette école'}\u00a0?`;

// Les formations --------------------------------------------------------------------------------------------------------

const CYCLES_A_FILIERES: readonly Niveau[] = ['technique', 'superieur', 'autre_formation'];

/** Ce que sont les formations d'une école : des filières, des séries (un lycée seul), ou des formations. */
function natureDesFormations(cycles: readonly Niveau[]): 'filières' | 'séries' | 'formations' {
  if (cycles.some((c) => CYCLES_A_FILIERES.includes(c))) return 'filières';
  return cycles.length > 0 && cycles.every((c) => c === 'lycee') ? 'séries' : 'formations';
}

/** « Filières et frais », « Séries », « Formations et frais » : le titre du bloc. */
export function titreDesFormations(cycles: readonly Niveau[], avecFrais: boolean): string {
  const nature = natureDesFormations(cycles);
  const titre = nature.charAt(0).toLocaleUpperCase('fr') + nature.slice(1);
  return avecFrais ? `${titre} et frais` : titre;
}

/** « Filière », « Série », « Formation » : l'en-tête de la colonne. */
export function nomDUneFormation(cycles: readonly Niveau[]): string {
  const nature = natureDesFormations(cycles).slice(0, -1);
  return nature.charAt(0).toLocaleUpperCase('fr') + nature.slice(1);
}

/** « 4 filières », « 1 série ». */
export function compteDesFormations(nombre: number, cycles: readonly Niveau[]): string {
  const nature = natureDesFormations(cycles);
  return `${nombre} ${nombre > 1 ? nature : nature.slice(0, -1)}`;
}

/** « Cours du jour et du soir » : les rythmes d'une école, ou rien quand aucun n'est noté. */
export function rythmesEnMots(
  formations: readonly Pick<FormationPublique, 'rythmes'>[],
): string | null {
  const presents = listes.study_rhythm.filter((r) => formations.some((f) => f.rythmes.includes(r)));
  const [premier] = presents;
  if (!premier) return null;
  if (presents.length === 1) return libelleRythme[premier];
  const mots = presents.map((r) => libelleRythme[r].replace(/^Cours /, ''));
  return `Cours ${mots.slice(0, -1).join(', ')} et ${mots[mots.length - 1]}`;
}

/** « BTS, Licence » : les diplômes préparés, sans répétition, ou rien. */
export function diplomesEnMots(
  formations: readonly Pick<FormationPublique, 'diplome'>[],
): string | null {
  const presents = listes.diploma_kind.filter((d) => formations.some((f) => f.diplome === d));
  return presents.length > 0 ? presents.map((d) => libelleDiplome[d]).join(', ') : null;
}

/** En dessous, chercher dans la liste à l'œil va plus vite que filtrer. */
export const FORMATIONS_POUR_FILTRER = 4;
/** Autant de filtres que `FormationsEcole.astro` a de règles. */
export const FILTRES_MAX = 5;

export interface FiltreDeFormations {
  libelle: string;
  /** Les rangs, dans la liste reçue, des formations qu'il garde. */
  membres: ReadonlySet<number>;
}

/**
 * Les pastilles « BTS », « Licence », « Cours du soir » d'une liste de filières. Un filtre qui garderait tout ne sert à rien,
 * deux filtres qui gardent les mêmes lignes non plus.
 */
export function filtresDesFormations(
  formations: readonly Pick<FormationPublique, 'diplome' | 'rythmes'>[],
): FiltreDeFormations[] {
  if (formations.length < FORMATIONS_POUR_FILTRER) return [];
  const rangs = (garde: (f: (typeof formations)[number]) => boolean) =>
    new Set(formations.flatMap((f, i) => (garde(f) ? [i] : [])));
  const candidats: FiltreDeFormations[] = [
    ...listes.diploma_kind.map((d) => ({
      libelle: libelleDiplome[d],
      membres: rangs((f) => f.diplome === d),
    })),
    ...listes.study_rhythm.map((r) => ({
      libelle: libelleRythme[r],
      membres: rangs((f) => f.rythmes.includes(r)),
    })),
  ].filter((c) => c.membres.size > 0 && c.membres.size < formations.length);
  const empreintes = new Set<string>();
  return candidats
    .filter((c) => {
      const empreinte = [...c.membres].join(',');
      if (empreintes.has(empreinte)) return false;
      empreintes.add(empreinte);
      return true;
    })
    .slice(0, FILTRES_MAX);
}

/** Le message prêt du bouton WhatsApp d'une filière (arbitrage du 08/11/2026). */
export const messageFiliere = (titre: string): string =>
  `Bonjour, je vous contacte depuis NTanova au sujet de la filière ${titre} : `;

/** Le message prêt du bouton WhatsApp de la fiche. */
export const messageEcole = (nom: string): string =>
  `Bonjour, je vous contacte depuis NTanova au sujet de ${nom} : `;

/** v2 (13/11) : la période d'un montant, en court (« / mois ») ; une période « autre » dit sa précision. */
export function periodeCourte(f: {
  periode: 'mois' | 'trimestre' | 'annee' | 'autre';
  precisionPeriode: string | null;
}): string {
  if (f.periode === 'mois') return '/ mois';
  if (f.periode === 'trimestre') return '/ trimestre';
  if (f.periode === 'annee') return '/ an';
  return f.precisionPeriode ? `· ${f.precisionPeriode}` : '';
}

/**
 * Un texte tapé par l'école (note de frais, pièces, où déposer) : un montant écrit « 50 000 » ne se coupe plus en fin de
 * ligne (espace fine insécable entre les milliers, comme `Intl.NumberFormat`), ni « 20 000 FCFA » ou « 10 % » avant leur
 * unité. Une année suivie d'une autre (« 2026 2027 ») ne bouge pas : un groupe de milliers a exactement trois chiffres.
 */
export const nombresInsecables = (texte: string): string =>
  texte.replace(/(\d) (?=\d{3}(?!\d))/g, '$1\u202f').replace(/(\d) (FCFA|%)/g, '$1\u00a0$2');
