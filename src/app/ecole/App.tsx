/**
 * L'espace école (`/mon-ecole/`, lot 1 SaaS, ticket 254 ; lot 2, ticket 258 ; retours essai lot 2) :
 * - la session vit dans le seul onglet (`sessionStorage`, jamais `localStorage` ni IndexedDB) : actualiser (F5) ou
 *   passer de « Mon compte » à « Mon école » retrouve le même compte, le même site et la rubrique en cours, avec des
 *   données relues en ligne ; un autre onglet part déconnecté, fermer l'onglet ou le navigateur efface la session ;
 * - le compte connecté est toujours affiché, avec « Se déconnecter » (qui marche même hors ligne et ferme les autres
 *   onglets ouverts sur l'espace école) ;
 * - une invitation pas encore acceptée reste dans `sessionStorage` le temps de la connexion ou d'une actualisation, puis
 *   en est effacée dès l'acceptation, l'abandon ou la déconnexion ; un lien à jeton montre l'établissement, le site et le
 *   rôle avant « Accepter » (retours d'essai, session 3), et les invitations reçues à l'adresse du compte se lisent ici aussi ;
 * - les accès sont relus EN LIGNE à l'ouverture, après F5, au retour sur l'écran et avant chaque geste ;
 * - rien ici ne touche la session ni les fiches de l'espace relais ;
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
  perimetreDuMandat,
  GESTES_ECOLE,
  type ApercuInvitation,
  type InvitationRecue,
  type MandatAccepte,
  type MandatEcole,
  type Permissions,
  type PortEspaceEcole,
} from '../../modele/espace-ecole';
import { ErreurReseau, type Utilisateur } from '../../modele/ports';
import { dateLongue } from '../../modele/pointe-noire';
import { obtenirEspaceEcole } from '../../infra/index';
import { BoutonGoogle, useEnLigne } from '../commun/BoutonGoogle';
import { MaPage } from './MaPage';
import {
  InvitationsRecues,
  PerimetreInvitation,
  RefuserInvitation,
  phraseRefus,
} from './InvitationsRecues';
import { QuitterEcole } from './QuitterEcole';
import type { RefusInvitation } from '../../modele/espace-ecole';
import {
  CANAL_SESSION_ECOLE,
  ecrireEtatOnglet,
  ecrireInvitationOnglet,
  effacerEtatOnglet,
  effacerInvitationOnglet,
  lireEtatOnglet,
  lireInvitationOnglet,
  type MessageCanalEcole,
  type RubriqueEcole,
} from './session-onglet';
import { Bandeau } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';
import { PUBLIC_ADAPTATEUR } from 'astro:env/client';
import '@/ui/shadcn/theme.css';

// Le jeton est lu au chargement (et à chaque nouveau lien ouvert dans l'onglet), puis retiré de l'adresse : barre
// d'adresse, historique, partage de l'onglet. Tant qu'il n'est pas accepté, il reste en `sessionStorage` pour survivre à F5.
function retirerDuFragment(): string | 'invalide' | null {
  const jeton = lireJetonDuFragment(location.hash);
  if (location.hash) history.replaceState(history.state, '', location.pathname + location.search);
  return jeton;
}

/** Pourquoi l'écran de connexion revient : il le dit en une phrase. */
type Fin = 'deconnexion' | 'expiree' | 'ailleurs' | 'autre_onglet' | null;
const phraseFin: Record<Exclude<Fin, null>, string> = {
  deconnexion: 'L’espace école est fermé sur cet appareil.',
  expiree: 'Votre session a pris fin. Reconnectez-vous pour continuer.',
  ailleurs:
    'Une autre personne s’est connectée à l’espace école sur cet appareil. Reconnectez-vous pour continuer.',
  autre_onglet: 'L’espace école a été fermé dans un autre onglet.',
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
  const [rubrique, setRubrique] = useState<RubriqueEcole>('tout');
  const mandatsVus = useRef<MandatEcole[] | null>(null);
  const canal = useRef<BroadcastChannel | null>(null);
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
      setRubrique('tout');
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
    [port],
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
          const [lus, invitationsLues] = await Promise.all([p.mesMandats(), p.mesInvitations()]);
          if (!toujoursLa()) return;
          setRecues(invitationsLues);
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
        setRubrique(etat.rubrique);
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
    setFin(null);
    if (c) {
      const etat = lireEtatOnglet(c.id);
      setSiteChoisi(etat.siteId);
      setRubrique(etat.rubrique);
      canal.current?.postMessage({ type: 'connexion', compte: c.id } satisfies MessageCanalEcole);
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
      const fermeture = port.session.deconnecter();
      canal.current?.postMessage({ type: 'fin' } satisfies MessageCanalEcole);
      vider('deconnexion', garderInvitation, false);
      await fermeture;
    },
    [port, vider],
  );

  const abandonnerInvitation = useCallback(() => {
    effacerInvitationOnglet();
    setInvitation({ etat: 'aucune' });
  }, []);

  // La fin de session sans geste (jeton expiré, session close par Supabase Auth).
  useEffect(() => port?.surFinDeSession(() => vider('expiree', true)), [port, vider]);

  // Les autres onglets de l'appareil : une déconnexion les ferme, une autre personne qui se connecte aussi.
  useEffect(() => {
    if (!port || typeof BroadcastChannel === 'undefined') return;
    const c = new BroadcastChannel(CANAL_SESSION_ECOLE);
    canal.current = c;
    c.onmessage = (ev: MessageEvent<MessageCanalEcole>) => {
      const moi = port.compte();
      if (!moi) return;
      if (ev.data.type === 'fin') vider('autre_onglet', false);
      else if (ev.data.type === 'connexion' && ev.data.compte !== moi.id) vider('ailleurs', false);
    };
    return () => {
      c.close();
      canal.current = null;
    };
  }, [port, vider]);

  // Un lien d'invitation ouvert alors que la page est déjà là (seul le fragment change : pas de rechargement).
  useEffect(() => {
    const nouveauLien = () => {
      if (!initialise.current) return;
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
          Sur un téléphone partagé : la connexion ne reste que dans cet onglet. Fermez l’onglet ou
          déconnectez-vous en partant.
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
  const montrerAcces = !aUnMandatActif || rubrique !== 'horaires';
  const montrerMaPage = aUnMandatActif && rubrique !== 'acces';

  const changerRubrique = (prochaine: RubriqueEcole) => {
    setRubrique(prochaine);
    sauvegarderNavigation(compte, siteChoisi, prochaine);
  };

  return (
    <Cadre compte={compte} deconnecter={() => void deconnecter(false)}>
      <h1>Vos accès</h1>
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
        bloque={!enLigne || verification?.etat !== 'ok'}
        changerDeCompte={() => deconnecter(true)}
        abandonner={abandonnerInvitation}
        refuser={(jeton) => port.refuserInvitation(jeton)}
        surRefusee={(etablissement) => {
          effacerInvitationOnglet();
          setInvitation({ etat: 'declinee', etablissement });
          void relire();
        }}
      />
      <InvitationsRecues
        port={port}
        invitations={recues.filter(
          (r) => !(invitation.etat === 'apercu' && invitation.apercu.id === r.id),
        )}
        bloque={!enLigne || verification?.etat !== 'ok'}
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
      {aUnMandatActif && (
        <nav
          aria-label="Rubriques de mon école"
          className="flex flex-wrap gap-2"
          data-rubrique-active={rubrique}
        >
          {(
            [
              ['tout', 'Vue complète'],
              ['horaires', 'Ma page · Horaires'],
              ['acces', 'Mes accès'],
            ] as const
          ).map(([cle, libelle]) => (
            <button
              key={cle}
              type="button"
              aria-pressed={rubrique === cle}
              className={
                rubrique === cle
                  ? cn(
                      v2.boutonSecondairePetit,
                      'border-primary bg-primary text-primary-foreground',
                    )
                  : v2.boutonSecondairePetit
              }
              onClick={() => changerRubrique(cle)}
            >
              {libelle}
            </button>
          ))}
        </nav>
      )}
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
        montrerAcces && (
          <ul className="m-0 flex list-none flex-col gap-5 p-0" aria-label="Mes écoles">
            {ecolesDesMandats(mandats).map((ecole) => (
              <li key={ecole.etablissementId} className="flex flex-col gap-3">
                <ul className="m-0 flex list-none flex-col gap-3 p-0">
                  {ecole.mandats.map((m) => (
                    <li key={m.id}>
                      <CarteMandat
                        mandat={m}
                        bloque={!enLigne || verification?.etat !== 'ok'}
                        lire={async () => {
                          const p = m.siteId ? await port.permissions(m.siteId) : null;
                          void relire();
                          return p;
                        }}
                      />
                    </li>
                  ))}
                </ul>
                <QuitterEcole
                  port={port}
                  ecole={ecole}
                  bloque={!enLigne || verification?.etat !== 'ok'}
                  surParti={(depart) => {
                    // Le départ se dit une fois : la relecture ne le redit pas comme un accès « qui a pris fin ».
                    const restants = (mandatsVus.current ?? []).filter(
                      (m) => m.etablissementId !== ecole.etablissementId,
                    );
                    mandatsVus.current = restants;
                    setMandats(restants);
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
        )
      )}
      {montrerMaPage && (
        <MaPage
          port={port}
          cle={mandats!.map((m) => `${m.id}:${m.statut}`).join()}
          bloque={!enLigne || verification?.etat !== 'ok'}
          relireAcces={relire}
          originePublique={originePublique}
          siteInitial={siteChoisi}
          surChoixSite={(id) => {
            setSiteChoisi(id);
            sauvegarderNavigation(compte, id, rubrique);
          }}
        />
      )}
      {!aideDeLInvitation && !aucunAcces && <ContacterNTanova lien={aide} />}
    </Cadre>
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
                Se déconnecter<span className="sr-only"> de Mon compte et de Mon école</span>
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
  bloque,
  lire,
}: {
  mandat: MandatEcole;
  bloque: boolean;
  lire: () => Promise<Permissions | null>;
}) {
  const [permis, setPermis] = useState<Permissions | null | 'erreur'>(null);
  const [enCours, setEnCours] = useState(false);
  const suspendu = mandat.statut === 'suspendu';
  return (
    <article
      className="flex flex-col gap-2 rounded-xl border border-border bg-card p-4"
      aria-label={perimetreDuMandat(mandat)}
    >
      <h2 className="m-0 font-serif text-xl font-bold">{mandat.etablissement}</h2>
      <p>{mandat.site ? `Site : ${mandat.site}` : 'Tous les sites de l’établissement'}</p>
      <p className="flex flex-wrap gap-2">
        <span className={v2.pastilleNeutre}>{libelleRoleEcole[mandat.role]}</span>
        {suspendu && <span className={v2.pastilleAttention}>Suspendu par NTanova</span>}
      </p>
      <p className="text-sm text-muted-foreground">Ouvert le {dateLongue(mandat.accordeLe)}</p>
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
        <p className="text-sm">
          Rien n’est possible avec cet accès tant que NTanova ne l’a pas rétabli.
        </p>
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
