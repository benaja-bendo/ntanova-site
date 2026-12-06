/**
 * Lot C1 de « Mon école » (planches `Cn-p2-editeur-tel` et `-ordi`, 04/12) : la page d'un site, bloc par bloc, comme un
 * parent la voit, d'après la version PUBLIÉE (la projection publique, `PortVitrineEcole.pagePubliee`). TypeScript pur :
 * pour chaque rubrique, ce qui paraît, son état et la porte honnête quand l'école ne peut pas la corriger d'ici.
 *
 * - Les rubriques « Mot de la direction », « Horaires » et « Équipements et services » ont un circuit (proposer, relire,
 *   constater) : l'écran les branche sur leurs parcours (le mot depuis le lot C2-a, ticket 288). Les autres ne portent aucun « Modifier » : « Demander un changement à NTanova » ouvre
 *   Contact (décision du 02/12), avec un motif d'une liste fermée et le numéro public de la fiche, rien d'autre.
 * - Les règles d'affichage sont celles de la fiche (`FicheEcole.astro`) : un mot de la direction ne paraît que sur une fiche
 *   confirmée ; les frais publics sont ceux qui portent le OUI daté (la projection n'en donne pas d'autres) ; une admission
 *   ou des nouvelles passées ne paraissent plus.
 * - « Publié » n'est pas « En ligne » : la page servie reprend la projection à sa construction suivante. Seules les
 *   rubriques à circuit ont un constat à l'adresse publique (révision par rubrique) et peuvent dire « Sur votre page ».
 */
import type { MotifContact } from './contact-contexte';
import {
  ECHEANCE_SERVIE_NON_VERIFIEE,
  contactApres,
  texteDuContact,
  texteDuContactServi,
  type PropositionContact,
} from './contact-propose';
import { jourDuCongo } from './date-declaration';
import { nomHumainDuSite, siteEnMots, SITE_SANS_NOM } from './espace-ecole';
import {
  libelleDiplome,
  libelleLangue,
  libelleNiveau,
  libelleTypeEcole,
  typeInformatif,
} from './libelles';
import { lienContact } from './liens-demandes';
import type { PageServie, ValeursServies } from './page-servie';
import { montantFrais } from './frais-ecole';
import { dateLongue } from './pointe-noire';
import type { EcolePubliee } from './ports';
import {
  apercuApres,
  nomDeLEquipement,
  type LigneEquipement,
  type PropositionEquipements,
} from './equipements-proposes';
import type { PropositionMot, SiteDuMot } from './mot-propose';
import { libellesDesHoraires, periodeCourte } from './presentation-fiche';
import { cheminPhotoPublique } from './photos-publiques';
import {
  admissionAMontrer,
  cheminMedia,
  dossiersOuverts,
  anneeDesFrais,
  estDuSuperieur,
  fourchetteEnMots,
  inscriptionDesFrais,
  libelleLigneDeFrais,
  lignesDeFraisDeLEcole,
  nouvellesAMontrer,
  siteWebLisible,
} from './vitrine';
import {
  EN_COURS,
  horairesDansLOrdre,
  propositionSuivie,
  type PropositionHoraires,
  type RubriqueVitrine,
  type StatutProposition,
} from './vitrine-ecole';

/** Les rubriques de l'aperçu, dans l'ordre des planches ; `mot`, `contact`, `horaires` et `equipements` ont leur circuit. */
export type RubriqueApercu =
  | 'identite'
  | 'frais'
  | RubriqueVitrine
  | 'niveaux'
  | 'admission'
  | 'adresse'
  | 'photos'
  | 'nouvelles';

/**
 * L'état d'un bloc non branché :
 * - `publie` : la rubrique est dans la version publiée ;
 * - `absent` : la version publiée n'en dit rien ;
 * - `masque` : publiée, mais la fiche ne la montre pas (une admission dont les dates sont passées) ;
 * - `sans_page` : rien n'est publié pour ce site.
 */
export type EtatBloc = 'publie' | 'absent' | 'masque' | 'sans_page';

export const libelleEtatBloc: Record<EtatBloc, string> = {
  publie: 'Publié',
  absent: 'Absent',
  masque: 'Pas affiché',
  sans_page: 'Pas encore sur votre page',
};

export interface LigneBloc {
  libelle: string;
  valeur: string;
}

export type CleBlocApercu =
  'identite' | 'frais' | 'niveaux' | 'admission' | 'adresse' | 'photos' | 'nouvelles';

export interface BlocApercu {
  rubrique: CleBlocApercu;
  titre: string;
  etat: EtatBloc;
  /** Ce que lit un parent, ligne à ligne. */
  lignes: LigneBloc[];
  /** Une phrase sous les lignes : ce qui manque, pourquoi ce n'est pas affiché, d'où vient la donnée. */
  phrase: string | null;
  /** Ce qui appartient à l'établissement et vaut pour tous ses sites, dit quand l'école en a plusieurs ; sinon rien. */
  commun: string | null;
  /** Le motif de Contact pour cette rubrique (liste fermée). */
  motif: MotifContact;
}

