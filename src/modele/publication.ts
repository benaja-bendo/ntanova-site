/**
 * Les règles de la publication ciblée (ticket 311, essai, fermé par défaut) : quelle adresse est une fiche, ce qu'une page
 * calculée doit montrer avant d'en remplacer une autre, ce que le registre accepte d'écrire et ce qu'une visite reçoit. Pur :
 * le Worker et son registre s'en servent, les tests les éprouvent sans réseau.
 */
import { libelleHoraire } from './libelles';
import { encoderHorairesServis } from './page-servie';
import { libellesDesHoraires } from './presentation-fiche';

// Les adresses ----------------------------------------------------------------------------------------------------------

export type GenreFiche = 'fiche' | 'lienCourt' | 'photos';
export type GenreRessource = 'contact' | 'contribution' | 'qr' | 'affiche' | 'imagePartage';
export type GenreDeDemande = GenreFiche | GenreRessource;

export type DemandeRessource = {
  genre: GenreRessource;
  numero: number;
  canonique: string;
};

export type Demande =
  /** La liste, les lieux et tout le reste : les fichiers construits, comme aujourd'hui. */
  | { genre: 'passe' }
  /** La fiche, son lien court ou sa page de photos ; `canonique` est l'adresse sous laquelle elle se sert. */
  | { genre: GenreFiche; numero: number; canonique: string }
  /** L'une des cinq ressources statiques liées au numéro public d'une école (ticket 316). */
  | DemandeRessource;

const RESSOURCES = new Set<GenreDeDemande>([
  'contact',
  'contribution',
  'qr',
  'affiche',
  'imagePartage',
]);

export function estRessourceDeFiche(genre: GenreDeDemande): genre is GenreRessource {
  return RESSOURCES.has(genre);
}

const ADRESSE = /^\/ecoles\/(?:([a-z0-9-]+)-)?([1-9]\d{5})(\/photos)?(\/index\.html|\/)?$/;
const CONTACT_FICHE = /^\/contact\/fiche\/([1-9]\d{5})(?:\/index\.html|\/index\/?|\.html|\/)?$/;
const CONTRIBUTION_FICHE = /^\/contribuer\/fiche\/([1-9]\d{5})\.json$/;
const QR_FICHE = /^\/partage\/qr\/([1-9]\d{5})\.svg$/;
const AFFICHE_FICHE = /^\/partage\/affiche\/([1-9]\d{5})(?:\/index\.html|\/index\/?|\.html|\/)?$/;
const IMAGE_PARTAGE_FICHE = /^\/partage\/ecoles\/([a-z0-9-]+)-([1-9]\d{5})\.png$/;

/**
 * L'adresse telle que les fichiers la comprennent : `%37` vaut `7`, `//` vaut `/`. Sans cela, une adresse écrite autrement
 * échapperait au retrait et tomberait sur le fichier de la dernière construction.
 */
export function cheminNormalise(chemin: string): string {
  let lu = chemin;
  try {
    lu = decodeURIComponent(chemin);
  } catch {
    // Un encodage invalide reste tel quel : les fichiers ne le liront pas non plus.
  }
  return lu.replaceAll(/\/{2,}/g, '/');
}

export function demandeDe(chemin: string): Demande {
  const lu = cheminNormalise(chemin);
  const m = ADRESSE.exec(lu);
  if (m) {
    const [, slug, n, photos] = m;
    const numero = Number(n);
    if (photos)
      return slug
        ? { genre: 'photos', numero, canonique: `/ecoles/${slug}-${numero}/photos/` }
        : { genre: 'passe' };
    return slug
      ? { genre: 'fiche', numero, canonique: `/ecoles/${slug}-${numero}/` }
      : { genre: 'lienCourt', numero, canonique: `/ecoles/${numero}/` };
  }
  const contact = CONTACT_FICHE.exec(lu);
  if (contact) {
    const numero = Number(contact[1]);
    return { genre: 'contact', numero, canonique: `/contact/fiche/${numero}/` };
  }
  const contribution = CONTRIBUTION_FICHE.exec(lu);
  if (contribution) {
    const numero = Number(contribution[1]);
    return { genre: 'contribution', numero, canonique: `/contribuer/fiche/${numero}.json` };
  }
  const qr = QR_FICHE.exec(lu);
  if (qr) {
    const numero = Number(qr[1]);
    return { genre: 'qr', numero, canonique: `/partage/qr/${numero}.svg` };
  }
  const affiche = AFFICHE_FICHE.exec(lu);
  if (affiche) {
    const numero = Number(affiche[1]);
    return { genre: 'affiche', numero, canonique: `/partage/affiche/${numero}/` };
  }
  const imagePartage = IMAGE_PARTAGE_FICHE.exec(lu);
  if (imagePartage) {
    const [, slug, n] = imagePartage;
    const numero = Number(n);
    return { genre: 'imagePartage', numero, canonique: `/partage/ecoles/${slug}-${numero}.png` };
  }
  return { genre: 'passe' };
}

