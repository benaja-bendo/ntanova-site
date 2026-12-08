/**
 * L'espace école (`/mon-ecole/`, lot 1 SaaS, ticket 254 ; lot 2, ticket 258 ; session unique, 08/12/2026) :
 * - partage la session unique de l'appareil (`ntanova-session`, IndexedDB) avec « Mon compte », l'administration et
 *   l'espace relais : passer d'un espace à l'autre, actualiser (F5), ouvrir un nouvel onglet ou revenir d'un lien garde
 *   la session ; le site sélectionné et la rubrique en cours restent propres à l'onglet (`sessionStorage`), avec des
 *   données relues en ligne ;
 * - le compte connecté est toujours affiché, avec « Se déconnecter » (qui marche même hors ligne et ferme tous les
 *   espaces et onglets ouverts sur l'appareil) ;
 * - une invitation pas encore acceptée reste dans `sessionStorage` le temps de la connexion ou d'une actualisation, puis
 *   en est effacée dès l'acceptation, l'abandon ou la déconnexion ; un lien à jeton montre l'établissement, le site et le
 *   rôle avant « Accepter » (retours d'essai, session 3), et les invitations reçues à l'adresse du compte se lisent ici aussi ;
 * - les accès sont relus EN LIGNE à l'ouverture, après F5, au retour sur l'écran et avant chaque geste ;
 * - rien ici ne touche les fiches de l'espace relais (`ntanova-relais`) ;
 * - lot B (03/12) : « Refuser » à côté d'« Accepter » (liste reçue et aperçu du lien de secours), et « Quitter cette école »
 *   sous les accès de chaque établissement, dans « Mes accès ».
 */
import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import {
  ErreurInvitation,
  changementsDesMandats,
  ecolesDesMandats,
  libelleGeste,
  libelleRoleEcole,
  lireJetonDuFragment,
  cyclesDuSite,
  perimetreDuMandat,
  porteeDuMandat,
  GESTES_ECOLE,
  type ApercuInvitation,
  type InvitationRecue,
  type MandatAccepte,
  type MandatEcole,
  type Permissions,
  type PortEspaceEcole,
} from '../../modele/espace-ecole';
import { ErreurReseau, type Utilisateur } from '../../modele/ports';
import { ecouterSession } from '../../modele/session-canal';
import { dateLongue } from '../../modele/pointe-noire';
import { obtenirEspaceEcole } from '../../infra/index';
import { BoutonGoogle, useEnLigne } from '../commun/BoutonGoogle';
import {
  InvitationsRecues,
  PerimetreInvitation,
  RefuserInvitation,
  phraseRefus,
} from './InvitationsRecues';
import { QuitterEcole } from './QuitterEcole';
import { Accueil } from './Accueil';
import { ChoisirSite } from './ChoisirSite';
import { ProfilEcole, useProfilPartage, type ProfilPartage } from './ProfilEcole';
import type { RefusInvitation } from '../../modele/espace-ecole';
import {
  ecrireEtatOnglet,
  ecrireInvitationOnglet,
  effacerEtatOnglet,
  effacerInvitationOnglet,
  lireEtatOnglet,
  lireInvitationOnglet,
  rubriqueLue,
  type RubriqueEcole,
} from './session-onglet';
import {
  CadreEcole,
  remonterEcranEcole,
  TitreDestination,
  detailsDesEcoles,
  libelleSite,
  nommerAvec,
} from './CadreEcole';
import {
  MaPage,
  SuiviDuSite,
  gesteDuSite,
  mettreDansLHistoire,
  usePageDuSite,
  type Brouillons,
} from './MaPage';
import { usePagePubliee } from './ApercuDeLaPage';
import { DemanderLAccesEtablissement } from './DemanderAcces';
import type { RubriqueVitrine, SiteProposable } from '../../modele/vitrine-ecole';
import { Bandeau } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';
import { PUBLIC_ADAPTATEUR } from 'astro:env/client';
import '@/ui/shadcn/theme.css';

// Le jeton est lu au chargement (et à chaque nouveau lien ouvert dans l'onglet), puis retiré de l'adresse : barre
// d'adresse, historique, partage de l'onglet. Tant qu'il n'est pas accepté, il reste en `sessionStorage` pour survivre à F5.
function retirerDuFragment(): string | 'invalide' | null {
  const jeton = lireJetonDuFragment(location.hash);
  // Lot E : une destination (`#page`, `#suivi`…) reste dans l'adresse ; seul un fragment d'invitation est retiré.
  if (location.hash && rubriqueLue(location.hash.slice(1)) === null)
    history.replaceState(history.state, '', location.pathname + location.search);
  return jeton;
}

/** La destination que porte l'adresse (`#suivi`), ou `null`. */
const rubriqueDeLAdresse = () => rubriqueLue(location.hash.slice(1));

/** Pourquoi l'écran de connexion revient : il le dit en une phrase. */
type Fin = 'deconnexion' | 'expiree' | 'ailleurs' | 'autre_onglet' | null;
const phraseFin: Record<Exclude<Fin, null>, string> = {
  deconnexion: 'Vous êtes déconnecté sur cet appareil.',
  expiree: 'Votre session a pris fin. Reconnectez-vous pour continuer.',
  ailleurs: 'Une autre personne s’est connectée sur cet appareil. Reconnectez-vous pour continuer.',
  autre_onglet: 'La session a été fermée dans un autre onglet.',
};

type Invitation =
  | { etat: 'aucune' }
  | { etat: 'invalide' }
  | { etat: 'a_accepter'; jeton: string }
  | { etat: 'a_reprendre'; jeton: string }
  | { etat: 'lecture'; jeton: string }
  | { etat: 'apercu'; jeton: string; apercu: ApercuInvitation }
  | { etat: 'en_cours'; jeton: string }
  | { etat: 'echec'; jeton: string; reseau: boolean }
  | { etat: 'acceptee'; mandat: MandatAccepte }
  /** Le destinataire a refusé l'invitation du lien (lot B). */
  | { etat: 'declinee'; etablissement: string }
  | { etat: 'refusee'; refus: RefusInvitation; jeton: string };

type Verification = { etat: 'ok'; le: Date } | { etat: 'hors_ligne' } | { etat: 'erreur' };

