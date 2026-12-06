/**
 * Lot 2 SaaS (ticket 258) puis lot 3 : « Ma page » dans `/mon-ecole/`. La personne mandatée reconnaît son site, ouvre et
 * partage sa fiche publique, voit chaque rubrique et son état ; dans une rubrique, elle lit ce que voient les familles,
 * prépare une correction, la prévisualise et l'envoie (planches « Ma page » et « Suivi », 29/11). Rien ne s'écrit sur la
 * fiche : la proposition part chez NTanova, qui relit avant de publier, puis constate la mise en ligne. Trois rubriques :
 * Mot de la direction (commun à l'établissement, lot C2-a), Horaires, Équipements et services.
 *
 * - La base relit le mandat à chaque appel ; l'écran relit aussi les accès après un refus.
 * - L'envoi porte un identifiant tiré ici, gardé tant que le contenu ne change pas : un double appui ou une réponse perdue
 *   rejoue la même proposition, jamais une deuxième.
 * - Une réponse arrivée après une déconnexion ou un changement de compte est jetée.
 * - Rien n'est gardé hors de la mémoire de l'onglet (règle du téléphone partagé) ; la rubrique ouverte vit dans l'entrée
 *   d'historique (retour du navigateur, F5), jamais dans un stockage.
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import type { PortEspaceEcole } from '../../modele/espace-ecole';
import type { PageContact, PropositionContact } from '../../modele/contact-propose';
import {
  type ChangementEquipement,
  type PageEquipements,
  type PropositionEquipements,
} from '../../modele/equipements-proposes';
import { ErreurReseau } from '../../modele/ports';
import {
  motAttendUneConfirmation,
  type PageMot,
  type PropositionMot,
} from '../../modele/mot-propose';
import { libelleHoraire } from '../../modele/libelles';
import { listes } from '../../modele/listes';
import { blocsDeLApercu } from '../../modele/apercu-page';
import { jourDuCongo } from '../../modele/date-declaration';
import { dateLongue } from '../../modele/pointe-noire';
import { libellesDesHoraires } from '../../modele/presentation-fiche';
import {
  EN_COURS,
  ErreurProposition,
  basculerHoraire,
  choixApresRelecture,
  erreurHoraires,
  erreurReponse,
  etapesDuSuivi,
  gestePrincipal,
  libelleRubrique,
  libelleStatutProposition,
  lienFichePublique,
  lienPagePublique,
  memeEnvoi,
  peutRepondre,
  peutRetirer,
  phraseDuRefus,
  phraseRefusProposition,
  correctionOuverte,
  propositionSuivie,
  publicationDesHoraires,
  suiviDeLaCorrection,
  type EnvoiHoraires,
  type GestePrincipal,
  type ReponseEcole,
  type Horaire,
  type PageHoraires,
  type PropositionHoraires,
  type RubriqueVitrine,
} from '../../modele/vitrine-ecole';
import { remonterEcranEcole } from './CadreEcole';
import {
  brouillonContactVide,
  ResumeContact,
  RubriqueContact,
  type BrouillonContact,
  type SaisieContact,
} from './RubriqueContact';
import {
  ResumeEquipements,
  RubriqueEquipements,
  type SaisieEquipements,
} from './RubriqueEquipements';
import { OuParaitLeMot, ResumeMot, RubriqueMot, type SaisieMot } from './RubriqueMot';
import {
  Bloc,
  BlocACircuit,
  BlocsDeLaPage,
  EnTeteDeLaPage,
  usePagePubliee,
  usePageServie,
} from './ApercuDeLaPage';
import { ApercuFamille } from './ApercuFamille';
import {
  construireChangementsLot1,
  dernierePropositionDe,
  propositionOuverteSur,
  resumeAdmission,
  resumeAgrement,
  resumeEnseignement,
  resumeFormationsSuperieur,
  resumeFrais,
  resumeLocalisation,
  resumeNouvelles,
  resumePlacesEffectifs,
  resumePropositionGenerique,
  type BrouillonsLot1,
} from './editeur-helpers';
import { RubriqueAdmission } from './RubriqueAdmission';
import { RubriqueAgrement } from './RubriqueAgrement';
import { RubriqueEnseignement } from './RubriqueEnseignement';
import { RubriqueFormationsSuperieur } from './RubriqueFormationsSuperieur';
import { RubriqueFrais } from './RubriqueFrais';
import { RubriqueNouvelles } from './RubriqueNouvelles';
import { RubriquePlacesEffectifs } from './RubriquePlacesEffectifs';
import { RecapitulatifEnvoi } from './RecapitulatifEnvoi';
import { RetraitUrgent, type CibleRetraitUrgent } from './RetraitUrgent';
import { RubriqueIdentite } from './RubriqueIdentite';
import { RubriqueImages } from './RubriqueImages';
import { RubriqueLocalisation } from './RubriqueLocalisation';
import type { EtatEditeurSite, PropositionGenerique } from '../../modele/editeur-page';
import { blocsDesCircuits, communDuMot } from '../../modele/apercu-page';
import { IconeCorriger, IconeEnvoi, IconeOeil } from '@/ui/shadcn/icones';
import { Bandeau } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';

// Les mots de la fiche publique (« Le matin seulement », « Le matin · L’après-midi ») : ce que lisent les familles.
const liste = (h: readonly Horaire[]) =>
  h.length ? libellesDesHoraires(h).join(' · ') : 'aucun horaire';

export type Lecture =
  | { etat: 'lecture' }
  | {
      etat: 'pret';
      page: PageHoraires;
      propositions: PropositionHoraires[];
      equipements: PageEquipements;
      propositionsEquipements: PropositionEquipements[];
      /** Lot C2-a : le mot de l'établissement et ses propositions (vides pour un accès limité au site). */
      mot: PageMot;
      propositionsMot: PropositionMot[];
      /** Lot C2-b : le contact public, le repli enseigne, les dates limites d'inscription et les propositions du site. */
      contact: PageContact;
      propositionsContact: PropositionContact[];
      /** Lot éditeur 1 : état consolidé (identité, logo, médias, localisation) et toutes les propositions du site. */
      editeur: EtatEditeurSite | null;
      propositionsSite: PropositionGenerique[];
    }
  | { etat: 'refus'; phrase: string }
  | { etat: 'erreur'; reseau: boolean };

type Envoi =
  | { etat: 'repos' }
  | { etat: 'en_cours' }
  /** `id` : la proposition partie ; le bandeau la suit tant qu'elle attend la relecture. */
  | { etat: 'parti'; id: string; rejouee: boolean }
  | { etat: 'erreur'; phrase: string; reessayer: boolean };

/**
 * Les saisies non envoyées, par site et par rubrique, dans la mémoire de l'onglet : changer de site puis revenir retrouve
 * le bon formulaire. `poseesSur` : la fiche sur laquelle la saisie a été posée (les équipements : sa version de départ).
 */
export type Brouillons = Map<
  string,
  {
    horaires?: { choix: Horaire[]; poseesSur: Horaire[] };
    equipements?: { changements: ChangementEquipement[]; poseesSur: string };
    /** Le mot (`texte` nul : le retrait), posé sur une version de départ du mot. */
    mot?: { texte: string | null; poseSur: string };
    /** Contact et inscriptions en cours de saisie, posés sur une version de départ. */
    contact?: { brouillon: BrouillonContact; poseSur: string };
    /** Lot éditeur 1 : brouillons en mémoire de l'onglet (jamais stockés sur téléphone partagé). */
    lot1?: BrouillonsLot1;
  }
>;

export interface EtatPageDuSite {
  lecture: Lecture;
  lire: (garderChoix?: boolean) => Promise<void>;
  choix: Horaire[];
  basculer: (h: Horaire) => void;
  ficheChangee: boolean;
  /** Les changements d'équipements préparés, pas encore envoyés. */
  equipements: SaisieEquipements;
  /** Le mot de la direction en cours d'écriture. */
  mot: SaisieMot;
  /** Le contact et les dates limites d'inscription en cours de saisie. */
  contact: SaisieContact;
  /** Brouillons du lot éditeur 1 (identité, logo, images, localisation). */
  lot1: {
    valeurs: BrouillonsLot1;
    poser: (maj: (prec: BrouillonsLot1) => BrouillonsLot1) => void;
    vider: () => void;
  };
  /** Les rubriques où une correction est commencée, pas encore envoyée (dans l'ordre des rubriques). */
  saisies: RubriqueVitrine[];
  saisieEnCours: boolean;
}

/**
 * La page d'un site (lot E) : lue une fois pour l'Accueil, Ma page et Suivi ; relue au retour sur l'écran et quand le
 * réseau revient. Le composant qui l'appelle porte `key={siteId}` : un autre site repart de zéro, sauf sa saisie gardée.
 */
