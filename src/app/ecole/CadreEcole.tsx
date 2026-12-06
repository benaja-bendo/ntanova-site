/**
 * Le cadre de « Mon école » (lot E, 03/12 ; refonte du 03/12 soir ; ticket 291, planches `Cn-p2-accueil-tel` et `-ordi`) :
 * l'école est chez elle, NTanova la lui présente.
 * - Ordinateur (64 rem et plus) : un volet gauche vert. En haut, « Mon école », puis l'école, le site et ses cycles (avec
 *   « Changer » dès qu'il y a deux sites ouverts) ; au milieu l'Accueil, puis les modules (aujourd'hui « Gérer la page » :
 *   Ma page, Suivi) ; en pied, l'aide (Contact) et le compte, qui ouvre Mon profil · Accès et options · Se déconnecter.
 * - Téléphone : une barre du haut (le logo, « Mon école », l'aide, le rond du compte qui ouvre le même menu), sous elle
 *   l'école et le site, et une barre du bas Accueil · Ma page · Suivi, mêmes mots, icônes et ordre. Le contenu garde sa
 *   dernière action au-dessus d'elle.
 * Les destinations vivent dans l'adresse (`#accueil`, `#page`, `#suivi`, `#acces`, `#profil`) : le retour du navigateur
 * les suit. Le rond porte l'initiale de l'adresse, comme l'administration.
 */
import {
  useEffect,
  useId,
  useLayoutEffect,
  useRef,
  useState,
  type FocusEvent,
  type ReactNode,
  type RefObject,
} from 'react';
import { nomHumainDuSite, siteEnMots, type MandatEcole } from '../../modele/espace-ecole';
import type { Utilisateur } from '../../modele/ports';
import type { SiteProposable } from '../../modele/vitrine-ecole';
import { Icone } from '@/ui/icones/Icone';
import type { NomIcone } from '@/ui/icones/registre';
import { cn } from '@/lib/utils';
import type { RubriqueEcole } from './session-onglet';

type Destination = {
  rubrique: Exclude<RubriqueEcole, 'acces' | 'profil' | 'choisir'>;
  libelle: string;
  icone: NomIcone;
};

/** L'Accueil : NTanova présente l'école à elle-même ; il ne dépend d'aucun module. */
export const ACCUEIL: Destination = { rubrique: 'accueil', libelle: 'Accueil', icone: 'maison' };

/**
 * Les modules : une fonction de NTanova pour l'école, avec ses destinations. Aujourd'hui un seul ; un module ne s'ajoute
 * ici que le jour où sa fonction existe (aucune entrée « bientôt »).
 */
export const MODULES: readonly {
  id: string;
  titre: string;
  destinations: readonly Destination[];
}[] = [
  {
    id: 'gerer-la-page',
    titre: 'Gérer la page',
    destinations: [
      { rubrique: 'page', libelle: 'Ma page', icone: 'fiche' },
      { rubrique: 'suivi', libelle: 'Suivi', icone: 'attente' },
    ],
  },
];

/** Toutes les destinations, dans l'ordre : la barre du bas du téléphone les met à plat. */
export const DESTINATIONS: readonly Destination[] = [
  ACCUEIL,
  ...MODULES.flatMap((m) => m.destinations),
];

function Logo() {
  return (
    <svg width="30" height="23" viewBox="-2.5 -2.5 163 125" aria-hidden="true" className="shrink-0">
      <path
        fill="var(--texte-sur-marque)"
        d="M0 7Q0 2 5 2L24.8 2Q29.8 2 29.8 7L29.8 112.8Q29.8 117.8 24.8 117.8L5 117.8Q0 117.8 0 112.8Z"
      />
      <path
        fill="var(--jaune)"
        d="M82.13 2.8Q83.2 0 86.2 0L118.2 0Q121.2 0 120.13 2.8L76.37 117Q75.3 119.8 72.3 119.8L40.3 119.8Q37.3 119.8 38.37 117Z"
      />
      <path
        fill="var(--rouge)"
        d="M128 7Q128 2 133 2L152.8 2Q157.8 2 157.8 7L157.8 112.8Q157.8 117.8 152.8 117.8L133 117.8Q128 117.8 128 112.8Z"
      />
    </svg>
  );
}