// Ce qu'une page calculée doit montrer ------------------------------------------------------------------------------------

/** Les horaires publiés d'une fiche, lus dans la base. */
export interface HorairesPublies {
  slug: string;
  horaires: readonly string[];
  revision: string | null;
}

const LIBELLES_D_HORAIRE = new Set(
  Object.values(libelleHoraire).flatMap((l) => [l, `${l} seulement`]),
);

/**
 * Le premier écart entre la page calculée et la base : révision complète, horaires servis et horaires visibles. `null` si
 * la page montre exactement ce qui est publié, et rien d'autre.
 */
export function ecartAvecLaBase(html: string, attendu: HorairesPublies): string | null {
  const revisions = new Set(
    [...html.matchAll(/ data-revision-horaires="([^"]*)"/g)].map((m) => m[1]),
  );
  const revisionJuste = attendu.revision
    ? revisions.size === 1 && revisions.has(attendu.revision)
    : revisions.size === 0;
  if (!revisionJuste) return 'révision';
  if (/data-horaires-servis="([^"]*)"/.exec(html)?.[1] !== encoderHorairesServis(attendu.horaires))
    return 'horaires servis';
  const montres = [...html.matchAll(/<li class="etiquette-type"[^>]*>\s*([^<]*?)\s*<\/li>/g)]
    .map((m) => m[1]!)
    .filter((t) => LIBELLES_D_HORAIRE.has(t));
  const voulus = libellesDesHoraires(attendu.horaires);
  return montres.length === voulus.length && voulus.every((v, i) => montres[i] === v)
    ? null
    : 'horaires visibles';
}

// Ce que le registre accepte d'écrire -------------------------------------------------------------------------------------

export interface Retrait {
  /** Le numéro d'ordre du dernier retrait de cette fiche. */
  seq: number;
  /** Faux après un rétablissement explicite ; l'ordre du retrait reste opposable aux lectures plus anciennes. */
  actif: boolean;
}

export type Refus = 'retiree' | 'lue-avant-un-retrait' | 'depassee' | 'montre-une-retiree';

export function refusDEcriture(o: {
  retrait: Retrait | null;
  /** Le numéro d'ordre pris avant de lire la base pour cette page. */
  lecture: number;
  /** Celui de la page déjà écrite pour cette fiche, même vidée depuis. */
  lectureEcrite: number | null;
  /** Les fiches que la page montre. */
  montre: readonly number[];
  retirees: ReadonlySet<number>;
}): Refus | null {
  if (o.retrait?.actif) return 'retiree';
  if (o.retrait && o.lecture < o.retrait.seq) return 'lue-avant-un-retrait';
  if (o.lectureEcrite !== null && o.lecture <= o.lectureEcrite) return 'depassee';
  return o.montre.some((n) => o.retirees.has(n)) ? 'montre-une-retiree' : null;
}

// Ce qu'une visite reçoit -------------------------------------------------------------------------------------------------

export type Decision = 'retiree' | 'perimee' | 'deplacee' | 'calculee' | 'construite';

export interface PageGardee {
  chemin: string;
  /** Le moment où sa lecture de la base a commencé. */
  lueLe: string;
  /** Faux : vidée (elle montrait une fiche retirée), en attente d'un nouveau calcul. */
  avecHtml: boolean;
  montre: readonly number[];
}

