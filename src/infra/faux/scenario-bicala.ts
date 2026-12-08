/**
 * Le scénario « Bicala School » du faux serveur (lot E, 03/12) : une école fictive à deux sites et une invitation reçue,
 * pour dessiner puis éprouver le parcours « Mon compte → Mon école » sur téléphone et ordinateur. Rien de réel : les noms
 * portent « [Exemple] » et l'adresse finit en `exemple.test`.
 *
 * `?scenario=bicala` sur `/mon-compte/` ou `/mon-ecole/` repart de cet état : il efface l'état de l'école imitée, choisit
 * le compte Google de la directrice fictive pour le prochain « Continuer » et lui donne un nom, puis retire le paramètre
 * de l'adresse (une actualisation ne remet rien à zéro). Le même état sert si `ntanova-faux-scenario` vaut `bicala`.
 *
 * `?scenario=bicala-second-site` (revue du fondateur, 03/12) : la directrice gère déjà Plateau et reçoit une invitation
 * pour Moungali, le second site de la même école.
 *
 * `?scenario=bicala-deux-ecoles` (lot B de « Mon école », 05/12) : la directrice a déjà trois accès actifs, sur deux
 * écoles : Plateau (responsable) et Moungali (tient la page) chez Bicala School, Loandjili (tient la page) chez le
 * Complexe fictif Les Flamboyants. Aucune invitation en attente : de quoi éprouver « Quelle école, quel site ? ».
 *
 * `?scenario=bicala-mot` (lot C2-a, ticket 288) : la même chose, mais la directrice a un accès à TOUT Bicala School (elle
 * propose le mot de la direction, commun aux deux sites) : Plateau, publiée et confirmée, le montre ; Moungali, publiée
 * sans être confirmée, ne le montre pas. Chez Les Flamboyants, son accès est limité à Loandjili : elle lit le mot sans
 * pouvoir le proposer.
 *
 * Lot C1 (« Ma page », 05/12) : le même scénario porte les pages publiées que lit l'aperçu. Plateau (primaire, fiche non
 * confirmée) : frais avec leur OUI, numéro, date d'inscription, mot de la direction remis mais pas affiché, enseigne, une
 * nouvelle. Moungali : rien de publié (la fiche n'est pas visible des familles). Loandjili (supérieur, fiche confirmée) :
 * mot de la direction, logo, couverture, deux formations et leurs frais, une admission. Les images reprennent celles que
 * la construction du faux catalogue produit (`/photos/`, `/medias/`), pour que l'en-tête de « Ma page » les montre.
 */
import type { EcolePubliee } from '../../modele/ports';
import { etatInitial, type EtatEcoleFaux, type InvitationFausse } from './espace-ecole';
import { idDuCompte, reinitialiserSessionFausse } from './session';

export const EMAIL_BICALA = 'direction.bicala@exemple.test';
export const NOM_BICALA = 'Awa Mabiala';
export const BICALA = '30000000-0000-4000-8000-0000000000b0';
export const BICALA_PLATEAU = '40000000-0000-4000-8000-0000000000b1';
export const BICALA_MOUNGALI = '40000000-0000-4000-8000-0000000000b2';
export const JETON_BICALA = 'f'.repeat(64);
const ETABLISSEMENT = '[Exemple] Bicala School';

const jour = (decalage: number) => new Date(Date.now() + decalage * 86_400_000).toISOString();

export const FLAMBOYANTS = '30000000-0000-4000-8000-0000000000c0';
export const FLAMBOYANTS_LOANDJILI = '40000000-0000-4000-8000-0000000000c1';
const FLAMBOYANTS_NOM = '[Exemple] Complexe scolaire Les Flamboyants';

export type ScenarioBicala =
  'bicala' | 'bicala-second-site' | 'bicala-deux-ecoles' | 'bicala-mot' | 'bicala-sans-nom';
