/**
 * Le faux serveur de l'espace école (parcours Playwright, `PUBLIC_ADAPTATEUR=faux`). Il rejoue en petit les règles de
 * `20261201230000_lot_1_mandats_et_invitations.sql` : invitation nominative, acceptation par la seule adresse invitée,
 * rejouable par elle, refusée close ; mandats relus à chaque appel ; frais toujours fermés.
 *
 * Le SERVEUR imité vit dans `localStorage` (`ntanova-faux-ecole`), comme celui de l'espace relais ; la SESSION de l'école,
 * elle, ne vit qu'en mémoire, comme la vraie. Un parcours choisit le compte Google du prochain « Continuer » par
 * `localStorage['ntanova-faux-ecole-compte']` (une adresse), et peut faire expirer la session ouverte par
 * `localStorage['ntanova-faux-ecole-fin'] = '1'`.
 *
 * Lot 2 SaaS (ticket 258) : la page de l'école, d'après `20261202100000_lot_2_propositions_vitrine.sql` (mandat relu,
 * version de départ comparée, envoi rejoué sans doublon, une seule proposition en attente par rubrique, retrait par
 * l'auteur, entrées suspendues). `localStorage['ntanova-faux-ecole-perte'] = '1'` : le prochain envoi est reçu mais sa
 * réponse se perd (l'écran voit une coupure, puis rejoue).
 *
 * Lot A (03/12) : `localStorage['ntanova-faux-ecole-panne']` = « compte », « mandats », « sites », « invitations » (lot C1 : « publiee », « servie »)
 * (plusieurs séparés par des virgules) : cette lecture échoue comme une panne dont on ne sait rien, les autres répondent.
 * « Devenir relais » ajoute l'adresse à `candidatures` (une seule fois), comme `apply_as_relay` : rejouable sans doublon ;
 * un statut posé dans `ntanova-faux-ecole-profils` (relais actif, suspendu) l'emporte et ne crée rien. La candidature
 * suit aussi `ntanova-faux-ecole-perte` (reçue, réponse perdue). `ntanova-faux-ecole-lent` = une lecture (mêmes noms que
 * la panne) : elle ne répond qu'après 20 s, les autres à l'heure.
 *
 * Lot B (03/12) : refuser une invitation (le destinataire, rejouable, plus d'acceptation ensuite) et quitter une école (tous
 * les accès de l'établissement, suspendus compris, rejouable). Le dernier responsable parti met l'école dans `reprises`, que
 * l'administration lit ; un responsable qui s'ouvre ou se rétablit la clôt. `ntanova-faux-ecole-perte` vaut aussi pour ces
 * deux gestes (reçus, réponse perdue).
 */
import {
  type CourrierInvitationAdmin,
  type DepartEcole,
  ErreurDepart,
  ErreurInvitation,
  type EvenementMandat,
  type MandatEcole,
  type PortEspaceEcole,
  type ResumeCompte,
  type RoleEcole,
  type StatutInvitation,
  type StatutMandat,
  type StatutRelaisCompte,
  type CanalVerification,
  NOM_AFFICHE_MAX,
  nettoyerNom,
} from '../../modele/espace-ecole';
import {
  ErreurReseau,
  ErreurSession,
  type EcolePubliee,
  type PortSession,
  type Utilisateur,
} from '../../modele/ports';
import { lireValeursServies, type PageServie } from '../../modele/page-servie';
import { jourDuCongo } from '../../modele/date-declaration';
import { estScenarioBicala, etatBicala, poserScenarioBicala } from './scenario-bicala';
import {
  contactDeLaBase,
  erreurContact,
  normaliserProposeContact,
  repartirInscriptions,
  type BaseContact,
  type InscriptionContact,
  type PageContact,
  type ProposeContact,
  type PropositionContact,
} from '../../modele/contact-propose';
import {
  changementInutile,
  changementsNormalises,
  ligneDe,
  type ChangementEquipement,
  type LigneEquipement,
  type PageEquipements,
  type PropositionEquipements,
} from '../../modele/equipements-proposes';
import {
  LONGUEUR_MAX_MOT,
  signes,
  texteDuMot,
  type PageMot,
  type PropositionMot,
} from '../../modele/mot-propose';
import {
  ErreurProposition,
  estRubriqueCommune,
  horairesDansLOrdre,
  type Horaire,
  type PageHoraires,
  type MessageProposition,
  type PropositionHoraires,
  type RubriqueVitrine,
  type StatutProposition,
} from '../../modele/vitrine-ecole';
import {
  versSqlAdmission,
  versSqlAgrement,
  versSqlEnseignement,
  versSqlFormationsSuperieur,
  versSqlFrais,
  versSqlIdentiteEtablissement,
  versSqlIdentiteSite,
  versSqlPlacesEffectifs,
  type AdmissionSite,
  type AgrementsSite,
  type DivisionOption,
  type DomaineOption,
  type EnseignementSite,
  type EtatEditeurSite,
  type FormationsSuperieurSite,
  type FraisSite,
  type IdentiteEtablissement,
  type LocalisationActuelle,
  type LogoActuel,
  type MediasSiteActuel,
  type NouvellesSite,
  type PlacesEffectifsSite,
  type PropositionGenerique,
} from '../../modele/editeur-page';

export const CLE_ECOLE = 'ntanova-faux-ecole';
const CLE_SCENARIO = 'ntanova-faux-scenario';

export interface InvitationFausse {
  id: string;
  jeton: string;
  email: string;
  etablissementId: string;
  etablissement: string;
  siteId: string | null;
  site: string | null;
  role: RoleEcole;
  statut: StatutInvitation;
  creeeLe: string;
  expireLe: string;
  canal: CanalVerification;
  verifieeLe: string;
  fonction: string;
  accepteePar: string | null;
  accepteeLe: string | null;
  mandatId: string | null;
  fermeeLe: string | null;
  motif: string | null;
  /** Lot B : le compte qui a refusé l'invitation. */
  refuseePar?: string | null;
  /** Le courrier (retours d'essai, 02/12) : absent pour les exemples d'avant la file. */
  courrier?: CourrierInvitationAdmin | null;
  /** Délégation explicite pour autoriser ou retirer le numéro public (rôle `tient_la_page`). */
  delegationContact?: boolean;
}

export interface MandatFaux {
  id: string;
  compteId: string;
  email: string | null;
  etablissementId: string;
  etablissement: string;
  siteId: string | null;
  site: string | null;
  role: RoleEcole;
  statut: StatutMandat;
  accordeLe: string;
  /** Délégation explicite pour autoriser ou retirer le numéro public (rôle `tient_la_page`). */
  delegationContact?: boolean;
  /** Délégation P10 explicite pour les frais (rôle `tient_la_page`). */
  delegationFrais?: boolean;
}

export interface SiteFaux {
  id: string;
  etablissementId: string;
  etablissement: string;
  site: string;
  actif: boolean;
  /** Lot D : le numéro de la fiche publique et sa publication (`publication = 'publiee'`) ; par défaut publiée, sans numéro. */
  numeroPublic?: string | null;
  publie?: boolean;
  /** Lot C2-a : la fiche est confirmée par la direction (`verification_state = 'verifiee'`) ; par défaut, non. */
  confirme?: boolean;
}

/** Lot C2-a : le mot de la direction d'un établissement (`institution_statements`) et sa révision. */
export interface MotFaux {
  texte: string | null;
  ditLe: string | null;
  source: 'ecole' | 'administration' | null;
  revision: string | null;
}

export interface PageFausse {
  horaires: Horaire[];
  source: 'ecole' | 'administration' | null;
  ditLe: string | null;
  /** Lot 2, deuxième PR : la révision des horaires, tirée à chaque changement (`shifts_revision`). */
  revision?: string | null;
  /** Lot 3 : les équipements et services du site (`campus_facts`), dans l'ordre de la base, et leur révision. */
  equipements?: LigneEquipement[];
  revisionEquipements?: string | null;
  /** Lot C2-b : le contact public, le repli d'enseigne, les dates limites d'inscription et la révision contact. */
  telephonePublic?: string | null;
  accordLe?: string | null;
  sourceTelephone?: 'ecole' | 'administration' | null;
  numeroEnseigne?: string | null;
  inscriptions?: InscriptionContact[];
  revisionContact?: string | null;
  /** Lot éditeur 1 : identité du site, médias, localisation et révisions unifiées par rubrique. */
  mediasSite?: MediasSiteActuel;
  localisation?: LocalisationActuelle;
  enseignement?: EnseignementSite;
  placesEffectifs?: PlacesEffectifsSite;
  formationsSuperieur?: FormationsSuperieurSite;
  admission?: AdmissionSite;
  agrement?: AgrementsSite;
  frais?: FraisSite;
  nouvelles?: NouvellesSite;
  revisionsVitrine?: Partial<Record<RubriqueVitrine, string>>;
}

export interface IdentiteEtablissementFausse {
  identite: IdentiteEtablissement;
  logo: LogoActuel;
  revisions?: Partial<Record<RubriqueVitrine, string>>;
}

export interface PropositionFausse {
  id: string;
  /** La rubrique ; absente, les horaires (un état gardé d'avant le lot 3). */
  rubrique?: RubriqueVitrine;
  siteId: string;
  etablissementId: string;
  auteur: string;
  base: string;
  depart: Horaire[];
  propose: Horaire[];
  statut: StatutProposition;
  envoyeeLe: string;
  changeeLe: string;
  message: string | null;
  version: number;
  /** Lot 2, deuxième PR : le dialogue, l'acceptation (sa révision) et le constat. */
  dialogue?: MessageProposition[];
  accepteeLe?: string | null;
  revisionAcceptee?: string | null;
  enLigneLe?: string | null;
  adresseEnLigne?: string | null;
  /** Lot D : le moment de construction de la page servie, lu au constat. */
  construiteLe?: string | null;
  /** Lot 3 : pour les équipements, ce que la personne a vu et ses changements (`depart` et `propose` restent vides). */
  departEquipements?: LigneEquipement[];
  changements?: ChangementEquipement[];
  /** Lot C2-a : pour le mot, celui que la personne a vu et le texte proposé (nul : le retrait). */
  departMot?: { texte: string | null; ditLe: string | null };
  proposeMot?: string | null;
  /** Lot C2-b : pour contact et inscriptions, l'état vu au départ et les changements proposés. */
  departContact?: BaseContact;
  proposeContact?: ProposeContact;
  /** Lot éditeur 1 : lot groupé, urgence, base et contenu génériques pour les nouvelles rubriques. */
  batchId?: string | null;
  urgent?: boolean;
  motifUrgent?: string | null;
  departGenerique?: unknown;
  proposeGenerique?: unknown;
}

/** La rubrique d'une proposition gardée (une proposition d'avant le lot 3 : les horaires). */
export const rubriqueDe = (p: Pick<PropositionFausse, 'rubrique'>) => p.rubrique ?? 'horaires';

export interface EtatEcoleFaux {
  sites: SiteFaux[];
  invitations: InvitationFausse[];
  mandats: MandatFaux[];
  journal: (EvenementMandat & { etablissementId: string })[];
  /** Lot 2 : la rubrique Horaires de chaque site, les propositions et le réglage des entrées. */
  pages?: Record<string, PageFausse>;
  propositions?: PropositionFausse[];
  entreesOuvertes?: boolean;
  /** Lot A : les adresses qui ont envoyé leur candidature relais depuis « Mon compte », une fois chacune. */
  candidatures?: string[];
  /** Lot B : les écoles dont le dernier responsable est parti ; `close` quand NTanova l'a reprise. */
  reprises?: RepriseFausse[];
  /** Lot B : les comptes partis, par établissement (un départ rejoué rend le même résultat). */
  departs?: { compteId: string; etablissementId: string }[];
  /**
   * Lot C1 : la page publiée de chaque site, telle que la projection publique la rend (`pagePubliee`). Sans elle, un site
   * publié qui a un numéro reprend la fiche du faux catalogue portant ce numéro ; sinon rien n'est publié.
   */
  pagesPubliees?: Record<string, EcolePubliee>;
  /** Lot C2-a : le mot de la direction de chaque établissement ; absent : celui du faux catalogue. */
  mots?: Record<string, MotFaux>;
  /** Lot éditeur 1 : identité et logo communs par établissement, et fichiers déposés en mémoire locale. */
  etablissements?: Record<string, IdentiteEtablissementFausse>;
  fichiersPrives?: Record<string, string>;
}

