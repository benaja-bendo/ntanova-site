/**
 * Le profil de « Mon compte » (lot E, proposition « Mon profil » du 03/12, option A) :
 * - l'identité : un rond à initiales (décoratif, `aria-hidden` : le nom est écrit à côté), le nom affiché et l'adresse ;
 * - « Modifier mon profil » : une feuille sur téléphone, le champ sur place sur ordinateur (64 rem et plus). Un seul champ,
 *   80 caractères au plus, vide refusé, le compteur ; « Enregistrer » et « Annuler » ; sans réseau, rien ne part et
 *   l'écran le dit ; une réponse perdue se dit « peut-être enregistré » (réécrire le même nom ne change rien) ;
 * - « Mon profil » : une liste récapitulative (modèle GOV.UK) : le nom (modifiable), l'adresse de connexion (tenue par
 *   Google, sans faux bouton), la date de création, « Mes données » vers Confidentialité.
 * Aucune photo, aucun fichier, aucune migration : le nom passe par le droit déjà ouvert `update (display_name)`.
 */
import { useEffect, useId, useRef, useState, useSyncExternalStore } from 'react';
import {
  NOM_AFFICHE_MAX,
  erreurNom,
  initiales,
  nettoyerNom,
  type PortEspaceEcole,
} from '../../modele/espace-ecole';
import { ErreurReseau } from '../../modele/ports';
import { dateLongue } from '../../modele/pointe-noire';
import { LIEN_CONFIDENTIALITE } from '../../modele/pages-de-confiance';
import { Sheet, SheetContent, SheetTitle } from '@/ui/shadcn/sheet';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';

const LARGE = '(min-width: 64rem)';
function abonnerLargeur(rappel: () => void) {
  const m = matchMedia(LARGE);
  m.addEventListener('change', rappel);
  return () => m.removeEventListener('change', rappel);
}
/** Ordinateur (64 rem, comme le cadre de l'administration) : le champ sur place ; sinon la feuille. */
export function useLarge(): boolean {
  return useSyncExternalStore(abonnerLargeur, () => matchMedia(LARGE).matches);
}

/** Le rond à initiales : décoratif, le nom est toujours écrit à côté. */
export function Rond({
  nom,
  email,
  taille = 'grand',
}: {
  nom: string;
  email: string | null;
  taille?: 'grand' | 'moyen' | 'petit';
}) {
  return (
    <span
      aria-hidden="true"
      data-initiales
      className={cn(
        'flex shrink-0 items-center justify-center rounded-full border-jaune bg-card font-sans font-bold text-foreground select-none',
        taille === 'grand'
          ? 'size-16 border-[3px] text-2xl lg:size-24 lg:text-[34px]'
          : taille === 'moyen'
            ? 'size-12 border-[3px] text-lg sm:size-16 sm:text-2xl'
            : 'size-10 border-2 text-sm',
      )}
    >
      {initiales(nom, email)}
    </span>
  );
}

/**
 * L'état du champ du nom : le texte, l'envoi, le refus. Interne à `EditeurNom` (Mon compte), ou tenu plus haut quand
 * l'écran peut être remonté pendant la saisie (Mon école : changer de site garde le texte et l'envoi en cours).
 */
export interface ControleNom {
  texte: string;
  changer: (texte: string) => void;
  essaye: boolean;
  envoi: 'repos' | 'en_cours';
  refus: string | null;
  enregistrer: () => Promise<void>;
  fermer: () => void;
  /** Faux quand le champ revient après un remontage : il ne reprend pas le focus. */
  focusAuMontage: boolean;
}

/** La logique d'envoi du nom, commune aux deux usages. */
export function useEnvoiNom({
  port,
  nom,
  texte,
  setTexte,
  surEnregistre,
  fermer,
  compteId,
}: {
  port: PortEspaceEcole | null;
  nom: string;
  texte: string;
  setTexte: (t: string) => void;
  surEnregistre: (nom: string) => void;
  fermer: () => void;
  /**
   * Le compte connecté, quand cet état survit à un changement de compte (Mon école le tient au-dessus de l'écran). Un
   * autre compte repart d'un champ libre : l'envoi du compte d'avant, encore en vol, ne le bloque pas et sa réponse est
   * ignorée.
   */
  compteId?: string | null;
}): Omit<ControleNom, 'focusAuMontage'> {
  const [essaye, setEssaye] = useState(false);
  const [envoi, setEnvoi] = useState<'repos' | 'en_cours'>('repos');
  const [refus, setRefus] = useState<string | null>(null);
  const [compteVu, setCompteVu] = useState(compteId);
  if (compteVu !== compteId) {
    setCompteVu(compteId);
    setEssaye(false);
    setEnvoi('repos');
    setRefus(null);
  }
  const erreur = erreurNom(texte);

  const enregistrer = async () => {
    setEssaye(true);
    if (erreur || envoi === 'en_cours' || !port) return;
    const moi = port.compte();
    if (!moi) return;
    if (nettoyerNom(texte) === nom) return fermer();
    // Hors ligne, rien ne part : on peut dire que rien n'a changé. Une fois parti, seule la relecture le dira.
    if (!navigator.onLine) {
      setRefus('Pas de réseau : votre nom n’a pas changé. Réessayez quand le réseau revient.');
      return;
    }
    setEnvoi('en_cours');
    setRefus(null);
    try {
      const ecrit = await port.changerNom(nettoyerNom(texte));
      if (port.compte() !== moi) return;
      setEnvoi('repos');
      setEssaye(false);
      surEnregistre(ecrit);
    } catch (e) {
      if (port.compte() !== moi) return;
      setRefus(
        e instanceof ErreurReseau
          ? 'La réponse n’est pas arrivée : votre nom est peut-être déjà enregistré. Réessayez, le même nom ne s’écrit qu’une fois.'
          : 'Le serveur n’a pas répondu : votre nom n’a peut-être pas changé. Réessayez.',
      );
      setEnvoi('repos');
    }
  };
  return {
    texte,
    changer: (t) => {
      setTexte(t);
      setRefus(null);
    },
    essaye,
    envoi,
    refus,
    enregistrer,
    fermer: () => {
      if (envoi === 'en_cours') return;
      setEssaye(false);
      setRefus(null);
      fermer();
    },
  };
}

