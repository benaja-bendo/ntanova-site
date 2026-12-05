/**
 * L'écran « Mon compte » (`/mon-compte/`, retours essai lot 2) :
 * - « Créer mon compte », « Me connecter » et retour d'une personne déjà connectée, en réutilisant Google et
 *   `public.profiles` (profil neutre : sans candidature relais ni droit scolaire automatique après G12) ;
 * - partage la session propre à l'onglet (`sessionStorage`, jamais `localStorage` ni IndexedDB) avec `/mon-ecole/` :
 *   une personne mandatée passe de « Mon compte » à « Mon école » (et au site choisi) sans se reconnecter ;
 * - affiche l'adresse connectée, les accès réels (écoles, relais, administration avec sa double vérification) et
 *   « Se déconnecter » (qui marche même hors ligne et ferme les autres onglets ouverts) ;
 * - l'annuaire reste librement consultable sans compte ; rien ici ne touche les brouillons du relais ;
 * - Les invitations reçues (retours d'essai, session 3) : à l'adresse confirmée du compte, relues à l'ouverture, après F5
 *   et au retour sur l'écran ; le courrier d'invitation mène ici, sans jeton. Depuis le lot E, elles se répondent dans
 *   « Mes espaces », après l'administration et le relais ; acceptée, l'école paraît par son nom et reçoit le focus.
 * - « Mes espaces » (lot A, retours de production du 03/12) : au premier écran, l'administration, l'espace relais, l'école ou
 *   le site à ouvrir, puis pour un profil simple l'annuaire, « Demander un accès » et « Devenir relais NTanova » (la
 *   candidature ne part qu'à « Envoyer ma candidature », `apply_as_relay`). L'identité est en tête. Trois lectures
 *   indépendantes (accès NTanova, écoles, invitations) : une panne ne masque que sa rubrique, qui le dit avec
 *   « Réessayer ». « Ouvrir l'administration » note le compte choisi (`compte-choisi.ts`) : l'admin propose de changer de
 *   compte si le sien diffère. Lot E : l'identité (rond, nom affiché, adresse) et « Mon profil ».
 * - Lot B (retours du 03/12) : « Refuser » à côté d'« Accepter », et « Mes écoles », le détail de chaque établissement
 *   avec « Quitter cette école » (tous les accès de la personne pour cet établissement).
 */
import { useCallback, useEffect, useId, useRef, useState, type ReactNode } from 'react';
import {
  changementsDesMandats,
  ecolesDesMandats,
  libelleRoleEcole,
  nomCourtDuSite,
  perimetreDuMandat,
  siteEnMots,
  type InvitationRecue,
  type MandatEcole,
  type PortEspaceEcole,
  type ResumeCompte,
  siteOuvertParLInvitation,
} from '../../modele/espace-ecole';
import type { SiteProposable } from '../../modele/vitrine-ecole';
import { ErreurReseau, type Utilisateur } from '../../modele/ports';
import { obtenirEspaceEcole } from '../../infra/index';
import { BoutonGoogle, useEnLigne } from '../commun/BoutonGoogle';
import { noterCompteChoisi, oublierCompteChoisi } from '../commun/compte-choisi';
import { UneInvitation } from './InvitationsRecues';
import { EditeurNom, FeuilleNom, ResumeProfil, Rond, useLarge } from './Profil';
import { QuitterEcole } from './QuitterEcole';
import {
  CANAL_SESSION_ECOLE,
  ecrireEtatOnglet,
  effacerEtatOnglet,
  effacerInvitationOnglet,
  lireInvitationOnglet,
  type MessageCanalEcole,
} from './session-onglet';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';
import { PUBLIC_ADAPTATEUR } from 'astro:env/client';
import '@/ui/shadcn/theme.css';

type ModeEntree = 'creation' | 'connexion';
type Fin = 'deconnexion' | 'expiree' | 'ailleurs' | 'autre_onglet' | null;
/** L'état d'une lecture de rubrique : chacune vit seule, une panne ne cache pas les autres. */
type Lecture = 'attente' | 'ok' | 'erreur' | 'hors_ligne';
type Rubrique = 'compte' | 'ecoles' | 'invitations';
const lectureEchouee = (e: unknown): Lecture =>
  e instanceof ErreurReseau || !navigator.onLine ? 'hors_ligne' : 'erreur';

const phraseFin: Record<Exclude<Fin, null>, string> = {
  deconnexion: 'Vous êtes déconnecté sur cet appareil.',
  expiree: 'Votre session a pris fin. Reconnectez-vous pour continuer.',
  ailleurs: 'Une autre personne s’est connectée sur cet appareil. Reconnectez-vous pour continuer.',
  autre_onglet: 'La session a été fermée dans un autre onglet.',
};