/**
 * Le site choisi, en mots : « Site Plateau » ; un nom qui dit déjà « Site » n'est pas redoublé, et un site sans nom (la base
 * rend alors son identifiant technique) se lit « Site sans nom » (ticket 291).
 */
export const libelleSite = (s: SiteProposable | null) => (s ? siteEnMots(s.site) : '');

/** Un menu qui s'ouvre sous un bouton : Échap le ferme (le focus revient au bouton), comme un clic ou un Tab en dehors. */
function useMenu(
  racine: RefObject<HTMLDivElement | null>,
  declencheur: RefObject<HTMLButtonElement | null>,
) {
  const [ouvert, setOuvert] = useState(false);
  const id = useId();
  useEffect(() => {
    if (!ouvert) return;
    const touche = (ev: KeyboardEvent) => {
      if (ev.key !== 'Escape') return;
      setOuvert(false);
      declencheur.current?.focus();
    };
    const dehors = (ev: Event) => {
      if (racine.current && !racine.current.contains(ev.target as Node)) setOuvert(false);
    };
    addEventListener('keydown', touche);
    addEventListener('pointerdown', dehors);
    return () => {
      removeEventListener('keydown', touche);
      removeEventListener('pointerdown', dehors);
    };
  }, [ouvert, racine, declencheur]);
  const focusSorti = (ev: FocusEvent<HTMLElement>) => {
    if (ev.relatedTarget && !racine.current?.contains(ev.relatedTarget as Node)) setOuvert(false);
  };
  return { ouvert, setOuvert, id, focusSorti };
}

/** Une école telle qu'on peut la nommer : par ses sites ouverts, ou par un accès seul (suspendu, sans site ouvert). */
interface EcoleNommable {
  etablissementId: string;
  etablissement: string;
  numeroPublic?: string | null;
  site?: string | null;
  suspendu?: boolean;
}

/**
 * La mention distinctive de chaque école, par identifiant d'établissement (jamais par nom). Seules les écoles dont un
 * autre établissement porte le même nom en reçoivent une : le numéro de leur fiche publique, sinon « accès suspendu »
 * quand tous leurs accès le sont, sinon leurs sites, sinon leur rang. Les sites ouverts ET les accès comptent : une
 * homonyme suspendue (sans site ouvert) distingue encore l'autre dans Mes accès et « Quitter cette école ».
 */
export function detailsDesEcoles(
  sites: readonly SiteProposable[],
  mandats: readonly MandatEcole[] = [],
): Map<string, string | null> {
  const entrees: EcoleNommable[] = [
    ...sites.map((s) => ({ ...s, suspendu: false })),
    ...mandats.map((m) => ({
      etablissementId: m.etablissementId,
      etablissement: m.etablissement,
      site: m.site,
      suspendu: m.statut === 'suspendu',
    })),
  ];
  const ordre = [...new Set(entrees.map((e) => e.etablissementId))];
  const ecoles = ordre.map((id) => {
    const siennes = entrees.filter((e) => e.etablissementId === id);
    return { id, nom: siennes[0]!.etablissement, siennes, detail: null as string | null };
  });
  for (const e of ecoles) {
    const memes = ecoles.filter((h) => h.nom === e.nom);
    if (memes.length < 2) continue;
    const numero = e.siennes.find((x) => x.numeroPublic)?.numeroPublic;
    const brut = numero
      ? `page n° ${numero}`
      : e.siennes.every((x) => x.suspendu)
        ? 'accès suspendu'
        : [...new Set(e.siennes.map((x) => nomHumainDuSite(x.site)).filter(Boolean))].join(', ');
    const pris = memes.filter((h) => h !== e).some((h) => h.detail === brut);
    e.detail = brut && !pris ? brut : `école ${memes.indexOf(e) + 1}`;
  }
  return new Map(ecoles.map((e) => [e.id, e.detail]));
}

