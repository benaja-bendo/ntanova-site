/**
 * Les lectures de la publication ciblée (ticket 311, essai) : les données d'une seule fiche, bornées à elle et à ce
 * qu'elle montre ; ses horaires publiés, pour vérifier la page calculée ; et les fiches que la base publie encore, pour le
 * droit de servir. Clé publique, vues publiques, jamais un brouillon.
 */
import type { EcoleOrientee } from '../../modele/accueil';
import type { AdresseRevendiquee } from '../../modele/adresses-ecoles';
import type { EcoleSituee } from '../../modele/carte-accueil';
import { ecolesProches, RAYON_ECOLES_PROCHES_M } from '../../modele/fiche-mince';
import {
  construireArbre,
  ecolesSous,
  sansRepetition,
  type PageDivision,
} from '../../modele/geo-divisions';
import { identiteDeLigne, type LigneDIdentite } from '../../modele/identite-ressources';
import { isolerLesLieuxAmbigus } from '../../modele/lieux-distincts';
import { cleDImage, type DossierDImages, type GalerieMontree } from '../../modele/image-servie';
import { listes, niveauxConnus } from '../../modele/listes';
import type { EcoleListee } from '../../modele/plan-du-site';
import type { DivisionPublique, DomainePublic, EcolePubliee } from '../../modele/ports';
import type { HorairesPublies, VueDerivee } from '../../modele/publication';
import {
  rattacheALaNouvelle,
  rattacheALEtablissement,
  rattacheAuSite,
} from '../../modele/rattachement-images';
import type { DonneesDeVue } from '../../modele/vues-derivees';
import { creerCatalogue } from './catalogue';
import {
  verifierSourceStockage,
  versionDeLigne,
  versionMedia,
  versionNouvelleDeLigne,
  versionPhotoDeLigne,
  versionPhotoPublique,
  type CheminsImage,
  type LigneMedia,
  type LigneNouvelle,
  type LignePhoto,
  type SourceImage,
} from './versions-images';

export { verifierSourceStockage, type CheminsImage, type SourceImage };

/** Versions, chemins et éventuelle preuve de lot des images lues dans la base, par clé `dossier/id|rattachement`. */
export type VersionsImages = Map<
  string,
  { version: string; chemins: CheminsImage; source?: Readonly<SourceImage> }
>;

export interface Base {
  url: string;
  cle: string;
}

const TAILLE_PAGE = 1000;
const PAR_PAQUET = 100;
const DUREE_DES_DIVISIONS_MS = 10 * 60_000;

/** Les lignes d'une vue publique, page après page ; toute réponse autre que 200 est une erreur. */
async function lire<T>({ url, cle }: Base, chemin: string, signal?: AbortSignal): Promise<T[]> {
  const tout: T[] = [];
  for (let decalage = 0; ; decalage += TAILLE_PAGE) {
    const r = await fetch(`${url}/rest/v1/${chemin}&limit=${TAILLE_PAGE}&offset=${decalage}`, {
      headers: { apikey: cle, Authorization: `Bearer ${cle}` },
      cache: 'no-store',
      ...(signal ? { signal } : {}),
    });
    if (!r.ok) throw new Error(`Lecture de la base refusée (${r.status}).`);
    const lignes = (await r.json()) as T[];
    tout.push(...lignes);
    if (lignes.length < TAILLE_PAGE) return tout;
  }
}

/** L'adresse actuelle d'une fiche publiée, ou rien. */
export async function lireSlug(
  base: Base,
  numero: number,
  signal?: AbortSignal,
): Promise<string | null> {
  const [l] = await lire<{ slug: string }>(
    base,
    `public_campuses?select=slug&public_number=eq.${numero}&order=id`,
    signal,
  );
  return l?.slug ?? null;
}

/** Les horaires publiés d'une fiche, lus après son calcul pour le vérifier ; `null` si elle n'est plus publiée. */
export async function lireHorairesPublies(
  base: Base,
  numero: number,
  signal?: AbortSignal,
): Promise<HorairesPublies | null> {
  const [l] = await lire<{ slug: string; shifts: string[] | null; shifts_revision: string | null }>(
    base,
    `public_campuses?select=slug,shifts,shifts_revision&public_number=eq.${numero}&order=id`,
    signal,
  );
  return l ? { slug: l.slug, horaires: l.shifts ?? [], revision: l.shifts_revision ?? null } : null;
}

