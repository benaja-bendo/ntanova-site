/**
 * L'administration : valider les fiches des relais, gérer les écoles, les zones et les lots, activer les relais, payer.
 * Le rôle vient de la base (`est_admin`), pas de Google : un compte connecté qui
 * n'est pas inscrit dans `prive.admins` ne voit rien.
 *
 * Lot A (03/12/2026) : arrivée depuis « Mon compte », l'administration compare son compte (session de l'appareil, partagée
 * avec l'espace relais) à celui choisi dans « Mon compte » (`compte-choisi.ts`). S'ils diffèrent, elle propose de changer
 * de compte avant de lire quoi que ce soit ; elle garde de toute façon son propre contrôle du droit et du second facteur.
 */
import { useCallback, useEffect, useState } from 'react';
import type { AccesAdmin, FacteurTotp, Utilisateur } from '../../modele/ports';
import { obtenirAdaptateurs, type Adaptateurs } from '../../infra/index';
import { useAdresse } from '../commun/adresse';
import { CHEMIN as MESSAGES, lireReference } from '../../modele/messages-recus';
import { Cadre, type Groupe } from './Cadre';
import { Button } from '@/ui/shadcn/button';
import { BoutonGoogle } from '../commun/BoutonGoogle';
import { lireCompteChoisi, oublierCompteChoisi } from '../commun/compte-choisi';
import { AValider } from './AValider';
import { Ecoles } from './Ecoles';
import { ListeRelais } from './ListeRelais';
import { Paie } from './Paie';
import { MessagesRecus } from './MessagesRecus';
import { Sante } from './Sante';
import { Aujourdhui } from './Aujourdhui';
import { Zones } from './Zones';
import { Corrections } from './Corrections';
import { Utilisateurs } from './Utilisateurs';
import { EcranConnexion, Enrolement, Verification } from './DoubleVerification';
import { Bandeau } from '@/ui/v2/formulaire';
import '@/ui/shadcn/theme.css';

// `second_facteur` : un administrateur en `aal1` que la base n'ouvre pas encore (lot 0, volet 3) ; il ne lit que son statut.
type Acces = 'verification' | 'admin' | 'second_facteur' | 'refuse' | 'erreur';

function Accueil({ children }: { children: React.ReactNode }) {
  return (
    <div className="min-h-dvh bg-background px-4 py-10 font-sans text-foreground">
      <main className="mx-auto flex max-w-[36rem] flex-col gap-4 [&_h1]:m-0 [&_h1]:font-serif [&_h1]:text-[32px] [&_h1]:text-primary-strong [&_p]:m-0">
        <div className="flex items-center gap-2 font-serif text-xl font-bold">
          <img src="/favicon.svg" alt="" width={40} height={31} />
          <span>NTanova</span>
          <span className="rounded-full bg-jaune px-2 py-0.5 font-sans text-xs font-bold">
            admin
          </span>
        </div>
        {children}
      </main>
    </div>
  );
}

