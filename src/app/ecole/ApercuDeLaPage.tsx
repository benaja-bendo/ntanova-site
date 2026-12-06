/**
 * Lot C1 de « Mon école » (planches `Cn-p2-editeur-tel` et `-ordi`, reprise du 05/12) : la page du site, comme un parent la
 * voit. En tête, la couverture, le logo (ou ses initiales), le nom de l'école et le site, puis trois commandes compactes
 * (voir la page, copier son lien, le suivi) ; ensuite un bloc par rubrique, son état et son geste.
 *
 * Les blocs lisent la version PUBLIÉE (`PortVitrineEcole.pagePubliee`). Horaires et Équipements y ajoutent leur correction
 * (« Correction proposée », « Acceptée, en attente de mise en ligne », « Sur votre page ») et la commande « Modifier » ;
 * les autres blocs n'ont pas de circuit : « Demander un changement à NTanova » ouvre Contact (nouvel onglet).
 *
 * La lecture publique est à part de celle des rubriques corrigeables : sa panne ne bloque ni une correction ni son suivi.
 */
import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import {
  blocsDeLApercu,
  imagesDeLEnTete,
  initialesDeLEcole,
  lienDemandeDeChangement,
  libelleEtatBloc,
  type BlocApercu,
  type BlocCircuit,
  ligneDuSite,
  type EtatBloc,
} from '../../modele/apercu-page';
import { jourDuCongo } from '../../modele/date-declaration';
import type { PortEspaceEcole } from '../../modele/espace-ecole';
import type { PageServie } from '../../modele/page-servie';
import { ErreurReseau, type EcolePubliee } from '../../modele/ports';
import { IconeAttente, IconeCamera, IconeCorriger, IconeFait } from '@/ui/shadcn/icones';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';

export type LecturePubliee =
  | { etat: 'lecture' }
  | { etat: 'pret'; ecole: EcolePubliee | null }
  | { etat: 'erreur'; reseau: boolean };

/** La page publiée du site, lue à l'ouverture de « Ma page » et au retour sur l'écran ; une réponse d'un autre compte est jetée. */
export function usePagePubliee(port: PortEspaceEcole, siteId: string) {
  const [lecture, setLecture] = useState<LecturePubliee>({ etat: 'lecture' });
  const enCours = useRef(0);
  // La lecture rend son résultat (ou rien, si une autre l'a remplacée ou si le compte a changé) ; l'appliquer est un autre geste.
  const charger = useCallback(async (): Promise<LecturePubliee | null> => {
    const moi = port.compte();
    const n = ++enCours.current;
    const courante = () => n === enCours.current && port.compte() === moi;
    try {
      const ecole = await port.pagePubliee(siteId);
      return courante() ? { etat: 'pret', ecole } : null;
    } catch (e) {
      return courante()
        ? { etat: 'erreur', reseau: e instanceof ErreurReseau || !navigator.onLine }
        : null;
    }
  }, [port, siteId]);
  useEffect(() => {
    let actif = true;
    const lireEtPoser = () =>
      void charger().then((l) => {
        if (actif && l) setLecture(l);
      });
    lireEtPoser();
    const auRetour = () => {
      if (document.visibilityState === 'visible') lireEtPoser();
    };
    document.addEventListener('visibilitychange', auRetour);
    addEventListener('online', auRetour);
    return () => {
      actif = false;
      document.removeEventListener('visibilitychange', auRetour);
      removeEventListener('online', auRetour);
    };
  }, [charger]);
  const lire = async () => {
    setLecture({ etat: 'lecture' });
    const l = await charger();
    if (l) setLecture(l);
  };
  return { lecture, lire };
}

/**
 * Reprise du 05/12 : la page SERVIE du site (ce que lisent les familles), lue à l'ouverture et au retour sur l'écran.
 * `numeroPublic` nul : rien à lire (site sans fiche publiée). Une réponse d'un autre compte ou d'un autre site est jetée.
 */