export const TITRES: Record<RubriqueApercu, string> = {
  identite: 'Nom et identité',
  identite_etablissement: 'Identité de l’établissement',
  identite_site: 'Nom du site',
  logo: 'Logo',
  medias_site: 'Couverture et photos',
  localisation: 'Adresse et carte',
  enseignement: 'Niveaux, langues et séries',
  places_effectifs: 'Places et effectifs',
  formations_superieur: 'Formations du supérieur',
  agrement: 'Agrément et références officielles',
  mot: 'Mot de la direction',
  frais: 'Frais',
  contact: 'Contact et inscriptions',
  horaires: 'Horaires',
  niveaux: 'Niveaux et formations',
  admission: 'Admission',
  equipements: 'Équipements et services',
  adresse: 'Adresse et repère',
  photos: 'Logo et photos',
  nouvelles: 'Nouvelles',
};

/** L'ordre des blocs : celui des planches, puis l'adresse, les photos et les nouvelles, que la planche ne dessine pas. */
export const ORDRE_DES_RUBRIQUES: readonly RubriqueApercu[] = [
  'identite',
  'mot',
  'frais',
  'contact',
  'horaires',
  'niveaux',
  'admission',
  'equipements',
  'adresse',
  'photos',
  'nouvelles',
];

const MOTIFS: Record<BlocApercu['rubrique'], MotifContact> = {
  identite: 'maj',
  frais: 'frais',
  niveaux: 'maj',
  admission: 'maj',
  adresse: 'maj',
  photos: 'photos',
  nouvelles: 'maj',
};

/**
 * La porte « Demander un changement à NTanova » : Contact, avec le motif de la rubrique et, quand la fiche existe, son
 * numéro public (`/contact/fiche/<numéro>/`). Sans fiche, « Mettre à jour cette fiche » n'a pas de sens : le sujet seul.
 * Jamais de texte, de nom ni de coordonnée dans l'adresse.
 */
export function lienDemandeDeChangement(motif: MotifContact, numeroPublic: string | null): string {
  const numero = numeroPublic && /^\d{1,12}$/.test(numeroPublic) ? numeroPublic : null;
  const avecFiche = motif === 'maj' || motif === 'completer';
  if (avecFiche && !numero) return lienContact({ depuis: 'direct', sujet: 'ecole' });
  return lienContact({
    depuis: 'direct',
    sujet: 'ecole',
    motif,
    ...(numero ? { ecole: numero } : {}),
  });
}

/** La rubrique Admission n'est ouverte qu'au supérieur dans l'administration : ailleurs, sans donnée, elle n'existe pas. */
export const admissionOuverte = (e: Pick<EcolePubliee, 'niveaux' | 'admission'> | null): boolean =>
  !!e && (estDuSuperieur(e) || !!e.admission);

interface Contexte {
  /** Le jour du Congo (`jourDuCongo()`) : une date limite ou une admission passée ne paraît plus. */
  aujourdhui: string;
  /** L'établissement a plusieurs sites : identité, mot de la direction et logo valent pour tous. */
  plusieursSites: boolean;
}

const bloc = (
  rubrique: BlocApercu['rubrique'],
  etat: EtatBloc,
  lignes: LigneBloc[],
  phrase: string | null,
  plusieurs = false,
): BlocApercu => ({
  rubrique,
  titre: TITRES[rubrique],
  etat,
  lignes,
  phrase,
  commun: plusieurs ? (COMMUN[rubrique] ?? null) : null,
  motif: MOTIFS[rubrique],
});

/** Ce qui est commun à tous les sites : le nom et le logo appartiennent à l'établissement (le mot aussi : `communDuMot`). */
const COMMUN: Partial<Record<BlocApercu['rubrique'], string>> = {
  identite: 'Le nom, le sigle, l’année et le site web sont communs à tous les sites de l’école.',
  photos: 'Le logo est commun à tous les sites de l’école ; les photos sont celles de ce site.',
};

const etatDe = (lignes: readonly LigneBloc[]): EtatBloc => (lignes.length ? 'publie' : 'absent');

/**
 * Les blocs non branchés de la page publiée d'un site, dans l'ordre des planches. `e` nul : rien n'est publié pour ce
 * site ; chaque bloc le dit (« Pas encore sur votre page »), sans inventer de contenu.
 */