export function usePageDuSite({
  port,
  siteId,
  relireAcces,
  brouillons,
}: {
  port: PortEspaceEcole;
  siteId: string;
  relireAcces: (avis?: string) => Promise<void>;
  brouillons: Brouillons;
}): EtatPageDuSite {
  const brouillon = brouillons.get(siteId);
  const [lecture, setLecture] = useState<Lecture>({ etat: 'lecture' });
  const [choix, setChoix] = useState<Horaire[]>(brouillon?.horaires?.choix ?? []);
  // Les horaires de la fiche sur lesquels les cases ont été posées : des cases différentes sont une saisie en cours.
  const poseesSur = useRef<Horaire[]>(brouillon?.horaires?.poseesSur ?? []);
  const choixCourant = useRef<Horaire[]>(choix);
  const [ficheChangee, setFicheChangee] = useState(false);
  // Les équipements : des changements (pas un état complet), posés sur une version de départ de la rubrique.
  const [changements, setChangements] = useState<ChangementEquipement[]>(
    brouillon?.equipements?.changements ?? [],
  );
  const changementsCourants = useRef<ChangementEquipement[]>(changements);
  const equipementsPosesSur = useRef<string | null>(brouillon?.equipements?.poseesSur ?? null);
  // Le même départ, en état : l'écran compare la page relue à ce départ (revue de la PR 274).
  const [depart, setDepart] = useState<string | null>(brouillon?.equipements?.poseesSur ?? null);
  const poserDepart = (v: string | null) => {
    equipementsPosesSur.current = v;
    setDepart(v);
  };
  const baseEquipements = useRef<string | null>(null);
  const [equipementsChanges, setEquipementsChanges] = useState(false);
  // Le mot : un texte (ou le retrait), posé sur une version de départ du mot, comme les équipements.
  const [motTexte, setMotTexte] = useState<string | null | undefined>(brouillon?.mot?.texte);
  const motCourant = useRef<string | null | undefined>(brouillon?.mot?.texte);
  const motPoseSur = useRef<string | null>(brouillon?.mot?.poseSur ?? null);
  const [motDepart, setMotDepart] = useState<string | null>(brouillon?.mot?.poseSur ?? null);
  const poserMotDepart = (v: string | null) => {
    motPoseSur.current = v;
    setMotDepart(v);
  };
  const baseMot = useRef<string | null>(null);
  const [motChange, setMotChange] = useState(false);
  // Contact et inscriptions : brouillon posé sur une version de départ de la rubrique `contact`.
  const [contactBrouillon, setContactBrouillon] = useState<BrouillonContact>(
    brouillon?.contact?.brouillon ?? { inscriptions: [] },
  );
  const contactCourant = useRef<BrouillonContact>(contactBrouillon);
  const contactPoseSur = useRef<string | null>(brouillon?.contact?.poseSur ?? null);
  const [contactDepart, setContactDepart] = useState<string | null>(
    brouillon?.contact?.poseSur ?? null,
  );
  const poserContactDepart = (v: string | null) => {
    contactPoseSur.current = v;
    setContactDepart(v);
  };
  const baseContact = useRef<string | null>(null);
  const [contactChange, setContactChange] = useState(false);
  const [lot1State, setLot1State] = useState<BrouillonsLot1>(brouillon?.lot1 ?? {});
  const lot1Courant = useRef<BrouillonsLot1>(lot1State);
  const lectureEnCours = useRef(0);
  const premiereLecture = useRef(!brouillon?.horaires);

  const memes = (a: readonly Horaire[], b: readonly Horaire[]) =>
    a.length === b.length && a.every((h) => b.includes(h));
  const lot1Vide = (b: BrouillonsLot1) =>
    !b.identiteEtab && !b.identiteSite && !b.logo && !b.mediasSite && !b.localisation;
  // Le brouillon du site : ce qui diffère de la fiche, par rubrique ; rien de commencé, rien de gardé.
  const garder = () => {
    const horaires = memes(choixCourant.current, poseesSur.current)
      ? undefined
      : { choix: choixCourant.current, poseesSur: poseesSur.current };
    const equipements = changementsCourants.current.length
      ? { changements: changementsCourants.current, poseesSur: equipementsPosesSur.current ?? '' }
      : undefined;
    const mot =
      motCourant.current === undefined
        ? undefined
        : { texte: motCourant.current, poseSur: motPoseSur.current ?? '' };
    const contact = brouillonContactVide(contactCourant.current)
      ? undefined
      : { brouillon: contactCourant.current, poseSur: contactPoseSur.current ?? '' };
    const lot1 = lot1Vide(lot1Courant.current) ? undefined : lot1Courant.current;
    if (!horaires && !equipements && !mot && !contact && !lot1) brouillons.delete(siteId);
    else
      brouillons.set(siteId, {
        ...(horaires && { horaires }),
        ...(equipements && { equipements }),
        ...(mot && { mot }),
        ...(contact && { contact }),
        ...(lot1 && { lot1 }),
      });
  };
  const poserLot1 = (maj: (prec: BrouillonsLot1) => BrouillonsLot1) => {
    const suivant = maj(lot1Courant.current);
    lot1Courant.current = suivant;
    setLot1State(suivant);
    garder();
  };
  const poserContact = (b: BrouillonContact) => {
    if (brouillonContactVide(contactCourant.current) || brouillonContactVide(b)) {
      poserContactDepart(baseContact.current);
      setContactChange(false);
    }
    contactCourant.current = b;
    setContactBrouillon(b);
    garder();
  };
  const poserMot = (t: string | null | undefined) => {
    // Le premier geste se pose sur le mot relu ; les suivants gardent ce départ (voir `poserChangements`).
    if (motCourant.current === undefined || t === undefined) {
      poserMotDepart(baseMot.current);
      setMotChange(false);
    }
    motCourant.current = t;
    setMotTexte(t);
    garder();
  };
  const poserChangements = (c: ChangementEquipement[]) => {
    // Le premier changement se pose sur la page relue. Les suivants gardent ce départ, même si la page a changé entre-temps :
    // seule la personne, en confirmant qu'elle a relu (`confirmer`), recale son brouillon (revue de la PR 274). Sinon une
    // retouche d'une autre ligne ferait passer, sans qu'elle l'ait vu, sa correction par-dessus un changement de NTanova.
    if (changementsCourants.current.length === 0) {
      poserDepart(baseEquipements.current);
      setEquipementsChanges(false);
    }
    if (c.length === 0) setEquipementsChanges(false);
    changementsCourants.current = c;
    setChangements(c);
    garder();
  };

  // La lecture rend son résultat (ou rien, si le compte a changé entre-temps) ; l'appliquer est un autre geste.
  const charger = useCallback(async (): Promise<Lecture | null> => {
    const moi = port.compte();
    if (!moi) return null;
    const n = ++lectureEnCours.current;
    const encoreCourante = () => n === lectureEnCours.current && port.compte() === moi;
    try {
      const [
        page,
        propositions,
        equipements,
        propositionsEquipements,
        mot,
        propositionsMot,
        contact,
        propositionsContact,
        editeur,
        propositionsSite,
      ] = await Promise.all([
        port.pageHoraires(siteId),
        port.propositions(siteId),
        port.pageEquipements(siteId),
        port.propositionsEquipements(siteId),
        port.pageMot(siteId),
        port.propositionsMot(siteId),
        port.pageContact(siteId),
        port.propositionsContact(siteId),
        port.etatEditeur ? port.etatEditeur(siteId).catch(() => null) : Promise.resolve(null),
        port.propositionsSite ? port.propositionsSite(siteId).catch(() => []) : Promise.resolve([]),
      ]);
      return encoreCourante()
        ? {
            etat: 'pret',
            page,
            propositions,
            equipements,
            propositionsEquipements,
            mot,
            propositionsMot,
            contact,
            propositionsContact,
            editeur,
            propositionsSite,
          }
        : null;
    } catch (e) {
      if (!encoreCourante()) return null;
      if (e instanceof ErreurProposition) {
        if (e.refus === 'sans_mandat') void relireAcces();
        return { etat: 'refus', phrase: phraseRefusProposition[e.refus] };
      }
      return { etat: 'erreur', reseau: e instanceof ErreurReseau || !navigator.onLine };
    }
  }, [port, siteId, relireAcces]);

  /**
   * `garderChoix` : relecture pendant que la personne est sur l'écran (retour, réseau, refus « a_relire »). Une saisie en
   * cours reste, pour comparer avec la fiche relue ; sinon les cases reprennent la fiche (après une acceptation : les
   * horaires acceptés). Une saisie gardée pour ce site se reprend de même à sa première lecture. Les changements
   * d'équipements restent toujours (l'écran les vide après l'envoi) ; une version de départ changée sous eux se dit.
   */
  const appliquer = useCallback(
    (l: Lecture | null, garderChoix = false) => {
      if (!l) return;
      setLecture(l);
      if (l.etat !== 'pret') return;
      if (premiereLecture.current || !garderChoix) {
        poseesSur.current = l.page.horaires;
        choixCourant.current = l.page.horaires;
        setChoix(l.page.horaires);
        setFicheChangee(false);
      } else {
        const r = choixApresRelecture(choixCourant.current, poseesSur.current, l.page.horaires);
        if (!r.ficheChangee) poseesSur.current = l.page.horaires;
        choixCourant.current = r.choix;
        setChoix(r.choix);
        setFicheChangee(r.ficheChangee);
      }
      const base = JSON.stringify(l.equipements.base);
      baseEquipements.current = base;
      if (changementsCourants.current.length === 0) {
        poserDepart(base);
        setEquipementsChanges(false);
      } else setEquipementsChanges(equipementsPosesSur.current !== base);
      const bm = JSON.stringify(l.mot.base);
      baseMot.current = bm;
      if (motCourant.current === undefined) {
        poserMotDepart(bm);
        setMotChange(false);
      } else setMotChange(motPoseSur.current !== bm);
      const bc = JSON.stringify(l.contact.base);
      baseContact.current = bc;
      if (brouillonContactVide(contactCourant.current)) {
        poserContactDepart(bc);
        setContactChange(false);
      } else setContactChange(contactPoseSur.current !== bc);
      garder();
      premiereLecture.current = false;
    },
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [siteId],
  );
  const lire = useCallback(
    async (garderChoix = false) => appliquer(await charger(), garderChoix),
    [appliquer, charger],
  );

  useEffect(() => {
    let actif = true;
    // Une saisie gardée pour ce site : la première lecture la compare à la fiche, sans l'effacer.
    const reprise = !premiereLecture.current;
    void charger().then((l) => {
      if (actif) appliquer(l, reprise);
    });
    // Au retour sur l'écran, la décision de NTanova se relit ; une saisie en cours reste.
    const auRetour = () => {
      if (document.visibilityState !== 'visible') return;
      void charger().then((l) => {
        if (actif) appliquer(l, true);
      });
    };
    document.addEventListener('visibilitychange', auRetour);
    addEventListener('online', auRetour);
    return () => {
      actif = false;
      document.removeEventListener('visibilitychange', auRetour);
      removeEventListener('online', auRetour);
    };
  }, [charger, appliquer]);

  const identiteDe = (c: Pick<ChangementEquipement, 'cle' | 'nom'>) =>
    `${c.cle}|${c.cle === 'autre' ? (c.nom ?? '') : ''}`;
  const saisies: RubriqueVitrine[] = [];
  if (lot1State.identiteEtab) saisies.push('identite_etablissement');
  if (lot1State.identiteSite) saisies.push('identite_site');
  if (lot1State.logo) saisies.push('logo');
  if (lot1State.mediasSite) saisies.push('medias_site');
  if (lot1State.localisation) saisies.push('localisation');
  if (motTexte !== undefined) saisies.push('mot');
  if (!brouillonContactVide(contactBrouillon)) saisies.push('contact');
  if (lecture.etat === 'pret' && !memes(choix, lecture.page.horaires)) saisies.push('horaires');
  if (changements.length > 0) saisies.push('equipements');

  return {
    lecture,
    lire,
    choix,
    basculer: (h) => {
      const c = basculerHoraire(choixCourant.current, h);
      choixCourant.current = c;
      setChoix(c);
      garder();
    },
    ficheChangee,
    equipements: {
      changements,
      poser: (c) =>
        poserChangements([
          ...changementsCourants.current.filter((x) => identiteDe(x) !== identiteDe(c)),
          c,
        ]),
      retirer: (c) =>
        poserChangements(
          changementsCourants.current.filter((x) => identiteDe(x) !== identiteDe(c)),
        ),
      vider: () => poserChangements([]),
      ficheChangee: equipementsChanges,
      depart: depart === null ? null : (JSON.parse(depart) as unknown),
      confirmer: () => {
        poserDepart(baseEquipements.current);
        setEquipementsChanges(false);
        garder();
      },
    },
    mot: {
      texte: motTexte,
      poser: (t) => poserMot(t),
      vider: () => poserMot(undefined),
      ficheChangee: motChange,
      depart: motDepart === null ? null : (JSON.parse(motDepart) as unknown),
      confirmer: () => {
        poserMotDepart(baseMot.current);
        setMotChange(false);
        garder();
      },
    },
    contact: {
      brouillon: contactBrouillon,
      poser: (b) => poserContact(b),
      vider: () => poserContact({ inscriptions: [] }),
      ficheChangee: contactChange,
      depart: contactDepart === null ? null : (JSON.parse(contactDepart) as unknown),
      confirmer: () => {
        poserContactDepart(baseContact.current);
        setContactChange(false);
        garder();
      },
    },
    lot1: {
      valeurs: lot1State,
      poser: poserLot1,
      vider: () => poserLot1(() => ({})),
    },
    saisies,
    saisieEnCours: saisies.length > 0,
  };
}

/** Lecture en cours, refus ou panne : la phrase, et « Réessayer » quand elle a un sens. */
export function EtatDeLecture({ etat }: { etat: EtatPageDuSite }) {
  const { lecture } = etat;
  if (lecture.etat === 'lecture')
    return (
      <p className="text-muted-foreground" role="status">
        Lecture de votre page…
      </p>
    );
  if (lecture.etat === 'refus')
    return (
      <Bandeau ton="erreur" icone="alerte">
        {lecture.phrase}
      </Bandeau>
    );
  if (lecture.etat === 'erreur')
    return (
      <div className={cn(v2.bandeAttention, 'flex-col')} role="status">
        <p>
          {lecture.reseau
            ? 'Pas de réseau : votre page n’a pas pu être lue.'
            : 'La lecture de votre page a échoué.'}
        </p>
        <button type="button" className={v2.lien} onClick={() => void etat.lire(true)}>
          Réessayer
        </button>
      </div>
    );
  return null;
}

// ------------------------------------------------------------------------------------------------------------------
// Ce que l'Accueil et la barre de « Mon école » lisent du site : un geste à la fois, toutes rubriques confondues.

export type Suivie =
  | { rubrique: 'horaires'; p: PropositionHoraires }
  | { rubrique: 'equipements'; p: PropositionEquipements }
  | { rubrique: 'mot'; p: PropositionMot }
  | { rubrique: 'contact'; p: PropositionContact }
  | {
      rubrique:
        'identite_etablissement' | 'identite_site' | 'logo' | 'medias_site' | 'localisation';
      p: PropositionGenerique;
    };

const RUBRIQUES_LOT1: readonly (
  'identite_etablissement' | 'identite_site' | 'logo' | 'medias_site' | 'localisation'
)[] = ['identite_etablissement', 'identite_site', 'logo', 'medias_site', 'localisation'];

/** La correction suivie de chaque rubrique qui en a une : d'abord celle qui attend l'école, puis celles chez NTanova. */
export function suiviesDuSite(l: Extract<Lecture, { etat: 'pret' }>): Suivie[] {
  const rang = (p: Pick<PropositionHoraires, 'statut'>) =>
    p.statut === 'precision_demandee' ? 0 : EN_COURS.includes(p.statut) ? 1 : 2;
  const h = propositionSuivie(l.propositions);
  const e = propositionSuivie(l.propositionsEquipements);
  const m = propositionSuivie(l.propositionsMot);
  const c = propositionSuivie(l.propositionsContact);
  const suivies: Suivie[] = [];
  for (const r of RUBRIQUES_LOT1) {
    const g = propositionSuivie(l.propositionsSite.filter((x) => x.rubrique === r));
    if (g) suivies.push({ rubrique: r, p: g });
  }
  if (m) suivies.push({ rubrique: 'mot', p: m });
  if (c) suivies.push({ rubrique: 'contact', p: c });
  if (h) suivies.push({ rubrique: 'horaires', p: h });
  if (e) suivies.push({ rubrique: 'equipements', p: e });
  return suivies.sort((a, b) => rang(a.p) - rang(b.p));
}