export function usePageServie(
  port: PortEspaceEcole,
  numeroPublic: string | null,
): PageServie | 'indisponible' | 'lecture' {
  const [lecture, setLecture] = useState<{
    numero: string | null;
    servie: PageServie | 'indisponible' | 'lecture';
  }>({ numero: numeroPublic, servie: 'lecture' });
  const enCours = useRef(0);
  useEffect(() => {
    if (!numeroPublic) return;
    let actif = true;
    const lireEtPoser = () => {
      const moi = port.compte();
      const n = ++enCours.current;
      void port.pageServie(numeroPublic).then(
        (servie) => {
          if (actif && n === enCours.current && port.compte() === moi)
            setLecture({ numero: numeroPublic, servie });
        },
        () => {
          if (actif && n === enCours.current && port.compte() === moi)
            setLecture({ numero: numeroPublic, servie: 'indisponible' });
        },
      );
    };
    lireEtPoser();
    const auRetour = () => {
      if (document.visibilityState === 'visible') lireEtPoser();
    };
    document.addEventListener('visibilitychange', auRetour);
    addEventListener('online', auRetour);
    return () => {
      actif = false;
      document.removeEventListener('visibilitychange', auRetour);
      removeEventListener('online', auRetour);
    };
  }, [port, numeroPublic]);
  return lecture.numero === numeroPublic ? lecture.servie : 'lecture';
}

// L'en-tête -------------------------------------------------------------------------------------------------------------

/** Une image de la page servie (même origine) ; absente ou pas encore construite, la place reste reconnaissable. */
function ImageServie({
  src,
  className,
  repli,
}: {
  src: string | null;
  className: string;
  repli: ReactNode;
}) {
  const [manque, setManque] = useState<string | null>(null);
  if (!src || manque === src) return <>{repli}</>;
  return <img src={src} alt="" className={className} onError={() => setManque(src)} />;
}

/**
 * Le haut de la page, comme celui de la fiche : la couverture (sinon l'enseigne datée), le rond du logo (sinon les
 * initiales), le nom de l'école et le site. Les images viennent de la page servie : elles montrent ce que voient les
 * familles, et une image publiée depuis la dernière mise à jour du site garde sa place vide jusque-là.
 */
export function EnTeteDeLaPage({
  lecture,
  nom,
  site,
  commandes,
  apercuCouverture,
  apercuLogo,
  surCouverture,
  surLogo,
  surNom,
}: {
  lecture: LecturePubliee;
  nom: string;
  site: string;
  commandes: ReactNode;
  apercuCouverture?: string | null | undefined;
  apercuLogo?: string | null | undefined;
  surCouverture?: (() => void) | undefined;
  surLogo?: (() => void) | undefined;
  surNom?: (() => void) | undefined;
}) {
  const ecole = lecture.etat === 'pret' ? lecture.ecole : null;
  const { couverture: couvPub, logo: logoPub } = imagesDeLEnTete(ecole);
  const couverture = apercuCouverture !== undefined ? apercuCouverture : couvPub;
  const logo = apercuLogo !== undefined ? apercuLogo : logoPub;
  const lieu = ecole?.divisionNoms.at(-1) ?? null;
  const connue = lecture.etat === 'pret';
  return (
    <section className="flex flex-col" aria-labelledby="ma-page-nom" data-en-tete-page>
      {/* Au téléphone, la couverture touche le bandeau et les bords (le titre lu seul laisse 36 px au-dessus). */}
      <div className="relative -mx-4 -mt-9 overflow-hidden bg-muted lg:mx-0 lg:mt-0 lg:rounded-xl">
        <ImageServie
          src={couverture}
          className="block h-28 w-full object-cover lg:h-48"
          repli={
            <div
              className={cn(
                'flex h-28 items-center justify-center gap-2 border-2 border-dashed border-border text-sm text-muted-foreground lg:h-48 lg:rounded-xl',
              )}
              data-sans-couverture
            >
              {connue && (
                <>
                  <IconeCamera className="size-4" aria-hidden />
                  {ecole ? 'Pas de couverture publiée' : 'Pas encore de page publiée'}
                </>
              )}
            </div>
          }
        />
        {surCouverture && (
          <button
            type="button"
            onClick={surCouverture}
            className="absolute right-3 bottom-3 inline-flex min-h-11 items-center gap-1.5 rounded-lg border border-border bg-card/95 px-3 text-sm font-semibold text-foreground shadow-sm hover:bg-card"
            data-action="entete-couverture"
          >
            <IconeCamera className="size-4" aria-hidden />
            Couverture
          </button>
        )}
      </div>
      <div className="relative z-10 -mt-9 flex flex-wrap items-end gap-3 px-1 lg:px-4">
        <span
          className="flex size-[72px] shrink-0 items-center justify-center overflow-hidden rounded-full border-4 border-card bg-primary font-serif text-xl font-bold text-primary-foreground"
          aria-hidden="true"
          data-rond-ecole
        >
          <ImageServie
            src={logo}
            className="size-full bg-card object-contain"
            repli={initialesDeLEcole(nom, ecole?.sigle)}
          />
        </span>
        {surLogo ? (
          <button
            type="button"
            onClick={surLogo}
            className={cn(v2.boutonSecondaire, 'mb-0.5 min-h-11 text-sm')}
            data-action="entete-logo"
          >
            <IconeCamera className="size-4" aria-hidden />
            {logo ? 'Changer le logo' : 'Ajouter un logo'}
          </button>
        ) : (
          connue &&
          !logo && (
            <span className="pb-1 text-sm text-muted-foreground">
              {ecole ? 'Pas de logo : vos initiales' : ''}
            </span>
          )
        )}
      </div>
      <div className="mt-2 flex flex-wrap items-center gap-2">
        <h2 id="ma-page-nom" className="m-0 font-serif text-2xl leading-tight font-bold">
          {nom}
        </h2>
        {surNom && (
          <button
            type="button"
            onClick={surNom}
            className={cn(v2.lien, 'min-h-11 px-2.5 text-sm no-underline')}
            data-action="entete-nom"
          >
            <IconeCorriger className="size-4" aria-hidden />
            Modifier le nom
          </button>
        )}
      </div>
      <p className="m-0 text-muted-foreground">{ligneDuSite(site, lieu)}</p>
      <div className="mt-3">{commandes}</div>
    </section>
  );
}