export function decisionDeService(o: {
  retiree: boolean;
  chemin: string;
  gardee: PageGardee | null;
  construiteLe: string;
  montreDansLaConstruction: readonly number[];
  retirees: ReadonlySet<number>;
}): Decision {
  if (o.retiree) return 'retiree';
  // Une page calculée plus récente que la construction : jamais de retour au fichier d'avant, même si elle est vidée.
  if (o.gardee && o.gardee.lueLe > o.construiteLe) {
    if (!o.gardee.avecHtml) return 'perimee';
    if (o.gardee.chemin !== o.chemin) return 'deplacee';
    return o.gardee.montre.some((n) => o.retirees.has(n)) ? 'perimee' : 'calculee';
  }
  return o.montreDansLaConstruction.some((n) => o.retirees.has(n)) ? 'perimee' : 'construite';
}

/**
 * Les fiches dont la base doit confirmer la publication avant de servir une page (réglage `base`). Une page de renvoi ne
 * se confirme que par sa cible : l'ancien numéro d'une fiche fusionnée, que son adresse de partage répète, n'est plus
 * publié.
 */
export function aConfirmer(numero: number, renvoi: boolean, montre: readonly number[]): number[] {
  const autres = montre.filter((n) => n !== numero);
  if (renvoi) return autres.length > 0 ? autres : [numero];
  return [numero, ...autres];
}

/** Deux dates ISO représentent le même instant, microsecondes PostgreSQL comprises. */
function memeInstant(a: string, b: string): boolean {
  if (a === b) return true;
  const ta = Date.parse(a);
  const tb = Date.parse(b);
  if (!Number.isFinite(ta) || !Number.isFinite(tb) || ta !== tb) return false;
  const micro = (s: string) => (/\.(\d+)/.exec(s)?.[1] ?? '').padEnd(6, '0').slice(0, 6);
  return micro(a) === micro(b);
}

/**
 * Une ressource statique numérotée construite peut-elle encore être servie (ticket 316) ? Si la construction porte la date
 * `updated_at` lue dans la base pour cette école, les deux dates viennent de la même horloge et doivent coïncider : après un
 * retrait puis un rétablissement rapide avec modification, la date a avancé et la ressource construite avant est refusée tant
 * qu'une construction à jour n'a pas remplacé le fichier. Sans cette date au manifeste (repli), une décision `perimee` du
 * registre ou une modification postérieure à `construitLe` suffit à refuser.
 */
export function ressourceFraiche(o: {
  decisionRegistre: Decision;
  construitLe: string;
  majConstruite: string | null;
  majBase: string;
}): boolean {
  if (o.majConstruite !== null) return memeInstant(o.majBase, o.majConstruite);
  if (o.decisionRegistre === 'perimee') return false;
  const tBase = Date.parse(o.majBase);
  const tConstruit = Date.parse(o.construitLe);
  return Number.isFinite(tBase) && Number.isFinite(tConstruit) && tBase <= tConstruit;
}

// Les intentions ----------------------------------------------------------------------------------------------------------

/** Ce que la base demande de refaire : l'identité et l'ordre viennent d'elle, écrits avec la décision. */
export interface Intention {
  revision: string | null;
  id: string;
  numero: number;
  /** L'ordre de cette fiche à la source : un rang déjà traité ou dépassé ne fait plus rien. */
  rang: number;
  genre: 'publication' | 'retrait' | 'retablissement';
}

export type IssueDIntention = 'faite' | 'abandonnee';

/** Le code d'un échec, dans la liste fermée de la base : jamais le texte d'une erreur. */
export function codeDEchec(erreur: string): string {
  if (/base/i.test(erreur)) return 'base';
  if (/trop long|interrompue/.test(erreur)) return 'delai';
  if (/écriture/.test(erreur)) return 'ecriture';
  if (/retirée/.test(erreur)) return 'retiree_montree';
  return 'calcul';
}

/** Le relevé se répète ; en panne il s'espace, sans dépasser quatre intervalles pour rattraper vite au retour. */
export function delaiDuReleve(echecs: number, intervalleMs: number): number {
  return intervalleMs * Math.min(4, 2 ** echecs);
}

// Les reprises ------------------------------------------------------------------------------------------------------------

/** Les délais avant chaque nouvel essai, en secondes : environ treize minutes de panne couvertes, puis échec. */
export const DELAIS_DE_REPRISE_S = [2, 10, 30, 120, 600];

/** Le délai avant l'essai suivant, en millisecondes, ou `null` : le budget est épuisé. */
export function delaiAvantReprise(essaisFaits: number, delaisS: readonly number[]): number | null {
  const s = delaisS[essaisFaits - 1];
  return s === undefined ? null : s * 1000;
}
