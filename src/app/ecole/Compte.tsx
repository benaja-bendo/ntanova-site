/**
 * L'écran « Mon compte » (`/mon-compte/`, retours essai lot 2) :
 * - « Créer mon compte », « Me connecter » et retour d'une personne déjà connectée, en réutilisant Google et
 *   `public.profiles` (profil neutre : sans candidature relais ni droit scolaire automatique après G12) ;
 * - partage la session propre à l'onglet (`sessionStorage`, jamais `localStorage` ni IndexedDB) avec `/mon-ecole/` :
 *   une personne mandatée passe de « Mon compte » à « Mon école » (et au site choisi) sans se reconnecter ;
 * - affiche l'adresse connectée, les accès réels (écoles, relais, administration avec sa double vérification) et
 *   « Se déconnecter » (qui marche même hors ligne et ferme les autres onglets ouverts) ;
 * - l'annuaire reste librement consultable sans compte ; rien ici ne touche les brouillons du relais ;
 * - « Invitations reçues » (retours d'essai, session 3) : les invitations à l'adresse confirmée du compte, relues à
 *   l'ouverture, après F5 et au retour sur l'écran ; le courrier d'invitation mène ici, sans jeton.
 * - « Mes espaces » (lot A, retours de production du 03/12) : au premier écran, l'administration, l'espace relais, l'école ou
 *   le site à ouvrir, puis pour un profil simple l'annuaire, « Demander un accès » et « Devenir relais NTanova » (la
 *   candidature ne part qu'à « Envoyer ma candidature », `apply_as_relay`). L'identité n'est écrite qu'une fois, dans
 *   l'en-tête. Trois lectures indépendantes (accès NTanova, écoles, invitations) : une panne ne masque que sa rubrique,
 *   qui le dit avec « Réessayer ». « Ouvrir l'administration » note le compte choisi (`compte-choisi.ts`) : l'admin
 *   propose de changer de compte si le sien diffère.
 */