// Les blocs -------------------------------------------------------------------------------------------------------------

const tonDeLaPastille = {
  succes: v2.pastilleSucces,
  neutre: v2.pastilleNeutre,
  attention: v2.pastilleAttention,
} as const;

const tonDeLEtat: Record<EtatBloc, keyof typeof tonDeLaPastille> = {
  publie: 'neutre',
  absent: 'neutre',
  masque: 'attention',
  sans_page: 'neutre',
};

function Pastille({
  texte,
  ton,
  icone = null,
}: {
  texte: string;
  ton: keyof typeof tonDeLaPastille;
  icone?: 'fait' | 'attente' | null;
}) {
  return (
    <span className={cn(tonDeLaPastille[ton], 'w-fit max-w-full gap-1 whitespace-normal')}>
      {icone === 'fait' && <IconeFait className="size-3.5" aria-hidden />}
      {icone === 'attente' && <IconeAttente className="size-3.5" aria-hidden />}
      {texte}
    </span>
  );
}

/** Un bloc de la page : titre et commande sur une ligne, l'état dessous, ce que lit un parent, puis l'aide éventuelle. */
export function Bloc({
  id,
  titre,
  pastille,
  commun,
  vide = false,
  commande,
  aide,
  children,
}: {
  id: string;
  titre: string;
  pastille: ReactNode;
  commun?: string | null;
  /** Rien à montrer : le bloc garde sa place, en pointillés (planche). */
  vide?: boolean;
  commande?: ReactNode;
  aide?: ReactNode;
  children?: ReactNode;
}) {
  return (
    <section
      className={cn(v2.carte, 'h-full min-w-0', vide && 'border-2 border-dashed')}
      aria-labelledby={`ma-page-${id}`}
      data-rubrique={id}
    >
      <div className="flex flex-col items-start gap-1.5">
        <div className="flex w-full items-start justify-between gap-3">
          <h3 id={`ma-page-${id}`} className="m-0 font-serif text-lg leading-snug font-bold">
            {titre}
          </h3>
          {commande}
        </div>
        {pastille}
      </div>
      {commun && <p className="m-0 text-sm text-muted-foreground">{commun}</p>}
      {children}
      {aide && <div className="mt-auto">{aide}</div>}
    </section>
  );
}