/** Le champ du nom affiché, avec son compteur et ses deux gestes. Le même pour la feuille et le champ sur place. */
export function EditeurNom({
  port,
  nom,
  surEnregistre,
  fermer,
  aideCompte,
  controle,
}: {
  port: PortEspaceEcole;
  nom: string;
  /** Une phrase de plus, lue avec le champ (par exemple : le nom vaut aussi pour le compte NTanova). */
  aideCompte?: string;
  surEnregistre: (nom: string) => void;
  fermer: () => void;
  /** L'état tenu plus haut (Mon école) ; sans lui, le champ tient le sien (Mon compte). */
  controle?: ControleNom;
}) {
  const [texteLocal, setTexteLocal] = useState(nom);
  const local = useEnvoiNom({
    port,
    nom,
    texte: texteLocal,
    setTexte: setTexteLocal,
    surEnregistre,
    fermer,
  });
  const c: ControleNom = controle ?? { ...local, focusAuMontage: true };
  const { texte, essaye, envoi, refus } = c;
  const champ = useRef<HTMLInputElement>(null);
  const aide = useId();
  const id = useId();
  const erreur = erreurNom(texte);
  const restants = NOM_AFFICHE_MAX - [...nettoyerNom(texte)].length;

  const focusAuMontage = useRef(c.focusAuMontage);
  useEffect(() => {
    if (!focusAuMontage.current) return;
    champ.current?.focus();
    champ.current?.select();
  }, []);
  const enregistrer = c.enregistrer;
  const fermerChamp = c.fermer;

  return (
    <form
      className="flex flex-col gap-2"
      noValidate
      onSubmit={(ev) => {
        ev.preventDefault();
        void enregistrer();
      }}
      onKeyDown={(ev) => {
        if (ev.key === 'Escape' && envoi !== 'en_cours') {
          ev.stopPropagation();
          fermerChamp();
        }
      }}
    >
      <label htmlFor={id} className="text-sm font-bold">
        Nom affiché
      </label>
      <input
        ref={champ}
        id={id}
        className={v2.champ}
        value={texte}
        autoComplete="name"
        aria-describedby={aide}
        aria-invalid={essaye && erreur ? true : undefined}
        onChange={(ev) => c.changer(ev.target.value)}
      />
      <p id={aide} className="m-0 text-sm text-muted-foreground">
        {aideCompte && <>{aideCompte} </>}
        Visible par vous et par l’équipe NTanova. Il ne prouve rien et n’ouvre aucun accès.{' '}
        <span aria-live="polite">
          {restants >= 0
            ? `${restants} caractère${restants > 1 ? 's' : ''} restant${restants > 1 ? 's' : ''}.`
            : `${-restants} caractère${restants < -1 ? 's' : ''} de trop.`}
        </span>
      </p>
      {essaye && erreur && (
        <p className={v2.erreur} role="alert">
          {erreur}
        </p>
      )}
      {refus && (
        <p className={v2.erreur} role="alert">
          {refus}
        </p>
      )}
      <div className="flex flex-wrap gap-2">
        <button
          type="submit"
          className={v2.bouton}
          disabled={envoi === 'en_cours'}
          aria-busy={envoi === 'en_cours' || undefined}
        >
          {envoi === 'en_cours' ? 'Enregistrement…' : 'Enregistrer'}
        </button>
        <button
          type="button"
          className={v2.boutonSecondaire}
          disabled={envoi === 'en_cours'}
          onClick={fermerChamp}
        >
          Annuler
        </button>
      </div>
    </form>
  );
}

/**
 * Sur téléphone : la feuille du bas, sans croix (« Annuler » la ferme, comme Échap et un appui au-dehors). Ouverte par un
 * état et non par un déclencheur Radix : elle rend elle-même le focus au bouton qui l'a ouverte.
 */
