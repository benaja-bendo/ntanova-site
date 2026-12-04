/**
 * Lot 3 SaaS : l'école propose ses équipements et services depuis « Ma page ». TypeScript pur : les règles que l'écran
 * applique avant d'appeler la base, l'aperçu et les mots de l'écran. C'est la base qui décide
 * (`supabase/migrations/20261206100000_equipements_proposes_par_l_ecole.sql`) : mandat relu, version de départ comparée
 * à la fiche, un même envoi rejoué ne fait qu'une proposition, chaque changement doit changer quelque chose.
 *
 * Ce que l'école dit devient, une fois accepté par NTanova, une déclaration de l'école datée du jour de l'envoi. « Non
 * précisé » retire ce que la fiche disait : rien ne s'affiche alors, et une absence ne se déduit jamais d'un silence.
 */
import { libelleEquipement } from './equipements-ecole';
import { listes, type Valeur } from './listes';
import { dateCourte } from './pointe-noire';
import type { MessageProposition, StatutProposition } from './vitrine-ecole';

export type CleEquipement = Valeur<'equipment_key'>;
export type EtatEquipement = Valeur<'equipment_state'>;

/** Un équipement tel que la fiche le dit, avec qui le dit (l'école, ou NTanova qui l'a vu sur place) et quand. */
export interface LigneEquipement {
  cle: CleEquipement;
  /** Le nom d'un « autre » équipement ; nul pour les équipements de la liste. */
  nom: string | null;
  etat: EtatEquipement;
  source: 'ecole' | 'terrain';
  ditLe: string;
  precision: string | null;
}

/** La rubrique « Équipements et services » d'un site (`my_campus_page`, rubrique `equipements`). */
export interface PageEquipements {
  siteId: string;
  etablissement: string;
  site: string;
  numeroPublic: string | null;
  publie: boolean;
  lignes: LigneEquipement[];
  /** La version de départ, telle que la base l'a rendue : renvoyée sans y toucher avec la proposition. */
  base: unknown;
  entreesOuvertes: boolean;
}

/** Un changement proposé. « Non précisé » retire ce que la fiche dit de cet équipement. */
export interface ChangementEquipement {
  cle: CleEquipement;
  nom: string | null;
  etat: EtatEquipement;
  precision: string | null;
}

/** Une proposition d'équipements d'un site (`my_page_proposals`, rubrique `equipements`). */
export interface PropositionEquipements {
  id: string;
  statut: StatutProposition;
  /** Ce que la personne a vu en préparant sa proposition. */
  depart: LigneEquipement[];
  changements: ChangementEquipement[];
  envoyeeLe: string;
  changeeLe: string;
  message: string | null;
  mienne: boolean;
  version: number;
  accepteeLe: string | null;
  enLigneLe: string | null;
  dialogue: MessageProposition[];
}

export interface EnvoiEquipements {
  /** Tiré par l'écran avant le premier essai et gardé tant que le contenu ne change pas. */
  id: string;
  siteId: string;
  base: unknown;
  changements: ChangementEquipement[];
}

export const NOM_MAX = 80;
export const PRECISION_MAX = 300;
export const CHANGEMENTS_MAX = 40;

/** Les équipements de la liste, dans l'ordre de l'écran (« autre » à part : il se nomme). */
export const EQUIPEMENTS_DE_LA_LISTE: readonly CleEquipement[] = [
  'electricite',
  'eau',
  'toilettes',
  'cantine',
  'transport',
  'bibliotheque',
  'informatique',
  'terrain_sport',
  'cloture',
];

/** L'identité d'un équipement : sa clé, et le nom d'un « autre ». */
export const identite = (e: Pick<LigneEquipement, 'cle' | 'nom'>): string =>
  `${e.cle}|${e.cle === 'autre' ? (e.nom ?? '') : ''}`;

export const nomDeLEquipement = (e: Pick<LigneEquipement, 'cle' | 'nom'>): string =>
  e.cle === 'autre' ? e.nom || libelleEquipement.autre : libelleEquipement[e.cle];

const texte = (v: unknown): string | null =>
  typeof v === 'string' && v.trim() !== '' ? v.trim() : null;