/**
 * Parmi ces numéros, ceux que la base publie et le nom de leur adresse d'aujourd'hui, en une lecture : ce qui confirme le droit de
 * servir (réglage `base`) et dit où mène une adresse d'avant (ticket 316).
 */
export async function lireAdressesPubliees(
  base: Base,
  numeros: readonly number[],
  signal?: AbortSignal,
): Promise<Map<number, string>> {
  if (numeros.length === 0) return new Map();
  const lignes = await lire<{ public_number: number; slug: string }>(
    base,
    `public_campuses?select=public_number,slug&public_number=in.(${numeros.join(',')})&order=public_number`,
    signal,
  );
  return new Map(
    lignes.filter((l) => numeros.includes(l.public_number)).map((l) => [l.public_number, l.slug]),
  );
}

/** Le chemin ltree d'une division (`congo.pointe_noire.pointe_noire.tie_tie`) en adresse, sans répétition. */
const adresseDuChemin = (chemin: string) =>
  sansRepetition(chemin.split('.').map((l) => l.replaceAll('_', '-')));

interface LigneFusion {
  from_number: number;
  from_slug: string;
  from_division_path: string;
  to_number: number;
  to_slug: string;
}

/**
 * La fusion d'un numéro qui n'est plus publié (ticket 316) : l'école gardée, encore publiée, son nom d'aujourd'hui et le dernier
 * nom du doublon. Une marche, comme la vue ; deux cibles différentes ne mènent nulle part.
 */
export async function lireFusion(
  base: Base,
  numero: number,
  signal?: AbortSignal,
): Promise<{ deSlug: string; vers: number; versSlug: string } | null> {
  const lignes = (
    await lire<LigneFusion>(
      base,
      `public_campus_redirects?select=from_number,from_slug,to_number,to_slug&from_number=eq.${numero}&order=to_number`,
      signal,
    )
  ).filter((l) => l.from_number === numero);
  const [l] = lignes;
  if (!l || lignes.some((x) => x.to_number !== l.to_number)) return null;
  return { deSlug: l.from_slug, vers: l.to_number, versSlug: l.to_slug };
}

/** Ce nom a-t-il été celui de l'adresse de cette fiche publiée (ticket 316) ? */
export async function aEuCeNom(
  base: Base,
  numero: number,
  slug: string,
  signal?: AbortSignal,
): Promise<boolean> {
  const lignes = await lire<{ public_number: number; former_slug: string }>(
    base,
    `public_campus_former_addresses?select=public_number,former_slug&public_number=eq.${numero}&former_slug=eq.${slug}&order=public_number`,
    signal,
  );
  return lignes.some((l) => l.public_number === numero && l.former_slug === slug);
}

/**
 * Décision SQL pour une ancienne adresse d'école (géographique ou numérotée, ticket 316 V2) : une seule lecture
 * indexée par `lookup_slug` sur `public_campus_address_resolutions`, sans jamais exposer les écoles retirées ni les
 * collisions.
 */
export async function resoudreAdresse(
  base: Base,
  chemin: string,
  genre: 'geographique' | 'numerotee',
  slug: string,
  signal?: AbortSignal,
): Promise<{ numero: number; slug: string } | null> {
  if (!/^[a-z0-9-]+(?:\/[a-z0-9-]+)*$/.test(chemin) || !/^[a-z0-9-]+$/.test(slug)) return null;
  const lignes = await lire<{ target_number: number; target_slug: string }>(
    base,
    `public_campus_address_resolutions?select=target_number,target_slug&kind=eq.${genre}&lookup_slug=eq.${slug}&address_path=eq.${chemin}&order=address_path`,
    signal,
  );
  const [l] = lignes;
  if (
    !l ||
    lignes.some((x) => x.target_number !== l.target_number || x.target_slug !== l.target_slug)
  )
    return null;
  return { numero: l.target_number, slug: l.target_slug };
}

/**
 * Qui revendique, en ce moment, une adresse sans numéro de ce nom (ticket 316), en trois lectures parallèles bornées à ce nom et
 * aux écoles qui la revendiquaient à la construction (`titulaires`, une ou deux en pratique) : les écoles publiées qui le portent
 * ou qui en sont titulaires, celles qui l'ont porté, les doublons fusionnés de ce nom ou titulaires.
 */