export interface RepriseFausse {
  etablissementId: string;
  etablissement: string;
  partiPar: string | null;
  signaleeLe: string;
  close: boolean;
}

/** Un responsable actif s'ouvre ou se rétablit : l'école signalée est reprise (`prive.reprise_par_un_responsable`). */
export function reprendreSiResponsable(
  e: EtatEcoleFaux,
  m: Pick<MandatFaux, 'etablissementId' | 'etablissement' | 'role' | 'statut' | 'email'>,
): void {
  if (m.role !== 'responsable' || m.statut !== 'actif') return;
  const r = (e.reprises ?? []).find((x) => x.etablissementId === m.etablissementId && !x.close);
  if (!r) return;
  r.close = true;
  noter(e, 'ecole_reprise', { ...m, site: null, role: 'responsable' }, 'nouveau responsable');
}

/** Deux établissements fictifs : un mono-site, un multi-sites (recette commune des lots 1 et 2). */
export const PALMIERS = '30000000-0000-4000-8000-000000000001';
export const MANGUIERS = '30000000-0000-4000-8000-000000000002';
export const PALMIERS_CENTRE = '40000000-0000-4000-8000-000000000011';
export const MANGUIERS_CENTRE = '40000000-0000-4000-8000-000000000021';
export const MANGUIERS_MPITA = '40000000-0000-4000-8000-000000000022';

/** Les liens d'exemple des parcours : chacun son cas. */
export const JETONS_EXEMPLE = {
  palmiers: 'a'.repeat(64),
  manguiers: 'b'.repeat(64),
  expiree: 'c'.repeat(64),
  annulee: 'd'.repeat(64),
  secretaire: 'e'.repeat(64),
} as const;

const jour = (decalage: number) => new Date(Date.now() + decalage * 86_400_000).toISOString();

export function etatInitial(): EtatEcoleFaux {
  const sites: SiteFaux[] = [
    {
      id: PALMIERS_CENTRE,
      etablissementId: PALMIERS,
      etablissement: '[Exemple] École les Palmiers',
      site: 'Centre',
      actif: true,
      numeroPublic: '482913',
    },
    {
      id: MANGUIERS_CENTRE,
      etablissementId: MANGUIERS,
      etablissement: '[Exemple] Lycée les Manguiers',
      site: 'Centre-ville',
      actif: true,
    },
    {
      id: MANGUIERS_MPITA,
      etablissementId: MANGUIERS,
      etablissement: '[Exemple] Lycée les Manguiers',
      site: 'Mpita',
      actif: true,
    },
  ];
  const invitation = (
    id: string,
    jeton: string,
    email: string,
    site: SiteFaux,
    portee: 'site' | 'etablissement',
    role: RoleEcole,
    statut: StatutInvitation,
    expireLe: string,
  ): InvitationFausse => ({
    id,
    jeton,
    email,
    etablissementId: site.etablissementId,
    etablissement: site.etablissement,
    siteId: portee === 'site' ? site.id : null,
    site: portee === 'site' ? site.site : null,
    role,
    statut,
    creeeLe: jour(-1),
    expireLe,
    canal: 'appel',
    verifieeLe: jour(-1),
    fonction: 'Directrice',
    accepteePar: null,
    accepteeLe: null,
    mandatId: null,
    fermeeLe: statut === 'annulee' ? jour(-1) : null,
    motif: statut === 'annulee' ? 'Exemple annulé' : null,
  });
  const [palmiers, manguiers, mpita] = sites as [SiteFaux, SiteFaux, SiteFaux];
  return {
    sites,
    invitations: [
      invitation(
        'i-1',
        JETONS_EXEMPLE.palmiers,
        'directrice@exemple.test',
        palmiers,
        'site',
        'responsable',
        'en_attente',
        jour(7),
      ),
      invitation(
        'i-2',
        JETONS_EXEMPLE.manguiers,
        'directrice@exemple.test',
        manguiers,
        'etablissement',
        'responsable',
        'en_attente',
        jour(7),
      ),
      invitation(
        'i-3',
        JETONS_EXEMPLE.expiree,
        'directrice@exemple.test',
        palmiers,
        'site',
        'tient_la_page',
        'en_attente',
        jour(-1),
      ),
      invitation(
        'i-4',
        JETONS_EXEMPLE.annulee,
        'directrice@exemple.test',
        palmiers,
        'site',
        'tient_la_page',
        'annulee',
        jour(7),
      ),
      invitation(
        'i-5',
        JETONS_EXEMPLE.secretaire,
        'secretaire@exemple.test',
        mpita,
        'site',
        'tient_la_page',
        'en_attente',
        jour(7),
      ),
    ],
    mandats: [],
    journal: [],
    pages: pagesInitiales(),
    propositions: [],
    entreesOuvertes: true,
  };
}

export function pagesInitiales(): Record<string, PageFausse> {
  return {
    [PALMIERS_CENTRE]: {
      horaires: ['matin'],
      source: 'ecole',
      ditLe: jour(-12).slice(0, 10),
      // Lot 3 : ce que NTanova sait déjà (une ligne vue sur place, deux déclarations de l'école).
      equipements: [
        {
          cle: 'cantine',
          nom: null,
          etat: 'absent',
          source: 'ecole',
          ditLe: jour(-12).slice(0, 10),
          precision: 'Les élèves apportent leur repas',
        },
        {
          cle: 'cloture',
          nom: null,
          etat: 'present',
          source: 'terrain',
          ditLe: jour(-20).slice(0, 10),
          precision: null,
        },
        {
          cle: 'electricite',
          nom: null,
          etat: 'present',
          source: 'ecole',
          ditLe: jour(-12).slice(0, 10),
          precision: null,
        },
      ],
      revisionEquipements: '7e000000-0000-4000-8000-000000000011',
    },
    [MANGUIERS_CENTRE]: {
      horaires: ['journee'],
      source: 'administration',
      ditLe: jour(-30).slice(0, 10),
      equipements: [
        {
          cle: 'eau',
          nom: null,
          etat: 'present',
          source: 'terrain',
          ditLe: jour(-30).slice(0, 10),
          precision: null,
        },
      ],
      revisionEquipements: '7e000000-0000-4000-8000-000000000021',
    },
    [MANGUIERS_MPITA]: { horaires: [], source: null, ditLe: null },
  };
}

/** La version de départ des équipements, comme la base la rend (`prive.base_de_rubrique`, rubrique `equipements`). */
export const baseEquipementsDe = (p: PageFausse | undefined) => ({
  facts: (p?.equipements ?? []).map((l) => ({
    key: l.cle,
    label: l.nom,
    value: l.etat,
    source: l.source,
    observed_on: l.ditLe,
    note: l.precision,
  })),
});

/** La version de départ du mot, comme la base la rend (`prive.base_de_rubrique`, rubrique `mot`). */
export const baseMotDe = (m: MotFaux | undefined) => ({
  body: m?.texte ?? null,
  stated_on: m?.ditLe ?? null,
});

/** La version de départ de contact et inscriptions, comme la base la rend (`prive.contact_du_site`). */
export const baseContactDe = (p: PageFausse | undefined) => ({
  public_phone: p?.telephonePublic ?? null,
  agreed_on: p?.accordLe ?? null,
  deadlines: [...(p?.inscriptions ?? [])]
    .sort((a, b) => a.anneeScolaire.localeCompare(b.anneeScolaire))
    .map((d) => ({
      school_year: d.anneeScolaire,
      deadline: d.limite,
      declared_on: d.declareeLe,
    })),
});

/** La version de départ, comme la base la rend (`prive.base_de_rubrique`). */
export const baseDe = (p: PageFausse | undefined) => ({
  shifts: [...(p?.horaires ?? [])].sort(),
  source: p?.source ?? null,
  declared_on: p?.ditLe ?? null,
});

export function lireEtatEcole(): EtatEcoleFaux {
  const garde = localStorage.getItem(CLE_ECOLE);
  if (garde) return JSON.parse(garde) as EtatEcoleFaux;
  const scenario = localStorage.getItem(CLE_SCENARIO);
  return estScenarioBicala(scenario) ? etatBicala(scenario) : etatInitial();
}

export function ecrireEtatEcole(modifier: (e: EtatEcoleFaux) => void): void {
  const e = lireEtatEcole();
  modifier(e);
  localStorage.setItem(CLE_ECOLE, JSON.stringify(e));
}

export function noter(
  e: EtatEcoleFaux,
  action: EvenementMandat['action'],
  x: Pick<MandatFaux, 'etablissementId' | 'etablissement' | 'site' | 'role'> & {
    email?: string | null;
  },
  motif: string | null = null,
): void {
  e.journal.push({
    le: new Date().toISOString(),
    action,
    compte: x.email ?? null,
    etablissementId: x.etablissementId,
    etablissement: x.etablissement,
    site: x.site,
    role: x.role,
    motif,
  });
}

/** Un identifiant stable par adresse : la même personne retrouve le même compte. */
/** Le compte relais et administrateur du faux serveur (`faux/index.ts`) garde son identifiant : l'administration le reconnaît. */
const ID_RELAIS_ADMIN = '00000000-0000-4000-8000-00000000000a';

export const idDuCompte = (email: string) =>
  email.toLowerCase() === 'relais@exemple.test'
    ? ID_RELAIS_ADMIN
    : `00000000-0000-4000-9000-${[...email]
        .reduce((h, c) => (h * 31 + c.charCodeAt(0)) >>> 0, 7)
        .toString(16)
        .padStart(12, '0')
        .slice(-12)}`;

/** La projection publique d'un site (`pagePubliee`), sans panne simulée. */
async function projectionPubliee(siteId: string): Promise<EcolePubliee | null> {
  const e = lireEtatEcole();
  const site = e.sites.find((s) => s.id === siteId);
  if (!site || site.publie === false || !site.actif) return null;
  const propre = e.pagesPubliees?.[siteId];
  let publiee: EcolePubliee | null = propre ? structuredClone(propre) : null;
  if (!publiee && site.numeroPublic) {
    const { catalogueFaux } = await import('./catalogue');
    publiee = (await catalogueFaux.ecoles()).find((x) => x.numero === site.numeroPublic) ?? null;
  }
  // Comme la vraie projection, qui lit le catalogue : une correction acceptée y est déjà, avant toute mise en ligne.
  const page = e.pages?.[siteId];
  if (publiee && page) {
    publiee.horaires = horairesDansLOrdre(page.horaires);
    publiee.equipements = (page.equipements ?? []).map((l, i) => ({
      id: `${siteId}-equipement-${i}`,
      cle: l.cle,
      precision: l.cle === 'autre' ? l.nom : l.precision,
      etat: l.etat,
      source: l.source,
      constateLe: l.ditLe,
      note: null,
    }));
    if ('telephonePublic' in page) {
      publiee.contactPublic =
        page.telephonePublic && page.accordLe
          ? { numero: page.telephonePublic, accordLe: page.accordLe }
          : null;
      const ens = 'numeroEnseigne' in page ? (page.numeroEnseigne ?? null) : publiee.numeroEnseigne;
      publiee.numeroEnseigne = page.telephonePublic
        ? page.telephonePublic === ens
          ? ens
          : null
        : ens;
    } else if ('numeroEnseigne' in page) {
      publiee.numeroEnseigne = page.numeroEnseigne ?? null;
    }
    if ('inscriptions' in page) {
      publiee.inscriptions = (page.inscriptions ?? []).map((d, i) => ({
        id: `${siteId}-inscription-${i}`,
        anneeScolaire: d.anneeScolaire,
        limite: d.limite,
        declareeLe: d.declareeLe,
      }));
    }
    if ('revisionContact' in page) publiee.revisionContact = page.revisionContact ?? null;
  }
  // Lot C2-a : le mot de l'établissement et sa révision, comme la projection : seulement sur une fiche confirmée.
  const mot = e.mots?.[site.etablissementId];
  if (publiee && mot) {
    const montre = site.confirme === true && !!mot.texte && !!mot.ditLe;
    publiee.motDirection = montre ? { texte: mot.texte!, ditLe: mot.ditLe! } : null;
    publiee.revisionMot = montre ? mot.revision : null;
  }
  return publiee;
}

