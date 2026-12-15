/**
 * Le seul point d'entrée de src/infra/ pour les écrans : il branche les ports
 * sur Supabase, ou sur le faux serveur des parcours Playwright
 * (`PUBLIC_ADAPTATEUR=faux` à la construction).
 */
import {
  PUBLIC_ADAPTATEUR,
  PUBLIC_SUPABASE_PUBLISHABLE_KEY,
  PUBLIC_SUPABASE_URL,
} from 'astro:env/client';
import type { Fenetre } from '../modele/carte/fond';
import { construireArbre, type ArbrePublic } from '../modele/geo-divisions';
import type { PortEspaceEcole } from '../modele/espace-ecole';
import type { GalerieMontree, SourceImage } from '../modele/image-servie';
import {
  rattacheALaNouvelle,
  rattacheALEtablissement,
  rattacheAuSite,
} from '../modele/rattachement-images';
import type {
  DivisionPublique,
  DomainePublic,
  EcolePubliee,
  PortAdministration,
  PortCatalogue,
  PortDoubleVerification,
  PortRelais,
  PortSession,
  AncienneAdresse,
  Redirection,
  ResolutionAdresse,
} from '../modele/ports';
import {
  facettesPubliques,
  lignesDeRecherche,
  type LigneRecherche,
  type ValeurFacette,
} from '../modele/recherche';

export interface Adaptateurs {
  nom: 'supabase' | 'faux';
  session: PortSession;
  relais: PortRelais;
  admin: PortAdministration;
  double: PortDoubleVerification;
}

let adaptateurs: Promise<Adaptateurs> | null = null;

/** Chargés à la demande : la page n'emporte le client Supabase que si elle s'en sert. */
export function obtenirAdaptateurs(): Promise<Adaptateurs> {
  adaptateurs ??=
    PUBLIC_ADAPTATEUR === 'faux'
      ? import('./faux/index').then((m) => m.faux)
      : Promise.all([
          import('./supabase/client'),
          import('./supabase/session'),
          import('./supabase/relais'),
          import('./supabase/administration'),
          import('./supabase/double-verification'),
        ]).then(([c, s, r, a, d]): Adaptateurs => ({
          nom: 'supabase',
          session: s.session,
          relais: r.creerPortRelais(c.supabase),
          admin: a.creerPortAdministration(c.supabase),
          double: d.creerPortDoubleVerification(c.supabase),
        }));
  return adaptateurs;
}

/**
 * Lot 1 SaaS (ticket 254 ; session unique, 08/12/2026) : l'espace école et « Mon compte », à part des adaptateurs du
 * relais et de l'administration mais partageant la même session de l'appareil (`ntanova-session`, IndexedDB).
 * La page `/mon-ecole/` n'emporte ni le relais ni l'administration.
 */
export function obtenirEspaceEcole(): Promise<PortEspaceEcole> {
  return PUBLIC_ADAPTATEUR === 'faux'
    ? import('./faux/espace-ecole').then((m) => m.creerEspaceEcoleFaux())
    : import('./supabase/espace-ecole').then((m) => m.creerEspaceEcole());
}

/**
 * Le catalogue du site public, lu à la construction. Sans adresse de base (une
 * construction de vérification, sans valeurs du dépôt), il est vide.
 */
export async function obtenirCatalogue(): Promise<PortCatalogue> {
  if (PUBLIC_ADAPTATEUR === 'faux') return (await import('./faux/catalogue')).catalogueFaux;
  if (!PUBLIC_SUPABASE_URL || !PUBLIC_SUPABASE_PUBLISHABLE_KEY) {
    return {
      divisions: async () => [],
      ecoles: async () => [],
      domaines: async () => [],
      redirections: async () => [],
      anciennesAdresses: async () => [],
      resolutionsAdresses: async () => [],
    };
  }
  const { creerCatalogue } = await import('./supabase/catalogue');
  return creerCatalogue(PUBLIC_SUPABASE_URL, PUBLIC_SUPABASE_PUBLISHABLE_KEY);
}

/** Le site public tel que les pages le lisent : le catalogue, son arbre géographique, ses facettes et son fichier de recherche. */
export interface Site {
  /** Toutes les divisions du pays, avec ou sans école (la carte de la ville y lit celles où le relevé a commencé). */
  divisions: DivisionPublique[];
  arbre: ArbrePublic;
  ecoles: EcolePubliee[];
  domaines: DomainePublic[];
  redirections: Redirection[];
  /** Les anciennes adresses des fiches publiées (ticket 147) : chacune renvoie vers la fiche. */
  anciennesAdresses: AncienneAdresse[];
  /** Décisions SQL de résolution des anciennes adresses (ticket 316, V2). */
  resolutions?: ResolutionAdresse[];
  facettes: ValeurFacette[];
  recherche: LigneRecherche[];
}