import { useCallback, useEffect, useId, useRef, useState, type ReactNode } from 'react';
import {
  changementsDesMandats,
  libelleRoleEcole,
  perimetreDuMandat,
  libelleRoleEcole as libelleRole,
  type InvitationRecue,
  type MandatEcole,
  type PortEspaceEcole,
  type ResumeCompte,
} from '../../modele/espace-ecole';
import type { SiteProposable } from '../../modele/vitrine-ecole';
import { ErreurReseau, type Utilisateur } from '../../modele/ports';
import { obtenirEspaceEcole } from '../../infra/index';
import { BoutonGoogle, useEnLigne } from '../commun/BoutonGoogle';
import { noterCompteChoisi, oublierCompteChoisi } from '../commun/compte-choisi';
import { InvitationsRecues } from './InvitationsRecues';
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
  const [envoiRelais, setEnvoiRelais] = useState(false);
  const [erreurRelais, setErreurRelais] = useState<string | null>(null);
  const envoiEnCours = useRef(false);
  const [avis, setAvis] = useState<string[]>([]);
  const [invitationEnAttente, setInvitationEnAttente] = useState<boolean>(false);
  const [acceptee, setAcceptee] = useState<string | null>(null);
  const enLigne = useEnLigne();
  const mandatsVus = useRef<MandatEcole[] | null>(null);
  const canal = useRef<BroadcastChannel | null>(null);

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
      oublierCompteChoisi();
      setAvis([]);
      setInvitationEnAttente(false);
      setAcceptee(null);
      setFin(raison);
    },
    [port],
  );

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
        const [info, ecoles, recues] = await Promise.allSettled([
          p.monCompte(),
          Promise.all([p.mesMandats(), p.sitesProposables()]),
          p.mesInvitations(),
        ]);
        if (!toujoursLa()) return;
        if (info.status === 'fulfilled') {
          setResume(info.value);
          setLectureCompte('ok');
        } else setLectureCompte(lectureEchouee(info.reason));
        if (ecoles.status === 'fulfilled') {
          const [lus, sitesLus] = ecoles.value;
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
        } else setLectureEcoles(lectureEchouee(ecoles.reason));
        if (recues.status === 'fulfilled') {
          setInvitations(recues.value);
          setLectureInvitations('ok');
        } else setLectureInvitations(lectureEchouee(recues.reason));
      } while (enCours.encore && toujoursLa());
    } finally {
      if (lecture.current === enCours) lecture.current = null;
    }
  }, []);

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

  const changerDeCompte = useCallback(async () => {
    if (!port) return;
    const fermeture = port.session.deconnecter();
    canal.current?.postMessage({ type: 'fin' } satisfies MessageCanalEcole);
    vider(null, false);
    setMode('connexion');
    await fermeture;
  }, [port, vider]);

  // « Envoyer ma candidature » : le seul geste qui crée une candidature relais. Un double appui n'envoie qu'une fois (et la
  // base rejoue `apply_as_relay` sans doublon) ; la réponse dit le statut réel (en attente, actif ou suspendu).
  const envoyerCandidature = async () => {
    if (!port || envoiEnCours.current) return;
    envoiEnCours.current = true;
    setEnvoiRelais(true);
    setErreurRelais(null);
    try {
      const statut = await port.devenirRelais();
      setResume((r) => (r ? { ...r, relais: statut } : r));
      setDevenirOuvert(false);
    } catch (e) {
      setErreurRelais(
        e instanceof ErreurReseau || !navigator.onLine
          ? 'Sans réseau, la candidature ne part pas. Réessayez avec du réseau.'
          : 'La candidature n’est pas partie. Réessayez.',
      );
    } finally {
      envoiEnCours.current = false;
      setEnvoiRelais(false);
    }
  };

  const ouvrirMonEcole = (siteId: string | null) => {
    if (compte) ecrireEtatOnglet(compte.id, { siteId, rubrique: 'tout' });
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

  return (
    <CadreCompte compte={compte} deconnecter={() => void deconnecter()}>
      <h1>Mon compte</h1>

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

      {acceptee && (
        <p className={v2.bandeSucces} role="status">
          Invitation acceptée : votre accès à {acceptee} est ouvert.
        </p>
      )}

      <section className={v2.carte} aria-labelledby="compte-espaces">
        <h2 id="compte-espaces" className={v2.titreSection}>
          Mes espaces
        </h2>
        {enLecture && (
          <p className="text-sm text-muted-foreground" role="status">
            Lecture de vos accès…
          </p>
        )}
        <ul className="m-0 flex list-none flex-col gap-2 p-0">
          {resume?.admin && (
            <li>
              <LienEspace
                href="/admin/"
                titre="Ouvrir l’administration"
                detail="Administration NTanova : elle vérifie elle-même votre accès et votre second facteur."
                surClic={() => noterCompteChoisi(compte)}
              />
            </li>
          )}
          {resume?.relais === 'actif' && (
            <li>
              <LienEspace href="/relais/" titre="Ouvrir l’espace relais" detail="Relais actif" />
            </li>
          )}
          {resume?.relais === 'en_attente' && (
            <li className={cn(v2.motifPile, 'text-sm')}>
              <b>Candidature envoyée</b>
              <span>
                Votre candidature relais attend NTanova, qui vous contacte pour la formation avant
                d’activer votre accès.
              </span>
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

          {sitesActifs.length === 1 ? (
            <li>
              <LienEspace
                titre="Ouvrir Mon école"
                detail={nomDuSite(sitesActifs[0]!)}
                desactive={bloqueEcoles}
                surClic={() => ouvrirMonEcole(sitesActifs[0]!.siteId)}
              />
            </li>
          ) : sitesActifs.length > 1 ? (
            <li className="flex flex-col gap-2">
              <b id="compte-choisir-site" className="text-[17px]">
                Choisir mon école ou mon site
              </b>
              <ul
                className="m-0 flex list-none flex-col gap-2 p-0"
                aria-label="Sites accessibles dans Mon école"
              >
                {sitesActifs.map((s) => (
                  <li key={s.siteId}>
                    <LienEspace
                      titre={nomDuSite(s)}
                      desactive={bloqueEcoles}
                      surClic={() => ouvrirMonEcole(s.siteId)}
                    />
                  </li>
                ))}
              </ul>
            </li>
          ) : (
            mandatsLus.length > 0 && (
              <li className={cn(v2.motifPile, 'text-sm')}>
                {mandatsLus.map((m) => (
                  <span key={m.id} className="flex flex-wrap items-center gap-2">
                    <b>{perimetreDuMandat(m)}</b>
                    <span className={v2.pastilleNeutre}>{libelleRoleEcole[m.role]}</span>
                    {m.statut === 'suspendu' && (
                      <span className={v2.pastilleAttention}>Suspendu par NTanova</span>
                    )}
                  </span>
                ))}
                <a className={v2.lien} href="/mon-ecole/">
                  Voir le détail dans Mon école
                </a>
              </li>
            )
          )}

          {invitations.length > 0 && (
            <li>
              <LienEspace
                href="#invitations-recues"
                titre={
                  invitations.length === 1
                    ? 'Répondre à mon invitation'
                    : `Répondre à mes ${invitations.length} invitations`
                }
                detail="Une invitation n’ouvre un accès qu’après « Accepter »."
              />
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
                    Vous allez à la rencontre des écoles pour relever leurs informations. NTanova
                    vous forme avant d’activer votre accès et relit les fiches avant publication.
                  </p>
                  <a className={v2.lien} href="/guide-relais/">
                    Lire le guide du relais
                  </a>
                  <button
                    type="button"
                    className={cn(v2.bouton, 'w-full')}
                    disabled={envoiRelais || !enLigne}
                    onClick={() => void envoyerCandidature()}
                  >
                    {envoiRelais ? 'Envoi de la candidature…' : 'Envoyer ma candidature'}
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

          {lectureEcoles === 'ok' && mandatsLus.length === 0 && (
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

      <InvitationsRecues
        port={port}
        invitations={invitations}
        bloque={bloqueInvitations}
        surAcceptee={(m, i) => {
          setAcceptee(
            `${i.site ? `${i.etablissement} · ${i.site}` : i.etablissement} (${libelleRole[m.role]})`,
          );
          setInvitations((x) => x.filter((y) => y.id !== i.id));
          void relire();
        }}
      />

      <section
        className="flex flex-col gap-2 rounded-xl border border-border bg-card p-4"
        aria-labelledby="compte-appareil"
      >
        <h2 id="compte-appareil" className={v2.titreSection}>
          Sur cet appareil
        </h2>
        {lectureInvitations === 'ok' && invitations.length === 0 && mandatsLus.length === 0 && (
          <p className="text-sm">
            Une invitation reçue par courrier s’affiche dans Mon compte quand vous êtes connecté
            avec l’adresse qui l’a reçue. Ce n’est pas la bonne adresse&nbsp;? Changez de compte.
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
          className={cn(v2.boutonSecondairePetit, 'w-fit')}
          onClick={() => void changerDeCompte()}
        >
          Changer de compte
        </button>
      </section>
    </CadreCompte>
  );
}

function CadreCompte({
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
        {compte && (
          <div className="ml-auto flex min-w-0 flex-wrap items-center gap-2">
            <span className="min-w-0 text-sm [overflow-wrap:anywhere]" data-compte>
              Compte : <b>{compte.email ?? 'sans adresse'}</b>
            </span>
            <button type="button" className={v2.boutonSecondairePetit} onClick={deconnecter}>
              Se déconnecter<span className="sr-only"> de Mon compte et de Mon école</span>
            </button>
          </div>
        )}
      </header>
      <main className="mx-auto flex max-w-[36rem] flex-col gap-4 px-4 py-8 [&_h1]:m-0 [&_h1]:font-serif [&_h1]:text-[28px] [&_h1]:leading-tight [&_p]:m-0">
        {children}
      </main>
    </div>
  );
}

const classeEspace =
  'flex min-h-14 w-full cursor-pointer items-center gap-3 rounded-lg border border-border bg-background px-3 py-2 text-left font-sans text-foreground no-underline outline-none focus-visible:ring-[3px] focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-60';

const nomDuSite = (s: SiteProposable) =>
  s.site ? `${s.etablissement} · ${s.site}` : s.etablissement;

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
}: {
  href?: string;
  titre: string;
  detail?: string;
  desactive?: boolean;
  surClic?: () => void;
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