type LectureEnPanne = 'compte' | 'mandats' | 'sites' | 'invitations' | 'publiee' | 'servie';
/** Lot C1, reprise du 05/12 : la fiche servie de chaque site (`pageServie`), figée à sa première lecture. */
export const CLE_PAGE_SERVIE = 'ntanova-faux-ecole-page-servie';
/** Permet à un parcours de figer le HTML brut d'une fiche construite, relu par `lireValeursServies` et le constat admin. */
export const CLE_HTML_SERVIE = 'ntanova-faux-ecole-html-servie';
export const lireHtmlServi = (siteId: string): string | null => {
  const map = JSON.parse(localStorage.getItem(CLE_HTML_SERVIE) ?? '{}') as Record<string, string>;
  return typeof map[siteId] === 'string' ? map[siteId] : null;
};
const lirePagesServies = () =>
  JSON.parse(localStorage.getItem(CLE_PAGE_SERVIE) ?? '{}') as Record<string, PageServie>;
const ecrirePagesServies = (servies: Record<string, PageServie>) =>
  localStorage.setItem(CLE_PAGE_SERVIE, JSON.stringify(servies));
/** Une nouvelle construction : la page servie de ce site sera relue d'après la projection (le constat l'a vue à jour). */
export function reconstruirePageServie(siteId: string): void {
  const servies = lirePagesServies();
  delete servies[siteId];
  ecrirePagesServies(servies);
}
async function enPanne(lecture: LectureEnPanne): Promise<void> {
  const lent = localStorage.getItem('ntanova-faux-ecole-lent') ?? '';
  if (lent.split(',').includes(lecture)) await new Promise((fin) => setTimeout(fin, 20_000));
  const reglage = localStorage.getItem('ntanova-faux-ecole-panne') ?? '';
  if (reglage.split(',').includes(lecture)) throw new Error('503 : service indisponible');
}

type ProfilFaux = {
  nom?: string;
  relais?: StatutRelaisCompte | null;
  admin?: boolean;
  /** Lot E : la création du profil ; par défaut, aujourd'hui. */
  creeLe?: string;
};
function lireProfils(): Record<string, ProfilFaux> {
  try {
    return JSON.parse(localStorage.getItem('ntanova-faux-ecole-profils') ?? '{}') as Record<
      string,
      ProfilFaux
    >;
  } catch {
    return {};
  }
}

async function reseau(): Promise<void> {
  const latence = Number(localStorage.getItem('ntanova-faux-latence') ?? 50);
  await new Promise((fin) => setTimeout(fin, latence));
  if (!navigator.onLine) throw new ErreurReseau('hors ligne');
}

/** `ntanova-faux-ecole-perte` : le geste est reçu, sa réponse se perd (une fois). */
function perdreLaReponse(): void {
  if (localStorage.getItem('ntanova-faux-ecole-perte') === '1') {
    localStorage.removeItem('ntanova-faux-ecole-perte');
    throw new ErreurReseau('réponse perdue');
  }
}

const CLE_SESSION_ONGLET = 'ntanova-faux-ecole-session';

function lireSessionOnglet(): Utilisateur | null {
  try {
    const brut = sessionStorage.getItem(CLE_SESSION_ONGLET);
    if (!brut) return null;
    const u = JSON.parse(brut) as { id?: unknown; email?: unknown } | null;
    return typeof u?.id === 'string' && u.id
      ? { id: u.id, email: typeof u.email === 'string' ? u.email : null }
      : null;
  } catch {
    return null;
  }
}

function ecrireSessionOnglet(u: Utilisateur | null): void {
  try {
    if (u) sessionStorage.setItem(CLE_SESSION_ONGLET, JSON.stringify(u));
    else sessionStorage.removeItem(CLE_SESSION_ONGLET);
  } catch {
    // Stockage refusé : repli mémoire seul.
  }
}