export async function lireRevendications(
  base: Base,
  titulaires: readonly number[],
  slug: string,
  signal?: AbortSignal,
): Promise<{
  publiees: AdresseRevendiquee[];
  anciennes: AdresseRevendiquee[];
  fusions: (AdresseRevendiquee & { vers: number; versSlug: string })[];
}> {
  // Des égalités seulement, comme pour le nom : un numéro du manifeste qui ne serait pas un entier n'est jamais lu.
  const numeros = titulaires.filter((n) => Number.isSafeInteger(n));
  const ou = (colonne: string, numero: string) =>
    `or=(${[`${colonne}.eq.${slug}`, ...numeros.map((n) => `${numero}.eq.${n}`)].join(',')})`;
  const [publiees, anciennes, fusions] = await Promise.all([
    lire<{ public_number: number; slug: string; division_slugs: string[] }>(
      base,
      `public_campuses?select=public_number,slug,division_slugs&${ou('slug', 'public_number')}&order=public_number`,
      signal,
    ),
    lire<{ public_number: number; former_slug: string; former_division_path: string }>(
      base,
      `public_campus_former_addresses?select=public_number,former_slug,former_division_path&former_slug=eq.${slug}&order=public_number`,
      signal,
    ),
    lire<LigneFusion>(
      base,
      `public_campus_redirects?select=from_number,from_slug,from_division_path,to_number,to_slug&${ou('from_slug', 'from_number')}&order=from_number`,
      signal,
    ),
  ]);
  // Comme la base filtre : une ligne d'un autre nom ou d'une autre école ne compte pas.
  return {
    publiees: publiees
      .filter((l) => l.slug === slug || numeros.includes(l.public_number))
      .map((l) => ({
        numero: l.public_number,
        slug: l.slug,
        adresse: sansRepetition(l.division_slugs ?? []),
      })),
    anciennes: anciennes
      .filter((l) => l.former_slug === slug)
      .map((l) => ({
        numero: l.public_number,
        slug: l.former_slug,
        adresse: adresseDuChemin(l.former_division_path),
      })),
    fusions: fusions
      .filter((l) => l.from_slug === slug || numeros.includes(l.from_number))
      .map((l) => ({
        numero: l.from_number,
        slug: l.from_slug,
        adresse: adresseDuChemin(l.from_division_path),
        vers: l.to_number,
        versSlug: l.to_slug,
      })),
  };
}

/**
 * Parmi ces numéros, ceux que la base publie et leur `updated_at`, en une lecture (ticket 316). Un numéro absent n'est pas
 * publié ; un numéro présent sans version l'est, sans preuve de fraîcheur.
 */
export async function lireVersionsPubliees(
  base: Base,
  numeros: readonly number[],
  signal?: AbortSignal,
): Promise<Map<number, string | null>> {
  if (numeros.length === 0) return new Map();
  const lignes = await lire<{ public_number: number; updated_at: string | null }>(
    base,
    `public_campuses?select=public_number,updated_at&public_number=in.(${numeros.join(',')})&order=public_number`,
    signal,
  );
  return new Map(lignes.map((l) => [l.public_number, l.updated_at]));
}

/**
 * Parmi ces numéros, ceux que la base publie et l'identité que Contact, Contribution et le QR en écrivent, en une lecture bornée à
 * ces colonnes (ticket 316). Ce qui prouve qu'une ressource construite dit encore vrai quand `updated_at` a avancé pour une autre
 * raison : horaires, numéro public de contact, équipements, logo.
 */
export async function lireIdentitesPubliees(
  base: Base,
  numeros: readonly number[],
  signal?: AbortSignal,
): Promise<Map<number, string>> {
  if (numeros.length === 0) return new Map();
  const lignes = await lire<LigneDIdentite>(
    base,
    `public_campuses?select=id,public_number,institution_name,label,slug,neighbourhood,division_id,division_names,verification_state&public_number=in.(${numeros.join(',')})&order=public_number`,
    signal,
  );
  return new Map(
    lignes.filter((l) => numeros.includes(l.public_number)).map((l) => [l.public_number, identiteDeLigne(l)]),
  );
}

export interface InfoFichePubliee {
  identite: string;
  id: string;
  institutionId: string;
  numero: number;
  slug: string;
  misAJourLe: string | null;
}