/** Le seul geste de l'Accueil (lot E), toutes rubriques : répondre à NTanova d'abord, puis suivre, sinon gérer sa page. */
export function gesteDuSite(l: Lecture): GestePrincipal {
  if (l.etat !== 'pret') return 'gerer';
  const g = [
    ...RUBRIQUES_LOT1.map((r) =>
      gestePrincipal(l.propositionsSite.filter((x) => x.rubrique === r)),
    ),
    gestePrincipal(l.propositionsMot),
    gestePrincipal(l.propositionsContact),
    gestePrincipal(l.propositions),
    gestePrincipal(l.propositionsEquipements),
  ];
  return g.includes('repondre') ? 'repondre' : g.includes('suivre') ? 'suivre' : 'gerer';
}

/** La phrase de l'Accueil pour la correction qui porte le geste (`gesteDuSite`). */
export function phraseDuSuivi(l: Lecture): string {
  if (l.etat !== 'pret') return '';
  const s = suiviesDuSite(l)[0];
  return s ? phraseDeLaCorrection(s, l).phrase : '';
}

/** Les mots d'une rubrique dans une phrase (« une correction des horaires »). */
export const DES_RUBRIQUES: Record<RubriqueVitrine, string> = {
  identite_etablissement: 'de l’identité de l’établissement',
  identite_site: 'du nom du site',
  logo: 'du logo',
  medias_site: 'de la couverture et des photos',
  localisation: 'de l’adresse et de la carte',
  enseignement: 'des niveaux et séries',
  places_effectifs: 'des places et effectifs',
  formations_superieur: 'des formations du supérieur',
  admission: 'de l’admission',
  agrement: 'de l’agrément',
  frais: 'des frais',
  nouvelles: 'des nouvelles',
  mot: 'du mot de la direction',
  contact: 'du contact et des inscriptions',
  horaires: 'des horaires',
  equipements: 'des équipements',
};

/**
 * Où en est une correction suivie. Le mot accepté d'un établissement sans page confirmée ne paraîtra nulle part tant
 * qu'aucune ne l'est : on le dit, plutôt qu'une mise en ligne attendue qui ne viendra pas.
 */
export function phraseDeLaCorrection(s: Suivie, l: Extract<Lecture, { etat: 'pret' }>) {
  const etat = suiviDeLaCorrection(s.p, l.page, s.rubrique);
  if (s.rubrique === 'mot' && motAttendUneConfirmation(s.p.statut, l.mot.sites))
    return {
      ...etat,
      phrase:
        'Mot accepté. Il n’apparaîtra sur aucune page tant qu’aucune n’est confirmée par la direction.',
    };
  return etat;
}

/** Une correction commencée, pas encore envoyée : dans quelle(s) rubrique(s). */
export function phraseDeLaSaisie(saisies: readonly RubriqueVitrine[]): string {
  const des = saisies.map((r) => DES_RUBRIQUES[r]);
  return `Vous avez commencé une correction ${des.join(' et ')} : elle n’est pas encore envoyée.`;
}

// ------------------------------------------------------------------------------------------------------------------
// La rubrique ouverte : dans l'entrée d'historique, pour que le retour du navigateur ramène à la vue d'ensemble.

const CLE_HISTOIRE = 'ntanovaMaPage';

function rubriqueDeLHistoire(): RubriqueVitrine | null {
  const r = (history.state as Record<string, unknown> | null)?.[CLE_HISTOIRE];
  return typeof r === 'string' && (listes.rubrique_vitrine as readonly string[]).includes(r)
    ? (r as RubriqueVitrine)
    : null;
}

const EVENEMENT = 'ntanova-ma-page';

/**
 * Une destination de « Mon école » (barre, Accueil, Suivi) mise dans l'historique : « Ma page » s'y ouvre sur sa vue
 * d'ensemble, ou sur la rubrique `r` (« Reprendre ma correction ») ; seul le retour du navigateur ramène à une rubrique
 * quittée. Toucher « Ma page » depuis une rubrique ramène à la vue d'ensemble.
 */
export function mettreDansLHistoire(adresse: string, r: RubriqueVitrine | null = null) {
  const memeAdresse = new URL(adresse, location.href).href === location.href;
  if (memeAdresse && rubriqueDeLHistoire() === r) return;
  history.pushState({ ...(history.state ?? {}), [CLE_HISTOIRE]: r }, '', adresse);
  dispatchEvent(new Event(EVENEMENT));
}

// ------------------------------------------------------------------------------------------------------------------

/**
 * « Ma page » (lot E, puis lot 3) : la fiche publique du site (l'ouvrir, copier son lien), les rubriques que l'école peut
 * corriger d'ici et leur état, la rubrique ouverte. Une correction déjà chez NTanova se suit dans « Suivi ».
 */
