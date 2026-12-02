/**
 * L'espace école (`/mon-ecole/`, lot 1 SaaS, ticket 254) : l'invitation nominative, la connexion, l'acceptation et la
 * lecture des accès (mandats). Lot 2 (ticket 258) : « Ma page » propose une correction des horaires, relue par NTanova
 * avant de paraître (`MaPage.tsx`) ; rien ne s'écrit ici sur la fiche.
 *
 * La règle du téléphone partagé (`docs` du dépôt `ntanova`, vision SaaS, § 3) :
 * - la session et ce que l'écran montre ne vivent qu'en MÉMOIRE, dans cet onglet ; fermer l'onglet, recharger ou quitter
 *   la page (retour arrière compris) demande une nouvelle connexion ;
 * - le compte connecté est toujours affiché, avec « Se déconnecter » ; se déconnecter ferme aussi l'espace école des
 *   autres onglets de l'appareil, et une autre personne qui se connecte ailleurs ferme celui-ci ;
 * - les accès sont relus EN LIGNE à l'ouverture, au retour sur l'écran et avant chaque geste qui en dépend : un retrait
 *   par NTanova vaut tout de suite, session ouverte comprise ;
 * - rien ici ne touche la session ni les fiches de l'espace relais.
 *
 * L'entrée (étape 8, 02/12/2026) : sans invitation, l'écran distingue trois chemins. « J'ai reçu une invitation » explique
 * comment rouvrir le lien reçu ; « J'ai déjà un accès » montre la connexion ; « Demander un accès » mène à Contact. Une
 * invitation reçue ouvre directement son parcours. Toute aide vers NTanova passe par Contact (fondateur, 02/12), un seul lien
 * par état ; connecté ou avec une invitation en attente, elle s'ouvre dans un nouvel onglet : la session et le jeton ne vivent
 * qu'en mémoire, dans celui-ci.
 */
import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import {
  ErreurInvitation,
  changementsDesMandats,
  libelleGeste,
  libelleRoleEcole,
  lireJetonDuFragment,
  perimetreDuMandat,
  GESTES_ECOLE,
  type MandatAccepte,
  type MandatEcole,
  type Permissions,
  type PortEspaceEcole,
  type RefusInvitation,
} from '../../modele/espace-ecole';
import { ErreurReseau, type Utilisateur } from '../../modele/ports';
import { dateLongue } from '../../modele/pointe-noire';
import { obtenirEspaceEcole } from '../../infra/index';
import { BoutonGoogle, useEnLigne } from '../commun/BoutonGoogle';
import { MaPage } from './MaPage';
import { Bandeau } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';
import { PUBLIC_ADAPTATEUR } from 'astro:env/client';
import '@/ui/shadcn/theme.css';

const CANAL = 'ntanova-ecole';
type MessageCanal = { type: 'fin' } | { type: 'connexion'; compte: string };

// Le jeton est lu au chargement (et à chaque nouveau lien ouvert dans l'onglet), puis retiré de l'adresse : barre
// d'adresse, historique, partage de l'onglet. Il ne reste qu'en mémoire.
function retirerDuFragment(): string | 'invalide' | null {
  const jeton = lireJetonDuFragment(location.hash);
  if (location.hash) history.replaceState(history.state, '', location.pathname + location.search);
  return jeton;
}
/** Pourquoi l'écran de connexion revient : il le dit en une phrase. */
type Fin = 'deconnexion' | 'expiree' | 'ailleurs' | 'autre_onglet' | 'retour' | null;
const phraseFin: Record<Exclude<Fin, null>, string> = {
  deconnexion: 'L’espace école est fermé sur cet appareil.',
  expiree: 'Votre session a pris fin. Reconnectez-vous pour continuer.',
  ailleurs:
    'Une autre personne s’est connectée à l’espace école sur cet appareil. Reconnectez-vous pour continuer.',
  autre_onglet: 'L’espace école a été fermé dans un autre onglet.',
  retour: 'Vous avez quitté la page : reconnectez-vous pour continuer.',
};

type Invitation =
  | { etat: 'aucune' }
  | { etat: 'invalide' }
  | { etat: 'a_accepter'; jeton: string }
  | { etat: 'en_cours'; jeton: string }
  | { etat: 'echec'; jeton: string; reseau: boolean }
  | { etat: 'acceptee'; mandat: MandatAccepte }
  | { etat: 'refusee'; refus: RefusInvitation; jeton: string };

type Verification = { etat: 'ok'; le: Date } | { etat: 'hors_ligne' } | { etat: 'erreur' };