/**
 * Les mêmes lignes que `lireAdressesPubliees`, avec l'identifiant, l'établissement et `updated_at` pour juger les médias et
 * l'image de partage sans lecture de plus (ticket 316).
 */
export async function lireInfosPubliees(
  base: Base,
  numeros: readonly number[],
  signal?: AbortSignal,
): Promise<Map<number, InfoFichePubliee>> {
  if (numeros.length === 0) return new Map();
  const lignes = await lire<LigneDIdentite & {
    institution_id: string;
    updated_at: string | null;
  }>(
    base,
    `public_campuses?select=id,institution_id,public_number,slug,updated_at,institution_name,label,neighbourhood,division_id,division_names,verification_state&public_number=in.(${numeros.join(',')})&order=public_number`,
    signal,
  );
  return new Map(
    lignes
      .filter((l) => numeros.includes(l.public_number))
      .map((l) => [
        l.public_number,
        {
          identite: identiteDeLigne(l),
          id: l.id,
          institutionId: l.institution_id,
          numero: l.public_number,
          slug: l.slug,
          misAJourLe: l.updated_at,
        },
      ]),
  );
}

export interface EtatMediasDeFiches {
  versions: VersionsImages;
  /** Sites qui ont actuellement une couverture choisie en base (empêche le repli sur l'enseigne). */
  couvertures: Set<string>;
  /** Photos de galerie actuellement publiques pour la fiche principale, dans leur ordre. */
  galeriePrincipale: string[];
}

/**
 * L'état courant des médias des fiches montrées sur une page (la fiche principale et ses voisines/autres sites) en trois
 * lectures parallèles bornées à ces seuls sites (ticket 316).
 */
export async function lireMediasDeFiches(
  base: Base,
  sites: readonly { id: string; institutionId: string }[],
  principaleId: string,
  signal?: AbortSignal,
): Promise<EtatMediasDeFiches> {
  const siteIds = [...new Set(sites.map((s) => s.id))];
  const instIds = [...new Set(sites.map((s) => s.institutionId))];
  const filtre = (ids: readonly string[]) =>
    ids.length === 1 ? `eq.${ids[0]}` : `in.(${ids.join(',')})`;
  const [medias, photos, nouvelles] = await Promise.all([
    lire<LigneMedia>(
      base,
      `public_campus_media?select=id,campus_id,institution_id,kind,storage_path,thumb_path&or=(campus_id.${filtre(siteIds)},institution_id.${filtre(instIds)})&order=sort_order,id`,
      signal,
    ),
    lire<LignePhoto>(
      base,
      `public_campus_photos?select=id,campus_id,storage_path&campus_id=${filtre(siteIds)}&order=campus_id`,
      signal,
    ),
    lire<LigneNouvelle>(
      base,
      `public_campus_posts?select=id,campus_id,media_path,media_thumb_path&campus_id=eq.${principaleId}&order=id`,
      signal,
    ),
  ]);
  const versions: VersionsImages = new Map();
  const couvertures = new Set<string>();
  const galeriePrincipale: string[] = [];
  await Promise.all([
    ...photos.map(async (p) => {
      if (!p.storage_path) return;
      const attendu = rattacheAuSite(p.campus_id);
      const version = await versionPhotoDeLigne(p, attendu);
      if (version)
        versions.set(`${cleDImage({ dossier: 'photos', id: p.id })}|${attendu}`, {
          version,
          chemins: { plein: p.storage_path, mini: null },
        });
    }),
    ...medias.map(async (m) => {
      if (!m.storage_path) return;
      if (m.kind === 'cover' && m.campus_id) couvertures.add(m.campus_id);
      if (m.kind === 'gallery' && m.campus_id === principaleId) galeriePrincipale.push(m.id);
      const attendu =
        m.kind === 'logo' && m.institution_id
          ? rattacheALEtablissement(m.institution_id)
          : m.campus_id
            ? rattacheAuSite(m.campus_id)
            : null;
      if (!attendu) return;
      const version = await versionDeLigne(m, attendu);
      if (version)
        versions.set(`${cleDImage({ dossier: 'medias', id: m.id })}|${attendu}`, {
          version,
          chemins: { plein: m.storage_path, mini: m.thumb_path ?? null },
        });
    }),
    ...nouvelles.map(async (n) => {
      if (!n.media_path) return;
      const attendu = rattacheALaNouvelle(n.campus_id);
      const version = await versionNouvelleDeLigne(n, attendu);
      if (version)
        versions.set(`${cleDImage({ dossier: 'medias', id: n.id })}|${attendu}`, {
          version,
          chemins: { plein: n.media_path, mini: n.media_thumb_path ?? null },
        });
    }),
  ]);
  return { versions, couvertures, galeriePrincipale };
}