/** Ce que la construction de la publication ciblée retient des images et des lieux (`outils/publication.mjs`, ticket 316). */
interface ReleveDesImages {
  ecoles: Map<string, number[]>;
  galeries: Map<string, GalerieMontree>;
  etendues: Record<string, Fenetre>;
}

let site: Promise<Site> | null = null;

/**
 * Lu une seule fois par construction : chaque page lui demande, et le catalogue n'est lu qu'une fois sur le
 * réseau. Les pages publiques n'appellent jamais la base ailleurs que par ici, à la construction.
 */
export function obtenirSite(): Promise<Site> {
  site ??= (async () => {
    const catalogue = await obtenirCatalogue();
    const aResolutions = typeof catalogue.resolutionsAdresses === 'function';
    const [divisions, ecoles, domaines, redirections, anciennesAdresses, resolutions] =
      await Promise.all([
        catalogue.divisions(),
        catalogue.ecoles(),
        catalogue.domaines(),
        catalogue.redirections(),
        aResolutions ? Promise.resolve([]) : catalogue.anciennesAdresses(),
        aResolutions ? catalogue.resolutionsAdresses!() : Promise.resolve(undefined),
      ]);
    // Publication ciblée (ticket 316) : si la construction retient les versions lues, noter la date de chaque fiche.
    const versions = (globalThis as Record<symbol, Map<string, string> | undefined>)[
      Symbol.for('ntanova.publication-versions')
    ];
    if (versions) for (const e of ecoles) versions.set(e.numero, e.misAJourLe);
    // De même, l'empreinte de l'identité que Contact, Contribution et le QR écrivent : ce qui les prouve encore vrais quand
    // `updated_at` a avancé pour une autre raison (horaires, numéro public de contact, équipements, logo).
    const identites = (globalThis as Record<symbol, Map<string, string> | undefined>)[
      Symbol.for('ntanova.publication-identites')
    ];
    if (identites) {
      const { empreinteDIdentite } = await import('../modele/identite-ressources');
      for (const e of ecoles)
        if (e.identite) identites.set(e.numero, await empreinteDIdentite(e.identite));
    }
    // De même, les écoles qui montrent chaque image, ce que montre chaque galerie et l'étendue des lieux.
    const releve = (globalThis as Record<symbol, ReleveDesImages | undefined>)[
      Symbol.for('ntanova.publication-images')
    ];
    if (releve) {
      // Telle que la base la donne : le lien d'un lieu ouvre la carte exactement sur elle.
      const { boiteDes } = await import('../modele/carte/cadrage');
      for (const d of divisions) {
        const boite = d.contour && boiteDes(d.contour.flat(2));
        if (boite) releve.etendues[d.id] = boite;
      }
      for (const e of ecoles) {
        for (const r of [
          rattacheAuSite(e.id),
          rattacheALaNouvelle(e.id),
          rattacheALEtablissement(e.institutionId),
        ])
          releve.ecoles.set(r, [...(releve.ecoles.get(r) ?? []), Number(e.numero)]);
        releve.galeries.set(e.numero, {
          slug: e.slug,
          nom: e.nom,
          photos: e.medias?.galerie ?? [],
        });
      }
    }
    let arbre = construireArbre(divisions, ecoles);
    // Comme à la visite : aucun lien construit ne mène à un lieu que son adresse ne désigne pas.
    if (releve)
      arbre = (await import('../modele/lieux-distincts')).isolerLesLieuxAmbigus(arbre, divisions);
    return {
      divisions,
      arbre,
      ecoles,
      domaines,
      redirections,
      anciennesAdresses,
      ...(resolutions !== undefined ? { resolutions } : {}),
      facettes: facettesPubliques(ecoles, domaines),
      recherche: lignesDeRecherche(ecoles, divisions),
    };
  })();
  return site;
}

// Le catalogue contrôle le droit de lecture. Ne pas conserver les originaux.
export async function obtenirPhotoPublique(id: string, version?: string): Promise<Uint8Array> {
  const c = await obtenirCatalogue();
  if (!c.lirePhotoPublique) throw new Error('Lecture de photo publique indisponible.');
  return c.lirePhotoPublique(id, version);
}

/** v2 (13/11) : les octets d'une image publique d'une école (logo, couverture, galerie, nouvelle), à la construction. */
export async function obtenirMedia(
  id: string,
  miniature: boolean,
  version?: string,
): Promise<Uint8Array> {
  const c = await obtenirCatalogue();
  if (!c.lireMedia) throw new Error('Lecture des images publiques indisponible.');
  return c.lireMedia(id, miniature, version);
}

/**
 * Lot 3a (ticket 314) : la version publique d'une image pour la fiche qui l'attend, lue avant et après la préparation de ses
 * variantes ; `null` si elle n'est pas (ou plus) publique ou si elle est rattachée à une autre fiche. Une empreinte de son
 * rattachement et de ses chemins de stockage, jamais le chemin lui-même. Une panne lève une erreur.
 */