export default function App({
  aide,
  originePublique,
}: {
  aide: string;
  /** L'origine de production (`site` dans `astro.config.mjs`), posée par la page. */
  originePublique: string;
}) {
  const [port, setPort] = useState<PortEspaceEcole | null>(null);
  const [pret, setPret] = useState(false);
  const [compte, setCompte] = useState<Utilisateur | null>(null);
  const [fin, setFin] = useState<Fin>(null);
  const [dejaUnAcces, setDejaUnAcces] = useState(false);
  const zoneConnexion = useRef<HTMLDivElement>(null);
  const [invitation, setInvitation] = useState<Invitation>({ etat: 'aucune' });
  const tentativeInvitation = useRef(0);
  const enLigne = useEnLigne();
  const [mandats, setMandats] = useState<MandatEcole[] | null>(null);
  const [recues, setRecues] = useState<InvitationRecue[]>([]);
  const [verification, setVerification] = useState<Verification | null>(null);
  const [avis, setAvis] = useState<string[]>([]);
  const [siteChoisi, setSiteChoisi] = useState<string | null>(null);
  const [rubrique, setRubrique] = useState<RubriqueEcole>('accueil');
  const [sites, setSites] = useState<SiteProposable[] | null>(null);
  /** Arrivé sur une destination par un geste : son titre prend le focus. */
  const [focusTitre, setFocusTitre] = useState(false);
  // La saisie commencée de chaque site, le temps de l'onglet : une table stable, vidée à la déconnexion.
  const [brouillons] = useState<Brouillons>(() => new Map());
  const mandatsVus = useRef<MandatEcole[] | null>(null);
  /** Le nom et sa saisie, tenus ici : changer de site remonte l'écran sans les perdre. */
  const profil = useProfilPartage(port, compte?.id ?? null);
  const finRef = useRef<Fin>(null);
  const initialise = useRef(false);

  const sauvegarderNavigation = useCallback(
    (c: Utilisateur | null, prochainSite: string | null, prochaineRubrique: RubriqueEcole) => {
      if (!c) return;
      ecrireEtatOnglet(c.id, { siteId: prochainSite, rubrique: prochaineRubrique });
    },
    [],
  );

  /** Vide l'écran : plus rien de l'école en mémoire ni en `sessionStorage` (sauf l'invitation lors de « Changer de compte »). */
  const vider = useCallback(
    (raison: Fin, garderInvitation = false, oublierPort = true) => {
      if (oublierPort) port?.oublier();
      effacerEtatOnglet();
      if (!garderInvitation) effacerInvitationOnglet();
      tentativeInvitation.current += 1;
      setCompte(null);
      setMandats(null);
      setRecues([]);
      mandatsVus.current = null;
      setVerification(null);
      setAvis([]);
      setSiteChoisi(null);
      setRubrique('accueil');
      setSites(null);
      brouillons.clear();
      finRef.current = raison;
      setFin(raison);
      setInvitation((i) => {
        if (!garderInvitation) return { etat: 'aucune' };
        const jeton =
          i.etat === 'a_accepter' ||
          i.etat === 'a_reprendre' ||
          i.etat === 'lecture' ||
          i.etat === 'apercu' ||
          i.etat === 'en_cours' ||
          i.etat === 'echec' ||
          i.etat === 'refusee'
            ? i.jeton
            : lireInvitationOnglet();
        return jeton ? { etat: 'a_accepter', jeton } : { etat: 'aucune' };
      });
    },
    [port, brouillons],
  );

  // Relit les accès en ligne. Ce qui a changé depuis la dernière lecture se dit (un accès retiré, suspendu, rétabli).
  const lecture = useRef<{ compte: Utilisateur; encore: boolean } | null>(null);
  const relireAvecPort = useCallback(async (p: PortEspaceEcole): Promise<void> => {
    const moi = p.compte();
    if (!moi) return;
    if (lecture.current?.compte === moi) {
      lecture.current.encore = true;
      return;
    }
    const enCours = { compte: moi, encore: false };
    lecture.current = enCours;
    const toujoursLa = () => p.compte() === moi;
    try {
      do {
        enCours.encore = false;
        try {
          const [lus, invitationsLues, sitesLus] = await Promise.all([
            p.mesMandats(),
            p.mesInvitations(),
            p.sitesProposables(),
          ]);
          if (!toujoursLa()) return;
          setRecues(invitationsLues);
          setSites(sitesLus);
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
          setVerification({ etat: 'ok', le: new Date() });
        } catch (e) {
          if (!toujoursLa()) return;
          setVerification(
            e instanceof ErreurReseau || !navigator.onLine
              ? { etat: 'hors_ligne' }
              : { etat: 'erreur' },
          );
        }
      } while (enCours.encore && toujoursLa());
    } finally {
      if (lecture.current === enCours) lecture.current = null;
    }
  }, []);

  const relire = useCallback(async (): Promise<void> => {
    if (!port) return;
    await relireAvecPort(port);
  }, [port, relireAvecPort]);

  const relireAcces = useCallback(
    async (message?: string) => {
      if (message)
        setAvis((precedents) =>
          precedents.includes(message) ? precedents : [...precedents, message],
        );
      await relire();
    },
    [relire],
  );

  const accepterAvecPort = useCallback(
    async (p: PortEspaceEcole, jeton: string) => {
      const moi = p.compte();
      if (!moi) return;
      const tentative = ++tentativeInvitation.current;
      const toujoursLa = () => p.compte() === moi && tentativeInvitation.current === tentative;
      setInvitation({ etat: 'en_cours', jeton });
      try {
        const mandat = await p.accepterInvitation(jeton);
        if (!toujoursLa()) return;
        effacerInvitationOnglet();
        setInvitation({ etat: 'acceptee', mandat });
      } catch (e) {
        if (!toujoursLa()) return;
        if (e instanceof ErreurInvitation)
          setInvitation({ etat: 'refusee', refus: e.refus, jeton });
        else
          setInvitation({
            etat: 'echec',
            jeton,
            reseau: e instanceof ErreurReseau || !navigator.onLine,
          });
      }
      await relireAvecPort(p);
    },
    [relireAvecPort],
  );

  const accepter = useCallback(
    async (jeton: string) => {
      if (!port) return;
      await accepterAvecPort(port, jeton);
    },
    [port, accepterAvecPort],
  );

  // Un lien à jeton, une fois connecté : la base dit ce qu'il ouvrirait (ou pourquoi il n'ouvre rien), sans rien accepter.
  // Déjà accepté par ce compte, il se rejoue tel quel.
  const examinerAvecPort = useCallback(
    async (p: PortEspaceEcole, jeton: string) => {
      const moi = p.compte();
      if (!moi) return;
      const tentative = ++tentativeInvitation.current;
      const toujoursLa = () => p.compte() === moi && tentativeInvitation.current === tentative;
      setInvitation({ etat: 'lecture', jeton });
      try {
        const apercu = await p.apercuInvitation(jeton);
        if (!toujoursLa()) return;
        if (apercu.dejaAcceptee) return void (await accepterAvecPort(p, jeton));
        setInvitation({ etat: 'apercu', jeton, apercu });
      } catch (e) {
        if (!toujoursLa()) return;
        if (e instanceof ErreurInvitation)
          setInvitation({ etat: 'refusee', refus: e.refus, jeton });
        else
          setInvitation({
            etat: 'echec',
            jeton,
            reseau: e instanceof ErreurReseau || !navigator.onLine,
          });
      }
      await relireAvecPort(p);
    },
    [accepterAvecPort, relireAvecPort],
  );

  const examiner = useCallback(
    async (jeton: string) => {
      if (!port) return;
      await examinerAvecPort(port, jeton);
    },
    [port, examinerAvecPort],
  );

  // Initialisation : charge le port, restaure la session éventuelle de cet onglet, et reprend l'invitation en cours.
  useEffect(() => {
    let actif = true;
    void (async () => {
      const p = await obtenirEspaceEcole();
      if (!actif) return;
      const restaure = await p.restaurer();
      if (!actif) return;
      setPort(p);
      initialise.current = true;
      const duFragment = retirerDuFragment();
      const dejaEnAttente = lireInvitationOnglet();
      if (duFragment && duFragment !== 'invalide') ecrireInvitationOnglet(duFragment);

      if (restaure) {
        const etat = lireEtatOnglet(restaure.id);
        setCompte(restaure);
        setSiteChoisi(etat.siteId);
        setRubrique(rubriqueDeLAdresse() ?? etat.rubrique);
        setPret(true);
        if (duFragment === 'invalide') {
          setInvitation({ etat: 'invalide' });
          void relireAvecPort(p);
        } else if (duFragment) {
          void examinerAvecPort(p, duFragment);
        } else if (dejaEnAttente) {
          setInvitation({ etat: 'a_reprendre', jeton: dejaEnAttente });
          void relireAvecPort(p);
        } else {
          void relireAvecPort(p);
        }
      } else {
        setPret(true);
        if (duFragment === 'invalide') setInvitation({ etat: 'invalide' });
        else if (duFragment) setInvitation({ etat: 'a_accepter', jeton: duFragment });
        else if (dejaEnAttente) setInvitation({ etat: 'a_accepter', jeton: dejaEnAttente });
      }
    })();
    return () => {
      actif = false;
    };
  }, [examinerAvecPort, relireAvecPort]);

  // Après la connexion : l'invitation en attente s'accepte, puis les accès se lisent.
  const surConnexion = useCallback(() => {
    if (!port) return;
    const c = port.compte();
    setCompte(c);
    finRef.current = null;
    setFin(null);
    if (c) {
      const etat = lireEtatOnglet(c.id);
      setSiteChoisi(etat.siteId);
      setRubrique(rubriqueDeLAdresse() ?? etat.rubrique);
    }
    if (
      invitation.etat === 'a_accepter' ||
      invitation.etat === 'a_reprendre' ||
      invitation.etat === 'refusee' ||
      invitation.etat === 'echec'
    )
      void examiner(invitation.jeton);
    else void relire();
  }, [port, invitation, examiner, relire]);

  const deconnecter = useCallback(
    async (garderInvitation = false) => {
      if (!port) return;
      await port.session.deconnecter();
      vider('deconnexion', garderInvitation, false);
    },
    [port, vider],
  );

  const abandonnerInvitation = useCallback(() => {
    effacerInvitationOnglet();
    setInvitation({ etat: 'aucune' });
  }, []);

  // La fin de session sans geste (jeton expiré, session close par Supabase Auth).
  useEffect(() => port?.surFinDeSession(() => vider('expiree', true)), [port, vider]);

  // Les autres onglets de l'appareil : une déconnexion les ferme, une autre personne aussi ; un onglet non connecté suit.
  useEffect(() => {
    if (!port) return;
    return ecouterSession((ev) => {
      const moi = port.compte();
      if (ev.type === 'fin') {
        if (moi) vider('autre_onglet', false);
      } else if (moi && ev.compte !== moi.id) {
        vider('ailleurs', false);
      } else if (!moi && finRef.current === null) {
        void port.restaurer().then((r) => {
          if (!r) return;
          const etat = lireEtatOnglet(r.id);
          setCompte(r);
          setSiteChoisi(etat.siteId);
          setRubrique(rubriqueDeLAdresse() ?? etat.rubrique);
          finRef.current = null;
          setFin(null);
          const enAttente = lireInvitationOnglet();
          if (enAttente) void examinerAvecPort(port, enAttente);
          else void relireAvecPort(port);
        });
      }
    });
  }, [port, vider, examinerAvecPort, relireAvecPort]);

  // Un lien d'invitation ouvert alors que la page est déjà là (seul le fragment change : pas de rechargement).
  useEffect(() => {
    const nouveauLien = () => {
      if (!initialise.current) return;
      // Le retour du navigateur entre les destinations (lot E) : l'adresse sans fragment est l'Accueil. L'onglet garde la
      // destination, pour qu'une actualisation ne la remplace pas par l'ancienne.
      const r = rubriqueDeLAdresse() ?? (location.hash === '' ? 'accueil' : null);
      if (r) {
        setRubrique(r);
        setFocusTitre(true);
        const c = port?.compte();
        if (c) ecrireEtatOnglet(c.id, { siteId: lireEtatOnglet(c.id).siteId, rubrique: r });
        return;
      }
      const j = retirerDuFragment();
      if (j === null) return;
      tentativeInvitation.current += 1;
      if (j === 'invalide') return setInvitation({ etat: 'invalide' });
      ecrireInvitationOnglet(j);
      if (port?.compte()) void examiner(j);
      else setInvitation({ etat: 'a_accepter', jeton: j });
    };
    addEventListener('hashchange', nouveauLien);
    return () => removeEventListener('hashchange', nouveauLien);
  }, [port, examiner]);

  // Au retour sur l'écran (onglet revenu, bfcache, réseau revenu) : relire les accès en ligne.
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

  if (!port || !pret) {
    return (
      <Cadre>
        <p className="text-muted-foreground" role="status">
          Chargement…
        </p>
      </Cadre>
    );
  }

  const jetonEnAttente =
    invitation.etat === 'a_accepter' ||
    invitation.etat === 'a_reprendre' ||
    invitation.etat === 'refusee' ||
    invitation.etat === 'echec'
      ? invitation.jeton
      : null;

  if (!compte) {
    // Après une fin de session, la connexion se montre d'emblée : la personne avait déjà un accès.
    const connexionVisible = jetonEnAttente !== null || fin !== null || dejaUnAcces;
    const connexion = (
      <>
        <BoutonGoogle
          session={port.session}
          faux={PUBLIC_ADAPTATEUR === 'faux'}
          surConnexion={surConnexion}
          horsLigne="La connexion demande du réseau."
          adresseChrome={
            jetonEnAttente
              ? `${location.origin}${location.pathname}#invitation=${jetonEnAttente}`
              : undefined
          }
        />
        <p className="text-center text-[13px] text-muted-foreground">
          Votre connexion reste active sur cet appareil. Sur un téléphone partagé, déconnectez-vous
          en partant.
        </p>
      </>
    );
    return (
      <Cadre>
        <div className="flex flex-col gap-2.5">
          <p className="m-0 text-xs font-bold tracking-[0.08em] text-muted-foreground uppercase">
            Espace écoles
          </p>
          <h1>{jetonEnAttente ? 'Votre invitation' : 'Accès des écoles'}</h1>
          {jetonEnAttente ? (
            <p>
              NTanova vous invite à ouvrir l’accès de votre école. Connectez-vous avec{' '}
              <b>l’adresse qui a reçu l’invitation</b> : le lien ne vaut que pour elle.
            </p>
          ) : (
            <p className="text-muted-foreground">
              L’accès d’une école s’ouvre sur invitation de NTanova, après vérification auprès de sa
              direction.
            </p>
          )}
        </div>
        {fin && (
          <p className={v2.bandeAttention} role="status">
            {phraseFin[fin]}
          </p>
        )}
        {invitation.etat === 'invalide' && (
          <Bandeau ton="erreur" icone="alerte">
            Ce lien d’invitation est incomplet. Rouvrez le lien reçu en entier, ou demandez-en un
            nouveau à NTanova.
          </Bandeau>
        )}
        {jetonEnAttente ? (
          <>
            {connexion}
            <button type="button" className={cn(v2.lien, 'w-fit')} onClick={abandonnerInvitation}>
              Abandonner cette invitation
            </button>
          </>
        ) : (
          <div className="flex flex-col gap-3">
            <Chemin titre="J’ai reçu une invitation">
              <p>
                Rouvrez le lien reçu de NTanova, en entier, sur cet appareil : il ouvre directement
                votre invitation. Il ne vaut que pour l’adresse qui l’a reçu.
              </p>
            </Chemin>
            <Chemin titre="J’ai déjà un accès">
              <p>Connectez-vous avec le compte qui a accepté l’invitation.</p>
              {connexionVisible ? (
                <div ref={zoneConnexion} className="flex flex-col gap-3">
                  {connexion}
                </div>
              ) : (
                <button
                  type="button"
                  className={cn(v2.boutonSecondairePetit, 'w-fit')}
                  onClick={() => {
                    setDejaUnAcces(true);
                    requestAnimationFrame(() =>
                      zoneConnexion.current?.querySelector<HTMLElement>('button')?.focus(),
                    );
                  }}
                >
                  Me connecter
                </button>
              )}
            </Chemin>
            <Chemin titre="Demander un accès">
              <p>
                NTanova vérifie chaque demande auprès de la direction de l’école, puis envoie une
                invitation à l’adresse de la personne.
              </p>
              <a className={cn(v2.lien, 'w-fit')} href={aide}>
                Demander un accès
              </a>
            </Chemin>
          </div>
        )}
        {jetonEnAttente && <ContacterNTanova lien={aide} />}
      </Cadre>
    );
  }

  // Un seul lien d'aide par état : celui de l'erreur d'invitation, sinon celui de l'absence d'accès, sinon le bas de page.
  const aideDeLInvitation = invitation.etat === 'refusee' || invitation.etat === 'invalide';
  const aucunAcces = mandats !== null && mandats.length === 0;
  const aUnMandatActif = Boolean(mandats?.some((m) => m.statut === 'actif'));
  const bloque = !enLigne || verification?.etat !== 'ok';
  const sitesOuverts = sites ?? [];
  const site = sitesOuverts.find((x) => x.siteId === siteChoisi) ?? sitesOuverts[0] ?? null;
  /** Deux écoles du même nom se distinguent partout où elles sont nommées. */
  const details = detailsDesEcoles(sitesOuverts, mandats ?? []);
  const nommer = nommerAvec(details);

  /**
   * Une destination par un geste : l'adresse la garde (retour du navigateur), l'onglet aussi (F5), son titre a le focus.
   * Lot 3 : « Ma page » s'ouvre sur sa vue d'ensemble, ou sur la rubrique `rubriquePage` (« Reprendre ma correction »).
   */
  const aller = (prochaine: RubriqueEcole, rubriquePage: RubriqueVitrine | null = null) => {
    // La même destination ne remonte rien : son titre reprend le focus que le menu fermé vient de perdre.
    if (prochaine === rubrique)
      requestAnimationFrame(() => document.querySelector<HTMLElement>('main h1')?.focus());
    setRubrique(prochaine);
    setFocusTitre(true);
    sauvegarderNavigation(compte, site?.siteId ?? siteChoisi, prochaine);
    mettreDansLHistoire(`${location.pathname}${location.search}#${prochaine}`, rubriquePage);
    remonterEcranEcole();
  };
  /** Un autre site ; `vers` : la destination où l'ouvrir (« Quelle école, quel site ? » mène à l'Accueil du site choisi). */
  const choisirSite = (id: string, vers?: RubriqueEcole) => {
    setSiteChoisi(id);
    if (vers) {
      setRubrique(vers);
      mettreDansLHistoire(`${location.pathname}${location.search}#${vers}`);
    }
    sauvegarderNavigation(compte, id, vers ?? rubrique);
    // L'écran du nouveau site est remonté : son titre prend le focus et s'annonce.
    setFocusTitre(true);
    remonterEcranEcole();
  };

  const bandeaux = (
    <>
      <Reseau verification={verification} relire={() => void relire()} />
      {avis.map((a, i) => (
        <p key={i} className={v2.bandeAttention} role="status">
          {a}
        </p>
      ))}
      <ResultatInvitation
        invitation={invitation}
        compte={compte}
        aide={aide}
        reessayer={(j) => void examiner(j)}
        accepter={(j) => void accepter(j)}
        bloque={bloque}
        changerDeCompte={() => deconnecter(true)}
        abandonner={abandonnerInvitation}
        refuser={(jeton) => port.refuserInvitation(jeton)}
        surRefusee={(etablissement) => {
          effacerInvitationOnglet();
          setInvitation({ etat: 'declinee', etablissement });
          void relire();
        }}
      />
    </>
  );

  const recuesAffichees = recues.filter(
    (r) => !(invitation.etat === 'apercu' && invitation.apercu.id === r.id),
  );
  const invitationsRecues = (
    <InvitationsRecues
      port={port}
      invitations={recuesAffichees}
      bloque={bloque}
      surAcceptee={(mandat) => {
        setInvitation({ etat: 'acceptee', mandat });
        void relire();
      }}
      surRefusee={(i) => {
        setRecues((x) => x.filter((y) => y.id !== i.id));
        setInvitation({ etat: 'declinee', etablissement: i.etablissement });
        void relire();
      }}
    />
  );

  const mesAcces = mandats !== null && mandats.length > 0 && (
    <ul className="m-0 flex list-none flex-col gap-5 p-0" aria-label="Mes écoles">
      {ecolesDesMandats(mandats).map((ecole) => (
        <li key={ecole.etablissementId} className="flex flex-col gap-3">
          <ul className="m-0 flex list-none flex-col gap-3 p-0">
            {ecole.mandats.map((m) => (
              <li key={m.id}>
                <CarteMandat
                  aide={aide}
                  mandat={m}
                  nom={nommer(m.etablissementId, m.etablissement)}
                  bloque={bloque}
                  lire={async () => {
                    const p = m.siteId ? await port.permissions(m.siteId) : null;
                    void relire();
                    return p;
                  }}
                />
              </li>
            ))}
          </ul>
          {/* Ticket 291 : des accès limités à des sites seulement ; l'accès à tout l'établissement se demande par Contact. */}
          {ecole.mandats.some((m) => m.statut === 'actif') &&
            ecole.mandats.filter((m) => m.statut === 'actif').every((m) => m.siteId) && (
              <DemanderLAccesEtablissement
                aide={aide}
                etablissement={nommer(ecole.etablissementId, ecole.etablissement)}
              />
            )}
          <QuitterEcole
            port={port}
            ecole={{ ...ecole, etablissement: nommer(ecole.etablissementId, ecole.etablissement) }}
            bloque={bloque}
            surParti={(depart) => {
              // Le départ se dit une fois : la relecture ne le redit pas comme un accès « qui a pris fin ».
              const restants = (mandatsVus.current ?? []).filter(
                (m) => m.etablissementId !== ecole.etablissementId,
              );
              mandatsVus.current = restants;
              setMandats(restants);
              setSites((x) => x?.filter((y) => y.etablissementId !== ecole.etablissementId) ?? x);
              setAvis((x) => [
                ...x,
                `Vous avez quitté ${nommer(ecole.etablissementId, depart.etablissement || ecole.etablissement)}. Votre compte NTanova et vos autres écoles restent disponibles.`,
              ]);
              void relire();
            }}
            surPlusDAcces={() => void relire()}
          />
        </li>
      ))}
    </ul>
  );

  // Lot E : avec un accès actif et un site ouvert, le sas de travail (volet gauche, barre basse).
  if (aUnMandatActif && site) {
    return (
      <SiteOuvert
        key={site.siteId}
        port={port}
        compte={compte}
        site={site}
        nomEcole={nommer(site.etablissementId, site.etablissement)}
        details={details}
        sites={sitesOuverts}
        choisirSite={choisirSite}
        rubrique={rubrique}
        aller={aller}
        focusTitre={focusTitre}
        bloque={bloque}
        relireAcces={relireAcces}
        originePublique={originePublique}
        brouillons={brouillons}
        aide={aide}
        deconnecter={() => void deconnecter(false)}
        bandeaux={bandeaux}
        mandats={mandats ?? []}
        profil={profil}
        acces={
          <>
            {invitationsRecues}
            {mesAcces}
            <ContacterNTanova lien={aide} />
          </>
        }
        invitationsEnAttente={recuesAffichees.length}
      />
    );
  }

  return (
    <Cadre compte={compte} deconnecter={() => void deconnecter(false)}>
      <h1>Vos accès</h1>
      {bandeaux}
      {invitationsRecues}
      {mandats === null ? (
        verification === null && (
          <p className="text-muted-foreground" role="status">
            Lecture de vos accès…
          </p>
        )
      ) : mandats.length === 0 ? (
        <div className="flex flex-col gap-2">
          <p>
            Aucun accès d’école pour ce compte. Un accès s’ouvre sur invitation de NTanova, après
            vérification auprès de la direction de l’école.
          </p>
          {!aideDeLInvitation && <ContacterNTanova lien={aide} texte="Demander un accès" />}
        </div>
      ) : (
        mesAcces
      )}
      {!aideDeLInvitation && !aucunAcces && <ContacterNTanova lien={aide} />}
    </Cadre>
  );
}

