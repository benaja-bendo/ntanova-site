/**
 * Modèle pur (TypeScript sans React ni infra) de l'éditeur complet « Mon école → Ma page » — Lot 1 :
 * identité de l'établissement, nom du site, logo commun, couverture et galerie du site, adresse/repère/point sur la carte,
 * envoi groupé (`batch_id`) et retrait urgent (`is_urgent`).
 */
import type { Valeur } from './listes';
import type { MessageProposition, RubriqueVitrine, StatutProposition } from './vitrine-ecole';

export interface SiteAffecte {
  siteId: string;
  site: string;
  etiquette: string | null;
  numeroPublic: string | null;
  publie: boolean;
  confirme: boolean;
  cheminPublic: string | null;
}

export interface IdentiteEtablissement {
  nom: string;
  sigle: string | null;
  typeEcole: Valeur<'type_ecole'>;
  fondeeEn: number | null;
  siteWeb: string | null;
  facebookUrl: string | null;
  facebookPublic: boolean;
}

export interface IdentiteSite {
  etiquette: string | null;
}

export interface MediaExistant {
  mediaId: string;
  storagePath: string;
  thumbPath: string | null;
  sujet?: Valeur<'media_subject'>;
  legende?: string | null;
  altText: string | null;
  ordre?: number;
  source?: Valeur<'media_source'>;
  estPublic: boolean;
}

export interface LogoActuel {
  mediaId: string | null;
  storagePath: string | null;
  thumbPath: string | null;
  altText: string | null;
  estPublic: boolean;
}

export type LogoPropose =
  | { action: 'retirer' }
  | {
      action: 'remplacer';
      storagePath: string;
      thumbPath: string | null;
      mime: 'image/webp' | 'image/jpeg' | 'image/png';
      largeur: number | null;
      hauteur: number | null;
      altText: string | null;
      sansEnfantConfirme: true;
    };

export interface MediasSiteActuel {
  couverture: MediaExistant | null;
  galerie: MediaExistant[];
}

export type ChangementCouverture =
  | { action: 'retirer' }
  | {
      action: 'remplacer';
      storagePath: string;
      thumbPath: string | null;
      mime: 'image/webp' | 'image/jpeg' | 'image/png';
      largeur: number | null;
      hauteur: number | null;
      sujet: Valeur<'media_subject'>;
      legende: string | null;
      altText: string | null;
      sansEnfantConfirme: true;
    };

export type ElementGaleriePropose =
  | {
      kind: 'existant';
      mediaId: string;
      legende: string | null;
      altText: string | null;
      ordre: number;
      /** Chemin conservé côté UI uniquement pour l'aperçu (non transmis dans le JSON SQL). */
      storagePath?: string | null;
      thumbPath?: string | null;
    }
  | {
      kind: 'nouveau';
      storagePath: string;
      thumbPath: string | null;
      mime: 'image/webp' | 'image/jpeg' | 'image/png';
      largeur: number | null;
      hauteur: number | null;
      sujet: Valeur<'media_subject'>;
      legende: string | null;
      altText: string | null;
      ordre: number;
      sansEnfantConfirme: true;
      /** Aperçu local temporaire (objectURL) — jamais envoyé à la base. */
      apercuUrl?: string | null;
    };

export interface MediasSitePropose {
  coverChange: ChangementCouverture | null;
  galleryItems: ElementGaleriePropose[] | null;
  urgentRemoveMediaId: string | null;
}

export interface LocalisationActuelle {
  divisionId: string | null;
  divisionNom: string | null;
  quartier: string | null;
  repere: string | null;
  latitude: number | null;
  longitude: number | null;
  sourcePosition: string | null;
}

export interface LocalisationProposee {
  mode: 'point' | 'texte_seul';
  divisionId: string | null;
  quartier: string | null;
  repere: string | null;
  indications: string | null;
  latitude: number | null;
  longitude: number | null;
  gpsUtilise: boolean;
}

export interface EtatEditeurSite {
  siteId: string;
  etablissementId: string;
  numeroPublic: string | null;
  cheminPublic: string | null;
  publie: boolean;
  confirme: boolean;
  entreesOuvertes: boolean;
  peutProposerCommun: boolean;
  peutAutoriserTelephone: boolean;
  peutAutoriserFrais: boolean;
  sites: SiteAffecte[];
  identiteEtablissement: IdentiteEtablissement;
  identiteSite: IdentiteSite;
  logo: LogoActuel;
  mediasSite: MediasSiteActuel;
  localisation: LocalisationActuelle;
  numeroEnseigne: string | null;
  /** Bases brutes exactes renvoyées par la base (pour `submit_page_proposal`). */
  bases: Partial<Record<RubriqueVitrine, unknown>>;
}