export function blocsDeLApercu(e: EcolePubliee | null, ctx: Contexte): BlocApercu[] {
  const rubriques = ORDRE_DES_RUBRIQUES.filter(
    (r): r is BlocApercu['rubrique'] =>
      r !== 'mot' &&
      r !== 'contact' &&
      r !== 'horaires' &&
      r !== 'equipements' &&
      (r !== 'admission' || admissionOuverte(e)),
  );
  const commun = ctx.plusieursSites;
  if (!e) return rubriques.map((r) => bloc(r, 'sans_page', [], null, commun));
  return rubriques.map((r) => {
    switch (r) {
      case 'identite':
        return identite(e, commun);
      case 'frais':
        return frais(e);
      case 'niveaux':
        return niveaux(e);
      case 'admission':
        return admission(e, ctx.aujourdhui);
      case 'adresse':
        return adresse(e);
      case 'photos':
        return photos(e, commun);
      case 'nouvelles':
        return nouvelles(e, ctx.aujourdhui);
    }
  });
}

function identite(e: EcolePubliee, commun: boolean): BlocApercu {
  const lignes: LigneBloc[] = [{ libelle: 'Nom', valeur: e.nom }];
  if (e.etiquette) lignes.push({ libelle: 'Nom du site', valeur: e.etiquette });
  if (e.sigle) lignes.push({ libelle: 'Sigle', valeur: e.sigle });
  if (typeInformatif(e.typeEcole))
    lignes.push({ libelle: 'Type', valeur: libelleTypeEcole[e.typeEcole] });
  if (e.fondeeEn) lignes.push({ libelle: 'Fondée en', valeur: String(e.fondeeEn) });
  if (e.siteWeb) lignes.push({ libelle: 'Site web', valeur: siteWebLisible(e.siteWeb) });
  if (e.facebookUrl) lignes.push({ libelle: 'Facebook', valeur: siteWebLisible(e.facebookUrl) });
  if (e.agrement) lignes.push({ libelle: 'Agrément', valeur: e.agrement.reference });
  return bloc('identite', 'publie', lignes, null, commun);
}

function frais(e: EcolePubliee): BlocApercu {
  const lignesFrais = lignesDeFraisDeLEcole(e.frais ?? []);
  const lignes: LigneBloc[] = lignesFrais.map((f) => ({
    libelle: libelleLigneDeFrais(f),
    valeur: `${montantFrais(f)} ${periodeCourte(f)}`,
  }));
  const inscription = inscriptionDesFrais(lignesFrais);
  if (inscription) lignes.push({ libelle: 'Inscription', valeur: fourchetteEnMots(inscription) });
  // Au supérieur, les frais se lisent sur chaque formation : la fiche les montre avec elle.
  const parFormation = (e.frais ?? []).filter((f) => f.formationId).length;
  if (!lignes.length && parFormation)
    return bloc(
      'frais',
      'publie',
      [],
      `Frais publiés sur ${parFormation} formation${parFormation > 1 ? 's' : ''} : ils paraissent avec chacune.`,
    );
  const annee = anneeDesFrais(lignesFrais);
  return bloc(
    'frais',
    etatDe(lignes),
    lignes,
    lignes.length
      ? annee
        ? `Année ${annee}.`
        : null
      : 'Aucun frais publié : ils ne paraissent qu’avec le OUI daté de l’école.',
  );
}

function niveaux(e: EcolePubliee): BlocApercu {
  const lignes: LigneBloc[] = [];
  if (e.niveaux.length)
    lignes.push({ libelle: 'Niveaux', valeur: e.niveaux.map((n) => libelleNiveau[n]).join(', ') });
  if (e.programme) lignes.push({ libelle: 'Programme', valeur: e.programme });
  if (e.langues?.length)
    lignes.push({ libelle: 'Langues', valeur: e.langues.map((l) => libelleLangue[l]).join(', ') });
  const formations = e.formations;
  if (formations.length) {
    const noms = formations
      .slice(0, 3)
      .map((f) => (f.diplome ? `${libelleDiplome[f.diplome]} · ${f.titre}` : f.titre));
    const reste = formations.length - noms.length;
    lignes.push({
      libelle: formations.length > 1 ? `${formations.length} formations` : 'Formation',
      valeur: `${noms.join(' ; ')}${reste > 0 ? ` ; et ${reste} autre${reste > 1 ? 's' : ''}` : ''}`,
    });
  }
  return bloc('niveaux', etatDe(lignes), lignes, lignes.length ? null : 'Aucun niveau publié.');
}