/**
 * Le site ouvert dans le sas (lot E) : sa page est lue une fois pour les trois destinations ; `key={siteId}` la relit à
 * chaque changement de site, la saisie commencée restant gardée par site (`brouillons`, mémoire de l'onglet).
 */
function SiteOuvert({
  port,
  compte,
  site,
  nomEcole,
  details,
  sites,
  choisirSite,
  rubrique,
  aller,
  focusTitre,
  bloque,
  relireAcces,
  originePublique,
  brouillons,
  aide,
  deconnecter,
  bandeaux,
  acces,
  mandats,
  profil,
  invitationsEnAttente,
}: {
  port: PortEspaceEcole;
  compte: Utilisateur;
  site: SiteProposable;
  /** Le nom de l'école ouverte, distingué d'une homonyme. */
  nomEcole: string;
  details: Map<string, string | null>;
  sites: readonly SiteProposable[];
  choisirSite: (id: string, vers?: RubriqueEcole) => void;
  rubrique: RubriqueEcole;
  aller: (r: RubriqueEcole, rubriquePage?: RubriqueVitrine | null) => void;
  focusTitre: boolean;
  bloque: boolean;
  relireAcces: (avis?: string) => Promise<void>;
  originePublique: string;
  brouillons: Brouillons;
  /** Le lien vers Contact (« Demander un accès à une autre école »). */
  aide: string;
  deconnecter: () => void;
  bandeaux: ReactNode;
  acces: ReactNode;
  mandats: readonly MandatEcole[];
  profil: ProfilPartage;
  invitationsEnAttente: number;
}) {
  const etat = usePageDuSite({ port, siteId: site.siteId, relireAcces, brouillons });
  // La page publiée de CE site, lue une fois pour le cadre (ses cycles) et « Ma page » (ticket 291).
  const publiee = usePagePubliee(port, site.siteId);
  const cycles =
    publiee.lecture.etat === 'pret'
      ? cyclesDuSite(site.site, publiee.lecture.ecole?.niveaux)
      : null;
  // Lot 3 : le geste et sa phrase valent pour toutes les rubriques de la page (horaires, équipements).
  const geste = gesteDuSite(etat.lecture);
  const saisies = new Set([...brouillons.keys()].filter((id) => id !== site.siteId));

  let contenu: ReactNode;
  if (rubrique === 'profil') {
    contenu = (
      <>
        <TitreDestination titre="Mon profil" focus={focusTitre}>
          <p className="text-muted-foreground">{nomEcole}</p>
        </TitreDestination>
        <ProfilEcole
          port={port}
          compte={compte}
          etablissementId={site.etablissementId}
          etablissement={nomEcole}
          mandats={mandats}
          deconnecter={deconnecter}
          profil={profil}
        />
      </>
    );
  } else if (rubrique === 'acces') {
    contenu = (
      <>
        <TitreDestination titre="Accès et options" focus={focusTitre} />
        {acces}
      </>
    );
  } else if (rubrique === 'page') {
    contenu = (
      <>
        {/* Reprise du 05/12 : la page commence par sa couverture et le nom de l'école ; le titre reste lu. */}
        <TitreDestination
          titre="Ma page"
          focus={focusTitre}
          precision={`${nomEcole} · ${libelleSite(site)}`}
          masque
        />
        <MaPage
          port={port}
          siteId={site.siteId}
          etat={etat}
          bloque={bloque}
          relireAcces={relireAcces}
          originePublique={originePublique}
          allerSuivi={() => aller('suivi')}
          nomEcole={nomEcole}
          publiee={publiee}
          aide={aide}
          plusieursSites={
            sites.filter((s) => s.etablissementId === site.etablissementId).length > 1
          }
        />
      </>
    );
  } else if (rubrique === 'suivi') {
    contenu = (
      <>
        <TitreDestination titre="Suivi" focus={focusTitre}>
          <p className="text-muted-foreground">
            {nomEcole} · {libelleSite(site)}
          </p>
        </TitreDestination>
        <SuiviDuSite
          port={port}
          etat={etat}
          bloque={bloque}
          originePublique={originePublique}
          allerPage={() => aller('page')}
        />
      </>
    );
  } else if (rubrique === 'choisir') {
    contenu = (
      <>
        <TitreDestination titre="Quelle école, quel site ?" focus={focusTitre} />
        <ChoisirSite
          sites={sites}
          site={site}
          mandats={mandats}
          details={details}
          saisies={saisies}
          choisir={(id) => choisirSite(id, 'accueil')}
          aide={aide}
        />
      </>
    );
  } else {
    contenu = (
      <>
        <TitreDestination
          titre={nomEcole}
          precision={libelleSite(site)}
          focus={focusTitre}
          masqueAuTelephone
        >
          <p className="text-muted-foreground max-lg:hidden" aria-hidden>
            {libelleSite(site)}
          </p>
        </TitreDestination>
        {invitationsEnAttente > 0 && (
          <div className={cn(v2.bandeAttention, 'flex-col items-start gap-1')} role="status">
            <p>
              {invitationsEnAttente === 1
                ? 'Une invitation attend votre réponse.'
                : `${invitationsEnAttente} invitations attendent votre réponse.`}
            </p>
            <button type="button" className={v2.lien} onClick={() => aller('acces')}>
              Voir dans Accès et options
            </button>
          </div>
        )}
        <Accueil
          etat={etat}
          prenom={profil.resume?.nom?.trim().split(/\s+/)[0] || null}
          libelleDuSite={libelleSite(site)}
          originePublique={originePublique}
          aller={aller}
        />
      </>
    );
  }

  return (
    <CadreEcole
      compte={compte}
      site={site}
      sites={sites}
      choisirSite={choisirSite}
      saisies={saisies}
      details={details}
      rubrique={rubrique}
      aller={aller}
      compteurSuivi={geste === 'repondre' ? 1 : 0}
      deconnecter={deconnecter}
      cycles={cycles}
      aide={aide}
    >
      {bandeaux}
      {contenu}
    </CadreEcole>
  );
}

