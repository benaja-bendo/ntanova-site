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
 */
import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import {
  changementsDesMandats,
  libelleRoleEcole,
  perimetreDuMandat,
  libelleRoleEcole as libelleRole,
  type InvitationRecue,
  type MandatEcole,
  type PortEspaceEcole,
  type ResumeCompte,
  type StatutRelaisCompte,
} from '../../modele/espace-ecole';
import type { SiteProposable } from '../../modele/vitrine-ecole';
import { ErreurReseau, type Utilisateur } from '../../modele/ports';
import { obtenirEspaceEcole } from '../../infra/index';
import { BoutonGoogle, useEnLigne } from '../commun/BoutonGoogle';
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
type Verification = { etat: 'ok'; le: Date } | { etat: 'hors_ligne' } | { etat: 'erreur' };

const phraseFin: Record<Exclude<Fin, null>, string> = {
  deconnexion: 'Vous êtes déconnecté sur cet appareil.',
  expiree: 'Votre session a pris fin. Reconnectez-vous pour continuer.',
  ailleurs: 'Une autre personne s’est connectée sur cet appareil. Reconnectez-vous pour continuer.',
  autre_onglet: 'La session a été fermée dans un autre onglet.',
};

const libelleRelais: Record<StatutRelaisCompte, string> = {
  actif: 'Relais actif',
  en_attente: 'Candidature relais en attente de validation',
  suspendu: 'Accès relais suspendu par NTanova',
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
  const [verification, setVerification] = useState<Verification | null>(null);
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
      setVerification(null);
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
        try {
          const [info, lus, sitesLus, recues] = await Promise.all([
            p.monCompte(),
            p.mesMandats(),
            p.sitesProposables(),
            p.mesInvitations(),
          ]);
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
          setResume(info);
          setMandats(lus);
          setSites(sitesLus);
          setInvitations(recues);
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
            votre compte, avec l’adresse qui l’a reçue : l’invitation s’affichera ici.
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

  const bloque = !enLigne || verification?.etat !== 'ok';
  const sitesActifs = sites ?? [];
  const mandatsLus = mandats ?? [];

  return (
    <CadreCompte compte={compte} deconnecter={() => void deconnecter()}>
      <h1>Mon compte</h1>

      {(!enLigne || (verification !== null && verification.etat !== 'ok')) && (
        <div className={cn(v2.bandeAttention, 'flex-col')} role="status">
          <p>
            {!enLigne || verification?.etat === 'hors_ligne'
              ? 'Pas de réseau : vos accès n’ont pas pu être vérifiés. Vous pouvez quand même vous déconnecter.'
              : 'La vérification de vos accès a échoué. Vérifiez le réseau, puis réessayez.'}
          </p>
          <button
            type="button"
            className={v2.lien}
            onClick={() => void relire()}
            disabled={!enLigne}
          >
            Vérifier à nouveau
          </button>
        </div>
      )}

      {avis.map((a, i) => (
        <p key={i} className={v2.bandeAttention} role="status">
          {a}
        </p>
      ))}

      {invitationEnAttente && (
        <div className={cn(v2.bandeAttention, 'flex-col gap-2')} role="status">
          <p>Une invitation d’école attend encore d’être acceptée dans cet onglet.</p>
          <a className={cn(v2.lien, 'w-fit')} href="/mon-ecole/">
            Reprendre mon invitation dans Mon école
          </a>
        </div>
      )}

      {acceptee && (
        <p className={v2.bandeSucces} role="status">
          Invitation acceptée : votre accès à {acceptee} est ouvert.
        </p>
      )}

      <InvitationsRecues
        port={port}
        invitations={invitations}
        bloque={bloque}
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
        aria-labelledby="compte-identite"
      >
        <h2 id="compte-identite" className="m-0 font-serif text-xl font-bold">
          Compte connecté
        </h2>
        <p className="text-sm">
          Adresse : <b className="[overflow-wrap:anywhere]">{compte.email ?? 'sans adresse'}</b>
        </p>
        {resume?.nom && (
          <p className="text-sm text-muted-foreground">
            Nom du profil : <b>{resume.nom}</b>
          </p>
        )}
        <p className="text-xs text-muted-foreground">
          Connexion gardée dans cet onglet seulement. Sur un téléphone partagé, touchez « Se
          déconnecter » en partant : le navigateur peut rouvrir l’onglet connecté.
        </p>
        <button
          type="button"
          className={cn(v2.boutonSecondairePetit, 'w-fit')}
          onClick={() => void deconnecter()}
        >
          Se déconnecter de cet appareil
        </button>
      </section>

      <section
        className="flex flex-col gap-3 rounded-xl border border-border bg-card p-4"
        aria-labelledby="compte-ecole"
      >
        <h2 id="compte-ecole" className="m-0 font-serif text-xl font-bold">
          Mon école
        </h2>
        {mandats === null ? (
          verification === null && (
            <p className="text-sm text-muted-foreground" role="status">
              Lecture de vos accès…
            </p>
          )
        ) : mandatsLus.length === 0 ? (
          <div className="flex flex-col gap-2">
            <p className="text-sm">
              Aucun accès d’école n’est ouvert sur ce compte. Un accès s’ouvre sur invitation de
              NTanova, après vérification auprès de la direction de l’établissement.
            </p>
            {invitations.length === 0 && (
              <p className="text-sm text-muted-foreground">
                Une invitation reçue par courrier s’affiche ici quand vous êtes connecté avec
                l’adresse qui l’a reçue. Vous êtes connecté avec{' '}
                <b className="[overflow-wrap:anywhere]">
                  {compte.email ?? 'un compte sans adresse'}
                </b>
                .
              </p>
            )}
            <div className="flex flex-wrap gap-4">
              <a className={v2.lien} href={aide}>
                Demander un accès école
              </a>
              <a className={v2.lien} href="/pour-les-ecoles/">
                Comment fonctionne l’espace écoles
              </a>
            </div>
          </div>
        ) : (
          <div className="flex flex-col gap-3">
            <ul className="m-0 flex list-none flex-col gap-2 p-0">
              {mandatsLus.map((m) => (
                <li
                  key={m.id}
                  className="flex flex-col gap-1 rounded-lg border border-border p-3 text-sm"
                >
                  <b>{perimetreDuMandat(m)}</b>
                  <span className="flex flex-wrap gap-2">
                    <span className={v2.pastilleNeutre}>{libelleRoleEcole[m.role]}</span>
                    {m.statut === 'suspendu' && (
                      <span className={v2.pastilleAttention}>Suspendu par NTanova</span>
                    )}
                  </span>
                </li>
              ))}
            </ul>

            {sitesActifs.length === 1 ? (
              <button
                type="button"
                className={cn(v2.bouton, 'w-full')}
                disabled={bloque}
                onClick={() => ouvrirMonEcole(sitesActifs[0]!.siteId)}
              >
                Ouvrir Mon école ({sitesActifs[0]!.etablissement})
              </button>
            ) : sitesActifs.length > 1 ? (
              <div className="flex flex-col gap-2">
                <p className="text-sm font-bold">Choisir le site à ouvrir dans Mon école :</p>
                <ul
                  className="m-0 flex list-none flex-col gap-2 p-0"
                  aria-label="Sites accessibles dans Mon école"
                >
                  {sitesActifs.map((s) => (
                    <li key={s.siteId}>
                      <button
                        type="button"
                        className={cn(v2.boutonSecondairePetit, 'w-full justify-between text-left')}
                        disabled={bloque}
                        onClick={() => ouvrirMonEcole(s.siteId)}
                      >
                        <span>
                          {s.etablissement} · {s.site}
                        </span>
                        <span aria-hidden="true">→</span>
                      </button>
                    </li>
                  ))}
                </ul>
              </div>
            ) : (
              <a className={cn(v2.lien, 'w-fit')} href="/mon-ecole/">
                Voir le détail dans Mon école
              </a>
            )}
          </div>
        )}
      </section>

      {resume !== null && (
        <section
          className="flex flex-col gap-2 rounded-xl border border-border bg-card p-4"
          aria-labelledby="compte-autres"
        >
          <h2 id="compte-autres" className="m-0 font-serif text-xl font-bold">
            Autres accès NTanova
          </h2>
          {!resume.relais && !resume.admin ? (
            <p className="text-sm text-muted-foreground">
              Compte standard : aucun accès relais ni d’administration n’est ouvert sur ce profil.
            </p>
          ) : (
            <ul className="m-0 flex list-none flex-col gap-2 p-0 text-sm">
              {resume.relais && (
                <li className="flex flex-wrap items-center justify-between gap-2">
                  <span>{libelleRelais[resume.relais]}</span>
                  <a className={v2.lien} href="/relais/">
                    Ouvrir l’espace relais
                  </a>
                </li>
              )}
              {resume.admin && (
                <li className="flex flex-wrap items-center justify-between gap-2">
                  <span>Administration NTanova (double vérification requise)</span>
                  <a className={v2.lien} href="/admin/">
                    Ouvrir l’administration
                  </a>
                </li>
              )}
            </ul>
          )}
        </section>
      )}

      <p className="text-sm">
        <a className={v2.lien} href="/ecoles/">
          Parcourir l’annuaire des écoles
        </a>
      </p>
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