function admission(e: EcolePubliee, aujourdhui: string): BlocApercu {
  const a = e.admission;
  if (!a)
    return bloc(
      'admission',
      'absent',
      [],
      'Dates, pièces du dossier et lieu de dépôt : rien n’est publié.',
    );
  const lignes: LigneBloc[] = [{ libelle: 'Année', valeur: a.anneeScolaire }];
  const ouverts = dossiersOuverts(a, aujourdhui);
  if (ouverts)
    lignes.push({
      libelle: 'Dépôt des dossiers',
      valeur: `jusqu’au ${dateLongue(ouverts.jusquau)}`,
    });
  if (a.pieces.length)
    lignes.push({ libelle: 'Pièces du dossier', valeur: String(a.pieces.length) });
  if (a.ouDeposer) lignes.push({ libelle: 'Où déposer', valeur: a.ouDeposer });
  if (!admissionAMontrer(a, aujourdhui))
    return bloc(
      'admission',
      'masque',
      lignes,
      'Ses dates sont passées : la fiche ne la montre plus.',
    );
  return bloc('admission', 'publie', lignes, null);
}

function adresse(e: EcolePubliee): BlocApercu {
  const lignes: LigneBloc[] = [];
  const lieu = [e.quartier, e.divisionNoms.at(-1)].filter(Boolean).join(' · ');
  if (lieu) lignes.push({ libelle: 'Lieu', valeur: lieu });
  if (e.repere) lignes.push({ libelle: 'Repère', valeur: e.repere });
  const situee = e.latitude !== null && e.longitude !== null;
  lignes.push({ libelle: 'Sur la carte', valeur: situee ? 'oui' : 'pas encore' });
  return bloc(
    'adresse',
    'publie',
    lignes,
    situee ? null : 'Une position se relève sur place : NTanova ne l’invente jamais.',
  );
}

function photos(e: EcolePubliee, commun: boolean): BlocApercu {
  const lignes: LigneBloc[] = [];
  if (e.medias?.logo) lignes.push({ libelle: 'Logo', valeur: 'publié' });
  if (e.medias?.couverture) lignes.push({ libelle: 'Couverture', valeur: 'publiée' });
  const galerie = e.medias?.galerie.length ?? 0;
  if (galerie)
    lignes.push({ libelle: 'Galerie', valeur: `${galerie} photo${galerie > 1 ? 's' : ''}` });
  if (e.photo)
    lignes.push({
      libelle: 'Enseigne',
      valeur: e.photo.prisLe
        ? `prise par un relais le ${dateLongue(e.photo.prisLe)}`
        : 'prise par un relais',
    });
  return bloc(
    'photos',
    etatDe(lignes),
    lignes,
    lignes.length
      ? e.medias?.logo
        ? null
        : 'Sans logo, la fiche montre un rond à vos initiales.'
      : 'Aucune photo publiée.',
    commun,
  );
}

function nouvelles(e: EcolePubliee, aujourdhui: string): BlocApercu {
  const a = nouvellesAMontrer(e.nouvelles ?? [], aujourdhui);
  if (!a.length) return bloc('nouvelles', 'absent', [], 'Aucune nouvelle publiée.');
  const lignes = a.slice(0, 2).map((n) => ({ libelle: dateLongue(n.publieeLe), valeur: n.titre }));
  return bloc(
    'nouvelles',
    'publie',
    lignes,
    a.length > 2 ? `Et ${a.length - 2} autre${a.length > 3 ? 's' : ''}.` : null,
  );
}

// Les deux rubriques à circuit ------------------------------------------------------------------------------------------

/**
 * Où en est une rubrique à circuit (horaires, équipements), dans les mots de la planche « Ma page » (reprise du 05/12) :
 * - « Sur votre page » : NTanova a constaté la correction sur la page servie, et la version publiée la porte encore ;
 * - « Correction proposée » : chez NTanova (ou une question attend l'école) ; les familles lisent encore la version publiée ;
 * - « Acceptée, en attente de mise en ligne » : la base porte déjà la correction, la page servie peut montrer l'ancienne
 *   valeur jusqu'à la mise à jour du site ; l'aperçu garde donc ce que l'école voyait en l'envoyant (`depart`) ;
 * - sinon, ce que dit la projection, nommé comme tel : « Publié », « Absent », « Pas encore sur votre page ».
 * Les valeurs arrivent déjà dites (`texte`) : ce module ne connaît ni les horaires ni les équipements.
 */
export interface EntreeCircuit {
  /** La version publiée (la projection, donc le catalogue) ; `null` : pas lue (lecture en cours ou en panne). `texte` nul :
   *  la rubrique y est vide. */
  publiee: { texte: string | null } | null;
  /**
   * Reprise du 05/12 : la page SERVIE, ce que lisent les familles. `texte` nul : la page n'en dit rien ; `absente` : pas
   * encore de fiche à l'adresse publique ; `indisponible` : la page ne se lit pas ; `lecture` : pas encore lue.
   */
  servie: { texte: string | null } | 'absente' | 'indisponible' | 'lecture';
  /** Rien n'est publié pour ce site (fiche jamais publiée ou retirée). */
  sansPage: boolean;
  /** La correction suivie (`propositionSuivie`), ses deux valeurs dites, et si la version publiée porte la proposée. */
  suivie: {
    statut: StatutProposition;
    depart: string | null;
    propose: string | null;
    proposeePubliee: boolean;
  } | null;
  /** Une saisie commencée dans cet onglet, pas envoyée. */
  saisie: boolean;
}