/** Un des trois chemins de l'entrée : un titre, ce qu'il faut faire. */
function Chemin({ titre, children }: { titre: string; children: ReactNode }) {
  return (
    <section
      className="flex flex-col gap-2 rounded-xl border border-border bg-card p-4"
      aria-label={titre}
    >
      <h2 className="m-0 font-serif text-xl font-bold">{titre}</h2>
      {children}
    </section>
  );
}

function Cadre({
  children,
  compte,
  deconnecter,
}: {
  children: ReactNode;
  compte?: Utilisateur;
  deconnecter?: () => void;
}) {
  return (
    <div className="min-h-dvh bg-background font-sans text-foreground">
      <header className="flex flex-wrap items-center gap-3 border-b border-border bg-card px-4 py-3">
        <a
          href="/"
          className="flex items-center gap-2 font-serif text-xl font-bold text-foreground no-underline"
        >
          <img src="/favicon.svg" alt="" width={36} height={28} />
          <span>NTanova</span>
        </a>
        <div className="ml-auto flex min-w-0 flex-wrap items-center gap-2">
          <a href="/mon-compte/" className={cn(v2.lien, 'text-sm')}>
            Mon compte
          </a>
          {compte && (
            <>
              <span className="min-w-0 text-sm [overflow-wrap:anywhere]" data-compte>
                Compte : <b>{compte.email ?? 'sans adresse'}</b>
              </span>
              <button type="button" className={v2.boutonSecondairePetit} onClick={deconnecter}>
                Se déconnecter<span className="sr-only"> de NTanova sur cet appareil</span>
              </button>
            </>
          )}
        </div>
      </header>
      <main className="mx-auto flex max-w-[36rem] flex-col gap-4 px-4 py-8 [&_h1]:m-0 [&_h1]:font-serif [&_h1]:text-[28px] [&_h1]:leading-tight [&_p]:m-0">
        {children}
      </main>
    </div>
  );
}