/** Les écoles du sélecteur, groupées par identifiant d'établissement, avec la mention commune à tout l'écran. */
export function groupesDEcoles(
  sites: readonly SiteProposable[],
  details: Map<string, string | null> = detailsDesEcoles(sites),
) {
  const ordre = [...new Set(sites.map((s) => s.etablissementId))];
  return ordre.map((id) => {
    const siens = sites.filter((s) => s.etablissementId === id);
    return { id, nom: siens[0]!.etablissement, sites: siens, detail: details.get(id) ?? null };
  });
}

/**
 * Le nom d'une école tel qu'il s'affiche partout (titres, Mes accès, Quitter) : avec sa mention distinctive quand une
 * autre école porte le même nom, sinon le nom seul.
 */
export function nommerAvec(details: Map<string, string | null>) {
  return (etablissementId: string, nom: string) => {
    const detail = details.get(etablissementId);
    return detail ? `${nom} (${detail})` : nom;
  };
}

const ligneMenu =
  'flex min-h-12 w-full cursor-pointer items-center gap-3 border-0 border-b border-border bg-transparent px-4 text-left font-sans text-base font-bold text-foreground no-underline outline-none last:border-b-0 focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:ring-inset [@media(hover:hover)]:hover:bg-muted';

/**
 * L'école et le site ouverts. Une seule école et un seul site : un bloc qui dit où l'on est, sans geste. Plusieurs :
 * le même bloc devient un bouton qui ouvre la liste (une ligne par site, groupées par établissement).
 */