export function creerEspaceEcoleFaux(): PortEspaceEcole {
  poserScenarioBicala();
  let compte: Utilisateur | null = null;
  const rappels = new Set<() => void>();

  const oublier = () => {
    compte = null;
    ecrireSessionOnglet(null);
  };
  /** Un appel authentifié : la session expirée (`ntanova-faux-ecole-fin`) prévient l'écran, comme un 401. */
  const authentifie = async (): Promise<Utilisateur> => {
    await reseau();
    if (compte && localStorage.getItem('ntanova-faux-ecole-fin') === '1') {
      localStorage.removeItem('ntanova-faux-ecole-fin');
      oublier();
      for (const r of rappels) r();
    }
    if (!compte) throw new ErreurSession('session');
    return compte;
  };

  const session: PortSession = {
    async utilisateur() {
      return compte;
    },
    async connecterAvecGoogle() {
      await reseau();
      if (compte) oublier();
      const email = localStorage.getItem('ntanova-faux-ecole-compte') ?? 'directrice@exemple.test';
      compte = { id: idDuCompte(email), email };
      ecrireSessionOnglet(compte);
      return compte;
    },
    async deconnecter() {
      oublier();
    },
    async etat() {
      if (!compte) return 'reconnecter';
      return navigator.onLine ? 'pret' : 'hors_ligne';
    },
  };

  const mandatsOuverts = (e: EtatEcoleFaux, compteId: string): MandatEcole[] =>
    e.mandats
      .filter((m) => m.compteId === compteId && m.statut !== 'retire')
      .map((m) => ({
        id: m.id,
        etablissementId: m.etablissementId,
        etablissement: m.etablissement,
        siteId: m.siteId,
        site: m.site,
        role: m.role,
        statut: m.statut as 'actif' | 'suspendu',
        accordeLe: m.accordeLe,
        delegationContact: m.delegationContact === true,
      }));

  return {
    session,
    compte: () => compte,
    async restaurer() {
      if (compte) return compte;
      compte = lireSessionOnglet();
      return compte;
    },
    surFinDeSession(rappel) {
      rappels.add(rappel);
      return () => void rappels.delete(rappel);
    },
    oublier,

    async monCompte(): Promise<ResumeCompte> {
      const moi = await authentifie();
      await enPanne('compte');
      const cle = (moi.email ?? '').toLowerCase();
      const p = lireProfils()[cle];
      return {
        nom: p?.nom ?? (cle.split('@')[0] || ''),
        relais:
          p?.relais ?? ((lireEtatEcole().candidatures ?? []).includes(cle) ? 'en_attente' : null),
        admin: p?.admin === true,
        creeLe: p?.creeLe ?? new Date().toISOString(),
      };
    },

    async changerNom(brut): Promise<string> {
      // La requête part avec le jeton du compte d'alors, comme le vrai adaptateur (`.eq('id', moi.id)`) : un changement de
      // compte pendant le trajet ne la détourne pas vers le compte suivant.
      const moi = compte;
      await reseau();
      if (!moi) throw new ErreurSession('session');
      // La session expirée (`ntanova-faux-ecole-fin`) se dit encore, comme un 401.
      if (compte === moi && localStorage.getItem('ntanova-faux-ecole-fin') === '1')
        await authentifie();
      // Comme `profiles_avant_ecriture` puis la contrainte `profiles_display_name` (23514 au-delà de 80 caractères).
      const nom = nettoyerNom(brut);
      if ([...nom].length > NOM_AFFICHE_MAX) throw new Error('23514 : nom trop long');
      const cle = (moi.email ?? '').toLowerCase();
      const profils = lireProfils();
      profils[cle] = { ...profils[cle], nom };
      localStorage.setItem('ntanova-faux-ecole-profils', JSON.stringify(profils));
      perdreLaReponse();
      return nom;
    },

    async devenirRelais(): Promise<StatutRelaisCompte> {
      // La requête part avec le jeton du compte d'alors : un changement de compte pendant le trajet ne la détourne pas.
      const moi = compte;
      await reseau();
      if (!moi) throw new ErreurSession('session');
      const cle = (moi.email ?? '').toLowerCase();
      const statut = lireProfils()[cle]?.relais;
      if (statut) return statut;
      ecrireEtatEcole((e) => {
        const candidatures = e.candidatures ?? [];
        if (!candidatures.includes(cle)) e.candidatures = [...candidatures, cle];
      });
      if (localStorage.getItem('ntanova-faux-ecole-perte') === '1') {
        localStorage.removeItem('ntanova-faux-ecole-perte');
        throw new ErreurReseau('réponse perdue');
      }
      return 'en_attente';
    },

    async accepterInvitation(jeton) {
      const moi = await authentifie();
      if (!/^[0-9a-f]{64}$/.test(jeton)) throw new ErreurInvitation('inconnue');
      return accepterFaux(moi, (i) => i.jeton === jeton);
    },

    async mesInvitations() {
      const moi = await authentifie();
      await enPanne('invitations');
      const email = moi.email?.toLowerCase() ?? '';
      const e = lireEtatEcole();
      return e.invitations
        .filter(
          (i) =>
            email &&
            i.email === email &&
            i.statut === 'en_attente' &&
            new Date(i.expireLe) > new Date() &&
            (i.siteId === null || e.sites.find((s) => s.id === i.siteId)?.actif === true),
        )
        .map((i) => ({
          id: i.id,
          etablissementId: i.etablissementId,
          etablissement: i.etablissement,
          siteId: i.siteId,
          site: i.site,
          role: i.role,
          creeeLe: i.creeeLe,
          expireLe: i.expireLe,
        }));
    },

    async apercuInvitation(jeton) {
      const moi = await authentifie();
      if (!/^[0-9a-f]{64}$/.test(jeton)) throw new ErreurInvitation('inconnue');
      const e = lireEtatEcole();
      const i = e.invitations.find((x) => x.jeton === jeton);
      if (!i) throw new ErreurInvitation('inconnue');
      const deja = i.statut === 'acceptee' && i.accepteePar === moi.id;
      if (!deja) {
        const refus = refusFaux(e, i, moi);
        if (refus) throw refus;
      }
      return {
        id: i.id,
        etablissement: i.etablissement,
        site: i.site,
        role: i.role,
        expireLe: i.expireLe,
        dejaAcceptee: deja,
      };
    },

    async accepterMonInvitation(invitationId) {
      const moi = await authentifie();
      const email = moi.email?.toLowerCase() ?? '';
      return accepterFaux(
        moi,
        (i) => i.id === invitationId && (i.email === email || i.accepteePar === moi.id),
      );
    },

    async refuserMonInvitation(invitationId) {
      const moi = await authentifie();
      const email = moi.email?.toLowerCase() ?? '';
      refuserFaux(
        moi,
        (i) =>
          i.id === invitationId &&
          (i.email === email ||
            i.accepteePar === moi.id ||
            (i.statut === 'refusee' && i.refuseePar === moi.id)),
      );
      perdreLaReponse();
    },

    async refuserInvitation(jeton) {
      const moi = await authentifie();
      if (!/^[0-9a-f]{64}$/.test(jeton)) throw new ErreurInvitation('inconnue');
      refuserFaux(moi, (i) => i.jeton === jeton);
      perdreLaReponse();
    },

    async quitterEcole(etablissementId): Promise<DepartEcole> {
      const moi = await authentifie();
      let rendu: DepartEcole | null = null;
      ecrireEtatEcole((e) => {
        const ouverts = e.mandats.filter(
          (m) =>
            m.compteId === moi.id && m.etablissementId === etablissementId && m.statut !== 'retire',
        );
        const departs = (e.departs ??= []);
        if (ouverts.length === 0) {
          const deja = departs.some(
            (d) => d.compteId === moi.id && d.etablissementId === etablissementId,
          );
          const nom = e.mandats.find((m) => m.etablissementId === etablissementId)?.etablissement;
          if (deja && nom) rendu = { etablissement: nom, accesFermes: 0, dejaParti: true };
          return;
        }
        for (const m of ouverts) {
          m.statut = 'retire';
          noter(e, 'mandat_quitte', m, 'quitté par le titulaire');
        }
        departs.push({ compteId: moi.id, etablissementId });
        const premier = ouverts[0]!;
        const restait = e.mandats.some(
          (m) =>
            m.etablissementId === etablissementId &&
            m.role === 'responsable' &&
            m.statut === 'actif',
        );
        if (ouverts.some((m) => m.role === 'responsable') && !restait) {
          const reprises = (e.reprises ??= []);
          if (!reprises.some((r) => r.etablissementId === etablissementId && !r.close)) {
            reprises.push({
              etablissementId,
              etablissement: premier.etablissement,
              partiPar: moi.email,
              signaleeLe: new Date().toISOString(),
              close: false,
            });
            noter(
              e,
              'ecole_a_reprendre',
              { ...premier, site: null, role: 'responsable' },
              'dernier responsable parti',
            );
          }
        }
        rendu = {
          etablissement: premier.etablissement,
          accesFermes: ouverts.length,
          dejaParti: false,
        };
      });
      if (!rendu) throw new ErreurDepart('aucun accès');
      perdreLaReponse();
      return rendu;
    },

    async mesMandats() {
      const moi = await authentifie();
      await enPanne('mandats');
      return mandatsOuverts(lireEtatEcole(), moi.id);
    },

    async permissions(siteId) {
      const moi = await authentifie();
      const e = lireEtatEcole();
      const site = e.sites.find((s) => s.id === siteId);
      const actifs = e.mandats.filter(
        (m) =>
          site?.actif &&
          m.compteId === moi.id &&
          m.statut === 'actif' &&
          m.etablissementId === site.etablissementId &&
          (m.siteId === null || m.siteId === site.id),
      );
      return {
        proposer_site: actifs.length > 0,
        proposer_commun: actifs.some((m) => m.siteId === null),
        autoriser_contact: actifs.some(
          (m) => m.role === 'responsable' || m.delegationContact === true,
        ),
        engager_frais: false,
      };
    },

    async sitesProposables() {
      const moi = await authentifie();
      await enPanne('sites');
      const e = lireEtatEcole();
      return e.sites
        .filter((s) => s.actif && mandatActif(e, moi.id, s.id))
        .map((s) => ({
          siteId: s.id,
          etablissementId: s.etablissementId,
          etablissement: s.etablissement,
          site: s.site,
          numeroPublic: s.numeroPublic ?? null,
          publie: s.publie ?? true,
        }));
    },

    async pagePubliee(siteId) {
      // La vraie lecture est celle d'un visiteur (projection publique) : ni session ni mandat ne la changent.
      await enPanne('publiee');
      return projectionPubliee(siteId);
    },

    async pageServie(numeroPublic) {
      // Lot C1, reprise du 05/12 : la fiche servie est figée à sa construction. La première lecture d'un site la fige
      // d'après la projection ; la retirer de `CLE_PAGE_SERVIE` vaut une nouvelle construction.
      await enPanne('servie');
      if (!/^[0-9]+$/.test(numeroPublic)) throw new ErreurReseau('Numéro public douteux.');
      // La construction a lu le catalogue d'alors : l'état du faux est gardé tel quel, pour que les changements suivants
      // (une saisie de NTanova, une acceptation) se posent sur lui sans reconstruire la page servie.
      if (!localStorage.getItem(CLE_ECOLE)) ecrireEtatEcole(() => {});
      const site = lireEtatEcole().sites.find((s) => s.numeroPublic === numeroPublic);
      if (!site) return { etat: 'absente' };
      const html = lireHtmlServi(site.id);
      if (html !== null) {
        const valeurs = lireValeursServies(html);
        if (!valeurs) throw new ErreurReseau('La page en ligne ne dit pas ses valeurs.');
        return { etat: 'lue', ...valeurs };
      }
      const servies = lirePagesServies();
      if (!servies[site.id]) {
        const p = await projectionPubliee(site.id);
        const inscriptions = (p?.inscriptions ?? []).map((d) => ({
          anneeScolaire: d.anneeScolaire,
          limite: d.limite,
        }));
        const affichee = repartirInscriptions(inscriptions, jourDuCongo()).visible;
        servies[site.id] = p
          ? {
              etat: 'lue',
              horaires: horairesDansLOrdre(p.horaires),
              equipements: (p.equipements ?? []).map((q) => ({
                cle: q.cle,
                nom: q.cle === 'autre' ? (q.precision ?? null) : null,
                etat: q.etat,
              })),
              mot: p.etat === 'verifiee' ? (p.motDirection?.texte ?? null) : null,
              contact: {
                telephonePublic: p.contactPublic?.numero ?? null,
                numeroEnseigne: p.numeroEnseigne,
                confirme: p.etat === 'verifiee',
                inscriptions,
                inscriptionAffichee: affichee
                  ? { anneeScolaire: affichee.anneeScolaire, limite: affichee.limite }
                  : null,
              },
            }
          : { etat: 'absente' };
        ecrirePagesServies(servies);
      }
      return structuredClone(servies[site.id]!);
    },

    async pageHoraires(siteId): Promise<PageHoraires> {
      const moi = await authentifie();
      const e = lireEtatEcole();
      const site = e.sites.find((s) => s.id === siteId);
      if (!site || !mandatActif(e, moi.id, siteId)) throw new ErreurProposition('sans_mandat');
      const page = (e.pages ?? pagesInitiales())[siteId];
      return {
        siteId,
        etablissement: site.etablissement,
        site: site.site,
        numeroPublic: site.numeroPublic ?? null,
        publie: site.publie ?? true,
        horaires: horairesDansLOrdre(page?.horaires),
        source: page?.source ?? null,
        ditLe: page?.ditLe ?? null,
        base: baseDe(page),
        entreesOuvertes: e.entreesOuvertes ?? true,
      };
    },

    async propositions(siteId): Promise<PropositionHoraires[]> {
      const moi = await authentifie();
      const e = lireEtatEcole();
      const site = e.sites.find((s) => s.id === siteId);
      if (!site || !mandatActif(e, moi.id, siteId)) throw new ErreurProposition('sans_mandat');
      return (e.propositions ?? [])
        .filter(
          (p) =>
            p.siteId === siteId &&
            p.etablissementId === site.etablissementId &&
            rubriqueDe(p) === 'horaires',
        )
        .sort((a, b) => b.envoyeeLe.localeCompare(a.envoyeeLe))
        .map((p) => ({
          id: p.id,
          statut: p.statut,
          depart: p.depart,
          propose: p.propose,
          envoyeeLe: p.envoyeeLe,
          changeeLe: p.changeeLe,
          message: p.statut === 'precision_demandee' || p.statut === 'refusee' ? p.message : null,
          mienne: p.auteur === moi.id,
          version: p.version,
          accepteeLe: p.accepteeLe ?? null,
          enLigneLe: p.enLigneLe ?? null,
          dialogue: p.dialogue ?? [],
        }));
    },

    async proposerHoraires(envoi) {
      const moi = await authentifie();
      const horaires = horairesDansLOrdre(envoi.horaires);
      if (horaires.length === 0) throw new ErreurProposition('saisie');
      let resultat: { id: string; statut: StatutProposition; rejouee: boolean } | null = null;
      let refus: ErreurProposition | null = null;
      ecrireEtatEcole((e) => {
        e.propositions ??= [];
        e.pages ??= pagesInitiales();
        const deja = e.propositions.find((p) => p.id === envoi.id);
        if (deja) {
          const meme =
            deja.auteur === moi.id &&
            deja.siteId === envoi.siteId &&
            deja.propose.join() === horaires.join();
          if (meme) resultat = { id: deja.id, statut: deja.statut, rejouee: true };
          else refus = new ErreurProposition('a_relire');
          return;
        }
        if (e.entreesOuvertes === false) return void (refus = new ErreurProposition('suspendu'));
        const site = e.sites.find((s) => s.id === envoi.siteId);
        if (!site?.actif || !mandatActif(e, moi.id, envoi.siteId))
          return void (refus = new ErreurProposition('sans_mandat'));
        const page = e.pages[envoi.siteId];
        const base = JSON.stringify(baseDe(page));
        if (JSON.stringify(envoi.base) !== base)
          return void (refus = new ErreurProposition('a_relire'));
        if ([...horaires].sort().join() === [...(page?.horaires ?? [])].sort().join())
          return void (refus = new ErreurProposition('saisie'));
        if (
          e.propositions.some(
            (p) =>
              p.siteId === envoi.siteId &&
              rubriqueDe(p) === 'horaires' &&
              (p.statut === 'envoyee' || p.statut === 'precision_demandee'),
          )
        )
          return void (refus = new ErreurProposition('deja_en_attente'));
        const maintenant = new Date().toISOString();
        e.propositions.push({
          id: envoi.id,
          rubrique: 'horaires',
          siteId: envoi.siteId,
          etablissementId: site.etablissementId,
          auteur: moi.id,
          base,
          depart: horairesDansLOrdre(page?.horaires),
          propose: horaires,
          statut: 'envoyee',
          envoyeeLe: maintenant,
          changeeLe: maintenant,
          message: null,
          version: 1,
        });
        resultat = { id: envoi.id, statut: 'envoyee', rejouee: false };
      });
      if (refus) throw refus;
      if (localStorage.getItem('ntanova-faux-ecole-perte') === '1') {
        localStorage.removeItem('ntanova-faux-ecole-perte');
        throw new ErreurReseau('réponse perdue');
      }
      if (!resultat) throw new Error('Réponse vide');
      return resultat;
    },

    // Lot 3 : les équipements et services, d'après `20261206100000_equipements_proposes_par_l_ecole.sql`.

    async pageEquipements(siteId): Promise<PageEquipements> {
      const moi = await authentifie();
      const e = lireEtatEcole();
      const site = e.sites.find((s) => s.id === siteId);
      if (!site || !mandatActif(e, moi.id, siteId)) throw new ErreurProposition('sans_mandat');
      const page = (e.pages ?? pagesInitiales())[siteId];
      return {
        siteId,
        etablissement: site.etablissement,
        site: site.site,
        numeroPublic: site.numeroPublic ?? null,
        publie: site.publie ?? true,
        lignes: [...(page?.equipements ?? [])],
        base: baseEquipementsDe(page),
        entreesOuvertes: e.entreesOuvertes ?? true,
      };
    },

    async propositionsEquipements(siteId): Promise<PropositionEquipements[]> {
      const moi = await authentifie();
      const e = lireEtatEcole();
      const site = e.sites.find((s) => s.id === siteId);
      if (!site || !mandatActif(e, moi.id, siteId)) throw new ErreurProposition('sans_mandat');
      return (e.propositions ?? [])
        .filter(
          (p) =>
            p.siteId === siteId &&
            p.etablissementId === site.etablissementId &&
            rubriqueDe(p) === 'equipements',
        )
        .sort((a, b) => b.envoyeeLe.localeCompare(a.envoyeeLe))
        .map((p) => ({
          id: p.id,
          statut: p.statut,
          depart: p.departEquipements ?? [],
          changements: p.changements ?? [],
          envoyeeLe: p.envoyeeLe,
          changeeLe: p.changeeLe,
          message: p.statut === 'precision_demandee' || p.statut === 'refusee' ? p.message : null,
          mienne: p.auteur === moi.id,
          version: p.version,
          accepteeLe: p.accepteeLe ?? null,
          enLigneLe: p.enLigneLe ?? null,
          dialogue: p.dialogue ?? [],
        }));
    },

    async proposerEquipements(envoi) {
      const moi = await authentifie();
      const changements = changementsNormalises(envoi.changements);
      if (changements.length === 0) throw new ErreurProposition('saisie');
      let resultat: { id: string; statut: StatutProposition; rejouee: boolean } | null = null;
      let refus: ErreurProposition | null = null;
      ecrireEtatEcole((e) => {
        e.propositions ??= [];
        e.pages ??= pagesInitiales();
        const deja = e.propositions.find((p) => p.id === envoi.id);
        if (deja) {
          const meme =
            deja.auteur === moi.id &&
            deja.siteId === envoi.siteId &&
            rubriqueDe(deja) === 'equipements' &&
            JSON.stringify(deja.changements) === JSON.stringify(changements);
          if (meme) resultat = { id: deja.id, statut: deja.statut, rejouee: true };
          else refus = new ErreurProposition('a_relire');
          return;
        }
        if (e.entreesOuvertes === false) return void (refus = new ErreurProposition('suspendu'));
        const site = e.sites.find((s) => s.id === envoi.siteId);
        if (!site?.actif || !mandatActif(e, moi.id, envoi.siteId))
          return void (refus = new ErreurProposition('sans_mandat'));
        const page = e.pages[envoi.siteId];
        const base = JSON.stringify(baseEquipementsDe(page));
        if (JSON.stringify(envoi.base) !== base)
          return void (refus = new ErreurProposition('a_relire'));
        const lignes = page?.equipements ?? [];
        if (changements.some((c) => changementInutile(ligneDe(lignes, c), c)))
          return void (refus = new ErreurProposition('saisie'));
        if (
          e.propositions.some(
            (p) =>
              p.siteId === envoi.siteId &&
              rubriqueDe(p) === 'equipements' &&
              (p.statut === 'envoyee' || p.statut === 'precision_demandee'),
          )
        )
          return void (refus = new ErreurProposition('deja_en_attente'));
        const maintenant = new Date().toISOString();
        e.propositions.push({
          id: envoi.id,
          rubrique: 'equipements',
          siteId: envoi.siteId,
          etablissementId: site.etablissementId,
          auteur: moi.id,
          base,
          depart: [],
          propose: [],
          departEquipements: [...lignes],
          changements,
          statut: 'envoyee',
          envoyeeLe: maintenant,
          changeeLe: maintenant,
          message: null,
          version: 1,
        });
        resultat = { id: envoi.id, statut: 'envoyee', rejouee: false };
      });
      if (refus) throw refus;
      if (localStorage.getItem('ntanova-faux-ecole-perte') === '1') {
        localStorage.removeItem('ntanova-faux-ecole-perte');
        throw new ErreurReseau('réponse perdue');
      }
      if (!resultat) throw new Error('Réponse vide');
      return resultat;
    },

    // Lot C2-a : le mot de la direction, d'après `20261207100000_mot_propose_par_l_ecole.sql`. Commun à l'établissement :
    // tout mandat du site le lit, seul un mandat de portée établissement le propose.

    async pageMot(siteId): Promise<PageMot> {
      const moi = await authentifie();
      const e = lireEtatEcole();
      const site = e.sites.find((s) => s.id === siteId);
      if (!site || !mandatActif(e, moi.id, siteId)) throw new ErreurProposition('sans_mandat');
      const mot = e.mots?.[site.etablissementId];
      return {
        siteId,
        etablissementId: site.etablissementId,
        etablissement: site.etablissement,
        site: site.site,
        numeroPublic: site.numeroPublic ?? null,
        publie: site.publie ?? true,
        texte: mot?.texte ?? null,
        ditLe: mot?.ditLe ?? null,
        source: mot?.texte ? mot.source : null,
        base: baseMotDe(mot),
        entreesOuvertes: e.entreesOuvertes ?? true,
        peutProposer: mandatCommun(e, moi.id, site.etablissementId),
        // Un mandat de site ne lit, des autres sites, que les publiés (relecture de la PR 289).
        sites: e.sites
          .filter(
            (s) =>
              s.etablissementId === site.etablissementId &&
              s.actif &&
              (s.id === siteId ||
                (s.publie ?? true) ||
                mandatCommun(e, moi.id, site.etablissementId)),
          )
          .sort((a, b) => a.site.localeCompare(b.site, 'fr'))
          .map((s) => ({
            siteId: s.id,
            site: s.site,
            numeroPublic: s.numeroPublic ?? null,
            publie: s.publie ?? true,
            confirme: s.confirme === true,
            montreLeMot: (s.publie ?? true) && s.confirme === true,
          })),
      };
    },

    async propositionsMot(siteId): Promise<PropositionMot[]> {
      const moi = await authentifie();
      const e = lireEtatEcole();
      const site = e.sites.find((s) => s.id === siteId);
      if (!site || !mandatActif(e, moi.id, siteId)) throw new ErreurProposition('sans_mandat');
      if (!mandatCommun(e, moi.id, site.etablissementId)) return [];
      return (e.propositions ?? [])
        .filter((p) => p.etablissementId === site.etablissementId && rubriqueDe(p) === 'mot')
        .sort((a, b) => b.envoyeeLe.localeCompare(a.envoyeeLe))
        .map((p) => ({
          id: p.id,
          statut: p.statut,
          depart: p.departMot ?? { texte: null, ditLe: null },
          propose: p.proposeMot ?? null,
          envoyeeLe: p.envoyeeLe,
          changeeLe: p.changeeLe,
          message: p.statut === 'precision_demandee' || p.statut === 'refusee' ? p.message : null,
          mienne: p.auteur === moi.id,
          version: p.version,
          accepteeLe: p.accepteeLe ?? null,
          enLigneLe: p.enLigneLe ?? null,
          dialogue: p.dialogue ?? [],
        }));
    },

    async proposerMot(envoi) {
      const moi = await authentifie();
      const texte = envoi.texte === null ? null : texteDuMot(envoi.texte);
      if (texte === '' || (texte !== null && signes(texte) > LONGUEUR_MAX_MOT))
        throw new ErreurProposition('saisie');
      let resultat: { id: string; statut: StatutProposition; rejouee: boolean } | null = null;
      let refus: ErreurProposition | null = null;
      ecrireEtatEcole((e) => {
        e.propositions ??= [];
        const deja = e.propositions.find((p) => p.id === envoi.id);
        if (deja) {
          const meme =
            deja.auteur === moi.id &&
            deja.siteId === envoi.siteId &&
            rubriqueDe(deja) === 'mot' &&
            (deja.proposeMot ?? null) === texte;
          if (meme) resultat = { id: deja.id, statut: deja.statut, rejouee: true };
          else refus = new ErreurProposition('a_relire');
          return;
        }
        if (e.entreesOuvertes === false) return void (refus = new ErreurProposition('suspendu'));
        const site = e.sites.find((s) => s.id === envoi.siteId);
        if (!site?.actif || !mandatCommun(e, moi.id, site.etablissementId))
          return void (refus = new ErreurProposition('sans_mandat'));
        const mot = e.mots?.[site.etablissementId];
        const base = JSON.stringify(baseMotDe(mot));
        if (JSON.stringify(envoi.base) !== base)
          return void (refus = new ErreurProposition('a_relire'));
        if (texte === (mot?.texte ?? null)) return void (refus = new ErreurProposition('saisie'));
        if (
          e.propositions.some(
            (p) =>
              p.etablissementId === site.etablissementId &&
              rubriqueDe(p) === 'mot' &&
              (p.statut === 'envoyee' || p.statut === 'precision_demandee'),
          )
        )
          return void (refus = new ErreurProposition('deja_en_attente'));
        const maintenant = new Date().toISOString();
        e.propositions.push({
          id: envoi.id,
          rubrique: 'mot',
          siteId: envoi.siteId,
          etablissementId: site.etablissementId,
          auteur: moi.id,
          base,
          depart: [],
          propose: [],
          departMot: { texte: mot?.texte ?? null, ditLe: mot?.ditLe ?? null },
          proposeMot: texte,
          statut: 'envoyee',
          envoyeeLe: maintenant,
          changeeLe: maintenant,
          message: null,
          version: 1,
        });
        resultat = { id: envoi.id, statut: 'envoyee', rejouee: false };
      });
      if (refus) throw refus;
      perdreLaReponse();
      if (!resultat) throw new Error('Réponse vide');
      return resultat;
    },

    // Lot C2-b : contact et inscriptions (portée site, `proposer_site`).

    async pageContact(siteId): Promise<PageContact> {
      const moi = await authentifie();
      const e = lireEtatEcole();
      const site = e.sites.find((s) => s.id === siteId);
      if (!site || !mandatActif(e, moi.id, siteId)) throw new ErreurProposition('sans_mandat');
      const page = (e.pages ?? pagesInitiales())[siteId];
      const base = baseContactDe(page);
      return {
        siteId,
        etablissementId: site.etablissementId,
        etablissement: site.etablissement,
        site: site.site,
        numeroPublic: site.numeroPublic ?? null,
        publie: site.publie ?? true,
        confirme: site.confirme === true,
        telephonePublic: page?.telephonePublic ?? null,
        accordLe: page?.accordLe ?? null,
        sourceTelephone: page?.telephonePublic ? (page.sourceTelephone ?? 'administration') : null,
        numeroEnseigne: page?.numeroEnseigne ?? null,
        inscriptions: contactDeLaBase(base).inscriptions,
        base,
        entreesOuvertes: e.entreesOuvertes ?? true,
        peutAutoriserTelephone: mandatAutoriseContact(e, moi.id, siteId),
      };
    },

    async propositionsContact(siteId): Promise<PropositionContact[]> {
      const moi = await authentifie();
      const e = lireEtatEcole();
      const site = e.sites.find((s) => s.id === siteId);
      if (!site || !mandatActif(e, moi.id, siteId)) throw new ErreurProposition('sans_mandat');
      return (e.propositions ?? [])
        .filter(
          (p) =>
            p.siteId === siteId &&
            p.etablissementId === site.etablissementId &&
            rubriqueDe(p) === 'contact',
        )
        .sort((a, b) => b.envoyeeLe.localeCompare(a.envoyeeLe))
        .map((p) => ({
          id: p.id,
          statut: p.statut,
          depart: p.departContact ?? { telephonePublic: null, accordLe: null, inscriptions: [] },
          propose: p.proposeContact ?? { telephone: null, inscriptions: [] },
          envoyeeLe: p.envoyeeLe,
          changeeLe: p.changeeLe,
          message: p.statut === 'precision_demandee' || p.statut === 'refusee' ? p.message : null,
          mienne: p.auteur === moi.id,
          version: p.version,
          accepteeLe: p.accepteeLe ?? null,
          enLigneLe: p.enLigneLe ?? null,
          dialogue: p.dialogue ?? [],
        }));
    },

    async proposerContact(envoi) {
      const moi = await authentifie();
      const norm = normaliserProposeContact(envoi.propose);
      let resultat: { id: string; statut: StatutProposition; rejouee: boolean } | null = null;
      let refus: ErreurProposition | null = null;
      ecrireEtatEcole((e) => {
        e.propositions ??= [];
        e.pages ??= pagesInitiales();
        const deja = e.propositions.find((p) => p.id === envoi.id);
        if (deja) {
          const meme =
            deja.auteur === moi.id &&
            deja.siteId === envoi.siteId &&
            rubriqueDe(deja) === 'contact' &&
            JSON.stringify(deja.proposeContact) === JSON.stringify(norm);
          if (meme) resultat = { id: deja.id, statut: deja.statut, rejouee: true };
          else refus = new ErreurProposition('a_relire');
          return;
        }
        if (e.entreesOuvertes === false) return void (refus = new ErreurProposition('suspendu'));
        const site = e.sites.find((s) => s.id === envoi.siteId);
        if (!site?.actif || !mandatActif(e, moi.id, envoi.siteId))
          return void (refus = new ErreurProposition('sans_mandat'));
        if (norm.telephone !== null && !mandatAutoriseContact(e, moi.id, envoi.siteId))
          return void (refus = new ErreurProposition('sans_mandat'));
        const page = e.pages[envoi.siteId];
        const baseObj = baseContactDe(page);
        const base = JSON.stringify(baseObj);
        if (JSON.stringify(envoi.base) !== base)
          return void (refus = new ErreurProposition('a_relire'));
        const depart = contactDeLaBase(baseObj);
        if (erreurContact(depart, norm)) return void (refus = new ErreurProposition('saisie'));
        if (
          e.propositions.some(
            (p) =>
              p.siteId === envoi.siteId &&
              rubriqueDe(p) === 'contact' &&
              (p.statut === 'envoyee' || p.statut === 'precision_demandee'),
          )
        )
          return void (refus = new ErreurProposition('deja_en_attente'));
        const maintenant = new Date().toISOString();
        e.propositions.push({
          id: envoi.id,
          rubrique: 'contact',
          siteId: envoi.siteId,
          etablissementId: site.etablissementId,
          auteur: moi.id,
          base,
          depart: [],
          propose: [],
          departContact: depart,
          proposeContact: norm,
          statut: 'envoyee',
          envoyeeLe: maintenant,
          changeeLe: maintenant,
          message: null,
          version: 1,
        });
        resultat = { id: envoi.id, statut: 'envoyee', rejouee: false };
      });
      if (refus) throw refus;
      perdreLaReponse();
      if (!resultat) throw new Error('Réponse vide');
      return resultat;
    },

    async retirerProposition(id, version) {
      const moi = await authentifie();
      let refus: ErreurProposition | null = null;
      let statut: StatutProposition = 'retiree';
      ecrireEtatEcole((e) => {
        const p = (e.propositions ?? []).find((x) => x.id === id && x.auteur === moi.id);
        if (!p) return void (refus = new ErreurProposition('introuvable'));
        if (!mandatPourLaProposition(e, moi.id, p))
          return void (refus = new ErreurProposition('sans_mandat'));
        if (p.statut === 'retiree') return;
        if ((p.statut !== 'envoyee' && p.statut !== 'precision_demandee') || p.version !== version)
          return void (refus = new ErreurProposition('a_relire'));
        Object.assign(p, {
          statut: 'retiree',
          changeeLe: new Date().toISOString(),
          version: p.version + 1,
        });
        statut = p.statut;
      });
      if (refus) throw refus;
      return statut;
    },

    async repondreProposition(reponse) {
      const moi = await authentifie();
      const texte = reponse.texte.trim();
      if (texte.length < 3 || texte.length > 1000) throw new ErreurProposition('saisie');
      let refus: ErreurProposition | null = null;
      let rendu: { statut: StatutProposition; version: number; rejouee: boolean } | null = null;
      ecrireEtatEcole((e) => {
        const p = (e.propositions ?? []).find((x) => x.id === reponse.propositionId);
        if (!p) return void (refus = new ErreurProposition('introuvable'));
        if (!mandatPourLaProposition(e, moi.id, p))
          return void (refus = new ErreurProposition('sans_mandat'));
        const deja = (p.dialogue ?? []).find((m) => m.id === reponse.id);
        if (deja) {
          if (deja.texte === texte) rendu = { statut: p.statut, version: p.version, rejouee: true };
          else refus = new ErreurProposition('a_relire');
          return;
        }
        if (p.statut !== 'precision_demandee' || p.version !== reponse.version)
          return void (refus = new ErreurProposition('a_relire'));
        const maintenant = new Date().toISOString();
        p.dialogue = [
          ...(p.dialogue ?? []),
          { id: reponse.id, le: maintenant, auteur: 'ecole', genre: 'reponse', texte },
        ];
        Object.assign(p, {
          statut: 'envoyee',
          message: null,
          changeeLe: maintenant,
          version: p.version + 1,
        });
        rendu = { statut: p.statut, version: p.version, rejouee: false };
      });
      if (refus) throw refus;
      if (localStorage.getItem('ntanova-faux-ecole-perte') === '1') {
        localStorage.removeItem('ntanova-faux-ecole-perte');
        throw new ErreurReseau('réponse perdue');
      }
      if (!rendu) throw new Error('Réponse vide');
      return rendu;
    },

    async etatEditeur(siteId) {
      const moi = await authentifie();
      const e = lireEtatEcole();
      const site = e.sites.find((s) => s.id === siteId);
      if (!site?.actif || !mandatActif(e, moi.id, siteId))
        throw new ErreurProposition('sans_mandat');
      return construireEtatEditeurFaux(e, moi.id, site);
    },

    async propositionsSite(siteId) {
      const moi = await authentifie();
      const e = lireEtatEcole();
      const site = e.sites.find((s) => s.id === siteId);
      if (!site?.actif || !mandatActif(e, moi.id, siteId))
        throw new ErreurProposition('sans_mandat');
      const peutCommun = mandatCommun(e, moi.id, site.etablissementId);
      return (e.propositions ?? [])
        .filter((p) => {
          const r = rubriqueDe(p);
          return estRubriqueCommune(r)
            ? peutCommun && p.etablissementId === site.etablissementId
            : p.siteId === siteId;
        })
        .sort((a, b) => b.envoyeeLe.localeCompare(a.envoyeeLe))
        .map((p): PropositionGenerique => ({
          id: p.id,
          rubrique: rubriqueDe(p),
          batchId: p.batchId ?? null,
          urgent: p.urgent === true,
          motifUrgent: p.motifUrgent ?? null,
          statut: p.statut,
          base: p.departGenerique ?? null,
          propose: p.proposeGenerique ?? null,
          envoyeeLe: p.envoyeeLe,
          changeeLe: p.changeeLe,
          message: p.statut === 'precision_demandee' || p.statut === 'refusee' ? p.message : null,
          mienne: p.auteur === moi.id,
          version: p.version,
          accepteeLe: p.accepteeLe ?? null,
          enLigneLe: p.enLigneLe ?? null,
          dialogue: p.dialogue ?? [],
        }));
    },

    async proposerRubrique(envoi) {
      const moi = await authentifie();
      const [res] = insererPropositionsFausses(moi.id, envoi.siteId, [envoi], null, false, null);
      perdreLaReponse();
      if (!res) throw new Error('Réponse vide');
      return { id: res.id, statut: res.statut, rejouee: res.rejouee };
    },

    async proposerLot(envoi) {
      const moi = await authentifie();
      const res = insererPropositionsFausses(
        moi.id,
        envoi.siteId,
        envoi.items,
        envoi.batchId,
        false,
        null,
      );
      perdreLaReponse();
      return res;
    },

    async proposerRetraitUrgent(envoi) {
      const moi = await authentifie();
      const [res] = insererPropositionsFausses(
        moi.id,
        envoi.siteId,
        [{ id: envoi.id, rubrique: envoi.rubrique, base: envoi.base, propose: envoi.propose }],
        null,
        true,
        envoi.motif,
      );
      perdreLaReponse();
      if (!res) throw new Error('Réponse vide');
      return { id: res.id, statut: res.statut, rejouee: res.rejouee };
    },

    async televerserImageEcole(siteId, image) {
      const moi = await authentifie();
      const e = lireEtatEcole();
      if (!mandatActif(e, moi.id, siteId)) throw new ErreurProposition('sans_mandat');
      const ext = image.mime === 'image/jpeg' ? 'jpg' : 'webp';
      const id = crypto.randomUUID();
      const storagePath = `propositions/${siteId}/${id}.${ext}`;
      const thumbPath = `propositions/${siteId}/${id}-mini.${ext}`;
      const dataUrl = await new Promise<string>((resolve) => {
        const reader = new FileReader();
        reader.onload = () => resolve(typeof reader.result === 'string' ? reader.result : '');
        reader.onerror = () => resolve('');
        reader.readAsDataURL(image.plein);
      });
      ecrireEtatEcole((etat) => {
        etat.fichiersPrives ??= {};
        etat.fichiersPrives[storagePath] = dataUrl;
        etat.fichiersPrives[thumbPath] = dataUrl;
      });
      return { storagePath, thumbPath, apercuUrl: dataUrl || URL.createObjectURL(image.plein) };
    },

    async supprimerBrouillonsImages(chemins) {
      await authentifie();
      ecrireEtatEcole((etat) => {
        if (!etat.fichiersPrives) return;
        for (const c of chemins) delete etat.fichiersPrives[c];
      });
    },

    async urlImagePrivee(chemin) {
      await authentifie();
      const e = lireEtatEcole();
      return e.fichiersPrives?.[chemin] ?? null;
    },

    async divisionsGeographiques() {
      await authentifie();
      return DIVISIONS_FAUSSES;
    },
  };
}