function Reseau({
  verification,
  relire,
}: {
  verification: Verification | null;
  relire: () => void;
}) {
  const enLigne = useEnLigne();
  if (verification?.etat === 'ok' && enLigne) return null;
  if (verification === null && enLigne) return null;
  return (
    <div className={cn(v2.bandeAttention, 'flex-col')} role="status">
      <p>
        {!enLigne || verification?.etat === 'hors_ligne'
          ? 'Pas de réseau : vos accès n’ont pas pu être vérifiés. Rien n’est possible tant qu’ils ne le sont pas.'
          : 'La vérification de vos accès a échoué. Rien n’est possible tant qu’ils ne le sont pas.'}
      </p>
      <button type="button" className={v2.lien} onClick={relire} disabled={!enLigne}>
        Vérifier à nouveau
      </button>
    </div>
  );
}

function ResultatInvitation({
  invitation,
  compte,
  aide,
  reessayer,
  accepter,
  bloque,
  changerDeCompte,
  abandonner,
  refuser,
  surRefusee,
}: {
  invitation: Invitation;
  compte: Utilisateur;
  aide: string;
  reessayer: (jeton: string) => void;
  accepter: (jeton: string) => void;
  bloque: boolean;
  changerDeCompte: () => Promise<void>;
  abandonner: () => void;
  refuser: (jeton: string) => Promise<void>;
  surRefusee: (etablissement: string) => void;
}) {
  switch (invitation.etat) {
    case 'a_reprendre':
      return (
        <div className={cn(v2.bandeAttention, 'flex-col gap-2')} role="status">
          <p>
            Une invitation d’école attend encore d’être acceptée dans cet onglet. Vous êtes connecté
            avec <b className="[overflow-wrap:anywhere]">{compte.email ?? 'sans adresse'}</b>.
          </p>
          <div className="flex flex-wrap gap-3">
            <button
              type="button"
              className={v2.boutonSecondairePetit}
              onClick={() => reessayer(invitation.jeton)}
            >
              Reprendre l’invitation
            </button>
            <button type="button" className={v2.lien} onClick={() => void changerDeCompte()}>
              Changer de compte
            </button>
            <button type="button" className={v2.lien} onClick={abandonner}>
              Abandonner
            </button>
          </div>
        </div>
      );
    case 'lecture':
      return (
        <p className="text-muted-foreground" role="status">
          Lecture de l’invitation…
        </p>
      );
    case 'apercu':
      return (
        <section
          className="flex flex-col gap-3 rounded-xl border-2 border-primary bg-card p-4"
          aria-labelledby="invitation-apercu"
        >
          <h2 id="invitation-apercu" className="m-0 font-serif text-xl font-bold">
            Votre invitation
          </h2>
          <p className="text-sm">
            NTanova a vérifié votre désignation auprès de l’établissement. Vérifiez ce qui sera
            ouvert pour <b className="[overflow-wrap:anywhere]">{compte.email}</b>, puis acceptez ou
            refusez.
          </p>
          <PerimetreInvitation {...invitation.apercu} />
          <button
            type="button"
            className={cn(v2.bouton, 'w-full')}
            disabled={bloque}
            onClick={() => accepter(invitation.jeton)}
          >
            Accepter
          </button>
          <RefuserInvitation
            etablissement={invitation.apercu.etablissement}
            bloque={bloque}
            refuser={() => refuser(invitation.jeton)}
            surRefusee={() => surRefusee(invitation.apercu.etablissement)}
          />
          <div className="flex flex-wrap gap-3">
            <button type="button" className={v2.lien} onClick={() => void changerDeCompte()}>
              Ce n’est pas mon compte
            </button>
            <button type="button" className={v2.lien} onClick={abandonner}>
              Répondre plus tard
            </button>
          </div>
        </section>
      );
    case 'en_cours':
      return (
        <p className="text-muted-foreground" role="status">
          Acceptation de l’invitation…
        </p>
      );
    case 'acceptee':
      return (
        <Bandeau ton="public" icone="coche">
          Invitation acceptée : votre accès est ouvert ({libelleRoleEcole[invitation.mandat.role]}).
        </Bandeau>
      );
    case 'declinee':
      return (
        <p className={v2.bandeAttention} role="status">
          Invitation de {invitation.etablissement} refusée. NTanova en est informée ; aucun accès
          n’est ouvert.
        </p>
      );
    case 'echec':
      return (
        <div className={cn(v2.bandeAttention, 'flex-col')} role="status">
          <p>
            {invitation.reseau
              ? 'Pas de réseau : l’invitation n’est pas encore acceptée.'
              : 'Le serveur n’a pas répondu : l’invitation n’est pas encore acceptée.'}
          </p>
          <div className="flex flex-wrap gap-3">
            <button type="button" className={v2.lien} onClick={() => reessayer(invitation.jeton)}>
              Réessayer
            </button>
            <button type="button" className={v2.lien} onClick={abandonner}>
              Abandonner
            </button>
          </div>
        </div>
      );
    case 'refusee':
      return (
        <div className="flex flex-col gap-2" role="alert">
          <Bandeau ton="erreur" icone="alerte">
            {phraseRefus[invitation.refus]}
          </Bandeau>
          {invitation.refus === 'autre_compte' && (
            <p className="text-sm">
              Compte connecté : <b className="[overflow-wrap:anywhere]">{compte.email}</b>.{' '}
              <button type="button" className={v2.lien} onClick={() => void changerDeCompte()}>
                Changer de compte
              </button>
            </p>
          )}
          <div className="flex flex-wrap gap-3">
            <ContacterNTanova lien={aide} texte="Demander un nouveau lien à NTanova" />
            <button type="button" className={v2.lien} onClick={abandonner}>
              Effacer cet avis
            </button>
          </div>
        </div>
      );
    case 'invalide':
      return (
        <div className="flex flex-col gap-2" role="alert">
          <Bandeau ton="erreur" icone="alerte">
            Ce lien d’invitation est incomplet. Rouvrez le lien reçu en entier, ou demandez-en un
            nouveau à NTanova.
          </Bandeau>
          <ContacterNTanova lien={aide} texte="Demander un nouveau lien à NTanova" />
        </div>
      );
    default:
      return null;
  }
}

