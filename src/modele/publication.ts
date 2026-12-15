/**
 * Les règles de la publication ciblée (ticket 311, essai, fermé par défaut) : quelle adresse est une fiche, ce qu'une page
 * calculée doit montrer avant d'en remplacer une autre, ce que le registre accepte d'écrire et ce qu'une visite reçoit. Pur :
 * le Worker et son registre s'en servent, les tests les éprouvent sans réseau.
 */
import { libelleHoraire } from './libelles';
import { encoderHorairesServis, lireHorairesServis } from './page-servie';
import { libellesDesHoraires } from './presentation-fiche';
import { instantDeVersion } from './version-publique';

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
  /** Tout le reste : les fichiers construits, comme aujourd'hui. */
  | { genre: 'passe' }
  /** La fiche, son lien court ou sa page de photos ; `canonique` est l'adresse sous laquelle elle se sert. */
  | { genre: GenreFiche; numero: number; canonique: string }
  /** L'une des cinq ressources statiques liées au numéro public d'une école (ticket 316). */
  | DemandeRessource
  /** Un fichier de `/photos/` ou `/medias/`, réservés aux images des écoles (ticket 316). */
  | DemandeImage
  /** La recherche, les points ou les compteurs de la carte (ticket 316) : ils dépendent de toutes les écoles publiées. */
  | DemandeVue
  /** Le plan du site et `llms.txt` (ticket 316) : ils énumèrent les lieux et les fiches. */
  | DemandeIndex
  /** La page « Les écoles » (ticket 316). */
  | DemandeListe
  /** L'accueil ou « Toutes les villes » (ticket 316) : ils comptent les écoles et les lieux publiés. */
  | DemandePage
  /** Une adresse sous `/ecoles/` sans numéro (ticket 316) : un lieu, son ancien lien, ou celui d'une école ; la base le dira. */
  | DemandeLieu;

export const CHEMIN_LISTE = '/ecoles/';
export type DemandeListe = { genre: 'liste'; canonique: typeof CHEMIN_LISTE };
/** `chemin` : `pointe-noire/tie-tie`. */
export type DemandeLieu = { genre: 'lieu'; chemin: string; canonique: string };

/** `recherche` : `/recherche.json` ; `points` et `zones` : les deux fichiers de la carte. */
export type VueDerivee = 'recherche' | 'points' | 'zones';
export type DemandeVue = { genre: 'vue'; vue: VueDerivee; canonique: string };
const VUES: ReadonlyMap<string, VueDerivee> = new Map([
  ['/recherche.json', 'recherche'],
  ['/carte/ecoles.geojson', 'points'],
  ['/carte/zones.geojson', 'zones'],
]);

/** `plan` : `/sitemap.xml` ; `llms` : `/llms.txt`. */
export type IndexPublic = 'plan' | 'llms';
export type DemandeIndex = { genre: 'index'; index: IndexPublic; canonique: string };
const INDEX: ReadonlyMap<string, IndexPublic> = new Map([
  ['/sitemap.xml', 'plan'],
  ['/llms.txt', 'llms'],
]);

/** `accueil` : `/` ; `villes` : `/villes/`. */
export type PageDeCompteurs = 'accueil' | 'villes';
export type DemandePage = { genre: 'page'; page: PageDeCompteurs; canonique: string };
const PAGES: ReadonlyMap<string, PageDeCompteurs> = new Map([
  ['/', 'accueil'],
  ['/villes/', 'villes'],
]);

export type DemandeImage = { genre: 'image'; canonique: string };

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

// Un seul segment après `/ecoles/`, puis `photos` au plus, jamais derrière un lien court : six chiffres ailleurs sont ceux d'un lieu.
const ADRESSE =
  /^\/ecoles\/(?!\d{6}\/photos)(?:([a-z0-9-]+)-)?([1-9]\d{5})(\/photos)?(?:\/index\/index(?:\.html)?|\/index\.html|\/index\/?|\.html|\/)?$/;
const LISTE = /^\/ecoles(?:\/index\/index(?:\.html)?|\/index\.html|\/index\/?|\.html|\/)?$/;
// Tout ce que les deux règles d'avant n'ont pas pris : aucune page de lieu n'échappe ainsi au contrôle, quel que soit son nom.
// L'écriture la plus courte d'abord : `index` en fin d'adresse est celui d'un dossier.
const LIEU =
  /^\/ecoles((?:\/[a-z0-9-]+)+?)(?:\/index\/index(?:\.html)?|\/index\.html|\/index\/?|\.html|\/)?$/;
const IMAGE_D_ECOLE = /^\/(?:photos|medias)\//;
const CONTACT_FICHE =
  /^\/contact\/fiche\/([1-9]\d{5})(?:\/index\/index(?:\.html)?|\/index\.html|\/index\/?|\.html|\/)?$/;