const SCENARIOS: readonly string[] = [
  'bicala',
  'bicala-second-site',
  'bicala-deux-ecoles',
  'bicala-mot',
  'bicala-sans-nom',
];
/**
 * Ticket 291 (revue de la PR 293) : Plateau sans libellé, Moungali nommé « annexe », en minuscules. La base rend alors
 * `campus_label` nul pour Plateau ; l'adaptateur le lit vide, comme ce faux serveur. « annexe » reste un nom.
 */
export const NOM_ANNEXE = 'annexe';
export const estScenarioBicala = (x: string | null): x is ScenarioBicala =>
  x !== null && SCENARIOS.includes(x);

export function etatBicala(scenario: ScenarioBicala = 'bicala'): EtatEcoleFaux {
  const e = etatInitial();
  const motDuLot = scenario === 'bicala-mot';
  const deuxEcoles = scenario === 'bicala-deux-ecoles' || motDuLot;
  e.sites.push(
    {
      id: BICALA_PLATEAU,
      etablissementId: BICALA,
      etablissement: ETABLISSEMENT,
      site: 'Plateau',
      actif: true,
      numeroPublic: '731406',
    },
    {
      id: BICALA_MOUNGALI,
      etablissementId: BICALA,
      etablissement: ETABLISSEMENT,
      site: 'Moungali',
      actif: true,
    },
  );
  const invitation: InvitationFausse = {
    id: 'i-bicala',
    jeton: JETON_BICALA,
    email: EMAIL_BICALA,
    etablissementId: BICALA,
    etablissement: ETABLISSEMENT,
    siteId: null,
    site: null,
    role: 'responsable',
    statut: 'en_attente',
    creeeLe: jour(-1),
    expireLe: jour(13),
    canal: 'appel',
    verifieeLe: jour(-1),
    fonction: 'Directrice',
    accepteePar: null,
    accepteeLe: null,
    mandatId: null,
    fermeeLe: null,
    motif: null,
    courrier: {
      etat: 'envoyee',
      demandeLe: jour(-1),
      partiLe: jour(-1),
      erreur: null,
      essais: 1,
      origine: 'https://essai.ntanova.com',
    },
  };
  if (scenario === 'bicala-sans-nom') {
    // Deux accès limités à un site : Plateau (sans libellé, page publiée) et Moungali (« annexe »).
    e.sites.find((s) => s.id === BICALA_PLATEAU)!.site = '';
    e.sites.find((s) => s.id === BICALA_MOUNGALI)!.site = NOM_ANNEXE;
    for (const [id, siteId, site] of [
      ['m-bicala-plateau', BICALA_PLATEAU, ''],
      ['m-bicala-moungali', BICALA_MOUNGALI, NOM_ANNEXE],
    ] as const)
      e.mandats.push({
        id,
        compteId: idDuCompte(EMAIL_BICALA),
        email: EMAIL_BICALA,
        etablissementId: BICALA,
        etablissement: ETABLISSEMENT,
        siteId,
        site,
        role: 'responsable',
        statut: 'actif',
        accordeLe: jour(-30),
      });
    e.pagesPubliees = { [BICALA_PLATEAU]: { ...plateauPublie(), etiquette: null } };
  }
  if (scenario === 'bicala-second-site') {
    e.mandats.push({
      id: 'm-bicala-plateau',
      compteId: idDuCompte(EMAIL_BICALA),
      email: EMAIL_BICALA,
      etablissementId: BICALA,
      etablissement: ETABLISSEMENT,
      siteId: BICALA_PLATEAU,
      site: 'Plateau',
      role: 'responsable',
      statut: 'actif',
      accordeLe: jour(-30),
    });
    Object.assign(invitation, { siteId: BICALA_MOUNGALI, site: 'Moungali' });
  }
  if (deuxEcoles) {
    e.sites.push({
      id: FLAMBOYANTS_LOANDJILI,
      etablissementId: FLAMBOYANTS,
      etablissement: FLAMBOYANTS_NOM,
      site: 'Loandjili',
      actif: true,
      numeroPublic: '731422',
    });
    const mandat = (
      id: string,
      etablissementId: string,
      etablissement: string,
      siteId: string,
      site: string,
      role: 'responsable' | 'tient_la_page',
      delegationContact = false,
    ) => ({
      id,
      compteId: idDuCompte(EMAIL_BICALA),
      email: EMAIL_BICALA,
      etablissementId,
      etablissement,
      siteId,
      site,
      role,
      delegationContact,
      statut: 'actif' as const,
      accordeLe: jour(-30),
    });
    if (motDuLot)
      // Un accès à tout l'établissement : `siteId` nul.
      e.mandats.push({
        ...mandat('m-bicala', BICALA, ETABLISSEMENT, BICALA_PLATEAU, 'Plateau', 'responsable'),
        siteId: null,
        site: null,
      });
    else
      e.mandats.push(
        mandat('m-bicala-plateau', BICALA, ETABLISSEMENT, BICALA_PLATEAU, 'Plateau', 'responsable'),
        mandat(
          'm-bicala-moungali',
          BICALA,
          ETABLISSEMENT,
          BICALA_MOUNGALI,
          'Moungali',
          'tient_la_page',
        ),
      );
    e.mandats.push(
      mandat(
        'm-flamboyants',
        FLAMBOYANTS,
        FLAMBOYANTS_NOM,
        FLAMBOYANTS_LOANDJILI,
        'Loandjili',
        'tient_la_page',
        true,
      ),
    );
  } else if (scenario !== 'bicala-sans-nom') e.invitations.push(invitation);
  if (deuxEcoles) {
    e.sites.find((s) => s.id === BICALA_MOUNGALI)!.publie = motDuLot;
    e.sites.find((s) => s.id === FLAMBOYANTS_LOANDJILI)!.confirme = true;
    e.pagesPubliees = {
      [BICALA_PLATEAU]: plateauPublie(),
      [FLAMBOYANTS_LOANDJILI]: loandjiliPubliee(),
    };
  }
  if (motDuLot) {
    // Plateau est confirmée : elle montre le mot ; Loandjili aussi. Le mot vit à l'établissement.
    e.sites.find((s) => s.id === BICALA_PLATEAU)!.confirme = true;
    e.sites.find((s) => s.id === FLAMBOYANTS_LOANDJILI)!.confirme = true;
    e.pagesPubliees![BICALA_PLATEAU]!.etat = 'verifiee';
    e.mots = {
      [BICALA]: {
        texte: '[Exemple] Une école de quartier, attentive à chaque enfant.',
        ditLe: jourSeul(-15),
        source: 'administration',
        revision: 'r-mot-bicala-1',
      },
      [FLAMBOYANTS]: {
        texte: '[Exemple] Des formations courtes, tournées vers l’emploi.',
        ditLe: jourSeul(-8),
        source: 'ecole',
        revision: 'r-mot-flamboyants-1',
      },
    };
  }
  e.pages = {
    ...e.pages,
    [BICALA_PLATEAU]: {
      horaires: ['matin'],
      source: 'administration',
      ditLe: jour(-20).slice(0, 10),
      telephonePublic: null,
      accordLe: null,
      sourceTelephone: null,
      numeroEnseigne: '242060000001',
      inscriptions: [{ anneeScolaire: annee(0), limite: jourSeul(20), declareeLe: jourSeul(-5) }],
      revisionContact: '7c000000-0000-4000-8000-0000000000b1',
    },
    [BICALA_MOUNGALI]: {
      horaires: ['journee'],
      source: 'ecole',
      ditLe: jour(-45).slice(0, 10),
      telephonePublic: null,
      accordLe: null,
      sourceTelephone: null,
      numeroEnseigne: null,
      inscriptions: [],
    },
    [FLAMBOYANTS_LOANDJILI]: {
      horaires: ['matin', 'soir'],
      source: 'ecole',
      ditLe: jour(-12).slice(0, 10),
      telephonePublic: '242050000002',
      accordLe: jourSeul(-8),
      sourceTelephone: 'administration',
      numeroEnseigne: null,
      inscriptions: [],
      revisionContact: '7c000000-0000-4000-8000-0000000000c1',
    },
  };
  return e;
}