export function FeuilleNom({
  ouverte,
  fermer,
  retour,
  ...editeur
}: {
  ouverte: boolean;
  fermer: () => void;
  retour: React.RefObject<HTMLElement | null>;
  port: PortEspaceEcole;
  nom: string;
  surEnregistre: (nom: string) => void;
  aideCompte?: string;
  controle?: ControleNom;
}) {
  return (
    <Sheet open={ouverte} onOpenChange={(o) => !o && fermer()}>
      <SheetContent
        side="bottom"
        aria-describedby={undefined}
        showCloseButton={false}
        onCloseAutoFocus={(ev) => {
          ev.preventDefault();
          retour.current?.focus();
        }}
        className="gap-3 rounded-t-2xl px-4 pt-3 pb-6"
      >
        <span className="mx-auto h-1 w-9 rounded-full bg-input/40" aria-hidden="true" />
        <SheetTitle className="text-xl">Modifier mon profil</SheetTitle>
        {ouverte && <EditeurNom {...editeur} fermer={fermer} />}
      </SheetContent>
    </Sheet>
  );
}

/**
 * « Mon profil » : une ligne par information, à droite le geste qui dit ce qu'il change (ou « Google »). Chaque ligne est
 * un `div` du `dl` qui ne contient que ses `dt` et `dd` (HTML valide) ; la grille met le geste à droite.
 */
export function ResumeProfil({
  lu,
  nom,
  email,
  creeLe,
  surModifier,
  editeur,
  boutonModifier,
  aideNom,
  titre = 'Mon profil',
}: {
  /** Tant que le compte n'est pas relu, ni « Aucun nom » ni « Ajouter » : on ne sait pas encore. */
  lu: boolean;
  nom: string;
  email: string | null;
  creeLe: string | null;
  surModifier: () => void;
  /** Sur ordinateur, le champ sur place remplace la ligne du nom. */
  editeur: React.ReactNode | null;
  boutonModifier: React.Ref<HTMLButtonElement>;
  /** Une phrase sous la ligne du nom, lue avec le bouton (par exemple : où ce nom s'applique aussi). */
  aideNom?: string;
  /** Le titre de la section (« Mon profil » dans Mon compte). */
  titre?: string;
}) {
  const idAide = useId();
  const ligne =
    'grid grid-cols-[minmax(0,1fr)_auto] items-start gap-x-4 gap-y-0.5 border-b border-input py-3 last:border-b-0 last:pb-0 [&>dt]:col-start-1 [&>dt]:text-sm [&>dt]:text-muted-foreground';
  const geste = 'col-start-2 row-span-2 row-start-1 self-center';
  return (
    <section className={v2.carte} aria-labelledby="compte-profil">
      <h2 id="compte-profil" className={v2.titreSection}>
        {titre}
      </h2>
      <dl className="m-0 flex flex-col [&_dd]:m-0">
        <div className={ligne}>
          <dt className={editeur ? 'sr-only' : undefined}>Nom affiché</dt>
          {editeur ? (
            <dd className="col-span-2">{editeur}</dd>
          ) : !lu ? (
            <dd className="text-muted-foreground">Pas encore lu</dd>
          ) : (
            <>
              <dd className="font-bold [overflow-wrap:anywhere]" data-nom-affiche>
                {nom || <span className="font-normal text-muted-foreground">Aucun nom</span>}
              </dd>
              <dd className={geste}>
                <button
                  ref={boutonModifier}
                  type="button"
                  className={cn(v2.lien, 'min-h-11')}
                  aria-describedby={aideNom ? idAide : undefined}
                  onClick={surModifier}
                >
                  {nom ? 'Modifier' : 'Ajouter'}
                  <span className="sr-only"> le nom affiché</span>
                </button>
              </dd>
            </>
          )}
          {aideNom && !editeur && (
            <dd id={idAide} className="col-span-2 text-sm text-muted-foreground" data-aide-nom>
              {aideNom}
            </dd>
          )}
        </div>
        <div className={ligne}>
          <dt>Adresse de connexion</dt>
          <dd className="font-bold [overflow-wrap:anywhere]">{email ?? 'sans adresse'}</dd>
          <dd className={cn(geste, 'text-sm text-muted-foreground')}>
            Google
            <span className="sr-only"> : modifiable seulement dans votre compte Google</span>
          </dd>
        </div>
        {creeLe && (
          <div className={ligne}>
            <dt>Compte créé le</dt>
            <dd className="font-bold">{dateLongue(creeLe)}</dd>
          </div>
        )}
        <div className={ligne}>
          <dt>Mes données</dt>
          <dd className="font-bold">Ce que NTanova garde, comment le corriger ou l’effacer</dd>
          <dd className={geste}>
            <a className={v2.lien} href={LIEN_CONFIDENTIALITE}>
              Lire<span className="sr-only"> la page Confidentialité</span>
            </a>
          </dd>
        </div>
      </dl>
    </section>
  );
}
