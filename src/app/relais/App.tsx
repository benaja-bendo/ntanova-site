/**
 * L'espace relais : une seule page (/relais/), installable, qui marche hors ligne.
 * Le relais saisit même sans réseau et même avec une session expirée ; la file
 * d'envoi part dès que c'est possible.
 *
 * Lot A (revue du 03/12/2026) : arrivée depuis « Mon compte », l'espace compare la session de l'appareil au compte choisi
 * là-bas (`compte-choisi.ts`). S'ils diffèrent, il propose de changer de compte AVANT de lire la mémoire du compte, de
 * montrer une fiche ou de lancer la synchronisation ; les fiches du téléphone ne sont jamais touchées.
 */
import { useCallback, useEffect, useMemo, useState } from 'react';
import type { Utilisateur } from '../../modele/ports';
import { obtenirAdaptateurs, type Adaptateurs } from '../../infra/index';
import { lireCompteChoisi, oublierCompteChoisi, type CompteChoisi } from '../commun/compte-choisi';
import { base, lireMemoire, oublierLeCompteDAvant, useRequete } from './base-locale';
import { aller, ContexteRelais, useAdresse, type Contexte } from './contexte';
import { Ajouter } from './ecrans/Ajouter';
import { Compte } from './ecrans/Compte';
import { ContactSeul } from './ecrans/ContactSeul';
import { BandeauVersion } from './composants';
import {
  AutreCompte,
  CompteEnAttente,
  Connexion,
  DevenirRelais,
  LectureImpossible,
  Ouverture,
  PremiereConnexionHorsLigne,
} from './ecrans/Connexion';
import { MaPaie } from './ecrans/MaPaie';
import { MesFiches } from './ecrans/MesFiches';
import { UneFiche } from './ecrans/UneFiche';
import { Accueil } from './ecrans/MonLot';
import { Mission } from './ecrans/Mission';
import { Aide } from './ecrans/Aide';
import { PremiersPas } from './ecrans/PremiersPas';
import type { BilanEnvoi } from '../../modele/envoi';
import { bilanDuDernierEnvoi } from './file-envoi';
import { journaliser } from './journal';
import { synchroniser as synchroniserTout } from './synchro';
import { useNouvelleVersion } from './version';
import './relais.css';
import '@/ui/shadcn/theme.css';

const INTERVALLE_MS = 3 * 60_000;

/** Le compte choisi dans « Mon compte » (cet onglet), s'il diffère de celui ouvert sur l'appareil. */
function ecartAvec(compte: Utilisateur | null): CompteChoisi | null {
  const choisi = lireCompteChoisi();
  return compte && choisi && choisi.id !== compte.id ? choisi : null;
}

/** Garde les fiches locales, mais oublie les données lues sur le serveur pour un autre compte. */
async function preparerMemoire(utilisateur: Utilisateur | null): Promise<void> {
  const ancien = await lireMemoire('profil');
  if (ancien && utilisateur && ancien.id !== utilisateur.id) await oublierLeCompteDAvant();
}

function Ecrans() {
  const [ecran = 'missions', etape] = useAdresse();
  if (ecran === 'ajouter') {
    const n = etape === '2' ? 2 : etape === '3' ? 3 : etape === 'bonus' ? 4 : 1;
    return <Ajouter key={n} etape={n} />;
  }
  if (ecran === 'fiches' && etape) return <UneFiche key={etape} releveId={etape} />;
  if (ecran === 'fiches') return <MesFiches />;
  if (ecran === 'paie') return <MaPaie />;
  if (ecran === 'compte') return <Compte />;
  if (ecran === 'premiers-pas') return <PremiersPas />;
  if (ecran === 'contact' && etape) return <ContactSeul key={etape} releveId={etape} />;
  if (ecran === 'mission' && etape) return <Mission key={etape} ecoleId={etape} />;
  if (ecran === 'aide')
    return <Aide sujet={etape === 'regles' || etape === 'paie' ? etape : 'entrer'} />;
  // L'accueil : `#missions` ; `#lot` (l'ancien « Mon secteur ») y mène aussi.
  return <Accueil />;
}