/** Ce que lit un parent, ligne à ligne : le libellé à gauche, la valeur à droite (empilés si la place manque). */
function Lignes({ lignes }: { lignes: BlocApercu['lignes'] }) {
  if (!lignes.length) return null;
  return (
    <dl className="m-0 flex flex-col divide-y divide-border">
      {lignes.map((l, i) => (
        <div key={i} className="flex flex-wrap justify-between gap-x-4 gap-y-0.5 py-2">
          <dt className="text-muted-foreground">{l.libelle}</dt>
          <dd className="m-0 font-bold break-words">{l.valeur}</dd>
        </div>
      ))}
    </dl>
  );
}

/** Un bloc sans circuit : la version publiée et l'aide honnête, Contact. */
export function BlocPublie({
  bloc,
  numeroPublic,
}: {
  bloc: BlocApercu;
  numeroPublic: string | null;
}) {
  return (
    <Bloc
      id={bloc.rubrique}
      titre={bloc.titre}
      pastille={<Pastille texte={libelleEtatBloc[bloc.etat]} ton={tonDeLEtat[bloc.etat]} />}
      commun={bloc.commun}
      vide={bloc.etat === 'absent' || bloc.etat === 'sans_page'}
      aide={
        <a
          className={cn(v2.lien, 'min-h-12')}
          href={lienDemandeDeChangement(bloc.motif, numeroPublic)}
          target="_blank"
          rel="noopener"
        >
          Demander un changement à NTanova
          <span className="sr-only"> : {bloc.titre.toLowerCase()} (Contact, nouvel onglet)</span>
        </a>
      }
    >
      <Lignes lignes={bloc.lignes} />
      {bloc.phrase && <p className="m-0 text-sm">{bloc.phrase}</p>}
      {bloc.etat === 'sans_page' && (
        <p className="m-0 text-sm">Rien n’est encore publié pour ce site.</p>
      )}
    </Bloc>
  );
}

const LIBELLE_COMMANDE = {
  modifier: 'Modifier',
  reprendre: 'Reprendre la saisie',
  voir: 'Voir ma correction',
} as const;

/** Un bloc à circuit (mot, horaires, équipements) : ce que lisent les familles, la correction, et la vraie commande. */
export function BlocACircuit({
  id,
  titre,
  bloc,
  quoi,
  ouvrir,
  commun = null,
  lecture = false,
}: {
  id: string;
  titre: string;
  bloc: BlocCircuit;
  /** Pour le lecteur d'écran : « les horaires », « les équipements et services ». */
  quoi: string;
  ouvrir: () => void;
  /** Ce qui vaut pour tous les sites (le mot de la direction) ; sinon rien. */
  commun?: string | null;
  /** L'accès ne permet que de lire la rubrique (le mot pour un accès limité au site) : « Lire », jamais « Modifier ». */
  lecture?: boolean;
}) {
  const libelle =
    lecture && bloc.commande === 'modifier' ? 'Lire' : LIBELLE_COMMANDE[bloc.commande];
  return (
    <Bloc
      id={id}
      titre={titre}
      commun={commun}
      pastille={<Pastille texte={bloc.pastille} ton={bloc.ton} icone={bloc.icone} />}
      vide={!bloc.famille && !bloc.enregistre && !bloc.correction}
      commande={
        <button
          type="button"
          className={cn(
            bloc.commande === 'reprendre' ? v2.bouton : v2.boutonSecondaire,
            'shrink-0 gap-1.5 px-3',
          )}
          onClick={ouvrir}
        >
          {bloc.commande === 'modifier' && !lecture && (
            <IconeCorriger className="size-4" aria-hidden />
          )}
          {libelle}
          <span className="sr-only"> : {quoi}</span>
        </button>
      }
    >
      {(bloc.famille || bloc.enregistre) && (
        <dl className="m-0 flex flex-col gap-1 border-t border-border pt-2">
          {[bloc.famille, bloc.enregistre].map(
            (l) =>
              l && (
                <div
                  key={l.legende}
                  className="flex flex-wrap justify-between gap-x-4 gap-y-0.5"
                  data-enregistre={l === bloc.enregistre ? '' : undefined}
                >
                  <dt className="text-muted-foreground">{l.legende}</dt>
                  <dd className={cn('m-0 break-words', l === bloc.famille && 'font-bold')}>
                    {l.texte}
                  </dd>
                </div>
              ),
          )}
        </dl>
      )}
      {bloc.correction && (
        <div className="flex flex-col gap-0.5 rounded-lg bg-muted px-3 py-2" data-correction>
          <p className="m-0 text-sm">{bloc.correction.legende}</p>
          <p className="m-0 font-bold break-words">{bloc.correction.texte}</p>
        </div>
      )}
      {bloc.vide && <p className="m-0 text-sm">{bloc.vide}</p>}
      {bloc.avertissement && (
        <p className="m-0 text-sm text-muted-foreground" data-avertissement-page>
          {bloc.avertissement}
        </p>
      )}
    </Bloc>
  );
}