export const DIVISIONS_FAUSSES: DivisionOption[] = [
  { id: '00000000-0000-4000-8000-00000000d101', nom: 'Tié-Tié', chemin: 'Pointe-Noire · Tié-Tié' },
  { id: '00000000-0000-4000-8000-00000000d102', nom: 'Lumumba', chemin: 'Pointe-Noire · Lumumba' },
  {
    id: '00000000-0000-4000-8000-00000000d103',
    nom: 'Loandjili',
    chemin: 'Pointe-Noire · Loandjili',
  },
  {
    id: '00000000-0000-4000-8000-00000000d104',
    nom: 'Mpita',
    chemin: 'Pointe-Noire · Lumumba · Mpita',
  },
  {
    id: '00000000-0000-4000-8000-00000000d201',
    nom: 'Poto-Poto',
    chemin: 'Brazzaville · Poto-Poto',
  },
  {
    id: '00000000-0000-4000-8000-00000000d202',
    nom: 'Moungali',
    chemin: 'Brazzaville · Moungali',
  },
  { id: '00000000-0000-4000-8000-00000000d203', nom: 'Bacongo', chemin: 'Brazzaville · Bacongo' },
  {
    id: '00000000-0000-4000-8000-00000000d204',
    nom: 'Plateau',
    chemin: 'Brazzaville · Bacongo · Plateau',
  },
];