export default function Compte({ aide }: { aide: string }) {
  const [port, setPort] = useState<PortEspaceEcole | null>(null);
  const [pret, setPret] = useState(false);
  const [mode, setMode] = useState<ModeEntree>('connexion');
  const [compte, setCompte] = useState<Utilisateur | null>(null);
  const [fin, setFin] = useState<Fin>(null);
  const [resume, setResume] = useState<ResumeCompte | null>(null);
  const [mandats, setMandats] = useState<MandatEcole[] | null>(null);
  const [sites, setSites] = useState<SiteProposable[] | null>(null);
  const [invitations, setInvitations] = useState<InvitationRecue[]>([]);
  const [lectureCompte, setLectureCompte] = useState<Lecture>('attente');
  const [lectureEcoles, setLectureEcoles] = useState<Lecture>('attente');
  const [lectureInvitations, setLectureInvitations] = useState<Lecture>('attente');
  const [devenirOuvert, setDevenirOuvert] = useState(false);
  const [envoiRelais, setEnvoiRelais] = useState<'envoi' | 'verification' | null>(null);
  // « Candidature envoyée » seulement après un envoi confirmé dans cet onglet ; une attente d'avant (inscription
  // automatique d'avant le 02/12) se dit « Accès relais en attente ».
  const [candidatureConfirmee, setCandidatureConfirmee] = useState(false);
  const [erreurRelais, setErreurRelais] = useState<string | null>(null);
  const envoiEnCours = useRef(false);
  const [avis, setAvis] = useState<string[]>([]);
  const [invitationEnAttente, setInvitationEnAttente] = useState<boolean>(false);
  const [acceptee, setAcceptee] = useState<string | null>(null);
  const [refusee, setRefusee] = useState<string | null>(null);
  const enLigne = useEnLigne();
  const mandatsVus = useRef<MandatEcole[] | null>(null);
  const canal = useRef<BroadcastChannel | null>(null);
  const large = useLarge();
  const [editionNom, setEditionNom] = useState(false);
  const [nomEnregistre, setNomEnregistre] = useState(false);
  const boutonModifierNom = useRef<HTMLButtonElement>(null);
  /** Le bouton qui a ouvert la feuille (« Modifier mon profil » ou la ligne du nom) : il reprend le focus. */
  const ouvreurFeuille = useRef<HTMLElement | null>(null);
  /** Après « Accepter » : l'entrée qui vient d'apparaître dans « Mes espaces » prend le focus, sinon le titre. */
  const [focusApresAcceptation, setFocusApresAcceptation] = useState<{
    etablissementId: string;
    siteId: string | null;
    avant: ReadonlySet<string>;
  } | null>(null);
  const titreEspaces = useRef<HTMLHeadingElement>(null);
  const boutonsSites = useRef(new Map<string, HTMLButtonElement>());

  const vider = useCallback(
    (raison: Fin, oublierPort = true) => {
      if (oublierPort) port?.oublier();
      effacerEtatOnglet();
      effacerInvitationOnglet();
      setCompte(null);
      setResume(null);
      setMandats(null);
      setSites(null);
      setInvitations([]);
      mandatsVus.current = null;
      setLectureCompte('attente');
      setLectureEcoles('attente');
      setLectureInvitations('attente');
      setDevenirOuvert(false);
      setErreurRelais(null);
      setCandidatureConfirmee(false);
      envoiEnCours.current = false;
      setEnvoiRelais(null);
      oublierCompteChoisi();
      setAvis([]);
      setInvitationEnAttente(false);
      setAcceptee(null);
      setRefusee(null);
      setEditionNom(false);
      setNomEnregistre(false);
      setFin(raison);
    },
    [port],
  );

  // Chaque rubrique se lit seule et s'affiche dès sa réponse (revue du lot A) : une lecture lente des invitations ne
  // retient plus l'administration. Une relecture demandée pendant qu'une autre est en vol la rejoue juste après.
  const enVol = useRef<Record<Rubrique, { compte: Utilisateur; encore: boolean } | null>>({
    compte: null,
    ecoles: null,
    invitations: null,
  });
  const lireRubrique = useCallback(
    async <T,>(
      p: PortEspaceEcole,
      rubrique: Rubrique,
      lire: () => Promise<T>,
      reussite: (v: T) => void,
      echec: (l: Lecture) => void,
    ): Promise<void> => {
      const moi = p.compte();
      if (!moi) return;
      const actuelle = enVol.current[rubrique];
      if (actuelle?.compte === moi) {
        actuelle.encore = true;
        return;
      }
      const enCours = { compte: moi, encore: false };
      enVol.current[rubrique] = enCours;
      const toujoursLa = () => p.compte() === moi;
      try {
        do {
          enCours.encore = false;
          try {
            const v = await lire();
            if (!toujoursLa()) return;
            reussite(v);
          } catch (e) {
            if (!toujoursLa()) return;
            echec(lectureEchouee(e));
          }
        } while (enCours.encore && toujoursLa());
      } finally {
        if (enVol.current[rubrique] === enCours) enVol.current[rubrique] = null;
      }
    },
    [],
  );

  const relireAvecPort = useCallback(
    async (p: PortEspaceEcole): Promise<void> => {
      await Promise.all([
        lireRubrique(
          p,
          'compte',
          () => p.monCompte(),
          (info) => {
            setResume(info);
            setLectureCompte('ok');
          },
          setLectureCompte,
        ),
        lireRubrique(
          p,
          'ecoles',
          () => Promise.all([p.mesMandats(), p.sitesProposables()]),
          ([lus, sitesLus]) => {
            const avant = mandatsVus.current;
            if (avant) {
              const c = changementsDesMandats(avant, lus);
              const nouveaux = [
                ...c.finis.map((m) => `Votre accès à ${perimetreDuMandat(m)} a pris fin.`),
                ...c.suspendus.map(
                  (m) => `NTanova a suspendu votre accès à ${perimetreDuMandat(m)}.`,
                ),
                ...c.retablis.map((m) => `Votre accès à ${perimetreDuMandat(m)} est rétabli.`),
              ];
              if (nouveaux.length) setAvis((x) => [...x, ...nouveaux]);
            }
            mandatsVus.current = lus;
            setMandats(lus);
            setSites(sitesLus);
            setLectureEcoles('ok');
          },
          setLectureEcoles,
        ),
        lireRubrique(
          p,
          'invitations',
          () => p.mesInvitations(),
          (recues) => {
            setInvitations(recues);
            setLectureInvitations('ok');
          },
          setLectureInvitations,
        ),
      ]);
    },
    [lireRubrique],
  );

  const relire = useCallback(async () => {
    if (!port) return;
    await relireAvecPort(port);
  }, [port, relireAvecPort]);

  useEffect(() => {
    let actif = true;
    void (async () => {
      const p = await obtenirEspaceEcole();
      if (!actif) return;
      const restaure = await p.restaurer();
      if (!actif) return;
      setPort(p);
      setInvitationEnAttente(Boolean(lireInvitationOnglet()));
      if (restaure) {
        setCompte(restaure);
        setPret(true);
        void relireAvecPort(p);
      } else {
        setPret(true);
      }
    })();
    return () => {
      actif = false;
    };
  }, [relireAvecPort]);

  const surConnexion = useCallback(() => {
    if (!port) return;
    const c = port.compte();
    setCompte(c);
    setFin(null);
    setInvitationEnAttente(Boolean(lireInvitationOnglet()));
    if (c)
      canal.current?.postMessage({ type: 'connexion', compte: c.id } satisfies MessageCanalEcole);
    void relire();
  }, [port, relire]);

  const deconnecter = useCallback(async () => {
    if (!port) return;
    const fermeture = port.session.deconnecter();
    canal.current?.postMessage({ type: 'fin' } satisfies MessageCanalEcole);
    vider('deconnexion', false);
    await fermeture;
  }, [port, vider]);

  useEffect(() => port?.surFinDeSession(() => vider('expiree')), [port, vider]);

  useEffect(() => {
    if (!port || typeof BroadcastChannel === 'undefined') return;
    const c = new BroadcastChannel(CANAL_SESSION_ECOLE);
    canal.current = c;
    c.onmessage = (ev: MessageEvent<MessageCanalEcole>) => {
      const moi = port.compte();
      if (!moi) return;
      if (ev.data.type === 'fin') vider('autre_onglet');
      else if (ev.data.type === 'connexion' && ev.data.compte !== moi.id) vider('ailleurs');
    };
    return () => {
      c.close();
      canal.current = null;
    };
  }, [port, vider]);

  useEffect(() => {
    if (!port) return;
    const visible = () => document.visibilityState === 'visible' && void relire();
    const enLigneRetour = () => void relire();
    const revenir = (ev: PageTransitionEvent) => {
      if (ev.persisted && port.compte()) void relire();
    };
    document.addEventListener('visibilitychange', visible);
    addEventListener('online', enLigneRetour);
    addEventListener('pageshow', revenir);
    return () => {
      document.removeEventListener('visibilitychange', visible);
      removeEventListener('online', enLigneRetour);
      removeEventListener('pageshow', revenir);
    };
  }, [port, relire]);

  // Après « Accepter », la relecture faite : le site qui vient d'apparaître prend le focus, sinon le titre « Mes espaces ».
  const focusTraite = useRef<typeof focusApresAcceptation>(null);
  useEffect(() => {
    const demande = focusApresAcceptation;
    if (!demande || focusTraite.current === demande) return;
    focusTraite.current = demande;
    const siteId = siteOuvertParLInvitation(sites ?? [], demande.avant, demande);
    const bouton = siteId ? boutonsSites.current.get(siteId) : undefined;
    (bouton ?? titreEspaces.current)?.focus();
  }, [focusApresAcceptation, sites]);

  const changerDeCompte = useCallback(async () => {
    if (!port) return;
    const fermeture = port.session.deconnecter();
    canal.current?.postMessage({ type: 'fin' } satisfies MessageCanalEcole);
    vider(null, false);
    setMode('connexion');
    await fermeture;
  }, [port, vider]);

  // « Envoyer ma candidature » : le seul geste qui crée une candidature relais. Un double appui n'envoie qu'une fois (et la
  // base rejoue `apply_as_relay` sans doublon). Sans réponse, rien n'est affirmé : « Envoi à vérifier », puis le statut
  // relu. Une réponse qui arrive après un changement de compte est écartée (revue du lot A).
  const envoyerCandidature = async () => {
    if (!port || envoiEnCours.current) return;
    const moi = port.compte()?.id;
    if (!moi) return;
    const toujoursLa = () => port.compte()?.id === moi;
    const avant = resume?.relais ?? null;
    envoiEnCours.current = true;
    setEnvoiRelais('envoi');
    setErreurRelais(null);
    try {
      const statut = await port.devenirRelais();
      if (!toujoursLa()) return;
      setResume((r) => (r ? { ...r, relais: statut } : r));
      setCandidatureConfirmee(statut === 'en_attente');
      setDevenirOuvert(false);
    } catch {
      if (!toujoursLa()) return;
      setEnvoiRelais('verification');
      try {
        const info = await port.monCompte();
        if (!toujoursLa()) return;
        setResume(info);
        setLectureCompte('ok');
        if (info.relais) {
          setCandidatureConfirmee(info.relais === 'en_attente' && avant === null);
          setDevenirOuvert(false);
        } else {
          setErreurRelais('La candidature n’est pas enregistrée. Réessayez.');
        }
      } catch {
        if (!toujoursLa()) return;
        setErreurRelais(
          'Envoi à vérifier : NTanova a peut-être reçu votre candidature, mais la réponse n’est pas arrivée. Vérifiez avec du réseau avant de renvoyer.',
        );
      }
    } finally {
      if (toujoursLa()) {
        envoiEnCours.current = false;
        setEnvoiRelais(null);
      }
    }
  };

  const ouvrirMonEcole = (siteId: string | null) => {
    if (compte) ecrireEtatOnglet(compte.id, { siteId, rubrique: 'accueil' });
    location.assign('/mon-ecole/');
  };

  if (!port || !pret) {
    return (
      <CadreCompte>
        <p className="text-muted-foreground" role="status">
          Chargement…
        </p>
      </CadreCompte>
    );
  }

  if (!compte) {
    return (
      <CadreCompte>
        <div className="flex flex-col gap-2">
          <p className="m-0 text-xs font-bold tracking-[0.08em] text-muted-foreground uppercase">
            Compte NTanova
          </p>
          <h1>Mon compte</h1>
          <p className="text-muted-foreground">
            L’annuaire reste librement consultable sans compte. Un compte vous permet de retrouver
            vos accès NTanova (espace école, relais) sur cet appareil.
          </p>
          <p className="text-sm">
            <b>Vous avez reçu une invitation de NTanova par courrier ?</b> Connectez-vous, ou créez
            votre compte, avec l’adresse qui l’a reçue : l’invitation s’affichera ici. Déjà connecté
            à NTanova&nbsp;? Retrouvez l’invitation dans Mon compte, dans votre onglet ouvert.
          </p>
        </div>

        {fin && (
          <p className={v2.bandeAttention} role="status">
            {phraseFin[fin]}
          </p>
        )}

        {invitationEnAttente && (
          <div className={cn(v2.bandeAttention, 'flex-col gap-2')} role="status">
            <p>Une invitation d’école attend encore d’être acceptée dans cet onglet.</p>
            <a className={cn(v2.lien, 'w-fit')} href="/mon-ecole/">
              Reprendre mon invitation
            </a>
          </div>
        )}

        <div role="group" aria-label="Choisir une démarche" className="grid grid-cols-2 gap-2">
          <button
            type="button"
            aria-pressed={mode === 'connexion'}
            className={
              mode === 'connexion'
                ? cn(v2.boutonSecondairePetit, 'border-primary bg-primary text-primary-foreground')
                : v2.boutonSecondairePetit
            }
            onClick={() => setMode('connexion')}
          >
            Me connecter
          </button>
          <button
            type="button"
            aria-pressed={mode === 'creation'}
            className={
              mode === 'creation'
                ? cn(v2.boutonSecondairePetit, 'border-primary bg-primary text-primary-foreground')
                : v2.boutonSecondairePetit
            }
            onClick={() => setMode('creation')}
          >
            Créer mon compte
          </button>
        </div>

        <section
          className="flex flex-col gap-3 rounded-xl border border-border bg-card p-4"
          aria-labelledby="compte-entree-titre"
        >
          <h2 id="compte-entree-titre" className="m-0 font-serif text-xl font-bold">
            {mode === 'creation' ? 'Créer mon compte avec Google' : 'Me connecter avec Google'}
          </h2>
          <p className="text-sm text-muted-foreground">
            {mode === 'creation'
              ? 'Votre compte Google crée votre profil NTanova avec votre adresse. Aucun droit d’école ni aucune candidature relais n’est ouvert d’office.'
              : 'Connectez-vous avec le compte Google déjà utilisé sur NTanova pour retrouver votre profil et vos accès.'}
          </p>
          <BoutonGoogle
            session={port.session}
            faux={PUBLIC_ADAPTATEUR === 'faux'}
            surConnexion={surConnexion}
            horsLigne="La connexion demande du réseau."
          />
          <p className="text-center text-[13px] text-muted-foreground">
            Sur un téléphone partagé : votre connexion ne reste que dans cet onglet. Fermez l’onglet
            ou déconnectez-vous en partant.
          </p>
        </section>

        <p className="text-sm">
          <a className={v2.lien} href="/ecoles/">
            Parcourir l’annuaire des écoles sans compte
          </a>
        </p>
      </CadreCompte>
    );
  }

  const sitesActifs = sites ?? [];
  const mandatsLus = mandats ?? [];
  const bloqueEcoles = !enLigne || lectureEcoles !== 'ok';
  const bloqueInvitations = !enLigne || lectureInvitations !== 'ok';
  const enLecture = [lectureCompte, lectureEcoles, lectureInvitations].includes('attente');
  const pannes = (
    [
      ['compte', lectureCompte, 'L’administration et l’espace relais n’ont pas pu être vérifiés.'],
      ['ecoles', lectureEcoles, 'Vos accès d’école n’ont pas pu être lus.'],
      ['invitations', lectureInvitations, 'Vos invitations n’ont pas pu être lues.'],
    ] as const
  ).filter(([, l]) => l === 'erreur' || l === 'hors_ligne');
  const nom = resume?.nom ?? '';
  const editeurNom = (
    <EditeurNom
      port={port}
      nom={nom}
      surEnregistre={(ecrit) => {
        setResume((r) => (r ? { ...r, nom: ecrit } : r));
        setEditionNom(false);
        setNomEnregistre(true);
        requestAnimationFrame(() => boutonModifierNom.current?.focus());
      }}
      fermer={() => {
        setEditionNom(false);
        requestAnimationFrame(() => boutonModifierNom.current?.focus());
      }}
    />
  );
  const modifierNom = () => {
    ouvreurFeuille.current =
      document.activeElement instanceof HTMLElement ? document.activeElement : null;
    setNomEnregistre(false);
    setEditionNom(true);
  };
  const appareil = (
    <section className={v2.carte} aria-labelledby="compte-appareil">
      <h2 id="compte-appareil" className={v2.titreSection}>
        Sur cet appareil
      </h2>
      {lectureInvitations === 'ok' && invitations.length === 0 && mandatsLus.length === 0 && (
        <p className="text-sm">
          Une invitation reçue par courrier s’affiche dans Mon compte quand vous êtes connecté avec
          l’adresse qui l’a reçue. Ce n’est pas la bonne adresse&nbsp;? Changez de compte.
        </p>
      )}
      <p className="text-sm text-muted-foreground">
        « Se déconnecter » ferme Mon compte et Mon école, dans cet onglet et les autres. Sur un
        téléphone partagé, touchez-le en partant : le navigateur peut rouvrir l’onglet connecté.
        L’administration et l’espace relais ont leur propre connexion, qui se ferme depuis ces
        espaces.
      </p>
      <button
        type="button"
        className={cn(v2.boutonSecondaire, 'w-full lg:w-fit')}
        onClick={() => void changerDeCompte()}
      >
        Changer de compte
      </button>
    </section>
  );

  return (
    <CadreCompte large>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h1 className="m-0 text-xs! font-bold tracking-[0.08em] text-muted-foreground uppercase">
          Mon compte
        </h1>
        <button
          type="button"
          className={v2.boutonSecondairePetit}
          onClick={() => void deconnecter()}
        >
          Se déconnecter<span className="sr-only"> de Mon compte et de Mon école</span>
        </button>
      </div>

      {!enLigne && (
        <p className={v2.bandeAttention} role="status">
          Pas de réseau : vos accès ne peuvent pas être vérifiés. Vous pouvez quand même vous
          déconnecter.
        </p>
      )}

      {avis.map((a, i) => (
        <p key={i} className={v2.bandeAttention} role="status">
          {a}
        </p>
      ))}

      {refusee && (
        <p className={v2.bandeAttention} role="status">
          Invitation de {refusee} refusée. NTanova en est informée ; aucun accès n’est ouvert.
        </p>
      )}

      <div className="flex flex-col gap-4 lg:grid lg:grid-cols-[20rem_minmax(0,1fr)] lg:items-start lg:gap-6">
        <div className="flex flex-col gap-4 lg:sticky lg:top-4">
          <section
            aria-label="Identité"
            className="flex items-center gap-4 lg:flex-col lg:items-start lg:gap-3"
          >
            <Rond nom={nom} email={compte.email} />
            <div className="flex min-w-0 flex-col gap-0.5">
              <p
                className="m-0 font-serif text-2xl leading-tight font-bold [overflow-wrap:anywhere] lg:text-[28px]"
                data-nom
              >
                {nom || compte.email || 'Compte NTanova'}
              </p>
              <p className="m-0 text-sm [overflow-wrap:anywhere]" data-compte>
                {compte.email ?? 'sans adresse'}
              </p>
            </div>
          </section>
          <button
            type="button"
            className={cn(v2.boutonSecondaire, 'w-full lg:w-fit')}
            aria-expanded={editionNom}
            disabled={lectureCompte !== 'ok'}
            onClick={modifierNom}
          >
            Modifier mon profil
          </button>
          {nomEnregistre && (
            <p className={v2.bandeSucces} role="status">
              Nom enregistré.
            </p>
          )}
          {large && appareil}
        </div>

        <div className="flex flex-col gap-4">
          <section className={v2.carte} aria-labelledby="compte-espaces">
            <h2
              id="compte-espaces"
              ref={titreEspaces}
              tabIndex={-1}
              className={cn(v2.titreSection, 'outline-none')}
            >
              Mes espaces
            </h2>
            {acceptee && (
              <p className={v2.bandeSucces} role="status">
                Invitation acceptée : votre accès à {acceptee} est ouvert.
              </p>
            )}
            {enLecture && (
              <p className="text-sm text-muted-foreground" role="status">
                Lecture de vos accès…
              </p>
            )}
            <ul className="m-0 flex list-none flex-col gap-2 p-0">
              {/* L'administration et le relais d'abord : le lien admin tient au premier écran (lot A). */}
              {resume?.admin && (
                <li>
                  <LienEspace
                    href="/admin/"
                    titre="Ouvrir l’administration"
                    detail="Double vérification à l’entrée"
                    surClic={() => noterCompteChoisi(compte)}
                  />
                </li>
              )}
              {resume?.relais === 'actif' && (
                <li>
                  <LienEspace
                    href="/relais/"
                    titre="Ouvrir l’espace relais"
                    detail="Relais actif"
                    surClic={() => noterCompteChoisi(compte)}
                  />
                </li>
              )}

              {invitations.map((i) => (
                <li key={i.id}>
                  <UneInvitation
                    entete
                    port={port}
                    invitation={i}
                    bloque={bloqueInvitations}
                    surAcceptee={() => {
                      setAcceptee(i.etablissement);
                      setRefusee(null);
                      setInvitations((x) => x.filter((y) => y.id !== i.id));
                      // Le bouton « Accepter » disparaît : le focus va à l'entrée ouverte, une fois relue.
                      const avant = new Set(sitesActifs.map((s) => s.siteId));
                      void relire().then(() =>
                        setFocusApresAcceptation({
                          etablissementId: i.etablissementId,
                          siteId: i.siteId,
                          avant,
                        }),
                      );
                    }}
                    surRefusee={() => {
                      setAcceptee(null);
                      setRefusee(i.etablissement);
                      setInvitations((x) => x.filter((y) => y.id !== i.id));
                      void relire();
                    }}
                  />
                </li>
              ))}

              {sitesActifs.map((s) => (
                <li key={s.siteId}>
                  <LienEspace
                    titre={nomDuSite(s)}
                    detail={`Mon école${roleDuSite(s, mandatsLus)}`}
                    desactive={bloqueEcoles}
                    surClic={() => ouvrirMonEcole(s.siteId)}
                    refBouton={(b) => {
                      if (b) boutonsSites.current.set(s.siteId, b);
                      else boutonsSites.current.delete(s.siteId);
                    }}
                  />
                </li>
              ))}
              {sitesActifs.length === 0 &&
                mandatsLus.length > 0 &&
                ecolesDesMandats(mandatsLus).map((ecole) => (
                  <li key={ecole.etablissementId} className={cn(v2.motifPile, 'text-sm')}>
                    <b className="[overflow-wrap:anywhere]">{ecole.etablissement}</b>
                    <span>
                      {ecole.mandats.some((m) => m.statut === 'suspendu')
                        ? 'Accès suspendu par NTanova : rien n’est possible tant qu’il n’est pas rétabli.'
                        : 'Aucun site ouvert pour le moment.'}
                    </span>
                  </li>
                ))}

              {resume?.relais === 'en_attente' && (
                <li className={cn(v2.motifPile, 'text-sm')} role="status">
                  {candidatureConfirmee ? (
                    <>
                      <b>Candidature envoyée</b>
                      <span>
                        NTanova vous contacte pour la formation, puis active votre accès relais.
                      </span>
                    </>
                  ) : (
                    <>
                      <b>Accès relais en attente</b>
                      <span>
                        Votre accès relais attend l’activation de NTanova. Vous ne l’avez pas
                        demandé&nbsp;? Écrivez à NTanova.
                      </span>
                    </>
                  )}
                  <a className={v2.lien} href="/guide-relais/">
                    Lire le guide du relais
                  </a>
                </li>
              )}
              {resume?.relais === 'suspendu' && (
                <li className={cn(v2.motifPile, 'text-sm')}>
                  <b>Accès relais suspendu</b>
                  <span>
                    NTanova a suspendu votre accès relais. Écrivez à NTanova pour en savoir plus.
                  </span>
                  <a className={v2.lien} href="/contact/">
                    Écrire à NTanova
                  </a>
                </li>
              )}

              {resume !== null && resume.relais === null && (
                <li className="flex flex-col gap-2">
                  <button
                    type="button"
                    aria-expanded={devenirOuvert}
                    aria-controls="compte-devenir-relais"
                    className={classeEspace}
                    onClick={() => setDevenirOuvert((x) => !x)}
                  >
                    <span className="flex min-w-0 flex-1 flex-col">
                      <b className="text-[17px]">Devenir relais NTanova</b>
                    </span>
                    <span aria-hidden="true">{devenirOuvert ? '−' : '+'}</span>
                  </button>
                  {devenirOuvert && (
                    <div id="compte-devenir-relais" className={cn(v2.motifPile, 'text-sm')}>
                      <p>
                        Vous allez à la rencontre des écoles pour relever leurs informations.
                        NTanova vous forme avant d’activer votre accès et relit les fiches avant
                        publication.
                      </p>
                      <a className={v2.lien} href="/guide-relais/">
                        Lire le guide du relais
                      </a>
                      <button
                        type="button"
                        className={cn(v2.bouton, 'w-full')}
                        disabled={envoiRelais !== null || !enLigne}
                        onClick={() => void envoyerCandidature()}
                      >
                        {envoiRelais === 'envoi'
                          ? 'Envoi de la candidature…'
                          : envoiRelais === 'verification'
                            ? 'Envoi à vérifier…'
                            : 'Envoyer ma candidature'}
                      </button>
                      {erreurRelais && (
                        <p className="text-sm font-bold text-destructive" role="alert">
                          {erreurRelais}
                        </p>
                      )}
                      <p className="text-xs text-muted-foreground">
                        Rien ne part avant ce bouton. Votre compte reste un compte simple tant que
                        NTanova n’a pas activé votre accès.
                      </p>
                    </div>
                  )}
                </li>
              )}

              {lectureEcoles === 'ok' && mandatsLus.length === 0 && invitations.length === 0 && (
                <li>
                  <LienEspace
                    href={aide}
                    titre="Demander un accès pour une école"
                    detail="NTanova vérifie auprès de la direction, puis vous invite."
                  />
                </li>
              )}

              <li>
                <LienEspace href="/ecoles/" titre="Parcourir l’annuaire des écoles" />
              </li>
            </ul>

            {pannes.map(([rubrique, lecture, phrase]) => (
              <div
                key={rubrique}
                className={cn(v2.bandeAttention, 'flex-col items-start gap-1')}
                role="status"
              >
                <p>{lecture === 'hors_ligne' ? `Pas de réseau. ${phrase}` : phrase}</p>
                <button
                  type="button"
                  className={v2.lien}
                  disabled={!enLigne}
                  onClick={() => void relire()}
                >
                  Réessayer
                </button>
              </div>
            ))}
          </section>

          {invitationEnAttente && (
            <div className={cn(v2.bandeAttention, 'flex-col gap-2')} role="status">
              <p>Une invitation d’école attend encore d’être acceptée dans cet onglet.</p>
              <a className={cn(v2.lien, 'w-fit')} href="/mon-ecole/">
                Reprendre mon invitation dans Mon école
              </a>
            </div>
          )}

          <ResumeProfil
            lu={lectureCompte === 'ok'}
            nom={nom}
            email={compte.email}
            creeLe={resume?.creeLe ?? null}
            surModifier={modifierNom}
            editeur={large && editionNom ? editeurNom : null}
            boutonModifier={boutonModifierNom}
          />

          {mandatsLus.length > 0 && (
            <section className={v2.carte} aria-labelledby="compte-ecoles">
              <h2 id="compte-ecoles" className={v2.titreSection}>
                Mes écoles
              </h2>
              <ul className="m-0 flex list-none flex-col gap-4 p-0">
                {ecolesDesMandats(mandatsLus).map((ecole) => (
                  <li
                    key={ecole.etablissementId}
                    className="flex flex-col gap-2 border-b border-border pb-4 last:border-b-0 last:pb-0"
                  >
                    <b className="text-[17px] [overflow-wrap:anywhere]">{ecole.etablissement}</b>
                    <ul className="m-0 flex list-none flex-col gap-1 p-0 text-sm">
                      {ecole.mandats.map((m) => (
                        <li key={m.id} className="flex flex-wrap items-center gap-2">
                          <span className="[overflow-wrap:anywhere]">
                            {m.site ? siteEnMots(m.site) : 'Tout l’établissement'}
                          </span>
                          <span className={v2.pastilleNeutre}>{libelleRoleEcole[m.role]}</span>
                          {m.statut === 'suspendu' && (
                            <span className={v2.pastilleAttention}>Suspendu par NTanova</span>
                          )}
                        </li>
                      ))}
                    </ul>
                    <QuitterEcole
                      port={port}
                      ecole={ecole}
                      bloque={bloqueEcoles}
                      surParti={(depart) => {
                        // Dit une fois : la relecture ne le redit pas comme un accès « qui a pris fin ».
                        const restants = (mandatsVus.current ?? []).filter(
                          (m) => m.etablissementId !== ecole.etablissementId,
                        );
                        mandatsVus.current = restants;
                        setMandats(restants);
                        setSites(
                          (x) => x?.filter((y) => y.etablissementId !== ecole.etablissementId) ?? x,
                        );
                        setAvis((x) => [
                          ...x,
                          `Vous avez quitté ${depart.etablissement || ecole.etablissement}. Votre compte NTanova et vos autres écoles restent disponibles.`,
                        ]);
                        void relire();
                      }}
                      surPlusDAcces={() => void relire()}
                    />
                  </li>
                ))}
              </ul>
            </section>
          )}

          {!large && appareil}
        </div>
      </div>

      {!large && (
        <FeuilleNom
          ouverte={editionNom}
          fermer={() => setEditionNom(false)}
          retour={ouvreurFeuille}
          port={port}
          nom={nom}
          surEnregistre={(ecrit) => {
            setResume((r) => (r ? { ...r, nom: ecrit } : r));
            setEditionNom(false);
            setNomEnregistre(true);
          }}
        />
      )}
    </CadreCompte>
  );
}