const jourSeul = (decalage: number) => jour(decalage).slice(0, 10);
const annee = (decalage: number) => {
  const a = new Date(Date.now() + decalage * 86_400_000).getFullYear();
  return `${a}-${a + 1}`;
};

/** Ce que la projection publique rend pour Plateau (primaire, fiche relevée sur place, non confirmée). */
function plateauPublie(): EcolePubliee {
  const oui = jourSeul(-10);
  return {
    id: BICALA_PLATEAU,
    institutionId: BICALA,
    divisionId: 'exemple-plateau',
    slug: 'bicala-school-plateau',
    numero: '731406',
    nom: ETABLISSEMENT,
    etiquette: 'Plateau',
    arrondissement: 'plateau',
    adresse: ['congo', 'brazzaville', 'plateau'],
    divisionNoms: ['Congo', 'Brazzaville', 'Plateau'],
    quartier: 'Plateau-Centre',
    typeEcole: 'privee',
    niveaux: ['maternelle', 'primaire'],
    programme: 'Programme congolais',
    formations: [],
    repere: 'Face à la pharmacie du rond-point',
    numeroEnseigne: '242060000001',
    latitude: -4.27,
    longitude: 15.28,
    etat: 'relevee',
    verifieeLe: null,
    releveeLe: jourSeul(-60),
    situeeLe: null,
    misAJourLe: jour(-10),
    sigle: 'BS',
    fondeeEn: 2009,
    siteWeb: null,
    horaires: ['matin'],
    langues: ['francais'],
    motDirection: {
      texte: '[Exemple] Une école de quartier, attentive à chaque enfant.',
      ditLe: jourSeul(-15),
    },
    photo: { id: '93000000-0000-4000-8000-000000000001', prisLe: jourSeul(-60) },
    medias: { logo: null, couverture: null, galerie: [] },
    frais: [
      {
        id: 'f-plateau-1',
        cycle: 'maternelle',
        minimum: 12_500,
        maximum: 12_500,
        periode: 'mois',
        precisionPeriode: null,
        inscription: 10_000,
        anneeScolaire: annee(0),
        declaresLe: oui,
        note: null,
        confirmeLe: oui,
      },
      {
        id: 'f-plateau-2',
        cycle: 'primaire',
        classe: 'CP1 à CM2',
        minimum: 15_000,
        maximum: 15_000,
        periode: 'mois',
        precisionPeriode: null,
        inscription: 10_000,
        anneeScolaire: annee(0),
        declaresLe: oui,
        note: null,
        confirmeLe: oui,
      },
    ],
    contactPublic: null,
    inscriptions: [
      { id: 'd-plateau', anneeScolaire: annee(0), limite: jourSeul(20), declareeLe: jourSeul(-5) },
    ],
    nouvelles: [
      {
        id: 'n-plateau',
        genre: 'evenement',
        titre: '[Exemple] Kermesse de fin de trimestre',
        texte: 'Les familles sont invitées samedi.',
        publieeLe: jourSeul(-3),
        fournieParLEcole: true,
        media: null,
      },
    ],
    equipements: [],
    admission: null,
  };
}