/**
 * Les blocs de la page, dans l'ordre des planches : `branches` place les rubriques à circuit (mot, horaires, équipements) à leur
 * rang ; les autres viennent de la version publiée. Lecture en cours ou en panne : les blocs à circuit restent.
 */
export function BlocsDeLaPage({
  lecture,
  relire,
  numeroPublic,
  plusieursSites,
  branches,
}: {
  lecture: LecturePubliee;
  relire: () => void;
  numeroPublic: string | null;
  /** L'école a plusieurs sites (ceux de vos accès ; une fiche qui porte un nom de site le dit aussi). */
  plusieursSites: boolean;
  branches: {
    identite?: ReactNode | undefined;
    mot: ReactNode;
    frais?: ReactNode | undefined;
    contact: ReactNode;
    horaires: ReactNode;
    niveaux?: ReactNode | undefined;
    admission?: ReactNode | undefined;
    equipements: ReactNode;
    adresse?: ReactNode | undefined;
    photos?: ReactNode | undefined;
    nouvelles?: ReactNode | undefined;
  };
}) {
  const blocs =
    lecture.etat === 'pret'
      ? blocsDeLApercu(lecture.ecole, {
          aujourdhui: jourDuCongo(),
          plusieursSites: plusieursSites || !!lecture.ecole?.etiquette,
        })
      : [];
  const avant = (rubriques: readonly string[]) =>
    blocs
      .filter((b) => rubriques.includes(b.rubrique))
      .map((b) => <BlocPublie key={b.rubrique} bloc={b} numeroPublic={numeroPublic} />);
  return (
    <>
      {lecture.etat === 'lecture' && (
        <p className="m-0 text-muted-foreground" role="status">
          Lecture de la version publiée…
        </p>
      )}
      {lecture.etat === 'erreur' && (
        <div className={cn(v2.bandeAttention, 'flex-col items-start')} role="status">
          <p className="m-0">
            {lecture.reseau
              ? 'Pas de réseau : la version publiée de votre page n’a pas pu être lue.'
              : 'La lecture de la version publiée de votre page a échoué.'}{' '}
            Le mot de la direction, votre contact, vos horaires, vos équipements et le suivi restent
            disponibles.
          </p>
          <button type="button" className={v2.lien} onClick={relire}>
            Réessayer
          </button>
        </div>
      )}
      <h2 id="ma-page-rubriques" tabIndex={-1} className="sr-only">
        Votre page, rubrique par rubrique
      </h2>
      <div className="grid items-stretch gap-3 lg:grid-cols-2">
        {branches.identite ?? avant(['identite'])}
        {branches.mot}
        {branches.frais ?? avant(['frais'])}
        {branches.contact}
        {branches.horaires}
        {branches.niveaux ?? avant(['niveaux'])}
        {branches.admission ?? avant(['admission'])}
        {branches.equipements}
        {branches.adresse ?? avant(['adresse'])}
        {branches.photos ?? avant(['photos'])}
        {branches.nouvelles ?? avant(['nouvelles'])}
      </div>
    </>
  );
}