function SelecteurEcole({
  site,
  sites,
  choisir,
  saisies,
  variante,
  details,
  voirTout,
  cycles,
}: {
  site: SiteProposable | null;
  sites: readonly SiteProposable[];
  choisir: (id: string) => void;
  /** Les cycles du site ouvert en mots, seulement s'ils décrivent ce site (`cyclesDuSite`). */
  cycles: string | null;
  /** Ouvre « Quelle école, quel site ? » : tous les accès, avec le rôle sur chaque site. */
  voirTout: () => void;
  saisies: ReadonlySet<string>;
  variante: 'cote' | 'haut';
  /** Les mentions distinctives communes à tout l'écran (sites et accès). */
  details?: Map<string, string | null> | undefined;
}) {
  const racine = useRef<HTMLDivElement>(null);
  const declencheur = useRef<HTMLButtonElement>(null);
  const m = useMenu(racine, declencheur);
  const cote = variante === 'cote';
  const groupes = groupesDEcoles(sites, details);
  const liste = useRef<HTMLDivElement>(null);
  const [hauteur, setHauteur] = useState<number | null>(null);
  const [sousLaBarre, setSousLaBarre] = useState<number | null>(null);
  // La liste ouverte ne dépasse jamais la hauteur visible (paysage, texte agrandi, liste longue) : elle s'arrête au-dessus
  // de la barre du bas quand celle-ci est affichée, et défile à l'intérieur. Au téléphone, elle se pose juste sous la
  // barre du haut (qui reste), par-dessus le bloc de l'école : le bloc défile avec la page et peut être haut.
  useLayoutEffect(() => {
    if (!m.ouvert) return;
    const mesurer = () => {
      const el = liste.current;
      if (!el) return;
      const vue = window.visualViewport?.height ?? innerHeight;
      const bas = document.querySelector<HTMLElement>('.ecole-bas');
      const barre =
        bas && getComputedStyle(bas).display !== 'none' ? bas.getBoundingClientRect().height : 0;
      const entete = cote
        ? null
        : (document.querySelector<HTMLElement>('.ecole-haut')?.getBoundingClientRect().bottom ??
            0) + 4;
      setSousLaBarre(entete);
      const haut = entete ?? el.getBoundingClientRect().top;
      setHauteur(Math.max(96, Math.floor(vue - haut - barre - 8)));
    };
    mesurer();
    addEventListener('resize', mesurer);
    window.visualViewport?.addEventListener('resize', mesurer);
    return () => {
      removeEventListener('resize', mesurer);
      window.visualViewport?.removeEventListener('resize', mesurer);
    };
  }, [m.ouvert, cote]);
  const detailCourant = groupes.find((g) => g.id === site?.etablissementId)?.detail ?? null;
  const corps = (
    <span className="flex min-w-0 flex-1 flex-col gap-0.5 leading-snug">
      <b className="text-[15px] [overflow-wrap:anywhere]">{site?.etablissement ?? 'Mon école'}</b>
      {site && (
        <span className="text-sm [overflow-wrap:anywhere]" data-site-ouvert>
          {detailCourant ? `${detailCourant} · ` : ''}
          {libelleSite(site)}
        </span>
      )}
      {cycles && (
        <span className="text-[13px] text-[var(--vert-pale)]" data-cycles-du-site>
          {cycles}
        </span>
      )}
    </span>
  );
  const boite =
    'flex w-full min-w-0 items-center gap-2 rounded-lg bg-primary/40 px-3 py-2.5 text-left text-creme';
  if (sites.length < 2)
    return (
      <div className={cn(boite, cote && 'mb-3')} data-ecole-ouverte>
        {corps}
      </div>
    );

  return (
    <div ref={racine} onBlur={m.focusSorti} className={cn('relative', cote && 'mb-3')}>
      <button
        ref={declencheur}
        type="button"
        data-ecole-ouverte
        aria-label={`Changer d’école ou de site, actuellement ${site?.etablissement ?? ''}${detailCourant ? ` (${detailCourant})` : ''}, ${libelleSite(site)}`}
        aria-expanded={m.ouvert}
        aria-controls={m.id}
        onClick={() => m.setOuvert(!m.ouvert)}
        className={cn(
          boite,
          'min-h-12 cursor-pointer border-0 font-sans outline-none focus-visible:ring-[3px] focus-visible:ring-[var(--focus-sur-marque)] [@media(hover:hover)]:hover:bg-primary/60',
        )}
      >
        {corps}
        {/* Planche `Cn-p2-accueil-tel` : le mot « Changer » se voit, le chevron seul ne suffisait pas (ticket 291). */}
        <span className="flex shrink-0 items-center gap-1 text-sm font-bold" aria-hidden="true">
          Changer
          <Icone nom="bas" style={{ width: 18, height: 18 }} />
        </span>
      </button>
      {m.ouvert && (
        <div
          ref={liste}
          id={m.id}
          role="group"
          aria-label="Mes écoles et sites"
          data-liste-ecoles
          style={{
            ...(hauteur ? { maxHeight: hauteur } : {}),
            ...(sousLaBarre !== null ? { top: sousLaBarre } : {}),
          }}
          className={cn(
            'z-30 flex max-h-[70dvh] flex-col overflow-y-auto rounded-xl border border-border bg-card text-foreground shadow-lg',
            // Ordinateur : sous le bloc de l'école, à sa largeur. Téléphone : sous la barre du haut, d'un bord à l'autre
            // moins la gouttière, jamais plus large que l'écran.
            cote
              ? 'absolute top-full right-0 left-0 mt-2'
              : 'fixed right-[max(0.75rem,env(safe-area-inset-right))] left-[max(0.75rem,env(safe-area-inset-left))] top-[64px]',
          )}
        >
          {groupes.map((g) => (
            <div
              key={g.id}
              role="group"
              aria-label={g.detail ? `${g.nom} (${g.detail})` : g.nom}
              className="flex flex-col"
            >
              <span className="flex flex-col border-b border-border bg-muted/50 px-4 py-2 text-xs font-bold tracking-[0.06em] text-muted-foreground uppercase [overflow-wrap:anywhere]">
                {g.nom}
                {g.detail && (
                  <small className="font-normal tracking-normal normal-case">{g.detail}</small>
                )}
              </span>
              {g.sites.map((s) => (
                <button
                  key={s.siteId}
                  type="button"
                  aria-current={s.siteId === site?.siteId ? 'true' : undefined}
                  className={cn(ligneMenu, s.siteId === site?.siteId && 'bg-muted')}
                  onClick={() => {
                    m.setOuvert(false);
                    // Un autre site remonte l'écran : le titre de la destination prend le focus (App). Le même : retour au bouton.
                    if (s.siteId !== site?.siteId) choisir(s.siteId);
                    else declencheur.current?.focus();
                  }}
                >
                  <span className="flex flex-1 flex-col">
                    <span>{libelleSite(s)}</span>
                    {saisies.has(s.siteId) && (
                      <small className="font-normal text-muted-foreground">
                        correction commencée
                      </small>
                    )}
                  </span>
                  {s.siteId === site?.siteId && (
                    <Icone nom="coche" style={{ width: 18, height: 18 }} aria-hidden />
                  )}
                </button>
              ))}
            </div>
          ))}
          <a
            href="#choisir"
            className={cn(ligneMenu, 'text-primary-strong')}
            onClick={(e) => {
              e.preventDefault();
              m.setOuvert(false);
              voirTout();
            }}
          >
            Toutes mes écoles et mes rôles
          </a>
        </div>
      )}
    </div>
  );
}

