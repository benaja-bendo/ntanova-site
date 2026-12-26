/**
 * La garde de l'espace relais : tant que le compte n'est pas un relais actif, elle montre l'écran qui convient
 * (connexion, demande de candidature, attente…). Seul un relais actif voit les écrans de la navigation.
 *
 * Le relais saisit même sans réseau et même avec une session expirée ; la file d'envoi part dès que c'est possible.
 */
import { ComptePersonnel } from '@/features/auth/ComptePersonnel';
import { useEffect } from 'react';
import { Outlet, ScrollRestoration } from 'react-router';
import { BandeauVersion } from '@/components/relais/composants';
import { base, lireMemoire } from '@/db/base-locale';
import {
  CompteEnAttente,
  Connexion,
  DevenirRelais,
  LectureImpossible,
  Ouverture,
  PremiereConnexionHorsLigne,
  VerificationDuCompte,
} from '@/features/auth/Connexion';
import { useCycleDeSynchro } from '@/hooks/useCycleDeSynchro';
import { useMiseAJour } from '@/pwa/mise-a-jour';
import { useRequete } from '@/hooks/useRequete';
import { useSessionPartagee } from '@/hooks/useSessionPartagee';
import { useSession } from '@/stores/session';
import { useSynchro } from '@/stores/synchro';

export function Garde() {
  const api = useSession((s) => s.api);
  const utilisateur = useSession((s) => s.utilisateur);
  const demarrer = useSession((s) => s.demarrer);
  const envoi = useSynchro((s) => s.envoi);
  const premiereLecture = useSynchro((s) => s.premiereLecture);
  const nouvelleVersion = useMiseAJour((e) => e.disponible);
  const profilGarde = useRequete(() => lireMemoire('profil'), [utilisateur?.id]);
  const profil = profilGarde?.id === utilisateur?.id ? profilGarde : undefined;
  const memoireLue = useRequete(async () => (await base.memoire.count()) >= 0);

  useEffect(() => {
    void demarrer();
  }, [demarrer]);
  useSessionPartagee();
  useCycleDeSynchro();

  if (!api || utilisateur === undefined || memoireLue === undefined) {
    return <VerificationDuCompte />;
  }

  let contenu;
  if (api.nom === 'laravel' && (utilisateur === null || envoi === 'reconnecter'))
    contenu = <ComptePersonnel />;
  else if (utilisateur === null) contenu = <Connexion />;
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
    // Un compte n'est plus relais d'office ; il le demande.
    contenu = <DevenirRelais key={utilisateur.id} utilisateur={utilisateur} />;
  } else if (profil.statut !== 'actif') {
    contenu = <CompteEnAttente email={utilisateur.email} suspendu={profil.statut === 'suspendu'} />;
  } else contenu = <Outlet />;

  return (
    <>
      {nouvelleVersion && <BandeauVersion />}
      {contenu}
      {/* Un nouvel écran s'ouvre en haut ; un retour retrouve sa place. */}
      <ScrollRestoration />
    </>
  );
}