export interface BlocCircuit {
  pastille: string;
  ton: 'succes' | 'neutre' | 'attention';
  icone: 'fait' | 'attente' | null;
  /** Ce que lisent les familles : seulement une valeur lue sur la page servie (ou constatée par NTanova). */
  famille: { legende: string; texte: string } | null;
  /** Le catalogue, quand la page servie ne le porte pas (encore) ou ne se lit pas : jamais pris pour la page servie. */
  enregistre: { legende: string; texte: string } | null;
  /** La correction de l'école, tant qu'elle n'est pas sur la page. */
  correction: { legende: string; texte: string } | null;
  /** Une phrase quand il n'y a rien à montrer. */
  vide: string | null;
  /** La page servie ne se lit pas, ou n'existe pas encore : on le dit, le reste du bloc et le suivi restent. */
  avertissement: string | null;
  /** La commande de la rubrique : `voir` ouvre la correction en cours (on ne propose pas deux fois). */
  commande: 'modifier' | 'reprendre' | 'voir';
}

const RIEN = 'Rien de renseigné';
export const SUR_VOTRE_PAGE = 'Sur votre page';
export const PAGE_ILLISIBLE =
  'Votre page en ligne ne se lit pas pour le moment : ce que voient les familles n’est pas confirmé.';
export const PAGE_PAS_CONSTRUITE =
  'Votre page en ligne n’existe pas encore : elle paraîtra à la prochaine mise à jour du site.';

/**
 * L'état d'une rubrique à circuit. Trois valeurs ne se confondent jamais (reprise du 05/12) : la page servie (A, ce que lisent
 * les familles), le catalogue (ce que NTanova a enregistré, C, que la prochaine construction reprendra) et la correction de
 * l'école (B). Le départ d'une correction est le catalogue au début de la saisie : il ne dit rien de la page servie.
 */
export function blocDeCircuit(e: EntreeCircuit): BlocCircuit {
  const s = e.suivie;
  const ouverte = !!s && EN_COURS.includes(s.statut);
  const commande = ouverte ? 'voir' : e.saisie ? 'reprendre' : 'modifier';
  const servie = !e.sansPage && typeof e.servie === 'object' ? e.servie : null;
  const projection = e.sansPage ? null : e.publiee;
  const famille = servie?.texte ? { legende: SUR_VOTRE_PAGE, texte: servie.texte } : null;
  const avertissement = e.sansPage
    ? null
    : e.servie === 'indisponible'
      ? PAGE_ILLISIBLE
      : e.servie === 'absente'
        ? PAGE_PAS_CONSTRUITE
        : null;
  const vide = e.sansPage
    ? 'Rien n’est encore publié pour ce site.'
    : servie && servie.texte === null
      ? 'Votre page en ligne n’en dit rien.'
      : null;
  // Le catalogue, s'il dit autre chose que la page servie (ou si elle ne se lit pas) et autre chose que `sauf`.
  const enregistre = (sauf: string | null) =>
    projection?.texte && projection.texte !== servie?.texte && projection.texte !== sauf
      ? {
          legende: servie
            ? 'Enregistré par NTanova, à la prochaine mise à jour du site'
            : 'Version publiée',
          texte: projection.texte,
        }
      : null;
  const sur = (texte: string): BlocCircuit => ({
    pastille: SUR_VOTRE_PAGE,
    ton: 'succes',
    icone: 'fait',
    famille: { legende: SUR_VOTRE_PAGE, texte },
    enregistre: enregistre(texte),
    correction: null,
    vide: null,
    avertissement,
    commande,
  });

  if (s?.statut === 'acceptee') {
    // Lue sur la page servie : la correction y est déjà.
    if (servie && s.propose !== null && servie.texte === s.propose) return sur(s.propose);
    return {
      pastille: 'Acceptée, en attente de mise en ligne',
      ton: 'neutre',
      icone: 'attente',
      famille,
      enregistre: enregistre(s.propose),
      correction: {
        legende: 'Acceptée par NTanova, attend sa mise en ligne',
        texte: s.propose ?? RIEN,
      },
      vide,
      avertissement,
      commande,
    };
  }
  const base = { famille, enregistre: enregistre(null), correction: null, vide, avertissement };
  if (s && ouverte)
    return {
      ...base,
      pastille: s.statut === 'precision_demandee' ? 'À vous de répondre' : 'Correction proposée',
      ton: s.statut === 'precision_demandee' ? 'attention' : 'neutre',
      icone: s.statut === 'precision_demandee' ? null : 'attente',
      correction: {
        legende:
          s.statut === 'precision_demandee'
            ? 'Correction proposée : NTanova a une question'
            : 'Correction proposée, chez NTanova',
        texte: s.propose ?? RIEN,
      },
      commande,
    };
  if (e.saisie)
    return {
      ...base,
      pastille: 'Correction commencée, pas envoyée',
      ton: 'attention',
      icone: null,
      commande,
    };
  if (e.sansPage)
    return { ...base, pastille: libelleEtatBloc.sans_page, ton: 'neutre', icone: null, commande };
  if (servie) {
    if (servie.texte === null)
      return { ...base, pastille: libelleEtatBloc.absent, ton: 'neutre', icone: null, commande };
    if (base.enregistre)
      return {
        ...base,
        pastille: 'Mise à jour du site à venir',
        ton: 'neutre',
        icone: 'attente',
        commande,
      };
    return sur(servie.texte);
  }
  if (e.servie === 'absente')
    return { ...base, pastille: libelleEtatBloc.sans_page, ton: 'neutre', icone: null, commande };
  // En cas de panne, le constat antérieur reste consultable sans affirmer ce que la page sert maintenant.
  if (
    e.servie === 'indisponible' &&
    s?.statut === 'en_ligne' &&
    s.proposeePubliee &&
    projection?.texte
  )
    return {
      ...base,
      pastille: 'Dernier constat de mise en ligne',
      ton: 'neutre',
      icone: null,
      famille: { legende: 'Constaté sur votre page par NTanova', texte: projection.texte },
      enregistre: null,
      commande,
    };
  if (!projection)
    return { ...base, pastille: 'Aperçu indisponible', ton: 'neutre', icone: null, commande };
  return {
    ...base,
    pastille: projection.texte === null ? libelleEtatBloc.absent : libelleEtatBloc.publie,
    vide: projection.texte === null ? 'La version publiée n’en dit rien.' : base.vide,
    ton: 'neutre',
    icone: null,
    commande,
  };
}

