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

export interface DomaineOption {
  slug: string;
  nom: string;
}

export interface FormationSuperieurSite {
  id: string | null;
  titre: string;
  diplome: Valeur<'diploma_kind'> | null;
  domaineSlug: string | null;
  dureeAnnees: number | null;
  niveauEntree: string | null;
  seriesBacAdmises: Valeur<'bac_track'>[];
  selection: Valeur<'selection_kind'> | null;
  rythmes: Valeur<'study_rhythm'>[];
  fraisDossierXaf: number | null;
  fraisDossierConfirme: boolean;
  delivrePar: string | null;
}

export interface FormationsSuperieurSite {
  formations: FormationSuperieurSite[];
}

export interface EtapeAdmissionSite {
  etape: Valeur<'admission_step'>;
  debut: string;
  fin: string | null;
  libelle: string | null;
}

export interface CampagneAdmissionSite {
  anneeScolaire: string;
  pieces: string[];
  ouDeposer: string | null;
  surPlaceSeulement: boolean;
  etapes: EtapeAdmissionSite[];
}

export interface AdmissionSite {
  campagnes: CampagneAdmissionSite[];
}

export interface AgrementSite {
  id?: string | null;
  formationId: string | null;
  genre: Valeur<'accreditation_kind'>;
  precisionGenre: string | null;
  reference: string;
  delivreLe: string | null;
  autorite: string;
  lienOfficiel: string | null;
  preuve?: string | null;
  cheminPreuve: string | null;
}

export interface AgrementsSite {
  agrements: AgrementSite[];
}

export type PeriodeFrais = 'mois' | 'trimestre' | 'annee' | 'autre';
export type PeriodeCantine = 'jour' | 'mois' | 'trimestre' | 'annee';

export interface LigneFraisSite {
  cycle: Valeur<'niveau'>;
  classe: string | null;
  formationId: string | null;
  anneeScolaire: string | null;
  minimum: number;
  maximum: number | null;
  periode: PeriodeFrais;
  precisionPeriode: string | null;
  moisFactures: number | null;
  inscription: number | null;
  reinscription: number | null;
  cantine: number | null;
  periodeCantine: PeriodeCantine | null;
  note: string | null;
  confirme?: boolean;
}

export interface FraisSite {
  consentement: boolean;
  lignes: LigneFraisSite[];
}

export interface NouvelleSite {
  id: string | null;
  genre: Valeur<'post_kind'>;
  titre: string;
  texte: string;
  publieeLe: string;
  mediaId: string | null;
  mediaCheminActuel?: string | null;
  nouveauMediaChemin: string | null;
  nouveauMediaThumb: string | null;
  legendeMedia: string | null;
  sansEnfantConfirme: boolean;
}

