import { versEquipement, type LigneEquipement } from './equipements';
import { creerMandatsAdmin } from './mandats-admin';
import { creerRelectureVitrine } from './relecture-vitrine';
import { creerUtilisateursAdmin } from './utilisateurs';
import { versFrais, type LigneFrais } from './frais';
import { finDeLAnnonce } from '../../modele/places-effectifs';
import { dansLOrdreDeSaisie } from '../../modele/frais-ecole';
import type { DemandeFamille } from '../../modele/demandes-familles';
import type { SupabaseClient } from '@supabase/supabase-js';
import type { Point } from '../../modele/geo';
import { heriterDeLOrigine, type OrigineDeLaCorrection } from '../../modele/acceptation';
import type { LigneJournal } from '../../modele/sante';
import type { LuSur } from '../../modele/contacts';
import type { AgrementEnregistre } from '../../modele/agrement';
import type { MotDirection } from '../../modele/mot-direction';
import { lireVueEnsemble } from '../../modele/vue-ensemble';
import { lireEtatPhotoPublique, ROLES_PUBLIABLES } from '../../modele/photos-publiques';
import { CLES_A_GARDER } from '../../modele/comparaison-fiche';
import {
  legendeTropLongue,
  SOURCE_TROP_LONGUE,
  type AdmissionASaisir,
  type GenrePreuve,
  type Manque,
  type MediaAdmin,
  type NouvelleAdmin,
} from '../../modele/fiche-admin';
import { listes, niveauxConnus, typeConnu, type Valeur } from '../../modele/listes';
import { lireFormationsVues } from '../../modele/formations-rapides';
import {
  ErreurDecision,
  type CorrectionEcole,
  type CompteursRelais,
  type ContactDirection,
  type DecisionAcceptation,
  type DetailReleve,
  type DivisionVue,
  type ApercuSuppression,
  type EcoleVue,
  type EntreeCatalogue,
  type FormationSaisie,
  type InstitutionVue,
  type LotVu,
  type PhotoVue,
  type PortAdministration,
  type ProfilDuSite,
  type RapportImport,
  type RelaisVu,
  type ReleveAValider,
  type ReleveDecide,
  type ResultatCreation,
  type GainVu,
  type SoldeRelais,
  type VersementVu,
  type VueEnsemble,
} from '../../modele/ports';
import {
  decider,
  lire,
  lireListe,
  refusDuStockage,
  toutesLesLignes,
  traduire,
  type ErreurApi,
} from './erreurs';
import { creerGestesDesMessages } from './messages';

/** Le seau du stockage où vivent les photos des relevés (les chemins en base sont relatifs à lui). */
const SEAU_PHOTOS = 'releves';

/**
 * La position telle que l'API la rend (GeoJSON : `{ type: 'Point', coordinates: [lng, lat] }`),
 * ou null. Une forme inattendue se lit « pas de position connue », sans erreur.
 */
function lirePoint(valeur: unknown): Point | null {
  const coordonnees = (valeur as { coordinates?: unknown } | null)?.coordinates;
  if (!Array.isArray(coordonnees)) return null;
  const [longitude, latitude] = coordonnees as unknown[];
  return typeof latitude === 'number' && typeof longitude === 'number'
    ? { latitude, longitude }
    : null;
}

/** Une formation saisie, dans la forme que lit la base (`upsert_programs`). */
const versProgramme = (f: Omit<FormationSaisie, 'cycle'> & { cycle?: string }) => ({
  ...(f.cycle ? { cycle: f.cycle } : {}),
  title: f.titre,
  domain: f.domaine,
  bac_track: f.serie,
  diploma: f.diplome,
  rhythms: f.rythmes,
  // Ticket 205 (A11) : le détail d'une formation importée.
  ...(f.dureeAnnees != null ? { duration_years: f.dureeAnnees } : {}),
  ...(f.niveauDemande ? { admission_level: f.niveauDemande } : {}),
  ...(f.ditLe ? { declared_on: f.ditLe } : {}),
});

const versCorrections = (c: CorrectionEcole) => ({
  ...(c.nom !== undefined ? { sign_name: c.nom } : {}),
  ...(c.sigle !== undefined ? { acronym: c.sigle } : {}),
  // Ticket 236 : l'année complète l'école ; l'e-mail devient un contact privé du site.
  ...(c.anneeCreation !== undefined ? { founded_year: c.anneeCreation } : {}),
  ...(c.email ? { sign_email: c.email } : {}),
  ...(c.typeEcole !== undefined ? { school_kind: c.typeEcole } : {}),
  ...(c.niveaux !== undefined ? { levels: c.niveaux } : {}),
  ...(c.programme !== undefined ? { curriculum_note: c.programme } : {}),
  ...(c.repere !== undefined ? { landmark: c.repere } : {}),
  ...(c.numeroEnseigne !== undefined ? { sign_phone: c.numeroEnseigne } : {}),
});

const lireCorrections = (c: Record<string, unknown>): CorrectionEcole => ({
  ...(typeof c.sign_name === 'string' ? { nom: c.sign_name } : {}),
  ...('acronym' in c ? { sigle: c.acronym as string | null } : {}),
  ...(typeof c.school_kind === 'string' ? { typeEcole: typeConnu(c.school_kind) } : {}),
  ...(Array.isArray(c.levels) ? { niveaux: niveauxConnus(c.levels) } : {}),
  ...('curriculum_note' in c ? { programme: c.curriculum_note as string | null } : {}),
  ...('landmark' in c ? { repere: c.landmark as string | null } : {}),
  ...('sign_phone' in c ? { numeroEnseigne: c.sign_phone as string | null } : {}),
  ...(typeof c.founded_year === 'number' ? { anneeCreation: c.founded_year } : {}),
});

/** Une école à créer, dans la forme que lit la base (`create_catalog_entry`). */
const versEntree = (e: EntreeCatalogue) => ({
  ref: e.reference,
  name: e.nom,
  kind: e.genre,
  campuses: e.campus.map((c) => ({
    label: c.etiquette,
    division: c.division,
    neighbourhood: c.quartier,
    landmark: c.repere,
    sign_phone: c.numeroEnseigne,
    latitude: c.position?.latitude ?? null,
    longitude: c.position?.longitude ?? null,
    curriculum_note: c.programme,
    cycles: c.cycles.map((cy) =>
      cy.formations.length === 0
        ? cy.cycle
        : { cycle: cy.cycle, programs: cy.formations.map((f) => versProgramme(f)) },
    ),
  })),
});

interface LigneFile {
  id: string;
  received_at: string;
  kind: Valeur<'type_releve'>;
  sign_name: string;
  relay: string;
  batch: string | null;
  trial: boolean | null;
  outside_batch: boolean | null;
  in_open_zone: boolean | null;
  possible_duplicate: boolean;
  duplicate_answer: Valeur<'reponse_doublon'> | null;
  accuracy_m: number | null;
  photos: number;
  signboard_received: boolean;
  has_programs_hint: boolean;
  contact_received: boolean;
}

const versFile = (l: LigneFile): ReleveAValider => ({
  id: l.id,
  recuLe: l.received_at,
  type: l.kind,
  nomEnseigne: l.sign_name,
  relais: l.relay,
  lot: l.batch,
  essai: l.trial ?? false,
  horsLot: l.outside_batch,
  enZoneOuverte: l.in_open_zone,
  doublonPossible: l.possible_duplicate,
  reponseDoublon: l.duplicate_answer,
  precisionM: l.accuracy_m,
  photos: l.photos,
  enseigneRecue: l.signboard_received,
  indiceFormations: l.has_programs_hint,
  contactRecu: l.contact_received,
});

interface LigneDetail {
  id: string;
  acronym?: string | null;
  relay_note?: string | null;
  seen_equipment?: string[] | null;
  fence?: 'oui' | 'non' | null;
  duplicate_of_institution_id?: string | null;
  relay_id: string;
  received_at: string;
  taken_at: string;
  kind: Valeur<'type_releve'>;
  sign_name: string;
  position: unknown;
  accuracy_m: number | null;
  // Tels que la base les dit : une valeur que cette version ne connaît pas encore ne casse rien.
  levels: string[];
  school_kind: string;
  curriculum_note: string | null;
  observed_programs: string | null;
  programs_photographed: boolean;
  /** Les formations que le relais a cochées (liste vide pour une fiche d'avant le 09/11/2026). */
  observed_formations: unknown;
  landmark: string | null;
  sign_phone: string | null;
  direction_seen: Valeur<'direction_vue'> | null;
  come_back_note: string | null;
  duplicate_answer: Valeur<'reponse_doublon'> | null;
  corrects_submission_id: string | null;
  outside_batch: boolean | null;
  in_open_zone: boolean | null;
  division_id: string | null;
  possible_duplicate: boolean;
  contact_confirmed_at: string | null;
  contact_role: Valeur<'fonction_direction'> | null;
  trial_validated_at: string | null;
  campus_id: string | null;
  relais: { prenom: string } | null;
  lots: { nom: string; essai: boolean } | null;
  doublon: { id: string; label: string | null; institutions: { name: string } | null } | null;
  campus: {
    label: string | null;
    publication: Valeur<'publication'>;
    institutions: { name: string } | null;
    geo_divisions: { name: string } | null;
  } | null;
}

const COLONNES_DETAIL =
  'id, relay_id, received_at, taken_at, kind, sign_name, position, accuracy_m, levels, school_kind, curriculum_note, ' +
  'observed_programs, programs_photographed, observed_formations, landmark, sign_phone, direction_seen, come_back_note, ' +
  'duplicate_answer, corrects_submission_id, outside_batch, in_open_zone, division_id, possible_duplicate, contact_confirmed_at, ' +
  'contact_role, trial_validated_at, campus_id, acronym, relay_note, seen_equipment, fence, duplicate_of_institution_id, ' +
  'relais(prenom), lots(nom, essai), ' +
  'doublon:campuses!field_submissions_duplicate_of_campus_id_fkey(id, label, institutions(name)), ' +
  'campus:campuses!field_submissions_campus_id_fkey(label, publication, institutions(name), geo_divisions!campuses_division_id_fkey(name))';

interface LigneCampus {
  public_number?: number | null;
  campus_facts: LigneEquipement[];
  campus_fees: LigneFrais[];
  id: string;
  institution_id: string;
  label: string | null;
  neighbourhood: string | null;
  landmark: string | null;
  sign_phone: string | null;
  public_phone: string | null;
  public_phone_agreed_on: string | null;
  position: unknown;
  /** Ticket 201 (A35) : d'où vient la position (absent d'une ancienne réponse). */
  position_source?: 'relais' | 'ecole' | 'carte_en_ligne' | null;
  division_id: string | null;
  verification_state: Valeur<'etat_ecole'>;
  verified_on: string | null;
  publication: Valeur<'publication'>;
  origin: Valeur<'origin_kind'>;
  school_declared_on: string | null;
  curriculum_note: string | null;
  retired_at: string | null;
  trashed_at: string | null;
  retirement_reason: Valeur<'motif_retrait'> | null;
  retirement_note: string | null;
  replaced_by_campus_id: string | null;
  same_place_as_campus_id?: string | null;
  /** 29/11 : les horaires et les langues du site, avec qui les a dits et quand (absents d'une ancienne réponse). */
  shifts?: string[] | null;
  teaching_languages?: string[] | null;
  profile_declared_on?: string | null;
  profile_source?: 'ecole' | 'administration' | null;
  shifts_source?: 'ecole' | 'administration' | null;
  shifts_declared_on?: string | null;
  languages_source?: 'ecole' | 'administration' | null;
  languages_declared_on?: string | null;
  institutions: {
    name: string;
    kind: string;
    acronym?: string | null;
    founded_year?: number | null;
    website_url?: string | null;
    facebook_url?: string | null;
    institution_statements?: { body: string; stated_on: string } | { body: string; stated_on: string }[] | null;
  } | null;
  geo_divisions: { name: string } | null;
  missions: {
    relay_id: string;
    note: string | null;
    kind: Valeur<'mission_kind'>;
    status: Valeur<'mission_status'>;
    relais: { prenom: string } | null;
  }[];
  campus_cycles: {
    cycle: string;
    campus_programs: {
      id: string;
      title: string;
      /** Ticket 199 (A1) : le frais de dossier, son jour et le OUI de l'école. */
      application_fee_xaf?: number | null;
      application_fee_confirmed_on?: string | null;
      details_declared_on?: string | null;
    }[];
  }[];
  campus_accreditations?: LigneAgrement[];
  // Un lien « un pour un » (la clé du mot est celle de l'école) : l'API rend un objet, ou rien.
  campus_statements?: { body: string; stated_on: string } | { body: string; stated_on: string }[] | null;
  campus_enrollment_deadlines?: LigneDateInscription[];
  /** Lot 1 du site public (15/11) : les places annoncées et l'effectif des classes. */
  campus_openings?: LigneClasse<Valeur<'opening_state'>>[];
  campus_class_sizes?: LigneClasse<Valeur<'class_size_band'>>[];
}

