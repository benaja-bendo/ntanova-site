/**
 * Le bouton de connexion : celui de Google, ou « Ouvrir dans Chrome » dans un
 * navigateur intégré (WhatsApp…), où Google refuse la connexion. Partagé par
 * l'espace relais et l'administration.
 */
import { buttonVariants } from '@/ui/shadcn/button';
import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { PUBLIC_GOOGLE_CLIENT_ID } from 'astro:env/client';
import type { PortSession } from '../../modele/ports';
import { Icone } from '@/ui/v2/formulaire';
import { afficherBoutonGoogle, lienChrome, navigateurIntegre } from './google';

function abonnerReseau(rappel: () => void) {
  addEventListener('online', rappel);
  addEventListener('offline', rappel);
  return () => {
    removeEventListener('online', rappel);
    removeEventListener('offline', rappel);
  };
}

export function useEnLigne(): boolean {
  return useSyncExternalStore(abonnerReseau, () => navigator.onLine);
}

export function BoutonGoogle({
  session,
  faux,
  surConnexion,
  surErreur = () => {},
  horsLigne = 'La connexion demande du réseau.',
  adresseChrome,
}: {
  session: PortSession;
  /** Le faux serveur des parcours : un simple bouton, sans Google. */
  faux: boolean;
  surConnexion: () => void;
  surErreur?: (code: string, erreur: unknown) => void;
  horsLigne?: string;
  /**
   * L'adresse à rouvrir dans Chrome depuis un navigateur intégré, si ce n'est pas celle de la page : l'espace école retire
   * le lien d'invitation de l'adresse dès son arrivée et le remet ici, pour que la personne le retrouve dans Chrome.
   */
  adresseChrome?: string | undefined;
}) {
  const enLigne = useEnLigne();
  const zone = useRef<HTMLDivElement>(null);
  const [erreur, setErreur] = useState<string | null>(null);
  const [attente, setAttente] = useState(false);
  const integre = navigateurIntegre();
  const erreurConfiguration =
    !faux && !PUBLIC_GOOGLE_CLIENT_ID ? 'PUBLIC_GOOGLE_CLIENT_ID manque.' : null;

  // Le bouton de Google est dessiné une fois et garde le rappel de ce moment-là : il appelle toujours le dernier
  // `surConnexion` (l'espace école le change quand un lien d'invitation arrive après l'affichage du bouton).
  const rappel = useRef(surConnexion);
  useEffect(() => {
    rappel.current = surConnexion;
  }, [surConnexion]);

  const connecter = async (jeton: string, nonce: string) => {
    setAttente(true);
    setErreur(null);
    try {
      await session.connecterAvecGoogle(jeton, nonce);
      rappel.current();
    } catch (e) {
      surErreur('connexion_refusee', e);
      setErreur('La connexion a échoué. Vérifiez le réseau, puis réessayez.');
    } finally {
      setAttente(false);
    }
  };

  useEffect(() => {
    if (integre || !enLigne || faux || !zone.current || !PUBLIC_GOOGLE_CLIENT_ID) return;
    afficherBoutonGoogle(
      zone.current,
      PUBLIC_GOOGLE_CLIENT_ID,
      (j, n) => void connecter(j, n),
    ).catch((e: unknown) => {
      surErreur('google_indisponible', e);
      setErreur('Google ne répond pas. Vérifiez le réseau, puis rechargez la page.');
    });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [integre, enLigne, faux, session]);

  if (integre) {
    return (
      <div className="flex flex-col gap-4">
        <a className={buttonVariants({ size: 'xl' })} href={lienChrome(adresseChrome)}>
          Ouvrir dans Chrome
        </a>
        <p className="m-0 text-center text-sm text-muted-foreground">
          Google refuse la connexion dans WhatsApp. Ouvrez la page dans Chrome, puis connectez-vous.
        </p>
      </div>
    );
  }
  if (!enLigne) {
    return (
      <p className="m-0 flex items-start gap-2.5 rounded-md bg-attention px-3 py-2.5 text-sm text-attention-foreground">
        <Icone nom="horsLigne" />
        {horsLigne}
      </p>
    );
  }
  return (
    <div className="flex flex-col gap-4">
      {faux ? (
        <button
          type="button"
          className={buttonVariants({ size: 'xl' })}
          onClick={() => void connecter('faux', 'faux')}
        >
          Continuer avec mon compte Google
        </button>
      ) : (
        <div ref={zone} className="zone-google" aria-busy={attente} />
      )}
      {(erreur ?? erreurConfiguration) && (
        <p className="m-0 text-center text-sm font-bold text-destructive" role="alert">
          {erreur ?? erreurConfiguration}
        </p>
      )}
    </div>
  );
}