/** Le compte : en pied de volet (ordinateur) ou le rond en haut (téléphone) ; il ouvre Mon profil, Accès et options, Se déconnecter. */
function MenuCompte({
  compte,
  rubrique,
  aller,
  deconnecter,
  variante,
}: {
  compte: Utilisateur;
  rubrique: RubriqueEcole;
  aller: (r: RubriqueEcole) => void;
  deconnecter: () => void;
  variante: 'cote' | 'haut';
}) {
  const racine = useRef<HTMLDivElement>(null);
  const declencheur = useRef<HTMLButtonElement>(null);
  const m = useMenu(racine, declencheur);
  const cote = variante === 'cote';
  const email = compte.email ?? 'Compte connecté';
  const initiale = (compte.email ?? '?').charAt(0).toUpperCase();
  const rond = cn(
    'flex shrink-0 items-center justify-center rounded-full border-2 border-creme bg-jaune font-bold text-foreground',
    cote ? 'size-10' : 'size-11',
  );
  const lien = (r: 'profil' | 'acces', libelle: string, icone: NomIcone) => (
    <a
      href={`#${r}`}
      aria-current={rubrique === r ? 'page' : undefined}
      onClick={(e) => {
        e.preventDefault();
        m.setOuvert(false);
        aller(r);
      }}
      className={cn(ligneMenu, rubrique === r && 'bg-muted')}
    >
      <Icone nom={icone} style={{ width: 20, height: 20 }} aria-hidden />
      {libelle}
    </a>
  );
  return (
    <div ref={racine} onBlur={m.focusSorti} className="relative">
      <button
        ref={declencheur}
        type="button"
        aria-label={`Compte et accès, ${email}`}
        aria-expanded={m.ouvert}
        aria-controls={m.id}
        onClick={() => m.setOuvert(!m.ouvert)}
        className={cn(
          'cursor-pointer font-sans outline-none focus-visible:ring-[3px] focus-visible:ring-[var(--focus-sur-marque)]',
          cote
            ? 'flex min-h-14 w-full items-center gap-2.5 rounded-lg border-0 bg-transparent px-2 py-1.5 text-left text-creme [@media(hover:hover)]:hover:bg-primary/60'
            : cn(rond, 'p-0'),
        )}
      >
        {cote ? (
          <>
            <span className={rond} aria-hidden="true">
              {initiale}
            </span>
            <span className="flex min-w-0 flex-1 flex-col text-sm leading-tight">
              <b className="truncate" data-compte>
                {email}
              </b>
              <span className="text-[var(--vert-pale)]">Compte et accès</span>
            </span>
            <Icone nom="haut" style={{ width: 18, height: 18 }} className="shrink-0" aria-hidden />
          </>
        ) : (
          initiale
        )}
      </button>
      {m.ouvert && (
        <div
          id={m.id}
          className={cn(
            'absolute z-30 flex flex-col overflow-hidden rounded-xl border border-border bg-card text-foreground shadow-lg',
            cote ? 'right-0 bottom-full left-0 mb-2' : 'top-12 right-0 w-[min(84vw,320px)]',
          )}
        >
          {!cote && (
            <span className="flex flex-col gap-0.5 border-b border-border px-4 py-3">
              <b className="text-[17px]">Compte et accès</b>
              <span className="truncate text-sm text-muted-foreground" data-compte>
                {compte.email}
              </span>
            </span>
          )}
          {lien('profil', 'Mon profil', 'compte')}
          {lien('acces', 'Accès et options', 'cadenas')}
          <button type="button" onClick={deconnecter} className={cn(ligneMenu, 'text-destructive')}>
            <Icone nom="deconnexion" style={{ width: 20, height: 20 }} aria-hidden />
            Se déconnecter<span className="sr-only"> de Mon compte et de Mon école</span>
          </button>
        </div>
      )}
    </div>
  );
}