/**
 * Le cadre de « Mon compte » : la page est servie dans le gabarit public (`PagePublique`), son en-tête vert et ses trois
 * entrées restent en place (lot E). Ce cadre ne pose donc ni en-tête ni `main` : seulement la largeur de lecture.
 */
function CadreCompte({ children, large = false }: { children: ReactNode; large?: boolean }) {
  return (
    <div
      className={cn(
        'mx-auto flex w-full flex-col gap-4 px-4 py-6 font-sans text-foreground [&_h1]:m-0 [&_h1]:font-serif [&_h1]:text-[28px] [&_h1]:leading-tight [&_p]:m-0',
        large ? 'max-w-[36rem] lg:max-w-[64rem] lg:py-8' : 'max-w-[36rem]',
      )}
    >
      {children}
    </div>
  );
}

const classeEspace =
  'flex min-h-14 w-full cursor-pointer items-center gap-3 rounded-lg border border-border bg-background px-3 py-2 text-left font-sans text-foreground no-underline outline-none focus-visible:ring-[3px] focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-60';

const nomDuSite = (s: SiteProposable) =>
  s.site ? `${s.etablissement} · ${nomCourtDuSite(s.site)}` : s.etablissement;

/** Le rôle qui ouvre ce site (un mandat du site, sinon de l'établissement), à lire après « Mon école ». */
const roleDuSite = (s: SiteProposable, mandats: readonly MandatEcole[]) => {
  const m =
    mandats.find((x) => x.statut === 'actif' && x.siteId === s.siteId) ??
    mandats.find(
      (x) => x.statut === 'actif' && x.siteId === null && x.etablissementId === s.etablissementId,
    );
  return m ? ` · ${libelleRoleEcole[m.role]}` : '';
};