export function MaPage({
  port,
  siteId,
  etat,
  bloque,
  relireAcces,
  originePublique,
  allerSuivi,
  plusieursSites = false,
  nomEcole,
  publiee,
  aide,
}: {
  port: PortEspaceEcole;
  siteId: string;
  etat: EtatPageDuSite;
  /** La page publiée du site, lue une fois par `SiteOuvert` (l'en-tête du cadre en tire les cycles). */
  publiee: ReturnType<typeof usePagePubliee>;
  /** Contact : le chemin pour demander l'accès à tout l'établissement, sous le mot en lecture seule. */
  aide: string;
  /** Lot C1 : l'école a plusieurs sites parmi vos accès (identité, mot de la direction et logo valent pour tous). */
  plusieursSites?: boolean;
  /** Le nom de l'école tel que « Mon école » le montre (sinon celui que rend la page). */
  nomEcole?: string;
  /** Pas de réseau ou accès non vérifiés : rien n'est possible. */
  bloque: boolean;
  relireAcces: (avis?: string) => Promise<void>;
  /** L'origine de production (`site` dans `astro.config.mjs`) : « Voir la fiche publique » y mène, même depuis l'essai. */
  originePublique: string;
  allerSuivi: () => void;
}) {
  const [ouverte, setOuverte] = useState<RubriqueVitrine | null>(rubriqueDeLHistoire);
  const [sectionImages, setSectionImages] = useState<'toutes' | 'logo' | 'couverture' | 'galerie'>(
    'toutes',
  );
  const [recapOuvert, setRecapOuvert] = useState(false);
  const [retraitCible, setRetraitCible] = useState<CibleRetraitUrgent | null>(null);
  const [apercuMobile, setApercuMobile] = useState(false);
  const [envoiLot, setEnvoiLot] = useState<{
    enCours: boolean;
    erreur: string | null;
    succes: string | null;
  }>({
    enCours: false,
    erreur: null,
    succes: null,
  });
  const [envoiUrgent, setEnvoiUrgent] = useState<{ enCours: boolean; erreur: string | null }>({
    enCours: false,
    erreur: null,
  });
  const idsStables = useRef<Partial<Record<RubriqueVitrine, string>>>({});
  const batchIdStable = useRef<string | null>(null);
  // Après un geste dans « Ma page » : le titre de la rubrique ouverte, ou la liste des rubriques au retour ; après
  // « Ma page » touché dans la barre depuis une rubrique, le titre de la destination, comme pour toute destination.
  const focusApres = useRef<'rubrique' | 'destination' | null>(null);

  useEffect(() => {
    const suivre = () => setOuverte(rubriqueDeLHistoire());
    const destination = () => {
      focusApres.current = 'destination';
      suivre();
    };
    addEventListener('popstate', suivre);
    addEventListener(EVENEMENT, destination);
    return () => {
      removeEventListener('popstate', suivre);
      removeEventListener(EVENEMENT, destination);
    };
  }, []);
  useEffect(() => {
    const cible = focusApres.current;
    if (!cible) return;
    focusApres.current = null;
    if (cible === 'destination') document.querySelector<HTMLElement>('main h1')?.focus();
    else
      document
        .getElementById(
          ouverte === 'horaires'
            ? 'rubrique-horaires'
            : ouverte === 'equipements'
              ? 'equipements-fiche'
              : ouverte === 'mot'
                ? 'rubrique-mot'
                : ouverte === 'contact'
                  ? 'rubrique-contact'
                  : 'ma-page-rubriques',
        )
        ?.focus();
  }, [ouverte, etat.lecture.etat]);

  const ouvrir = (r: RubriqueVitrine | null) => {
    setRecapOuvert(false);
    setRetraitCible(null);
    history.pushState({ ...(history.state ?? {}), [CLE_HISTOIRE]: r }, '');
    focusApres.current = 'rubrique';
    setOuverte(r);
    remonterEcranEcole();
  };

  // Ce que lisent les familles : la fiche servie, lue sur ce site web (reprise du 05/12).
  const pret = etat.lecture.etat === 'pret' ? etat.lecture.page : null;
  const servie = usePageServie(port, pret?.publie ? pret.numeroPublic : null);

  const { lecture } = etat;
  if (lecture.etat !== 'pret') return <EtatDeLecture etat={etat} />;
  const {
    page,
    propositions,
    equipements,
    propositionsEquipements,
    mot,
    propositionsMot,
    contact,
    propositionsContact,
    editeur,
    propositionsSite,
  } = lecture;

  const idPourRubrique = (r: RubriqueVitrine) => {
    idsStables.current[r] ??= crypto.randomUUID();
    return idsStables.current[r]!;
  };
  const changementsPrets = editeur
    ? construireChangementsLot1(editeur, etat.lot1.valeurs, (r) => r)
    : [];

  const soumettreLot = async () => {
    if (!editeur || changementsPrets.length === 0 || bloque) return;
    const moi = port.compte();
    if (!moi) return;
    setEnvoiLot({ enCours: true, erreur: null, succes: null });
    try {
      if (changementsPrets.length === 1) {
        const c = changementsPrets[0]!;
        if (!port.proposerRubrique) throw new Error('Envoi indisponible.');
        await port.proposerRubrique({
          id: idPourRubrique(c.rubrique),
          siteId,
          rubrique: c.rubrique,
          base: c.base,
          propose: c.propose,
        });
      } else {
        if (!port.proposerLot) throw new Error('Envoi groupé indisponible.');
        batchIdStable.current ??= crypto.randomUUID();
        await port.proposerLot({
          batchId: batchIdStable.current,
          siteId,
          items: changementsPrets.map((c) => ({
            id: idPourRubrique(c.rubrique),
            rubrique: c.rubrique,
            base: c.base,
            propose: c.propose,
          })),
        });
      }
      if (port.compte() !== moi) return;
      idsStables.current = {};
      batchIdStable.current = null;
      etat.lot1.vider();
      setRecapOuvert(false);
      setOuverte(null);
      setEnvoiLot({
        enCours: false,
        erreur: null,
        succes:
          changementsPrets.length > 1
            ? `${changementsPrets.length} changements envoyés à NTanova pour relecture.`
            : 'Votre changement a été envoyé à NTanova pour relecture.',
      });
      await etat.lire(false);
      remonterEcranEcole();
    } catch (e) {
      if (port.compte() !== moi) return;
      const msg =
        e instanceof ErreurProposition
          ? phraseRefusProposition[e.refus]
          : e instanceof Error
            ? e.message
            : 'L’envoi n’a pas abouti. Vérifiez votre réseau et réessayez.';
      setEnvoiLot({ enCours: false, erreur: msg, succes: null });
    }
  };

  const soumettreRetraitUrgent = async (motif: string) => {
    if (!editeur || !retraitCible || !port.proposerRetraitUrgent || bloque) return;
    const moi = port.compte();
    if (!moi) return;
    setEnvoiUrgent({ enCours: true, erreur: null });
    try {
      if (retraitCible.type === 'media') {
        await port.proposerRetraitUrgent({
          id: crypto.randomUUID(),
          siteId,
          rubrique: 'medias_site',
          base: editeur.bases.medias_site,
          propose: { urgent_remove_media_id: retraitCible.mediaId },
          motif,
        });
      } else {
        await port.proposerRetraitUrgent({
          id: crypto.randomUUID(),
          siteId,
          rubrique: 'contact',
          base: contact.base,
          propose: { phone_change: { phone: null, consent: false }, deadline_changes: [] },
          motif,
        });
      }
      if (port.compte() !== moi) return;
      setRetraitCible(null);
      setOuverte(null);
      setEnvoiUrgent({ enCours: false, erreur: null });
      setEnvoiLot({
        enCours: false,
        erreur: null,
        succes: 'Votre demande de retrait urgent a été envoyée en priorité à NTanova.',
      });
      await etat.lire(false);
      remonterEcranEcole();
    } catch (e) {
      if (port.compte() !== moi) return;
      const msg =
        e instanceof ErreurProposition
          ? phraseRefusProposition[e.refus]
          : e instanceof Error
            ? e.message
            : 'Impossible d’envoyer ce retrait urgent.';
      setEnvoiUrgent({ enCours: false, erreur: msg });
    }
  };

  if (retraitCible) {
    return (
      <div className="flex w-full max-w-[44rem] flex-col gap-4 self-center">
        <RetraitUrgent
          cible={retraitCible}
          enCours={envoiUrgent.enCours}
          erreur={envoiUrgent.erreur}
          surEnvoyer={(motif) => void soumettreRetraitUrgent(motif)}
          surAnnuler={() => setRetraitCible(null)}
        />
      </div>
    );
  }

  if (recapOuvert && editeur) {
    return (
      <div className="flex w-full max-w-[48rem] flex-col gap-4 self-center">
        <RecapitulatifEnvoi
          siteNom={`${etat.lot1.valeurs.identiteEtab?.nom ?? editeur.identiteEtablissement.nom}${editeur.identiteSite.etiquette ? ` — ${editeur.identiteSite.etiquette}` : ''}`}
          changements={changementsPrets}
          enCours={envoiLot.enCours}
          erreur={envoiLot.erreur}
          surModifier={(r) => {
            setRecapOuvert(false);
            if (r === 'logo') setSectionImages('logo');
            else if (r === 'medias_site') setSectionImages('couverture');
            ouvrir(r);
          }}
          surExclure={(r) => {
            etat.lot1.poser((p) => {
              const next = { ...p };
              if (r === 'identite_etablissement') delete next.identiteEtab;
              else if (r === 'identite_site') delete next.identiteSite;
              else if (r === 'logo') delete next.logo;
              else if (r === 'medias_site') delete next.mediasSite;
              else if (r === 'localisation') delete next.localisation;
              else if (r === 'enseignement') delete next.enseignement;
              else if (r === 'places_effectifs') delete next.placesEffectifs;
              else if (r === 'formations_superieur') delete next.formationsSuperieur;
              else if (r === 'admission') delete next.admission;
              else if (r === 'agrement') delete next.agrement;
              else if (r === 'frais') delete next.frais;
              else if (r === 'nouvelles') delete next.nouvelles;
              return next;
            });
            delete idsStables.current[r];
            batchIdStable.current = null;
          }}
          surEnvoyer={() => void soumettreLot()}
          surRetour={() => setRecapOuvert(false)}
        />
      </div>
    );
  }

  if (ouverte)
    return (
      <div
        className={cn(
          'flex w-full flex-col gap-4 self-center',
          ouverte === 'contact' ||
            ouverte === 'identite_etablissement' ||
            ouverte === 'identite_site' ||
            ouverte === 'logo' ||
            ouverte === 'medias_site' ||
            ouverte === 'localisation' ||
            ouverte === 'enseignement' ||
            ouverte === 'places_effectifs' ||
            ouverte === 'formations_superieur' ||
            ouverte === 'admission' ||
            ouverte === 'agrement' ||
            ouverte === 'frais' ||
            ouverte === 'nouvelles'
            ? 'max-w-[58rem]'
            : 'max-w-[44rem]',
        )}
      >
        {(ouverte === 'horaires' ||
          ouverte === 'mot' ||
          ouverte === 'contact' ||
          ouverte === 'equipements') && (
          <button type="button" className={cn(v2.lien, 'w-fit')} onClick={() => ouvrir(null)}>
            <span aria-hidden="true">←</span> Toutes les rubriques
          </button>
        )}
        {ouverte === 'identite_etablissement' || ouverte === 'identite_site' ? (
          editeur && (
            <RubriqueIdentite
              etat={editeur}
              brouillonEtab={etat.lot1.valeurs.identiteEtab ?? null}
              brouillonSite={etat.lot1.valeurs.identiteSite ?? null}
              bloqueeEtab={
                propositionOuverteSur(propositionsSite, 'identite_etablissement')
                  ? 'Une proposition sur l’identité de l’établissement est déjà en attente chez NTanova.'
                  : null
              }
              bloqueeSite={
                propositionOuverteSur(propositionsSite, 'identite_site')
                  ? 'Une proposition sur le nom de ce site est déjà en attente chez NTanova.'
                  : null
              }
              surEnregistrerEtab={(v) => {
                delete idsStables.current.identite_etablissement;
                batchIdStable.current = null;
                etat.lot1.poser((p) => ({ ...p, identiteEtab: v }));
              }}
              surEnregistrerSite={(etiquette) => {
                delete idsStables.current.identite_site;
                batchIdStable.current = null;
                etat.lot1.poser((p) => ({ ...p, identiteSite: { etiquette } }));
              }}
              surEffacerEtab={() =>
                etat.lot1.poser((p) => {
                  const n = { ...p };
                  delete n.identiteEtab;
                  return n;
                })
              }
              surEffacerSite={() =>
                etat.lot1.poser((p) => {
                  const n = { ...p };
                  delete n.identiteSite;
                  return n;
                })
              }
              surEnvoyerMaintenant={() => {
                setOuverte(null);
                setRecapOuvert(true);
                remonterEcranEcole();
              }}
              surRetour={() => ouvrir(null)}
            />
          )
        ) : ouverte === 'logo' || ouverte === 'medias_site' ? (
          editeur && (
            <RubriqueImages
              port={port}
              etat={editeur}
              sectionInitiale={sectionImages}
              brouillonLogo={etat.lot1.valeurs.logo ?? null}
              brouillonMedias={etat.lot1.valeurs.mediasSite ?? null}
              bloqueeLogo={
                propositionOuverteSur(propositionsSite, 'logo')
                  ? 'Une proposition sur le logo commun est déjà en attente chez NTanova.'
                  : null
              }
              bloqueeMedias={
                propositionOuverteSur(propositionsSite, 'medias_site')
                  ? 'Une proposition sur les photos de ce site est déjà en attente chez NTanova. Un retrait urgent reste possible.'
                  : null
              }
              surEnregistrerLogo={(v) => {
                delete idsStables.current.logo;
                batchIdStable.current = null;
                etat.lot1.poser((p) => ({ ...p, logo: v }));
              }}
              surEnregistrerMedias={(v) => {
                delete idsStables.current.medias_site;
                batchIdStable.current = null;
                etat.lot1.poser((p) => ({ ...p, mediasSite: v }));
              }}
              surEffacerLogo={() =>
                etat.lot1.poser((p) => {
                  const n = { ...p };
                  delete n.logo;
                  return n;
                })
              }
              surEffacerMedias={() =>
                etat.lot1.poser((p) => {
                  const n = { ...p };
                  delete n.mediasSite;
                  return n;
                })
              }
              surRetraitUrgentMedia={(mediaId, description) => {
                setOuverte(null);
                setRetraitCible({ type: 'media', mediaId, description });
                remonterEcranEcole();
              }}
              surEnvoyerMaintenant={() => {
                setOuverte(null);
                setRecapOuvert(true);
                remonterEcranEcole();
              }}
              surRetour={() => ouvrir(null)}
            />
          )
        ) : ouverte === 'localisation' ? (
          editeur && (
            <RubriqueLocalisation
              port={port}
              etat={editeur}
              brouillon={etat.lot1.valeurs.localisation ?? null}
              bloquee={
                propositionOuverteSur(propositionsSite, 'localisation')
                  ? 'Une proposition sur l’adresse et la carte de ce site est déjà en attente chez NTanova.'
                  : null
              }
              surEnregistrer={(v) => {
                delete idsStables.current.localisation;
                batchIdStable.current = null;
                etat.lot1.poser((p) => ({ ...p, localisation: v }));
              }}
              surEffacer={() =>
                etat.lot1.poser((p) => {
                  const n = { ...p };
                  delete n.localisation;
                  return n;
                })
              }
              surEnvoyerMaintenant={() => {
                setOuverte(null);
                setRecapOuvert(true);
                remonterEcranEcole();
              }}
              surRetour={() => ouvrir(null)}
            />
          )
        ) : ouverte === 'enseignement' ? (
          editeur?.enseignement && (
            <RubriqueEnseignement
              actuel={editeur.enseignement}
              brouillon={etat.lot1.valeurs.enseignement ?? null}
              enAttente={Boolean(propositionOuverteSur(propositionsSite, 'enseignement'))}
              onEnregistrerBrouillon={(v) => {
                delete idsStables.current.enseignement;
                batchIdStable.current = null;
                etat.lot1.poser((p) => ({ ...p, enseignement: v }));
              }}
              onEffacerBrouillon={() =>
                etat.lot1.poser((p) => {
                  const n = { ...p };
                  delete n.enseignement;
                  return n;
                })
              }
              onRetour={() => ouvrir(null)}
            />
          )
        ) : ouverte === 'places_effectifs' ? (
          editeur?.placesEffectifs && (
            <RubriquePlacesEffectifs
              actuel={editeur.placesEffectifs}
              brouillon={etat.lot1.valeurs.placesEffectifs ?? null}
              cyclesActifs={
                etat.lot1.valeurs.enseignement?.cycles ?? editeur.enseignement?.cycles ?? []
              }
              enAttente={Boolean(propositionOuverteSur(propositionsSite, 'places_effectifs'))}
              onEnregistrerBrouillon={(v) => {
                delete idsStables.current.places_effectifs;
                batchIdStable.current = null;
                etat.lot1.poser((p) => ({ ...p, placesEffectifs: v }));
              }}
              onEffacerBrouillon={() =>
                etat.lot1.poser((p) => {
                  const n = { ...p };
                  delete n.placesEffectifs;
                  return n;
                })
              }
              onRetour={() => ouvrir(null)}
            />
          )
        ) : ouverte === 'formations_superieur' ? (
          editeur?.formationsSuperieur && (
            <RubriqueFormationsSuperieur
              actuel={editeur.formationsSuperieur}
              brouillon={etat.lot1.valeurs.formationsSuperieur ?? null}
              domaines={editeur.domaines ?? []}
              cycleSuperieurActif={(
                etat.lot1.valeurs.enseignement?.cycles ??
                editeur.enseignement?.cycles ??
                []
              ).includes('superieur')}
              peutAutoriserFrais={editeur.peutAutoriserFrais}
              enAttente={Boolean(propositionOuverteSur(propositionsSite, 'formations_superieur'))}
              onEnregistrerBrouillon={(v) => {
                delete idsStables.current.formations_superieur;
                batchIdStable.current = null;
                etat.lot1.poser((p) => ({ ...p, formationsSuperieur: v }));
              }}
              onEffacerBrouillon={() =>
                etat.lot1.poser((p) => {
                  const n = { ...p };
                  delete n.formationsSuperieur;
                  return n;
                })
              }
              onRetour={() => ouvrir(null)}
            />
          )
        ) : ouverte === 'admission' ? (
          editeur?.admission && (
            <RubriqueAdmission
              actuel={editeur.admission}
              brouillon={etat.lot1.valeurs.admission ?? null}
              enAttente={Boolean(propositionOuverteSur(propositionsSite, 'admission'))}
              onEnregistrerBrouillon={(v) => {
                delete idsStables.current.admission;
                batchIdStable.current = null;
                etat.lot1.poser((p) => ({ ...p, admission: v }));
              }}
              onEffacerBrouillon={() =>
                etat.lot1.poser((p) => {
                  const n = { ...p };
                  delete n.admission;
                  return n;
                })
              }
              onRetour={() => ouvrir(null)}
            />
          )
        ) : ouverte === 'agrement' ? (
          editeur?.agrement && (
            <RubriqueAgrement
              port={port}
              siteId={siteId}
              actuel={editeur.agrement}
              brouillon={etat.lot1.valeurs.agrement ?? null}
              formationsSuperieur={
                etat.lot1.valeurs.formationsSuperieur?.formations ??
                editeur.formationsSuperieur?.formations ??
                []
              }
              enAttente={Boolean(propositionOuverteSur(propositionsSite, 'agrement'))}
              onEnregistrerBrouillon={(v) => {
                delete idsStables.current.agrement;
                batchIdStable.current = null;
                etat.lot1.poser((p) => ({ ...p, agrement: v }));
              }}
              onEffacerBrouillon={() =>
                etat.lot1.poser((p) => {
                  const n = { ...p };
                  delete n.agrement;
                  return n;
                })
              }
              onRetour={() => ouvrir(null)}
            />
          )
        ) : ouverte === 'frais' ? (
          editeur?.frais && (
            <RubriqueFrais
              actuel={editeur.frais}
              brouillon={etat.lot1.valeurs.frais ?? null}
              cyclesActifs={
                etat.lot1.valeurs.enseignement?.cycles ?? editeur.enseignement?.cycles ?? []
              }
              formationsSuperieur={
                etat.lot1.valeurs.formationsSuperieur?.formations ??
                editeur.formationsSuperieur?.formations ??
                []
              }
              peutAutoriserFrais={editeur.peutAutoriserFrais}
              aide={aide}
              enAttente={Boolean(propositionOuverteSur(propositionsSite, 'frais'))}
              onEnregistrerBrouillon={(v) => {
                delete idsStables.current.frais;
                batchIdStable.current = null;
                etat.lot1.poser((p) => ({ ...p, frais: v }));
              }}
              onEffacerBrouillon={() =>
                etat.lot1.poser((p) => {
                  const n = { ...p };
                  delete n.frais;
                  return n;
                })
              }
              onRetour={() => ouvrir(null)}
            />
          )
        ) : ouverte === 'nouvelles' ? (
          editeur?.nouvelles && (
            <RubriqueNouvelles
              port={port}
              siteId={siteId}
              actuel={editeur.nouvelles}
              brouillon={etat.lot1.valeurs.nouvelles ?? null}
              enAttente={Boolean(propositionOuverteSur(propositionsSite, 'nouvelles'))}
              onEnregistrerBrouillon={(v) => {
                delete idsStables.current.nouvelles;
                batchIdStable.current = null;
                etat.lot1.poser((p) => ({ ...p, nouvelles: v }));
              }}
              onEffacerBrouillon={() =>
                etat.lot1.poser((p) => {
                  const n = { ...p };
                  delete n.nouvelles;
                  return n;
                })
              }
              onRetour={() => ouvrir(null)}
            />
          )
        ) : ouverte === 'horaires' ? (
          <RubriqueHoraires
            port={port}
            siteId={siteId}
            etat={etat}
            bloque={bloque}
            relireAcces={relireAcces}
            originePublique={originePublique}
            allerSuivi={allerSuivi}
          />
        ) : ouverte === 'mot' ? (
          <RubriqueMot
            port={port}
            siteId={siteId}
            page={mot}
            propositions={propositionsMot}
            saisie={etat.mot}
            bloque={bloque}
            relireAcces={relireAcces}
            relire={etat.lire}
            allerSuivi={allerSuivi}
            aide={aide}
          />
        ) : ouverte === 'contact' ? (
          <RubriqueContact
            port={port}
            siteId={siteId}
            page={contact}
            propositions={propositionsContact}
            saisie={etat.contact}
            servie={servie}
            bloque={bloque}
            relireAcces={relireAcces}
            relire={etat.lire}
            allerSuivi={allerSuivi}
          />
        ) : (
          <RubriqueEquipements
            port={port}
            siteId={siteId}
            page={equipements}
            propositions={propositionsEquipements}
            saisie={etat.equipements}
            bloque={bloque}
            relireAcces={relireAcces}
            relire={etat.lire}
            allerSuivi={allerSuivi}
            lienFiche={lienFichePublique(equipements, originePublique)}
          />
        )}
      </div>
    );

  // Les rubriques à circuit : la version publiée, la correction suivie et la saisie de l'onglet (reprise du 05/12).
  const {
    horaires: blocH,
    equipements: blocE,
    mot: blocM,
    contact: blocC,
  } = blocsDesCircuits({
    publiee: publiee.lecture.etat === 'pret' ? publiee.lecture.ecole : undefined,
    propositions,
    propositionsEquipements,
    propositionsMot,
    propositionsContact,
    numeroEnseigne: contact.numeroEnseigne,
    confirme: contact.confirme,
    saisies: etat.saisies,
    servie,
  });
  const suivie = suiviesDuSite(lecture)[0] ?? null;
  const repondre = suivie?.p.statut === 'precision_demandee';
  const motAttendConfirmation = motAttendUneConfirmation(
    propositionSuivie(propositionsMot)?.statut,
    mot.sites,
  );

  const propIdEtab = dernierePropositionDe(propositionsSite, 'identite_etablissement');
  const propIdSite = dernierePropositionDe(propositionsSite, 'identite_site');
  const propLogo = dernierePropositionDe(propositionsSite, 'logo');
  const propMedias = dernierePropositionDe(propositionsSite, 'medias_site');
  const propLoc = dernierePropositionDe(propositionsSite, 'localisation');
  const propEns = dernierePropositionDe(propositionsSite, 'enseignement');
  const propPlaces = dernierePropositionDe(propositionsSite, 'places_effectifs');
  const propSup = dernierePropositionDe(propositionsSite, 'formations_superieur');
  const propAdm = dernierePropositionDe(propositionsSite, 'admission');
  const propAgr = dernierePropositionDe(propositionsSite, 'agrement');
  const propFrais = dernierePropositionDe(propositionsSite, 'frais');
  const propNouvelles = dernierePropositionDe(propositionsSite, 'nouvelles');
  const estSuperieurSite = (
    etat.lot1.valeurs.enseignement?.cycles ??
    editeur?.enseignement?.cycles ??
    []
  ).includes('superieur');

  const pastilleEditeur = (
    brouillon: boolean,
    prop: PropositionGenerique | null,
    publie: boolean,
  ) => {
    if (brouillon) return <span className={v2.pastilleAttention}>En brouillon (non envoyé)</span>;
    if (prop && EN_COURS.includes(prop.statut)) {
      return (
        <span
          className={
            prop.statut === 'precision_demandee' ? v2.pastilleAttention : v2.pastilleNeutre
          }
        >
          {libelleStatutProposition[prop.statut]}
        </span>
      );
    }
    if (prop?.statut === 'en_ligne') return <span className={v2.pastilleSucces}>En ligne</span>;
    return <span className={v2.pastilleNeutre}>{publie ? 'Publié' : 'À compléter'}</span>;
  };

  return (
    <div className="flex flex-col gap-4">
      {envoiLot.succes && <Bandeau ton="envoye">{envoiLot.succes}</Bandeau>}

      {changementsPrets.length > 0 && (
        <div
          className="flex flex-wrap items-center justify-between gap-3 rounded-xl border-2 border-primary bg-card p-3 shadow-sm"
          role="region"
          aria-label="Changements prêts à envoyer"
          data-barre-changements
        >
          <p className="m-0 text-sm font-semibold">
            {changementsPrets.length} changement{changementsPrets.length > 1 ? 's' : ''} en
            brouillon (non envoyé{changementsPrets.length > 1 ? 's' : ''})
          </p>
          <button
            type="button"
            className={cn(v2.bouton, 'min-h-11')}
            onClick={() => {
              setRecapOuvert(true);
              remonterEcranEcole();
            }}
            data-action="ouvrir-recapitulatif"
          >
            <IconeEnvoi className="size-4" aria-hidden />
            Vérifier et envoyer ({changementsPrets.length})
          </button>
        </div>
      )}

      <div className="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_320px] lg:items-start">
        <div className="flex min-w-0 flex-col gap-4">
          <EnTeteDeLaPage
            lecture={publiee.lecture}
            nom={etat.lot1.valeurs.identiteEtab?.nom ?? nomEcole ?? page.etablissement}
            site={
              etat.lot1.valeurs.identiteSite !== undefined
                ? (etat.lot1.valeurs.identiteSite.etiquette ?? '')
                : page.site
            }
            apercuCouverture={
              etat.lot1.valeurs.mediasSite?.couverture
                ? etat.lot1.valeurs.mediasSite.couverture.action === 'remplacer'
                  ? etat.lot1.valeurs.mediasSite.couverture.apercuUrl
                  : null
                : undefined
            }
            apercuLogo={
              etat.lot1.valeurs.logo
                ? etat.lot1.valeurs.logo.action === 'remplacer'
                  ? etat.lot1.valeurs.logo.apercuUrl
                  : null
                : undefined
            }
            surCouverture={
              editeur
                ? () => {
                    setSectionImages('couverture');
                    ouvrir('medias_site');
                  }
                : undefined
            }
            surLogo={
              editeur
                ? () => {
                    setSectionImages('logo');
                    ouvrir('logo');
                  }
                : undefined
            }
            surNom={editeur ? () => ouvrir('identite_etablissement') : undefined}
            commandes={
              <div className="flex flex-col gap-2">
                <CommandesDeLaPage
                  page={page}
                  originePublique={originePublique}
                  allerSuivi={allerSuivi}
                  suivi={
                    repondre
                      ? 'repondre'
                      : suivie && correctionOuverte(suivie.p)
                        ? 'suivre'
                        : 'rien'
                  }
                />
                {editeur && (
                  <div className="flex flex-wrap gap-2 lg:hidden">
                    <button
                      type="button"
                      className={cn(v2.boutonSecondaire, 'min-h-11 text-sm')}
                      onClick={() => setApercuMobile((v) => !v)}
                      data-action="basculer-apercu-mobile"
                    >
                      <IconeOeil className="size-4" aria-hidden />
                      {apercuMobile ? 'Masquer l’aperçu famille' : 'Voir comme une famille'}
                    </button>
                  </div>
                )}
              </div>
            }
          />

          {editeur && apercuMobile && (
            <div className="lg:hidden">
              <ApercuFamille
                etat={editeur}
                ecolePubliee={publiee.lecture.etat === 'pret' ? publiee.lecture.ecole : null}
                brouillonEtab={etat.lot1.valeurs.identiteEtab ?? null}
                brouillonSite={etat.lot1.valeurs.identiteSite ?? null}
                brouillonLogo={etat.lot1.valeurs.logo ?? null}
                brouillonMedias={etat.lot1.valeurs.mediasSite ?? null}
                brouillonLocalisation={etat.lot1.valeurs.localisation ?? null}
              />
            </div>
          )}

          <BlocsDeLaPage
            lecture={publiee.lecture}
            relire={() => void publiee.lire()}
            numeroPublic={page.publie ? page.numeroPublic : null}
            plusieursSites={plusieursSites}
            branches={{
              identite: editeur ? (
                <Bloc
                  key="identite"
                  id="identite"
                  titre="Nom et identité"
                  commun={
                    editeur.sites.length > 1
                      ? `Identité commune aux ${editeur.sites.length} sites · Nom du site propre à cette page.`
                      : null
                  }
                  pastille={pastilleEditeur(
                    Boolean(etat.lot1.valeurs.identiteEtab || etat.lot1.valeurs.identiteSite),
                    propIdEtab ?? propIdSite,
                    true,
                  )}
                  commande={
                    <button
                      type="button"
                      className={cn(v2.boutonSecondaire, 'shrink-0 gap-1.5 px-3')}
                      onClick={() => ouvrir('identite_etablissement')}
                      data-action="ouvrir-identite"
                    >
                      <IconeCorriger className="size-4" aria-hidden />
                      Modifier
                      <span className="sr-only"> : nom et identité</span>
                    </button>
                  }
                >
                  <dl className="m-0 flex flex-col divide-y divide-border text-sm">
                    <div className="flex flex-wrap justify-between gap-x-4 py-1.5">
                      <dt className="text-muted-foreground">Nom</dt>
                      <dd className="m-0 font-bold break-words">
                        {etat.lot1.valeurs.identiteEtab?.nom ?? editeur.identiteEtablissement.nom}
                      </dd>
                    </div>
                    {(etat.lot1.valeurs.identiteSite?.etiquette ??
                      editeur.identiteSite.etiquette) && (
                      <div className="flex flex-wrap justify-between gap-x-4 py-1.5">
                        <dt className="text-muted-foreground">Nom du site</dt>
                        <dd className="m-0 font-bold break-words">
                          {etat.lot1.valeurs.identiteSite !== undefined
                            ? etat.lot1.valeurs.identiteSite.etiquette
                            : editeur.identiteSite.etiquette}
                        </dd>
                      </div>
                    )}
                    {(etat.lot1.valeurs.identiteEtab?.siteWeb ??
                      editeur.identiteEtablissement.siteWeb) && (
                      <div className="flex flex-wrap justify-between gap-x-4 py-1.5">
                        <dt className="text-muted-foreground">Site web</dt>
                        <dd className="m-0 font-bold break-words">
                          {etat.lot1.valeurs.identiteEtab?.siteWeb ??
                            editeur.identiteEtablissement.siteWeb}
                        </dd>
                      </div>
                    )}
                  </dl>
                </Bloc>
              ) : undefined,
              mot: (
                <BlocACircuit
                  key="mot"
                  id="mot"
                  titre={libelleRubrique.mot}
                  bloc={
                    motAttendConfirmation
                      ? {
                          ...blocM,
                          pastille: 'Accepté, attend une page confirmée',
                          commande: etat.saisies.includes('mot') ? 'reprendre' : 'modifier',
                          correction: blocM.correction && {
                            ...blocM.correction,
                            legende: 'Accepté par NTanova, attend une page confirmée',
                          },
                        }
                      : blocM
                  }
                  quoi="le mot de la direction"
                  commun={
                    mot.peutProposer ? communDuMot(mot.sites) : 'Commun à tout l’établissement.'
                  }
                  lecture={!mot.peutProposer}
                  ouvrir={() => ouvrir('mot')}
                />
              ),
              contact: (
                <BlocACircuit
                  key="contact"
                  id="contact"
                  titre={libelleRubrique.contact}
                  bloc={blocC}
                  quoi="le contact et les inscriptions"
                  ouvrir={() => ouvrir('contact')}
                />
              ),
              frais: editeur?.frais ? (
                <Bloc
                  key="frais"
                  id="frais"
                  titre="Frais de scolarité"
                  pastille={pastilleEditeur(
                    Boolean(etat.lot1.valeurs.frais),
                    propFrais,
                    editeur.frais.lignes.length > 0,
                  )}
                  commande={
                    <button
                      type="button"
                      className={cn(v2.boutonSecondaire, 'shrink-0 gap-1.5 px-3')}
                      onClick={() => ouvrir('frais')}
                      data-action="ouvrir-frais"
                    >
                      <IconeCorriger className="size-4" aria-hidden />
                      {editeur.peutAutoriserFrais ? 'Modifier' : 'Consulter'}
                      <span className="sr-only"> : frais de scolarité</span>
                    </button>
                  }
                >
                  <p className="m-0 text-sm">
                    {resumeFrais(etat.lot1.valeurs.frais ?? editeur.frais)}
                  </p>
                  {!editeur.peutAutoriserFrais && (
                    <p className="m-0 text-xs text-muted-foreground">
                      Délégation P10 requise pour publier ou modifier les frais.
                    </p>
                  )}
                </Bloc>
              ) : undefined,
              horaires: (
                <BlocACircuit
                  key="horaires"
                  id="horaires"
                  titre={libelleRubrique.horaires}
                  bloc={blocH}
                  quoi="les horaires"
                  ouvrir={() => ouvrir('horaires')}
                />
              ),
              niveaux: editeur?.enseignement ? (
                <div key="niveaux-et-places" className="flex flex-col gap-4">
                  <Bloc
                    id="niveaux"
                    titre="Niveaux, langues et séries"
                    pastille={pastilleEditeur(
                      Boolean(etat.lot1.valeurs.enseignement),
                      propEns,
                      editeur.enseignement.cycles.length > 0,
                    )}
                    commande={
                      <button
                        type="button"
                        className={cn(v2.boutonSecondaire, 'shrink-0 gap-1.5 px-3')}
                        onClick={() => ouvrir('enseignement')}
                        data-action="ouvrir-enseignement"
                      >
                        <IconeCorriger className="size-4" aria-hidden />
                        Modifier
                        <span className="sr-only"> : niveaux, langues et séries</span>
                      </button>
                    }
                  >
                    <p className="m-0 text-sm">
                      {resumeEnseignement(etat.lot1.valeurs.enseignement ?? editeur.enseignement)}
                    </p>
                  </Bloc>
                  {editeur.placesEffectifs && (
                    <Bloc
                      id="places-effectifs"
                      titre="Places disponibles et effectifs"
                      pastille={pastilleEditeur(
                        Boolean(etat.lot1.valeurs.placesEffectifs),
                        propPlaces,
                        editeur.placesEffectifs.afficherPlacesPublic ||
                          editeur.placesEffectifs.afficherEffectifsPublic,
                      )}
                      commande={
                        <button
                          type="button"
                          className={cn(v2.boutonSecondaire, 'shrink-0 gap-1.5 px-3')}
                          onClick={() => ouvrir('places_effectifs')}
                          data-action="ouvrir-places-effectifs"
                        >
                          <IconeCorriger className="size-4" aria-hidden />
                          Modifier
                          <span className="sr-only"> : places disponibles et effectifs</span>
                        </button>
                      }
                    >
                      <p className="m-0 text-sm">
                        {resumePlacesEffectifs(
                          etat.lot1.valeurs.placesEffectifs ?? editeur.placesEffectifs,
                        )}
                      </p>
                    </Bloc>
                  )}
                  {editeur.formationsSuperieur &&
                    (estSuperieurSite || editeur.formationsSuperieur.formations.length > 0) && (
                      <Bloc
                        id="formations-superieur"
                        titre="Formations du supérieur"
                        pastille={pastilleEditeur(
                          Boolean(etat.lot1.valeurs.formationsSuperieur),
                          propSup,
                          editeur.formationsSuperieur.formations.length > 0,
                        )}
                        commande={
                          <button
                            type="button"
                            className={cn(v2.boutonSecondaire, 'shrink-0 gap-1.5 px-3')}
                            onClick={() => ouvrir('formations_superieur')}
                            data-action="ouvrir-formations-superieur"
                          >
                            <IconeCorriger className="size-4" aria-hidden />
                            Modifier
                            <span className="sr-only"> : formations du supérieur</span>
                          </button>
                        }
                      >
                        <p className="m-0 text-sm">
                          {resumeFormationsSuperieur(
                            etat.lot1.valeurs.formationsSuperieur ?? editeur.formationsSuperieur,
                          )}
                        </p>
                      </Bloc>
                    )}
                  {editeur.agrement && (
                    <Bloc
                      id="agrement"
                      titre="Agrément et références officielles"
                      pastille={pastilleEditeur(
                        Boolean(etat.lot1.valeurs.agrement),
                        propAgr,
                        editeur.agrement.agrements.length > 0,
                      )}
                      commande={
                        <button
                          type="button"
                          className={cn(v2.boutonSecondaire, 'shrink-0 gap-1.5 px-3')}
                          onClick={() => ouvrir('agrement')}
                          data-action="ouvrir-agrement"
                        >
                          <IconeCorriger className="size-4" aria-hidden />
                          Modifier
                          <span className="sr-only"> : agrément et références officielles</span>
                        </button>
                      }
                    >
                      <p className="m-0 text-sm">
                        {resumeAgrement(etat.lot1.valeurs.agrement ?? editeur.agrement)}
                      </p>
                    </Bloc>
                  )}
                </div>
              ) : undefined,
              admission:
                estSuperieurSite && editeur?.admission
                  ? (() => {
                      const blocPubAdm =
                        publiee.lecture.etat === 'pret'
                          ? blocsDeLApercu(publiee.lecture.ecole, {
                              aujourdhui: jourDuCongo(),
                              plusieursSites: plusieursSites || !!publiee.lecture.ecole?.etiquette,
                            }).find((b) => b.rubrique === 'admission')
                          : undefined;
                      const lignesPub = !etat.lot1.valeurs.admission
                        ? (blocPubAdm?.lignes ?? [])
                        : [];
                      return (
                        <Bloc
                          key="admission"
                          id="admission"
                          titre="Admission"
                          pastille={pastilleEditeur(
                            Boolean(etat.lot1.valeurs.admission),
                            propAdm,
                            editeur.admission.campagnes.length > 0 || lignesPub.length > 0,
                          )}
                          commande={
                            <button
                              type="button"
                              className={cn(v2.boutonSecondaire, 'shrink-0 gap-1.5 px-3')}
                              onClick={() => ouvrir('admission')}
                              data-action="ouvrir-admission"
                            >
                              <IconeCorriger className="size-4" aria-hidden />
                              Modifier
                              <span className="sr-only"> : admission</span>
                            </button>
                          }
                        >
                          {lignesPub.length > 0 ? (
                            <dl className="m-0 flex flex-col divide-y divide-border">
                              {lignesPub.map((l, i) => (
                                <div
                                  key={i}
                                  className="flex flex-wrap justify-between gap-x-4 gap-y-0.5 py-2"
                                >
                                  <dt className="text-muted-foreground">{l.libelle}</dt>
                                  <dd className="m-0 font-bold break-words">{l.valeur}</dd>
                                </div>
                              ))}
                            </dl>
                          ) : (
                            <p className="m-0 text-sm">
                              {resumeAdmission(etat.lot1.valeurs.admission ?? editeur.admission)}
                            </p>
                          )}
                        </Bloc>
                      );
                    })()
                  : undefined,
              equipements: (
                <BlocACircuit
                  key="equipements"
                  id="equipements"
                  titre={libelleRubrique.equipements}
                  bloc={blocE}
                  quoi="les équipements et services"
                  ouvrir={() => ouvrir('equipements')}
                />
              ),
              adresse: editeur ? (
                <Bloc
                  key="adresse"
                  id="adresse"
                  titre="Adresse, repère et carte"
                  pastille={pastilleEditeur(
                    Boolean(etat.lot1.valeurs.localisation),
                    propLoc,
                    Boolean(editeur.localisation.latitude !== null || editeur.localisation.repere),
                  )}
                  commande={
                    <button
                      type="button"
                      className={cn(v2.boutonSecondaire, 'shrink-0 gap-1.5 px-3')}
                      onClick={() => ouvrir('localisation')}
                      data-action="ouvrir-localisation"
                    >
                      <IconeCorriger className="size-4" aria-hidden />
                      Modifier
                      <span className="sr-only"> : adresse et carte</span>
                    </button>
                  }
                >
                  <p className="m-0 text-sm">
                    {resumeLocalisation(etat.lot1.valeurs.localisation ?? editeur.localisation)}
                  </p>
                </Bloc>
              ) : undefined,
              photos: editeur ? (
                <Bloc
                  key="photos"
                  id="photos"
                  titre="Logo, couverture et photos"
                  commun={
                    editeur.sites.length > 1
                      ? `Logo commun aux ${editeur.sites.length} sites · Couverture et galerie propres à ce site.`
                      : null
                  }
                  pastille={pastilleEditeur(
                    Boolean(etat.lot1.valeurs.logo || etat.lot1.valeurs.mediasSite),
                    propMedias ?? propLogo,
                    Boolean(
                      editeur.logo.mediaId ||
                      editeur.mediasSite.couverture ||
                      editeur.mediasSite.galerie.length,
                    ),
                  )}
                  commande={
                    <button
                      type="button"
                      className={cn(v2.boutonSecondaire, 'shrink-0 gap-1.5 px-3')}
                      onClick={() => {
                        setSectionImages('toutes');
                        ouvrir('medias_site');
                      }}
                      data-action="ouvrir-images"
                    >
                      <IconeCorriger className="size-4" aria-hidden />
                      Modifier
                      <span className="sr-only"> : logo, couverture et photos</span>
                    </button>
                  }
                >
                  <dl className="m-0 flex flex-col divide-y divide-border text-sm">
                    <div className="flex justify-between gap-4 py-1.5">
                      <dt className="text-muted-foreground">Logo</dt>
                      <dd className="m-0 font-bold">
                        {etat.lot1.valeurs.logo
                          ? etat.lot1.valeurs.logo.action === 'retirer'
                            ? 'Retrait préparé'
                            : 'Nouveau logo prêt'
                          : editeur.logo.mediaId
                            ? 'Publié'
                            : 'Aucun'}
                      </dd>
                    </div>
                    <div className="flex justify-between gap-4 py-1.5">
                      <dt className="text-muted-foreground">Couverture</dt>
                      <dd className="m-0 font-bold">
                        {etat.lot1.valeurs.mediasSite?.couverture
                          ? etat.lot1.valeurs.mediasSite.couverture.action === 'retirer'
                            ? 'Retrait préparé'
                            : 'Nouvelle couverture prête'
                          : editeur.mediasSite.couverture
                            ? 'Publiée'
                            : 'Aucune'}
                      </dd>
                    </div>
                    <div className="flex justify-between gap-4 py-1.5">
                      <dt className="text-muted-foreground">Galerie</dt>
                      <dd className="m-0 font-bold">
                        {etat.lot1.valeurs.mediasSite?.galerie?.length ??
                          editeur.mediasSite.galerie.length}{' '}
                        / 12 photos
                      </dd>
                    </div>
                  </dl>
                </Bloc>
              ) : undefined,
              nouvelles: editeur?.nouvelles ? (
                <Bloc
                  key="nouvelles"
                  id="nouvelles"
                  titre="Nouvelles de l’école"
                  pastille={pastilleEditeur(
                    Boolean(etat.lot1.valeurs.nouvelles),
                    propNouvelles,
                    editeur.nouvelles.nouvelles.length > 0,
                  )}
                  commande={
                    <button
                      type="button"
                      className={cn(v2.boutonSecondaire, 'shrink-0 gap-1.5 px-3')}
                      onClick={() => ouvrir('nouvelles')}
                      data-action="ouvrir-nouvelles"
                    >
                      <IconeCorriger className="size-4" aria-hidden />
                      Modifier
                      <span className="sr-only"> : nouvelles de l’école</span>
                    </button>
                  }
                >
                  <p className="m-0 text-sm">
                    {resumeNouvelles(etat.lot1.valeurs.nouvelles ?? editeur.nouvelles)}
                  </p>
                </Bloc>
              ) : undefined,
            }}
          />

          <p className="m-0 text-sm text-muted-foreground" data-legende-etats>
            « Sur votre page » : la valeur lue sur la page que voient les familles. « Publié » : la
            version enregistrée par NTanova, que votre page reprend à la mise à jour du site. Une
            correction proposée ou acceptée ne change pas votre page avant sa mise en ligne.
          </p>
        </div>

        {editeur && (
          <div className="hidden lg:sticky lg:top-6 lg:block">
            <ApercuFamille
              etat={editeur}
              ecolePubliee={publiee.lecture.etat === 'pret' ? publiee.lecture.ecole : null}
              brouillonEtab={etat.lot1.valeurs.identiteEtab ?? null}
              brouillonSite={etat.lot1.valeurs.identiteSite ?? null}
              brouillonLogo={etat.lot1.valeurs.logo ?? null}
              brouillonMedias={etat.lot1.valeurs.mediasSite ?? null}
              brouillonLocalisation={etat.lot1.valeurs.localisation ?? null}
            />
          </div>
        )}
      </div>
    </div>
  );
}