const CONTRIBUTION_FICHE = /^\/contribuer\/fiche\/([1-9]\d{5})\.json$/;
const QR_FICHE = /^\/partage\/qr\/([1-9]\d{5})\.svg$/;
const AFFICHE_FICHE =
  /^\/partage\/affiche\/([1-9]\d{5})(?:\/index\/index(?:\.html)?|\/index\.html|\/index\/?|\.html|\/)?$/;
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
    if (photos) return { genre: 'photos', numero, canonique: `/ecoles/${slug}-${numero}/photos/` };
    return slug
      ? { genre: 'fiche', numero, canonique: `/ecoles/${slug}-${numero}/` }
      : { genre: 'lienCourt', numero, canonique: `/ecoles/${numero}/` };
  }
  if (LISTE.test(lu)) return { genre: 'liste', canonique: CHEMIN_LISTE };
  const lieu = LIEU.exec(lu)?.[1]?.slice(1);
  if (lieu) return { genre: 'lieu', chemin: lieu, canonique: `/ecoles/${lieu}/` };
  const vue = VUES.get(lu);
  if (vue) return { genre: 'vue', vue, canonique: lu };
  const index = INDEX.get(lu);
  if (index) return { genre: 'index', index, canonique: lu };
  const page = PAGES.get(lu);
  if (page) return { genre: 'page', page, canonique: lu };
  if (IMAGE_D_ECOLE.test(lu)) return { genre: 'image', canonique: lu };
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
  if (lireHorairesServis(html) !== encoderHorairesServis(attendu.horaires))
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
 * Une ressource statique numérotée construite peut-elle encore être servie (ticket 316) ? Seulement si la version lue à la
 * construction et celle de la base sont valides et désignent le même instant, à la microseconde. Absente, invalide ou
 * différente, rien ne prouve que le fichier est à jour : aucun repli sur le moment de la construction, qui ne dit pas quelle
 * ligne a été lue. Limite : `updated_at` avance à toute modification de l'école, horaires compris ; ses ressources restent alors
 * indisponibles jusqu'à la construction suivante, même si leur contenu n'a pas changé. Seules contact, contribution et QR, qui ne
 * disent que l'identité de l'école, s'en dégagent, par une seconde preuve (`ressourceDIdentiteFraiche`) ; l'image de partage et
 * l'affiche, non.
 */
export function ressourceFraiche(o: {
  majConstruite: string | null | undefined;
  majBase: string | null | undefined;
}): boolean {
  const construite = instantDeVersion(o.majConstruite);
  return construite !== null && construite === instantDeVersion(o.majBase);
}

/**
 * Les trois ressources qui ne disent que l'identité de l'école (`modele/identite-ressources.ts`). Les deux autres, l'image de
 * partage et l'affiche, dépendent de bien plus (preuve de la fiche, niveaux, frais, plan, logo) : seule la date les juge.
 */
export const RESSOURCES_D_IDENTITE: ReadonlySet<GenreRessource> = new Set<GenreRessource>([
  'contact',
  'contribution',
  'qr',
]);

/**
 * `ressourceFraiche`, plus une seconde preuve pour les ressources d'identité (ticket 316) : quand les deux dates sont valides et
 * ne désignent pas le même instant, la ressource reste vraie si l'identité qu'elle écrit n'a pas bougé depuis la construction. Un
 * changement d'horaires, de numéro public de contact, d'équipements ou de logo avance `updated_at` sans toucher à cette identité.
 * Rien n'est assoupli ailleurs : une date absente ou invalide, d'un côté ou de l'autre, n'est toujours pas une preuve, et sans
 * empreinte construite (ancien manifeste) ou lue, seule la date juge.
 */
export function ressourceDIdentiteFraiche(o: {
  majConstruite: string | null | undefined;
  majBase: string | null | undefined;
  /** L'empreinte de l'identité écrite par la construction (`identites` du manifeste). */
  identiteConstruite: string | null | undefined;
  /** L'empreinte de l'identité que la base publie aujourd'hui. */
  identiteBase: string | null | undefined;
}): boolean {
  if (ressourceFraiche(o)) return true;
  if (instantDeVersion(o.majConstruite) === null || instantDeVersion(o.majBase) === null)
    return false;
  return !!o.identiteConstruite && o.identiteConstruite === o.identiteBase;
}

/**
 * La page préremplie de l'école (`/contact/fiche/<numéro>/`) est-elle construite et encore vraie, au moment où la page de la fiche
 * est calculée ? Seulement alors les liens « Compléter » ou « Mettre à jour » et « prospectus » y mènent (ticket 316) : sinon ils mènent à
 * Contact tout court, qui répond toujours. Même preuve que celle du Worker à la visite. Un recensement absent (manifeste d'avant le
 * ticket 316) ne prouve pas que la page existe.
 */
export function contactPrerempliServi(o: {
  numero: string;
  ressources: ReadonlySet<string> | undefined;
  majConstruite: string | null | undefined;
  majBase: string | null | undefined;
  identiteConstruite: string | null | undefined;
  identiteBase: string | null | undefined;
}): boolean {
  return (
    (o.ressources?.has(`/contact/fiche/${o.numero}/`) ?? false) && ressourceDIdentiteFraiche(o)
  );
}

/**
 * Ce que le registre sait d'une image par les écoles qui la montrent (un logo en a plusieurs) : fermée si toutes sont retirées ;
 * périmée si toutes celles qui restent ont été rétablies depuis la construction, ou si l'on n'en connaît aucune.
 */
export function decisionDImage(
  ecoles: readonly { retiree: boolean; retablieDepuis: boolean }[],
): 'retiree' | 'perimee' | 'construite' {
  if (ecoles.length > 0 && ecoles.every((e) => e.retiree)) return 'retiree';
  return ecoles.some((e) => !e.retiree && !e.retablieDepuis) ? 'construite' : 'perimee';
}

/**
 * La copie du navigateur est-elle encore la bonne (`If-None-Match`) ? La comparaison faible de HTTP : Cloudflare écrit `W/"…"`
 * sur une réponse qu'il compresse. `*` ne dit pas quelle copie : on renvoie tout.
 */
export const copieAJour = (recu: string | null, etag: string): boolean =>
  (recu ?? '').split(',').some((e) => e.trim().replace(/^W\//, '') === etag);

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