/**
 * La version publique d'une image pour la fiche qui l'attend (ticket 316), par les lectures du lot 3a : `null` si elle n'est plus
 * publique ou si elle est rattachée ailleurs.
 */
export function lireVersionImage(
  base: Base,
  dossier: DossierDImages,
  id: string,
  attendu: string,
  signal?: AbortSignal,
): Promise<string | null> {
  const lireTout = <T>(chemin: string) => lire<T>(base, chemin, signal);
  return dossier === 'photos'
    ? versionPhotoPublique(lireTout, id, attendu)
    : versionMedia(lireTout, id, attendu);
}

/** Comme `lireVersionImage`, en rendant aussi les chemins autorisés pour contrôler le stockage par `HEAD`. */
export async function lireEtatImage(
  base: Base,
  dossier: DossierDImages,
  id: string,
  attendu: string,
  signal?: AbortSignal,
): Promise<{ version: string; chemins: CheminsImage } | null> {
  const lireTout = <T>(chemin: string) => lire<T>(base, chemin, signal);
  let chemins: CheminsImage | null = null;
  const retenir = (_id: string, _v: string, c: CheminsImage) => {
    chemins = c;
  };
  const version =
    dossier === 'photos'
      ? await versionPhotoPublique(lireTout, id, attendu, retenir)
      : await versionMedia(lireTout, id, attendu, retenir);
  return version && chemins ? { version, chemins } : null;
}

export interface GaleriePublique extends GalerieMontree {
  campusId: string;
  /** La version de chaque photo, par identifiant. */
  versions: ReadonlyMap<string, string | null>;
  /** Les chemins de stockage autorisés de chaque photo, pour le contrôle `HEAD` éventuel (jamais rendus). */
  chemins: ReadonlyMap<string, CheminsImage>;
}

/** La galerie publique d'une école en ce moment (ticket 316), lue comme par le catalogue ; `null` si elle n'est plus publiée. */
export async function lireGalerie(
  base: Base,
  numero: number,
  signal?: AbortSignal,
): Promise<GaleriePublique | null> {
  const [c] = await lire<{ id: string; slug: string; institution_name: string }>(
    base,
    `public_campuses?select=id,slug,institution_name&public_number=eq.${numero}&order=id`,
    signal,
  );
  if (!c) return null;
  const lignes = await lire<
    LigneMedia & { subject: string; caption: string | null; taken_at: string | null }
  >(
    base,
    `public_campus_media?select=id,campus_id,institution_id,kind,subject,caption,taken_at,storage_path,thumb_path&campus_id=eq.${c.id}&kind=eq.gallery&order=sort_order,id`,
    signal,
  );
  const attendu = rattacheAuSite(c.id);
  return {
    campusId: c.id,
    slug: c.slug,
    nom: c.institution_name,
    photos: lignes.map((l) => ({
      id: l.id,
      legende: l.caption,
      sujet: (listes.media_subject as readonly string[]).includes(l.subject) ? l.subject : 'autre',
      prisLe: l.taken_at,
    })),
    versions: new Map(
      await Promise.all(lignes.map(async (l) => [l.id, await versionDeLigne(l, attendu)] as const)),
    ),
    chemins: new Map(
      lignes.map((l) => [l.id, { plein: l.storage_path, mini: l.thumb_path ?? null }] as const),
    ),
  };
}

/**
 * Ce que montre la recherche ou la carte en ce moment (ticket 316), lu par le catalogue de la construction, borné aux vues
 * publiques dont elle dépend : sept lectures pour la recherche, quatre pour les points, deux pour les zones. Rien n'est gardé
 * d'une visite à l'autre, pas même les divisions ni une lecture en cours : elle peut dater d'avant un retrait.
 */