/** Une ligne de `campus_openings` (`state`) ou de `campus_class_sizes` (`band`). */
interface LigneClasse<V extends string> {
  id: string;
  cycle: Valeur<'niveau'>;
  level_label: string | null;
  state?: V;
  band?: V;
  detail: string | null;
  said_on: string;
  expires_on?: string | null;
}

interface LigneAgrement {
  id: string;
  program_id: string | null;
  kind: AgrementEnregistre['genre'];
  custom_kind: string | null;
  reference: string;
  /** Ticket 205 (A22) : nulle pour un agrément cité par l'école, sans document vu. */
  issued_on: string | null;
  source_label: string;
  source_url: string | null;
  checked_on: string;
  /** M8 et M10 : la preuve ; absentes d'une base d'avant ces migrations. */
  evidence?: 'photo' | 'document_vu' | 'dit_ecole' | null;
  proof_photo_id?: string | null;
  proof_path?: string | null;
}

interface LigneDateInscription {
  id: string;
  school_year: string;
  deadline: string;
  declared_on: string;
}

const versAgrement = (a: LigneAgrement): AgrementEnregistre => ({
  id: a.id,
  formationId: a.program_id,
  genre: a.kind,
  precision: a.custom_kind,
  reference: a.reference,
  delivreLe: a.issued_on,
  sourceTexte: a.source_label,
  sourceLien: a.source_url,
  controleLe: a.checked_on,
  preuve: a.evidence ?? null,
  preuveDetail: a.evidence
    ? { genre: a.evidence, photoId: a.proof_photo_id ?? null, chemin: a.proof_path ?? null }
    : null,
});

type LigneMot = LigneCampus['campus_statements'];

/**
 * Le mot de la direction est celui de l'école depuis le 13/11 (`institution_statements`, choix C1) : `set_campus_statement`
 * l'écrit là et vide celui du site. Un ancien mot posé sur un site ne sert que si l'école n'en a pas (comme la vue publique).
 */
const versMot = (ecole: LigneMot, site: LigneMot): MotDirection | null => {
  const m = (Array.isArray(ecole) ? ecole[0] : ecole) ?? (Array.isArray(site) ? site[0] : site);
  return m ? { texte: m.body, ditLe: m.stated_on } : null;
};

// `geo_divisions!campuses_division_id_fkey` et non `geo_divisions` : depuis la table des anciennes adresses
// (`campus_former_addresses`, ticket 147), PostgREST voit deux chemins entre `campuses` et `geo_divisions` et répond « 300 »
// à un lien sans contrainte. Le contrat avec la base (`contrat-schema.test.ts`) le garde.
const COLONNES_CAMPUS =
  'id, public_number, institution_id, label, neighbourhood, landmark, sign_phone, public_phone, public_phone_agreed_on, position, position_source, division_id, verification_state, verified_on, ' +
  'publication, origin, school_declared_on, curriculum_note, retired_at, trashed_at, retirement_reason, retirement_note, replaced_by_campus_id, same_place_as_campus_id, ' +
  'shifts, teaching_languages, profile_declared_on, profile_source, shifts_source, shifts_declared_on, languages_source, languages_declared_on, ' +
  'institutions(name, kind, acronym, founded_year, website_url, facebook_url, institution_statements(body, stated_on)), geo_divisions!campuses_division_id_fkey(name), missions(relay_id, note, kind, status, relais(prenom)), ' +
  'campus_cycles(cycle, campus_programs(id, title, application_fee_xaf, application_fee_confirmed_on, details_declared_on)), campus_fees(*), campus_facts(*), campus_accreditations(*), campus_statements(*), campus_enrollment_deadlines(*), ' +
  'campus_openings(*), campus_class_sizes(*)';

/** La réponse de `campus_purge_preview`, lue avec tolérance : un champ qui manque vaut zéro, jamais une erreur. */
const lireApercuSuppression = (donnees: unknown): ApercuSuppression => {
  const d = (donnees ?? {}) as Record<string, unknown>;
  const nombre = (v: unknown) => (typeof v === 'number' ? v : 0);
  return {
    nom: typeof d['name'] === 'string' ? d['name'] : '',
    bloque: typeof d['blocked'] === 'string' ? d['blocked'] : null,
    fiches: nombre(d['submissions']),
    photos: nombre(d['photos']),
    contacts: nombre(d['contacts']),
  };
};

const lireChemins = (donnees: unknown): string[] => {
  const chemins = (donnees as { paths?: unknown } | null)?.paths;
  return Array.isArray(chemins) ? chemins.filter((c): c is string => typeof c === 'string') : [];
};

/** Lecture tolérante : une valeur qu'une version future ajouterait à une liste n'est pas montrée, jamais une erreur. */
const versProfilDuSite = (e: LigneCampus): ProfilDuSite => ({
  horaires: listes.study_shift.filter((h) => (e.shifts ?? []).includes(h)),
  langues: listes.teaching_language.filter((l) => (e.teaching_languages ?? []).includes(l)),
  source: e.profile_source ?? null,
  ditLe: e.profile_declared_on ?? null,
  provenance: {
    horaires:
      e.shifts_source && e.shifts_declared_on
        ? { source: e.shifts_source, ditLe: e.shifts_declared_on }
        : null,
    langues:
      e.languages_source && e.languages_declared_on
        ? { source: e.languages_source, ditLe: e.languages_declared_on }
        : null,
  },
});

const versEcole = (e: LigneCampus): EcoleVue => {
  const mission = e.missions.find((m) => m.status === 'open');
  const position = lirePoint(e.position);
  return {
    id: e.id,
    institutionId: e.institution_id,
    nom: e.institutions?.name ?? '',
    sigle: e.institutions?.acronym ?? null,
    anneeCreation: e.institutions?.founded_year ?? null,
    siteWeb: e.institutions?.website_url ?? null,
    facebook: e.institutions?.facebook_url ?? null,
    etiquette: e.label,
    numeroPublic: e.public_number ?? null,
    memeLieuQue: e.same_place_as_campus_id ?? null,
    quartier: e.neighbourhood,
    division: e.geo_divisions?.name ?? null,
    divisionId: e.division_id,
    publication: e.publication,
    origine: e.origin,
    declareeLe: e.school_declared_on,
    retrait:
      e.publication === 'retiree' && e.retirement_reason && e.retired_at
        ? {
            motif: e.retirement_reason,
            le: e.retired_at,
            note: e.retirement_note,
            remplaceePar: e.replaced_by_campus_id,
          }
        : null,
    corbeille: e.trashed_at ? { le: e.trashed_at } : null,
    aSituer: position === null,
    position,
    confiee: mission
      ? {
          relaisId: mission.relay_id,
          prenom: mission.relais?.prenom ?? '',
          note: mission.note,
          genre: mission.kind,
        }
      : null,
    typeEcole: typeConnu(e.institutions?.kind ?? 'non_indique'),
    niveaux: niveauxConnus(e.campus_cycles.map((c) => c.cycle)),
    programme: e.curriculum_note,
    repere: e.landmark,
    numeroEnseigne: e.sign_phone,
    sourcePosition: e.position_source ?? null,
    profil: versProfilDuSite(e),
    frais: dansLOrdreDeSaisie((e.campus_fees ?? []).map(versFrais)),
    fraisDeDossier: e.campus_cycles.flatMap((c) =>
      (c.campus_programs ?? []).flatMap((p) =>
        p.application_fee_xaf == null
          ? []
          : [
              {
                formationId: p.id,
                titre: p.title,
                montant: p.application_fee_xaf,
                ditLe: p.details_declared_on ?? null,
                confirmeLe: p.application_fee_confirmed_on ?? null,
              },
            ],
      ),
    ),
    places: (e.campus_openings ?? []).map((o) => ({
      id: o.id,
      cycle: o.cycle,
      classe: o.level_label,
      etat: o.state ?? 'autre',
      precision: o.detail,
      ditLe: o.said_on,
      finLe: o.expires_on ?? finDeLAnnonce(o.said_on),
    })),
    effectifs: (e.campus_class_sizes ?? []).map((t) => ({
      id: t.id,
      cycle: t.cycle,
      classe: t.level_label,
      tranche: t.band ?? 'autre',
      precision: t.detail,
      ditLe: t.said_on,
    })),
    equipements: (e.campus_facts ?? []).map(versEquipement),
    contactPublic: e.public_phone && e.public_phone_agreed_on ? { numero: e.public_phone, accordLe: e.public_phone_agreed_on } : null,
    formations: e.campus_cycles.reduce((n, c) => n + c.campus_programs.length, 0),
    filieres: e.campus_cycles.flatMap((c) => c.campus_programs.map((p) => ({ id: p.id, titre: p.title }))),
    agrements: (e.campus_accreditations ?? []).map(versAgrement),
    motDirection: versMot(e.institutions?.institution_statements, e.campus_statements),
    inscriptions: (e.campus_enrollment_deadlines ?? []).map((d) => ({
      id: d.id,
      anneeScolaire: d.school_year,
      limite: d.deadline,
      declareeLe: d.declared_on,
    })),
    verifieeLe: e.verified_on,
    etatVerification: e.verification_state,
  };
};

/** Un montant en francs CFA, tel que la base le rend (un entier), jamais un texte. */
const entier = (valeur: unknown): number => (typeof valeur === 'number' ? valeur : Number(valeur ?? 0));

/**
 * Une image d'école (29/11) : une règle de la table non respectée arrive en anglais (« new row for relation … violates
 * check constraint … ») ; elle se dit en français. Les autres refus gardent la phrase écrite par la base.
 */
function deciderImage(erreur: ErreurApi | null): void {
  const regle =
    erreur?.code === '23514'
      ? /violates check constraint "(\w+)"/.exec(erreur.message ?? '')?.[1]
      : undefined;
  if (regle === 'campus_media_caption_check') throw new ErreurDecision(legendeTropLongue());
  if (regle === 'campus_media_source_note_check') throw new ErreurDecision(SOURCE_TROP_LONGUE);
  if (regle) {
    throw new ErreurDecision(`La base refuse cette image : une règle n’est pas respectée (${regle}).`);
  }
  decider(erreur);
}

/**
 * Le port Administration branché sur Supabase. Les décisions passent par les fonctions de la base
 * (`accept_submission`…), qui vérifient le rôle elles-mêmes.
 *
 * Les noms de la base sont en anglais (`field_submissions`, `campuses`, `geo_divisions`…) : ce fichier est,
 * avec ses voisins, le seul à les connaître. Les ports et les écrans parlent français.
 */