export function etatEtablissementFaux(
  e: EtatEcoleFaux,
  site: SiteFaux,
): IdentiteEtablissementFausse {
  const existant = e.etablissements?.[site.etablissementId];
  if (existant) return existant;
  const pub = e.pagesPubliees?.[site.id];
  return {
    identite: {
      nom: pub?.nom ?? site.etablissement,
      sigle: pub?.sigle ?? null,
      typeEcole: pub?.typeEcole ?? 'privee',
      fondeeEn: pub?.fondeeEn ?? null,
      siteWeb: pub?.siteWeb ?? null,
      facebookUrl: pub?.facebookUrl ?? null,
      facebookPublic: Boolean(pub?.facebookUrl),
    },
    logo: pub?.medias?.logo
      ? {
          mediaId: pub.medias.logo.id,
          storagePath: `ecoles/${site.etablissementId}/${pub.medias.logo.id}.webp`,
          thumbPath: null,
          altText: pub.medias.logo.altText ?? null,
          estPublic: true,
        }
      : { mediaId: null, storagePath: null, thumbPath: null, altText: null, estPublic: false },
  };
}

export function mediasSiteFaux(e: EtatEcoleFaux, site: SiteFaux): MediasSiteActuel {
  const page = e.pages?.[site.id];
  if (page?.mediasSite) return page.mediasSite;
  const pub = e.pagesPubliees?.[site.id];
  return {
    couverture: pub?.medias?.couverture
      ? {
          mediaId: pub.medias.couverture.id,
          storagePath: `ecoles/${site.id}/${pub.medias.couverture.id}.webp`,
          thumbPath: null,
          sujet: pub.medias.couverture.sujet ?? 'batiment',
          legende: pub.medias.couverture.legende ?? null,
          altText: pub.medias.couverture.altText ?? null,
          source: pub.medias.couverture.source ?? 'administration',
          ordre: 0,
          estPublic: true,
        }
      : null,
    galerie: (pub?.medias?.galerie ?? []).map((g, idx) => ({
      mediaId: g.id,
      storagePath: `ecoles/${site.id}/${g.id}.webp`,
      thumbPath: null,
      sujet: g.sujet ?? 'cour',
      legende: g.legende ?? null,
      altText: g.altText ?? null,
      source: g.source ?? 'administration',
      ordre: idx,
      estPublic: true,
    })),
  };
}