export async function lireDonneesDeVue(
  base: Base,
  vue: VueDerivee,
  signal: AbortSignal,
): Promise<DonneesDeVue & { versionsImages: VersionsImages }> {
  const versionsImages: VersionsImages = new Map();
  const catalogue = creerCatalogue(base.url, base.cle, {
    sansContours: vue !== 'zones',
    vue,
    signal,
    versionsImages,
  });
  const [divisions, ecoles] = await Promise.all([catalogue.divisions(), catalogue.ecoles()]);
  return { divisions, ecoles, versionsImages };
}

/**
 * Ce que montre la page « Les écoles » en ce moment (ticket 316) : les sept lectures de la recherche et le nom des domaines. Les
 * contours n'y sont pas, et rien n'est gardé d'une visite à l'autre.
 */
export async function lireDonneesDeListe(
  base: Base,
  signal: AbortSignal,
): Promise<DonneesDeVue & { domaines: DomainePublic[]; versionsImages: VersionsImages }> {
  const versionsImages: VersionsImages = new Map();
  const catalogue = creerCatalogue(base.url, base.cle, {
    sansContours: true,
    vue: 'recherche',
    signal,
    versionsImages,
  });
  const [divisions, ecoles, domaines] = await Promise.all([
    catalogue.divisions(),
    catalogue.ecoles(),
    catalogue.domaines(),
  ]);
  return { divisions, ecoles, domaines, versionsImages };
}

/**
 * Ce dont se fait la page d'un lieu en ce moment (ticket 316) : les divisions, les écoles et leurs niveaux, trois lectures au plus,
 * sans contours. Séparées : les divisions suffisent à dire qu'une adresse n'est pas un lieu.
 */
export function lecturesDesLieux(
  base: Base,
  signal: AbortSignal,
): { divisions(): Promise<DivisionPublique[]>; ecoles(): Promise<EcolePubliee[]> } {
  return creerCatalogue(base.url, base.cle, { sansContours: true, vue: 'lieux', signal });
}

/**
 * Ce dont se font le plan du site et `llms.txt` en ce moment (ticket 316) : les divisions sans contours et les écoles publiées, deux
 * lectures tant que chacune tient sur une page. Rien n'est gardé d'une visite à l'autre.
 */
export async function lireDonneesDIndex(
  base: Base,
  signal: AbortSignal,
): Promise<{ divisions: DivisionPublique[]; ecoles: EcoleListee[] }> {
  const catalogue = creerCatalogue(base.url, base.cle, { sansContours: true, vue: 'index', signal });
  const [divisions, ecoles] = await Promise.all([catalogue.divisions(), catalogue.ecolesListees()]);
  return { divisions, ecoles };
}

/**
 * Ce que montre « Toutes les villes » en ce moment (ticket 316) : les divisions sans contours et, de chaque école publiée, son lieu et
 * sa position. Une lecture par millier de lignes ; rien n'est gardé d'une visite à l'autre.
 */
export async function lireDonneesDesVilles(
  base: Base,
  signal: AbortSignal,
): Promise<{ divisions: DivisionPublique[]; ecoles: EcoleSituee[] }> {
  const catalogue = creerCatalogue(base.url, base.cle, { sansContours: true, vue: 'index', signal });
  const [divisions, ecoles] = await Promise.all([catalogue.divisions(), catalogue.ecolesSituees()]);
  return { divisions, ecoles };
}

/** De même pour l'accueil, qui compte aussi les niveaux et les cours du soir et du week-end : autant de lectures, des lignes plus longues. */
export async function lireDonneesDeLAccueil(
  base: Base,
  signal: AbortSignal,
): Promise<{ divisions: DivisionPublique[]; ecoles: (EcoleSituee & EcoleOrientee)[] }> {
  const catalogue = creerCatalogue(base.url, base.cle, { sansContours: true, vue: 'index', signal });
  const [divisions, ecoles] = await Promise.all([
    catalogue.divisions(),
    catalogue.ecolesDeLAccueil(),
  ]);
  return { divisions, ecoles };
}

let divisionsGardees: { divisions: DivisionPublique[]; lues: number } | null = null;

/** Les divisions, sans leurs contours ; gardées dix minutes dans l'instance du Worker (elles changent rarement). */
async function divisionsDe(base: Base, relire = false): Promise<DivisionPublique[]> {
  if (!relire && divisionsGardees && Date.now() - divisionsGardees.lues < DUREE_DES_DIVISIONS_MS)
    return divisionsGardees.divisions;
  const divisions = await creerCatalogue(base.url, base.cle, { sansContours: true }).divisions();
  divisionsGardees = { divisions, lues: Date.now() };
  return divisions;
}