export default function App() {
  const [adaptateurs, setAdaptateurs] = useState<Adaptateurs | null>(null);
  const [utilisateur, setUtilisateur] = useState<Utilisateur | null | undefined>(undefined);
  const [envoi, setEnvoi] = useState<Contexte['envoi']>(null);
  const [bilan, setBilan] = useState<BilanEnvoi | null>(null);
  const [premiereLecture, setPremiereLecture] = useState(false);
  const profilGarde = useRequete(() => lireMemoire('profil'));
  const profil = profilGarde?.id === utilisateur?.id ? profilGarde : undefined;
  const memoireLue = useRequete(async () => (await base.memoire.count()) >= 0);
  const nouvelleVersion = useNouvelleVersion();
  const [ecart, setEcart] = useState<{ choisi: CompteChoisi; actuel: Utilisateur } | null>(null);

  useEffect(() => {
    obtenirAdaptateurs()
      .then(async (a) => {
        setAdaptateurs(a);
        const compte = await a.session.utilisateur();
        const choisi = ecartAvec(compte);
        if (choisi && compte) {
          setEcart({ choisi, actuel: compte });
          return;
        }
        await preparerMemoire(compte);
        setUtilisateur(compte);
      })
      .catch((e: unknown) => void journaliser('demarrage', 'adaptateurs', e));
  }, []);

  // L'état ne change que dans les rappels : `lancer` peut partir d'un effet.
  const lancer = useCallback(() => {
    if (!adaptateurs) return;
    synchroniserTout(adaptateurs)
      .then((resultat) => {
        setEnvoi(resultat);
        setBilan(bilanDuDernierEnvoi());
      })
      .catch((e: unknown) => {
        setEnvoi('erreur');
        void journaliser('synchro', 'inattendue', e);
      })
      .finally(() => setPremiereLecture(true));
  }, [adaptateurs]);

  const synchroniser = useCallback(() => {
    setEnvoi('en_cours');
    lancer();
  }, [lancer]);

  // À l'ouverture, au retour du réseau, et toutes les trois minutes.
  useEffect(() => {
    if (!adaptateurs || !utilisateur) return;
    lancer();
    addEventListener('online', lancer);
    const minuterie = setInterval(lancer, INTERVALLE_MS);
    return () => {
      removeEventListener('online', lancer);
      clearInterval(minuterie);
    };
  }, [adaptateurs, utilisateur, lancer]);

  const surConnexion = useCallback(() => {
    if (!adaptateurs) return;
    void (async () => {
      const nouveau = await adaptateurs.session.utilisateur();
      const choisi = ecartAvec(nouveau);
      if (choisi && nouveau) {
        setEcart({ choisi, actuel: nouveau });
        return;
      }
      await preparerMemoire(nouveau);
      setUtilisateur(nouveau);
      synchroniser();
    })();
  }, [adaptateurs, synchroniser]);

  // Après « Se déconnecter » (la session est déjà fermée) : l'écran de connexion, sur l'écran d'accueil, sans état
  // du compte d'avant. Aucune fiche n'est touchée.
  const surDeconnexion = useCallback(() => {
    aller('missions');
    setEnvoi(null);
    setBilan(null);
    setPremiereLecture(false);
    setUtilisateur(null);
  }, []);

  const contexte = useMemo<Contexte | null>(
    () =>
      adaptateurs
        ? { adaptateurs, envoi, bilan, synchroniser, surConnexion, surDeconnexion }
        : null,
    [adaptateurs, envoi, bilan, synchroniser, surConnexion, surDeconnexion],
  );

  if (contexte && ecart) {
    return (
      <AutreCompte
        choisi={ecart.choisi}
        actuel={ecart.actuel}
        surChanger={async () => {
          await contexte.adaptateurs.session.deconnecter();
          setEcart(null);
          surDeconnexion();
        }}
        surContinuer={async () => {
          oublierCompteChoisi();
          await preparerMemoire(ecart.actuel);
          setEcart(null);
          setUtilisateur(ecart.actuel);
        }}
      />
    );
  }

  if (!contexte || utilisateur === undefined || memoireLue === undefined) {
    return <div className="ecran" aria-busy="true" />;
  }

  let contenu;
  if (utilisateur === null) contenu = <Connexion />;
  else if (!profil) {
    contenu =
      premiereLecture && envoi === 'hors_ligne' ? (
        <PremiereConnexionHorsLigne />
      ) : premiereLecture && envoi === 'reconnecter' ? (
        <Connexion />
      ) : premiereLecture && envoi === 'erreur' ? (
        <LectureImpossible />
      ) : (
        <Ouverture />
      );
  } else if (profil.statut === 'sans_candidature') {
    // Lot 1 SaaS : un compte n'est plus relais d'office ; il le demande.
    contenu = <DevenirRelais key={utilisateur.id} utilisateur={utilisateur} />;
  } else if (profil.statut !== 'actif') {
    contenu = <CompteEnAttente email={utilisateur.email} suspendu={profil.statut === 'suspendu'} />;
  } else contenu = <Ecrans />;

  return (
    <ContexteRelais.Provider value={contexte}>
      {nouvelleVersion && <BandeauVersion />}
      {contenu}
    </ContexteRelais.Provider>
  );
}