/** Ce que la projection publique rend pour Loandjili (supérieur, fiche confirmée par la direction). */
function loandjiliPubliee(): EcolePubliee {
  const oui = jourSeul(-8);
  return {
    id: FLAMBOYANTS_LOANDJILI,
    institutionId: FLAMBOYANTS,
    divisionId: 'exemple-loandjili',
    slug: 'complexe-scolaire-les-flamboyants-loandjili',
    numero: '731422',
    nom: FLAMBOYANTS_NOM,
    etiquette: 'Loandjili',
    arrondissement: 'loandjili',
    adresse: ['congo', 'pointe-noire', 'loandjili'],
    divisionNoms: ['Congo', 'Pointe-Noire', 'Loandjili'],
    quartier: null,
    typeEcole: 'privee',
    niveaux: ['superieur'],
    programme: null,
    formations: [
      {
        id: 'p-loandjili-1',
        cycle: 'superieur',
        titre: 'Comptabilité et gestion',
        domaine: null,
        serie: null,
        diplome: 'bts',
        rythmes: ['jour', 'soir'],
        dureeAnnees: 2,
      },
      {
        id: 'p-loandjili-2',
        cycle: 'superieur',
        titre: 'Informatique de gestion',
        domaine: null,
        serie: null,
        diplome: 'bts',
        rythmes: ['jour'],
        dureeAnnees: 2,
      },
    ],
    repere: null,
    numeroEnseigne: null,
    latitude: null,
    longitude: null,
    etat: 'verifiee',
    verifieeLe: jourSeul(-8),
    releveeLe: jourSeul(-40),
    situeeLe: null,
    misAJourLe: jour(-8),
    sigle: 'CSF',
    fondeeEn: 2015,
    siteWeb: 'https://flamboyants.exemple.test/',
    horaires: ['matin', 'soir'],
    motDirection: {
      texte: '[Exemple] Des formations courtes, tournées vers l’emploi.',
      ditLe: jourSeul(-8),
    },
    medias: {
      logo: {
        id: '95000000-0000-4000-8000-000000000001',
        sujet: 'logo',
        legende: null,
        prisLe: null,
      },
      couverture: {
        id: '95000000-0000-4000-8000-000000000002',
        sujet: 'batiment',
        legende: null,
        prisLe: null,
      },
      galerie: [],
    },
    frais: ['p-loandjili-1', 'p-loandjili-2'].map((formationId, i) => ({
      id: `f-loandjili-${i}`,
      cycle: 'superieur' as const,
      minimum: 450_000,
      maximum: 450_000,
      periode: 'annee' as const,
      precisionPeriode: null,
      inscription: 50_000,
      anneeScolaire: annee(0),
      declaresLe: oui,
      note: null,
      confirmeLe: oui,
      formationId,
    })),
    contactPublic: { numero: '242050000002', accordLe: oui },
    inscriptions: [],
    nouvelles: [],
    equipements: [],
    admission: {
      anneeScolaire: annee(0),
      pieces: ['Relevé de notes du bac', 'Pièce d’identité'],
      ouDeposer: 'Au secrétariat du site',
      surPlaceSeulement: true,
      declareeLe: oui,
      etapes: [{ etape: 'dossiers', debut: jourSeul(-10), fin: jourSeul(30) }],
    },
  };
}