/**
 * Une destination de « Mes espaces » : un lien (ou un bouton, quand l'onglet doit d'abord noter le site choisi). Le nom
 * accessible est le titre ; le détail lui est rattaché par `aria-describedby`.
 */
function LienEspace({
  href,
  titre,
  detail,
  desactive,
  surClic,
  refBouton,
}: {
  href?: string;
  titre: string;
  detail?: string;
  desactive?: boolean;
  surClic?: () => void;
  refBouton?: (b: HTMLButtonElement | null) => void;
}) {
  const id = useId();
  const contenu = (
    <>
      <span className="flex min-w-0 flex-1 flex-col gap-0.5">
        <b className="text-[17px] [overflow-wrap:anywhere]">{titre}</b>
        {detail && (
          <span id={id} className="text-sm text-muted-foreground [overflow-wrap:anywhere]">
            {detail}
          </span>
        )}
      </span>
      <span aria-hidden="true">→</span>
    </>
  );
  return href ? (
    <a
      href={href}
      className={classeEspace}
      aria-describedby={detail ? id : undefined}
      onClick={surClic}
    >
      {contenu}
    </a>
  ) : (
    <button
      ref={refBouton}
      type="button"
      className={classeEspace}
      aria-describedby={detail ? id : undefined}
      disabled={desactive}
      onClick={surClic}
    >
      {contenu}
    </button>
  );
}