/** Les lignes que la base a rendues dans la version de départ (`{ facts: [...] }`) ; une ligne illisible est ignorée. */
export function lignesDeLaBase(base: unknown): LigneEquipement[] {
  const faits = (base as { facts?: unknown } | null)?.facts;
  if (!Array.isArray(faits)) return [];
  const lignes: LigneEquipement[] = [];
  for (const f of faits as Record<string, unknown>[]) {
    if (!f || typeof f !== 'object') continue;
    const cle = f.key as CleEquipement;
    const etat = f.value as EtatEquipement;
    if (!listes.equipment_key.includes(cle) || !listes.equipment_state.includes(etat)) continue;
    if (f.source !== 'ecole' && f.source !== 'terrain') continue;
    if (typeof f.observed_on !== 'string') continue;
    lignes.push({
      cle,
      nom: cle === 'autre' ? texte(f.label) : null,
      etat,
      source: f.source,
      ditLe: f.observed_on,
      precision: texte(f.note),
    });
  }
  return trier(lignes);
}

/** Les changements que la base a gardés (`{ changes: [...] }`). */
export function changementsDeLaProposition(proposed: unknown): ChangementEquipement[] {
  const brut = (proposed as { changes?: unknown } | null)?.changes;
  if (!Array.isArray(brut)) return [];
  return trier(
    (brut as Record<string, unknown>[])
      .filter(
        (c) =>
          c &&
          listes.equipment_key.includes(c.key as CleEquipement) &&
          listes.equipment_state.includes(c.value as EtatEquipement),
      )
      .map((c) => ({
        cle: c.key as CleEquipement,
        nom: c.key === 'autre' ? texte(c.label) : null,
        etat: c.value as EtatEquipement,
        precision: c.value === 'non_precise' ? null : texte(c.note),
      })),
  );
}

/** L'ordre de la base : la clé, puis le nom d'un « autre » (sans nom d'abord). */
function trier<E extends Pick<LigneEquipement, 'cle' | 'nom'>>(liste: E[]): E[] {
  const cmp = (a: string, b: string) => (a < b ? -1 : a > b ? 1 : 0);
  return [...liste].sort(
    (a, b) =>
      cmp(a.cle, b.cle) ||
      (a.nom === b.nom ? 0 : a.nom === null ? -1 : b.nom === null ? 1 : cmp(a.nom, b.nom)),
  );
}

/** Ce qu'on envoie : nettoyé (espaces, nom d'un « autre » seulement, pas de précision pour « non précisé »), trié. */
export function changementsNormalises(
  changements: readonly ChangementEquipement[],
): ChangementEquipement[] {
  return trier(
    changements.map((c) => ({
      cle: c.cle,
      nom: c.cle === 'autre' ? texte(c.nom) : null,
      etat: c.etat,
      precision: c.etat === 'non_precise' ? null : texte(c.precision),
    })),
  );
}

/**
 * Un changement qui ne change rien (même règle que la base) : « non précisé » là où rien n'est dit (ou déjà non précisé),
 * ou l'école qui redit ce qu'elle a déjà déclaré (même état, même précision). Une ligne vue sur place que l'école déclare
 * devient la sienne : c'est un changement.
 */
export function changementInutile(
  ligne: LigneEquipement | undefined,
  c: ChangementEquipement,
): boolean {
  if (c.etat === 'non_precise') return !ligne || ligne.etat === 'non_precise';
  return (
    ligne?.source === 'ecole' &&
    ligne.etat === c.etat &&
    (ligne.precision ?? null) === (texte(c.precision) ?? null)
  );
}

/** Ce qui empêche l'envoi ; `null` : il peut partir (la base contrôle aussi). */
export function erreurEquipements(
  lignes: readonly LigneEquipement[],
  changements: readonly ChangementEquipement[],
): string | null {
  if (changements.length === 0) return 'Changez au moins un équipement avant d’envoyer.';
  if (changements.length > CHANGEMENTS_MAX)
    return `Envoyez au plus ${CHANGEMENTS_MAX} changements à la fois.`;
  const vus = new Set<string>();
  for (const c of changementsNormalises(changements)) {
    if (c.cle === 'autre' && !c.nom) return 'Nommez l’autre équipement que vous ajoutez.';
    if (c.nom && c.nom.length > NOM_MAX)
      return `Le nom d’un équipement tient en ${NOM_MAX} caractères.`;
    if (c.precision && c.precision.length > PRECISION_MAX)
      return `Une précision tient en ${PRECISION_MAX} caractères.`;
    if (vus.has(identite(c))) return `« ${nomDeLEquipement(c)} » est proposé deux fois.`;
    vus.add(identite(c));
    if (changementInutile(parIdentite(lignes, c), c))
      return `Rien ne change pour « ${nomDeLEquipement(c)} » : changez son état ou sa précision.`;
  }
  return null;
}