/** Le rond sans logo de « Ma page » : le sigle, sinon les initiales des premiers mots du nom (sans « [Exemple] »). */
export function initialesDeLEcole(nom: string, sigle: string | null | undefined): string {
  const s = sigle?.trim();
  if (s) return [...s].slice(0, 4).join('').toLocaleUpperCase('fr-FR');
  const petits = new Set(['de', 'du', 'des', 'la', 'le', 'les', 'l', 'd', 'et', 'à', 'au', 'aux']);
  const lettres = nom
    .replace(/\[[^\]]*\]/g, ' ')
    .split(/[\s'’.\-_]+/u)
    .filter((m) => m && !petits.has(m.toLocaleLowerCase('fr-FR')))
    .map((m) => [...m].find((c) => /\p{L}|\p{N}/u.test(c)))
    .filter((c): c is string => !!c);
  return lettres.slice(0, 3).join('').toLocaleUpperCase('fr-FR') || '?';
}

/**
 * Les images de l'en-tête de « Ma page », comme la fiche les pose (`couvertureDeLaFiche`) : la couverture choisie, sinon
 * la photo d'enseigne ; le logo de l'école. Des chemins de la page servie (même origine), jamais du stockage.
 */
export function imagesDeLEnTete(e: Pick<EcolePubliee, 'medias' | 'photo'> | null): {
  couverture: string | null;
  logo: string | null;
} {
  const choisie = e?.medias?.couverture;
  return {
    couverture: choisie
      ? cheminMedia(choisie, 'couverture')
      : e?.photo
        ? cheminPhotoPublique(e.photo)
        : null,
    logo: e?.medias?.logo ? cheminMedia(e.medias.logo, 'logo') : null,
  };
}

/** Ce que lisent les familles des horaires (« Le matin · Le soir ») ; `null` : rien de renseigné. */
export const texteDesHoraires = (h: readonly string[]): string | null => {
  const connus = horairesDansLOrdre(h);
  return connus.length ? libellesDesHoraires(connus).join(' · ') : null;
};

/** Les équipements en une phrase (les mots de l'éditeur) ; `null` : rien de renseigné. */
export function texteDesEquipements(
  lignes: readonly Pick<LigneEquipement, 'cle' | 'nom' | 'etat'>[],
): string | null {
  // Dans l'ordre des noms : la version publiée et la correction se comparent sur cette phrase.
  const noms = (etat: LigneEquipement['etat']) =>
    lignes
      .filter((l) => l.etat === etat)
      .map((l) => nomDeLEquipement(l))
      .sort((a, b) => a.localeCompare(b, 'fr'));
  const oui = noms('present');
  const non = noms('absent');
  if (!oui.length && !non.length) return null;
  return [
    oui.length ? `Il y en a : ${oui.join(', ')}.` : '',
    non.length ? `Il n’y en a pas : ${non.join(', ')}.` : '',
  ]
    .filter(Boolean)
    .join(' ');
}

/** Le mot sur une fiche non confirmée : publié pour l'établissement, la page de ce site ne le montre pas. */
export const MOT_PAS_SUR_CETTE_PAGE =
  'Votre page n’est pas confirmée par la direction : le mot de la direction n’y paraît pas.';

/**
 * Le mot appartient à l'établissement : dit quand il a plusieurs sites, avec ceux dont la page le montre (publiée et
 * confirmée). `null` : un seul site, rien à dire.
 */
export function communDuMot(sites: readonly SiteDuMot[]): string | null {
  if (sites.length < 2) return null;
  const montrent = sites.filter((x) => x.montreLeMot).length;
  return `Commun à tout l’établissement (${sites.length} sites) : ${
    montrent === 0
      ? 'aucune page ne le montre encore'
      : montrent === sites.length
        ? 'il paraît sur chaque page'
        : `il paraît sur ${montrent} page${montrent > 1 ? 's' : ''} sur ${sites.length}`
  }.`;
}

/**
 * Les blocs à circuit de la vue d'ensemble, d'après la version publiée (`publiee` : `undefined` tant qu'elle n'est pas
 * lue ou en panne, `null` quand rien n'est publié pour ce site), les corrections suivies et les saisies de l'onglet. Pur :
 * l'écran et l'exercice par la vraie API (`outils/recette/exercice-page-publiee.mjs`) appellent la même fonction.
 */
export function blocsDesCircuits(e: {
  publiee: EcolePubliee | null | undefined;
  propositions: readonly PropositionHoraires[];
  propositionsEquipements: readonly PropositionEquipements[];
  /** Lot C2-a : les propositions du mot de l'établissement (vides pour un mandat de site, qui ne les lit pas). */
  propositionsMot?: readonly PropositionMot[];
  /** Lot C2-b : les propositions de contact et inscriptions du site. */
  propositionsContact?: readonly PropositionContact[];
  /** Le numéro lu sur l'enseigne (repli en lecture seule, tenu par NTanova) pour prévisualiser un retrait. */
  numeroEnseigne?: string | null;
  /** La fiche est-elle confirmée par la direction ? (condition WhatsApp). */
  confirme?: boolean;
  /** Le jour du Congo, injectable par les tests. */
  aujourdhui?: string;
  saisies: readonly RubriqueVitrine[];
  /** La page servie (`PortVitrineEcole.pageServie`) ; `indisponible` : elle ne se lit pas ; `lecture` : pas encore lue. */
  servie: PageServie | 'indisponible' | 'lecture';
}): { horaires: BlocCircuit; equipements: BlocCircuit; mot: BlocCircuit; contact: BlocCircuit } {
  const aujourdhui = e.aujourdhui ?? jourDuCongo();
  const servieLue = typeof e.servie === 'object' && e.servie.etat === 'lue' ? e.servie : null;
  const servieDe = (texte: (v: ValeursServies) => string | null): EntreeCircuit['servie'] =>
    servieLue ? { texte: texte(servieLue) } : typeof e.servie === 'object' ? 'absente' : e.servie;
  const lue = e.publiee !== undefined;
  const ecole = e.publiee ?? null;
  const sansPage = lue && ecole === null;
  const suivieH = propositionSuivie(e.propositions);
  const suivieE = propositionSuivie(e.propositionsEquipements);
  const suivieC = propositionSuivie(e.propositionsContact ?? []);
  const publieeH = ecole ? { texte: texteDesHoraires(ecole.horaires ?? []) } : null;
  const publieeE = ecole
    ? {
        texte: texteDesEquipements(
          (ecole.equipements ?? []).map((q) => ({
            cle: q.cle,
            nom: q.cle === 'autre' ? q.precision : null,
            etat: q.etat,
          })),
        ),
      }
    : null;
  // Le mot ne paraît que sur une fiche confirmée : la version publiée de CETTE page n'en a pas sinon.
  const suivieM = propositionSuivie(e.propositionsMot ?? []);
  const motMasque = !!ecole && ecole.etat !== 'verifiee';
  const publieeM = ecole ? { texte: motMasque ? null : (ecole.motDirection?.texte ?? null) } : null;
  // Une page construite avant le lot C2-a ne dit pas son mot (`data-mot-servi` absent) : on ne l'affirme pas.
  const servieM: EntreeCircuit['servie'] =
    servieLue && servieLue.mot === undefined ? 'indisponible' : servieDe((v) => v.mot ?? null);
  const confirmeSite = e.confirme ?? ecole?.etat === 'verifiee';
  const enseigneSite =
    e.numeroEnseigne !== undefined ? e.numeroEnseigne : (ecole?.numeroEnseigne ?? null);
  const publieeC = ecole
    ? {
        texte: texteDuContact(
          {
            telephonePublic: ecole.contactPublic?.numero ?? null,
            numeroEnseigne: ecole.numeroEnseigne,
            confirme: ecole.etat === 'verifiee',
            inscriptions: ecole.inscriptions ?? [],
          },
          aujourdhui,
        ),
      }
    : null;
  const contactServiTexte = servieLue?.contact ? texteDuContactServi(servieLue.contact) : null;
  const echeanceContactNonVerifiee =
    contactServiTexte !== null && !contactServiTexte.echeanceVerifiee;
  const servieC: EntreeCircuit['servie'] =
    servieLue && servieLue.contact === undefined
      ? 'indisponible'
      : servieDe(() => contactServiTexte?.texte ?? null);
  const proposeH = suivieH ? texteDesHoraires(suivieH.propose) : null;
  const proposeE = suivieE
    ? texteDesEquipements(
        apercuApres(suivieE.depart, suivieE.changements, suivieE.envoyeeLe.slice(0, 10)),
      )
    : null;
  const departC = suivieC
    ? texteDuContact(
        {
          telephonePublic: suivieC.depart.telephonePublic,
          numeroEnseigne: enseigneSite,
          confirme: confirmeSite,
          inscriptions: suivieC.depart.inscriptions,
        },
        aujourdhui,
      )
    : null;
  const proposeC = suivieC
    ? (() => {
        const apres = contactApres(suivieC.depart, suivieC.propose, suivieC.envoyeeLe.slice(0, 10));
        return texteDuContact(
          {
            telephonePublic: apres.telephonePublic,
            numeroEnseigne: enseigneSite,
            confirme: confirmeSite,
            inscriptions: apres.inscriptions,
          },
          aujourdhui,
        );
      })()
    : null;
  return {
    horaires: blocDeCircuit({
      publiee: publieeH,
      servie: servieDe((v) => texteDesHoraires(v.horaires)),
      sansPage,
      saisie: e.saisies.includes('horaires'),
      suivie: suivieH && {
        statut: suivieH.statut,
        depart: texteDesHoraires(suivieH.depart),
        propose: proposeH,
        proposeePubliee: !!publieeH && publieeH.texte === proposeH,
      },
    }),
    equipements: blocDeCircuit({
      publiee: publieeE,
      servie: servieDe((v) => texteDesEquipements(v.equipements)),
      sansPage,
      saisie: e.saisies.includes('equipements'),
      suivie: suivieE && {
        statut: suivieE.statut,
        depart: texteDesEquipements(suivieE.depart),
        propose: proposeE,
        proposeePubliee: !!publieeE && publieeE.texte === proposeE,
      },
    }),
    mot: (() => {
      const b = blocDeCircuit({
        publiee: publieeM,
        servie: servieM,
        sansPage,
        saisie: e.saisies.includes('mot'),
        suivie: suivieM && {
          statut: suivieM.statut,
          depart: suivieM.depart.texte,
          propose: suivieM.propose,
          proposeePubliee: !!publieeM && publieeM.texte === suivieM.propose,
        },
      });
      return motMasque && !b.avertissement ? { ...b, avertissement: MOT_PAS_SUR_CETTE_PAGE } : b;
    })(),
    contact: (() => {
      const b = blocDeCircuit({
        publiee: publieeC,
        servie: servieC,
        sansPage,
        saisie: e.saisies.includes('contact'),
        suivie: suivieC && {
          statut: suivieC.statut,
          depart: departC,
          propose: proposeC,
          proposeePubliee: !!publieeC && publieeC.texte === proposeC,
        },
      });
      if (!echeanceContactNonVerifiee) return b;
      return {
        ...b,
        pastille:
          b.pastille === libelleEtatBloc.absent
            ? b.enregistre
              ? 'Mise à jour du site à venir'
              : 'Échéance non vérifiée'
            : b.pastille,
        vide: b.vide === 'Votre page en ligne n’en dit rien.' ? null : b.vide,
        avertissement: b.avertissement ?? ECHEANCE_SERVIE_NON_VERIFIEE,
      };
    })(),
  };
}

/**
 * La ligne sous le nom : « Site Plateau · Moungali » ; le lieu tombe quand il répète le nom du site (« Site Plateau »).
 * Un site sans nom (identifiant technique rendu par la base) : le lieu seul, sinon « Site sans nom ».
 */
export function ligneDuSite(site: string, lieu: string | null): string {
  const n = (x: string) =>
    x
      .normalize('NFD')
      .replace(/\p{M}/gu, '')
      .toLowerCase()
      .replace(/^site\s+/, '')
      .trim();
  if (!nomHumainDuSite(site)) return lieu?.trim() || SITE_SANS_NOM;
  return [siteEnMots(site), lieu && n(lieu) !== n(site) ? lieu : null].filter(Boolean).join(' · ');
}