/** `?scenario=bicala` (ou un autre scénario Bicala) : repartir de cet état, avec la directrice fictive comme prochain compte Google. */
export function poserScenarioBicala(): void {
  if (typeof location === 'undefined') return;
  const params = new URLSearchParams(location.search);
  const scenario = params.get('scenario');
  if (!estScenarioBicala(scenario)) return;
  localStorage.setItem('ntanova-faux-scenario', scenario);
  localStorage.removeItem('ntanova-faux-ecole');
  localStorage.removeItem('ntanova-faux-ecole-page-servie');
  localStorage.setItem('ntanova-faux-ecole-compte', EMAIL_BICALA);
  const profils = JSON.parse(localStorage.getItem('ntanova-faux-ecole-profils') ?? '{}') as Record<
    string,
    unknown
  >;
  profils[EMAIL_BICALA] = { nom: NOM_BICALA, creeLe: jour(0) };
  localStorage.setItem('ntanova-faux-ecole-profils', JSON.stringify(profils));
  reinitialiserSessionFausse();
  try {
    sessionStorage.clear();
  } catch {
    // Rien.
  }
  params.delete('scenario');
  const reste = params.toString();
  history.replaceState(
    history.state,
    '',
    location.pathname + (reste ? `?${reste}` : '') + location.hash,
  );
}