export function localisationSiteFaux(e: EtatEcoleFaux, site: SiteFaux): LocalisationActuelle {
  const page = e.pages?.[site.id];
  if (page?.localisation) return page.localisation;
  const pub = e.pagesPubliees?.[site.id];
  return {
    divisionId: DIVISIONS_FAUSSES[0]!.id,
    divisionNom: pub?.divisionNoms.at(-1) ?? 'Tié-Tié',
    quartier: pub?.quartier ?? site.site,
    repere: pub?.repere ?? null,
    latitude: pub?.latitude ?? -4.7761,
    longitude: pub?.longitude ?? 11.8635,
    sourcePosition: 'terrain',
  };
}

export function enseignementSiteFaux(e: EtatEcoleFaux, site: SiteFaux): EnseignementSite {
  const page = e.pages?.[site.id];
  if (page?.enseignement) return page.enseignement;
  const pub = e.pagesPubliees?.[site.id];
  return {
    cycles: pub?.niveaux.length ? [...pub.niveaux] : ['primaire', 'college'],
    programme: pub?.programme ?? null,
    langues: pub?.langues?.length ? [...pub.langues] : ['francais'],
    series: (pub?.formations ?? [])
      .filter(
        (f) => f.cycle === 'lycee' || f.cycle === 'technique' || f.cycle === 'autre_formation',
      )
      .map((f) => ({
        cycle: f.cycle as 'lycee' | 'technique' | 'autre_formation',
        titre: f.titre,
        serieBac: f.serie,
        diplome: f.diplome,
        rythmes: [...f.rythmes],
      })),
  };
}

export function placesEffectifsSiteFaux(e: EtatEcoleFaux, site: SiteFaux): PlacesEffectifsSite {
  const page = e.pages?.[site.id];
  if (page?.placesEffectifs) return page.placesEffectifs;
  const pub = e.pagesPubliees?.[site.id];
  return {
    afficherPlacesPublic: Boolean(pub?.placesPubliques?.length),
    afficherEffectifsPublic: Boolean(pub?.effectifsPublics?.length),
    places: (pub?.placesPubliques ?? []).map((p) => ({
      cycle: p.cycle,
      classe: p.classe,
      etat: p.etat,
      precision: p.precision,
      ditLe: p.ditLe,
      expireLe: p.expireLe,
    })),
    effectifs: (pub?.effectifsPublics ?? []).map((s) => ({
      cycle: s.cycle,
      classe: s.classe,
      tranche: s.tranche,
      precision: s.precision,
      ditLe: s.ditLe,
    })),
  };
}

const DOMAINES_FAUX: DomaineOption[] = [
  { slug: 'informatique', nom: 'Informatique et numérique' },
  { slug: 'gestion', nom: 'Gestion, commerce et finance' },
  { slug: 'sante', nom: 'Santé et paramédical' },
  { slug: 'btp', nom: 'BTP et génie civil' },
  { slug: 'droit', nom: 'Droit et sciences politiques' },
  { slug: 'autre', nom: 'Autre domaine' },
];

export function formationsSuperieurSiteFaux(
  e: EtatEcoleFaux,
  site: SiteFaux,
): FormationsSuperieurSite {
  const page = e.pages?.[site.id];
  if (page?.formationsSuperieur) return page.formationsSuperieur;
  const pub = e.pagesPubliees?.[site.id];
  return {
    formations: (pub?.formations ?? [])
      .filter((f) => f.cycle === 'superieur')
      .map((f, idx) => ({
        id: f.id ?? `sup-${idx}`,
        titre: f.titre,
        diplome: f.diplome,
        domaineSlug: f.domaine?.slug ?? null,
        dureeAnnees: f.dureeAnnees ?? null,
        niveauEntree: f.niveauDemande ?? null,
        seriesBacAdmises: [],
        selection: f.selection ?? null,
        rythmes: [...f.rythmes],
        fraisDossierXaf: f.fraisDossier ?? null,
        fraisDossierConfirme: f.fraisDossier != null,
        delivrePar: f.delivrePar ?? null,
      })),
  };
}

export function admissionSiteFaux(e: EtatEcoleFaux, site: SiteFaux): AdmissionSite {
  const page = e.pages?.[site.id];
  if (page?.admission) return page.admission;
  const a = e.pagesPubliees?.[site.id]?.admission;
  if (!a) return { campagnes: [] };
  return {
    campagnes: [
      {
        anneeScolaire: a.anneeScolaire,
        pieces: [...a.pieces],
        ouDeposer: a.ouDeposer,
        surPlaceSeulement: a.surPlaceSeulement,
        etapes: a.etapes.map((x) => ({
          etape: x.etape,
          debut: x.debut,
          fin: x.fin,
          libelle: x.libelle ?? null,
        })),
      },
    ],
  };
}

export function agrementSiteFaux(e: EtatEcoleFaux, site: SiteFaux): AgrementsSite {
  const page = e.pages?.[site.id];
  if (page?.agrement) return page.agrement;
  const a = e.pagesPubliees?.[site.id]?.agrement;
  if (!a) return { agrements: [] };
  return {
    agrements: [
      {
        id: 'agr-etab',
        formationId: null,
        genre: a.genre,
        precisionGenre: a.precision,
        reference: a.reference,
        delivreLe: a.delivreLe,
        autorite: a.sourceTexte,
        lienOfficiel: a.sourceLien,
        preuve: a.preuve ?? 'dit_ecole',
        cheminPreuve: null,
      },
    ],
  };
}

export function fraisSiteFaux(e: EtatEcoleFaux, site: SiteFaux): FraisSite {
  const page = e.pages?.[site.id];
  if (page?.frais) return page.frais;
  const lignes = (e.pagesPubliees?.[site.id]?.frais ?? []).map((f) => ({
    cycle: f.cycle,
    classe: f.classe ?? null,
    formationId: f.formationId ?? null,
    anneeScolaire: f.anneeScolaire ?? null,
    minimum: f.minimum,
    maximum: f.maximum ?? null,
    periode: f.periode,
    precisionPeriode: f.precisionPeriode ?? null,
    moisFactures: f.moisFactures ?? null,
    inscription: f.inscription ?? null,
    reinscription: f.reinscription ?? null,
    cantine: f.cantine ?? null,
    periodeCantine: f.periodeCantine ?? null,
    note: f.note ?? null,
    confirme: true,
  }));
  return { consentement: lignes.length > 0, lignes };
}

export function nouvellesSiteFaux(e: EtatEcoleFaux, site: SiteFaux): NouvellesSite {
  const page = e.pages?.[site.id];
  if (page?.nouvelles) return page.nouvelles;
  const list = e.pagesPubliees?.[site.id]?.nouvelles ?? [];
  return {
    nouvelles: list.map((n) => ({
      id: n.id,
      genre: n.genre,
      titre: n.titre,
      texte: n.texte,
      publieeLe: n.publieeLe,
      mediaId: n.media?.id ?? null,
      mediaCheminActuel: null,
      nouveauMediaChemin: null,
      nouveauMediaThumb: null,
      legendeMedia: n.media?.legende ?? null,
      sansEnfantConfirme: false,
    })),
  };
}

export function baseGeneriqueDe(
  e: EtatEcoleFaux,
  site: SiteFaux,
  rubrique: RubriqueVitrine,
): unknown {
  const etab = etatEtablissementFaux(e, site);
  const medias = mediasSiteFaux(e, site);
  const loc = localisationSiteFaux(e, site);
  const ens = enseignementSiteFaux(e, site);
  const pe = placesEffectifsSiteFaux(e, site);
  const sup = formationsSuperieurSiteFaux(e, site);
  const adm = admissionSiteFaux(e, site);
  const agr = agrementSiteFaux(e, site);
  const fr = fraisSiteFaux(e, site);
  const nv = nouvellesSiteFaux(e, site);
  switch (rubrique) {
    case 'identite_etablissement':
      return versSqlIdentiteEtablissement(etab.identite);
    case 'identite_site':
      return versSqlIdentiteSite({ etiquette: site.site || null });
    case 'logo':
      return {
        media_id: etab.logo.mediaId,
        storage_path: etab.logo.storagePath,
        thumb_path: etab.logo.thumbPath,
        alt_text: etab.logo.altText,
        is_public: etab.logo.estPublic,
      };
    case 'medias_site':
      return {
        cover: medias.couverture
          ? {
              media_id: medias.couverture.mediaId,
              storage_path: medias.couverture.storagePath,
              thumb_path: medias.couverture.thumbPath,
              subject: medias.couverture.sujet ?? 'batiment',
              caption: medias.couverture.legende ?? null,
              alt_text: medias.couverture.altText,
              is_public: medias.couverture.estPublic,
            }
          : null,
        gallery: medias.galerie.map((g, idx) => ({
          media_id: g.mediaId,
          storage_path: g.storagePath,
          thumb_path: g.thumbPath,
          subject: g.sujet ?? 'cour',
          caption: g.legende ?? null,
          alt_text: g.altText,
          sort_order: g.ordre ?? idx,
          is_public: g.estPublic,
        })),
      };
    case 'localisation':
      return {
        division_id: loc.divisionId,
        division_name: loc.divisionNom,
        neighbourhood: loc.quartier,
        landmark: loc.repere,
        latitude: loc.latitude,
        longitude: loc.longitude,
        position_source: loc.sourcePosition,
      };
    case 'enseignement':
      return versSqlEnseignement(ens);
    case 'places_effectifs':
      return {
        ...versSqlPlacesEffectifs(pe),
        openings: pe.places.map((p) => ({
          cycle: p.cycle,
          level_label: p.classe,
          state: p.etat,
          detail: p.precision,
          said_on: p.ditLe ?? jourDuCongo(),
          expires_on: p.expireLe ?? jourDuCongo(),
        })),
        class_sizes: pe.effectifs.map((s) => ({
          cycle: s.cycle,
          level_label: s.classe,
          band: s.tranche,
          detail: s.precision,
          said_on: s.ditLe ?? jourDuCongo(),
        })),
      };
    case 'formations_superieur':
      return versSqlFormationsSuperieur(sup);
    case 'admission':
      return versSqlAdmission(adm);
    case 'agrement':
      return versSqlAgrement(agr);
    case 'frais':
      return {
        fees: fr.lignes.map((l) => ({
          ...(
            versSqlFrais({ consentement: true, lignes: [l] }).fees as Record<string, unknown>[]
          )[0],
          confirmed: l.confirme !== false,
        })),
      };
    case 'nouvelles':
      return {
        posts: nv.nouvelles.map((n) => ({
          id: n.id,
          kind: n.genre,
          title: n.titre,
          body: n.texte,
          published_on: n.publieeLe,
          media_id: n.mediaId,
          media_path: n.mediaCheminActuel ?? null,
          media_caption: n.legendeMedia,
        })),
      };
    default:
      return null;
  }
}

