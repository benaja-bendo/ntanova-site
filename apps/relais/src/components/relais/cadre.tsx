import { missionsEtPaie } from '@/config/env';
/**
 * Le cadre des écrans de l'espace relais, d'après les planches v2 (canevas du fondateur, 13/11) : l'en-tête blanc avec le
 * titre en Source Serif 4, et la barre du bas à quatre onglets. Tailwind et shadcn seulement (DESIGN_SYSTEM.md, § 6).
 */
import { Link, useLocation } from 'react-router';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';
import {
  IconeAide,
  IconeCompte,
  IconeFiche,
  IconeHorsLigne,
  IconeMaison,
  IconeMissions,
  IconeOuvrir,
  IconePaie,
  IconeRetour,
} from '@/components/ui/icones';
import { aller } from '@/lib/navigation';
import { useEnLigne } from '@/hooks/useEnLigne';

/** Hors ligne, l'en-tête le dit ; en ligne, il ne dit rien (planche : seul l'accueil montre « En ligne »). */
export function HorsLigne({ className }: { className?: string }) {
  const enLigne = useEnLigne();
  if (enLigne) return null;
  return (
    <span
      className={cn(
        'inline-flex items-center gap-1.5 rounded-full bg-neutre px-2.5 py-0.5 text-[13px] font-bold text-neutre-foreground',
        className,
      )}
    >
      <IconeHorsLigne className="size-3.5" aria-hidden />
      Hors ligne
    </span>
  );
}

/** Le nom du relais reste visible sur les téléphones partagés. */
export function EnteteRelais({ prenom, aide }: { prenom: string; aide: string }) {
  return (
    <header className="sticky top-0 z-10 flex items-center gap-2 bg-primary-strong py-2 pr-2 pl-4 text-primary-foreground">
      <img src="/favicon.svg" alt="" width={28} height={22} />
      <h1
        className="m-0 min-w-0 flex-1 wrap-anywhere font-serif text-lg leading-tight font-bold text-primary-foreground"
        tabIndex={-1}
        data-retour-liste
      >
        NTanova
        <span className="block font-sans text-sm font-medium">
          Relais{prenom && ' · ' + prenom}
        </span>
      </h1>
      <PastilleEnLigne />
      <Link
        to={aide}
        aria-label="Aide"
        className="flex size-11 items-center justify-center rounded-md text-primary-foreground outline-none focus-visible:ring-[3px] focus-visible:ring-primary-foreground"
      >
        <IconeAide className="size-6" />
      </Link>
    </header>
  );
}

/** L'en-tête d'un écran principal : le titre (h1), à droite ce qu'on veut (un lien, un état). */
export function EnTete({ titre, droite }: { titre: string; droite?: ReactNode }) {
  return (
    <header className="sticky top-0 z-10 flex min-h-[60px] items-center gap-3 border-b border-border bg-card px-4">
      <h1
        className="m-0 flex-1 font-serif text-[19px] leading-tight font-bold text-foreground"
        tabIndex={-1}
        data-retour-liste
      >
        {titre}
      </h1>
      <HorsLigne />
      {droite}
    </header>
  );
}

/** L'état du réseau sur l'accueil (planche : la pastille « En ligne », verte, ou « Hors ligne »). */
export function PastilleEnLigne() {
  const enLigne = useEnLigne();
  return enLigne ? (
    <span className="inline-flex items-center gap-1.5 rounded-full bg-succes px-2.5 py-[3px] text-[13px] font-bold text-succes-foreground">
      <span className="size-2 rounded-full bg-primary" aria-hidden />
      En ligne
    </span>
  ) : (
    <HorsLigne />
  );
}

/**
 * L'en-tête d'un écran ouvert depuis un autre (une mission, une fiche) : la flèche de retour, le titre en serif et une ligne
 * de contexte (« Confiée par NTanova le … »).
 */
export function EnTeteRetour({
  titre,
  sousTitre,
  retour,
  libelleRetour = 'Revenir',
  droite,
}: {
  titre: string;
  sousTitre?: ReactNode;
  /** Un écran (`missions`), ou un geste (revenir d'où l'on vient). */
  retour: string | (() => void);
  libelleRetour?: string;
  droite?: ReactNode;
}) {
  return (
    <header className="sticky top-0 z-10 flex min-h-[60px] items-center gap-1.5 border-b border-border bg-card py-1.5 pr-3 pl-1">
      <button
        type="button"
        aria-label={libelleRetour}
        onClick={() => (typeof retour === 'string' ? aller(retour) : retour())}
        className="flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-md border-0 bg-transparent p-0 text-foreground outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
      >
        <IconeRetour className="size-[22px]" />
      </button>
      <span className="flex min-w-0 flex-1 flex-col">
        <h1
          className="m-0 font-serif text-[19px] leading-tight font-bold"
          tabIndex={-1}
          data-retour-liste
        >
          {titre}
        </h1>
        {sousTitre && <span className="text-[13px] text-muted-foreground">{sousTitre}</span>}
      </span>
      <HorsLigne />
      {droite}
    </header>
  );
}

