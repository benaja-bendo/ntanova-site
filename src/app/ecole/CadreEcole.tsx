/**
 * Le cadre de « Mon école » (lot E, 03/12) : un sas de travail pour l'école et le site choisis.
 * - Ordinateur (64 rem et plus) : un volet gauche vert, sur le principe de `admin/Cadre.tsx` : l'école et son site, puis
 *   Accueil · Ma page · Suivi ; « Compte et accès » en bas (Mon compte, Mes accès, Se déconnecter).
 * - Téléphone : une barre du haut (l'école, le site, le rond du compte qui ouvre « Compte et accès ») et une barre du bas
 *   Accueil · Ma page · Suivi, avec les mêmes mots, icônes et ordre. Le contenu garde sa dernière action au-dessus d'elle.
 * Les destinations vivent dans l'adresse (`#accueil`, `#page`, `#suivi`, `#acces`) : le retour du navigateur les suit.
 * Le rond porte l'initiale de l'adresse, comme l'administration : le nom affiché reste à « Mon compte » (proposition
 * « Mon profil », choix 2, recommandation par défaut).
 */
import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import type { Utilisateur } from '../../modele/ports';
import type { SiteProposable } from '../../modele/vitrine-ecole';
import { Icone } from '@/ui/icones/Icone';
import type { NomIcone } from '@/ui/icones/registre';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';
import type { RubriqueEcole } from './session-onglet';