/**
 * Les commandes compactes de l'en-tête (reprise du 05/12) : voir la page, copier son lien, le suivi. Sans fiche publiée,
 * la phrase le dit ; le suivi reste.
 */
function CommandesDeLaPage({
  page,
  originePublique,
  allerSuivi,
  suivi,
}: {
  page: Pick<PageHoraires, 'publie' | 'numeroPublic'>;
  originePublique: string;
  allerSuivi: () => void;
  /** `repondre` : NTanova attend une réponse ; `suivre` : une correction est en cours ; `rien` : le suivi seul. */
  suivi: 'repondre' | 'suivre' | 'rien';
}) {
  const [copie, setCopie] = useState<string | null>(null);
  const lien = lienFichePublique(page, originePublique);
  const copier = () => {
    if (!lien) return;
    const impossible = `Copie impossible ici. Le lien : ${lien}`;
    if (!navigator.clipboard?.writeText) return setCopie(impossible);
    navigator.clipboard.writeText(lien).then(
      () => setCopie('Lien copié.'),
      () => setCopie(impossible),
    );
  };
  return (
    <div className="flex flex-col gap-1" role="region" aria-label="Ma page en ligne">
      {location.hostname === 'essai.ntanova.com' && (
        <p className="m-0 text-sm text-muted-foreground">
          Les horaires et les équipements sont lus sur le site d’essai. « Voir ma page » ouvre le
          site public.
        </p>
      )}
      <div className="flex flex-wrap gap-2">
        {lien && (
          <>
            <a
              className={cn(v2.boutonSecondaire, 'flex-1 gap-1.5 px-3 lg:flex-none')}
              href={lien}
              target="_blank"
              rel="noopener"
            >
              <IconeOeil className="size-4" aria-hidden />
              Voir ma page<span className="sr-only"> (nouvel onglet)</span>
            </a>
            <button
              type="button"
              className={cn(v2.boutonSecondaire, 'flex-1 px-3 lg:flex-none')}
              onClick={copier}
            >
              Copier le lien<span className="sr-only"> de ma page</span>
            </button>
          </>
        )}
        <button
          type="button"
          className={cn(
            suivi === 'repondre' ? v2.bouton : v2.boutonSecondaire,
            'flex-1 gap-1.5 px-3 lg:flex-none',
          )}
          onClick={allerSuivi}
        >
          {suivi === 'repondre' ? (
            <>
              Répondre<span className="sr-only"> à NTanova</span>
            </>
          ) : suivi === 'suivre' ? (
            <>
              Suivi<span className="sr-only"> : suivre ma correction</span>
            </>
          ) : (
            'Suivi'
          )}
        </button>
      </div>
      {!lien && (
        <p className="m-0 text-sm text-muted-foreground">
          {page.publie
            ? 'La page de ce site n’a pas encore d’adresse.'
            : 'La page de ce site n’est pas encore visible des familles.'}
        </p>
      )}
      <p className="m-0 text-sm break-words text-muted-foreground empty:hidden" role="status">
        {copie}
      </p>
    </div>
  );
}