interface LigneLegere {
  id: string;
  public_number: number;
  institution_id: string;
  institution_name: string;
  latitude: number | null;
  longitude: number | null;
  surveyed_at: string | null;
}

// Les colonnes restent écrites dans l'adresse : le test de contrat les compare à la base.
const LEGERES =
  'public_campuses?select=id,public_number,institution_id,institution_name,latitude,longitude,surveyed_at';

/** Les écoles publiées dans le carré qui contient le rayon des écoles proches. */
async function lireAutour(
  base: Base,
  ici: LigneLegere,
  rayon = RAYON_ECOLES_PROCHES_M,
  signal?: AbortSignal,
): Promise<LigneLegere[]> {
  if (ici.latitude === null || ici.longitude === null) return [];
  const dLat = rayon / 111_000;
  const dLon = dLat / Math.max(0.1, Math.cos((ici.latitude * Math.PI) / 180));
  return lire<LigneLegere>(
    base,
    `${LEGERES}&id=neq.${ici.id}` +
      `&latitude=gte.${ici.latitude - dLat}&latitude=lte.${ici.latitude + dLat}` +
      `&longitude=gte.${ici.longitude - dLon}&longitude=lte.${ici.longitude + dLon}&order=id`,
    signal,
  );
}

async function lireCycles(base: Base, ids: readonly string[], signal?: AbortSignal): Promise<Map<string, string[]>> {
  const paquets = Array.from({ length: Math.ceil(ids.length / PAR_PAQUET) }, (_, i) =>
    ids.slice(i * PAR_PAQUET, (i + 1) * PAR_PAQUET),
  );
  const lignes = await Promise.all(
    paquets.map((p) =>
      lire<{ campus_id: string; cycle: string }>(
        base,
        `public_campus_cycles?select=campus_id,cycle&campus_id=in.(${p.join(',')})&order=campus_id,cycle`,
        signal,
      ),
    ),
  );
  const cyclesDe = new Map<string, string[]>();
  for (const c of lignes.flat())
    cyclesDe.set(c.campus_id, [...(cyclesDe.get(c.campus_id) ?? []), c.cycle]);
  return cyclesDe;
}

function enBref(c: LigneLegere, cyclesDe: Map<string, string[]>) {
  return {
    id: c.id,
    institutionId: c.institution_id,
    nom: c.institution_name,
    niveaux: niveauxConnus(cyclesDe.get(c.id) ?? []),
    latitude: c.latitude,
    longitude: c.longitude,
    releveeLe: c.surveyed_at,
  };
}

/** Au retour seulement. Les concurrentes d'une voisine à 5 km peuvent être à 10 km de l'école rétablie.
 * On classe dans le sens de chaque page candidate : la proximité n'est pas réciproque. */
export async function lireVoisinesAuRetour(
  base: Base,
  numero: number,
  candidates: ReadonlySet<number>,
  sans: ReadonlySet<number>,
  signal?: AbortSignal,
): Promise<number[]> {
  const [a] = await lire<LigneLegere>(base, `${LEGERES}&public_number=eq.${numero}&order=id`, signal);
  if (!a || a.surveyed_at === null) return [];
  const autour = (await lireAutour(base, a, 2 * RAYON_ECOLES_PROCHES_M, signal)).filter(
    (c) => !sans.has(c.public_number),
  );
  if (!autour.some((c) => candidates.has(c.public_number))) return [];
  const cycles = await lireCycles(base, [a.id, ...autour.map((c) => c.id)], signal);
  const ecole = enBref(a, cycles);
  const toutes = [ecole, ...autour.map((c) => enBref(c, cycles))];
  return autour
    .filter((c) => {
      if (!candidates.has(c.public_number)) return false;
      const b = enBref(c, cycles);
      return (
        ecolesProches(b, [ecole]).length > 0 &&
        ecolesProches(b, toutes).some((p) => p.ecole.id === a.id)
      );
    })
    .map((c) => c.public_number);
}

/** Les identifiants d'une zone et de tout ce qu'elle contient. */
function divisionsSous(
  divisions: readonly DivisionPublique[],
  racines: readonly string[],
): string[] {
  const vues = new Set(racines);
  // La liste est triée par niveau : un parent précède toujours ses enfants.
  for (const d of divisions) if (d.parentId && vues.has(d.parentId)) vues.add(d.id);
  return [...vues];
}