export default function App() {
  const [adaptateurs, setAdaptateurs] = useState<Adaptateurs | null>(null);
  const [utilisateur, setUtilisateur] = useState<Utilisateur | null | undefined>(undefined);
  const [acces, setAcces] = useState<Acces>('verification');
  const [aValider, setAValider] = useState<number | null>(null);
  const [relaisAActiver, setRelaisAActiver] = useState<number | null>(null);
  const [ecolesPretes, setEcolesPretes] = useState<number | null>(null);
  // Les messages reçus à traiter, retraits compris (refonte, lot 3B2).
  const [messages, setMessages] = useState<number | null>(null);
  const [corrections, setCorrections] = useState<number | null>(null);
  const [ecran = 'accueil', segment] = useAdresse();
  // Le lien d'une alerte e-mail : la connexion dit ce qu'elle va ouvrir, et rien ne se lit avant elle.
  const messageVise = ecran === MESSAGES ? lireReference(segment) : null;
  // Le compte choisi dans « Mon compte » (cet onglet) ; « Continuer avec » l'oublie, en connaissance de cause.
  const [choisi, setChoisi] = useState(lireCompteChoisi);
  const ecart = !!utilisateur && !!choisi && choisi.id !== utilisateur.id;

  useEffect(() => {
    void obtenirAdaptateurs().then(async (a) => {
      setAdaptateurs(a);
      setUtilisateur(await a.session.utilisateur());
    });
  }, []);

  // La base décide (`mon_acces_admin`, `est_admin()`) ; l'écran mène seulement au second facteur. Un compte qui a un
  // appareil vérifié le vérifie ; sans appareil, l'administration ne s'ouvre en `aal1` que si la base ne l'exige pas encore.
  const [statut, setStatut] = useState<AccesAdmin | null>(null);
  const [facteurs, setFacteurs] = useState<FacteurTotp[]>([]);
  const [sansVerifier, setSansVerifier] = useState(false);
  // Lot C : « Utilisateurs » exige `aal2` même quand la base ne l'exige pas ailleurs ; l'écran y mène à la demande.
  const [exigerSecond, setExigerSecond] = useState(false);
  const relire = useCallback(() => {
    if (!adaptateurs || !utilisateur || ecart) return;
    void Promise.all([adaptateurs.double.acces(), adaptateurs.double.facteurs()])
      .then(([a, f]) => {
        setStatut(a);
        setFacteurs(f);
        const verifie = f.some((x) => x.verifie);
        if (!a.administrateur) setAcces('refuse');
        else if (a.acces && (a.niveau === 'aal2' || ((!verifie || sansVerifier) && !exigerSecond)))
          setAcces('admin');
        else setAcces('second_facteur');
      })
      .catch(() => setAcces('erreur'));
  }, [adaptateurs, utilisateur, sansVerifier, exigerSecond, ecart]);
  useEffect(relire, [relire]);

  const compter = useCallback((n: number) => setAValider(n), []);
  const compterLesRelais = useCallback((n: number) => setRelaisAActiver(n), []);
  const compterLesMessages = useCallback((n: number) => setMessages(n), []);
  const compterLesEcoles = useCallback((n: number) => setEcolesPretes(n), []);
  const compterLesCorrections = useCallback((n: number) => setCorrections(n), []);

  // Les compteurs des onglets se lisent dès l'arrivée, quel que soit l'onglet ouvert (audit du 06/11/2026 : il fallait
  // ouvrir « À valider » pour voir son nombre), puis chaque minute et au retour sur la page. Un compteur qui ne se lit
  // pas garde sa dernière valeur : ce n'est jamais une erreur à montrer.
  const lireLesCompteurs = useCallback(() => {
    if (!adaptateurs) return;
    void Promise.allSettled([
      adaptateurs.admin.vueEnsemble(1),
      adaptateurs.admin.ecolesPretes(),
      adaptateurs.admin.resumeMessages(),
      adaptateurs.admin.propositionsARelire('a_traiter'),
    ]).then(([vue, pretes, recus, corrections]) => {
      if (vue.status === 'fulfilled') {
        setAValider(vue.value.aValider.nombre);
        setRelaisAActiver(vue.value.relais.enAttente);
      }
      if (pretes.status === 'fulfilled') setEcolesPretes(pretes.value);
      if (recus.status === 'fulfilled') setMessages(recus.value.aTraiter + recus.value.retraits);
      if (corrections.status === 'fulfilled') setCorrections(corrections.value.length);
    });
  }, [adaptateurs]);
  // « Candidatures » n'a qu'une source, la vue d'ensemble (relais en attente, comme le filtre qu'elle ouvre) : un geste
  // sur un relais, depuis « Relais » ou depuis une fiche, relit les compteurs au lieu d'imposer son propre décompte.
  const relireApresUnRelais = useCallback(() => lireLesCompteurs(), [lireLesCompteurs]);

  useEffect(() => {
    if (acces !== 'admin') return;
    lireLesCompteurs();
    const actualiser = () => {
      if (document.visibilityState === 'visible') lireLesCompteurs();
    };
    const minuteur = setInterval(actualiser, 60_000);
    document.addEventListener('visibilitychange', actualiser);
    return () => {
      clearInterval(minuteur);
      document.removeEventListener('visibilitychange', actualiser);
    };
  }, [acces, lireLesCompteurs]);

  const changerDeCompte = async () => {
    await adaptateurs?.session.deconnecter();
    location.reload();
  };

  if (!adaptateurs || utilisateur === undefined)
    return <div className="min-h-dvh bg-background" aria-busy="true" />;

  if (utilisateur === null) {
    return (
      <Accueil>
        <h1>Administration</h1>
        <p className="text-muted-foreground">
          {messageVise ? (
            <>
              Connecte-toi pour ouvrir <b className="whitespace-nowrap">{messageVise}</b>, avec le
              compte Google inscrit comme administrateur.
            </>
          ) : (
            'Connecte-toi avec le compte Google inscrit comme administrateur.'
          )}
        </p>
        {choisi?.email && (
          <p>
            Connecte-toi avec le compte choisi dans Mon compte :{' '}
            <b className="[overflow-wrap:anywhere]">{choisi.email}</b>.
          </p>
        )}
        <BoutonGoogle
          session={adaptateurs.session}
          faux={adaptateurs.nom === 'faux'}
          surConnexion={() => void adaptateurs.session.utilisateur().then(setUtilisateur)}
        />
      </Accueil>
    );
  }

  if (ecart) {
    return (
      <Accueil>
        <h1>Changer de compte ?</h1>
        <p>
          Dans Mon compte, tu es connecté avec{' '}
          <b className="[overflow-wrap:anywhere]">{choisi?.email ?? 'un autre compte'}</b>.
          L’administration est ouverte sur cet appareil avec{' '}
          <b className="[overflow-wrap:anywhere]">{utilisateur.email ?? 'un autre compte'}</b>.
        </p>
        <p className="text-sm text-muted-foreground">
          Rien n’est encore chargé. Changer de compte ferme l’administration et l’espace relais sur
          cet appareil ; les fiches du relais restent dans le téléphone.
        </p>
        <Button size="lg" onClick={() => void changerDeCompte()}>
          Changer de compte
        </Button>
        <Button
          variant="outline"
          size="lg"
          className="h-auto min-h-12 whitespace-normal [overflow-wrap:anywhere]"
          onClick={() => {
            oublierCompteChoisi();
            setChoisi(null);
          }}
        >
          Continuer avec {utilisateur.email ?? 'ce compte'}
        </Button>
      </Accueil>
    );
  }

  if (acces === 'second_facteur' && statut) {
    const verifie = facteurs.some((f) => f.verifie);
    // Tant que la base ne l'exige pas partout, on peut revenir sans vérifier ; « Utilisateurs » restera fermé.
    const revenir = !statut.aal2Exige && (
      <Button
        variant="link"
        className="h-auto min-h-11 self-start whitespace-normal"
        onClick={() => {
          setExigerSecond(false);
          setSansVerifier(true);
        }}
      >
        {exigerSecond
          ? 'Revenir sans vérifier (Utilisateurs reste fermé)'
          : 'Continuer sans vérifier (la base ne l’exige pas encore)'}
      </Button>
    );
    return (
      <Accueil>
        <h1>Double vérification</h1>
        {verifie ? (
          <>
            <p>
              {exigerSecond
                ? 'Les comptes des personnes se lisent avec la double vérification. '
                : ''}
              Saisis le code de ton application d’authentification.
            </p>
            <Verification double={adaptateurs.double} facteurs={facteurs} surFini={relire} />
            <p className="text-sm text-muted-foreground">
              Sans aucun de tes appareils, l’accès se rouvre par la maintenance SQL, après
              vérification de ton identité (<code>supabase/schema.md</code>, « La double
              vérification »).
            </p>
          </>
        ) : (
          <>
            <p>
              {statut.aal2Exige
                ? 'La base exige un second facteur pour l’administration.'
                : 'Les comptes des personnes se lisent avec la double vérification.'}{' '}
              Ajoute une application d’authentification à ton compte.
            </p>
            <Enrolement double={adaptateurs.double} facteurs={facteurs} surFini={relire} />
          </>
        )}
        {revenir}
        <Button variant="link" className="self-start" onClick={() => void changerDeCompte()}>
          Changer de compte
        </Button>
      </Accueil>
    );
  }

  if (acces !== 'admin') {
    return (
      <Accueil>
        {acces === 'verification' && <p aria-busy="true">Vérification de ton accès…</p>}
        {acces === 'refuse' && (
          <>
            <h1>Accès refusé</h1>
            {ecran === MESSAGES && (
              <p>Cette page est réservée à l’administration. Aucun message n’est chargé.</p>
            )}
            <p>
              Le compte {utilisateur.email ?? 'connecté'} n'est pas inscrit comme administrateur.
              L'inscription se fait dans l'éditeur SQL de Supabase (voir{' '}
              <code>supabase/schema.md</code>).
            </p>
          </>
        )}
        {acces === 'erreur' && (
          <>
            <h1>La base ne répond pas</h1>
            <p>Vérifie le réseau, puis recharge la page.</p>
          </>
        )}
        <Button variant="link" className="self-start" onClick={() => void changerDeCompte()}>
          Changer de compte
        </Button>
      </Accueil>
    );
  }

  // Quatre groupes (planches du 04/12, K1). Chaque compteur dit ce qu'il compte, pour le lecteur d'écran et l'info-bulle ;
  // seuls ceux que les données fournissent déjà s'affichent (Zones, Paie et Utilisateurs n'en ont pas).
  const groupes: Groupe[] = [
    {
      titre: 'À traiter',
      onglets: [
        { chemin: 'accueil', libelle: 'Aujourd’hui', compte: null, enBas: true },
        {
          chemin: 'valider',
          libelle: 'À valider',
          compte: aValider,
          legende: ['envoi à valider', 'envois à valider'],
          enBas: true,
        },
        {
          chemin: 'demandes',
          libelle: 'Messages reçus',
          compte: messages,
          legende: ['message à traiter', 'messages à traiter'],
        },
        {
          chemin: 'corrections',
          libelle: 'Corrections',
          compte: corrections,
          legende: ['correction d’école à relire', 'corrections d’école à relire'],
        },
        {
          chemin: 'candidatures',
          libelle: 'Candidatures',
          compte: relaisAActiver,
          // Les relais en attente, candidatures datées et anciens comptes d'origine à vérifier : les lignes de la liste.
          legende: ['relais en attente d’activation', 'relais en attente d’activation'],
          enBas: true,
        },
      ],
    },
    {
      titre: 'Catalogue',
      onglets: [
        {
          chemin: 'ecoles',
          libelle: 'Écoles',
          compte: ecolesPretes,
          legende: ['école prête à publier', 'écoles prêtes à publier'],
        },
        { chemin: 'zones', libelle: 'Zones', compte: null },
      ],
    },
    {
      titre: 'Personnes',
      onglets: [
        { chemin: 'utilisateurs', libelle: 'Utilisateurs', compte: null },
        { chemin: 'relais', libelle: 'Relais', compte: null },
        { chemin: 'paie', libelle: 'Paie', compte: null, detail: 'versements' },
      ],
    },
    {
      titre: 'Réglages',
      onglets: [
        { chemin: 'sante', libelle: 'Santé des envois', compte: null },
        { chemin: 'connexion', libelle: 'Sécurité', compte: null, detail: 'double vérification' },
      ],
    },
  ];
  // Tant que la base ne l'exige pas, une session sans second facteur le dit sur « Aujourd'hui » seulement.
  const sansSecondFacteur = !!statut && statut.niveau === 'aal1' && ecran === 'accueil';

  return (
    <Cadre
      ecran={ecran}
      groupes={groupes}
      email={utilisateur.email}
      seDeconnecter={() => void changerDeCompte()}
    >
      {sansSecondFacteur && (
        <Bandeau ton="attente">
          Ta session n’a pas de second facteur. <a href="#connexion">Double vérification</a>
        </Bandeau>
      )}
      {ecran === 'connexion' && statut ? (
        <EcranConnexion
          double={adaptateurs.double}
          facteurs={facteurs}
          aal2Exige={statut.aal2Exige}
          surChange={relire}
        />
      ) : ecran === 'utilisateurs' || ecran === 'candidatures' ? (
        <Utilisateurs
          admin={adaptateurs.admin}
          // K2 : « Candidatures » ouvre « Utilisateurs » filtré ; la fiche d'une personne reste dans « Utilisateurs ».
          candidatures={ecran === 'candidatures'}
          compteId={ecran === 'utilisateurs' ? (segment ?? null) : null}
          surRelais={relireApresUnRelais}
          verifierSecondFacteur={() => {
            setSansVerifier(false);
            setExigerSecond(true);
            setAcces('second_facteur');
          }}
        />
      ) : ecran === 'relais' ? (
        <ListeRelais admin={adaptateurs.admin} surCompte={relireApresUnRelais} />
      ) : ecran === 'ecoles' ? (
        <Ecoles admin={adaptateurs.admin} surCompte={compterLesEcoles} />
      ) : ecran === 'corrections' ? (
        <Corrections admin={adaptateurs.admin} surCompte={compterLesCorrections} />
      ) : ecran === 'zones' ? (
        <Zones admin={adaptateurs.admin} />
      ) : ecran === MESSAGES ? (
        <MessagesRecus admin={adaptateurs.admin} surCompte={compterLesMessages} />
      ) : ecran === 'sante' ? (
        <Sante admin={adaptateurs.admin} />
      ) : ecran === 'paie' ? (
        <Paie admin={adaptateurs.admin} />
      ) : ecran === 'valider' ? (
        <AValider admin={adaptateurs.admin} surCompte={compter} />
      ) : (
        <Aujourdhui
          admin={adaptateurs.admin}
          surCompte={compter}
          surRelais={compterLesRelais}
          secondFacteurActif={statut?.niveau === 'aal2'}
        />
      )}
    </Cadre>
  );
}
