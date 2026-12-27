import { useEffect, useState } from 'react';
import { phraseFichesEnAttente } from '@/domain/compte';
import { lienContact } from '@/domain/liens-demandes';
import { type Utilisateur } from '@/domain/types';
import { ErreurReseau } from '@/domain/erreurs';
import { BoutonGoogle as BoutonCommun } from '@/features/auth/BoutonGoogle';
import { base, garder, lireMemoire } from '@/db/base-locale';
import { useRequete } from '@/hooks/useRequete';
import { useRelais } from '@/stores/useRelais';
import { Icone, classeBouton } from '@/components/shared/formulaire';
import { journaliser } from '@/db/journal';

/** Le bouton de connexion de l'espace relais. */
export function BoutonGoogle() {
  const { api, surConnexion } = useRelais();
  return (
    <BoutonCommun
      session={api.session}
      faux={api.nom === 'faux'}
      surConnexion={surConnexion}
      surErreur={(code, e) => void journaliser('connexion', code, e)}
      horsLigne="La connexion demande du réseau. Elle se fait une fois ; ensuite, le relevé marche hors ligne."
    />
  );
}

export function Connexion() {
  // Des fiches peuvent être restées dans le téléphone (on s'est déconnecté, ou un autre relais s'en est servi) : on le
  // dit, pour que personne ne les croie perdues. Celles de tous les comptes comptent ici.
  const restantes = useRequete(async () => {
    const fiches = base.fiches.where('etat').anyOf('brouillon', 'a_envoyer', 'refusee');
    let nombre = 0;
    let sansAuteur = 0;
    await fiches.each((fiche) => {
      nombre++;
      if (!fiche.compteId) sansAuteur++;
    });
    return { nombre, sansAuteur };
  }, []);
  const fichesEnAttente = phraseFichesEnAttente(restantes?.nombre ?? 0, restantes?.sansAuteur ?? 0);
  return (
    <div className="ecran">
      <main className="flex flex-1 flex-col justify-center gap-5 px-6 py-10 [&_h1]:m-0 [&_h1]:font-serif [&_h1]:text-[28px] [&_h1]:leading-tight [&_p]:m-0">
        <div className="flex items-center gap-3 font-serif text-2xl font-bold">
          <img src="/favicon.svg" alt="" width={48} height={37} />
          <span>NTanova</span>
        </div>
        <div className="flex flex-col gap-2.5">
          <p className="m-0 text-xs font-bold tracking-[0.08em] text-muted-foreground uppercase">
            Espace relais
          </p>
          <h1>Relever les écoles de son quartier.</h1>
          <p className="text-muted-foreground">Pour les jeunes qui travaillent avec NTanova.</p>
        </div>
        <BoutonGoogle />
        <p className="m-0 text-center text-[13px] text-muted-foreground">
          La première connexion demande du réseau. Ensuite, le relevé marche hors ligne.
        </p>
        {fichesEnAttente && (
          <p className="m-0 text-center text-[13px] text-muted-foreground" role="status">
            {fichesEnAttente}
          </p>
        )}
        <div className="flex items-center gap-2.5 rounded-lg border border-border bg-card p-3.5">
          <Icone nom="cadenas" />
          <p>
            Votre compte est activé par NTanova après la formation.{' '}
            <b>Un compte par personne&nbsp;: ne le prêtez pas.</b>
          </p>
        </div>
      </main>
      <footer className="border-t border-border bg-card px-6 py-4 text-center text-sm">
        <a href="/">Vous n'êtes pas relais&nbsp;? Aller sur le site</a>
      </footer>
    </div>
  );
}

export function CompteEnAttente({ email, suspendu }: { email: string | null; suspendu: boolean }) {
  const { api, synchroniser } = useRelais();
  // L'aide passe par Contact (02/12/2026), sans jamais mettre l'adresse e-mail dans l'URL.
  const lienAide = lienContact({
    depuis: 'direct',
    sujet: 'site',
    motif: suspendu ? 'relais-compte' : 'relais-activation',
  });
  const changer = async () => {
    await api.session.deconnecter();
    location.reload();
  };
  return (
    <div className="ecran">
      <main className="flex flex-1 flex-col justify-center gap-5 px-6 py-10 [&_h1]:m-0 [&_h1]:font-serif [&_h1]:text-[28px] [&_h1]:leading-tight [&_p]:m-0">
        <div className="flex items-center gap-3 font-serif text-2xl font-bold">
          <img src="/favicon.svg" alt="" width={48} height={37} />
          <span>NTanova</span>
        </div>
        <div className="flex flex-col gap-2.5">
          <p className="m-0 text-xs font-bold tracking-[0.08em] text-muted-foreground uppercase">
            Espace relais
          </p>
          <h1>Relever les écoles de son quartier.</h1>
        </div>
        <div className="flex flex-col gap-2.5 rounded-md bg-attention px-3 py-2.5 text-sm text-attention-foreground [&_p]:m-0">
          <Icone nom="horloge" taille={22} />
          <div>
            <p className="m-0 font-bold">{suspendu ? 'Compte suspendu' : 'Compte en attente'}</p>
            <p>
              {suspendu
                ? 'Écrivez à NTanova pour en savoir plus, en indiquant l’adresse avec laquelle vous êtes connecté.'
                : 'NTanova active votre compte après votre formation. Écrivez-nous en donnant l’adresse avec laquelle vous êtes connecté : nous retrouvons votre compte et l’activons.'}
            </p>
          </div>
        </div>
        <a
          className={classeBouton({ size: 'lg', className: 'w-full' })}
          href={lienAide}
          target="_blank"
          rel="noopener noreferrer"
        >
          Écrire à NTanova
        </a>
        <button
          type="button"
          className={classeBouton({ variant: 'outline', size: 'lg', className: 'w-full' })}
          onClick={synchroniser}
        >
          Vérifier à nouveau
        </button>
        <p className="m-0 text-[13px] text-muted-foreground">
          Connecté avec {email ?? 'votre compte Google'}. Ce n'est pas vous&nbsp;?{' '}
          <button
            type="button"
            className={classeBouton({ variant: 'link' })}
            onClick={() => void changer()}
          >
            Changer de compte
          </button>
        </p>
      </main>
    </div>
  );
}

