/**
 * L'écran « Mon compte » (`/mon-compte/`, Hall d'Accueil + Passeport NTanova ; session unique, 08/12/2026) :
 * - une colonne unique aérée (`max-w-[52.5rem]`, 840 px) dans le gabarit public (`PagePublique.astro`) ;
 * - 1. Carte Passeport blanche : initiales sur fond ambre pâle, nom en serif (`h1`), adresse + pilule « Copier »,
 *      bouton « Mon profil & sécurité » (tiroir latéral `Sheet`) et « Se déconnecter » (hors ligne compris) ;
 * - 2. Invitations en attente : bandeau ambre prioritaire en haut dès qu'une invitation arrive ;
 * - 3. Mes écoles : une seule carte structurée par établissement (badges de rôle vert pâle, campus cliquables avec
 *      repère « Nom du site à préciser » si sans libellé, menu discret « ⋯ » → modale « Quitter cette école ») ;
 *      ou état vierge « Votre compte NTanova est prêt » (encart sable « Recevoir un accès » + 2 cartes d'orientation) ;
 * - 4. Équipe NTanova (invisible pour les comptes simples) : grandes tuiles vert forêt pour l'Administration et
 *      l'Espace relais (ou statut relais en attente/suspendu) ;
 * - 5. Contribuer sur le terrain (`Devenir relais NTanova` si non relais) et ligne de pied compacte (Google, date,
 *      Confidentialité, Changer de compte, Appareil partagé).
 * - Trois lectures indépendantes (compte, écoles, invitations) : une panne ne masque que sa rubrique, avec « Réessayer ».
 */
import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import {
  ErreurDepart,
  changementsDesMandats,
  ecolesDesMandats,
  initiales,
  libelleRoleEcole,
  nomCourtDuSite,
  nomHumainDuSite,
  perimetreDuMandat,
  siteEnMots,
  type EcoleDesMandats,
  type InvitationRecue,
  type MandatEcole,
  type PortEspaceEcole,
  type ResumeCompte,
  siteOuvertParLInvitation,
} from '../../modele/espace-ecole';
import { dateLongue } from '../../modele/pointe-noire';
import { LIEN_CONFIDENTIALITE } from '../../modele/pages-de-confiance';
import type { SiteProposable } from '../../modele/vitrine-ecole';
import { ErreurReseau, type Utilisateur } from '../../modele/ports';
import { ecouterSession } from '../../modele/session-canal';
import { obtenirEspaceEcole } from '../../infra/index';
import { BoutonGoogle, useEnLigne } from '../commun/BoutonGoogle';
import { UneInvitation } from './InvitationsRecues';
import { EditeurNom } from './Profil';
import {
  ecrireEtatOnglet,
  effacerEtatOnglet,
  effacerInvitationOnglet,
  lireInvitationOnglet,
} from './session-onglet';
import { Dialog, DialogContent, DialogTitle } from '@/ui/shadcn/dialog';
import { Sheet, SheetContent, SheetTitle } from '@/ui/shadcn/sheet';
import {
  IconeAjouter,
  IconeBouclier,
  IconeCopier,
  IconeDeconnexion,
  IconeEcole,
  IconeFait,
  IconeFermer,
  IconeHorsLigne,
  IconeMissions,
  IconeMoins,
  IconeOuvrir,
  IconePoints,
} from '@/ui/shadcn/icones';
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

interface EcoleGroupee {
  etablissementId: string;
  etablissement: string;
  ecoleMandats: EcoleDesMandats | null;
  sites: SiteProposable[];
}

/** Regroupe mandats et sites actifs en une seule carte par établissement, sans doublon. */
function grouperEcoles(
  mandats: readonly MandatEcole[],
  sites: readonly SiteProposable[],
): EcoleGroupee[] {
  const parId = new Map<string, EcoleGroupee>();
  for (const ecole of ecolesDesMandats(mandats)) {
    parId.set(ecole.etablissementId, {
      etablissementId: ecole.etablissementId,
      etablissement: ecole.etablissement,
      ecoleMandats: ecole,
      sites: [],
    });
  }
  for (const s of sites) {
    const existant = parId.get(s.etablissementId);
    if (existant) {
      existant.sites.push(s);
    } else {
      parId.set(s.etablissementId, {
        etablissementId: s.etablissementId,
        etablissement: s.etablissement,
        ecoleMandats: null,
        sites: [s],
      });
    }
  }
  return [...parId.values()];
}

/** Résume la portée d'une école (« Tout l'établissement » ou nombre de sites). */
function resumePorteeEcole(ecole: EcoleDesMandats | null, nbSites: number): string | null {
  if (ecole?.mandats.some((m) => m.siteId === null)) return 'Tout l’établissement';
  if (nbSites === 1) return '1 site';
  if (nbSites > 1) return `${nbSites} sites`;
  return null;
}