export const DESTINATIONS: readonly {
  rubrique: Exclude<RubriqueEcole, 'acces'>;
  libelle: string;
  icone: NomIcone;
}[] = [
  { rubrique: 'accueil', libelle: 'Accueil', icone: 'maison' },
  { rubrique: 'page', libelle: 'Ma page', icone: 'fiche' },
  { rubrique: 'suivi', libelle: 'Suivi', icone: 'attente' },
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

/** Le site choisi, en mots : « Site Plateau », ou l'établissement entier. */
export const libelleSite = (s: SiteProposable | null) =>
  s ? (s.site ? `Site ${s.site}` : 'Tout l’établissement') : '';

export function CadreEcole({
  compte,
  site,
  rubrique,
  aller,
  compteurSuivi,
  deconnecter,
  children,
}: {
  compte: Utilisateur;
  site: SiteProposable | null;
  rubrique: RubriqueEcole;
  aller: (r: RubriqueEcole) => void;
  /** Une question de NTanova attend l'école : une pastille sur « Suivi ». */
  compteurSuivi: number;
  deconnecter: () => void;
  children: ReactNode;
}) {
  // Le menu du compte se rappelle sur quelle destination il a été ouvert : en changer le ferme (comme `admin/Cadre.tsx`).
  const [menuSur, setMenuSur] = useState<RubriqueEcole | null>(null);
  const menu = menuSur === rubrique;
  const setMenu = (o: boolean) => setMenuSur(o ? rubrique : null);
  const idMenu = useId();
  const boutonMenu = useRef<HTMLButtonElement>(null);
  const initiale = (compte.email ?? '?').charAt(0).toUpperCase();

  // Le menu du compte se ferme à Échap ; le focus revient au rond.
  useEffect(() => {
    if (!menu) return;
    const touche = (ev: KeyboardEvent) => {
      if (ev.key !== 'Escape') return;
      setMenuSur(null);
      boutonMenu.current?.focus();
    };
    addEventListener('keydown', touche);
    return () => removeEventListener('keydown', touche);
  }, [menu]);

  const lienDestination = (d: (typeof DESTINATIONS)[number], variante: 'cote' | 'bas') => {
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

  const lienCompte =
    'flex min-h-11 items-center gap-2.5 rounded-lg px-3 text-[15px] text-creme no-underline outline-none focus-visible:ring-[3px] focus-visible:ring-[var(--focus-sur-marque)] [@media(hover:hover)]:hover:bg-primary/60';

  return (
    <div className="min-h-dvh bg-background font-sans text-foreground lg:grid lg:grid-cols-[240px_minmax(0,1fr)]">
      <aside className="ecole-cote sticky top-0 hidden h-dvh flex-col gap-1 overflow-y-auto bg-primary-strong px-3.5 pt-5 pb-4 text-creme lg:flex">
        <a
          href="/"
          className="mb-4 flex items-center gap-2.5 px-2 font-serif text-xl font-bold text-creme no-underline"
        >
          <Logo />
          NTanova
        </a>
        {site && (
          <div
            className="mb-3 flex flex-col gap-0.5 rounded-lg bg-primary/40 px-3 py-2.5"
            data-ecole-ouverte
          >
            <span className="text-xs font-bold tracking-[0.08em] text-[var(--vert-pale)] uppercase">
              Mon école
            </span>
            <b className="text-[15px] leading-snug [overflow-wrap:anywhere]">
              {site.etablissement}
            </b>
            <span className="text-sm">{libelleSite(site)}</span>
          </div>
        )}
        <nav aria-label="Mon école" className="flex flex-col gap-0.5">
          {DESTINATIONS.map((d) => lienDestination(d, 'cote'))}
        </nav>
        <span className="mt-5 mb-1 px-3 text-xs font-bold tracking-[0.08em] text-[var(--vert-pale)] uppercase">
          Compte et accès
        </span>
        <nav aria-label="Compte et accès" className="flex flex-col gap-0.5">
          <a href="/mon-compte/" className={lienCompte}>
            <Icone nom="compte" style={{ width: 20, height: 20 }} aria-hidden />
            Mon compte
          </a>
          <a
            href="#acces"
            aria-current={rubrique === 'acces' ? 'page' : undefined}
            onClick={(e) => {
              e.preventDefault();
              aller('acces');
            }}
            className={cn(lienCompte, rubrique === 'acces' && 'bg-primary font-bold')}
          >
            <Icone nom="cadenas" style={{ width: 20, height: 20 }} aria-hidden />
            Mes accès
          </a>
        </nav>
        <div className="mt-auto flex items-center gap-2.5 border-t border-creme/20 px-2 pt-3.5">
          <span
            className="flex size-10 shrink-0 items-center justify-center rounded-full border-2 border-creme bg-jaune font-bold text-foreground"
            aria-hidden="true"
          >
            {initiale}
          </span>
          <span className="flex min-w-0 flex-col text-sm">
            <b className="truncate" data-compte>
              {compte.email ?? 'Compte connecté'}
            </b>
            <button
              type="button"
              onClick={deconnecter}
              className="min-h-11 cursor-pointer self-start border-0 bg-transparent p-0 text-left font-sans text-sm text-creme underline underline-offset-2"
            >
              Se déconnecter<span className="sr-only"> de Mon compte et de Mon école</span>
            </button>
          </span>
        </div>
      </aside>

      <div className="flex min-h-dvh min-w-0 flex-col">
        <header className="ecole-haut sticky top-0 z-20 flex min-h-[60px] items-center gap-3 bg-primary-strong px-4 text-creme lg:hidden">
          <a href="/" aria-label="NTanova, accueil du site" className="flex items-center">
            <Logo />
          </a>
          <span className="flex min-w-0 flex-1 flex-col leading-tight" data-ecole-ouverte>
            <b className="truncate text-[15px]">{site?.etablissement ?? 'Mon école'}</b>
            {site && <span className="truncate text-[13px]">{libelleSite(site)}</span>}
          </span>
          <div className="relative">
            <button
              ref={boutonMenu}
              type="button"
              aria-label="Compte et accès"
              aria-expanded={menu}
              aria-controls={idMenu}
              onClick={() => setMenu(!menu)}
              className="flex size-11 cursor-pointer items-center justify-center rounded-full border-2 border-creme bg-jaune font-sans font-bold text-foreground outline-none focus-visible:ring-[3px] focus-visible:ring-[var(--focus-sur-marque)]"
            >
              {initiale}
            </button>
            {menu && (
              <div
                id={idMenu}
                className="absolute top-12 right-0 z-30 flex w-[min(84vw,320px)] flex-col overflow-hidden rounded-xl border border-border bg-card text-foreground shadow-lg"
              >
                <span className="flex flex-col gap-0.5 border-b border-border px-4 py-3">
                  <b className="text-[17px]">Compte et accès</b>
                  <span className="truncate text-sm text-muted-foreground" data-compte>
                    {compte.email}
                  </span>
                </span>
                <a
                  href="/mon-compte/"
                  className="flex min-h-12 items-center gap-3 border-b border-border px-4 text-[17px] font-bold text-foreground no-underline"
                >
                  <Icone nom="compte" style={{ width: 20, height: 20 }} aria-hidden />
                  Mon compte
                </a>
                <button
                  type="button"
                  onClick={() => aller('acces')}
                  className="flex min-h-12 w-full cursor-pointer items-center gap-3 border-0 border-b border-border bg-transparent px-4 text-left font-sans text-[17px] font-bold text-foreground"
                >
                  <Icone nom="cadenas" style={{ width: 20, height: 20 }} aria-hidden />
                  Mes accès
                </button>
                <button
                  type="button"
                  onClick={deconnecter}
                  className="flex min-h-12 w-full cursor-pointer items-center gap-3 border-0 bg-transparent px-4 text-left font-sans text-[17px] font-bold text-destructive"
                >
                  <Icone nom="deconnexion" style={{ width: 20, height: 20 }} aria-hidden />
                  Se déconnecter
                </button>
              </div>
            )}
          </div>
        </header>

        <main className="ecole-contenu mx-auto flex w-full max-w-[44rem] flex-1 flex-col gap-4 px-4 pt-5 pb-28 lg:px-8 lg:pt-8 lg:pb-12 [&_p]:m-0">
          {children}
        </main>

        <nav
          aria-label="Mon école"
          className="ecole-bas fixed inset-x-0 bottom-0 z-20 grid grid-cols-3 border-t border-border bg-card pb-[env(safe-area-inset-bottom)] lg:hidden"
        >
          {DESTINATIONS.map((d) => lienDestination(d, 'bas'))}
        </nav>
      </div>
    </div>
  );
}

/** Le titre d'une destination : il prend le focus quand on y arrive, pour le lecteur d'écran et le clavier. */
export function TitreDestination({
  titre,
  focus,
  precision,
  masqueAuTelephone = false,
  children,
}: {
  titre: string;
  focus: boolean;
  /** Complète le titre pour le lecteur d'écran seulement (le site, que la ligne visible redit). */
  precision?: string;
  /** Au téléphone, le bandeau dit déjà l'école et le site : le titre n'y est plus que lu. */
  masqueAuTelephone?: boolean;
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
        )}
      >
        {titre}
        {precision && <span className="sr-only"> · {precision}</span>}
      </h1>
      {children}
    </div>
  );
}

/** Le choix du site, visible dès que la personne en gère plusieurs. */
export function ChoixSite({
  sites,
  siteId,
  choisir,
  saisies,
}: {
  sites: readonly SiteProposable[];
  siteId: string | null;
  choisir: (id: string) => void;
  /** Les sites qui gardent une correction commencée : ils le disent dans la liste. */
  saisies: ReadonlySet<string>;
}) {
  const id = useId();
  if (sites.length < 2) return null;
  return (
    <div className="flex flex-col gap-1">
      <label htmlFor={id} className="text-sm font-bold">
        Site affiché
      </label>
      <select
        id={id}
        className={cn(v2.champ, 'lg:max-w-sm')}
        value={siteId ?? ''}
        onChange={(ev) => ev.target.value && choisir(ev.target.value)}
      >
        {sites.map((s) => (
          <option key={s.siteId} value={s.siteId}>
            {s.site ?? s.etablissement}
            {saisies.has(s.siteId) ? ' (correction commencée)' : ''}
          </option>
        ))}
      </select>
    </div>
  );
}