/** L'aide, discrète : Contact, dans un nouvel onglet (la session de Mon école ne vit que dans celui-ci). */
function LienAide({ aide, variante }: { aide: string; variante: 'cote' | 'haut' }) {
  return (
    <a
      href={aide}
      target="_blank"
      rel="noopener"
      data-aide-ecole
      className={cn(
        'flex min-h-11 shrink-0 items-center gap-2 rounded-lg font-sans text-sm font-bold text-creme no-underline outline-none focus-visible:ring-[3px] focus-visible:ring-[var(--focus-sur-marque)] [@media(hover:hover)]:hover:bg-primary/60',
        variante === 'cote' ? 'px-3' : 'px-2',
      )}
    >
      <Icone nom="aide" style={{ width: 20, height: 20 }} aria-hidden />
      {variante === 'cote' ? 'Aide et contact' : 'Aide'}
      <span className="sr-only"> : écrire à NTanova (nouvel onglet)</span>
    </a>
  );
}

export function CadreEcole({
  compte,
  site,
  sites,
  choisirSite,
  saisies,
  details,
  rubrique,
  aller,
  compteurSuivi,
  deconnecter,
  cycles = null,
  aide,
  children,
}: {
  compte: Utilisateur;
  site: SiteProposable | null;
  /** Les cycles du site ouvert, seulement s'ils décrivent ce site. */
  cycles?: string | null;
  /** Contact : l'aide discrète du cadre. */
  aide: string;
  /** Les écoles et sites ouverts à la personne : plusieurs, le bloc de l'école devient un sélecteur. */
  sites: readonly SiteProposable[];
  choisirSite: (id: string) => void;
  /** Les sites qui gardent une correction commencée : la liste le dit. */
  saisies: ReadonlySet<string>;
  /** Les mentions distinctives des écoles homonymes, communes à tout l'écran. */
  details?: Map<string, string | null> | undefined;
  rubrique: RubriqueEcole;
  aller: (r: RubriqueEcole) => void;
  /** Une question de NTanova attend l'école : une pastille sur « Suivi ». */
  compteurSuivi: number;
  deconnecter: () => void;
  children: ReactNode;
}) {
  const lienDestination = (d: Destination, variante: 'cote' | 'bas') => {
    const courant = rubrique === d.rubrique;
    const pastille =
      d.rubrique === 'suivi' && compteurSuivi > 0 ? (
        <span
          className={cn(
            'inline-flex min-w-6 items-center justify-center rounded-full bg-jaune px-1.5 text-xs leading-5 font-bold text-foreground',
            variante === 'bas' && 'absolute top-1 left-[calc(50%+4px)]',
          )}
        >
          {compteurSuivi}
          <span className="sr-only"> question de NTanova</span>
        </span>
      ) : null;
    return (
      <a
        key={d.rubrique}
        href={`#${d.rubrique}`}
        aria-current={courant ? 'page' : undefined}
        onClick={(e) => {
          e.preventDefault();
          aller(d.rubrique);
        }}
        className={
          variante === 'cote'
            ? cn(
                'flex min-h-11 items-center gap-2.5 rounded-lg px-3 text-[15px] font-bold text-creme no-underline outline-none focus-visible:ring-[3px] focus-visible:ring-[var(--focus-sur-marque)]',
                courant ? 'bg-primary' : '[@media(hover:hover)]:hover:bg-primary/60',
              )
            : cn(
                'relative flex min-h-16 flex-col items-center justify-center gap-0.5 pt-2 pb-2.5 text-xs font-bold no-underline outline-none focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:ring-inset',
                courant
                  ? 'text-primary-strong shadow-[inset_0_3px_0_var(--marque)]'
                  : 'text-muted-foreground',
              )
        }
      >
        <Icone nom={d.icone} style={{ width: 22, height: 22 }} aria-hidden />
        <span className={variante === 'cote' ? 'flex-1' : undefined}>{d.libelle}</span>
        {pastille}
      </a>
    );
  };

  return (
    // Au téléphone (< lg), la zone de défilement vit strictement entre la barre du haut et la barre du bas : aucun
    // bouton, case ou champ (focus clavier ou toucher) ne peut jamais se glisser derrière une barre fixe.
    <div className="flex h-dvh flex-col overflow-hidden bg-background font-sans text-foreground lg:grid lg:h-auto lg:min-h-dvh lg:grid-cols-[256px_minmax(0,1fr)] lg:overflow-visible">
      <aside className="ecole-cote sticky top-0 hidden h-dvh flex-col gap-1 overflow-y-auto bg-primary-strong px-3.5 pt-5 pb-4 text-creme lg:flex">
        <div className="mb-4 flex items-center gap-2.5 px-2">
          <a href="/" aria-label="NTanova, accueil du site" className="flex items-center">
            <Logo />
          </a>
          <span className="font-serif text-xl font-bold text-creme">Mon école</span>
        </div>
        <SelecteurEcole
          site={site}
          sites={sites}
          choisir={choisirSite}
          saisies={saisies}
          variante="cote"
          details={details}
          voirTout={() => aller('choisir')}
          cycles={cycles}
        />
        <nav aria-label="Mon école" className="flex flex-col gap-0.5">
          {lienDestination(ACCUEIL, 'cote')}
          {MODULES.map((mod) => (
            <div
              key={mod.id}
              role="group"
              aria-labelledby={`module-${mod.id}`}
              className="mt-4 flex flex-col gap-0.5"
            >
              <span
                id={`module-${mod.id}`}
                className="mb-1 px-3 text-xs font-bold tracking-[0.08em] text-[var(--vert-pale)] uppercase"
              >
                {mod.titre}
              </span>
              {mod.destinations.map((d) => lienDestination(d, 'cote'))}
            </div>
          ))}
        </nav>
        <div className="mt-auto flex flex-col gap-1">
          <LienAide aide={aide} variante="cote" />
          <MenuCompte
            compte={compte}
            rubrique={rubrique}
            aller={aller}
            deconnecter={deconnecter}
            variante="cote"
          />
        </div>
      </aside>

      <div className="flex min-h-0 min-w-0 flex-1 flex-col lg:min-h-dvh">
        <header className="ecole-haut z-30 flex min-h-[60px] shrink-0 items-center gap-3 bg-primary-strong pr-[max(1rem,env(safe-area-inset-right))] pl-[max(1rem,env(safe-area-inset-left))] text-creme lg:hidden">
          <a href="/" aria-label="NTanova, accueil du site" className="flex items-center">
            <Logo />
          </a>
          <span className="min-w-0 flex-1 truncate font-serif text-lg font-bold">Mon école</span>
          <LienAide aide={aide} variante="haut" />
          <MenuCompte
            compte={compte}
            rubrique={rubrique}
            aller={aller}
            deconnecter={deconnecter}
            variante="haut"
          />
        </header>
        <div className="ecole-defilement min-h-0 flex-1 overflow-y-auto overscroll-contain scroll-py-4 lg:overflow-visible">
          {/* L'école et le site, sous la barre : ils défilent avec la page, la barre reste. */}
          <div
            className="bg-primary-strong pr-[max(1rem,env(safe-area-inset-right))] pb-3 pl-[max(1rem,env(safe-area-inset-left))] lg:hidden"
            data-contexte-telephone
          >
            <SelecteurEcole
              site={site}
              sites={sites}
              choisir={choisirSite}
              saisies={saisies}
              variante="haut"
              details={details}
              voirTout={() => aller('choisir')}
              cycles={cycles}
            />
          </div>

          {/* « Ma page » et l'Accueil posent leurs blocs sur deux colonnes à l'ordinateur (planches `Cn-p2-editeur-ordi`, `Cn-p2-accueil-ordi`). */}
          <main
            className={cn(
              'ecole-contenu mx-auto flex w-full flex-col gap-4 px-4 pt-5 pb-10 lg:px-8 lg:pt-8 lg:pb-12 [&_p]:m-0',
              // Ticket 291 : l'Accueil utilise aussi la largeur de l'ordinateur ; les écrans de lecture suivie gardent leur colonne.
              rubrique === 'page' || rubrique === 'accueil'
                ? 'max-w-[44rem] lg:max-w-[64rem]'
                : 'max-w-[44rem]',
            )}
          >
            {children}
          </main>
        </div>

        <nav
          aria-label="Mon école"
          className="ecole-bas z-20 grid shrink-0 grid-cols-3 border-t border-border bg-card pb-[env(safe-area-inset-bottom)] lg:hidden"
        >
          {DESTINATIONS.map((d) => lienDestination(d, 'bas'))}
        </nav>
      </div>
    </div>
  );
}