export interface DonneesDeFiche {
  e: EcolePubliee;
  zone: PageDivision;
  /** Les autres sites de la même école. */
  autres: EcolePubliee[];
  proches: { ecole: EcolePubliee; distanceM: number }[];
  /** La zone de la fiche compte une autre école publiée (le lien « les écoles de … » sous les écoles proches). */
  autreEcoleDansLaZone: boolean;
  versionsImages: VersionsImages;
}

/**
 * Tout ce que la page d'une fiche montre, sans lire le catalogue entier : la fiche, les sites de la même école, les écoles
 * proches (même calcul que la construction, sur les seules écoles autour) et la zone. Les fiches `sans` (retirées) n'y
 * paraissent jamais, même si la base ne le sait pas encore. `null` si la fiche n'est pas publiée.
 */
export async function lireFicheCiblee(
  base: Base,
  numero: number,
  sans: ReadonlySet<number>,
): Promise<DonneesDeFiche | null> {
  const [principale] = await lire<LigneLegere>(
    base,
    `${LEGERES}&public_number=eq.${numero}&order=id`,
  );
  if (!principale) return null;
  const [freresLus, autourLus] = await Promise.all([
    lire<{ id: string; public_number: number }>(
      base,
      `public_campuses?select=id,public_number&institution_id=eq.${principale.institution_id}&id=neq.${principale.id}&order=id`,
    ),
    lireAutour(base, principale),
  ]);
  const freres = freresLus.filter((f) => !sans.has(f.public_number));
  const autour = autourLus.filter((c) => !sans.has(c.public_number));
  const cyclesDe = await lireCycles(base, [principale.id, ...autour.map((c) => c.id)]);
  const proches = ecolesProches(
    enBref(principale, cyclesDe),
    autour.map((c) => enBref(c, cyclesDe)),
  );
  const aLire = [principale.id, ...freres.map((f) => f.id), ...proches.map((p) => p.ecole.id)];

  const versionsImages: VersionsImages = new Map();
  const catalogue = creerCatalogue(base.url, base.cle, { sansContours: true, versionsImages });
  const [lues, divisionsLues] = await Promise.all([
    catalogue.ecolesDesSites(aLire),
    divisionsDe(base),
  ]);
  const ecoles = lues.filter((x) => !sans.has(Number(x.numero)));
  const lue = ecoles.find((x) => x.id === principale.id);
  if (!lue) return null;
  // « Au même lieu » désigne aussi une autre école.
  const e =
    lue.memeLieu && sans.has(Number(lue.memeLieu.numero)) ? { ...lue, memeLieu: null } : lue;
  let divisions = divisionsLues;
  // Le fil de la fiche ne passe pas par un lieu dont l'adresse désigne autre chose (ticket 316).
  const zoneDeLaFiche = () =>
    isolerLesLieuxAmbigus(construireArbre(divisions, ecoles), divisions).parId.get(e.divisionId);
  let zone = zoneDeLaFiche();
  if (!zone) {
    // Une zone créée depuis la dernière lecture des divisions.
    divisions = await divisionsDe(base, true);
    zone = zoneDeLaFiche();
    if (!zone) throw new Error('Zone de la fiche introuvable.');
  }
  const autres = ecoles.filter((x) => x.institutionId === e.institutionId && x.id !== e.id);
  const trouvees = proches.flatMap((p) => {
    const ecole = ecoles.find((x) => x.id === p.ecole.id);
    return ecole ? [{ ecole, distanceM: p.distanceM }] : [];
  });
  let autreEcoleDansLaZone = ecolesSous(zone).length > 1;
  if (!autreEcoleDansLaZone && trouvees.length > 0) {
    const sous = divisionsSous(divisions, [zone.division.id, ...zone.fusionnees.map((d) => d.id)]);
    autreEcoleDansLaZone = (
      await lire<{ public_number: number }>(
        base,
        `public_campuses?select=public_number&id=neq.${e.id}&division_id=in.(${sous.join(',')})&order=id`,
      )
    ).some((l) => !sans.has(l.public_number));
  }
  return { e, zone, autres, proches: trouvees, autreEcoleDansLaZone, versionsImages };
}