function construireEtatEditeurFaux(
  e: EtatEcoleFaux,
  compteId: string,
  site: SiteFaux,
): EtatEditeurSite {
  const etab = etatEtablissementFaux(e, site);
  const medias = mediasSiteFaux(e, site);
  const loc = localisationSiteFaux(e, site);
  const peutCommun = mandatCommun(e, compteId, site.etablissementId);
  const sites = e.sites
    .filter(
      (s) =>
        s.etablissementId === site.etablissementId &&
        s.actif &&
        (s.id === site.id || s.publie !== false || peutCommun),
    )
    .map((s) => ({
      siteId: s.id,
      site: s.site || s.etablissement,
      etiquette: s.site || null,
      numeroPublic: s.numeroPublic ?? null,
      publie: s.publie !== false,
      confirme: s.confirme === true,
      cheminPublic:
        s.publie !== false && s.numeroPublic ? `/ecoles/exemple-${s.id.slice(-4)}/` : null,
    }));
  return {
    siteId: site.id,
    etablissementId: site.etablissementId,
    numeroPublic: site.numeroPublic ?? null,
    cheminPublic: site.publie !== false ? `/ecoles/exemple-${site.id.slice(-4)}/` : null,
    publie: site.publie !== false,
    confirme: site.confirme === true,
    entreesOuvertes: e.entreesOuvertes !== false,
    peutProposerCommun: peutCommun,
    peutAutoriserTelephone: mandatAutoriseContact(e, compteId, site.id),
    peutAutoriserFrais: mandatAutoriseFrais(e, compteId, site.id),
    sites,
    identiteEtablissement: etab.identite,
    identiteSite: { etiquette: site.site || null },
    logo: etab.logo,
    mediasSite: medias,
    localisation: loc,
    enseignement: enseignementSiteFaux(e, site),
    placesEffectifs: placesEffectifsSiteFaux(e, site),
    formationsSuperieur: formationsSuperieurSiteFaux(e, site),
    admission: admissionSiteFaux(e, site),
    agrement: agrementSiteFaux(e, site),
    frais: fraisSiteFaux(e, site),
    nouvelles: nouvellesSiteFaux(e, site),
    domaines: DOMAINES_FAUX,
    numeroEnseigne: e.pages?.[site.id]?.numeroEnseigne ?? null,
    bases: {
      identite_etablissement: baseGeneriqueDe(e, site, 'identite_etablissement'),
      identite_site: baseGeneriqueDe(e, site, 'identite_site'),
      logo: baseGeneriqueDe(e, site, 'logo'),
      medias_site: baseGeneriqueDe(e, site, 'medias_site'),
      localisation: baseGeneriqueDe(e, site, 'localisation'),
      enseignement: baseGeneriqueDe(e, site, 'enseignement'),
      places_effectifs: baseGeneriqueDe(e, site, 'places_effectifs'),
      formations_superieur: baseGeneriqueDe(e, site, 'formations_superieur'),
      admission: baseGeneriqueDe(e, site, 'admission'),
      agrement: baseGeneriqueDe(e, site, 'agrement'),
      frais: baseGeneriqueDe(e, site, 'frais'),
      nouvelles: baseGeneriqueDe(e, site, 'nouvelles'),
    },
  };
}

function insererPropositionsFausses(
  compteId: string,
  siteId: string,
  items: { id: string; rubrique: RubriqueVitrine; base: unknown; propose: unknown }[],
  batchId: string | null,
  urgent: boolean,
  motifUrgent: string | null,
): { id: string; rubrique: RubriqueVitrine; statut: StatutProposition; rejouee: boolean }[] {
  let refus: ErreurProposition | null = null;
  const resultats: {
    id: string;
    rubrique: RubriqueVitrine;
    statut: StatutProposition;
    rejouee: boolean;
  }[] = [];
  ecrireEtatEcole((e) => {
    e.propositions ??= [];
    e.pages ??= pagesInitiales();
    const site = e.sites.find((s) => s.id === siteId);
    if (!site?.actif) return void (refus = new ErreurProposition('sans_mandat'));
    if (e.entreesOuvertes === false && !urgent)
      return void (refus = new ErreurProposition('suspendu'));
    const nouvelles: PropositionFausse[] = [];
    for (const item of items) {
      const deja = e.propositions.find((p) => p.id === item.id);
      if (deja) {
        resultats.push({
          id: deja.id,
          rubrique: rubriqueDe(deja),
          statut: deja.statut,
          rejouee: true,
        });
        continue;
      }
      if (estRubriqueCommune(item.rubrique)) {
        if (!mandatCommun(e, compteId, site.etablissementId))
          return void (refus = new ErreurProposition('sans_mandat'));
      } else if (item.rubrique === 'frais') {
        if (!mandatAutoriseFrais(e, compteId, siteId))
          return void (refus = new ErreurProposition('sans_mandat'));
      } else if (!mandatActif(e, compteId, siteId)) {
        return void (refus = new ErreurProposition('sans_mandat'));
      }
      const ouverte = e.propositions.some(
        (p) =>
          (estRubriqueCommune(item.rubrique)
            ? p.etablissementId === site.etablissementId
            : p.siteId === siteId) &&
          rubriqueDe(p) === item.rubrique &&
          Boolean(p.urgent) === urgent &&
          (p.statut === 'envoyee' || p.statut === 'precision_demandee'),
      );
      if (ouverte) return void (refus = new ErreurProposition('deja_en_attente'));
      const maintenant = new Date().toISOString();
      nouvelles.push({
        id: item.id,
        rubrique: item.rubrique,
        siteId,
        etablissementId: site.etablissementId,
        auteur: compteId,
        base: JSON.stringify(item.base),
        depart: [],
        propose: [],
        departGenerique: item.base,
        proposeGenerique: item.propose,
        batchId,
        urgent,
        motifUrgent,
        statut: 'envoyee',
        envoyeeLe: maintenant,
        changeeLe: maintenant,
        message: null,
        version: 1,
      });
      resultats.push({ id: item.id, rubrique: item.rubrique, statut: 'envoyee', rejouee: false });
    }
    if (!refus) e.propositions.push(...nouvelles);
  });
  if (refus) throw refus;
  return resultats;
}

/** Lot C2-a : un mandat actif de portée établissement (`proposer_commun`), sur un établissement qui a un site actif. */
function mandatCommun(e: EtatEcoleFaux, compteId: string, etablissementId: string): boolean {
  return (
    e.sites.some((s) => s.etablissementId === etablissementId && s.actif) &&
    e.mandats.some(
      (m) =>
        m.compteId === compteId &&
        m.statut === 'actif' &&
        m.etablissementId === etablissementId &&
        m.siteId === null,
    )
  );
}

/** Le mandat qu'un geste sur une proposition demande : celui de l'établissement pour le mot, celui du site sinon. */
function mandatPourLaProposition(
  e: EtatEcoleFaux,
  compteId: string,
  p: Pick<PropositionFausse, 'rubrique' | 'siteId' | 'etablissementId'>,
): boolean {
  return estRubriqueCommune(rubriqueDe(p))
    ? mandatCommun(e, compteId, p.etablissementId)
    : mandatActif(e, compteId, p.siteId);
}

/** Un mandat actif du compte sur ce site, ou sur son établissement (`school_membership_allows`, `proposer_site`). */
function mandatActif(e: EtatEcoleFaux, compteId: string, siteId: string): boolean {
  const site = e.sites.find((s) => s.id === siteId);
  return Boolean(
    site?.actif &&
    e.mandats.some(
      (m) =>
        m.compteId === compteId &&
        m.statut === 'actif' &&
        m.etablissementId === site.etablissementId &&
        (m.siteId === null || m.siteId === site.id),
    ),
  );
}

/** Responsable actif (site ou établissement) ou mandat « Tient la page » avec délégation explicite (`autoriser_contact`). */
function mandatAutoriseContact(e: EtatEcoleFaux, compteId: string, siteId: string): boolean {
  const site = e.sites.find((s) => s.id === siteId);
  return Boolean(
    site?.actif &&
    e.mandats.some(
      (m) =>
        m.compteId === compteId &&
        m.statut === 'actif' &&
        m.etablissementId === site.etablissementId &&
        (m.siteId === null || m.siteId === site.id) &&
        (m.role === 'responsable' || m.delegationContact === true),
    ),
  );
}

/** Responsable actif ou mandat « Tient la page » avec délégation P10 explicite (`engager_frais`). */
function mandatAutoriseFrais(e: EtatEcoleFaux, compteId: string, siteId: string): boolean {
  const site = e.sites.find((s) => s.id === siteId);
  return Boolean(
    site?.actif &&
    e.mandats.some(
      (m) =>
        m.compteId === compteId &&
        m.statut === 'actif' &&
        m.etablissementId === site.etablissementId &&
        (m.siteId === null || m.siteId === site.id) &&
        (m.role === 'responsable' || m.delegationFrais === true),
    ),
  );
}

/** Les refus d'une invitation pour ce compte, dans l'ordre de la base : son état, puis l'adresse. */
function refusFaux(
  e: EtatEcoleFaux,
  i: InvitationFausse,
  moi: Utilisateur,
): ErreurInvitation | null {
  if (i.statut === 'acceptee') return new ErreurInvitation('autre_compte');
  if (i.statut !== 'en_attente' || new Date(i.expireLe) <= new Date())
    return new ErreurInvitation('close');
  const site = i.siteId ? e.sites.find((s) => s.id === i.siteId) : null;
  if (site && !site.actif) return new ErreurInvitation('close');
  if (moi.email?.toLowerCase() !== i.email) return new ErreurInvitation('autre_compte');
  return null;
}

/** Le corps commun du refus (par le lien ou par l'identifiant), au faux serveur : le destinataire seul, rejouable. */
function refuserFaux(moi: Utilisateur, trouver: (i: InvitationFausse) => boolean): void {
  let refus: ErreurInvitation | null = null;
  ecrireEtatEcole((e) => {
    const i = e.invitations.find(trouver);
    if (!i) return void (refus = new ErreurInvitation('inconnue'));
    if (i.statut === 'refusee' && i.refuseePar === moi.id) return;
    if (i.statut === 'acceptee' && i.accepteePar === moi.id)
      return void (refus = new ErreurInvitation('acceptee'));
    const r = refusFaux(e, i, moi);
    if (r) return void (refus = r);
    Object.assign(i, { statut: 'refusee', refuseePar: moi.id, fermeeLe: new Date().toISOString() });
    if (i.courrier && (i.courrier.etat === 'a_envoyer' || i.courrier.etat === 'en_cours'))
      i.courrier = { ...i.courrier, etat: 'sans_objet' };
    noter(e, 'invitation_refusee', i);
  });
  if (refus) throw refus;
}

/** Le corps commun de l'acceptation (par le lien ou par l'identifiant), au faux serveur. */
function accepterFaux(moi: Utilisateur, trouver: (i: InvitationFausse) => boolean) {
  let resultat: MandatFaux | null = null;
  let refus: ErreurInvitation | null = null;
  ecrireEtatEcole((e) => {
    const i = e.invitations.find(trouver);
    if (!i) return void (refus = new ErreurInvitation('inconnue'));
    if (i.statut === 'acceptee' && i.accepteePar === moi.id) {
      const m = e.mandats.find((x) => x.id === i.mandatId);
      if (m?.statut === 'actif') return void (resultat = m);
    }
    const r = refusFaux(e, i, moi);
    if (r) return void (refus = r);
    let m = e.mandats.find(
      (x) =>
        x.compteId === moi.id &&
        x.etablissementId === i.etablissementId &&
        x.siteId === i.siteId &&
        x.role === i.role &&
        x.statut !== 'retire',
    );
    if (m?.statut === 'suspendu') return void (refus = new ErreurInvitation('suspendu'));
    if (!m) {
      m = {
        id: `m-${e.mandats.length + 1}`,
        compteId: moi.id,
        email: i.email,
        etablissementId: i.etablissementId,
        etablissement: i.etablissement,
        siteId: i.siteId,
        site: i.site,
        role: i.role,
        delegationContact: i.role === 'tient_la_page' && i.delegationContact === true,
        statut: 'actif',
        accordeLe: new Date().toISOString(),
      };
      e.mandats.push(m);
      noter(e, 'mandat_ouvert', m);
      reprendreSiResponsable(e, m);
    } else if (i.role === 'tient_la_page' && i.delegationContact && !m.delegationContact) {
      m.delegationContact = true;
      noter(e, 'delegation_contact_accordee', m, 'invitation avec délégation numéro public');
    }
    Object.assign(i, {
      statut: 'acceptee',
      accepteePar: moi.id,
      accepteeLe: new Date().toISOString(),
      mandatId: m.id,
    });
    noter(e, 'invitation_acceptee', i);
    resultat = m;
  });
  if (refus) throw refus;
  const m = resultat as MandatFaux | null;
  if (!m) throw new Error('Réponse vide');
  return { mandatId: m.id, etablissementId: m.etablissementId, siteId: m.siteId, role: m.role };
}
