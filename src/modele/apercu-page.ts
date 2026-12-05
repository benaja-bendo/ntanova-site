/**
 * Lot C1 de « Mon école » (planches `Cn-p2-editeur-tel` et `-ordi`, 04/12) : la page d'un site, bloc par bloc, comme un
 * parent la voit, d'après la version PUBLIÉE (la projection publique, `PortVitrineEcole.pagePubliee`). TypeScript pur :
 * pour chaque rubrique, ce qui paraît, son état et la porte honnête quand l'école ne peut pas la corriger d'ici.
 *
 * - Seules les rubriques « Horaires » et « Équipements et services » ont un circuit (proposer, relire, constater) : l'écran
 *   les branche sur leurs parcours. Les autres ne portent aucun « Modifier » : « Demander un changement à NTanova » ouvre
 *   Contact (décision du 02/12), avec un motif d'une liste fermée et le numéro public de la fiche, rien d'autre.
 * - Les règles d'affichage sont celles de la fiche (`FicheEcole.astro`) : un mot de la direction ne paraît que sur une fiche
 *   confirmée ; les frais publics sont ceux qui portent le OUI daté (la projection n'en donne pas d'autres) ; une admission
 *   ou des nouvelles passées ne paraissent plus.
 * - « Publié » n'est pas « En ligne » : la page servie reprend la projection à sa construction suivante. Seules les deux
 *   rubriques à circuit ont un constat à l'adresse publique (révision par rubrique) et peuvent dire « Sur votre page ».
 */
import type { MotifContact } from './contact-contexte';
import { prochaineInscription } from './inscriptions';
import {
  libelleDiplome,
  libelleLangue,
  libelleNiveau,
  libelleTypeEcole,
  typeInformatif,
} from './libelles';
import { lienContact } from './liens-demandes';
import { montantFrais } from './frais-ecole';
import { dateLongue } from './pointe-noire';
import type { EcolePubliee } from './ports';
import { periodeCourte } from './presentation-fiche';
import { afficherTelephone } from './telephone';
import {
  admissionAMontrer,
  anneeDesFrais,
  estDuSuperieur,
  fourchetteEnMots,
  inscriptionDesFrais,
  libelleLigneDeFrais,
  lignesDeFraisDeLEcole,
  nouvellesAMontrer,
  siteWebLisible,
} from './vitrine';
import type { RubriqueVitrine } from './vitrine-ecole';

/** Les rubriques de l'aperçu, dans l'ordre des planches ; `horaires` et `equipements` ont leur circuit. */
export type RubriqueApercu =
  | 'identite'
  | 'presentation'
  | 'frais'
  | 'contacts'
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
 * - `masque` : publiée, mais la fiche ne la montre pas (le mot de la direction sur une fiche non confirmée) ;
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

export interface BlocApercu {
  rubrique: Exclude<RubriqueApercu, RubriqueVitrine>;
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
  presentation: 'Mot de la direction',
  frais: 'Frais',
  contacts: 'Contact et inscriptions',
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
  'presentation',
  'frais',
  'contacts',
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
  presentation: 'mot',
  frais: 'frais',
  contacts: 'maj',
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

/** Ce qui est commun à tous les sites : le nom, le mot de la direction et le logo appartiennent à l'établissement. */
const COMMUN: Partial<Record<BlocApercu['rubrique'], string>> = {
  identite: 'Le nom, le sigle, l’année et le site web sont communs à tous les sites de l’école.',
  presentation: 'Commun à tous les sites de l’école.',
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
      r !== 'horaires' && r !== 'equipements' && (r !== 'admission' || admissionOuverte(e)),
  );
  const commun = ctx.plusieursSites;
  if (!e) return rubriques.map((r) => bloc(r, 'sans_page', [], null, commun));
  return rubriques.map((r) => {
    switch (r) {
      case 'identite':
        return identite(e, commun);
      case 'presentation':
        return presentation(e, commun);
      case 'frais':
        return frais(e);
      case 'contacts':
        return contacts(e, ctx.aujourdhui);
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
  if (e.agrement) lignes.push({ libelle: 'Agrément', valeur: e.agrement.reference });
  return bloc('identite', 'publie', lignes, null, commun);
}

function presentation(e: EcolePubliee, commun: boolean): BlocApercu {
  const mot = e.motDirection;
  if (!mot)
    return bloc('presentation', 'absent', [], 'Aucun mot de la direction n’est publié.', commun);
  const lignes = [{ libelle: `Remis le ${dateLongue(mot.ditLe)}`, valeur: mot.texte }];
  if (e.etat !== 'verifiee')
    return bloc(
      'presentation',
      'masque',
      lignes,
      'Il ne paraît que sur une fiche confirmée par la direction : les familles ne le voient pas encore.',
      commun,
    );
  return bloc('presentation', 'publie', lignes, null, commun);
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

function contacts(e: EcolePubliee, aujourdhui: string): BlocApercu {
  const lignes: LigneBloc[] = [];
  if (e.contactPublic) {
    lignes.push({ libelle: 'Téléphone', valeur: afficherTelephone(e.contactPublic.numero) });
    if (e.etat === 'verifiee') lignes.push({ libelle: 'WhatsApp', valeur: 'le même numéro' });
  } else if (e.numeroEnseigne)
    lignes.push({ libelle: 'Lu sur l’enseigne', valeur: afficherTelephone(e.numeroEnseigne) });
  const date = prochaineInscription(e.inscriptions ?? [], aujourdhui);
  if (date)
    lignes.push({
      libelle: `Inscriptions ${date.anneeScolaire}`,
      valeur: `jusqu’au ${dateLongue(date.limite)}`,
    });
  return bloc(
    'contacts',
    etatDe(lignes),
    lignes,
    lignes.length ? null : 'Ni numéro ni date d’inscription publiés.',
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