export function creerPortAdministration(supabase: () => SupabaseClient): PortAdministration {
  return {
    ...creerGestesDesMessages(supabase),
    ...creerMandatsAdmin(supabase),
    ...creerRelectureVitrine(supabase),
    ...creerUtilisateursAdmin(supabase),
    async suisAdmin() {
      const { data, error } = await supabase().rpc('est_admin');
      traduire(error);
      return data === true;
    },

    // À valider ---------------------------------------------------------------------------------

    async relevesAValider() {
      const lignes = lireListe<LigneFile>(
        await supabase()
          .from('submissions_to_review')
          .select('*')
          .order('received_at', { ascending: true })
          .order('id'),
      );
      return lignes.map(versFile);
    },

    async detailReleve(id): Promise<DetailReleve> {
      const [detail, file] = await Promise.all([
        supabase().from('field_submissions').select(COLONNES_DETAIL).eq('id', id).single(),
        supabase().from('submissions_to_review').select('*').eq('id', id).maybeSingle(),
      ]);
      const r = lire(detail) as unknown as LigneDetail;
      const ligneFile = file.data as LigneFile | null;
      const revision = r.campus_id
        ? await supabase()
            .from('submission_reviews')
            .select('changes, reviewed_at, reviewed_by')
            .eq('submission_id', id)
            .maybeSingle()
        : null;
      if (revision?.error && !['42P01', 'PGRST205'].includes(revision.error.code ?? ''))
        decider(revision.error);
      const revue = revision?.data as {
        changes: Record<string, unknown>;
        reviewed_at: string;
        reviewed_by: string;
      } | null;

      // Une correction d'une fiche pas encore acceptée reprend la position, la division et le secteur de cette fiche (#89).
      let origine: OrigineDeLaCorrection | null = null;
      if (r.corrects_submission_id) {
        const lue = await supabase()
          .from('field_submissions')
          .select('campus_id, position, division_id, lots(nom)')
          .eq('id', r.corrects_submission_id)
          .maybeSingle();
        const o = lue.error
          ? null
          : (lue.data as {
              campus_id: string | null;
              position: unknown;
              division_id: string | null;
              lots: { nom: string } | null;
            } | null);
        if (o) {
          origine = {
            campusId: o.campus_id,
            position: lirePoint(o.position),
            divisionId: o.division_id,
            lot: o.lots?.nom ?? null,
          };
        }
      }
      const herite = heriterDeLOrigine(
        {
          type: r.kind,
          position: lirePoint(r.position),
          divisionId: r.division_id,
          lot: r.lots?.nom ?? null,
        },
        origine,
      );
      const nombrePhotos =
        ligneFile?.photos ??
        (await supabase()
          .from('field_submission_photos')
          .select('id', { count: 'exact', head: true })
          .eq('submission_id', id)).count ??
        0;
      return {
        id: r.id,
        revision: revue
          ? {
              valeurs: lireCorrections(revue.changes),
              le: revue.reviewed_at,
              auteur: revue.reviewed_by,
            }
          : null,
        relaisId: r.relay_id,
        // Ticket 236 : l'école que la fiche corrigée a créée ou complétée ; la correction la met à jour.
        campusCorrige: r.kind === 'correction' ? (origine?.campusId ?? null) : null,
        recuLe: r.received_at,
        prisLe: r.taken_at,
        type: r.kind,
        nomEnseigne: r.sign_name,
        relais: r.relais?.prenom ?? '',
        lot: herite.lot,
        essai: r.lots?.essai ?? false,
        horsLot: r.outside_batch,
        enZoneOuverte: r.in_open_zone,
        divisionId: herite.divisionId,
        corrigeUneFicheEnAttente: herite.corrigeUneFicheEnAttente,
        positionDeLaFicheDOrigine: herite.positionDeLaFicheDOrigine,
        lotDeLaFicheDOrigine: herite.lotDeLaFicheDOrigine,
        doublonPossible: r.possible_duplicate,
        reponseDoublon: r.duplicate_answer,
        precisionM: r.accuracy_m,
        photos: nombrePhotos,
        enseigneRecue: ligneFile?.signboard_received ?? nombrePhotos > 0,
        indiceFormations: r.observed_programs !== null || r.programs_photographed,
        contactRecu: ligneFile?.contact_received ?? false,
        position: herite.position,
        niveaux: niveauxConnus(r.levels),
        typeEcole: typeConnu(r.school_kind),
        programme: r.curriculum_note,
        programmesVus: r.observed_programs,
        programmesEnPhoto: r.programs_photographed,
        formationsVues: lireFormationsVues(r.observed_formations, r.levels),
        repere: r.landmark,
        numeroEnseigne: r.sign_phone,
        direction: r.direction_seen,
        repasser: r.come_back_note,
        sigle: r.acronym ?? null,
        remarque: r.relay_note ?? null,
        vusSurPlace: (r.seen_equipment ?? []).filter((k): k is Valeur<'equipment_key'> =>
          (listes.equipment_key as readonly string[]).includes(k),
        ),
        cloture: r.fence ?? null,
        autreSiteDe: r.duplicate_of_institution_id ?? null,
        doublonDe: r.doublon
          ? {
              id: r.doublon.id,
              nom: [r.doublon.institutions?.name, r.doublon.label].filter(Boolean).join(' — '),
            }
          : null,
        corrigeReleveId: r.corrects_submission_id,
        contactConfirmeLe: r.contact_confirmed_at,
        contactFonction: r.contact_role,
        essaiValideLe: r.trial_validated_at,
        campusId: r.campus_id,
        campusNom: r.campus
          ? [r.campus.institutions?.name, r.campus.label].filter(Boolean).join(' — ')
          : null,
        divisionNom: r.campus?.geo_divisions?.name ?? null,
        campusPublie: r.campus?.publication === 'publiee',
      };
    },

    async photosReleve(id): Promise<PhotoVue[]> {
      const lignes = lireListe<{
        id: string;
        role: Valeur<'photo_role'>;
        storage_path: string;
        bytes: number;
        width: number | null;
        height: number | null;
        taken_at: string | null;
        child_free_checked_at: string | null;
        shows: ('signboard' | 'entrance' | 'building')[] | null;
      }>(
        await supabase()
          .from('field_submission_photos')
          .select('id, role, storage_path, bytes, width, height, taken_at, child_free_checked_at, shows')
          .eq('submission_id', id)
          .order('received_at')
          .order('id'),
      );
      if (lignes.length === 0) return [];
      // Une adresse temporaire par photo (une heure) : le seau est privé, rien n'est jamais public d'office.
      const { data: adresses } = await supabase()
        .storage.from(SEAU_PHOTOS)
        .createSignedUrls(
          lignes.map((l) => l.storage_path),
          3600,
        );
      const parChemin = new Map((adresses ?? []).map((a) => [a.path, a.signedUrl]));
      return lignes.map((l) => ({
        id: l.id,
        role: l.role,
        adresse: parChemin.get(l.storage_path) ?? null,
        octets: l.bytes,
        largeur: l.width,
        hauteur: l.height,
        prisLe: l.taken_at,
        publiable: l.child_free_checked_at !== null,
        onYVoit: l.shows ?? null,
      }));
    },

    async photosEcole(id): Promise<PhotoVue[]> {
      const releves=await toutesLesLignes<{id:string}>((de,a)=>supabase().from('field_submissions').select('id').eq('campus_id',id).eq('status','accepte').order('id').range(de,a));
      if(!releves.length) return [];
      const lignes=await toutesLesLignes<{id:string;role:Valeur<'photo_role'>;storage_path:string;bytes:number;width:number|null;height:number|null;taken_at:string|null;child_free_checked_at:string|null;is_public:boolean}>((de,a)=>supabase().from('field_submission_photos').select('id,role,storage_path,bytes,width,height,taken_at,child_free_checked_at,is_public').in('submission_id',releves.map(r=>r.id)).in('role',[...ROLES_PUBLIABLES]).order('received_at').order('id').range(de,a));
      if(!lignes.length) return [];
      const {data:urls}=await supabase().storage.from(SEAU_PHOTOS).createSignedUrls(lignes.map(l=>l.storage_path),3600);
      const adresses=new Map((urls??[]).map(a=>[a.path,a.signedUrl]));
      return lignes.map(l=>({id:l.id,role:l.role,adresse:adresses.get(l.storage_path)??null,octets:l.bytes,largeur:l.width,hauteur:l.height,prisLe:l.taken_at,publiable:l.child_free_checked_at!==null,publique:l.is_public}));
    },
    async photosDeTravail(id): Promise<PhotoVue[]> {
      const releves = await toutesLesLignes<{ id: string }>((de, a) =>
        supabase().from('field_submissions').select('id').eq('campus_id', id).eq('status', 'accepte').order('id').range(de, a),
      );
      if (!releves.length) return [];
      const lignes = await toutesLesLignes<{
        id: string;
        role: Valeur<'photo_role'>;
        storage_path: string;
        bytes: number;
        width: number | null;
        height: number | null;
        taken_at: string | null;
      }>((de, a) =>
        supabase()
          .from('field_submission_photos')
          .select('id,role,storage_path,bytes,width,height,taken_at')
          .in('submission_id', releves.map((r) => r.id))
          .in('role', ['brochure', 'programs_board', 'enrollment_poster'])
          .order('received_at')
          .order('id')
          .range(de, a),
      );
      if (!lignes.length) return [];
      const { data: urls } = await supabase().storage.from(SEAU_PHOTOS).createSignedUrls(lignes.map((l) => l.storage_path), 3600);
      const adresses = new Map((urls ?? []).map((u) => [u.path, u.signedUrl]));
      return lignes.map((l) => ({
        id: l.id,
        role: l.role,
        adresse: adresses.get(l.storage_path) ?? null,
        octets: l.bytes,
        largeur: l.width,
        hauteur: l.height,
        prisLe: l.taken_at,
        publiable: false,
        publique: false,
      }));
    },
    async etatPhotoPublique(ecoleId) {
      const { data, error } = await supabase().rpc('campus_public_photo_state', { p_campus: ecoleId });
      decider(error);
      return lireEtatPhotoPublique(data);
    },
    async choisirPhotoPublique(ecoleId,photoId,confirme) {
      // `photoId` nul = retrait explicite : la base écrit un choix nul qui bloque aussi le repli automatique.
      const {error}=await supabase().rpc('set_campus_public_photo',{p_campus:ecoleId,p_photo:photoId,p_confirmed:confirme});
      decider(error);
    },

    async contactsReleve(id): Promise<ContactDirection[]> {
      // Les personnes restent attachées à la fiche qui les a reçues : celles d'une fiche qu'on corrige se lisent sur sa
      // correction, que le relais les ait redonnées ou non (ticket #94). On remonte la chaîne des fiches corrigées, sans
      // jamais boucler ; une lecture de la fiche d'avant qui échoue arrête la chaîne : le détail s'affiche quand même.
      const vus = new Set<string>();
      let courant: string | null = id;
      while (courant !== null && !vus.has(courant)) {
        vus.add(courant);
        const lignes = lireListe<{
          // Une base d'avant le ticket #96 ne rend ni identifiant, ni précision, ni source.
          id?: string;
          role: Valeur<'fonction_direction'> | null;
          role_detail?: string | null;
          name: string | null;
          whatsapp: string | null;
          contact_agreement: boolean;
          agreement_at: string | null;
          said_note: string | null;
          received_at: string;
          source?: 'relais' | 'administration';
        }>(await supabase().rpc('contact_of_submission', { p_submission: courant }));
        if (lignes.length > 0) {
          const fiche = courant;
          return lignes.map((c) => ({
            id: c.id ?? fiche,
            fonction: c.role,
            precisionFonction: c.role_detail ?? null,
            source: c.source ?? 'relais',
            nom: c.name,
            whatsapp: c.whatsapp,
            accord: c.contact_agreement,
            accordLe: c.agreement_at,
            note: c.said_note,
            recuLe: c.received_at,
            releveId: fiche,
          }));
        }
        const parent: { data: unknown; error: unknown } = await supabase()
          .from('field_submissions')
          .select('corrects_submission_id')
          .eq('id', courant)
          .maybeSingle();
        const ligne = parent.data as { corrects_submission_id: string | null } | null;
        courant = parent.error ? null : (ligne?.corrects_submission_id ?? null);
      }
      return [];
    },

    async contactsDeLEcole(ecoleId) {
      const lignes = lireListe<{
        id: string;
        role: Valeur<'fonction_direction'> | null;
        role_detail: string | null;
        name: string | null;
        whatsapp: string | null;
        contact_agreement: boolean;
        agreement_at: string | null;
        said_note: string | null;
        received_at: string;
        source: 'relais' | 'administration';
        submission_id: string | null;
        submission_taken_at: string | null;
        relay_first_name: string | null;
        kind?: 'personne' | 'numero_ecole' | 'email_ecole';
        read_on?: LuSur | null;
        illegible?: boolean;
        email?: string | null;
      }>(await supabase().rpc('contacts_of_campus', { p_campus: ecoleId }));
      return lignes.map((c) => ({
        id: c.id,
        fonction: c.role,
        precisionFonction: c.role_detail,
        source: c.source,
        nom: c.name,
        whatsapp: c.whatsapp,
        accord: c.contact_agreement,
        accordLe: c.agreement_at,
        note: c.said_note,
        recuLe: c.received_at,
        releveId: c.submission_id,
        releveLe: c.submission_taken_at,
        relais: c.relay_first_name,
        genre: c.kind ?? 'personne',
        luSur: c.read_on ?? null,
        illisible: c.illegible ?? false,
        // Ticket 236 : seul le contact « e-mail de l'école » en porte un.
        ...(c.email ? { email: c.email } : {}),
      }));
    },

    // Ticket 236.
    async ajouterEmailEcole(ecoleId, email, luSur) {
      const { data, error } = await supabase().rpc('add_school_email', {
        p_campus: ecoleId,
        p_email: email,
        p_read_on: luSur,
      });
      decider(error);
      return data as string;
    },

    // Ticket 205 (A8, A19).
    async ajouterNumeroEcole(ecoleId, n) {
      const { data, error } = await supabase().rpc('add_school_number', {
        p_campus: ecoleId,
        p_number: n.numero,
        p_read_on: n.luSur,
        p_illegible: n.illisible,
        p_note: n.lecture,
      });
      decider(error);
      return data as string;
    },

    async ajouterContactEcole(ecoleId, contact) {
      const { data, error } = await supabase().rpc('add_campus_contact', {
        p_campus: ecoleId,
        p_role: contact.fonction,
        p_role_detail: contact.precisionFonction,
        p_name: contact.nom,
        p_whatsapp: contact.whatsapp,
        p_agreement: contact.accord,
        p_note: contact.note,
      });
      decider(error);
      return data as string;
    },

    async ajouterContact(releveId, contact) {
      const { data, error } = await supabase().rpc('add_contact', {
        p_submission: releveId,
        p_role: contact.fonction,
        p_role_detail: contact.precisionFonction,
        p_name: contact.nom,
        p_whatsapp: contact.whatsapp,
        p_agreement: contact.accord,
        p_agreement_at: null,
        p_note: contact.note,
      });
      decider(error);
      return data as string;
    },

    async corrigerContact(contactId, contact) {
      const { error } = await supabase().rpc('update_contact', {
        p_contact: contactId,
        p_role: contact.fonction,
        p_role_detail: contact.precisionFonction,
        p_name: contact.nom,
        p_whatsapp: contact.whatsapp,
        p_agreement: contact.accord,
        p_agreement_at: null,
        p_note: contact.note,
      });
      decider(error);
    },

    async accepter(id, decision: DecisionAcceptation = {}) {
      // Ticket 236 : les valeurs actuelles à garder partent avec les corrections (`keep`).
      const garder = (decision.garder ?? []).map((champ) => CLES_A_GARDER[champ]);
      const corrections = {
        ...versCorrections(decision.corrections ?? {}),
        ...(garder.length > 0 ? { keep: garder } : {}),
      };
      const avecCorrections = Object.keys(corrections).length > 0;
      const position = decision.position ?? null;
      const faits = decision.faits ?? [];
      const { data, error } =
        avecCorrections || position !== null || faits.length > 0
        ? await supabase().rpc('accept_reviewed_submission', {
            p_submission: id,
            p_mode: decision.mode ?? null,
            p_campus: decision.campusId ?? null,
            p_institution: decision.institutionId ?? null,
            p_label: decision.etiquette ?? null,
            p_programs: (decision.formations ?? []).map((f) => versProgramme(f)),
            p_division: decision.divisionId ?? null,
            p_changes: corrections,
            // Les deux valeurs ne partent que pour une position saisie : l'appel sans position reste celui d'avant.
            ...(position ? { p_latitude: position.latitude, p_longitude: position.longitude } : {}),
            // v2 (13/11) : les équipements du bonus gardés par l'administration, écrits comme faits du terrain.
            ...(faits.length > 0
              ? { p_facts: faits.map((f) => ({ key: f.cle, value: f.etat })) }
              : {}),
          })
        : await supabase().rpc('accept_submission', {
            p_submission: id,
            p_mode: decision.mode ?? null,
            p_campus: decision.campusId ?? null,
            p_institution: decision.institutionId ?? null,
            p_label: decision.etiquette ?? null,
            p_programs: (decision.formations ?? []).map((f) => versProgramme(f)),
            p_division: decision.divisionId ?? null,
          });
      decider(error);
      const campus = data as string;
      // Lot G : « Même lieu » se note sur la nouvelle école, juste après sa création.
      if (decision.memeLieuQue) {
        const meme = await supabase().rpc('set_campus_same_place', {
          p_campus: campus,
          p_other: decision.memeLieuQue,
        });
        if (meme.error)
          throw new ErreurDecision(
            'L’école est créée, mais « Même lieu » ne s’est pas enregistré : note-le dans sa fiche.',
          );
      }
      return campus;
    },

    async definirMemeLieu(campusId, autreId) {
      const { error } = await supabase().rpc('set_campus_same_place', {
        p_campus: campusId,
        p_other: autreId,
      });
      decider(error);
    },

    async demanderCorrection(id, motif, message) {
      const { error } = await supabase().rpc('request_correction', {
        p_submission: id,
        p_reason: motif,
        p_message: message,
      });
      decider(error);
    },

    async refuser(id, motif, message) {
      const { error } = await supabase().rpc('refuse_submission', {
        p_submission: id,
        p_reason: motif,
        p_message: message,
      });
      decider(error);
    },

    async confirmerContact(id, fonction) {
      const { error } = await supabase().rpc('confirm_contact', {
        p_submission: id,
        p_role: fonction,
      });
      decider(error);
    },

    async validerEssai(id) {
      const { error } = await supabase().rpc('validate_trial_submission', { p_submission: id });
      decider(error);
    },

    async relevesDecides(): Promise<ReleveDecide[]> {
      const lignes = lireListe<{
        id: string;
        sign_name: string;
        kind: Valeur<'type_releve'>;
        status: Valeur<'statut_releve'>;
        decided_at: string | null;
        reason: Valeur<'motif_decision'> | null;
        message_to_relay: string | null;
        relais: { prenom: string } | null;
        lots: { nom: string } | null;
      }>(
        await supabase()
          .from('field_submissions')
          .select(
            'id, sign_name, kind, status, decided_at, reason, message_to_relay, relais(prenom), lots(nom)',
          )
          .neq('status', 'a_valider')
          .order('decided_at', { ascending: false, nullsFirst: false })
          .order('id')
          .limit(200),
      );
      return lignes.map((r) => ({
        id: r.id,
        nomEnseigne: r.sign_name,
        relais: r.relais?.prenom ?? '',
        lot: r.lots?.nom ?? null,
        type: r.kind,
        statut: r.status,
        decideLe: r.decided_at,
        motif: r.reason,
        messageAuRelais: r.message_to_relay,
      }));
    },

    async effacerContact(contactId, note) {
      const { error } = await supabase().rpc('erase_contact_person', {
        p_contact: contactId,
        p_note: note,
      });
      decider(error);
    },

    async effacerPhoto(photoId, note) {
      // Le fichier d'abord, puis la ligne : si le fichier part et que la ligne reste (réseau coupé), on recommence ;
      // l'inverse laisserait un fichier sans trace, et ce serait l'effacement demandé qui échouerait en silence.
      const ligne = lire(
        await supabase()
          .from('field_submission_photos')
          .select('storage_path')
          .eq('id', photoId)
          .single(),
      ) as unknown as { storage_path: string };
      const { error: erreurFichier } = await supabase()
        .storage.from(SEAU_PHOTOS)
        .remove([ligne.storage_path]);
      decider(erreurFichier ? { message: erreurFichier.message, statusCode: '500' } : null);
      const { error } = await supabase().rpc('erase_photo', { p_photo: photoId, p_note: note });
      decider(error);
    },

    async marquerPhotoPubliable(photoId, publiable) {
      // « Publiable » : l'administration a regardé la photo (pas d'enfant, ni nom ni numéro de personne). La mise en
      // ligne d'une photo est un autre geste : ici elle reste privée.
      const { data, error } = await supabase()
        .from('field_submission_photos')
        .update({
          child_free_checked_at: publiable ? new Date().toISOString() : null,
          is_public: false,
        })
        .eq('id', photoId)
        .select('id');
      decider(error);
      if (!data || data.length === 0) throw new ErreurDecision('Photo introuvable.');
    },

    // Relais, lots, zones ----------------------------------------------------------------------------

    async relais(): Promise<RelaisVu[]> {
      const [relais, compteurs] = await Promise.all([
        supabase()
          .from('relais')
          .select('id, prenom, statut, lot_id, cree_le, active_le')
          .order('cree_le', { ascending: false })
          .order('id'),
        supabase()
          .from('relay_counters')
          .select(
            'relay_id, sent, to_review, to_correct, accepted, refused, contacts_confirmed, sent_week, slow_position_week',
          ),
      ]);
      // Les adresses (partie privée). Une base pas encore à jour n'a pas la fonction : la liste se lit quand même.
      const adresses = new Map<string, string>();
      try {
        const lues = await supabase().rpc('relay_identities');
        for (const a of lireListe<{ relay_id: string; email: string }>(lues)) {
          adresses.set(a.relay_id, a.email);
        }
      } catch {
        // Sans adresse : l'écran dit seulement le prénom, comme avant.
      }
      const parRelais = new Map<string, CompteursRelais>();
      for (const c of lireListe<{
        relay_id: string;
        sent: number;
        to_review: number;
        to_correct: number;
        accepted: number;
        refused: number;
        contacts_confirmed: number;
        sent_week?: number;
        slow_position_week?: number;
      }>(compteurs)) {
        parRelais.set(c.relay_id, {
          envoyees: c.sent,
          aValider: c.to_review,
          aCorriger: c.to_correct,
          acceptees: c.accepted,
          refusees: c.refused,
          contactsConfirmes: c.contacts_confirmed,
          envoyeesSemaine: c.sent_week ?? 0,
          positionLenteSemaine: c.slow_position_week ?? 0,
        });
      }
      return lireListe<{
        id: string;
        prenom: string;
        statut: Valeur<'statut_relais'>;
        lot_id: string | null;
        cree_le: string;
        active_le: string | null;
      }>(relais).map((r) => {
        const compteurs = parRelais.get(r.id) ?? {
          envoyees: 0,
          aValider: 0,
          aCorriger: 0,
          acceptees: 0,
          refusees: 0,
          contactsConfirmes: 0,
          envoyeesSemaine: 0,
          positionLenteSemaine: 0,
        };
        return {
          id: r.id,
          prenom: r.prenom,
          email: adresses.get(r.id) ?? null,
          statut: r.statut,
          lotId: r.lot_id,
          creeLe: r.cree_le,
          activeLe: r.active_le,
          fiches: compteurs.envoyees,
          compteurs,
        };
      });
    },

    async erreursRecentes(depuis: string | null, relaisId?: string): Promise<LigneJournal[]> {
      const lignes = await toutesLesLignes<{
        id: string;
        survenue_le: string;
        ecran: string | null;
        code: string;
        detail: string | null;
        version_app: string | null;
        appareil: string | null;
        relais: { prenom: string } | null;
      }>((de, a) => {
        let requete = supabase()
          .from('erreurs')
          .select('id, survenue_le, ecran, code, detail, version_app, appareil, relais(prenom)')
          .order('survenue_le', { ascending: false })
          .order('id');
        if (depuis !== null) requete = requete.gte('survenue_le', depuis);
        if (relaisId !== undefined) requete = requete.eq('relais_id', relaisId);
        return requete.range(de, a);
      });
      return lignes.map((l) => ({
        id: l.id,
        relaisPrenom: l.relais?.prenom || '[sans prénom]',
        survenueLe: l.survenue_le,
        ecran: l.ecran,
        code: l.code,
        detail: l.detail,
        versionApp: l.version_app,
        appareil: l.appareil,
      }));
    },

    async ecolesPretes() {
      const { count, error } = await supabase()
        .from('campuses')
        .select('id', { count: 'exact', head: true })
        .eq('publication', 'prete');
      traduire(error);
      return count ?? 0;
    },

    async vueEnsemble(jours = 14): Promise<VueEnsemble> {
      const reponse = await supabase().rpc('admin_overview', { p_days: jours });
      // Le code arrive avant `supabase db push` : la page d'arrivée de l'administration le dit, au lieu d'une erreur muette.
      if (reponse.error && (reponse.error.code === 'PGRST202' || reponse.error.code === '42883')) {
        throw new ErreurDecision(
          'La vue d’ensemble demande une mise à jour de la base : lance « supabase db push », puis recharge la page.',
        );
      }
      if (reponse.error) traduire(reponse.error);
      return lireVueEnsemble(reponse.data);
    },

    async lots(): Promise<LotVu[]> {
      const lignes = lireListe<{
        id: string;
        nom: string;
        essai: boolean;
        a_rendre_le: string | null;
        rendu_le: string | null;
        geo_division_id: string;
        geo_divisions: { name: string; path: string } | null;
      }>(
        await supabase()
          .from('lots')
          .select('id, nom, essai, a_rendre_le, rendu_le, geo_division_id, geo_divisions(name, path)')
          .order('essai')
          .order('nom'),
      );
      return lignes.map((l) => ({
        id: l.id,
        nom: l.nom,
        essai: l.essai,
        aRendreLe: l.a_rendre_le,
        renduLe: l.rendu_le,
        divisionId: l.geo_division_id,
        divisionNom: l.geo_divisions?.name ?? '',
        divisionChemin: l.geo_divisions?.path ?? '',
      }));
    },

    async creerLot(nom, divisionId, aRendreLe, essai) {
      const { data, error } = await supabase().rpc('create_lot', {
        p_name: nom,
        p_division: divisionId,
        p_due: aRendreLe,
        p_trial: essai,
      });
      // Un nom de lot déjà pris (23505) ou une division interdite (22023) : la base le dit en français.
      decider(error);
      return data as string;
    },

    async marquerLotRendu(lotId, rendu) {
      const { error } = await supabase().rpc('mark_batch_returned', {
        p_batch: lotId,
        p_returned: rendu,
      });
      decider(error);
    },

    async activerRelais(relaisId, lotId) {
      const { error } = await supabase().rpc('activer_relais', { relais: relaisId, lot: lotId });
      decider(error);
    },

    async suspendreRelais(relaisId) {
      const { data, error } = await supabase()
        .from('relais')
        .update({ statut: 'suspendu' })
        .eq('id', relaisId)
        .select('id');
      decider(error);
      if (!data || data.length === 0) throw new Error('Relais introuvable.');
    },

    async divisions(): Promise<DivisionVue[]> {
      const [divisions, stats] = await Promise.all([
        toutesLesLignes<{
          id: string;
          parent_id: string | null;
          level: number;
          kind: Valeur<'geo_kind'>;
          name: string;
          aliases: string[] | null;
          slug: string;
          path: string;
          open_for_fieldwork: boolean;
          public_status?: 'actif' | 'programme' | null;
        }>((de, a) =>
          supabase()
            .from('geo_divisions')
            .select(
              'id, parent_id, level, kind, name, aliases, slug, path, open_for_fieldwork, public_status',
            )
            .order('path')
            .range(de, a),
        ),
        toutesLesLignes<{
          division_id: string;
          path: string;
          campuses: number;
          published: number;
          from_field: number;
          from_admin: number;
          from_import: number;
        }>((de, a) =>
          supabase()
            .from('division_stats')
            .select('division_id, path, campuses, published, from_field, from_admin, from_import')
            .order('path')
            .range(de, a),
        ),
      ]);
      // Ce que contient une division, c'est elle et tout ce qui est dessous.
      return divisions.map((d) => {
        const dessous = stats.filter((s) => s.path === d.path || s.path.startsWith(`${d.path}.`));
        const somme = (cle: 'campuses' | 'published' | 'from_field' | 'from_admin' | 'from_import') =>
          dessous.reduce((n, s) => n + s[cle], 0);
        return {
          id: d.id,
          parentId: d.parent_id,
          niveau: d.level,
          genre: d.kind,
          nom: d.name,
          aliases: d.aliases ?? [],
          slug: d.slug,
          chemin: d.path,
          ouverte: d.open_for_fieldwork,
          deploiement: d.public_status ?? null,
          ecoles: somme('campuses'),
          publiees: somme('published'),
          relevees: somme('from_field'),
          ajoutees: somme('from_admin'),
          importees: somme('from_import'),
        };
      });
    },

    async ouvrirZone(divisionId, ouverte) {
      const { error } = await supabase().rpc('set_division_open', {
        p_division: divisionId,
        p_open: ouverte,
      });
      decider(error);
    },

    async etatPublicZone(divisionId, etat) {
      const { error } = await supabase().rpc('set_division_public_status', {
        p_division: divisionId,
        p_status: etat,
      });
      decider(error);
    },

    async ajouterDivision(parentId, genre, nom, adresse) {
      const parent = lire(
        await supabase().from('geo_divisions').select('level').eq('id', parentId).single(),
      ) as unknown as { level: number };
      const { data, error } = await supabase()
        .from('geo_divisions')
        .insert({
          parent_id: parentId,
          level: parent.level + 1,
          kind: genre,
          name: nom.trim(),
          slug: adresse.trim(),
        })
        .select('id')
        .single();
      // Un nom ou une adresse déjà pris sous ce parent (23505), un genre qui ne va pas à ce niveau (23514).
      if (error?.code === '23514') {
        throw new ErreurDecision(
          'La base refuse cette division : vérifie le genre (un quartier est sous un arrondissement) et l’adresse (lettres minuscules, chiffres et tirets).',
        );
      }
      decider(error);
      return (data as { id: string }).id;
    },

    async renommerDivision(divisionId, nom, aliases) {
      const { error } = await supabase().rpc('rename_division', {
        p_division: divisionId,
        p_name: nom,
        p_aliases: aliases,
      });
      decider(error);
    },

    async supprimerDivision(divisionId) {
      const { error } = await supabase().rpc('delete_division', { p_division: divisionId });
      decider(error);
    },

    // Écoles -------------------------------------------------------------------------------------------

    async domaines() {
      const lignes = lireListe<{ slug: string; name: string; sort_order: number }>(
        await supabase().from('education_domains').select('slug, name, sort_order').order('sort_order').order('id'),
      );
      return lignes.map((l) => ({ slug: l.slug, nom: l.name, ordre: l.sort_order }));
    },

    async ecoles(): Promise<EcoleVue[]> {
      const lignes = await toutesLesLignes<LigneCampus>((de, a) =>
        supabase().from('campuses').select(COLONNES_CAMPUS).order('id').range(de, a),
      );
      return lignes
        .map(versEcole)
        .sort((x, y) => x.nom.localeCompare(y.nom, 'fr') || (x.etiquette ?? '').localeCompare(y.etiquette ?? '', 'fr'));
    },

    async nouvellesDeLEcole(ecoleId) {
      const { data, error } = await supabase()
        .from('campus_posts')
        .select('id, kind, title, body, published_on, provided_by_school, state')
        .eq('campus_id', ecoleId)
        .order('published_on', { ascending: false });
      decider(error);
      return ((data ?? []) as {
        id: string;
        kind: NouvelleAdmin['genre'];
        title: string;
        body: string;
        published_on: string;
        provided_by_school: boolean;
        state: NouvelleAdmin['etat'];
      }[]).map((p) => ({
        id: p.id,
        genre: p.kind,
        titre: p.title,
        texte: p.body,
        publieeLe: p.published_on,
        fournieParLEcole: p.provided_by_school,
        etat: p.state,
      }));
    },
    async publierNouvelle(ecoleId, n) {
      const { data, error } = await supabase().rpc('set_campus_post', {
        p_campus: ecoleId,
        p_post: null,
        p_kind: n.genre,
        p_title: n.titre.trim(),
        p_body: n.texte.trim(),
        p_media: null,
        p_published_on: n.publieeLe,
        p_provided_by_school: n.fournieParLEcole,
        p_role: n.accord?.qui ?? null,
        p_channel: n.accord?.canal ?? null,
        p_agreed_on: n.accord?.le ?? null,
      });
      decider(error);
      return data as string;
    },
    async retirerNouvelle(id) {
      const { error } = await supabase().rpc('withdraw_campus_post', { p_post: id });
      decider(error);
    },
    async admissionDeLEcole(ecoleId) {
      const { data, error } = await supabase()
        .from('campus_admissions')
        .select('school_year, documents, where_to_apply, on_site_only, declared_on')
        .eq('campus_id', ecoleId)
        .order('school_year', { ascending: false })
        .limit(1);
      decider(error);
      const a = ((data ?? []) as {
        school_year: string;
        documents: string[];
        where_to_apply: string | null;
        on_site_only: boolean;
        declared_on: string;
      }[])[0];
      if (!a) return null;
      const { data: etapes, error: e2 } = await supabase()
        .from('campus_admission_steps')
        .select('step, starts_on, ends_on, label')
        .eq('campus_id', ecoleId)
        .eq('school_year', a.school_year)
        .order('starts_on');
      decider(e2);
      return {
        anneeScolaire: a.school_year,
        pieces: a.documents ?? [],
        ouDeposer: a.where_to_apply,
        surPlaceSeulement: a.on_site_only,
        declareeLe: a.declared_on,
        etapes: ((etapes ?? []) as { step: AdmissionASaisir['etapes'][number]['etape']; starts_on: string; ends_on: string | null; label?: string | null }[]).map(
          (x) => ({ etape: x.step, debut: x.starts_on, fin: x.ends_on, libelle: x.label ?? null }),
        ),
      };
    },
    async enregistrerAdmission(ecoleId, a) {
      const { error } = await supabase().rpc('set_campus_admission', {
        p_campus: ecoleId,
        p_school_year: a.anneeScolaire.trim(),
        p_documents: a.pieces,
        p_where_to_apply: a.ouDeposer,
        p_on_site_only: a.surPlaceSeulement,
        p_declared_on: a.declareeLe,
        // Ticket 205 (A25) : une rentrée de plus garde son libellé.
        p_steps: a.etapes.map((x) => ({
          step: x.etape,
          starts_on: x.debut,
          ends_on: x.fin,
          ...(x.libelle?.trim() ? { label: x.libelle.trim() } : {}),
        })),
      });
      decider(error);
    },
    async rattacherSite(campusId, institutionId) {
      const { data, error } = await supabase().rpc('attach_campus_to_institution', {
        p_campus: campusId,
        p_institution: institutionId,
      });
      decider(error);
      return { ancienneSupprimee: Boolean((data as { deleted_institution?: string | null } | null)?.deleted_institution) };
    },

    async institutions(): Promise<InstitutionVue[]> {
      const lignes = await toutesLesLignes<{
        id: string;
        name: string;
        kind: string;
        campuses: {
          id: string;
          label: string | null;
          publication: Valeur<'publication'>;
          geo_divisions: { name: string } | null;
        }[];
      }>((de, a) =>
        supabase()
          .from('institutions')
          .select(
            'id, name, kind, campuses(id, label, publication, geo_divisions!campuses_division_id_fkey(name))',
          )
          .order('id')
          .range(de, a),
      );
      return lignes
        .map((i) => ({
          id: i.id,
          nom: i.name,
          genre: typeConnu(i.kind),
          campus: i.campuses.map((c) => ({
            id: c.id,
            etiquette: c.label,
            division: c.geo_divisions?.name ?? null,
            publication: c.publication,
          })),
        }))
        .sort((x, y) => x.nom.localeCompare(y.nom, 'fr'));
    },

    async creerEcole(entree, declaration): Promise<ResultatCreation> {
      const { data, error } = declaration
        ? await supabase().rpc('create_school_declaration', { p_entry: versEntree(entree), p_declared_on: declaration.declareeLe, p_confirmed: declaration.confirmee })
        : await supabase().rpc('create_catalog_entry', { p_entry: versEntree(entree), p_origin: 'admin' });
      decider(error);
      const r = data as {
        status: 'created' | 'exists';
        institution_id?: string;
        campus_ids?: string[];
        message?: string;
      };
      return {
        statut: r.status === 'created' ? 'creee' : 'existe',
        institutionId: r.institution_id ?? null,
        campusIds: r.campus_ids ?? [],
        message: r.message ?? null,
      };
    },

    async importerEcoles(entrees, simulation): Promise<RapportImport> {
      const { data, error } = await supabase().rpc('import_catalog', {
        p_entries: entrees.map(versEntree),
        p_dry_run: simulation,
        p_origin: 'import',
      });
      decider(error);
      const r = data as {
        dry_run: boolean;
        total: number;
        created: number;
        exists: number;
        errors: { line: number; name: string | null; message: string }[];
      };
      return {
        simulation: r.dry_run,
        total: r.total,
        creees: r.created,
        existantes: r.exists,
        erreurs: r.errors.map((e) => ({ ligne: e.line, nom: e.name, message: e.message })),
      };
    },

    async confierEcole(ecoleId, relaisId, genre, note, details) {
      const { error } = await supabase().rpc('assign_mission', {
        p_campus: ecoleId,
        p_relay: relaisId,
        p_kind: genre,
        p_note: note,
        // v2 (13/11) : seulement ce que l'administration a écrit ; l'appel sans détail reste celui d'avant.
        ...(details?.paieXaf != null ? { p_pay_xaf: details.paieXaf } : {}),
        ...(details?.avantLe ? { p_due_on: details.avantLe } : {}),
        ...(details?.tache ? { p_task: details.tache } : {}),
        ...(details?.raison ? { p_reason: details.raison } : {}),
      });
      decider(error);
    },

    async manquesDeLEcole(ecoleId) {
      const { data, error } = await supabase().rpc('campus_gaps', { p_campus: ecoleId });
      decider(error);
      const lignes = (data ?? []) as {
        topic: string;
        detail: string | null;
        who_can: string[] | null;
        requested_on: string | null;
        requested_to: string | null;
        request_id: string | null;
      }[];
      const sujet = (v: string) =>
        (listes.request_topic as readonly string[]).includes(v) ? (v as Manque['sujet']) : 'autre';
      const cible = (v: string | null) => (v === 'ecole' || v === 'relais' ? v : null);
      return lignes.map((l) => ({
        sujet: sujet(l.topic),
        detail: l.detail,
        quiPeut: (l.who_can ?? []).flatMap((x) => (cible(x) ? [cible(x)!] : [])),
        demandeLe: l.requested_on,
        demandeA: cible(l.requested_to),
        demandeId: l.request_id,
      }));
    },

    async demanderALEcole(ecoleId, sujet, detail) {
      const { data, error } = await supabase().rpc('record_campus_request', {
        p_campus: ecoleId,
        p_topic: sujet,
        p_detail: detail,
        p_asked_to: 'ecole',
      });
      decider(error);
      return data as string;
    },

    async fermerDemande(demandeId, etat) {
      const { error } = await supabase().rpc('close_campus_request', {
        p_request: demandeId,
        p_state: etat,
      });
      decider(error);
    },

    async mediasDeLEcole(ecoleId) {
      // Le logo est celui de l'école : on le lit par l'école du site.
      const { data: c, error: e1 } = await supabase()
        .from('campuses')
        .select('institution_id')
        .eq('id', ecoleId)
        .single();
      decider(e1);
      const institution = (c as { institution_id: string } | null)?.institution_id;
      const { data, error } = await supabase()
        .from('campus_media')
        .select(
          'id, kind, subject, caption, storage_path, thumb_path, child_free_checked_at, is_public, source, source_note, source_photo_id',
        )
        .or(`campus_id.eq.${ecoleId}${institution ? `,institution_id.eq.${institution}` : ''}`)
        .order('kind')
        .order('sort_order');
      decider(error);
      const lignes = (data ?? []) as {
        id: string;
        kind: MediaAdmin['genre'];
        subject: MediaAdmin['sujet'];
        caption: string | null;
        storage_path: string;
        thumb_path: string | null;
        child_free_checked_at: string | null;
        is_public: boolean;
        source: MediaAdmin['source'];
        source_note?: string | null;
        source_photo_id?: string | null;
      }[];
      const chemins = lignes.map((l) => l.thumb_path ?? l.storage_path);
      const { data: urls } = chemins.length
        ? await supabase().storage.from(SEAU_PHOTOS).createSignedUrls(chemins, 3600)
        : { data: [] };
      const adresses = new Map((urls ?? []).map((u) => [u.path, u.signedUrl]));
      return lignes.map((l) => ({
        id: l.id,
        genre: l.kind,
        sujet: l.subject,
        legende: l.caption,
        adresse: adresses.get(l.thumb_path ?? l.storage_path) ?? null,
        controleLe: l.child_free_checked_at,
        publique: l.is_public,
        source: l.source,
        origine: l.source_note ?? null,
        photoDuReleve: l.source_photo_id ?? null,
      }));
    },

    async ajouterMedia(ecoleId, m) {
      let fichier: { chemin: string; miniature: string } | null = null;
      if (m.image) {
        // Un fichier envoyé se range sous `ecoles/<site>/` ; jamais d'écrasement ; la miniature à côté.
        const id = crypto.randomUUID();
        const ext = m.image.mime === 'image/webp' ? 'webp' : 'jpg';
        const chemin = `ecoles/${ecoleId}/${id}.${ext}`;
        const miniature = `ecoles/${ecoleId}/${id}-mini.${ext}`;
        for (const [c, b] of [
          [chemin, m.image.plein],
          [miniature, m.image.miniature],
        ] as const) {
          const { error } = await supabase()
            .storage.from(SEAU_PHOTOS)
            .upload(c, b, { contentType: m.image.mime, upsert: false });
          if (error)
            throw new ErreurDecision(refusDuStockage(error, 'L’image'));
        }
        fichier = { chemin, miniature };
      }
      const { data, error } = await supabase().rpc('add_campus_media', {
        p_campus: ecoleId,
        p_kind: m.genre,
        p_subject: m.sujet,
        p_source_photo: m.photoDuReleve ?? null,
        p_storage_path: fichier?.chemin ?? null,
        p_thumb_path: fichier?.miniature ?? null,
        p_mime: m.image?.mime ?? null,
        p_width: m.image?.largeur ?? null,
        p_height: m.image?.hauteur ?? null,
        p_caption: m.legende,
        p_checked: m.controle,
        p_public: m.publique,
      });
      if (error && fichier) {
        // Refusée par la base : les fichiers ne restent pas orphelins dans le stockage.
        await supabase().storage.from(SEAU_PHOTOS).remove([fichier.chemin, fichier.miniature]);
      }
      deciderImage(error);
      // Ticket 205 (A34) : d'où vient l'image, gardé à part (privé).
      if (m.origine) {
        const { error: erreurSource } = await supabase().rpc('set_campus_media_source', {
          p_media: data as string,
          p_note: m.origine,
        });
        deciderImage(erreurSource);
      }
      return data as string;
    },

    // Ticket 205 (A32).
    async mettreEnCouverture(mediaId) {
      const { error } = await supabase().rpc('set_campus_cover', { p_media: mediaId });
      deciderImage(error);
    },

    async modifierMedia(mediaId, champs) {
      const { error } = await supabase().rpc('set_campus_media', {
        p_media: mediaId,
        ...(champs.legende !== undefined ? { p_caption: champs.legende } : {}),
        ...(champs.controle !== undefined ? { p_checked: champs.controle } : {}),
        ...(champs.publique !== undefined ? { p_public: champs.publique } : {}),
      });
      deciderImage(error);
    },

    async retirerMedia(mediaId) {
      const { data, error } = await supabase().rpc('withdraw_campus_media', { p_media: mediaId });
      decider(error);
      // La base rend les fichiers envoyés à effacer (jamais la photo d'un relevé, qui reste au relevé).
      const chemins = ((data ?? []) as string[]).filter((c) => c.startsWith('ecoles/'));
      if (chemins.length) await supabase().storage.from(SEAU_PHOTOS).remove(chemins);
    },

    async reprendreEcole(ecoleId) {
      const { error } = await supabase().rpc('cancel_mission', { p_campus: ecoleId });
      decider(error);
    },

    async modifierEcole(ecoleId, correction) {
      // Seulement ce qui a changé : le reste de la fiche, et sa date de relevé, ne sont pas touchés.
      // Le nom et le genre sont ceux de l'institution (tous ses campus) ; le reste est celui du campus.
      const campus: Record<string, unknown> = {};
      if (correction.programme !== undefined) campus['curriculum_note'] = correction.programme;
      if (correction.repere !== undefined) campus['landmark'] = correction.repere;
      if (correction.numeroEnseigne !== undefined) campus['sign_phone'] = correction.numeroEnseigne;
      // Ticket 203 (A4) : le nom du site est celui du campus ; le sigle, celui de l'école (tous ses sites).
      if (correction.etiquette !== undefined) campus['label'] = correction.etiquette;
      const institution: Record<string, unknown> = {};
      if (correction.nom !== undefined) institution['name'] = correction.nom;
      if (correction.sigle !== undefined) institution['acronym'] = correction.sigle;
      // Ticket 205 (A21).
      if (correction.anneeCreation !== undefined) institution['founded_year'] = correction.anneeCreation;
      if (correction.siteWeb !== undefined) institution['website_url'] = correction.siteWeb;
      if (correction.facebook !== undefined) institution['facebook_url'] = correction.facebook;
      if (correction.typeEcole !== undefined) institution['kind'] = correction.typeEcole;

      const refus = () =>
        new ErreurDecision('La base refuse une valeur : vérifie le nom, le sigle, le nom du site, l’année, les liens, le programme, le repère et le numéro.');
      let institutionId: string | null = null;
      if (Object.keys(institution).length > 0 || Object.keys(campus).length > 0) {
        const ligne = await supabase()
          .from('campuses')
          .select('institution_id')
          .eq('id', ecoleId)
          .maybeSingle();
        decider(ligne.error);
        institutionId = (ligne.data as { institution_id: string } | null)?.institution_id ?? null;
        // Aucune ligne : le campus n'existe pas, ou ce compte n'a pas le droit de le voir.
        if (institutionId === null) throw new ErreurDecision('École introuvable, ou modification refusée.');
      }
      if (Object.keys(campus).length > 0) {
        const { error } = await supabase().from('campuses').update(campus).eq('id', ecoleId);
        if (error?.code === '23514') throw refus();
        decider(error);
      }
      if (institutionId !== null && Object.keys(institution).length > 0) {
        const { error } = await supabase().from('institutions').update(institution).eq('id', institutionId);
        if (error?.code === '23514') throw refus();
        decider(error);
      }
      if (correction.niveaux !== undefined) {
        // Les cycles du campus : on ajoute ceux qui manquent, on retire ceux qui ne sont plus dans la liste
        // (avec leurs formations : l'écran prévient avant).
        const voulus = correction.niveaux;
        const { error: erreurAjout } = await supabase()
          .from('campus_cycles')
          .upsert(
            voulus.map((cycle) => ({ campus_id: ecoleId, cycle })),
            { onConflict: 'campus_id,cycle', ignoreDuplicates: true },
          );
        decider(erreurAjout);
        const enTrop = supabase().from('campus_cycles').delete().eq('campus_id', ecoleId);
        const { error: erreurRetrait } =
          voulus.length > 0 ? await enTrop.not('cycle', 'in', `(${voulus.join(',')})`) : await enTrop;
        decider(erreurRetrait);
      }
    },

    async modifierProfilDuSite(ecoleId, profil) {
      // La base vérifie le droit sur le site, la source et le jour (jamais futur), et garde l'historique.
      const { error } = await supabase().rpc('set_campus_profile', {
        p_campus: ecoleId,
        p_shifts: profil.horaires,
        p_languages: profil.langues,
        p_declared_on: profil.ditLe,
        p_source: profil.source,
      });
      decider(error);
    },

    async situerEcole(ecoleId, position, divisionId = null, source = null) {
      const { data, error } = await supabase().rpc('locate_campus', {
        p_campus: ecoleId,
        p_latitude: position.latitude,
        p_longitude: position.longitude,
        p_division: divisionId,
        p_source: source,
      });
      // La base dit en français si la position est dans une autre division que la fiche, ou dans aucune connue.
      decider(error);
      return typeof data === 'string' ? data : '';
    },

    // Ticket 236 : le refus et les mots de la direction, lus avant de publier.
    async alertesDePublication(ecoleIds) {
      if (ecoleIds.length === 0) return [];
      const lignes = lireListe<{
        campus_id: string;
        submission_id: string;
        taken_at: string;
        refused: boolean;
        word: string | null;
        relay_first_name: string | null;
      }>(await supabase().rpc('publication_warnings', { p_campuses: ecoleIds }));
      return lignes.map((l) => ({
        ecoleId: l.campus_id,
        releveId: l.submission_id,
        releveLe: l.taken_at,
        refus: l.refused,
        mot: l.word,
        relais: l.relay_first_name,
      }));
    },

    async publierEcole(ecoleId, options) {
      const { error } = await supabase().rpc('publish_campus', {
        p_campus: ecoleId,
        ...(options?.malgreLeRefus ? { p_despite_refusal: true } : {}),
      });
      decider(error);
    },

    async publierDivision(divisionId, malgreLeRefus = []) {
      const { data, error } = await supabase().rpc('publish_division', {
        p_division: divisionId,
        ...(malgreLeRefus.length > 0 ? { p_despite_refusal: malgreLeRefus } : {}),
      });
      decider(error);
      return Number(data ?? 0);
    },

    async publierLot(lotId, malgreLeRefus = []) {
      const { data, error } = await supabase().rpc('publish_batch', {
        p_batch: lotId,
        ...(malgreLeRefus.length > 0 ? { p_despite_refusal: malgreLeRefus } : {}),
      });
      decider(error);
      return Number(data ?? 0);
    },

    async mettreALaCorbeille(ecoleId, motif, note) {
      const { error } = await supabase().rpc('trash_campus', {
        p_campus: ecoleId,
        p_reason: motif,
        p_note: note,
      });
      decider(error);
    },
    async restaurerEcole(ecoleId) {
      const { error } = await supabase().rpc('restore_campus', { p_campus: ecoleId });
      decider(error);
    },
    async apercuSuppression(ecoleId) {
      const { data, error } = await supabase().rpc('campus_purge_preview', { p_campus: ecoleId });
      decider(error);
      return lireApercuSuppression(data);
    },
    async supprimerDefinitivement(ecoleId) {
      const { data, error: erreurApercu } = await supabase().rpc('campus_purge_preview', {
        p_campus: ecoleId,
      });
      decider(erreurApercu);
      const apercu = lireApercuSuppression(data);
      // Ce qui bloque, la base le dit avant qu'on touche à un seul fichier (photo effacée, école gardée).
      if (apercu.bloque) throw new ErreurDecision(apercu.bloque);
      // Les fichiers d'abord, puis les lignes : comme pour une photo seule (voir `effacerPhoto`).
      const chemins = lireChemins(data);
      if (chemins.length > 0) {
        const { error: erreurFichiers } = await supabase().storage.from(SEAU_PHOTOS).remove(chemins);
        decider(erreurFichiers ? { message: erreurFichiers.message, statusCode: '500' } : null);
      }
      const { error } = await supabase().rpc('purge_campus', { p_campus: ecoleId });
      decider(error);
    },
    async retirerEcole(ecoleId, motif, note) {
      const { error } = await supabase().rpc('retire_campus', {
        p_campus: ecoleId,
        p_reason: motif,
        p_note: note,
      });
      decider(error);
    },

    async fusionnerEcoles(doublonId, gardeeId) {
      const { error } = await supabase().rpc('merge_campuses', {
        p_duplicate: doublonId,
        p_kept: gardeeId,
      });
      decider(error);
    },

    // Pont avec la direction -----------------------------------------------------------------------------

    async enregistrerEquipement(ecoleId, equipement, id) {
      const { data,error }=await supabase().rpc('set_school_fact',{
        p_campus:ecoleId,p_fact:id,p_key:equipement.cle,p_label:equipement.precision,p_value:equipement.etat,
        p_source:equipement.source,p_observed_on:equipement.constateLe,p_note:equipement.note,
      });
      decider(error);return data as string;
    },
    async retirerEquipement(ecoleId,id) {
      const { error }=await supabase().rpc('withdraw_school_fact',{p_campus:ecoleId,p_fact:id});
      decider(error);
    },

    async enregistrerFraisEcole(ecoleId, frais, id) {
      const { data, error } = await supabase().rpc('set_school_fee', {
        p_campus: ecoleId, p_fee: id, p_cycle: frais.cycle, p_minimum: frais.minimum, p_maximum: frais.maximum,
        p_period: frais.periode, p_period_detail: frais.precisionPeriode, p_registration: frais.inscription,
        p_school_year: frais.anneeScolaire, p_declared_on: frais.declaresLe, p_note: frais.note,
        // v2 (13/11) : la classe, et le prospectus quand la ligne y a été lue ; sinon « dit par l'école ».
        p_level_label: frais.classe ?? null,
        // Lot I : la formation et la preuve d'une ligne modifiée restent (avant, « Modifier » les effaçait).
        p_program: frais.formationId ?? null,
        p_evidence: frais.photoPreuve ? 'prospectus' : 'declaration',
        p_proof_photo: frais.photoPreuve ?? null,
        // Lot 2 (15/11) : toujours envoyés ; sinon une modification les effacerait.
        p_billed_months: frais.periode === 'mois' ? (frais.moisFactures ?? null) : null,
        // Ticket 236 : envoyés quand ils sont dits ; absents, la base les laisse vides (ses valeurs par défaut).
        ...(frais.reinscription != null ? { p_re_registration: frais.reinscription } : {}),
        ...(frais.cantine != null
          ? { p_canteen: frais.cantine, p_canteen_period: frais.periodeCantine ?? null }
          : {}),
      });
      decider(error);
      return data as string;
    },
    async retirerFraisEcole(ecoleId, id) {
      const { error } = await supabase().rpc('withdraw_school_fee', { p_campus: ecoleId, p_fee: id });
      decider(error);
    },
    async confirmerFraisEcole(ecoleId, confirmeLe) {
      const { data, error } = await supabase().rpc('confirm_school_fees', {
        p_campus: ecoleId,
        p_confirmed_on: confirmeLe,
      });
      decider(error);
      return Number(data ?? 0);
    },
    async enregistrerPlaces(ecoleId, p, id) {
      const { data, error } = await supabase().rpc('set_campus_opening', {
        p_campus: ecoleId,
        p_opening: id,
        p_cycle: p.cycle,
        p_level_label: p.classe,
        p_state: p.etat,
        p_detail: p.precision,
        p_said_on: p.ditLe,
      });
      decider(error);
      return data as string;
    },
    async retirerPlaces(ecoleId, id) {
      const { error } = await supabase().rpc('withdraw_campus_opening', {
        p_campus: ecoleId,
        p_opening: id,
      });
      decider(error);
    },
    async enregistrerEffectif(ecoleId, t, id) {
      const { data, error } = await supabase().rpc('set_campus_class_size', {
        p_campus: ecoleId,
        p_size: id,
        p_cycle: t.cycle,
        p_level_label: t.classe,
        p_band: t.tranche,
        p_detail: t.precision,
        p_said_on: t.ditLe,
      });
      decider(error);
      return data as string;
    },
    async retirerEffectif(ecoleId, id) {
      const { error } = await supabase().rpc('withdraw_campus_class_size', {
        p_campus: ecoleId,
        p_size: id,
      });
      decider(error);
    },
    async demandesDesFamilles(depuis) {
      // Jamais la clé du téléphone (`device_day_key`) : l'administration lit le sujet et le jour, rien d'autre.
      const lignes = await toutesLesLignes<{
        kind: Valeur<'family_demand_kind'>;
        demand_day: string;
        campus_id: string | null;
        profile: Valeur<'orientation_profile'> | null;
        rhythm: Valeur<'study_rhythm'> | null;
        bac_track: Valeur<'bac_track'> | null;
        campuses: { label: string | null; institutions: { name: string } | null } | null;
        education_domains: { name: string } | null;
        geo_divisions: { name: string } | null;
      }>((de, a) =>
        supabase()
          .from('family_demands')
          .select(
            'kind, demand_day, campus_id, profile, rhythm, bac_track, campuses(label, institutions(name)), education_domains(name), geo_divisions(name)',
          )
          .gte('demand_day', depuis)
          .order('demand_day', { ascending: false })
          .order('id')
          .range(de, a),
      );
      return lignes.map(
        (l): DemandeFamille => ({
          genre: l.kind,
          jour: l.demand_day,
          ecole: l.campus_id
            ? {
                id: l.campus_id,
                nom:
                  [l.campuses?.institutions?.name, l.campuses?.label].filter(Boolean).join(' · ') ||
                  'École sans nom',
              }
            : null,
          profil: l.profile,
          domaine: l.education_domains?.name ?? null,
          lieu: l.geo_divisions?.name ?? null,
          rythme: l.rhythm,
          serie: l.bac_track,
        }),
      );
    },

    async enregistrerAgrement(ecoleId, a) {
      const { data, error } = await supabase().rpc('set_campus_accreditation', {
        p_campus: ecoleId, p_program: a.formationId, p_kind: a.genre, p_custom_kind: a.precision,
        p_reference: a.reference, p_issued_on: a.delivreLe, p_source_label: a.sourceTexte,
        p_source_url: a.sourceLien, p_checked_on: a.controleLe,
        // Ticket 205 (A22) : la preuve dans le même appel (« cité par l'école » n'a pas besoin de date).
        p_evidence: a.preuve === 'document_vu' || a.preuve === 'dit_ecole' ? a.preuve : null,
      });
      decider(error);
      return data as string;
    },
    async retirerAgrement(id) {
      const { data, error } = await supabase().rpc('remove_campus_accreditation', { p_accreditation: id });
      decider(error);
      // M10 : la base rend le fichier de la preuve ; un échec d'effacement laisse un fichier privé, jamais une erreur.
      if (typeof data === 'string' && data) await supabase().storage.from(SEAU_PHOTOS).remove([data]);
    },
    async enregistrerPreuveAgrement(ecoleId, agrementId, preuve) {
      let chemin: string | null = null;
      if (preuve.image) {
        const ext = preuve.image.mime === 'image/webp' ? 'webp' : 'jpg';
        chemin = `ecoles/${ecoleId}/preuves/${crypto.randomUUID()}.${ext}`;
        const { error } = await supabase()
          .storage.from(SEAU_PHOTOS)
          .upload(chemin, preuve.image.plein, { contentType: preuve.image.mime, upsert: false });
        if (error)
          throw new ErreurDecision(refusDuStockage(error, 'La photo'));
      }
      const { data, error } = await supabase().rpc('set_accreditation_evidence', {
        p_accreditation: agrementId,
        p_evidence: preuve.genre,
        p_proof_photo: preuve.genre === 'photo' && !chemin ? (preuve.photoId ?? null) : null,
        p_proof_path: chemin,
      });
      if (error && chemin) await supabase().storage.from(SEAU_PHOTOS).remove([chemin]);
      decider(error);
      if (typeof data === 'string' && data) await supabase().storage.from(SEAU_PHOTOS).remove([data]);
    },
    async adresseDePreuve(chemin) {
      const { data, error } = await supabase().storage.from(SEAU_PHOTOS).createSignedUrl(chemin, 3600);
      return error || !data?.signedUrl ? null : data.signedUrl;
    },
    async ecolesSimilaires(nom, position, exclureReleve) {
      const { data, error } = await supabase().rpc('similar_schools', {
        p_name: nom,
        p_latitude: position?.latitude ?? null,
        p_longitude: position?.longitude ?? null,
        p_exclude_submission: exclureReleve,
      });
      decider(error);
      return ((data ?? []) as {
        kind: 'campus' | 'submission';
        id: string;
        institution_id: string | null;
        name: string;
        acronym: string | null;
        state: string;
        distance_m: number | null;
        similarity: number;
        verdict: 'deja_la' | 'autre_site' | 'voisine';
        located?: boolean;
        open_mission?: boolean;
      }[]).map((l) => ({
        genre: l.kind === 'campus' ? 'campus' : 'releve',
        id: l.id,
        institutionId: l.institution_id,
        nom: l.name,
        sigle: l.acronym,
        etat: l.state,
        distanceM: l.distance_m,
        ressemblance: Number(l.similarity),
        verdict: l.verdict,
        ...(l.located === undefined ? {} : { situe: l.located }),
        ...(l.open_mission === undefined ? {} : { missionOuverte: l.open_mission }),
      }));
    },
    async formationsDeLEcole(ecoleId) {
      // Les cycles du site qui ont des formations, puis leurs formations avec leur détail (M8).
      const { data, error } = await supabase()
        .from('campus_cycles')
        .select(
          'cycle, campus_programs(id, title, duration_years, admission_level, selection, application_fee_xaf, application_fee_confirmed_on, diploma_issuer, details_declared_on, diploma, rhythms, accepted_bac_tracks, education_domains(slug), campus_fees(minimum, period, declared_on), campus_accreditations(id, reference, issued_on, evidence))',
        )
        .eq('campus_id', ecoleId)
        .in('cycle', ['superieur', 'technique', 'autre_formation']);
      decider(error);
      return ((data ?? []) as unknown as {
        cycle: Valeur<'niveau'>;
        campus_programs: {
          id: string;
          title: string;
          duration_years: number | string | null;
          admission_level: string | null;
          selection: Valeur<'selection_kind'> | null;
          application_fee_xaf: number | null;
          application_fee_confirmed_on?: string | null;
          diploma_issuer: string | null;
          details_declared_on: string | null;
          diploma: Valeur<'diploma_kind'> | null;
          rhythms: Valeur<'study_rhythm'>[] | null;
          accepted_bac_tracks?: Valeur<'bac_track'>[] | null;
          education_domains: { slug: string } | null;
          campus_fees: { minimum: number; period: string; declared_on: string | null }[] | null;
          campus_accreditations:
            | { id: string; reference: string; issued_on: string | null; evidence: GenrePreuve | null }[]
            | null;
        }[];
      }[])
        .flatMap((c) =>
          c.campus_programs.map((p) => ({
            id: p.id,
            titre: p.title,
            cycle: c.cycle,
            details: {
              dureeAnnees: p.duration_years == null ? null : Number(p.duration_years),
              niveauDemande: p.admission_level,
              selection: p.selection,
              fraisDossier: p.application_fee_xaf,
              fraisDossierConfirmeLe: p.application_fee_confirmed_on ?? null,
              delivrePar: p.diploma_issuer,
              ditLe: p.details_declared_on,
            },
            diplome: p.diploma,
            domaine: p.education_domains?.slug ?? null,
            rythmes: p.rhythms ?? [],
            seriesAdmises: p.accepted_bac_tracks ?? null,
            fraisParAn:
              (p.campus_fees ?? [])
                .filter((f) => f.period === 'annee')
                .sort((a, b) => (b.declared_on ?? '').localeCompare(a.declared_on ?? ''))[0]
                ?.minimum ?? null,
            autorisation: (() => {
              const a = (p.campus_accreditations ?? [])[0];
              return a
                ? { id: a.id, reference: a.reference, le: a.issued_on ?? '', preuve: a.evidence ?? 'document_vu' }
                : null;
            })(),
          })),
        )
        .sort((x, y) => x.titre.localeCompare(y.titre, 'fr'));
    },
    async enregistrerDetailsFormation(formationId, d) {
      const { error } = await supabase().rpc('set_program_details', {
        p_program: formationId,
        p_duration_years: d.dureeAnnees,
        p_admission_level: d.niveauDemande?.trim() || null,
        p_selection: d.selection,
        p_application_fee_xaf: d.fraisDossier,
        p_diploma_issuer: d.delivrePar?.trim() || null,
        p_declared_on: d.ditLe,
      });
      decider(error);
    },
    // Ticket 203 (A3, A24) : les formations cochées d'un site vers un autre site de la même école.
    async copierFormations(depuisId, versId, formationIds) {
      const { data, error } = await supabase().rpc('copy_campus_programs', {
        p_from: depuisId,
        p_to: versId,
        p_programs: formationIds,
      });
      decider(error);
      return (data as number | null) ?? 0;
    },

    async ajouterFormation(ecoleId, cycle, titre) {
      const { data, error } = await supabase().rpc('add_campus_program', {
        p_campus: ecoleId,
        p_cycle: cycle,
        p_title: titre.trim(),
      });
      decider(error);
      return data as string;
    },
    async enregistrerFormation(formationId, f) {
      const { data, error } = await supabase().rpc('save_program_sheet', {
        p_program: formationId,
        p_sheet: {
          title: f.titre.trim(),
          diploma: f.diplome,
          domain: f.domaine,
          rhythms: f.rythmes,
          // Lot 2 (15/11) : une liste vide se lit « pas dit » ; absente, la base garde ce qu'elle a.
          ...(f.seriesAdmises ? { accepted_bac_tracks: f.seriesAdmises.length ? f.seriesAdmises : null } : {}),
          duration_years: f.dureeAnnees,
          diploma_issuer: f.delivrePar?.trim() || null,
          admission_level: f.niveauDemande?.trim() || null,
          selection: f.selection,
          application_fee_xaf: f.fraisDossier,
          annual_fee_xaf: f.fraisParAn,
          declared_on: f.ditLe,
          authorization: f.autorisation
            ? {
                reference: f.autorisation.reference.trim(),
                // Ticket 205 (A22) : « dit par l'école » se note sans date.
                issued_on: f.autorisation.le || null,
                evidence: f.autorisation.preuve,
              }
            : null,
        },
      });
      decider(error);
      return (data as string | null) ?? null;
    },
    async enregistrerMotDirection(ecoleId, mot) {
      const { error } = await supabase().rpc('set_campus_statement', {
        p_campus: ecoleId, p_body: mot?.texte ?? null, p_stated_on: mot?.ditLe ?? null,
        p_role: mot?.fonction ?? null, p_channel: mot?.canal ?? null,
      });
      decider(error);
    },
    async enregistrerDateInscription(ecoleId, date, id) {
      const { data, error } = await supabase().rpc('set_campus_enrollment_deadline', {
        p_campus: ecoleId, p_deadline_id: id, p_school_year: date.anneeScolaire,
        p_deadline: date.limite, p_declared_on: date.declareeLe,
      });
      decider(error);
      return data as string;
    },
    async retirerDateInscription(ecoleId, id) {
      const { error } = await supabase().rpc('remove_campus_enrollment_deadline', { p_campus: ecoleId, p_deadline_id: id });
      decider(error);
    },

    async enregistrerContactPublic(ecoleId, contact) {
      const { error } = await supabase().rpc('set_school_public_contact', {
        p_campus: ecoleId, p_phone: contact?.numero ?? null,
        p_agreed_on: contact?.accordLe ?? null, p_role: contact?.fonction ?? null,
        p_channel: contact?.canal ?? null,
      });
      decider(error);
    },

    async declarerParLEcole(ecoleId, declaration) {
      const { error } = await supabase().rpc('record_school_declaration', {
        p_campus: ecoleId,
        p_declared_on: declaration.declareeLe,
        p_confirmed: declaration.confirmee,
      });
      decider(error);
    },

    async enregistrerVerification(campusId, accordLe, fonction, canal, note) {
      const { error } = await supabase().rpc('record_verification', {
        p_campus: campusId,
        p_agreed_on: accordLe.slice(0, 10),
        p_role: fonction,
        p_channel: canal,
        p_note: note,
      });
      decider(error);
    },

    async noterMessageEnvoye(campusId) {
      // Une date, jamais le contenu du message. Le premier message ne se réécrit pas : un second appel ne change rien.
      const jour = new Date().toISOString().slice(0, 10);
      const { error } = await supabase()
        .from('echanges')
        .upsert({ campus_id: campusId }, { onConflict: 'campus_id', ignoreDuplicates: true });
      decider(error);
      const { error: erreurDate } = await supabase()
        .from('echanges')
        .update({ premier_message_le: jour })
        .eq('campus_id', campusId)
        .is('premier_message_le', null);
      decider(erreurDate);
    },

    // La paie --------------------------------------------------------------------------------------------

    async soldesPaie(): Promise<SoldeRelais[]> {
      const lignes = lireListe<{
        relay_id: string;
        first_name: string;
        earned_xaf: number;
        paid_xaf: number;
        balance_xaf: number;
        operator: string | null;
        msisdn: string | null;
        holder_name: string | null;
        last_paid_on: string | null;
        last_paid_xaf: number | null;
      }>(await supabase().rpc('payout_balances'));
      return lignes.map((l) => ({
        relaisId: l.relay_id,
        prenom: l.first_name,
        gagneXaf: entier(l.earned_xaf),
        verseXaf: entier(l.paid_xaf),
        resteXaf: entier(l.balance_xaf),
        operateur: l.operator,
        numero: l.msisdn,
        titulaire: l.holder_name,
        dernierLe: l.last_paid_on,
        dernierXaf: l.last_paid_xaf === null ? null : entier(l.last_paid_xaf),
      }));
    },

    async noterVersement(relaisId, montantXaf, verseLe, reference) {
      const { data, error } = await supabase().rpc('record_payout_transfer', {
        p_relay: relaisId,
        p_amount_xaf: montantXaf,
        p_paid_on: verseLe,
        p_reference: reference,
      });
      decider(error);
      return data as string;
    },

    async annulerVersement(versementId, motif) {
      const { error } = await supabase().rpc('cancel_payout_transfer', {
        p_transfer: versementId,
        p_reason: motif,
      });
      decider(error);
    },

    async versements(): Promise<VersementVu[]> {
      const lignes = lireListe<{
        id: string;
        relay_id: string;
        first_name: string;
        amount_xaf: number;
        paid_on: string;
        reference: string | null;
        note?: string | null;
        recorded_by_name: string | null;
        cancelled_at: string | null;
        cancel_reason: string | null;
      }>(await supabase().rpc('payout_transfers_list', { p_limit: 100 }));
      return lignes.map((l) => ({
        id: l.id,
        relaisId: l.relay_id,
        prenom: l.first_name,
        montantXaf: entier(l.amount_xaf),
        verseLe: l.paid_on,
        reference: l.reference,
        note: l.note ?? null,
        notePar: l.recorded_by_name,
        annuleLe: l.cancelled_at,
        motifAnnulation: l.cancel_reason,
      }));
    },

    async ajouterGain(relaisId, montantXaf, gagneLe, motif) {
      const { data, error } = await supabase().rpc('record_payout_credit', {
        p_relay: relaisId,
        p_amount_xaf: montantXaf,
        p_earned_on: gagneLe,
        p_reason: motif,
      });
      decider(error);
      return data as string;
    },

    async annulerGain(gainId, motif) {
      const { error } = await supabase().rpc('cancel_payout_credit', {
        p_credit: gainId,
        p_reason: motif,
      });
      decider(error);
    },

    async gains(): Promise<GainVu[]> {
      const lignes = lireListe<{
        id: string;
        relay_id: string;
        first_name: string;
        amount_xaf: number;
        earned_on: string;
        reason: string;
        recorded_by_name: string | null;
        cancelled_at: string | null;
        cancel_reason: string | null;
      }>(await supabase().rpc('payout_credits_list', { p_limit: 100 }));
      return lignes.map((l) => ({
        id: l.id,
        relaisId: l.relay_id,
        prenom: l.first_name,
        montantXaf: entier(l.amount_xaf),
        gagneLe: l.earned_on,
        motif: l.reason,
        notePar: l.recorded_by_name,
        annuleLe: l.cancelled_at,
        motifAnnulation: l.cancel_reason,
      }));
    },

    async enregistrerMobileMoney(relaisId, operateur, numero, titulaire) {
      const { error } = await supabase().rpc('set_relay_payment_details', {
        p_relay: relaisId,
        p_operator: operateur,
        p_msisdn: numero,
        ...(titulaire ? { p_holder_name: titulaire } : {}),
      });
      decider(error);
    },
  };
}