/**
 * La rubrique « Horaires » : ce que dit le catalogue, la correction à proposer et son aperçu. Une correction déjà chez
 * NTanova se suit dans « Suivi ».
 */
function RubriqueHoraires({
  port,
  siteId,
  etat,
  bloque,
  relireAcces,
  originePublique,
  allerSuivi,
}: {
  port: PortEspaceEcole;
  siteId: string;
  etat: EtatPageDuSite;
  bloque: boolean;
  relireAcces: (avis?: string) => Promise<void>;
  originePublique: string;
  allerSuivi: () => void;
}) {
  const [envoi, setEnvoi] = useState<Envoi>({ etat: 'repos' });
  const [essaye, setEssaye] = useState(false);
  const enCours = useRef<EnvoiHoraires | null>(null);
  const { lecture, choix } = etat;

  // NTanova a avancé (question, décision) ou la proposition est retirée : « partie chez NTanova » n'est plus vrai.
  const partie =
    envoi.etat === 'parti' &&
    lecture.etat === 'pret' &&
    lecture.propositions.some((p) => p.id === envoi.id && p.statut === 'envoyee');

  if (lecture.etat !== 'pret') return <EtatDeLecture etat={etat} />;

  const { page, propositions } = lecture;
  const suivie = propositionSuivie(propositions);
  // Revue du fondateur : une correction « à revérifier » est ouverte aussi ; la base refuserait un second envoi.
  const ouverte = correctionOuverte(suivie);
  const erreur = erreurHoraires(page, choix);
  const fiche = lienFichePublique(page, originePublique);
  const publication = publicationDesHoraires(page, suivie);
  const change = etat.saisies.includes('horaires');

  const envoyer = async () => {
    setEssaye(true);
    if (erreur || bloque) return;
    const moi = port.compte();
    if (!moi) return;
    const voulu = { siteId, horaires: choix };
    const e: EnvoiHoraires =
      enCours.current && memeEnvoi(enCours.current, voulu)
        ? enCours.current
        : { id: crypto.randomUUID(), siteId, base: page.base, horaires: [...choix] };
    enCours.current = e;
    setEnvoi({ etat: 'en_cours' });
    try {
      const r = await port.proposerHoraires(e);
      if (port.compte() !== moi) return;
      enCours.current = null;
      setEnvoi({ etat: 'parti', id: e.id, rejouee: r.rejouee });
      setEssaye(false);
      await etat.lire();
    } catch (x) {
      if (port.compte() !== moi) return;
      if (x instanceof ErreurProposition) {
        enCours.current = null;
        if (x.refus === 'sans_mandat') {
          setEnvoi({ etat: 'repos' });
          await relireAcces(phraseRefusProposition.sans_mandat);
          return;
        }
        setEnvoi({ etat: 'erreur', phrase: phraseRefusProposition[x.refus], reessayer: false });
        if (x.refus === 'a_relire') await etat.lire(true);
        if (x.refus === 'deja_en_attente' || x.refus === 'suspendu') await etat.lire();
      } else {
        // La réponse n'est pas arrivée : la proposition est peut-être partie. Le même identifiant la rejouera.
        setEnvoi({
          etat: 'erreur',
          phrase:
            'La réponse n’est pas arrivée : votre correction est peut-être déjà partie. Réessayez, elle ne partira qu’une fois.',
          reessayer: true,
        });
      }
    }
  };

  return (
    <div className="flex flex-col gap-4">
      <section className={v2.carte} aria-labelledby="rubrique-horaires">
        <h2 id="rubrique-horaires" tabIndex={-1} className={cn(v2.titreSection, 'outline-none')}>
          Horaires
        </h2>
        <p>
          Enregistrés au catalogue : <b>{liste(page.horaires)}</b>.
        </p>
        {page.source && page.ditLe && (
          <p className="text-sm text-muted-foreground">
            {page.source === 'ecole' ? 'Dits par l’école' : 'Notés par NTanova'} le{' '}
            {dateLongue(page.ditLe)}.
          </p>
        )}
        <p>{publication.phrase}</p>
        {fiche && (
          <a className={cn(v2.lien, 'w-fit')} href={fiche} target="_blank" rel="noopener">
            Voir ma page<span className="sr-only"> (nouvel onglet)</span>
          </a>
        )}
      </section>

      {partie && (
        <div className={cn(v2.bandeSucces, 'flex-col items-start gap-2')} role="status">
          <p>
            {envoi.etat === 'parti' && envoi.rejouee
              ? 'NTanova avait déjà reçu cette correction : elle n’est partie qu’une fois.'
              : 'Envoyée à NTanova pour relecture. Votre page ne change pas avant.'}
          </p>
          <button type="button" className={cn(v2.boutonSecondairePetit)} onClick={allerSuivi}>
            Suivre ma correction
          </button>
        </div>
      )}

      {ouverte && !partie && (
        <section className={v2.carte} aria-label="Correction en cours">
          <p className="m-0 font-bold">
            {suivie?.statut === 'precision_demandee'
              ? 'NTanova vous pose une question sur votre correction.'
              : suivie?.statut === 'acceptee'
                ? 'Votre correction est acceptée. NTanova doit encore confirmer sa mise en ligne.'
                : 'Votre correction est chez NTanova pour relecture.'}
          </p>
          <p className="text-sm text-muted-foreground">
            Une seule correction des horaires à la fois : la suivante pourra partir ensuite.
          </p>
          <button
            type="button"
            className={cn(
              suivie?.statut === 'precision_demandee' ? v2.bouton : v2.boutonSecondaire,
              'w-full lg:w-fit',
            )}
            onClick={allerSuivi}
          >
            {suivie?.statut === 'precision_demandee'
              ? 'Répondre à NTanova'
              : 'Suivre ma correction'}
          </button>
        </section>
      )}

      {!ouverte && !page.entreesOuvertes && (
        <Bandeau ton="attente" icone="alerte">
          NTanova a suspendu les nouvelles corrections pour le moment. Vos propositions déjà
          envoyées restent suivies dans « Suivi ».
        </Bandeau>
      )}

      {!ouverte && page.entreesOuvertes && (
        <form
          className={v2.carte}
          onSubmit={(ev) => {
            ev.preventDefault();
            void envoyer();
          }}
        >
          <fieldset className="m-0 flex flex-col gap-1 border-0 p-0">
            <legend className="mb-2 font-serif text-xl font-bold">
              Corriger les horaires de ce site
            </legend>
            {listes.study_shift.map((h) => (
              <label key={h} className={v2.case}>
                <input
                  type="checkbox"
                  checked={choix.includes(h)}
                  onChange={() => {
                    etat.basculer(h);
                    if (envoi.etat !== 'en_cours') setEnvoi({ etat: 'repos' });
                  }}
                />
                {libelleHoraire[h]}
              </label>
            ))}
          </fieldset>
          {change && (
            <p className="m-0 border-l-4 border-primary pl-3" aria-live="polite">
              <span className="block text-sm text-muted-foreground">Aperçu avant envoi</span>
              Si NTanova accepte, votre page dira : <b>{liste(choix)}</b>.
            </p>
          )}
          {etat.ficheChangee && envoi.etat !== 'erreur' && (
            <p className={v2.bandeAttention} role="status">
              Votre page a changé pendant votre saisie : dans le catalogue, {liste(page.horaires)}.
              Vos cases sont gardées ; vérifiez-les avant d’envoyer.
            </p>
          )}
          {essaye && erreur && (
            <p className={v2.erreur} role="alert">
              {erreur}
            </p>
          )}
          {envoi.etat === 'erreur' && (
            <p className={v2.erreur} role="alert">
              {envoi.phrase}
            </p>
          )}
          <p className="text-sm text-muted-foreground">
            NTanova relit avant de publier. Vous suivrez la relecture dans « Suivi ».
          </p>
          <button
            type="submit"
            className={cn(v2.bouton, 'w-full lg:w-fit')}
            disabled={bloque || envoi.etat === 'en_cours'}
            aria-busy={envoi.etat === 'en_cours' || undefined}
          >
            {envoi.etat === 'en_cours'
              ? 'Envoi…'
              : envoi.etat === 'erreur' && envoi.reessayer
                ? 'Réessayer l’envoi'
                : 'Envoyer à NTanova'}
          </button>
        </form>
      )}
    </div>
  );
}