export interface PropositionGenerique {
  id: string;
  rubrique: RubriqueVitrine;
  statut: StatutProposition;
  base: unknown;
  propose: unknown;
  envoyeeLe: string;
  changeeLe: string;
  message: string | null;
  mienne: boolean;
  version: number;
  accepteeLe: string | null;
  enLigneLe: string | null;
  dialogue: MessageProposition[];
  batchId: string | null;
  urgent: boolean;
  motifUrgent: string | null;
}

export interface DivisionOption {
  id: string;
  nom: string;
  chemin: string;
}

export const GALERIE_MAX = 12;
export const LEGENDE_MAX = 60;
export const ALT_TEXT_MAX = 160;

// Conversions SQL ↔ Modèle --------------------------------------------------------------------------------------------

export function versSqlIdentiteEtablissement(v: IdentiteEtablissement): Record<string, unknown> {
  const fb = v.facebookUrl?.trim() || null;
  return {
    name: v.nom.trim(),
    acronym: v.sigle?.trim() || null,
    kind: v.typeEcole,
    founded_year: v.fondeeEn ?? null,
    website_url: v.siteWeb?.trim() || null,
    facebook_url: fb,
    facebook_public: fb ? Boolean(v.facebookPublic) : false,
  };
}

export function depuisSqlIdentiteEtablissement(raw: unknown): IdentiteEtablissement {
  const o = (raw ?? {}) as Record<string, unknown>;
  return {
    nom: typeof o.name === 'string' ? o.name : '',
    sigle: typeof o.acronym === 'string' && o.acronym.trim() ? o.acronym : null,
    typeEcole: (typeof o.kind === 'string' ? o.kind : 'non_indique') as Valeur<'type_ecole'>,
    fondeeEn: typeof o.founded_year === 'number' ? o.founded_year : null,
    siteWeb: typeof o.website_url === 'string' && o.website_url.trim() ? o.website_url : null,
    facebookUrl:
      typeof o.facebook_url === 'string' && o.facebook_url.trim() ? o.facebook_url : null,
    facebookPublic: o.facebook_public === true,
  };
}

export function versSqlIdentiteSite(v: IdentiteSite): Record<string, unknown> {
  return { label: v.etiquette?.trim() || null };
}

export function depuisSqlIdentiteSite(raw: unknown): IdentiteSite {
  const o = (raw ?? {}) as Record<string, unknown>;
  return {
    etiquette: typeof o.label === 'string' && o.label.trim() ? o.label : null,
  };
}

export function depuisSqlLogo(raw: unknown): LogoActuel {
  const o = (raw ?? {}) as Record<string, unknown>;
  return {
    mediaId: typeof o.media_id === 'string' ? o.media_id : null,
    storagePath: typeof o.storage_path === 'string' ? o.storage_path : null,
    thumbPath: typeof o.thumb_path === 'string' ? o.thumb_path : null,
    altText: typeof o.alt_text === 'string' ? o.alt_text : null,
    estPublic: o.is_public === true,
  };
}

export function versSqlLogoPropose(v: LogoPropose): Record<string, unknown> {
  if (v.action === 'retirer') return { action: 'retirer' };
  return {
    action: 'remplacer',
    storage_path: v.storagePath,
    thumb_path: v.thumbPath,
    mime: v.mime,
    width: v.largeur,
    height: v.hauteur,
    alt_text: v.altText?.trim() || null,
    no_children_confirmed: true,
  };
}

export function depuisSqlMediaExistant(raw: unknown): MediaExistant | null {
  if (!raw || typeof raw !== 'object') return null;
  const o = raw as Record<string, unknown>;
  if (typeof o.media_id !== 'string' || typeof o.storage_path !== 'string') return null;
  return {
    mediaId: o.media_id,
    storagePath: o.storage_path,
    thumbPath: typeof o.thumb_path === 'string' ? o.thumb_path : null,
    sujet: (typeof o.subject === 'string' ? o.subject : 'cour') as Valeur<'media_subject'>,
    legende: typeof o.caption === 'string' ? o.caption : null,
    altText: typeof o.alt_text === 'string' ? o.alt_text : null,
    ordre: typeof o.sort_order === 'number' ? o.sort_order : 0,
    source: (typeof o.source === 'string' ? o.source : 'administration') as Valeur<'media_source'>,
    estPublic: o.is_public === true,
  };
}