/** Copie de secours quand l'API Clipboard échoue (permission ou contexte restreint), sans perdre le focus. */
function copierDeSecours(texte: string): boolean {
  const focusAvant = document.activeElement instanceof HTMLElement ? document.activeElement : null;
  const champ = document.createElement('textarea');
  champ.value = texte;
  champ.setAttribute('readonly', '');
  champ.style.position = 'fixed';
  champ.style.top = '0';
  champ.style.opacity = '0';
  document.body.append(champ);
  champ.select();
  try {
    return document.execCommand('copy');
  } catch {
    return false;
  } finally {
    champ.remove();
    focusAvant?.focus({ preventScroll: true });
  }
}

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
  const [menuEcoleOuvert, setMenuEcoleOuvert] = useState<string | null>(null);
  const [ecoleAQuitter, setEcoleAQuitter] = useState<EcoleDesMandats | null>(null);
  const [tiroirOuvert, setTiroirOuvert] = useState(false);
  const [editionNom, setEditionNom] = useState(false);
  const [nomEnregistre, setNomEnregistre] = useState(false);
  const boutonModifierNom = useRef<HTMLButtonElement>(null);
  const ouvreurTiroir = useRef<HTMLElement | null>(null);
  const enLigne = useEnLigne();
  const mandatsVus = useRef<MandatEcole[] | null>(null);
  const finRef = useRef<Fin>(null);
  /** Après « Accepter » : le site qui vient d'apparaître prend le focus, sinon le titre « Mes écoles ». */
  const [focusApresAcceptation, setFocusApresAcceptation] = useState<{
    etablissementId: string;
    siteId: string | null;
    avant: ReadonlySet<string>;
  } | null>(null);
  const titreEcoles = useRef<HTMLHeadingElement>(null);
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
      setAvis([]);
      setInvitationEnAttente(false);
      setAcceptee(null);
      setRefusee(null);
      setMenuEcoleOuvert(null);
      setEcoleAQuitter(null);
      setTiroirOuvert(false);
      setEditionNom(false);
      setNomEnregistre(false);
      finRef.current = raison;
      setFin(raison);
    },
    [port],
  );

  // Chaque rubrique se lit seule et s'affiche dès sa réponse : une lecture lente des invitations ne retient pas
  // l'administration ni les écoles. Une relecture demandée pendant qu'une autre est en vol la rejoue juste après.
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
    finRef.current = null;
    setFin(null);
    setInvitationEnAttente(Boolean(lireInvitationOnglet()));
    void relire();
  }, [port, relire]);

  const deconnecter = useCallback(async () => {
    if (!port) return;
    await port.session.deconnecter();
    vider('deconnexion', false);
  }, [port, vider]);

  useEffect(() => port?.surFinDeSession(() => vider('expiree')), [port, vider]);

  useEffect(() => {
    if (!port) return;
    return ecouterSession((ev) => {
      const moi = port.compte();
      if (ev.type === 'fin') {
        if (moi) vider('autre_onglet');
      } else if (moi && ev.compte !== moi.id) {
        vider('ailleurs');
      } else if (!moi && finRef.current === null) {
        void port.restaurer().then((r) => {
          if (!r) return;
          setCompte(r);
          finRef.current = null;
          setFin(null);
          setInvitationEnAttente(Boolean(lireInvitationOnglet()));
          void relireAvecPort(port);
        });
      }
    });
  }, [port, vider, relireAvecPort]);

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

  // Ferme un menu contextuel d'école au clic dehors ou sur Échap.
  useEffect(() => {
    if (!menuEcoleOuvert) return;
    const dehors = (ev: PointerEvent) => {
      if (
        ev.target instanceof Element &&
        ev.target.closest(`[data-menu-ecole="${menuEcoleOuvert}"]`)
      ) {
        return;
      }
      setMenuEcoleOuvert(null);
    };
    const echap = (ev: KeyboardEvent) => {
      if (ev.key === 'Escape') setMenuEcoleOuvert(null);
    };
    document.addEventListener('pointerdown', dehors);
    document.addEventListener('keydown', echap);
    return () => {
      document.removeEventListener('pointerdown', dehors);
      document.removeEventListener('keydown', echap);
    };
  }, [menuEcoleOuvert]);

  // Après « Accepter », la relecture faite : le site qui vient d'apparaître prend le focus, sinon le titre « Mes écoles ».
  const focusTraite = useRef<typeof focusApresAcceptation>(null);
  useEffect(() => {
    const demande = focusApresAcceptation;
    if (!demande || focusTraite.current === demande) return;
    focusTraite.current = demande;
    const siteId = siteOuvertParLInvitation(sites ?? [], demande.avant, demande);
    const bouton = siteId ? boutonsSites.current.get(siteId) : undefined;
    (bouton ?? titreEcoles.current)?.focus();
  }, [focusApresAcceptation, sites]);

  const changerDeCompte = useCallback(async () => {
    if (!port) return;
    const fermeture = port.session.deconnecter();
    vider(null, false);
    setMode('connexion');
    await fermeture;
  }, [port, vider]);

  // « Envoyer ma candidature » : le seul geste qui crée une candidature relais. Un double appui n'envoie qu'une fois.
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

  const ouvrirTiroir = (avecEditionNom = false) => {
    ouvreurTiroir.current =
      document.activeElement instanceof HTMLElement ? document.activeElement : null;
    setNomEnregistre(false);
    setEditionNom(avecEditionNom);
    setTiroirOuvert(true);
  };

  const fermerTiroir = () => {
    setTiroirOuvert(false);
    setEditionNom(false);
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
      <CadreCompte etroit>
        <div className="flex flex-col gap-2">
          <p className={v2.surtitre}>Compte NTanova</p>
          <h1>Mon compte</h1>
          <p className="text-muted-foreground">
            Un seul compte pour retrouver vos écoles, vos invitations ou votre espace relais.
            L’annuaire reste librement consultable sans compte.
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

        <div
          role="group"
          aria-label="Choisir une démarche"
          className="grid grid-cols-2 gap-1 rounded-xl border border-border bg-muted p-1"
        >
          <button
            type="button"
            aria-pressed={mode === 'connexion'}
            className={cn(
              'min-h-11 cursor-pointer rounded-lg border-0 px-3 font-sans text-sm font-bold transition-colors outline-none focus-visible:ring-[3px] focus-visible:ring-ring',
              mode === 'connexion'
                ? 'bg-card text-foreground shadow-xs'
                : 'bg-transparent text-muted-foreground hover:text-foreground',
            )}
            onClick={() => setMode('connexion')}
          >
            Me connecter
          </button>
          <button
            type="button"
            aria-pressed={mode === 'creation'}
            className={cn(
              'min-h-11 cursor-pointer rounded-lg border-0 px-3 font-sans text-sm font-bold transition-colors outline-none focus-visible:ring-[3px] focus-visible:ring-ring',
              mode === 'creation'
                ? 'bg-card text-foreground shadow-xs'
                : 'bg-transparent text-muted-foreground hover:text-foreground',
            )}
            onClick={() => setMode('creation')}
          >
            Créer mon compte
          </button>
        </div>

        <section
          className="flex flex-col gap-3.5 rounded-2xl border border-border bg-card p-6 shadow-xs"
          aria-labelledby="compte-entree-titre"
        >
          <h2 id="compte-entree-titre" className="m-0 font-serif text-xl font-bold">
            {mode === 'creation' ? 'Créer mon compte avec Google' : 'Me connecter avec Google'}
          </h2>
          <p className="text-sm text-muted-foreground">
            {mode === 'creation'
              ? 'Votre compte Google crée votre profil NTanova avec votre adresse. Aucun droit d’école ni aucune candidature relais n’est ouvert d’office.'
              : 'Connectez-vous avec l’adresse Google déjà utilisée sur NTanova ou celle qui a reçu votre invitation.'}
          </p>
          <BoutonGoogle
            session={port.session}
            faux={PUBLIC_ADAPTATEUR === 'faux'}
            surConnexion={surConnexion}
            horsLigne="La connexion demande du réseau."
          />
          <p className="text-center text-xs text-muted-foreground">
            Votre connexion reste active sur cet appareil. Sur un téléphone partagé,
            déconnectez-vous en partant.
          </p>
        </section>

        <p className="text-sm text-muted-foreground">
          Vous cherchez un établissement&nbsp;?{' '}
          <a className={v2.lien} href="/ecoles/">
            Parcourir l’annuaire des écoles sans compte
          </a>
        </p>
      </CadreCompte>
    );
  }

  const sitesActifs = sites ?? [];
  const mandatsLus = mandats ?? [];
  const ecolesGroupees = grouperEcoles(mandatsLus, sitesActifs);
  const bloqueEcoles = !enLigne || lectureEcoles !== 'ok';
  const bloqueInvitations = !enLigne || lectureInvitations !== 'ok';
  const panneCompte = lectureCompte === 'erreur' || lectureCompte === 'hors_ligne';
  const panneEcoles = lectureEcoles === 'erreur' || lectureEcoles === 'hors_ligne';
  const panneInvitations = lectureInvitations === 'erreur' || lectureInvitations === 'hors_ligne';
  const enLectureEcoles = lectureEcoles === 'attente' || lectureInvitations === 'attente';
  const estEquipe = Boolean(resume?.admin) || (resume !== null && resume.relais !== null);
  const afficherEquipe = estEquipe || panneCompte;
  const afficherInvitations = invitations.length > 0 || panneInvitations;
  const compteVierge =
    lectureEcoles === 'ok' && ecolesGroupees.length === 0 && invitations.length === 0 && !estEquipe;
  const nom = resume?.nom ?? '';

  return (
    <CadreCompte>
      {/* 1. Bandeau Passeport NTanova : identité, adresse copiable, tiroir Profil & sécurité, déconnexion */}
      <section
        aria-label="Identité"
        className="flex flex-col gap-4 rounded-2xl border border-border bg-card p-5 shadow-xs sm:flex-row sm:items-center sm:justify-between sm:gap-6 sm:px-7 sm:py-6"
      >
        <div className="flex min-w-0 items-center gap-4">
          <span
            aria-hidden="true"
            data-initiales
            className="flex size-14 shrink-0 items-center justify-center rounded-full border-2 border-jaune bg-attention font-serif text-xl font-bold text-primary-strong select-none sm:size-[60px] sm:text-2xl"
          >
            {initiales(nom, compte.email)}
          </span>
          <div className="flex min-w-0 flex-1 flex-col gap-1">
            <h1
              className="m-0 font-serif text-[24px] leading-tight font-bold text-foreground [overflow-wrap:anywhere] sm:text-[28px]"
              data-nom
              data-nom-affiche
            >
              {nom || compte.email || 'Compte NTanova'}
            </h1>
            <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
              <span className="text-sm text-muted-foreground [overflow-wrap:anywhere]" data-compte>
                {compte.email ?? 'sans adresse'}
              </span>
              {compte.email && <BoutonCopierAdresse email={compte.email} variante="pilule" />}
            </div>
          </div>
        </div>

        <div className="flex flex-wrap items-center gap-2 border-t border-border pt-3.5 sm:shrink-0 sm:border-t-0 sm:pt-0">
          <button
            type="button"
            className={cn(v2.boutonSecondairePetit, 'min-h-11 px-4')}
            onClick={() => ouvrirTiroir(false)}
          >
            Mon profil &amp; sécurité
          </button>
          <button
            type="button"
            className="inline-flex min-h-11 cursor-pointer items-center gap-1.5 rounded-lg border-0 bg-transparent px-3 font-sans text-sm font-bold text-muted-foreground transition-colors outline-none hover:bg-muted hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring"
            onClick={() => void deconnecter()}
          >
            <IconeDeconnexion className="size-4 shrink-0 sm:hidden" aria-hidden />
            <span>
              Se déconnecter<span className="sr-only"> de NTanova sur cet appareil</span>
            </span>
          </button>
        </div>
      </section>

      {nomEnregistre && (
        <p className={v2.bandeSucces} role="status">
          Nom enregistré.
        </p>
      )}

      {/* Alertes système transversales */}
      {!enLigne && (
        <p className={cn(v2.bandeAttention, 'items-center')} role="status">
          <IconeHorsLigne className="size-4 shrink-0" aria-hidden />
          <span>
            Pas de réseau : vos accès ne peuvent pas être vérifiés. Vous pouvez quand même vous
            déconnecter.
          </span>
        </p>
      )}

      {invitationEnAttente && (
        <div className={cn(v2.bandeAttention, 'flex-col gap-2')} role="status">
          <p>Une invitation d’école attend encore d’être acceptée dans cet onglet.</p>
          <a className={cn(v2.lien, 'w-fit')} href="/mon-ecole/">
            Reprendre mon invitation dans Mon école
          </a>
        </div>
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

      {/* 2. Zone prioritaire : Invitations en attente */}
      {afficherInvitations && (
        <section className="flex flex-col gap-3.5" aria-labelledby="compte-invitations">
          <div className="flex items-baseline justify-between gap-3">
            <h2 id="compte-invitations" className="m-0 font-serif text-[22px] font-bold">
              Invitations en attente
            </h2>
            {invitations.length > 0 && (
              <span className="text-sm text-muted-foreground">{invitations.length} à valider</span>
            )}
          </div>
          {invitations.length > 0 && (
            <ul className="m-0 flex list-none flex-col gap-3 p-0">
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
            </ul>
          )}
          {panneInvitations && (
            <BandeauPanne
              horsLigne={lectureInvitations === 'hors_ligne'}
              phrase="Vos invitations n’ont pas pu être lues."
              enLigne={enLigne}
              surReessayer={() => void relire()}
            />
          )}
        </section>
      )}

      {/* 3. État vierge chaleureux & orientant (0 école, 0 invitation, non équipe) */}
      {compteVierge && (
        <section className="flex flex-col gap-4" aria-labelledby="compte-ecoles">
          <div className="flex flex-col gap-5 rounded-2xl border border-border bg-card p-6 shadow-xs sm:p-7">
            <div className="flex flex-col gap-2">
              <h2
                id="compte-ecoles"
                ref={titreEcoles}
                tabIndex={-1}
                className="m-0 font-serif text-2xl leading-tight font-bold outline-none"
              >
                Votre compte NTanova est prêt
              </h2>
              <p className="max-w-[36rem] text-[15px] text-muted-foreground">
                Dès qu’une école ou l’équipe NTanova vous ouvre un accès, il apparaîtra
                automatiquement ici.
              </p>
            </div>

            {compte.email && (
              <div className="flex flex-col gap-3 rounded-xl border border-border bg-muted p-4 sm:flex-row sm:items-center sm:justify-between sm:p-5">
                <div className="flex min-w-0 flex-col gap-1">
                  <span className="text-xs font-bold tracking-[0.06em] text-primary-strong uppercase">
                    Recevoir un accès
                  </span>
                  <span className="text-[15px] font-bold text-foreground [overflow-wrap:anywhere]">
                    {compte.email}
                  </span>
                  <span className="text-xs text-muted-foreground">
                    Communiquez cette adresse à votre école ou à NTanova pour être invité.
                  </span>
                </div>
                <BoutonCopierAdresse email={compte.email} variante="primaire" />
              </div>
            )}
          </div>

          <div className="grid grid-cols-1 gap-3.5 sm:grid-cols-2">
            <a
              href={aide}
              className="group flex flex-col justify-between gap-4 rounded-2xl border border-border bg-card p-5 text-left text-foreground no-underline shadow-xs transition-all outline-none hover:-translate-y-0.5 hover:border-primary focus-visible:ring-[3px] focus-visible:ring-ring"
            >
              <div className="flex flex-col gap-1.5">
                <span className="font-serif text-lg font-bold">
                  Demander un accès pour une école
                </span>
                <span className="text-sm text-muted-foreground">
                  NTanova vérifie auprès de la direction, puis vous invite.
                </span>
              </div>
              <span className="inline-flex items-center gap-1 text-sm font-bold text-primary transition-transform group-hover:translate-x-0.5">
                <span>Commencer</span>
                <IconeOuvrir className="size-4" aria-hidden />
              </span>
            </a>

            <a
              href="/ecoles/"
              className="group flex flex-col justify-between gap-4 rounded-2xl border border-border bg-card p-5 text-left text-foreground no-underline shadow-xs transition-all outline-none hover:-translate-y-0.5 hover:border-primary focus-visible:ring-[3px] focus-visible:ring-ring"
            >
              <div className="flex flex-col gap-1.5">
                <span className="font-serif text-lg font-bold">
                  Parcourir l’annuaire des écoles
                </span>
                <span className="text-sm text-muted-foreground">
                  Explorer les écoles du Congo-Brazzaville par ville et niveau.
                </span>
              </div>
              <span className="inline-flex items-center gap-1 text-sm font-bold text-primary transition-transform group-hover:translate-x-0.5">
                <span>Parcourir</span>
                <IconeOuvrir className="size-4" aria-hidden />
              </span>
            </a>
          </div>
        </section>
      )}

      {/* 4. Mes écoles — une carte structurée par établissement (fin du doublon Espaces / Écoles) */}
      {!compteVierge &&
        (ecolesGroupees.length > 0 || enLectureEcoles || panneEcoles || acceptee) && (
          <section className="flex flex-col gap-3.5" aria-labelledby="compte-ecoles">
            <div className="flex items-baseline justify-between gap-3">
              <h2
                id="compte-ecoles"
                ref={titreEcoles}
                tabIndex={-1}
                className="m-0 font-serif text-[22px] font-bold outline-none"
              >
                Mes écoles
              </h2>
              {enLectureEcoles ? (
                <span className="text-sm text-muted-foreground" role="status">
                  Lecture de vos accès…
                </span>
              ) : (
                ecolesGroupees.length > 0 && (
                  <span className="text-sm text-muted-foreground">
                    {ecolesGroupees.length} établissement{ecolesGroupees.length > 1 ? 's' : ''}
                  </span>
                )
              )}
            </div>

            {acceptee && (
              <p className={v2.bandeSucces} role="status">
                Invitation acceptée : votre accès à {acceptee} est ouvert.
              </p>
            )}

            {ecolesGroupees.length > 0 && (
              <ul className="m-0 flex list-none flex-col gap-4 p-0">
                {ecolesGroupees.map((groupe) => {
                  const rolesUniques = groupe.ecoleMandats
                    ? [...new Set(groupe.ecoleMandats.mandats.map((m) => m.role))]
                    : [];
                  const aSuspendu = Boolean(
                    groupe.ecoleMandats?.mandats.some((m) => m.statut === 'suspendu'),
                  );
                  const portee = resumePorteeEcole(groupe.ecoleMandats, groupe.sites.length);
                  const menuOuvert = menuEcoleOuvert === groupe.etablissementId;

                  return (
                    <li
                      key={groupe.etablissementId}
                      className="rounded-2xl border border-border bg-card shadow-xs"
                    >
                      <div className="flex items-start justify-between gap-3 border-b border-border px-5 py-5 sm:px-6">
                        <div className="flex min-w-0 items-start gap-3.5">
                          <span
                            aria-hidden="true"
                            className="mt-0.5 flex size-10 shrink-0 items-center justify-center rounded-xl bg-succes text-succes-foreground"
                          >
                            <IconeEcole className="size-5" />
                          </span>
                          <div className="flex min-w-0 flex-col gap-1.5">
                            <h3 className="m-0 font-serif text-xl leading-snug font-bold text-foreground [overflow-wrap:anywhere]">
                              {groupe.etablissement}
                            </h3>
                            <div className="flex flex-wrap items-center gap-2">
                              {rolesUniques.map((r) => (
                                <span key={r} className={v2.pastilleSucces}>
                                  {libelleRoleEcole[r]}
                                </span>
                              ))}
                              {portee && (
                                <span className="text-xs text-muted-foreground">{portee}</span>
                              )}
                              {aSuspendu && (
                                <span className={v2.pastilleAttention}>Suspendu par NTanova</span>
                              )}
                            </div>
                          </div>
                        </div>

                        {groupe.ecoleMandats && (
                          <div
                            className="relative shrink-0"
                            data-menu-ecole={groupe.etablissementId}
                          >
                            <button
                              type="button"
                              aria-label={`Options pour ${groupe.etablissement}`}
                              aria-expanded={menuOuvert}
                              aria-haspopup="menu"
                              className={cn(
                                'flex size-11 cursor-pointer items-center justify-center rounded-lg border-0 bg-transparent text-muted-foreground transition-colors outline-none hover:bg-muted hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring',
                                menuOuvert && 'bg-muted text-foreground',
                              )}
                              onClick={() =>
                                setMenuEcoleOuvert((actuel) =>
                                  actuel === groupe.etablissementId ? null : groupe.etablissementId,
                                )
                              }
                            >
                              <IconePoints className="size-5" aria-hidden />
                            </button>

                            {menuOuvert && (
                              <div
                                role="menu"
                                className="absolute right-0 z-30 mt-1.5 flex min-w-52 flex-col rounded-xl border border-border bg-card p-1.5 shadow-lg"
                              >
                                <button
                                  type="button"
                                  role="menuitem"
                                  disabled={bloqueEcoles}
                                  className="flex min-h-11 w-full cursor-pointer items-center rounded-lg border-0 bg-transparent px-3 text-left font-sans text-sm font-bold text-destructive transition-colors outline-none hover:bg-danger/60 focus-visible:ring-[3px] focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-60"
                                  onClick={() => {
                                    setMenuEcoleOuvert(null);
                                    setEcoleAQuitter(groupe.ecoleMandats);
                                  }}
                                >
                                  Quitter cette école
                                  <span className="sr-only"> : {groupe.etablissement}</span>
                                </button>
                              </div>
                            )}
                          </div>
                        )}
                      </div>

                      {groupe.sites.length > 0 ? (
                        <ul className="m-0 flex list-none flex-col divide-y divide-border p-0">
                          {groupe.sites.map((s, idx) => {
                            const roleTexte = roleDuSite(s, mandatsLus);
                            const sansNom = nomHumainDuSite(s.site) === null;
                            const dernier = idx === groupe.sites.length - 1;
                            return (
                              <li key={s.siteId}>
                                <button
                                  ref={(b) => {
                                    if (b) boutonsSites.current.set(s.siteId, b);
                                    else boutonsSites.current.delete(s.siteId);
                                  }}
                                  type="button"
                                  disabled={bloqueEcoles}
                                  onClick={() => ouvrirMonEcole(s.siteId)}
                                  className={cn(
                                    'group flex min-h-14 w-full cursor-pointer items-center justify-between gap-3 border-0 bg-transparent px-5 py-4 text-left font-sans text-foreground transition-colors outline-none hover:bg-background active:bg-muted focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:ring-inset disabled:cursor-not-allowed disabled:opacity-60 sm:px-6',
                                    dernier && 'rounded-b-2xl',
                                  )}
                                >
                                  <span className="flex min-w-0 flex-1 flex-col gap-1">
                                    <span className="flex flex-wrap items-center gap-2">
                                      <span className="text-[15px] font-bold [overflow-wrap:anywhere]">
                                        <span className="sr-only">{s.etablissement} · </span>
                                        {nomCourtDuSite(s.site)}
                                      </span>
                                      {sansNom && (
                                        <span className="inline-flex items-center rounded-full border border-jaune/60 bg-attention px-2.5 py-0.5 text-xs font-bold text-attention-foreground">
                                          Nom du site à préciser
                                        </span>
                                      )}
                                    </span>
                                    <span className="text-xs text-muted-foreground">
                                      Mon école{roleTexte}
                                    </span>
                                  </span>
                                  <span className="inline-flex shrink-0 items-center gap-1 text-sm font-bold text-primary transition-transform group-hover:translate-x-0.5">
                                    <span>Ouvrir</span>
                                    <IconeOuvrir className="size-4" aria-hidden />
                                  </span>
                                </button>
                              </li>
                            );
                          })}
                        </ul>
                      ) : (
                        <div className="rounded-b-2xl bg-background px-5 py-4 text-sm text-muted-foreground sm:px-6">
                          {aSuspendu
                            ? 'Accès suspendu par NTanova : rien n’est possible tant qu’il n’est pas rétabli.'
                            : 'Aucun site ouvert pour le moment.'}
                        </div>
                      )}
                    </li>
                  );
                })}
              </ul>
            )}

            {panneEcoles && (
              <BandeauPanne
                horsLigne={lectureEcoles === 'hors_ligne'}
                phrase="Vos accès d’école n’ont pas pu être lus."
                enLigne={enLigne}
                surReessayer={() => void relire()}
              />
            )}
          </section>
        )}

      {/* 5. Équipe NTanova (conditionnel) — tuiles vert forêt distinctes des écoles */}
      {afficherEquipe && (
        <section className="flex flex-col gap-3.5" aria-labelledby="compte-equipe">
          <div className="flex items-baseline justify-between gap-3">
            <h2 id="compte-equipe" className="m-0 font-serif text-[22px] font-bold">
              Équipe NTanova
            </h2>
            <span className="text-sm text-muted-foreground">Outils internes</span>
          </div>

          {estEquipe && (
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              {resume?.admin && (
                <a
                  href="/admin/"
                  className="group flex flex-col justify-between gap-5 rounded-2xl bg-primary p-5 text-left text-primary-foreground no-underline shadow-sm transition-all outline-none hover:-translate-y-0.5 hover:bg-primary-strong focus-visible:ring-[3px] focus-visible:ring-jaune sm:p-6"
                >
                  <div className="flex flex-col gap-3">
                    <div className="flex items-center justify-between gap-2">
                      <span className="inline-flex w-fit items-center rounded-full border border-jaune/40 bg-jaune/15 px-2.5 py-0.5 text-xs font-bold text-jaune">
                        Double vérification
                      </span>
                      <IconeBouclier className="size-5 shrink-0 text-jaune" aria-hidden />
                    </div>
                    <div className="flex flex-col gap-1">
                      <span className="font-serif text-[21px] leading-snug font-bold text-primary-foreground">
                        Ouvrir l’administration
                      </span>
                      <span className="text-sm text-primary-foreground/80">
                        Validation des fiches, écoles, relais et invitations.
                      </span>
                    </div>
                  </div>
                  <span className="inline-flex items-center gap-1 text-sm font-bold text-jaune transition-transform group-hover:translate-x-0.5">
                    <span>Ouvrir</span>
                    <IconeOuvrir className="size-4" aria-hidden />
                  </span>
                </a>
              )}

              {resume?.relais === 'actif' && (
                <a
                  href="/relais/"
                  className="group flex flex-col justify-between gap-5 rounded-2xl bg-primary p-5 text-left text-primary-foreground no-underline shadow-sm transition-all outline-none hover:-translate-y-0.5 hover:bg-primary-strong focus-visible:ring-[3px] focus-visible:ring-jaune sm:p-6"
                >
                  <div className="flex flex-col gap-3">
                    <div className="flex items-center justify-between gap-2">
                      <span className="inline-flex w-fit items-center rounded-full border border-jaune/40 bg-jaune/15 px-2.5 py-0.5 text-xs font-bold text-jaune">
                        Relais actif
                      </span>
                      <IconeMissions className="size-5 shrink-0 text-jaune" aria-hidden />
                    </div>
                    <div className="flex flex-col gap-1">
                      <span className="font-serif text-[21px] leading-snug font-bold text-primary-foreground">
                        Ouvrir l’espace relais
                      </span>
                      <span className="text-sm text-primary-foreground/80">
                        Collecte terrain et envoi des fiches écoles.
                      </span>
                    </div>
                  </div>
                  <span className="inline-flex items-center gap-1 text-sm font-bold text-jaune transition-transform group-hover:translate-x-0.5">
                    <span>Ouvrir</span>
                    <IconeOuvrir className="size-4" aria-hidden />
                  </span>
                </a>
              )}

              {resume?.relais === 'en_attente' && (
                <div
                  className="flex flex-col justify-between gap-3 rounded-2xl border border-border bg-card p-5 text-sm shadow-xs sm:p-6"
                  role="status"
                >
                  <div className="flex flex-col gap-2">
                    <span className={v2.pastilleAttention}>En attente</span>
                    <b className="font-serif text-lg text-foreground">
                      {candidatureConfirmee ? 'Candidature envoyée' : 'Accès relais en attente'}
                    </b>
                    <p className="text-muted-foreground">
                      {candidatureConfirmee
                        ? 'NTanova vous contacte pour la formation, puis active votre accès relais.'
                        : 'Votre accès relais attend l’activation de NTanova. Vous ne l’avez pas demandé ? Écrivez à NTanova.'}
                    </p>
                  </div>
                  <a className={cn(v2.lien, 'w-fit')} href="/guide-relais/">
                    Lire le guide du relais
                  </a>
                </div>
              )}

              {resume?.relais === 'suspendu' && (
                <div className="flex flex-col justify-between gap-3 rounded-2xl border border-border bg-card p-5 text-sm shadow-xs sm:p-6">
                  <div className="flex flex-col gap-2">
                    <span className={v2.pastilleDanger}>Suspendu</span>
                    <b className="font-serif text-lg text-foreground">Accès relais suspendu</b>
                    <p className="text-muted-foreground">
                      NTanova a suspendu votre accès relais. Écrivez à NTanova pour en savoir plus.
                    </p>
                  </div>
                  <a className={cn(v2.lien, 'w-fit')} href="/contact/">
                    Écrire à NTanova
                  </a>
                </div>
              )}
            </div>
          )}

          {panneCompte && (
            <BandeauPanne
              horsLigne={lectureCompte === 'hors_ligne'}
              phrase="L’administration et l’espace relais n’ont pas pu être vérifiés."
              enLigne={enLigne}
              surReessayer={() => void relire()}
            />
          )}
        </section>
      )}

      {/* 6. Devenir relais — discret, uniquement pour les comptes non relais */}
      {resume !== null && resume.relais === null && (
        <section className="flex flex-col gap-2.5" aria-labelledby="compte-contribuer">
          <h2 id="compte-contribuer" className={v2.surtitre}>
            Contribuer sur le terrain
          </h2>
          <div className="overflow-hidden rounded-2xl border border-border bg-card shadow-xs">
            <button
              type="button"
              aria-expanded={devenirOuvert}
              aria-controls="compte-devenir-relais"
              className="flex min-h-14 w-full cursor-pointer items-center justify-between gap-3 border-0 bg-transparent px-5 py-4 text-left font-sans text-foreground transition-colors outline-none hover:bg-background active:bg-muted focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:ring-inset sm:px-6"
              onClick={() => setDevenirOuvert((x) => !x)}
            >
              <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                <b className="text-[15px]">Devenir relais NTanova</b>
                <span className="text-xs text-muted-foreground">
                  Relever les informations des écoles près de chez vous
                </span>
              </span>
              <span className="shrink-0 text-muted-foreground" aria-hidden="true">
                {devenirOuvert ? (
                  <IconeMoins className="size-4" />
                ) : (
                  <IconeAjouter className="size-4" />
                )}
              </span>
            </button>
            {devenirOuvert && (
              <div
                id="compte-devenir-relais"
                className="flex flex-col gap-3 border-t border-border bg-background p-5 text-sm sm:px-6"
              >
                <p>
                  Vous allez à la rencontre des écoles pour relever leurs informations. NTanova vous
                  forme avant d’activer votre accès et relit les fiches avant publication.
                </p>
                <a className={cn(v2.lien, 'w-fit')} href="/guide-relais/">
                  Lire le guide du relais
                </a>
                <button
                  type="button"
                  className={cn(v2.bouton, 'w-full sm:w-fit')}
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
                  Rien ne part avant ce bouton. Votre compte reste un compte simple tant que NTanova
                  n’a pas activé votre accès.
                </p>
              </div>
            )}
          </div>
        </section>
      )}

      {/* 7. Bandeau de pied de page compte : compact, zéro mur de texte */}
      <div className="flex flex-col gap-2.5 border-t border-border pt-5 text-[13px] text-muted-foreground sm:flex-row sm:items-center sm:justify-between">
        <span>
          Connecté via Google
          {resume?.creeLe ? ` · Compte créé le ${dateLongue(resume.creeLe)}` : ''}
        </span>
        <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
          <a
            href={LIEN_CONFIDENTIALITE}
            className="inline-flex min-h-9 items-center font-bold text-muted-foreground no-underline hover:text-primary hover:underline focus-visible:ring-[3px] focus-visible:ring-ring"
          >
            Mes données<span className="sr-only"> : lire la page Confidentialité</span>
          </a>
          <span aria-hidden="true">·</span>
          <button
            type="button"
            className="inline-flex min-h-9 cursor-pointer items-center border-0 bg-transparent p-0 font-sans text-[13px] font-bold text-muted-foreground hover:text-primary hover:underline focus-visible:ring-[3px] focus-visible:ring-ring"
            onClick={() => void changerDeCompte()}
          >
            Changer de compte
          </button>
          <span aria-hidden="true">·</span>
          <button
            type="button"
            className="inline-flex min-h-9 cursor-pointer items-center border-0 bg-transparent p-0 font-sans text-[13px] font-bold text-muted-foreground hover:text-primary hover:underline focus-visible:ring-[3px] focus-visible:ring-ring"
            onClick={() => ouvrirTiroir(false)}
          >
            Appareil partagé&nbsp;?
          </button>
        </div>
      </div>

      {/* Tiroir latéral « Mon profil & sécurité » (Sheet Radix accessible) */}
      <Sheet open={tiroirOuvert} onOpenChange={(o) => !o && fermerTiroir()}>
        <SheetContent
          side="right"
          aria-describedby={undefined}
          showCloseButton={false}
          onEscapeKeyDown={(ev) => {
            if (editionNom) {
              ev.preventDefault();
              setEditionNom(false);
              requestAnimationFrame(() => boutonModifierNom.current?.focus());
            }
          }}
          onCloseAutoFocus={(ev) => {
            ev.preventDefault();
            ouvreurTiroir.current?.focus();
          }}
          className="w-full max-w-[27.5rem] gap-0 border-border p-0 sm:max-w-[27.5rem]"
        >
          <div className="flex items-center justify-between gap-3 border-b border-border px-6 py-5">
            <SheetTitle className="m-0 font-serif text-[22px] font-bold text-foreground">
              Mon profil &amp; sécurité
            </SheetTitle>
            <button
              type="button"
              aria-label="Fermer"
              onClick={fermerTiroir}
              className="flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-lg border-0 bg-transparent text-muted-foreground transition-colors outline-none hover:bg-muted hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring"
            >
              <IconeFermer className="size-5" aria-hidden />
            </button>
          </div>

          <div className="flex flex-1 flex-col gap-7 overflow-y-auto px-6 py-6">
            {/* Identité */}
            <div className="flex flex-col gap-3">
              <p className={v2.surtitre}>Identité</p>

              <div className="rounded-xl border border-border bg-background p-4">
                {editionNom ? (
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
                ) : (
                  <div className="flex items-center justify-between gap-3">
                    <div className="flex min-w-0 flex-col gap-0.5">
                      <span className="text-xs text-muted-foreground">Nom affiché</span>
                      <span
                        className="text-[15px] font-bold text-foreground [overflow-wrap:anywhere]"
                        data-nom-tiroir
                      >
                        {lectureCompte !== 'ok' ? (
                          <span className="font-normal text-muted-foreground">Pas encore lu</span>
                        ) : (
                          nom || (
                            <span className="font-normal text-muted-foreground">Aucun nom</span>
                          )
                        )}
                      </span>
                    </div>
                    <button
                      ref={boutonModifierNom}
                      type="button"
                      disabled={lectureCompte !== 'ok'}
                      className={cn(v2.boutonSecondairePetit, 'min-h-10 shrink-0')}
                      onClick={() => {
                        setNomEnregistre(false);
                        setEditionNom(true);
                      }}
                    >
                      {nom ? 'Modifier' : 'Ajouter'}
                      <span className="sr-only"> le nom affiché</span>
                    </button>
                  </div>
                )}
              </div>

              {nomEnregistre && (
                <p className={v2.bandeSucces} role="status">
                  Nom enregistré.
                </p>
              )}

              <div className="flex flex-col gap-1 rounded-xl border border-border bg-background p-4">
                <span className="text-xs text-muted-foreground">Adresse de connexion</span>
                <span className="text-[15px] font-bold text-foreground [overflow-wrap:anywhere]">
                  {compte.email ?? 'sans adresse'}
                </span>
                <span className="text-xs text-muted-foreground">
                  Google
                  <span className="sr-only"> : modifiable seulement dans votre compte Google</span>
                  {resume?.creeLe ? ` · Compte créé le ${dateLongue(resume.creeLe)}` : ''}
                </span>
              </div>
            </div>

            {/* Mes données */}
            <div className="flex flex-col gap-3">
              <p className={v2.surtitre}>Mes données</p>
              <div className="flex items-center justify-between gap-3 rounded-xl border border-border bg-background p-4">
                <div className="flex min-w-0 flex-col gap-0.5">
                  <span className="text-sm font-bold text-foreground">
                    Données conservées par NTanova
                  </span>
                  <span className="text-xs text-muted-foreground">
                    Ce que NTanova garde, comment corriger ou effacer
                  </span>
                </div>
                <a
                  href={LIEN_CONFIDENTIALITE}
                  className={cn(v2.boutonSecondairePetit, 'min-h-10 shrink-0 no-underline')}
                >
                  Lire<span className="sr-only"> la page Confidentialité</span>
                </a>
              </div>
            </div>

            {/* Sur cet appareil */}
            <div className="flex flex-col gap-3">
              <p className={v2.surtitre}>Sur cet appareil</p>
              <div className="flex flex-col gap-3.5 rounded-xl border border-border bg-background p-4">
                <p className="text-xs leading-relaxed text-muted-foreground">
                  Votre connexion reste active dans tous vos espaces (Mon compte, Mon école, espace
                  relais et administration). Sur un téléphone partagé, déconnectez-vous en partant.
                </p>
                <div className="flex flex-wrap gap-2">
                  <button
                    type="button"
                    className={cn(v2.boutonSecondairePetit, 'min-h-10')}
                    onClick={() => void changerDeCompte()}
                  >
                    Changer de compte
                  </button>
                  <button
                    type="button"
                    className={cn(v2.boutonPetit, 'min-h-10')}
                    onClick={() => void deconnecter()}
                  >
                    Se déconnecter partout
                  </button>
                </div>
              </div>
            </div>
          </div>
        </SheetContent>
      </Sheet>

      {/* Modale de confirmation : Quitter cette école */}
      <ModaleQuitterEcole
        port={port}
        ecole={ecoleAQuitter}
        bloque={bloqueEcoles}
        fermer={() => setEcoleAQuitter(null)}
        surParti={(depart, ecole) => {
          const restants = (mandatsVus.current ?? []).filter(
            (m) => m.etablissementId !== ecole.etablissementId,
          );
          mandatsVus.current = restants;
          setMandats(restants);
          setSites((x) => x?.filter((y) => y.etablissementId !== ecole.etablissementId) ?? x);
          setEcoleAQuitter(null);
          setAvis((x) => [
            ...x,
            `Vous avez quitté ${depart.etablissement || ecole.etablissement}. Votre compte NTanova et vos autres écoles restent disponibles.`,
          ]);
          void relire();
        }}
        surPlusDAcces={() => {
          setEcoleAQuitter(null);
          void relire();
        }}
      />
    </CadreCompte>
  );
}

/**
 * Le cadre de « Mon compte » : servi dans le gabarit public (`PagePublique`), dont l'en-tête vert reste en place.
 * Colonne unique aérée (`max-w-[52.5rem]`, 840 px), ou plus étroite avant connexion (`max-w-[30rem]`).
 */
function CadreCompte({ children, etroit = false }: { children: ReactNode; etroit?: boolean }) {
  return (
    <div
      className={cn(
        'mx-auto flex w-full flex-col gap-6 px-4 pt-6 pb-14 font-sans text-foreground sm:gap-8 sm:px-5 sm:pt-9 sm:pb-20 [&_p]:m-0',
        etroit
          ? 'max-w-[30rem] [&_h1]:m-0 [&_h1]:font-serif [&_h1]:text-[28px] [&_h1]:leading-tight'
          : 'max-w-[52.5rem]',
      )}
    >
      {children}
    </div>
  );
}

/**
 * Bouton « Copier » pour l'adresse de connexion : deux variantes (`pilule` dans le Passeport, `primaire` dans
 * « Recevoir un accès »). Jamais désactivé pendant le retour, région `role="status"` sœur hors du bouton.
 */
function BoutonCopierAdresse({
  email,
  variante,
}: {
  email: string;
  variante: 'pilule' | 'primaire';
}) {
  const [etat, setEtat] = useState<'repos' | 'copie' | 'echec'>('repos');
  const [annonce, setAnnonce] = useState('');
  const dernierMessage = useRef('');
  const minuteur = useRef<number | null>(null);

  useEffect(() => {
    return () => {
      if (minuteur.current !== null) window.clearTimeout(minuteur.current);
    };
  }, []);

  const copier = async () => {
    let ok: boolean;
    try {
      await navigator.clipboard.writeText(email);
      ok = true;
    } catch {
      ok = copierDeSecours(email);
    }

    if (minuteur.current !== null) window.clearTimeout(minuteur.current);
    setEtat(ok ? 'copie' : 'echec');
    let msg = ok ? 'Adresse copiée.' : 'Copie impossible.';
    if (msg === dernierMessage.current) msg += '\u00A0';
    dernierMessage.current = msg;
    setAnnonce(msg);

    minuteur.current = window.setTimeout(() => {
      setEtat('repos');
      setAnnonce('');
      minuteur.current = null;
    }, 2200);
  };

  if (variante === 'primaire') {
    return (
      <span className="inline-flex shrink-0 items-center">
        <button
          type="button"
          onClick={() => void copier()}
          className={cn(v2.bouton, 'w-full gap-2 sm:w-auto')}
        >
          {etat === 'copie' ? (
            <IconeFait className="size-4 shrink-0" aria-hidden />
          ) : (
            <IconeCopier className="size-4 shrink-0" aria-hidden />
          )}
          <span>
            {etat === 'copie'
              ? 'Adresse copiée'
              : etat === 'echec'
                ? 'Copie impossible'
                : 'Copier mon adresse'}
          </span>
        </button>
        <span className="sr-only" role="status">
          {annonce}
        </span>
      </span>
    );
  }

  return (
    <span className="inline-flex items-center">
      <button
        type="button"
        onClick={() => void copier()}
        className={cn(
          'inline-flex min-h-8 cursor-pointer items-center gap-1.5 rounded-full border px-3 py-1 font-sans text-xs font-bold transition-colors outline-none focus-visible:ring-[3px] focus-visible:ring-ring',
          etat === 'copie'
            ? 'border-primary bg-primary text-primary-foreground'
            : etat === 'echec'
              ? 'border-destructive bg-danger text-danger-foreground'
              : 'border-border bg-muted text-primary-strong hover:bg-border',
        )}
      >
        {etat === 'copie' ? (
          <IconeFait className="size-3.5 shrink-0" aria-hidden />
        ) : (
          <IconeCopier className="size-3.5 shrink-0" aria-hidden />
        )}
        <span>
          {etat === 'copie' ? 'Copié' : etat === 'echec' ? 'Échec' : 'Copier'}
          <span className="sr-only"> mon adresse</span>
        </span>
      </button>
      <span className="sr-only" role="status">
        {annonce}
      </span>
    </span>
  );
}

/** Modale de confirmation « Quitter cette école » : liste tous les mandats retirés, idempotente, bouton contour rouge. */
function ModaleQuitterEcole({
  port,
  ecole,
  bloque,
  fermer,
  surParti,
  surPlusDAcces,
}: {
  port: PortEspaceEcole;
  ecole: EcoleDesMandats | null;
  bloque: boolean;
  fermer: () => void;
  surParti: (
    depart: { etablissement: string; accesFermes: number; dejaParti: boolean },
    ecole: EcoleDesMandats,
  ) => void;
  surPlusDAcces: () => void;
}) {
  const [enCours, setEnCours] = useState(false);
  const [erreur, setErreur] = useState<string | null>(null);
  const idEcole = ecole?.etablissementId ?? null;
  const [vu, setVu] = useState(idEcole);
  if (vu !== idEcole) {
    setVu(idEcole);
    setEnCours(false);
    setErreur(null);
  }

  const confirmer = async () => {
    if (!ecole) return;
    const moi = port.compte();
    setEnCours(true);
    setErreur(null);
    try {
      const depart = await port.quitterEcole(ecole.etablissementId);
      if (port.compte() !== moi) return;
      setEnCours(false);
      surParti(depart, ecole);
    } catch (e) {
      if (port.compte() !== moi) return;
      setEnCours(false);
      if (e instanceof ErreurDepart) {
        surPlusDAcces();
        return;
      }
      setErreur(
        e instanceof ErreurReseau || !navigator.onLine
          ? 'Pas de réseau : la réponse n’est pas arrivée. Réessayez : un départ déjà reçu ne compte qu’une fois.'
          : 'Le serveur n’a pas répondu : réessayez. Un départ déjà reçu ne compte qu’une fois.',
      );
    }
  };

  return (
    <Dialog open={ecole !== null} onOpenChange={(o) => !o && !enCours && fermer()}>
      <DialogContent
        aria-describedby={undefined}
        showCloseButton={false}
        className="max-w-[27rem] gap-4 rounded-2xl border-border p-6"
      >
        {ecole && (
          <>
            <DialogTitle className="m-0 font-serif text-xl leading-snug font-bold [overflow-wrap:anywhere]">
              Quitter {ecole.etablissement}&nbsp;?
            </DialogTitle>
            <p className="m-0 text-sm leading-relaxed text-muted-foreground">
              Vous perdrez vos accès à{' '}
              <b className="text-foreground [overflow-wrap:anywhere]">{ecole.etablissement}</b>.
              Votre compte NTanova et vos autres écoles restent disponibles.
            </p>
            <ul
              className="m-0 flex list-disc flex-col gap-1 rounded-xl border border-border bg-background py-3 pr-4 pl-8 text-sm"
              aria-label="Accès qui seront retirés"
            >
              {ecole.mandats.map((m) => (
                <li key={m.id} className="[overflow-wrap:anywhere]">
                  {m.siteId ? siteEnMots(m.site) : 'Tout l’établissement'} ·{' '}
                  {libelleRoleEcole[m.role]}
                  {m.statut === 'suspendu' && ' · suspendu par NTanova'}
                </li>
              ))}
            </ul>
            <p className="m-0 text-xs text-muted-foreground">
              Les corrections déjà envoyées restent relues par NTanova. Pour revenir, il faudra une
              nouvelle invitation.
            </p>
            {erreur && (
              <p className={v2.erreur} role="alert">
                {erreur}
              </p>
            )}
            <div className="flex flex-wrap justify-end gap-2.5 pt-1">
              <button
                type="button"
                className={v2.boutonSecondaire}
                disabled={enCours}
                onClick={fermer}
              >
                Garder mon accès
              </button>
              <button
                type="button"
                className={v2.boutonRefus}
                aria-busy={enCours || undefined}
                disabled={bloque || enCours}
                onClick={() => void confirmer()}
              >
                {enCours ? 'Départ…' : 'Quitter cette école'}
              </button>
            </div>
          </>
        )}
      </DialogContent>
    </Dialog>
  );
}

/** Bandeau d'erreur localisé à une rubrique, avec « Réessayer ». */
function BandeauPanne({
  horsLigne,
  phrase,
  enLigne,
  surReessayer,
}: {
  horsLigne: boolean;
  phrase: string;
  enLigne: boolean;
  surReessayer: () => void;
}) {
  return (
    <div className={cn(v2.bandeAttention, 'flex-col items-start gap-1')} role="status">
      <p>{horsLigne ? `Pas de réseau. ${phrase}` : phrase}</p>
      <button type="button" className={v2.lien} disabled={!enLigne} onClick={surReessayer}>
        Réessayer
      </button>
    </div>
  );
}

/** Le rôle qui ouvre ce site (un mandat du site, sinon de l'établissement), à lire après « Mon école ». */
const roleDuSite = (s: SiteProposable, mandats: readonly MandatEcole[]) => {
  const m =
    mandats.find((x) => x.statut === 'actif' && x.siteId === s.siteId) ??
    mandats.find(
      (x) => x.statut === 'actif' && x.siteId === null && x.etablissementId === s.etablissementId,
    );
  return m ? ` · ${libelleRoleEcole[m.role]}` : '';
};
