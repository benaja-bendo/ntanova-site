import { useState } from 'react';
import { phraseFichesEnAttente } from '../../../modele/compte';
import { lienContact } from '../../../modele/liens-demandes';
import { ErreurReseau, type Utilisateur } from '../../../modele/ports';
import { BoutonGoogle as BoutonCommun } from '../../commun/BoutonGoogle';
import { lireCompteChoisi, type CompteChoisi } from '../../commun/compte-choisi';
import { base, garder, lireMemoire, useRequete } from '../base-locale';
import { useRelais } from '../contexte';
import { Icone, classeBouton } from '@/ui/v2/formulaire';
import { journaliser } from '../journal';

/** Le bouton de connexion de l'espace relais. */
export function BoutonGoogle() {
  const { adaptateurs, surConnexion } = useRelais();
  return (
    <BoutonCommun
      session={adaptateurs.session}
      faux={adaptateurs.nom === 'faux'}
      surConnexion={surConnexion}
      surErreur={(code, e) => void journaliser('connexion', code, e)}
      horsLigne="La connexion demande du réseau. Elle se fait une fois ; ensuite, le relevé marche hors ligne."
    />
  );
}

export function Connexion() {
  // Des fiches peuvent être restées dans le téléphone (on s'est déconnecté, ou un autre relais s'en est servi) : on le
  // dit, pour que personne ne les croie perdues. Celles de tous les comptes comptent ici.
  const restantes = useRequete(
    () => base.fiches.where('etat').anyOf('brouillon', 'a_envoyer', 'refusee').count(),
    [],
  );
  const fichesEnAttente = phraseFichesEnAttente(restantes ?? 0);
  const [choisi] = useState(lireCompteChoisi);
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
        {choisi?.email && (
          <p className="m-0">
            Connectez-vous avec le compte choisi dans Mon compte&nbsp;:{' '}
            <b className="[overflow-wrap:anywhere]">{choisi.email}</b>.
          </p>
        )}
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

/**
 * Arrivée depuis « Mon compte » avec un autre compte ouvert sur l'appareil (revue du lot A) : rien du compte ouvert n'est
 * lu ni montré avant le choix. Changer de compte ferme aussi l'administration sur l'appareil ; les fiches restent.
 */
export function AutreCompte({
  choisi,
  actuel,
  surChanger,
  surContinuer,
}: {
  choisi: CompteChoisi;
  actuel: Utilisateur;
  surChanger: () => Promise<void>;
  surContinuer: () => Promise<void>;
}) {
  const [enCours, setEnCours] = useState(false);
  const agir = (geste: () => Promise<void>) => {
    setEnCours(true);
    void geste().finally(() => setEnCours(false));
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
          <h1>Changer de compte&nbsp;?</h1>
          <p>
            Dans Mon compte, vous êtes connecté avec{' '}
            <b className="[overflow-wrap:anywhere]">{choisi.email ?? 'un autre compte'}</b>.
            L’espace relais de ce téléphone est ouvert avec{' '}
            <b className="[overflow-wrap:anywhere]">{actuel.email ?? 'un autre compte'}</b>.
          </p>
          <p className="text-sm text-muted-foreground">
            Rien de ce compte n’est encore affiché. Changer de compte ferme l’espace relais et
            l’administration sur ce téléphone ; les fiches restent dans le téléphone.
          </p>
        </div>
        <button
          type="button"
          className={classeBouton({ size: 'lg', className: 'w-full' })}
          disabled={enCours}
          onClick={() => agir(surChanger)}
        >
          Changer de compte
        </button>
        <button
          type="button"
          className={classeBouton({
            variant: 'outline',
            size: 'lg',
            className: 'h-auto min-h-12 w-full whitespace-normal [overflow-wrap:anywhere]',
          })}
          disabled={enCours}
          onClick={() => agir(surContinuer)}
        >
          Continuer avec {actuel.email ?? 'ce compte'}
        </button>
      </main>
    </div>
  );
}

export function CompteEnAttente({ email, suspendu }: { email: string | null; suspendu: boolean }) {
  const { adaptateurs, synchroniser } = useRelais();
  // L'aide passe par Contact (02/12/2026), sans jamais mettre l'adresse e-mail dans l'URL.
  const lienAide = lienContact({
    depuis: 'direct',
    sujet: 'site',
    motif: suspendu ? 'relais-compte' : 'relais-activation',
  });
  const changer = async () => {
    await adaptateurs.session.deconnecter();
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
  const { adaptateurs, synchroniser } = useRelais();
  const [enCours, setEnCours] = useState(false);
  const [erreur, setErreur] = useState<string | null>(null);
  const changer = async () => {
    await adaptateurs.session.deconnecter();
    location.reload();
  };
  const demander = async () => {
    setErreur(null);
    setEnCours(true);
    try {
      const statut = await adaptateurs.relais.devenirRelais();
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