export function depuisSqlMediasSite(raw: unknown): MediasSiteActuel {
  const o = (raw ?? {}) as Record<string, unknown>;
  const galerie = Array.isArray(o.gallery)
    ? o.gallery.map(depuisSqlMediaExistant).filter((x): x is MediaExistant => x !== null)
    : [];
  return {
    couverture: depuisSqlMediaExistant(o.cover),
    galerie,
  };
}

export function versSqlMediasSitePropose(v: MediasSitePropose): Record<string, unknown> {
  if (v.urgentRemoveMediaId) {
    return {
      cover_change: null,
      gallery_items: null,
      urgent_remove_media_id: v.urgentRemoveMediaId,
    };
  }
  const coverChange =
    v.coverChange === null
      ? null
      : v.coverChange.action === 'retirer'
        ? { action: 'retirer' }
        : {
            action: 'remplacer',
            storage_path: v.coverChange.storagePath,
            thumb_path: v.coverChange.thumbPath,
            mime: v.coverChange.mime,
            width: v.coverChange.largeur,
            height: v.coverChange.hauteur,
            subject: v.coverChange.sujet,
            caption: v.coverChange.legende?.trim() || null,
            alt_text: v.coverChange.altText?.trim() || null,
            no_children_confirmed: true,
          };
  const galleryItems =
    v.galleryItems === null
      ? null
      : v.galleryItems.map((it, idx) =>
          it.kind === 'existant'
            ? {
                kind: 'existant',
                media_id: it.mediaId,
                caption: it.legende?.trim() || null,
                alt_text: it.altText?.trim() || null,
                sort_order: idx,
              }
            : {
                kind: 'nouveau',
                storage_path: it.storagePath,
                thumb_path: it.thumbPath,
                mime: it.mime,
                width: it.largeur,
                height: it.hauteur,
                subject: it.sujet,
                caption: it.legende?.trim() || null,
                alt_text: it.altText?.trim() || null,
                sort_order: idx,
                no_children_confirmed: true,
              },
        );
  return {
    cover_change: coverChange,
    gallery_items: galleryItems,
    urgent_remove_media_id: null,
  };
}

export function depuisSqlLocalisation(raw: unknown): LocalisationActuelle {
  const o = (raw ?? {}) as Record<string, unknown>;
  return {
    divisionId: typeof o.division_id === 'string' ? o.division_id : null,
    divisionNom: typeof o.division_name === 'string' ? o.division_name : null,
    quartier: typeof o.neighbourhood === 'string' ? o.neighbourhood : null,
    repere: typeof o.landmark === 'string' ? o.landmark : null,
    latitude: typeof o.latitude === 'number' ? o.latitude : null,
    longitude: typeof o.longitude === 'number' ? o.longitude : null,
    sourcePosition: typeof o.position_source === 'string' ? o.position_source : null,
  };
}

export function versSqlLocalisationProposee(v: LocalisationProposee): Record<string, unknown> {
  return {
    mode: v.mode,
    division_id: v.divisionId || null,
    neighbourhood: v.quartier?.trim() || null,
    landmark: v.repere?.trim() || null,
    directions_note: v.indications?.trim() || null,
    latitude: v.mode === 'point' && v.latitude !== null ? Number(v.latitude.toFixed(6)) : null,
    longitude: v.mode === 'point' && v.longitude !== null ? Number(v.longitude.toFixed(6)) : null,
    gps_used: v.mode === 'point' ? Boolean(v.gpsUtilise) : false,
  };
}

// Validations pures ---------------------------------------------------------------------------------------------------