export interface NouvellesSite {
  nouvelles: NouvelleSite[];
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
  formationsSuperieur?: FormationsSuperieurSite;
  admission?: AdmissionSite;
  agrement?: AgrementsSite;
  frais?: FraisSite;
  nouvelles?: NouvellesSite;
  domaines?: DomaineOption[];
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

// Lot 3 : Formations du supérieur, Admission, Agrément ----------------------------------------------------------------

export function depuisSqlFormationsSuperieur(raw: unknown): FormationsSuperieurSite {
  const o = (raw ?? {}) as Record<string, unknown>;
  const list = Array.isArray(o.programs) ? (o.programs as Record<string, unknown>[]) : [];
  return {
    formations: list.map((p) => ({
      id: typeof p.id === 'string' && p.id ? p.id : null,
      titre: typeof p.title === 'string' ? p.title : '',
      diplome:
        typeof p.diploma === 'string' && p.diploma ? (p.diploma as Valeur<'diploma_kind'>) : null,
      domaineSlug: typeof p.domain_slug === 'string' && p.domain_slug ? p.domain_slug : null,
      dureeAnnees:
        typeof p.duration_years === 'number'
          ? p.duration_years
          : typeof p.duration_years === 'string' && p.duration_years
            ? Number(p.duration_years)
            : null,
      niveauEntree:
        typeof p.admission_level === 'string' && p.admission_level.trim()
          ? p.admission_level
          : null,
      seriesBacAdmises: Array.isArray(p.accepted_bac_tracks)
        ? (p.accepted_bac_tracks.filter(
            (x): x is Valeur<'bac_track'> => typeof x === 'string',
          ) as Valeur<'bac_track'>[])
        : [],
      selection:
        typeof p.selection === 'string' && p.selection
          ? (p.selection as Valeur<'selection_kind'>)
          : null,
      rythmes: Array.isArray(p.rhythms)
        ? (p.rhythms.filter(
            (x): x is Valeur<'study_rhythm'> => typeof x === 'string',
          ) as Valeur<'study_rhythm'>[])
        : [],
      fraisDossierXaf: typeof p.application_fee_xaf === 'number' ? p.application_fee_xaf : null,
      fraisDossierConfirme: p.application_fee_confirmed === true,
      delivrePar:
        typeof p.diploma_issuer === 'string' && p.diploma_issuer.trim() ? p.diploma_issuer : null,
    })),
  };
}

export function versSqlFormationsSuperieur(v: FormationsSuperieurSite): Record<string, unknown> {
  return {
    programs: v.formations
      .map((f) => ({
        id: f.id,
        title: f.titre.trim(),
        diploma: f.diplome ?? null,
        domain_slug: f.domaineSlug ?? null,
        duration_years: f.dureeAnnees ?? null,
        admission_level: f.niveauEntree?.trim() || null,
        accepted_bac_tracks: [...new Set(f.seriesBacAdmises)].sort((a, b) => a.localeCompare(b)),
        selection: f.selection ?? null,
        rhythms: [...new Set(f.rythmes)].sort((a, b) => a.localeCompare(b)),
        application_fee_xaf: f.fraisDossierXaf ?? null,
        application_fee_confirmed:
          f.fraisDossierXaf !== null ? Boolean(f.fraisDossierConfirme) : false,
        diploma_issuer: f.delivrePar?.trim() || null,
      }))
      .sort((a, b) => a.title.localeCompare(b.title) || (a.id ?? '').localeCompare(b.id ?? '')),
  };
}

export function erreurFormationsSuperieur(
  v: FormationsSuperieurSite,
  actuel: FormationsSuperieurSite,
): string | null {
  if (v.formations.length > 60) return 'Soixante formations du supérieur au plus par site.';
  const vus = new Set<string>();
  for (const f of v.formations) {
    const t = f.titre.trim();
    if (!t || t.length > 160)
      return 'Indiquez l’intitulé de chaque formation (1 à 160 caractères).';
    const cle = t.toLowerCase();
    if (vus.has(cle)) return 'Deux formations portent le même intitulé.';
    vus.add(cle);
    if (f.dureeAnnees !== null && (f.dureeAnnees < 0.5 || f.dureeAnnees > 8))
      return 'La durée d’études doit être comprise entre 0,5 et 8 ans.';
    if (f.fraisDossierXaf !== null && (f.fraisDossierXaf < 0 || f.fraisDossierXaf > 5_000_000))
      return 'Les frais de dossier doivent être compris entre 0 et 5 000 000 FCFA.';
  }
  if (
    JSON.stringify(versSqlFormationsSuperieur(v)) ===
    JSON.stringify(versSqlFormationsSuperieur(actuel))
  )
    return 'Rien ne change par rapport aux formations actuelles.';
  return null;
}

export function depuisSqlAdmission(raw: unknown): AdmissionSite {
  const o = (raw ?? {}) as Record<string, unknown>;
  const list = Array.isArray(o.admissions) ? (o.admissions as Record<string, unknown>[]) : [];
  return {
    campagnes: list.map((a) => ({
      anneeScolaire: typeof a.school_year === 'string' ? a.school_year : '',
      pieces: Array.isArray(a.documents)
        ? a.documents.filter((x): x is string => typeof x === 'string')
        : [],
      ouDeposer:
        typeof a.where_to_apply === 'string' && a.where_to_apply.trim() ? a.where_to_apply : null,
      surPlaceSeulement: a.on_site_only === true,
      etapes: Array.isArray(a.steps)
        ? (a.steps as Record<string, unknown>[]).map((s) => ({
            etape: (typeof s.step === 'string' ? s.step : 'dossiers') as Valeur<'admission_step'>,
            debut: typeof s.starts_on === 'string' ? s.starts_on : '',
            fin: typeof s.ends_on === 'string' && s.ends_on ? s.ends_on : null,
            libelle: typeof s.label === 'string' && s.label.trim() ? s.label : null,
          }))
        : [],
    })),
  };
}

export function versSqlAdmission(v: AdmissionSite): Record<string, unknown> {
  return {
    admissions: v.campagnes
      .map((c) => ({
        school_year: c.anneeScolaire.trim(),
        documents: c.pieces.map((p) => p.trim()).filter(Boolean),
        where_to_apply: c.ouDeposer?.trim() || null,
        on_site_only: Boolean(c.surPlaceSeulement),
        steps: c.etapes
          .map((s) => ({
            step: s.etape,
            starts_on: s.debut,
            ends_on: s.fin || null,
            label: s.etape === 'rentree' ? s.libelle?.trim() || null : null,
          }))
          .sort(
            (a, b) =>
              a.starts_on.localeCompare(b.starts_on) ||
              a.step.localeCompare(b.step) ||
              (a.label ?? '').localeCompare(b.label ?? ''),
          ),
      }))
      .sort((a, b) => b.school_year.localeCompare(a.school_year)),
  };
}

export function erreurAdmission(v: AdmissionSite, actuel: AdmissionSite): string | null {
  if (v.campagnes.length > 5) return 'Cinq années d’admission au plus.';
  const annees = new Set<string>();
  for (const c of v.campagnes) {
    const an = c.anneeScolaire.trim();
    if (!an || an.length > 30) return 'Indiquez l’année scolaire (ex. 2026-2027).';
    if (annees.has(an)) return 'Une même année scolaire d’admission apparaît deux fois.';
    annees.add(an);
    if (c.pieces.filter((p) => p.trim()).length > 10)
      return 'Dix pièces du dossier au plus par année.';
    const cles = new Set<string>();
    for (const s of c.etapes) {
      if (!/^\d{4}-\d{2}-\d{2}$/.test(s.debut))
        return 'Indiquez une date de début valide pour chaque étape.';
      if (s.fin && s.fin < s.debut) return 'La date de fin ne peut pas précéder la date de début.';
      const cle = `${s.etape}::${s.etape === 'rentree' ? s.libelle?.trim() || '' : ''}`;
      if (cles.has(cle)) return 'Deux étapes identiques figurent dans la même année.';
      cles.add(cle);
    }
  }
  if (JSON.stringify(versSqlAdmission(v)) === JSON.stringify(versSqlAdmission(actuel)))
    return 'Rien ne change dans le calendrier ou les pièces d’admission.';
  return null;
}

export function depuisSqlAgrement(raw: unknown): AgrementsSite {
  const o = (raw ?? {}) as Record<string, unknown>;
  const list = Array.isArray(o.accreditations)
    ? (o.accreditations as Record<string, unknown>[])
    : [];
  return {
    agrements: list.map((a) => ({
      id: typeof a.id === 'string' ? a.id : null,
      formationId: typeof a.program_id === 'string' && a.program_id ? a.program_id : null,
      genre: (typeof a.kind === 'string' ? a.kind : 'agrement') as Valeur<'accreditation_kind'>,
      precisionGenre:
        typeof a.custom_kind === 'string' && a.custom_kind.trim() ? a.custom_kind : null,
      reference: typeof a.reference === 'string' ? a.reference : '',
      delivreLe: typeof a.issued_on === 'string' && a.issued_on ? a.issued_on : null,
      autorite:
        typeof a.source_label === 'string' && a.source_label.trim()
          ? a.source_label
          : 'Déclaré par l’école',
      lienOfficiel: typeof a.source_url === 'string' && a.source_url.trim() ? a.source_url : null,
      preuve: typeof a.evidence === 'string' ? a.evidence : null,
      cheminPreuve: typeof a.proof_path === 'string' && a.proof_path.trim() ? a.proof_path : null,
    })),
  };
}

export function versSqlAgrement(v: AgrementsSite): Record<string, unknown> {
  return {
    accreditations: v.agrements
      .map((a) => ({
        program_id: a.formationId || null,
        kind: a.genre,
        custom_kind: a.genre === 'autre' ? a.precisionGenre?.trim() || null : null,
        reference: a.reference.trim(),
        issued_on: a.delivreLe || null,
        source_label: a.autorite.trim() || 'Déclaré par l’école',
        source_url: a.lienOfficiel?.trim() || null,
        proof_path: a.cheminPreuve || null,
      }))
      .sort(
        (a, b) =>
          Number(a.program_id !== null) - Number(b.program_id !== null) ||
          (a.program_id ?? '').localeCompare(b.program_id ?? '') ||
          a.reference.localeCompare(b.reference),
      ),
  };
}

export function erreurAgrement(v: AgrementsSite, actuel: AgrementsSite): string | null {
  if (v.agrements.length > 30) return 'Trente références d’agrément au plus par site.';
  const cibles = new Set<string>();
  for (const a of v.agrements) {
    const cible = a.formationId ?? '__etablissement__';
    if (cibles.has(cible)) return 'Une seule référence par établissement ou par formation.';
    cibles.add(cible);
    if (!a.reference.trim() || a.reference.trim().length > 160)
      return 'Indiquez la référence officielle (1 à 160 caractères).';
    if (a.genre === 'autre' && !a.precisionGenre?.trim())
      return 'Précisez l’intitulé lorsque vous choisissez « Autre intitulé ».';
    if (a.lienOfficiel?.trim() && !/^https:\/\/\S+$/.test(a.lienOfficiel.trim()))
      return 'Le lien officiel doit commencer par https://.';
    if (a.cheminPreuve && !a.delivreLe)
      return 'Indiquez la date de délivrance lorsque vous joignez un justificatif.';
  }
  if (JSON.stringify(versSqlAgrement(v)) === JSON.stringify(versSqlAgrement(actuel)))
    return 'Rien ne change dans vos références d’agrément.';
  return null;
}

// Lot 4 : Frais (P10) et Nouvelles ------------------------------------------------------------------------------------

export function depuisSqlFrais(raw: unknown): FraisSite {
  const o = (raw ?? {}) as Record<string, unknown>;
  const list = Array.isArray(o.fees) ? (o.fees as Record<string, unknown>[]) : [];
  const lignes: LigneFraisSite[] = list.map((f) => ({
    cycle: (typeof f.cycle === 'string' ? f.cycle : 'primaire') as Valeur<'niveau'>,
    classe: typeof f.level_label === 'string' && f.level_label.trim() ? f.level_label : null,
    formationId: typeof f.program_id === 'string' && f.program_id ? f.program_id : null,
    anneeScolaire: typeof f.school_year === 'string' && f.school_year.trim() ? f.school_year : null,
    minimum: typeof f.minimum === 'number' ? f.minimum : 0,
    maximum: typeof f.maximum === 'number' ? f.maximum : null,
    periode: (typeof f.period === 'string' ? f.period : 'mois') as PeriodeFrais,
    precisionPeriode:
      typeof f.period_detail === 'string' && f.period_detail.trim() ? f.period_detail : null,
    moisFactures: typeof f.billed_months === 'number' ? f.billed_months : null,
    inscription: typeof f.registration === 'number' ? f.registration : null,
    reinscription: typeof f.re_registration === 'number' ? f.re_registration : null,
    cantine: typeof f.canteen === 'number' ? f.canteen : null,
    periodeCantine:
      typeof f.canteen_period === 'string' && f.canteen_period
        ? (f.canteen_period as PeriodeCantine)
        : null,
    note: typeof f.note === 'string' && f.note.trim() ? f.note : null,
    confirme: f.confirmed === true,
  }));
  return {
    consentement: lignes.length > 0 && lignes.every((l) => l.confirme),
    lignes,
  };
}

export function versSqlFrais(v: FraisSite): Record<string, unknown> {
  return {
    consent: v.lignes.length > 0 ? Boolean(v.consentement) : false,
    fees: v.lignes
      .map((f) => ({
        cycle: f.cycle,
        level_label: f.classe?.trim() || null,
        program_id: f.formationId || null,
        school_year: f.anneeScolaire?.trim() || null,
        minimum: f.minimum,
        maximum: f.maximum,
        period: f.periode,
        period_detail: f.periode === 'autre' ? f.precisionPeriode?.trim() || null : null,
        billed_months: f.periode === 'mois' ? f.moisFactures : null,
        registration: f.inscription,
        re_registration: f.reinscription,
        canteen: f.cantine,
        canteen_period: f.cantine !== null ? f.periodeCantine : null,
        note: f.note?.trim() || null,
      }))
      .sort(
        (a, b) =>
          (b.school_year ?? '').localeCompare(a.school_year ?? '') ||
          a.cycle.localeCompare(b.cycle) ||
          (a.level_label ?? '').localeCompare(b.level_label ?? '') ||
          (a.program_id ?? '').localeCompare(b.program_id ?? '') ||
          a.period.localeCompare(b.period),
      ),
  };
}

export function erreurFrais(v: FraisSite, actuel: FraisSite): string | null {
  if (v.lignes.length > 60) return 'Soixante lignes de frais au plus par site.';
  if (v.lignes.length > 0 && !v.consentement)
    return 'Cochez votre accord daté pour publier ces frais sur votre page.';
  const cles = new Set<string>();
  for (const f of v.lignes) {
    if (!Number.isInteger(f.minimum) || f.minimum < 0 || f.minimum > 50_000_000)
      return 'Indiquez un montant minimum valide en FCFA (0 à 50 000 000).';
    if (f.maximum !== null && (!Number.isInteger(f.maximum) || f.maximum < f.minimum))
      return 'Le montant maximum doit être supérieur ou égal au minimum.';
    if (f.periode === 'autre' && !f.precisionPeriode?.trim())
      return 'Précisez la période lorsque vous choisissez « autre ».';
    if (
      f.moisFactures !== null &&
      (f.periode !== 'mois' || f.moisFactures < 1 || f.moisFactures > 12)
    )
      return 'Le nombre de mois facturés (1 à 12) ne s’indique que pour un tarif au mois.';
    if ((f.cantine === null) !== (f.periodeCantine === null))
      return 'Indiquez à la fois le montant et la période de la cantine.';
    const cle = [
      f.cycle,
      f.classe?.trim() || '',
      f.formationId || '',
      f.periode,
      f.periode === 'autre' ? f.precisionPeriode?.trim() || '' : '',
      f.anneeScolaire?.trim() || '',
    ].join('::');
    if (cles.has(cle))
      return 'Deux lignes de frais visent exactement la même classe, formation, période et année.';
    cles.add(cle);
  }
  const a = versSqlFrais(actuel);
  const b = versSqlFrais(v);
  if (JSON.stringify(a.fees) === JSON.stringify(b.fees) && actuel.lignes.every((l) => l.confirme))
    return 'Rien ne change dans les frais de ce site.';
  return null;
}

export function depuisSqlNouvelles(raw: unknown): NouvellesSite {
  const o = (raw ?? {}) as Record<string, unknown>;
  const list = Array.isArray(o.posts) ? (o.posts as Record<string, unknown>[]) : [];
  return {
    nouvelles: list.map((p) => ({
      id: typeof p.id === 'string' && p.id ? p.id : null,
      genre: (typeof p.kind === 'string' ? p.kind : 'vie_ecole') as Valeur<'post_kind'>,
      titre: typeof p.title === 'string' ? p.title : '',
      texte: typeof p.body === 'string' ? p.body : '',
      publieeLe: typeof p.published_on === 'string' ? p.published_on : '',
      mediaId: typeof p.media_id === 'string' && p.media_id ? p.media_id : null,
      mediaCheminActuel: typeof p.media_path === 'string' ? p.media_path : null,
      nouveauMediaChemin: null,
      nouveauMediaThumb: null,
      legendeMedia:
        typeof p.media_caption === 'string' && p.media_caption.trim() ? p.media_caption : null,
      sansEnfantConfirme: false,
    })),
  };
}

export function versSqlNouvelles(v: NouvellesSite): Record<string, unknown> {
  return {
    posts: v.nouvelles
      .map((p) => ({
        id: p.id,
        kind: p.genre,
        title: p.titre.trim(),
        body: p.texte.trim(),
        published_on: p.publieeLe,
        media_id: p.nouveauMediaChemin ? null : p.mediaId,
        new_media_path: p.nouveauMediaChemin,
        new_media_thumb_path: p.nouveauMediaChemin ? p.nouveauMediaThumb : null,
        media_caption: p.legendeMedia?.trim() || null,
        no_children_confirmed: p.nouveauMediaChemin ? Boolean(p.sansEnfantConfirme) : false,
      }))
      .sort(
        (a, b) =>
          b.published_on.localeCompare(a.published_on) ||
          a.title.localeCompare(b.title) ||
          (a.id ?? '').localeCompare(b.id ?? ''),
      ),
  };
}

export function erreurNouvelles(v: NouvellesSite, actuel: NouvellesSite): string | null {
  if (v.nouvelles.length > 20) return 'Vingt nouvelles publiées au plus par site.';
  for (const p of v.nouvelles) {
    if (!p.titre.trim() || p.titre.trim().length > 80)
      return 'Indiquez un titre court pour chaque nouvelle (1 à 80 caractères).';
    if (!p.texte.trim() || p.texte.trim().length > 400)
      return 'Rédigez le texte de chaque nouvelle (1 à 400 caractères).';
    if (!/^\d{4}-\d{2}-\d{2}$/.test(p.publieeLe))
      return 'Indiquez une date de publication valide pour chaque nouvelle.';
    if (p.nouveauMediaChemin && !p.sansEnfantConfirme)
      return 'Confirmez qu’aucun enfant n’est reconnaissable sur la photo.';
  }
  if (JSON.stringify(versSqlNouvelles(v)) === JSON.stringify(versSqlNouvelles(actuel)))
    return 'Rien ne change dans les nouvelles de ce site.';
  return null;
}