function CarteMandat({
  mandat,
  nom,
  bloque,
  lire,
  aide,
}: {
  mandat: MandatEcole;
  /** Contact : en savoir plus sur une suspension. */
  aide: string;
  /** Le nom affiché, avec sa mention distinctive si une autre école porte le même. */
  nom: string;
  bloque: boolean;
  lire: () => Promise<Permissions | null>;
}) {
  const [permis, setPermis] = useState<Permissions | null | 'erreur'>(null);
  const [enCours, setEnCours] = useState(false);
  const suspendu = mandat.statut === 'suspendu';
  const portee = porteeDuMandat(mandat);
  return (
    <article
      className="flex flex-col gap-2 rounded-xl border border-border bg-card p-4"
      aria-label={perimetreDuMandat(mandat)}
    >
      <h2 className="m-0 font-serif text-xl font-bold">{nom}</h2>
      <p className="font-bold" data-portee>
        {portee.portee}
      </p>
      <p className="flex flex-wrap gap-2">
        <span className={v2.pastilleNeutre}>{libelleRoleEcole[mandat.role]}</span>
        {mandat.role === 'tient_la_page' && mandat.delegationContact && (
          <span className={v2.pastilleNeutre}>Délégation numéro public</span>
        )}
        {suspendu && <span className={v2.pastilleAttention}>Suspendu par NTanova</span>}
      </p>
      <p className="text-sm text-muted-foreground">Ouvert le {dateLongue(mandat.accordeLe)}</p>
      {/* Ticket 291 : la portée dite en clair, avant la vérification par la base. Suspendu : aucun droit n'est annoncé
          (la base exige un accès actif, `school_membership_allows`). */}
      {!suspendu && (
        <div className="grid gap-3 text-sm sm:grid-cols-2">
          <div className="flex flex-col gap-1">
            <h3 className="m-0 text-sm font-bold">Cet accès permet</h3>
            <ul className="m-0 flex list-disc flex-col gap-1 pl-5" aria-label="Cet accès permet">
              {portee.permet.map((t) => (
                <li key={t}>{t}</li>
              ))}
            </ul>
          </div>
          <div className="flex flex-col gap-1">
            <h3 className="m-0 text-sm font-bold">Il ne permet pas</h3>
            <ul className="m-0 flex list-disc flex-col gap-1 pl-5" aria-label="Il ne permet pas">
              {portee.nePermetPas.map((t) => (
                <li key={t}>{t}</li>
              ))}
            </ul>
          </div>
        </div>
      )}
      {mandat.siteId && !suspendu && (
        <div className="flex flex-col gap-2">
          <button
            type="button"
            className={cn(v2.boutonSecondairePetit, 'w-fit')}
            aria-busy={enCours || undefined}
            disabled={bloque || enCours}
            onClick={async () => {
              setEnCours(true);
              try {
                setPermis(await lire());
              } catch {
                setPermis('erreur');
              } finally {
                setEnCours(false);
              }
            }}
          >
            {enCours ? 'Vérification…' : 'Ce que cet accès permet'}
          </button>
          {permis === 'erreur' && (
            <p className={v2.erreur} role="alert">
              La vérification a échoué. Vérifiez le réseau, puis réessayez.
            </p>
          )}
          {!bloque && permis && permis !== 'erreur' && (
            <ul
              className="m-0 flex list-none flex-col gap-1 p-0 text-sm"
              aria-label="Ce que cet accès permet, vérifié à l’instant"
            >
              {GESTES_ECOLE.map((g) => (
                <li key={g}>
                  {permis[g] ? '✓ ' : '✗ '}
                  {libelleGeste[g]}
                  {!permis[g] && <span className="sr-only"> : non</span>}
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
      {suspendu && (
        <div className="flex flex-col gap-1 text-sm" data-acces-suspendu>
          <p>Rien n’est possible avec cet accès tant que NTanova ne l’a pas rétabli.</p>
          <p>
            Pendant la suspension, cet accès n’ouvre pas la page de l’école : vous ne pouvez ni la
            lire ici ni proposer de correction, ni le mot de la direction. Vous pouvez toujours
            quitter cette école.
          </p>
          <a
            className={cn(v2.lien, 'min-h-11 w-fit py-2')}
            href={aide}
            target="_blank"
            rel="noopener"
          >
            Écrire à NTanova pour en savoir plus<span className="sr-only"> (nouvel onglet)</span>
          </a>
        </div>
      )}
    </article>
  );
}

/**
 * Joindre NTanova : la page Contact (fondateur, 02/12/2026), qui propose le formulaire et les canaux configurés, dont WhatsApp.
 */
function ContacterNTanova({
  lien,
  texte = 'Écrire à NTanova',
  nouvelOnglet = true,
}: {
  lien: string;
  texte?: string;
  nouvelOnglet?: boolean;
}) {
  return (
    <a
      className={cn(v2.lien, 'w-fit')}
      href={lien}
      {...(nouvelOnglet ? { target: '_blank', rel: 'noopener' } : {})}
    >
      {texte}
      {nouvelOnglet && <span className="sr-only"> (nouvel onglet)</span>}
    </a>
  );
}