/** Le pied fixe d'un écran (« Prendre la photo », « Suivant ») : blanc, filet en haut, au-dessus du clavier. */
export function PiedFixe({ children }: { children: ReactNode }) {
  return (
    <footer className="sticky bottom-0 z-10 flex flex-col gap-2 border-t border-border bg-card px-4 pt-2.5 pb-4">
      {children}
    </footer>
  );
}

/**
 * Une ligne qui ouvre un autre écran (`to`, une adresse de l'application) ou une page extérieure (`href`, ouverte dans un
 * nouvel onglet) : titre en gras, une ligne douce, le chevron à droite.
 */
export function LigneLien({
  to,
  href,
  titre,
  detail,
  className,
}: {
  to?: string;
  href?: string;
  titre: ReactNode;
  detail?: ReactNode;
  className?: string;
}) {
  const classes = cn(
    'flex min-h-[72px] items-center gap-3 px-4 py-3 text-foreground no-underline outline-none focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:ring-inset',
    className,
  );
  const contenu = (
    <>
      <span className="flex min-w-0 flex-1 flex-col gap-0.5">
        <b className="text-[17px]">{titre}</b>
        {detail && <span className="text-sm text-muted-foreground">{detail}</span>}
      </span>
      <IconeOuvrir className="size-5 text-foreground" />
    </>
  );
  return href ? (
    <a href={href} target="_blank" rel="noopener noreferrer" className={classes}>
      {contenu}
    </a>
  ) : (
    <Link to={to ?? '/'} className={classes}>
      {contenu}
    </Link>
  );
}

const onglets = [
  missionsEtPaie
    ? { chemin: 'missions', libelle: 'Missions', Icone: IconeMissions }
    : { chemin: 'missions', libelle: 'Accueil', Icone: IconeMaison },
  { chemin: 'fiches', libelle: 'Mes fiches', Icone: IconeFiche },
  ...(missionsEtPaie ? [{ chemin: 'paie', libelle: 'Ma paie', Icone: IconePaie }] : []),
  { chemin: 'compte', libelle: 'Compte', Icone: IconeCompte },
];

/** La barre du bas : seulement ce qui sert, l'onglet ouvert souligné en haut. `#lot` et `#mission/…` sont l'accueil. */
export function BarreDuBas() {
  const [ecranLu = 'missions'] = useLocation().pathname.split('/').filter(Boolean);
  const ecran = ['lot', 'mission', 'aide'].includes(ecranLu) ? 'missions' : ecranLu;
  return (
    <nav
      className={cn(
        'sticky bottom-0 z-10 grid border-t border-border bg-card',
        missionsEtPaie ? 'grid-cols-4' : 'grid-cols-3',
      )}
      aria-label="Espace relais"
    >
      {onglets.map(({ chemin, libelle, Icone }) => {
        const ouvert = ecran === chemin;
        return (
          <Link
            key={chemin}
            to={`/${chemin}`}
            aria-current={ouvert ? 'page' : undefined}
            className={cn(
              'flex min-h-16 flex-col items-center justify-center gap-0.5 pt-[9px] pb-3 text-xs font-bold no-underline outline-none focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:ring-inset',
              ouvert
                ? 'text-primary-strong shadow-[inset_0_3px_0_var(--marque)]'
                : 'text-muted-foreground',
            )}
          >
            <Icone className="size-[22px]" aria-hidden />
            {libelle}
          </Link>
        );
      })}
    </nav>
  );
}

/** Le surtitre d'une section (« DÉJÀ PAYÉ ») : 12 px, capitales espacées, texte doux. */
export function Surtitre({ children, className }: { children: ReactNode; className?: string }) {
  return (
    <h2
      className={cn(
        'm-0 font-sans text-xs font-bold tracking-[0.08em] text-muted-foreground uppercase',
        className,
      )}
    >
      {children}
    </h2>
  );
}