/**
 * Lot 1 SaaS (ticket 254) : un compte n'est plus relais d'office. Connecté sans l'être, on le demande ici ; la base
 * l'inscrit en attente et l'écran devient « Compte en attente ». La même mise en page, un geste de plus. Les fiches restées
 * dans le téléphone (celles d'un autre relais) ne sont ni lues ni touchées.
 */
export function DevenirRelais({ utilisateur }: { utilisateur: Utilisateur }) {
  const { api, synchroniser } = useRelais();
  const [enCours, setEnCours] = useState(false);
  const [erreur, setErreur] = useState<string | null>(null);
  const changer = async () => {
    await api.session.deconnecter();
    location.reload();
  };
  const demander = async () => {
    setErreur(null);
    setEnCours(true);
    try {
      const statut = await api.relais.devenirRelais();
      // Le téléphone le sait tout de suite, même si la relecture qui suit échoue.
      await base.transaction('rw', base.memoire, async () => {
        const profil = await lireMemoire('profil');
        if (profil?.id === utilisateur.id && profil.statut === 'sans_candidature') {
          await garder('profil', { ...profil, statut });
        }
      });
      synchroniser();
    } catch (e) {
      setErreur(
        e instanceof ErreurReseau
          ? 'Sans réseau, la demande ne part pas. Réessayez avec du réseau.'
          : 'La demande n’est pas partie. Réessayez.',
      );
      void journaliser('candidature', 'refusee', e);
    } finally {
      setEnCours(false);
    }
  };
  return (
    <div className="ecran">
      <main className="flex flex-1 flex-col justify-center gap-5 px-6 py-10 [&_h1]:m-0 [&_h1]:font-serif [&_h1]:text-[28px] [&_h1]:leading-tight [&_p]:m-0">
        <div className="flex items-center gap-3 font-serif text-2xl font-bold">
          <img src="/favicon.svg" alt="" width={48} height={37} />
          <span>NTanova</span>
        </div>
        <div className="flex flex-col gap-2.5">
          <p className="m-0 text-xs font-bold tracking-[0.08em] text-muted-foreground uppercase">
            Espace relais
          </p>
          <h1>Relever les écoles de son quartier.</h1>
          <p className="text-muted-foreground">
            Ce compte n’est pas encore relais. Demandez-le : NTanova l’active après votre formation.
          </p>
        </div>
        <button
          type="button"
          className={classeBouton({ size: 'lg', className: 'w-full' })}
          disabled={enCours}
          onClick={() => void demander()}
        >
          {enCours ? 'Envoi de la demande…' : 'Demander à devenir relais'}
        </button>
        {erreur && (
          <p className="m-0 text-sm font-bold text-destructive" role="alert">
            {erreur}
          </p>
        )}
        <p className="m-0 text-[13px] text-muted-foreground">
          Connecté avec {utilisateur.email ?? 'votre compte Google'}. Ce n'est pas vous&nbsp;?{' '}
          <button
            type="button"
            className={classeBouton({ variant: 'link' })}
            onClick={() => void changer()}
          >
            Changer de compte
          </button>
        </p>
      </main>
      <footer className="border-t border-border bg-card px-6 py-4 text-center text-sm">
        <a href="/">Vous n'êtes pas relais&nbsp;? Aller sur le site</a>
      </footer>
    </div>
  );
}

/** Le compte est connu, mais le téléphone n'en a encore rien lu : l'écran ne reste jamais blanc. */
export function Ouverture() {
  return (
    <div className="ecran" aria-busy="true">
      <main className="flex flex-1 flex-col justify-center gap-5 px-6 py-10 [&_h1]:m-0 [&_h1]:font-serif [&_h1]:text-[28px] [&_h1]:leading-tight [&_p]:m-0">
        <p className="m-0 text-center text-muted-foreground" role="status">
          Ouverture de votre espace…
        </p>
      </main>
    </div>
  );
}