export async function obtenirVersionPhotoPublique(
  id: string,
  attendu: string,
): Promise<string | null> {
  const c = await obtenirCatalogue();
  if (!c.versionPhotoPublique) throw new Error('Version de photo publique indisponible.');
  return c.versionPhotoPublique(id, attendu);
}
export async function obtenirVersionMedia(id: string, attendu: string): Promise<string | null> {
  const c = await obtenirCatalogue();
  if (!c.versionMedia) throw new Error('Version des images publiques indisponible.');
  return c.versionMedia(id, attendu);
}
/** Les mêmes, pour plusieurs images en une consultation par lot : le contrôle final, une fois toutes les pages écrites. */
export async function obtenirVersionsPhotosPubliques(
  attendus: ReadonlyMap<string, string>,
): Promise<ReadonlyMap<string, string | null>> {
  const c = await obtenirCatalogue();
  if (!c.versionsPhotosPubliques) throw new Error('Version de photo publique indisponible.');
  return c.versionsPhotosPubliques(attendus);
}
export async function obtenirVersionsMedia(
  attendus: ReadonlyMap<string, string>,
): Promise<ReadonlyMap<string, string | null>> {
  const c = await obtenirCatalogue();
  if (!c.versionsMedia) throw new Error('Version des images publiques indisponible.');
  return c.versionsMedia(attendus);
}

/** Lot 3b (ticket 316, V2) : preuve forte relevée au téléchargement pour `NTANOVA_VARIANTES` (`undefined` hors stockage distant). */
export async function obtenirSourcePhotoPublique(
  id: string,
  version: string,
): Promise<SourceImage | null | undefined> {
  const c = await obtenirCatalogue();
  return c.sourcePhotoPublique ? c.sourcePhotoPublique(id, version) : undefined;
}
export async function obtenirSourceMedia(
  id: string,
  version: string,
): Promise<SourceImage | null | undefined> {
  const c = await obtenirCatalogue();
  return c.sourceMedia ? c.sourceMedia(id, version) : undefined;
}
/** Lot 3b (ticket 316, V2) : vérifie par `HEAD` une entrée de `NTANOVA_VARIANTES` contre le stockage distant. */
export async function verifierSourcePhotoPublique(
  id: string,
  version: string,
  attendu: Readonly<SourceImage> | undefined,
): Promise<boolean> {
  const c = await obtenirCatalogue();
  if (!c.verifierSourcePhotoPublique) return true;
  return attendu ? c.verifierSourcePhotoPublique(id, version, attendu) : false;
}
export async function verifierSourceMedia(
  id: string,
  version: string,
  attendu: Readonly<SourceImage> | undefined,
): Promise<boolean> {
  const c = await obtenirCatalogue();
  if (!c.verifierSourceMedia) return true;
  return attendu ? c.verifierSourceMedia(id, version, attendu) : false;
}

/**
 * Lot 4 (16/11/2026) : où une page publique envoie « Demander la vérification », la demande d'une famille comptée sans nom ni
 * numéro (`count_family_demand`, lot 1). Le petit script de la fiche poste à cette adresse avec la clé publique ; sous le faux
 * serveur, il répond lui-même ; sans adresse de base, la fiche n'a pas le bouton.
 */
export function pointDesDemandes(): { url: string; cle: string } | 'faux' | null {
  if (PUBLIC_ADAPTATEUR === 'faux') return 'faux';
  if (!PUBLIC_SUPABASE_URL || !PUBLIC_SUPABASE_PUBLISHABLE_KEY) return null;
  return {
    url: new URL('/rest/v1/rpc/count_family_demand', PUBLIC_SUPABASE_URL).href,
    cle: PUBLIC_SUPABASE_PUBLISHABLE_KEY,
  };
}

/**
 * Ticket 311 (essai, fermé par défaut) : les lectures de la publication ciblée d'une fiche. Chargées à l'appel : aucune
 * page construite ne les emporte.
 */
export function obtenirLecturesDeFiche() {
  return import('./supabase/fiche-ciblee');
}
export type {
  Base,
  CheminsImage,
  EtatMediasDeFiches,
  InfoFichePubliee,
  SourceImage,
  VersionsImages,
} from './supabase/fiche-ciblee';
/** Ticket 311 : le relevé des intentions de publication, lui aussi chargé à l'appel. */
export function obtenirRelevePublication() {
  return import('./supabase/releve-publication');
}

// Refonte publique, lot 3C : les formulaires Contact et annuaire. Réexporté d'un module à part, sans rien d'autre : le script
// d'une page publique n'emporte que lui (10 Ko gzip au plus, `pnpm poids`).
export { obtenirPortDemandes, pointDesEnvois } from './demandes-publiques';