/**
 * « Suivi » (lot E, puis lot 3) : la dernière correction de chaque rubrique, ses échanges avec NTanova, puis l'historique.
 * Au premier passage, une phrase suffit.
 */
export function SuiviDuSite({
  port,
  etat,
  bloque,
  originePublique,
  allerPage,
}: {
  port: PortEspaceEcole;
  etat: EtatPageDuSite;
  bloque: boolean;
  originePublique: string;
  allerPage: () => void;
}) {
  const { lecture } = etat;
  if (lecture.etat !== 'pret') return <EtatDeLecture etat={etat} />;
  const {
    page,
    propositions,
    propositionsEquipements,
    propositionsMot,
    propositionsContact,
    propositionsSite,
    contact,
  } = lecture;
  const suivies = suiviesDuSite(lecture);
  const autres = [
    ...propositionsSite
      .filter((p) => (RUBRIQUES_LOT1 as readonly string[]).includes(p.rubrique))
      .map((p): Suivie => ({
        rubrique: p.rubrique as (typeof RUBRIQUES_LOT1)[number],
        p,
      })),
    ...propositionsMot.map((p): Suivie => ({ rubrique: 'mot', p })),
    ...propositionsContact.map((p): Suivie => ({ rubrique: 'contact', p })),
    ...propositions.map((p): Suivie => ({ rubrique: 'horaires', p })),
    ...propositionsEquipements.map((p): Suivie => ({ rubrique: 'equipements', p })),
  ]
    .filter((s) => !suivies.some((x) => x.p === s.p))
    .sort((a, b) => Date.parse(b.p.envoyeeLe) - Date.parse(a.p.envoyeeLe))
    .slice(0, 5);
  return (
    <div className="flex flex-col gap-4">
      {suivies.length > 0 ? (
        suivies.map((s) => (
          <Suivi
            key={s.p.id}
            port={port}
            suivie={s}
            etat={phraseDeLaCorrection(s, lecture)}
            sitesDuMot={lecture.mot.sites}
            numeroEnseigne={contact.numeroEnseigne}
            page={s.rubrique === 'equipements' ? lecture.equipements : page}
            originePublique={originePublique}
            bloque={bloque}
            relire={() => etat.lire()}
          />
        ))
      ) : (
        <section className={v2.carte} aria-label="Vos corrections">
          <p className="m-0">Vous retrouverez ici vos corrections.</p>
          <button
            type="button"
            className={cn(v2.boutonSecondaire, 'w-full lg:w-fit')}
            onClick={allerPage}
          >
            Gérer ma page
          </button>
        </section>
      )}
      {autres.length > 0 && (
        <section aria-labelledby="mes-corrections" className={v2.carte}>
          <h2 id="mes-corrections" className={v2.titreSection}>
            Corrections précédentes
          </h2>
          <ul className="m-0 flex list-none flex-col p-0">
            {autres.map((s) => {
              const refus = phraseDuRefus(s.p);
              return (
                <li key={s.p.id} className="flex flex-col border-t border-border py-2 text-sm">
                  <span>
                    {libelleRubrique[s.rubrique]} :{' '}
                    {s.rubrique === 'horaires' ? (
                      <>
                        {liste(s.p.depart)} → <b>{liste(s.p.propose)}</b>
                      </>
                    ) : s.rubrique === 'mot' ? (
                      <b className="break-words">
                        {s.p.propose ? `« ${s.p.propose} »` : 'retirer le mot'}
                      </b>
                    ) : s.rubrique === 'contact' ? (
                      <b>
                        {[
                          s.p.propose.telephone ? 'téléphone public' : null,
                          s.p.propose.inscriptions.length
                            ? `${s.p.propose.inscriptions.length} date${s.p.propose.inscriptions.length > 1 ? 's' : ''} d’inscription`
                            : null,
                        ]
                          .filter(Boolean)
                          .join(' · ')}
                      </b>
                    ) : s.rubrique === 'equipements' ? (
                      <b>
                        {s.p.changements.length} changement{s.p.changements.length > 1 ? 's' : ''}
                      </b>
                    ) : (
                      <b>{resumePropositionGenerique(s.p)}</b>
                    )}
                  </span>
                  <span className="text-muted-foreground">
                    {libelleStatutProposition[s.p.statut]} · envoyée le {dateLongue(s.p.envoyeeLe)}
                    {s.p.mienne ? ' par vous' : ''}
                  </span>
                  {refus && <span>NTanova : « {refus} »</span>}
                </li>
              );
            })}
          </ul>
        </section>
      )}
    </div>
  );
}