const parIdentite = (lignes: readonly LigneEquipement[], e: Pick<LigneEquipement, 'cle' | 'nom'>) =>
  lignes.find((l) => identite(l) === identite(e));

/** La ligne de la fiche pour cet équipement, s'il y en a une. */
export const ligneDe = parIdentite;

/**
 * Le constat de mise en ligne (même règle que `prive.lignes_servies`) : la rubrique servie porte-t-elle encore les lignes
 * d'une correction acceptée le `jour` de son envoi, telles que l'acceptation les a écrites (« non précisé » : pas de
 * ligne) ? Oui : la correction est en ligne, même si un autre équipement a changé depuis (relevé, saisie de NTanova).
 * Non : une révision plus récente l'a remplacée.
 */
export function lignesEncoreServies(
  servies: readonly LigneEquipement[],
  changements: readonly ChangementEquipement[],
  jour: string,
): boolean {
  const nets = changementsNormalises(changements);
  const ecrites = apercuApres([], nets, jour);
  return (
    nets.length > 0 &&
    nets.every((c) => {
      const servie = parIdentite(servies, c);
      if (c.etat === 'non_precise') return servie === undefined;
      const ecrite = parIdentite(ecrites, c);
      return servie !== undefined && ecrite !== undefined && memesLignes([servie], [ecrite]);
    })
  );
}

/**
 * L'aperçu de la rubrique si NTanova accepte la proposition (même règle que la base, `prive.equipements_apres`) : les
 * équipements nommés deviennent une déclaration de l'école datée `jour` ; « non précisé » retire la ligne ; le reste ne
 * bouge pas.
 */
export function apercuApres(
  lignes: readonly LigneEquipement[],
  changements: readonly ChangementEquipement[],
  jour: string,
): LigneEquipement[] {
  const nets = changementsNormalises(changements);
  const touches = new Set(nets.map(identite));
  return trier([
    ...lignes.filter((l) => !touches.has(identite(l))),
    ...nets
      .filter((c) => c.etat !== 'non_precise')
      .map((c): LigneEquipement => ({
        cle: c.cle,
        nom: c.nom,
        etat: c.etat,
        source: 'ecole',
        ditLe: jour,
        precision: c.precision,
      })),
  ]);
}

/**
 * Deux listes disent la même chose : mêmes équipements, mêmes états, même provenance, même date, même précision. Champ
 * par champ, jamais par `JSON.stringify` (l'ordre des clés d'un objet n'y est pas une donnée).
 */
export function memesLignes(
  a: readonly (LigneEquipement | undefined)[],
  b: readonly (LigneEquipement | undefined)[],
): boolean {
  const empreinte = (l: LigneEquipement | undefined) =>
    l ? [identite(l), l.etat, l.source, l.ditLe, l.precision ?? ''].join('\u0000') : '';
  const x = a.map(empreinte).sort();
  const y = b.map(empreinte).sort();
  return x.length === y.length && x.every((e, i) => e === y[i]);
}

/** Deux envois au même contenu : l'identifiant tiré pour le premier est gardé (double appui, réponse perdue). */
export function memeEnvoiEquipements(
  a: Pick<EnvoiEquipements, 'siteId' | 'base' | 'changements'>,
  b: Pick<EnvoiEquipements, 'siteId' | 'base' | 'changements'>,
): boolean {
  return (
    a.siteId === b.siteId &&
    JSON.stringify(a.base) === JSON.stringify(b.base) &&
    JSON.stringify(changementsNormalises(a.changements)) ===
      JSON.stringify(changementsNormalises(b.changements))
  );
}

