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

export interface SerieSite {
  cycle: 'lycee' | 'technique' | 'autre_formation';
  titre: string;
  serieBac: Valeur<'bac_track'> | null;
  diplome: Valeur<'diploma_kind'> | null;
  rythmes: Valeur<'study_rhythm'>[];
}

export interface EnseignementSite {
  cycles: Valeur<'niveau'>[];
  programme: string | null;
  langues: Valeur<'teaching_language'>[];
  series: SerieSite[];
}

export interface OuverturePlace {
  cycle: Valeur<'niveau'>;
  classe: string | null;
  etat: Valeur<'opening_state'>;
  precision: string | null;
  ditLe?: string | null;
  expireLe?: string | null;
}

export interface EffectifClasse {
  cycle: Valeur<'niveau'>;
  classe: string | null;
  tranche: Valeur<'class_size_band'>;
  precision: string | null;
  ditLe?: string | null;
}

export interface PlacesEffectifsSite {
  afficherPlacesPublic: boolean;
  afficherEffectifsPublic: boolean;
  places: OuverturePlace[];
  effectifs: EffectifClasse[];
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
  enseignement?: EnseignementSite;
  placesEffectifs?: PlacesEffectifsSite;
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

// Lot 2 : Enseignement & Places / Effectifs ---------------------------------------------------------------------------

export const CYCLES_AVEC_SERIES: readonly SerieSite['cycle'][] = [
  'lycee',
  'technique',
  'autre_formation',
];

export function depuisSqlEnseignement(raw: unknown): EnseignementSite {
  const o = (raw ?? {}) as Record<string, unknown>;
  const cycles = Array.isArray(o.cycles)
    ? (o.cycles.filter((x): x is Valeur<'niveau'> => typeof x === 'string') as Valeur<'niveau'>[])
    : [];
  const langues = Array.isArray(o.teaching_languages)
    ? (o.teaching_languages.filter(
        (x): x is Valeur<'teaching_language'> => typeof x === 'string',
      ) as Valeur<'teaching_language'>[])
    : [];
  const series = Array.isArray(o.series)
    ? (o.series as Record<string, unknown>[]).map((s) => ({
        cycle: (typeof s.cycle === 'string' ? s.cycle : 'lycee') as SerieSite['cycle'],
        titre: typeof s.title === 'string' ? s.title : '',
        serieBac:
          typeof s.bac_track === 'string' && s.bac_track
            ? (s.bac_track as Valeur<'bac_track'>)
            : null,
        diplome:
          typeof s.diploma === 'string' && s.diploma ? (s.diploma as Valeur<'diploma_kind'>) : null,
        rythmes: Array.isArray(s.rhythms)
          ? (s.rhythms.filter(
              (r): r is Valeur<'study_rhythm'> => typeof r === 'string',
            ) as Valeur<'study_rhythm'>[])
          : [],
      }))
    : [];
  return {
    cycles,
    programme:
      typeof o.curriculum_note === 'string' && o.curriculum_note.trim() ? o.curriculum_note : null,
    langues,
    series,
  };
}

export function versSqlEnseignement(v: EnseignementSite): Record<string, unknown> {
  const ordreCycles: readonly string[] = [
    'creche',
    'maternelle',
    'primaire',
    'college',
    'lycee',
    'technique',
    'superieur',
    'autre_formation',
  ];
  const cycles = [...new Set(v.cycles)].sort(
    (a, b) => ordreCycles.indexOf(a) - ordreCycles.indexOf(b),
  );
  const langues = [...new Set(v.langues)].sort((a, b) => a.localeCompare(b));
  const series = v.series
    .map((s) => ({
      cycle: s.cycle,
      title: s.titre.trim(),
      bac_track: s.serieBac ?? null,
      diploma: s.diplome ?? null,
      rhythms: [...new Set(s.rythmes)].sort((a, b) => a.localeCompare(b)),
    }))
    .sort(
      (a, b) =>
        a.cycle.localeCompare(b.cycle) ||
        (a.bac_track ?? '').localeCompare(b.bac_track ?? '') ||
        a.title.localeCompare(b.title),
    );
  return {
    cycles,
    curriculum_note: v.programme?.trim() || null,
    teaching_languages: langues,
    series,
  };
}

export function erreurEnseignement(v: EnseignementSite, actuel: EnseignementSite): string | null {
  if (v.cycles.length === 0) return 'Choisissez au moins un niveau ou cycle enseigné.';
  if (v.programme && v.programme.trim().length > 200)
    return 'La précision de programme tient en 200 caractères au plus.';
  if (v.series.length > 40) return 'Quarante séries au plus par site.';
  const vus = new Set<string>();
  for (const s of v.series) {
    if (!v.cycles.includes(s.cycle))
      return 'Ajoutez le cycle correspondant avant d’y rattacher une série.';
    const t = s.titre.trim();
    if (!t || t.length > 160) return 'Indiquez l’intitulé de chaque série (1 à 160 caractères).';
    const cle = `${s.cycle}::${t.toLowerCase()}`;
    if (vus.has(cle)) return 'Une même série apparaît deux fois dans le même cycle.';
    vus.add(cle);
  }
  if (JSON.stringify(versSqlEnseignement(v)) === JSON.stringify(versSqlEnseignement(actuel)))
    return 'Rien ne change par rapport à la fiche actuelle.';
  return null;
}

export function depuisSqlPlacesEffectifs(raw: unknown): PlacesEffectifsSite {
  const o = (raw ?? {}) as Record<string, unknown>;
  const places: OuverturePlace[] = Array.isArray(o.openings)
    ? (o.openings as Record<string, unknown>[]).map((p) => ({
        cycle: (typeof p.cycle === 'string' ? p.cycle : 'primaire') as Valeur<'niveau'>,
        classe: typeof p.level_label === 'string' && p.level_label.trim() ? p.level_label : null,
        etat: (typeof p.state === 'string' ? p.state : 'disponibles') as Valeur<'opening_state'>,
        precision: typeof p.detail === 'string' && p.detail.trim() ? p.detail : null,
        ditLe: typeof p.said_on === 'string' ? p.said_on : null,
        expireLe: typeof p.expires_on === 'string' ? p.expires_on : null,
      }))
    : [];
  const effectifs: EffectifClasse[] = Array.isArray(o.class_sizes)
    ? (o.class_sizes as Record<string, unknown>[]).map((s) => ({
        cycle: (typeof s.cycle === 'string' ? s.cycle : 'primaire') as Valeur<'niveau'>,
        classe: typeof s.level_label === 'string' && s.level_label.trim() ? s.level_label : null,
        tranche: (typeof s.band === 'string' ? s.band : '20_a_34') as Valeur<'class_size_band'>,
        precision: typeof s.detail === 'string' && s.detail.trim() ? s.detail : null,
        ditLe: typeof s.said_on === 'string' ? s.said_on : null,
      }))
    : [];
  return {
    afficherPlacesPublic: o.show_openings_public === true,
    afficherEffectifsPublic: o.show_class_sizes_public === true,
    places,
    effectifs,
  };
}

export function versSqlPlacesEffectifs(v: PlacesEffectifsSite): Record<string, unknown> {
  const openings = v.places
    .map((p) => ({
      cycle: p.cycle,
      level_label: p.classe?.trim() || null,
      state: p.etat,
      detail: p.precision?.trim() || null,
    }))
    .sort(
      (a, b) =>
        a.cycle.localeCompare(b.cycle) || (a.level_label ?? '').localeCompare(b.level_label ?? ''),
    );
  const class_sizes = v.effectifs
    .map((s) => ({
      cycle: s.cycle,
      level_label: s.classe?.trim() || null,
      band: s.tranche,
      detail: s.precision?.trim() || null,
    }))
    .sort(
      (a, b) =>
        a.cycle.localeCompare(b.cycle) || (a.level_label ?? '').localeCompare(b.level_label ?? ''),
    );
  return {
    show_openings_public: Boolean(v.afficherPlacesPublic),
    show_class_sizes_public: Boolean(v.afficherEffectifsPublic),
    openings,
    class_sizes,
  };
}

export function erreurPlacesEffectifs(
  v: PlacesEffectifsSite,
  actuel: PlacesEffectifsSite,
  cyclesActifs: readonly Valeur<'niveau'>[],
): string | null {
  if (v.places.length > 30) return 'Trente lignes de places au plus par site.';
  if (v.effectifs.length > 30) return 'Trente lignes d’effectifs au plus par site.';
  const vusP = new Set<string>();
  for (const p of v.places) {
    if (cyclesActifs.length > 0 && !cyclesActifs.includes(p.cycle))
      return 'Choisissez un cycle enseigné sur ce site pour chaque annonce de places.';
    if (p.classe && p.classe.trim().length > 40)
      return 'Le nom de classe tient en 40 caractères au plus.';
    if (p.precision && p.precision.trim().length > 120)
      return 'La précision tient en 120 caractères au plus.';
    if (p.etat === 'autre' && !p.precision?.trim())
      return 'Précisez la situation des places lorsque vous choisissez « autre ».';
    const cle = `${p.cycle}::${p.classe?.trim() || ''}`;
    if (vusP.has(cle)) return 'Deux annonces de places visent la même classe.';
    vusP.add(cle);
  }
  const vusE = new Set<string>();
  for (const s of v.effectifs) {
    if (cyclesActifs.length > 0 && !cyclesActifs.includes(s.cycle))
      return 'Choisissez un cycle enseigné sur ce site pour chaque tranche d’effectif.';
    if (s.classe && s.classe.trim().length > 40)
      return 'Le nom de classe tient en 40 caractères au plus.';
    if (s.precision && s.precision.trim().length > 120)
      return 'La précision tient en 120 caractères au plus.';
    if (s.tranche === 'autre' && !s.precision?.trim())
      return 'Précisez l’effectif lorsque vous choisissez « autre ».';
    const cle = `${s.cycle}::${s.classe?.trim() || ''}`;
    if (vusE.has(cle)) return 'Deux tranches d’effectifs visent la même classe.';
    vusE.add(cle);
  }
  if (JSON.stringify(versSqlPlacesEffectifs(v)) === JSON.stringify(versSqlPlacesEffectifs(actuel)))
    return 'Rien ne change par rapport à la fiche actuelle.';
  return null;
}