export function erreurIdentiteEtablissement(
  v: IdentiteEtablissement,
  actuel: IdentiteEtablissement,
): string | null {
  const nom = v.nom.trim();
  if (!nom) return 'Indiquez le nom de l’établissement.';
  if (nom.length > 200) return 'Le nom tient en 200 caractères au plus.';
  if (v.sigle && v.sigle.trim().length > 20) return 'Le sigle tient en 20 caractères au plus.';
  if (v.fondeeEn !== null) {
    const anneeMax = new Date().getFullYear();
    if (!Number.isInteger(v.fondeeEn) || v.fondeeEn < 1850 || v.fondeeEn > anneeMax)
      return `Indiquez une année de fondation entre 1850 et ${anneeMax}.`;
  }
  const web = v.siteWeb?.trim() || null;
  if (web && (web.length > 200 || !/^https?:\/\/\S{3,200}$/.test(web)))
    return 'Indiquez une adresse web commençant par https:// ou http://.';
  const fb = v.facebookUrl?.trim() || null;
  if (fb && !/^https:\/\/([a-z]+\.)?facebook\.com\/\S{1,200}$/.test(fb))
    return 'Indiquez une page Facebook officielle commençant par https://facebook.com/.';
  const a = versSqlIdentiteEtablissement(actuel);
  const b = versSqlIdentiteEtablissement(v);
  if (JSON.stringify(a) === JSON.stringify(b))
    return 'Rien ne change par rapport à la fiche actuelle.';
  return null;
}

export function erreurIdentiteSite(v: IdentiteSite, actuel: IdentiteSite): string | null {
  const t = v.etiquette?.trim() || null;
  if (t && t.length > 80) return 'Le nom du site tient en 80 caractères au plus.';
  if (t === (actuel.etiquette?.trim() || null))
    return 'Rien ne change : le nom du site est déjà celui-ci.';
  return null;
}

export function dansLeCongo(lat: number, lon: number): boolean {
  return (
    Number.isFinite(lat) &&
    Number.isFinite(lon) &&
    lat >= -5.5 &&
    lat <= 4.0 &&
    lon >= 11.0 &&
    lon <= 19.0
  );
}

export function erreurLocalisation(
  v: LocalisationProposee,
  actuel: LocalisationActuelle,
): string | null {
  if (v.quartier && v.quartier.trim().length > 100)
    return 'Le quartier tient en 100 caractères au plus.';
  if (v.repere && v.repere.trim().length > 200) return 'Le repère tient en 200 caractères au plus.';
  if (v.indications && v.indications.trim().length > 400)
    return 'Les indications tiennent en 400 caractères au plus.';
  if (v.mode === 'point') {
    if (v.latitude === null || v.longitude === null)
      return 'Placez le point sur la carte ou saisissez les coordonnées.';
    if (!dansLeCongo(v.latitude, v.longitude))
      return 'Ces coordonnées se trouvent hors de la République du Congo.';
  }
  const memeDiv = (v.divisionId || actuel.divisionId) === actuel.divisionId;
  const memeQuartier = (v.quartier?.trim() || null) === (actuel.quartier?.trim() || null);
  const memeRepere = (v.repere?.trim() || null) === (actuel.repere?.trim() || null);
  const sansIndic = !v.indications?.trim();
  const memePoint =
    v.mode === 'texte_seul' ||
    (v.latitude !== null &&
      v.longitude !== null &&
      actuel.latitude !== null &&
      actuel.longitude !== null &&
      Math.abs(v.latitude - actuel.latitude) < 1e-6 &&
      Math.abs(v.longitude - actuel.longitude) < 1e-6);
  if (memeDiv && memeQuartier && memeRepere && sansIndic && memePoint)
    return 'Rien ne change : modifiez la position, la localité, le quartier, le repère ou les indications.';
  return null;
}

/** Distance en mètres entre deux points WGS84 (formule de Haversine), pour l'avant/après admin. */
export function distanceMetres(
  a: { latitude: number; longitude: number },
  b: { latitude: number; longitude: number },
): number {
  const R = 6_371_000;
  const rad = (d: number) => (d * Math.PI) / 180;
  const dLat = rad(b.latitude - a.latitude);
  const dLon = rad(b.longitude - a.longitude);
  const h =
    Math.sin(dLat / 2) ** 2 +
    Math.cos(rad(a.latitude)) * Math.cos(rad(b.latitude)) * Math.sin(dLon / 2) ** 2;
  return Math.round(2 * R * Math.asin(Math.sqrt(h)));
}

/** Réordonner une liste sans glisser (WCAG 2.2 · alternatives au glisser). */
export function deplacerElement<T>(liste: readonly T[], index: number, delta: -1 | 1): T[] {
  const cible = index + delta;
  if (index < 0 || index >= liste.length || cible < 0 || cible >= liste.length) return [...liste];
  const copie = [...liste];
  const [elt] = copie.splice(index, 1);
  copie.splice(cible, 0, elt!);
  return copie;
}