export default function App({ aide }: { aide: string }) {
  const [port, setPort] = useState<PortEspaceEcole | null>(null);
  const [compte, setCompte] = useState<Utilisateur | null>(null);
  const [fin, setFin] = useState<Fin>(null);
  const [dejaUnAcces, setDejaUnAcces] = useState(false);
  const zoneConnexion = useRef<HTMLDivElement>(null);
  const [invitation, setInvitation] = useState<Invitation>({ etat: 'aucune' });
  const tentativeInvitation = useRef(0);
  const enLigne = useEnLigne();
  const [mandats, setMandats] = useState<MandatEcole[] | null>(null);
  const [verification, setVerification] = useState<Verification | null>(null);
  const [avis, setAvis] = useState<string[]>([]);
  const mandatsVus = useRef<MandatEcole[] | null>(null);
  const canal = useRef<BroadcastChannel | null>(null);

  useEffect(() => {
    void obtenirEspaceEcole().then(setPort);
  }, []);

  /** Vide l'écran : plus rien de l'école en mémoire (le jeton d'une invitation pas encore acceptée reste). */
  const vider = useCallback(
    (raison: Fin) => {
      port?.oublier();
      tentativeInvitation.current += 1;
      setCompte(null);
      setMandats(null);
      mandatsVus.current = null;
      setVerification(null);
      setAvis([]);
      setFin(raison);
      setInvitation((i) =>
        i.etat === 'acceptee'
          ? { etat: 'aucune' }
          : i.etat === 'en_cours'
            ? { etat: 'a_accepter', jeton: i.jeton }
            : i,
      );
    },
    [port],
  );

  // Relit les accès en ligne. Ce qui a changé depuis la dernière lecture se dit (un accès retiré, suspendu, rétabli).
  // Une lecture demandée pendant une autre est rejouée après elle ; une réponse arrivée après une déconnexion ou un
  // changement de compte est jetée : elle ne doit jamais montrer les accès d'une autre personne.
  const lecture = useRef<{ compte: Utilisateur; encore: boolean } | null>(null);
  const relire = useCallback(async (): Promise<void> => {
    const moi = port?.compte();
    if (!port || !moi) return;
    if (lecture.current?.compte === moi) {
      lecture.current.encore = true;
      return;
    }
    const enCours = { compte: moi, encore: false };
    lecture.current = enCours;
    const toujoursLa = () => port.compte() === moi;
    try {
      do {
        enCours.encore = false;
        try {
          const lus = await port.mesMandats();
          if (!toujoursLa()) return;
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
          // La session perdue a déjà vidé l'écran (surFinDeSession) ; sans réseau, l'écran le dit et ne permet rien.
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
  }, [port]);

  const accepter = useCallback(
    async (jeton: string) => {
      const moi = port?.compte();
      if (!port || !moi) return;
      const tentative = ++tentativeInvitation.current;
      const toujoursLa = () => port.compte() === moi && tentativeInvitation.current === tentative;
      setInvitation({ etat: 'en_cours', jeton });
      try {
        const mandat = await port.accepterInvitation(jeton);
        if (!toujoursLa()) return;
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
      await relire();
    },
    [port, relire],
  );

  // Après la connexion : l'invitation en attente s'accepte, puis les accès se lisent.
  const surConnexion = useCallback(() => {
    if (!port) return;
    const c = port.compte();
    setCompte(c);
    setFin(null);
    if (c) canal.current?.postMessage({ type: 'connexion', compte: c.id } satisfies MessageCanal);
    if (
      invitation.etat === 'a_accepter' ||
      invitation.etat === 'refusee' ||
      invitation.etat === 'echec'
    )
      void accepter(invitation.jeton);
    else void relire();
  }, [port, invitation, accepter, relire]);

  const deconnecter = useCallback(async () => {
    if (!port) return;
    const fermeture = port.session.deconnecter();
    canal.current?.postMessage({ type: 'fin' } satisfies MessageCanal);
    vider('deconnexion');
    await fermeture;
  }, [port, vider]);

  // La fin de session sans geste (jeton expiré, session close par Supabase Auth).
  useEffect(() => port?.surFinDeSession(() => vider('expiree')), [port, vider]);

  // Les autres onglets de l'appareil : une déconnexion les ferme, une autre personne qui se connecte aussi.
  useEffect(() => {
    if (!port || typeof BroadcastChannel === 'undefined') return;
    const c = new BroadcastChannel(CANAL);
    canal.current = c;
    c.onmessage = (ev: MessageEvent<MessageCanal>) => {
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

  // Un lien d'invitation ouvert alors que la page est déjà là (seul le fragment change : pas de rechargement).
  useEffect(() => {
    const nouveauLien = () => {
      const j = retirerDuFragment();
      if (j === null) return;
      tentativeInvitation.current += 1;
      if (j === 'invalide') return setInvitation({ etat: 'invalide' });
      if (port?.compte()) void accepter(j);
      else setInvitation({ etat: 'a_accepter', jeton: j });
    };
    nouveauLien();
    addEventListener('hashchange', nouveauLien);
    return () => removeEventListener('hashchange', nouveauLien);
  }, [port, accepter]);

  // Au retour sur l'écran (onglet revenu, réseau revenu) : relire les accès. Quitter la page oublie la session, pour
  // qu'un retour arrière ou un onglet restauré ne montre rien sans nouvelle connexion.
  useEffect(() => {
    if (!port) return;
    const visible = () => document.visibilityState === 'visible' && void relire();
    const enLigne = () => void relire();
    const quitter = () => port.oublier();
    const revenir = (ev: PageTransitionEvent) => {
      if (ev.persisted && !port.compte()) vider('retour');
    };
    document.addEventListener('visibilitychange', visible);
    addEventListener('online', enLigne);
    addEventListener('pagehide', quitter);
    addEventListener('pageshow', revenir);
    return () => {
      document.removeEventListener('visibilitychange', visible);
      removeEventListener('online', enLigne);
      removeEventListener('pagehide', quitter);
      removeEventListener('pageshow', revenir);
    };
  }, [port, relire, vider]);

  if (!port) {
    return (
      <Cadre>
        <p className="text-muted-foreground" role="status">
          Chargement…
        </p>
      </Cadre>
    );
  }

  const jetonEnAttente =
    invitation.etat === 'a_accepter' || invitation.etat === 'refusee' || invitation.etat === 'echec'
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
          Sur un téléphone partagé : la connexion ne reste que dans cet onglet. Pensez à vous
          déconnecter en partant.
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
          connexion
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
                    // Le bouton disparaît : le focus va au bouton de connexion qui le remplace.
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
        {/* Le jeton ne vit qu'en mémoire (retiré de l'adresse, page en `no-store`) : l'aide s'ouvre à côté, l'invitation reste. */}
        {jetonEnAttente && <ContacterNTanova lien={aide} />}
      </Cadre>
    );
  }

  // Un seul lien d'aide par état : celui de l'erreur d'invitation, sinon celui de l'absence d'accès, sinon le bas de page.
  const aideDeLInvitation = invitation.etat === 'refusee' || invitation.etat === 'invalide';
  const aucunAcces = mandats !== null && mandats.length === 0;

  return (
    <Cadre compte={compte} deconnecter={() => void deconnecter()}>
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
        reessayer={(j) => void accepter(j)}
        changerDeCompte={deconnecter}
      />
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
        <ul className="m-0 flex list-none flex-col gap-3 p-0">
          {mandats.map((m) => (
            <li key={m.id}>
              <CarteMandat
                mandat={m}
                bloque={!enLigne || verification?.etat !== 'ok'}
                lire={async () => {
                  // Avant un geste qui dépend de l'accès : la base relit le droit, puis la liste se relit.
                  const p = m.siteId ? await port.permissions(m.siteId) : null;
                  void relire();
                  return p;
                }}
              />
            </li>
          ))}
        </ul>
      )}
      {mandats?.some((m) => m.statut === 'actif') && (
        <MaPage
          port={port}
          cle={mandats.map((m) => `${m.id}:${m.statut}`).join()}
          bloque={!enLigne || verification?.etat !== 'ok'}
          relireAcces={relire}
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
        {compte && (
          <div className="ml-auto flex min-w-0 flex-wrap items-center gap-2">
            <span className="min-w-0 text-sm [overflow-wrap:anywhere]" data-compte>
              Compte : <b>{compte.email ?? 'sans adresse'}</b>
            </span>
            <button type="button" className={v2.boutonSecondairePetit} onClick={deconnecter}>
              Se déconnecter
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
          : 'La vérification de vos accès a échoué. Rien n’est possible tant qu’ils ne sont pas vérifiés.'}
      </p>
      <button type="button" className={v2.lien} onClick={relire} disabled={!enLigne}>
        Vérifier à nouveau
      </button>
    </div>
  );
}

const phraseRefus: Record<RefusInvitation, string> = {
  inconnue:
    'Ce lien d’invitation n’existe pas. Vérifiez qu’il a été ouvert en entier, ou demandez un nouveau lien à NTanova.',
  close:
    'Ce lien n’est plus valable : il a expiré ou il a été annulé. Demandez un nouveau lien à NTanova.',
  autre_compte:
    'Ce lien ne correspond pas à ce compte : il a déjà servi, ou il a été envoyé à une autre adresse. Connectez-vous avec l’adresse qui l’a reçu, ou demandez un nouveau lien à NTanova.',
  suspendu: 'Cet accès existe déjà et NTanova l’a suspendu. Écrivez à NTanova pour en savoir plus.',
};

function ResultatInvitation({
  invitation,
  compte,
  aide,
  reessayer,
  changerDeCompte,
}: {
  invitation: Invitation;
  compte: Utilisateur;
  aide: string;
  reessayer: (jeton: string) => void;
  changerDeCompte: () => Promise<void>;
}) {
  switch (invitation.etat) {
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
    case 'echec':
      return (
        <div className={cn(v2.bandeAttention, 'flex-col')} role="status">
          <p>
            {invitation.reseau
              ? 'Pas de réseau : l’invitation n’est pas encore acceptée.'
              : 'Le serveur n’a pas répondu : l’invitation n’est pas encore acceptée.'}
          </p>
          <button type="button" className={v2.lien} onClick={() => reessayer(invitation.jeton)}>
            Réessayer
          </button>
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
          <ContacterNTanova lien={aide} texte="Demander un nouveau lien à NTanova" />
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
 * Par défaut un nouvel onglet : quitter cette page fermerait la session ou perdrait l'invitation, qui ne vivent qu'en mémoire.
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