function Suivi({
  port,
  suivie,
  etat,
  sitesDuMot,
  numeroEnseigne,
  page,
  originePublique,
  bloque,
  relire,
}: {
  port: PortEspaceEcole;
  suivie: Suivie;
  /** Où en est la correction (`phraseDeLaCorrection`). */
  etat: ReturnType<typeof suiviDeLaCorrection>;
  /** Les sites de l'établissement, pour dire où le mot paraît. */
  sitesDuMot: PageMot['sites'];
  /** Le numéro d'enseigne en repli, pour expliquer un retrait du contact public. */
  numeroEnseigne: string | null;
  page: Pick<PageHoraires, 'publie' | 'numeroPublic'>;
  originePublique: string;
  bloque: boolean;
  relire: () => Promise<void>;
}) {
  const { p, rubrique } = suivie;
  const [retrait, setRetrait] = useState<'repos' | 'confirmer' | 'en_cours' | string>('repos');
  const lien = lienPagePublique(p, page, originePublique);
  const retirer = async () => {
    const moi = port.compte();
    setRetrait('en_cours');
    try {
      await port.retirerProposition(p.id, p.version);
      if (port.compte() !== moi) return;
      setRetrait('repos');
      await relire();
    } catch (x) {
      if (port.compte() !== moi) return;
      setRetrait(
        x instanceof ErreurProposition
          ? phraseRefusProposition[x.refus]
          : 'Le retrait n’a pas abouti : vérifiez le réseau, puis réessayez.',
      );
      if (x instanceof ErreurProposition) await relire();
    }
  };
  return (
    <section
      className={cn(v2.carte, 'border-2')}
      aria-label={`Votre dernière correction ${DES_RUBRIQUES[rubrique]}`}
      data-suivi={p.statut}
      data-qui-agit={etat.qui}
      data-rubrique={rubrique}
    >
      <p className="m-0 flex flex-wrap items-center gap-2">
        <span className="text-sm font-bold">{libelleRubrique[rubrique]}</span>
        <span
          className={
            etat.qui === 'ecole'
              ? v2.pastilleAttention
              : p.statut === 'en_ligne'
                ? v2.pastilleSucces
                : v2.pastilleNeutre
          }
        >
          {etat.titre}
        </span>
      </p>
      <p className="m-0 font-bold" aria-live="polite">
        {etat.phrase}
      </p>
      {suivie.rubrique === 'horaires' ? (
        <p>
          {liste(suivie.p.depart)} → <b>{liste(suivie.p.propose)}</b>
        </p>
      ) : suivie.rubrique === 'mot' ? (
        <>
          <ResumeMot p={suivie.p} />
          {correctionOuverte(suivie.p) && <OuParaitLeMot sites={sitesDuMot} />}
        </>
      ) : suivie.rubrique === 'contact' ? (
        <ResumeContact p={suivie.p} numeroEnseigne={numeroEnseigne} />
      ) : suivie.rubrique === 'equipements' ? (
        <ResumeEquipements p={suivie.p} />
      ) : (
        <p className="m-0 text-sm font-semibold">{resumePropositionGenerique(suivie.p)}</p>
      )}
      {p.dialogue.length > 0 ? (
        <ol aria-label="Échanges avec NTanova" className="m-0 flex list-none flex-col gap-2 p-0">
          {p.dialogue.map((m) => (
            <li
              key={m.id}
              className={
                m.auteur === 'ntanova' ? v2.bandeAttention : 'border-l-4 border-border pl-3'
              }
            >
              <span className="block text-xs text-muted-foreground">
                {m.auteur === 'ntanova' ? 'NTanova' : 'Votre école'} · {dateLongue(m.le)}
              </span>
              « {m.texte} »
            </li>
          ))}
        </ol>
      ) : (
        p.message && <p className={v2.bandeAttention}>NTanova : « {p.message} »</p>
      )}
      {peutRepondre(p) && (
        <Repondre port={port} p={p} rubrique={rubrique} bloque={bloque} relire={relire} />
      )}
      <ol aria-label="Où en est votre correction" className="m-0 flex list-none flex-col gap-2 p-0">
        {etapesDuSuivi(p).map((e) => (
          <li key={e.titre} className="flex items-center gap-2 text-sm" data-etape={e.etat}>
            <span aria-hidden="true">
              {e.etat === 'fait' ? '✓' : e.etat === 'encours' ? '…' : '○'}
            </span>
            <span className={e.etat === 'avenir' ? 'text-muted-foreground' : 'font-bold'}>
              {e.titre}
            </span>
            <span className="sr-only">
              {e.etat === 'fait' ? ' : fait' : e.etat === 'encours' ? ' : en cours' : ' : à venir'}
            </span>
          </li>
        ))}
      </ol>
      <p className="text-sm text-muted-foreground">
        Envoyée le {dateLongue(p.envoyeeLe)}
        {p.mienne ? ' par vous' : ' par une autre personne de l’école'}.
        {p.accepteeLe && <> Acceptée le {dateLongue(p.accepteeLe)}.</>}
        {p.enLigneLe && <> Constatée sur votre page le {dateLongue(p.enLigneLe)}.</>}
      </p>
      {lien && (
        <a className={cn(v2.boutonSecondaire, 'w-fit')} href={lien} target="_blank" rel="noopener">
          Voir ma page<span className="sr-only"> (nouvel onglet)</span>
        </a>
      )}
      {peutRetirer(p) &&
        (retrait === 'confirmer' ? (
          <div className="flex flex-wrap gap-2">
            <button
              type="button"
              className={v2.boutonRefusPetit}
              disabled={bloque}
              onClick={() => void retirer()}
            >
              Oui, retirer
            </button>
            <button
              type="button"
              className={v2.boutonSecondairePetit}
              onClick={() => setRetrait('repos')}
            >
              Garder
            </button>
          </div>
        ) : (
          <button
            type="button"
            className={cn(v2.lienDanger, 'w-fit')}
            disabled={bloque || retrait === 'en_cours'}
            onClick={() => setRetrait('confirmer')}
          >
            {retrait === 'en_cours' ? 'Retrait…' : 'Retirer ma proposition'}
          </button>
        ))}
      {retrait !== 'repos' && retrait !== 'confirmer' && retrait !== 'en_cours' && (
        <p className={v2.erreur} role="alert">
          {retrait}
        </p>
      )}
    </section>
  );
}

/**
 * Répondre à la question de NTanova. L'identifiant de la réponse est tiré ici et gardé tant que le texte ne change pas :
 * un double appui ou une réponse perdue ne l'écrit qu'une fois. Le texte reste dans l'onglet seulement.
 */
function Repondre({
  port,
  p,
  rubrique,
  bloque,
  relire,
}: {
  port: PortEspaceEcole;
  p: Pick<PropositionHoraires, 'id' | 'version'>;
  rubrique: RubriqueVitrine;
  bloque: boolean;
  relire: () => Promise<void>;
}) {
  const [texte, setTexte] = useState('');
  const [essaye, setEssaye] = useState(false);
  const [etat, setEtat] = useState<
    | { etat: 'repos' }
    | { etat: 'en_cours' }
    | { etat: 'erreur'; phrase: string; reessayer: boolean }
  >({ etat: 'repos' });
  const enCours = useRef<ReponseEcole | null>(null);
  const erreur = erreurReponse(texte);

  const envoyer = async () => {
    setEssaye(true);
    if (erreur || bloque) return;
    const moi = port.compte();
    if (!moi) return;
    const voulu = texte.trim();
    const r: ReponseEcole =
      enCours.current && enCours.current.texte === voulu && enCours.current.propositionId === p.id
        ? enCours.current
        : { id: crypto.randomUUID(), propositionId: p.id, version: p.version, texte: voulu };
    enCours.current = r;
    setEtat({ etat: 'en_cours' });
    try {
      await port.repondreProposition(r);
      if (port.compte() !== moi) return;
      enCours.current = null;
      setEtat({ etat: 'repos' });
      await relire();
    } catch (x) {
      if (port.compte() !== moi) return;
      if (x instanceof ErreurProposition) {
        enCours.current = null;
        setEtat({
          etat: 'erreur',
          phrase:
            x.refus === 'saisie'
              ? 'Votre réponse doit compter de 3 à 1 000 caractères.'
              : x.refus === 'a_relire'
                ? 'NTanova a changé cette proposition depuis votre lecture. Relisez-la.'
                : phraseRefusProposition[x.refus],
          reessayer: false,
        });
        if (x.refus !== 'saisie') await relire();
      } else {
        setEtat({
          etat: 'erreur',
          phrase:
            'La réponse n’est pas arrivée : votre message est peut-être déjà parti. Réessayez, il ne partira qu’une fois.',
          reessayer: true,
        });
      }
    }
  };

  return (
    <form
      className="flex flex-col gap-2"
      onSubmit={(ev) => {
        ev.preventDefault();
        void envoyer();
      }}
    >
      <label className="flex flex-col gap-1 text-sm font-bold">
        Votre réponse à NTanova
        <textarea
          className={v2.champ}
          rows={3}
          maxLength={1000}
          value={texte}
          onChange={(ev) => {
            setTexte(ev.target.value);
            if (etat.etat !== 'en_cours') setEtat({ etat: 'repos' });
          }}
        />
      </label>
      {essaye && erreur && (
        <p className={v2.erreur} role="alert">
          {erreur}
        </p>
      )}
      {etat.etat === 'erreur' && (
        <p className={v2.erreur} role="alert">
          {etat.phrase}
        </p>
      )}
      <p className="text-sm text-muted-foreground">
        Votre correction reste la même. Pour changer{' '}
        {rubrique === 'horaires'
          ? 'les horaires proposés'
          : rubrique === 'mot'
            ? 'le mot proposé'
            : rubrique === 'contact'
              ? 'le contact ou les inscriptions proposés'
              : 'les équipements proposés'}
        , retirez-la puis envoyez-en une nouvelle.
      </p>
      <button
        type="submit"
        className={cn(v2.bouton, 'w-full')}
        disabled={bloque || etat.etat === 'en_cours'}
        aria-busy={etat.etat === 'en_cours' || undefined}
      >
        {etat.etat === 'en_cours'
          ? 'Envoi…'
          : etat.etat === 'erreur' && etat.reessayer
            ? 'Réessayer l’envoi'
            : 'Répondre à NTanova'}
      </button>
    </form>
  );
}