/**
 * Le temps que le serveur dise à qui est cette connexion. La page qu'il vient de servir peut être celle d'un autre
 * compte : rien de ce que garde le téléphone ne se montre avant sa réponse. L'attente se dit, jamais une page vide.
 */
export function VerificationDuCompte() {
  const attente = useAttente();
  return (
    <div className="ecran" aria-busy="true">
      <main className="flex flex-1 flex-col justify-center gap-5 px-6 py-10">
        {attente !== 'courte' && (
          <>
            <img src="/favicon.svg" alt="NTanova" width={48} height={37} />
            <p className="m-0" role="status">
              <strong>Nous vérifions votre compte.</strong> Vos fiches restent sur ce téléphone.
            </p>
          </>
        )}
        {attente === 'longue' && <AttenteLongue />}
      </main>
    </div>
  );
}

/** Une attente se dit après un instant ; quand elle dure, elle propose de recharger. */
function useAttente(): 'courte' | 'dite' | 'longue' {
  const [attente, setAttente] = useState<'courte' | 'dite' | 'longue'>('courte');
  useEffect(() => {
    const dire = setTimeout(() => setAttente('dite'), 400);
    const proposer = setTimeout(() => setAttente('longue'), 6000);
    return () => {
      clearTimeout(dire);
      clearTimeout(proposer);
    };
  }, []);
  return attente;
}

function AttenteLongue() {
  return (
    <>
      <p className="m-0">Le réseau est lent. Vous pouvez attendre, ou recharger.</p>
      <button className={classeBouton({ size: 'lg' })} onClick={() => location.reload()}>
        Recharger
      </button>
    </>
  );
}

/** Le temps que le premier écran arrive, à la toute première ouverture : rien n'est encore gardé sur le téléphone. */
export function AttenteDeLEcran() {
  const attente = useAttente();
  return (
    <div className="ecran" aria-busy="true">
      <main className="flex flex-1 flex-col justify-center gap-5 px-6 py-10">
        {attente !== 'courte' && (
          <p className="m-0" role="status">
            Ouverture de l’espace relais…
          </p>
        )}
        {attente === 'longue' && <AttenteLongue />}
      </main>
    </div>
  );
}

/** Un écran n'a pas pu être chargé. Les fiches sont dans la mémoire du téléphone : recharger n'y touche pas. */
export function EcranNonOuvert() {
  return (
    <div className="ecran">
      <main className="flex flex-1 flex-col justify-center gap-5 px-6 py-10 [&_h1]:m-0 [&_h1]:font-serif [&_h1]:text-[28px] [&_h1]:leading-tight [&_p]:m-0">
        <h1>Cet écran ne s’est pas ouvert</h1>
        <p>
          Le réseau a peut-être coupé. Les fiches déjà gardées restent sur ce téléphone.
          Réessayez&nbsp;; si cela continue, prévenez NTanova.
        </p>
        <button
          type="button"
          className={classeBouton({ size: 'lg', className: 'w-full' })}
          onClick={() => location.reload()}
        >
          Réessayer
        </button>
      </main>
    </div>
  );
}

/**
 * La lecture du compte est refusée et le téléphone n'en garde aucun : sans cet écran, rien ne s'affiche et rien ne
 * se passe. « Réessayer » recharge l'application : un téléphone resté sur une ancienne version relirait, sinon, la
 * même erreur ; rechargé, il prend la version qui l'attend.
 */
export function LectureImpossible() {
  return (
    <div className="ecran">
      <main className="flex flex-1 flex-col justify-center gap-5 px-6 py-10 [&_h1]:m-0 [&_h1]:font-serif [&_h1]:text-[28px] [&_h1]:leading-tight [&_p]:m-0">
        <h1>Votre espace ne s’ouvre pas</h1>
        <p>
          NTanova n’a pas pu lire votre compte pour le moment. Vos fiches restent sur le téléphone.
          Réessayez&nbsp;; si cela continue, prévenez NTanova.
        </p>
        <button
          type="button"
          className={classeBouton({ size: 'lg', className: 'w-full' })}
          onClick={() => location.reload()}
        >
          Réessayer
        </button>
      </main>
    </div>
  );
}

export function PremiereConnexionHorsLigne() {
  return (
    <div className="ecran">
      <main className="flex flex-1 flex-col justify-center gap-5 px-6 py-10 [&_h1]:m-0 [&_h1]:font-serif [&_h1]:text-[28px] [&_h1]:leading-tight [&_p]:m-0">
        <h1>Pas de réseau</h1>
        <p>
          La première ouverture demande du réseau, pour charger votre secteur et les écoles déjà
          connues. Ensuite, le relevé marche hors ligne.
        </p>
        <button
          type="button"
          className={classeBouton({ size: 'lg', className: 'w-full' })}
          onClick={() => location.reload()}
        >
          Réessayer
        </button>
      </main>
    </div>
  );
}
