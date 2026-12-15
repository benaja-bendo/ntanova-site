/**
 * Ce que la dernière construction a écrit pour la publication ciblée (ticket 311, essai) : le moment de ses lectures, le
 * jour annoncé au pied des pages, les en-têtes de `_headers` (que Cloudflare ne pose pas sur les réponses d'un Worker), les
 * images qui existent et, pour chaque page sous `/ecoles/` qui porte un numéro, les fiches qu'elle montre. Écrit par
 * `outils/publication.mjs`, lu par le Worker, son registre et la page.
 */
import type { FeatureZone } from '../modele/carte/donnees';
import type { Fenetre } from '../modele/carte/fond';
import type { PageDeCompteurs } from '../modele/publication';
import { ORIGINE_INTERNE, type Liaison } from './environnement';

export const CHEMIN_MANIFESTE = '/_publication.json';

export interface PageConstruite {
  numero: number;
  genre: 'fiche' | 'lienCourt' | 'photos';
  /** Une page de renvoi : elle ne montre que sa cible. */
  renvoi: boolean;
  /** Les fiches désignées par la page. */
  montre: number[];
  /** Les chemins d'images (`/photos/…`, `/medias/…`) cités dans la page construite (ticket 316). */
  images?: readonly string[];
  /** L'image de partage propre à la fiche (`/partage/ecoles/….png`) citée dans `og:image`, si présente. */
  partage?: string;
  /** Le lien vers `/ecoles/…/photos/` présent sur la fiche, si présent. */
  galerie?: string;
}

export interface ImageConstruite {
  /** La fiche, l'établissement ou la nouvelle qui la montre (`modele/rattachement-images.ts`). */
  attendu: string;
  /** L'empreinte de son rattachement, de son genre et de ses chemins de stockage, jamais ces chemins. */
  version: string;
  /** Les écoles construites qui la montrent : plusieurs pour un logo partagé. */
  numeros: readonly number[];
  /** Empreinte(s) du validateur HTTP du stockage à la construction, si le serveur en a renvoyé. */
  source?: Readonly<{ plein?: string; mini?: string }>;
}

export interface Manifeste {
  /** ISO : avant la première lecture de la construction. Une page calculée plus ancienne ne sert plus. */
  construitLe: string;
  /** AAAA-MM-JJ, au Congo. */
  jour: string;
  entetes: Readonly<Record<string, string>>;
  fichiers: ReadonlySet<string>;
  /** La tête d'une page construite sous `/ecoles/` (ses styles) : fiches et lieux ont les mêmes. Absente s'il n'y en a aucune. */
  teteDeFiche?: string;
  /** Celle de la page « Les écoles » construite (ticket 316). */
  teteDeListe?: string;
  /** Celles de l'accueil et de « Toutes les villes » (ticket 316). */
  tetes?: Readonly<Record<PageDeCompteurs, string>>;
  /**
   * Les lieux construits et leurs anciens liens, sans `/ecoles/` ni barre finale (`pointe-noire/tie-tie`, ticket 316), même quand
   * leur nom a la forme d'une fiche.
   */
  lieux?: ReadonlySet<string>;
  /**
   * Les adresses sans numéro qui renvoient à une fiche (celles d'avant le 08/11, `tie-tie/<nom>`), écrites comme les lieux : les
   * écoles qui revendiquaient chacune à la construction, par leur propre numéro (celui du doublon, non de l'école gardée ; deux
   * ou plus : une adresse disputée, qui ne mène nulle part jusqu'à la construction suivante ; ticket 316). Absent d'une
   * construction plus ancienne : le Worker laisse alors ces renvois tels quels.
   */
  anciennes?: Readonly<Record<string, readonly number[]>>;
  /** L'étendue du contour de chaque division qui en a un, par identifiant : ce qu'il faut pour cadrer la carte sur elle. */
  etendues?: Readonly<Record<string, Fenetre>>;
  /** Par adresse canonique. */
  pages: Readonly<Record<string, PageConstruite>>;
  /** Les cinq ressources numérotées présentes dans la construction, par adresse canonique (ticket 316). */
  ressources?: ReadonlySet<string>;
  /** Date `updated_at` lue pour chaque fiche à la construction, par numéro public (ticket 316). */
  versions?: Readonly<Record<string, string>>;
  /**
   * L'empreinte de l'identité que Contact, Contribution et le QR de chaque fiche ont écrite à la construction, par numéro public
   * (`modele/identite-ressources.ts`, ticket 316). Absente d'un ancien manifeste : seule la date juge alors ces ressources.
   */
  identites?: Readonly<Record<string, string>>;
  /** Par image (`photos/<id>`, `medias/<id>`), ce que le contrôle final de la construction a confirmé (ticket 316). */
  images?: Readonly<Record<string, ImageConstruite>>;
  /** L'empreinte de ce que montre chaque page de photos construite, par numéro public (ticket 316). */
  galeries?: Readonly<Record<string, string>>;
  /** Par affiche : clé `medias/<id>`, null si sans logo, entrée absente si inconnue (ancien manifeste). */
  affichesLogo?: Readonly<Record<string, string | null>>;
}

let gardee: Manifeste | null = null;
let zonesGardees: readonly FeatureZone[] | null = null;
let fichiersBranches: Liaison | null = null;

/** La liaison des fichiers construits : le rendu d'une page la lit sans la recevoir en paramètre. */
export function brancher(assets: Liaison): void {
  fichiersBranches = assets;
}

export function lireStatique(chemin: string): Promise<Response> {
  if (!fichiersBranches) throw new Error('Fichiers construits non branchés.');
  return fichiersBranches.fetch(new URL(chemin, ORIGINE_INTERNE).href);
}

/** Un déploiement ne change pas de manifeste : lu une fois par instance. */
export async function lireManifeste(): Promise<Manifeste> {
  if (gardee) return gardee;
  const r = await lireStatique(CHEMIN_MANIFESTE);
  if (!r.ok) throw new Error(`Manifeste de construction illisible (${r.status}).`);
  const { fichiers, lieux, ressources, ...reste } = (await r.json()) as Omit<
    Manifeste,
    'fichiers' | 'lieux' | 'ressources'
  > & {
    fichiers: string[];
    lieux?: string[];
    ressources?: string[];
  };
  gardee = {
    ...reste,
    fichiers: new Set(fichiers),
    ...(lieux ? { lieux: new Set(lieux) } : {}),
    ...(ressources ? { ressources: new Set(ressources) } : {}),
  };
  return gardee;
}

/** Les zones de la carte écrites par la construction, pour leurs contours seulement : lues une fois par instance. */
export async function lireZonesConstruites(): Promise<readonly FeatureZone[]> {
  if (zonesGardees) return zonesGardees;
  const r = await lireStatique('/carte/zones.geojson');
  if (!r.ok) throw new Error(`Zones construites illisibles (${r.status}).`);
  zonesGardees = ((await r.json()) as { features: FeatureZone[] }).features;
  return zonesGardees;
}