/** Ce que l'école dit de cet équipement, dans les mots de l'écran : l'état. */
export const libelleEtatEcole: Record<EtatEquipement, string> = {
  present: 'Il y en a',
  absent: 'Il n’y en a pas',
  non_precise: 'Non précisé',
};

/** Qui le dit et quand : les mots de la fiche publique (« Sur place »). */
export function provenance(l: Pick<LigneEquipement, 'source' | 'etat' | 'ditLe'>): string {
  if (l.source === 'terrain') return `vu sur place par NTanova le ${dateCourte(l.ditLe)}`;
  if (l.etat === 'present') return `dit par l’école le ${dateCourte(l.ditLe)}`;
  if (l.etat === 'absent') return `absent, d’après l’école (${dateCourte(l.ditLe)})`;
  return `non précisé par l’école (${dateCourte(l.ditLe)})`;
}

/** Qui le dit et quand, sans l'état (quand l'état est dit à côté) : « vu sur place par NTanova », « dit par l'école ». */
export const quiLeDit = (l: Pick<LigneEquipement, 'source' | 'ditLe'>): string =>
  `${l.source === 'terrain' ? 'vu sur place par NTanova' : 'dit par l’école'} le ${dateCourte(l.ditLe)}`;

/** Un changement dans une phrase (« Cantine : il y en a »), pour le suivi et la relecture. */
export function phraseDuChangement(c: ChangementEquipement): string {
  return `${nomDeLEquipement(c)} : ${phraseDeLaCorrection(c)}`;
}

/** Une ligne de la page qui a changé sous un brouillon : avant, maintenant (`null` : rien n'est dit), et sa correction. */
export interface EcartDeLaPage {
  cle: CleEquipement;
  nom: string | null;
  avant: LigneEquipement | null;
  maintenant: LigneEquipement | null;
  corrigee: ChangementEquipement | null;
}

/**
 * Revue de la PR 274 : ce qui a changé sur la page entre la version sur laquelle un brouillon a été posé (`avant`) et la
 * page relue (`maintenant`), ligne par ligne, dans l'ordre de la page, avec la correction que le brouillon y apporte.
 * L'écran le montre avant tout envoi : rien ne s'écrit par-dessus un changement que la personne n'a pas vu.
 */
export function ecartsDeLaPage(
  avant: readonly LigneEquipement[],
  maintenant: readonly LigneEquipement[],
  changements: readonly ChangementEquipement[],
): EcartDeLaPage[] {
  const equipements = new Map<string, Pick<LigneEquipement, 'cle' | 'nom'>>();
  for (const l of [...avant, ...maintenant])
    equipements.set(identite(l), { cle: l.cle, nom: l.nom });
  return trier([...equipements.values()])
    .map((e) => ({
      cle: e.cle,
      nom: e.nom,
      avant: parIdentite(avant, e) ?? null,
      maintenant: parIdentite(maintenant, e) ?? null,
      corrigee: changements.find((c) => identite(c) === identite(e)) ?? null,
    }))
    .filter((x) => !memesLignes([x.avant ?? undefined], [x.maintenant ?? undefined]));
}

const ceQueDit = (l: LigneEquipement): string =>
  `${libelleEtatEcole[l.etat].toLocaleLowerCase('fr')}${l.precision ? ` (« ${l.precision} »)` : ''}, ${quiLeDit(l)}`;

/** Un écart en une phrase : « Cantine : il n'y en a pas (« … »), dit par l'école le … → … ». */
export const phraseDeLEcart = (e: EcartDeLaPage): string =>
  `${nomDeLEquipement(e)} : ${e.avant ? ceQueDit(e.avant) : 'rien n’était dit'} → ${
    e.maintenant ? ceQueDit(e.maintenant) : 'plus rien n’est dit'
  }.`;

/** Ce que le brouillon dit d'une ligne, sans son nom (« il y en a — Repas chauds »). */
export function phraseDeLaCorrection(c: ChangementEquipement): string {
  const etat =
    c.etat === 'non_precise'
      ? 'non précisé (retiré de votre page)'
      : libelleEtatEcole[c.etat].toLocaleLowerCase('fr');
  return `${etat}${c.precision ? ` — ${c.precision}` : ''}`;
}