/** Remonte l'écran de Mon école en haut (la fenêtre sur ordinateur, le conteneur de défilement au téléphone). */
export function remonterEcranEcole(): void {
  scrollTo({ top: 0 });
  document.querySelector<HTMLElement>('.ecole-defilement')?.scrollTo({ top: 0 });
}

/** Le titre d'une destination : il prend le focus quand on y arrive, pour le lecteur d'écran et le clavier. */
export function TitreDestination({
  titre,
  focus,
  precision,
  masqueAuTelephone = false,
  masque = false,
  children,
}: {
  titre: string;
  focus: boolean;
  /** Complète le titre pour le lecteur d'écran seulement (le site, que la ligne visible redit). */
  precision?: string;
  /** Au téléphone, le bandeau dit déjà l'école et le site : le titre n'y est plus que lu. */
  masqueAuTelephone?: boolean;
  /** Le titre n'est que lu, à toute largeur : l'écran porte son propre en-tête (« Ma page », reprise du 05/12). */
  masque?: boolean;
  children?: ReactNode;
}) {
  const h1 = useRef<HTMLHeadingElement>(null);
  // Le même composant sert d'une destination à l'autre : le titre suit, et le focus avec lui.
  useEffect(() => {
    if (focus) h1.current?.focus();
  }, [focus, titre]);
  return (
    <div className={cn('flex flex-col gap-1', masqueAuTelephone && 'max-lg:contents')}>
      <h1
        ref={h1}
        tabIndex={-1}
        className={cn(
          'm-0 font-serif text-[28px] leading-tight font-bold text-primary-strong outline-none lg:text-[32px]',
          masqueAuTelephone && 'max-lg:sr-only',
          masque && 'sr-only',
        )}
      >
        {titre}
        {precision && <span className="sr-only"> · {precision}</span>}
      </h1>
      {children}
    </div>
  );
}
