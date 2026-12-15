/**
 * La géographie publique : pays › département › ville › arrondissement › quartier, lue dans `geo_divisions`.
 *
 * Pointe-Noire est à la fois un département (niveau 1) et une ville (niveau 2), deux lignes de même
 * nom l'une sous l'autre : le département n'a pas de page (il se confond avec le pays, ticket 147), et le fil d'Ariane
 * ne répète pas le nom (« Congo › Pointe-Noire › Tié-Tié »). Tout ce fichier est pur : il ne connaît ni la base ni Astro.
 *
 * Les adresses publiques (ticket 147, décision du fondateur du 08/11/2026) n'ont ni le pays ni le département : une
 * ville et ce qu'elle contient (`/ecoles/pointe-noire/tie-tie/`), et chaque fiche par son nom et son identifiant
 * (`/ecoles/complexe-exemple-482913/`). Le découpage en départements change (15 depuis octobre 2024) : un lien partagé
 * ne doit pas en dépendre. Les adresses d'avant (`/ecoles/congo/…`) renvoient vers les nouvelles.
 */
import type { DivisionPublique, EcolePubliee } from './ports';

/** Les valeurs d'une liste, sans les répétitions qui se suivent (« pointe-noire, pointe-noire » → « pointe-noire »). */
export function sansRepetition<T>(valeurs: readonly T[]): T[] {
  return valeurs.filter((v, i) => i === 0 || v !== valeurs[i - 1]);
}

/**
 * Le chemin public d'une zone, de sa chaîne d'ancêtres (du pays à elle) : la ville et ce qu'elle contient, sans le pays
 * ni le département. Le pays et les départements n'ont pas de chemin : leur page est `/ecoles/`.
 */
export function cheminPublic(
  chaine: readonly Pick<DivisionPublique, 'niveau' | 'slug'>[],
): string[] {
  return sansRepetition(chaine.filter((d) => d.niveau >= 2).map((d) => d.slug));
}

/** Le chemin public d'une division, en remontant ses parents. */
export function cheminDeDivision(
  d: DivisionPublique,
  parId: ReadonlyMap<string, DivisionPublique>,
): string[] {
  const chaine: DivisionPublique[] = [];
  for (
    let x: DivisionPublique | undefined = d;
    x;
    x = x.parentId ? parId.get(x.parentId) : undefined
  )
    chaine.unshift(x);
  return cheminPublic(chaine);
}

/** L'adresse publique d'une zone, de son chemin public : `/ecoles/pointe-noire/tie-tie/` (le pays : `/ecoles/`). */
export function lienDivision(chemin: readonly string[]): string {
  return chemin.length === 0 ? '/ecoles/' : `/ecoles/${chemin.join('/')}/`;
}

/** L'adresse canonique de la fiche d'un campus : le nom d'abord, lisible sur WhatsApp, `/ecoles/complexe-exemple-482913/`. */
export function lienEcole(ecole: Pick<EcolePubliee, 'slug' | 'numero'>): string {
  return `/ecoles/${ecole.slug}-${ecole.numero}/`;
}

/** Le lien court d'une fiche, la seule forme courte : `/ecoles/482913/`. Il renvoie vers l'adresse canonique. */
export function lienCourt(ecole: Pick<EcolePubliee, 'numero'>): string {
  return `/ecoles/${ecole.numero}/`;
}

/** Ce que l'arbre demande d'une école : où elle est, et de quoi la ranger. Qui ne fait que compter se passe du nom. */
export type EcoleRangee = Pick<EcolePubliee, 'divisionId'> &
  Partial<Pick<EcolePubliee, 'nom' | 'etiquette'>>;

/** Une page de zone du site : une division (ou deux, quand la ville porte le nom de son département). */
export interface PageDivision<E extends EcoleRangee = EcolePubliee> {
  /** La division qui porte la page : la plus fine. */
  division: DivisionPublique;
  /** Les divisions confondues avec elle (le département de même nom), vides sinon. */
  fusionnees: DivisionPublique[];
  /** Les adresses du pays à cette zone, sans répétition : `['congo', 'pointe-noire', 'tie-tie']`. La clé de `parAdresse`. */
  adresse: string[];
  /** Le chemin public de sa page (ticket 147) : `['pointe-noire', 'tie-tie']` ; vide pour le pays. */
  chemin: string[];
  /** Le fil d'Ariane (noms), sans répétition. */
  noms: string[];
  parent: PageDivision<E> | null;
  enfants: PageDivision<E>[];
  /** Les campus publiés placés exactement dans cette zone. */
  ecoles: E[];
  /** Le relevé a commencé ici : la zone, ou une zone au-dessus d'elle, est ouverte aux relais. */
  releve: boolean;
}

/**
 * L'arbre des zones qui ont au moins un campus publié, dessus ou dessous, ou où le relevé est ouvert ; les autres n'ont
 * pas de page.
 */
export interface ArbrePublic<E extends EcoleRangee = EcolePubliee> {
  racines: PageDivision<E>[];
  /** La page d'une adresse (`congo/pointe-noire/tie-tie`). */
  parAdresse: ReadonlyMap<string, PageDivision<E>>;
  /** La page qui porte une division, par son identifiant (une division fusionnée renvoie à la page de la ville). */
  parId: ReadonlyMap<string, PageDivision<E>>;
  /** Toutes les pages, du pays au quartier, puis par ordre et par nom. */
  tous: PageDivision<E>[];
  /**
   * Publication ciblée seulement (`lieux-distincts.ts`, ticket 316) : les adresses d'avant (`PageDivision.adresse`) que deux lieux
   * demandent. Leurs pages se retrouvent dans `parAdresse` par leur `chemin`.
   */
  partagees?: ReadonlySet<string>;
}

/** Tous les campus qui sont dans cette zone, ou dessous. */
export function ecolesSous<E extends EcoleRangee>(page: PageDivision<E>): E[] {
  return [...page.ecoles, ...page.enfants.flatMap(ecolesSous)];
}

/**
 * Les lieux qui ont au moins une école publiée, eux ou dessous. Aucun lien public ne mène à un lieu sans fiche (fondateur,
 * 16/11/2026) : sa page existe, en `noindex` (08/11), mais rien ne la propose.
 */
export function lieuxAvecEcoles(pages: readonly PageDivision[]): PageDivision[] {
  return pages.filter((p) => ecolesSous(p).length > 0);
}

/** Dit si la page d'un lieu (`['pointe-noire', 'tie-tie']`) existe là où la fiche sera lue. */
export type LieuPresent = (chemin: readonly string[]) => boolean;

/**
 * Le fil d'Ariane d'une fiche : les lieux qui ont une page, du plus grand au plus fin. Avec `present` (publication ciblée,
 * ticket 316), seuls ceux dont la page est servie : une fiche recalculée ne mène jamais à un lieu que la dernière construction n'a
 * pas écrit (école rétablie ou déplacée depuis).
 */
export function arianeDeLaZone(
  zone: PageDivision,
  present?: LieuPresent,
): { nom: string; lien: string }[] {
  const ariane: { nom: string; lien: string }[] = [];
  for (let p: PageDivision | null = zone; p; p = p.parent)
    if (p.chemin.length > 0 && (!present || present(p.chemin)))
      ariane.unshift({ nom: p.division.nom, lien: lienDivision(p.chemin) });
  return ariane;
}

/**
 * Le lieu que « Écoles proches » propose de parcourir : celui de la zone, ou, si sa page n'est pas servie, le premier au-dessus
 * dont la page l'est ; `null` s'il n'y en a aucun (aucun lien plutôt qu'un lien mort).
 */
export function lieuAParcourir(zone: PageDivision, present?: LieuPresent): PageDivision | null {
  if (!present || zone.chemin.length === 0) return zone;
  for (let p: PageDivision | null = zone; p; p = p.parent)
    if (p.chemin.length > 0 && present(p.chemin)) return p;
  return null;
}

/** Le premier lieu au-dessus qui a une école publiée : le retour d'une page vide ne mène pas à une autre page vide. */
export function parentAvecEcoles(page: PageDivision): PageDivision | null {
  let p = page.parent;
  while (p && ecolesSous(p).length === 0) p = p.parent;
  return p;
}

const collateur = new Intl.Collator('fr', { sensitivity: 'base' });

/** L'ordre des écoles d'un lieu. */
export const parNom = (a: EcoleRangee, b: EcoleRangee): number =>
  collateur.compare(a.nom ?? '', b.nom ?? '') ||
  collateur.compare(a.etiquette ?? '', b.etiquette ?? '');

/**
 * Construit l'arbre. Une zone sans campus publié, ni elle ni dessous, n'a pas de page : la liste d'un pays
 * n'affiche pas quarante arrondissements vides. L'administration voit tout (voir `PortAdministration.divisions`).
 */
export function construireArbre<E extends EcoleRangee>(
  divisions: readonly DivisionPublique[],
  ecoles: readonly E[],
): ArbrePublic<E> {
  const parId = new Map(divisions.map((d) => [d.id, d]));
  const enfantsDe = new Map<string, DivisionPublique[]>();
  for (const d of divisions) {
    if (d.parentId) enfantsDe.set(d.parentId, [...(enfantsDe.get(d.parentId) ?? []), d]);
  }

  // Un département n'a pas de page (ticket 147, « aucun département ») : il se confond avec le pays, et ses villes, communes
  // et districts sont des lieux de premier rang. Le vrai découpage le demande : le département de Pointe-Noire contient la
  // ville et le district de Tchiamba-Nzassi, celui de Brazzaville la ville et l'Île Mbamou ; leurs pages voulaient la même
  // adresse que celle de la ville. Ailleurs, une zone qui n'a qu'une enfant du même nom confond leurs pages : la plus fine
  // la porte.
  const porteur = (d: DivisionPublique): DivisionPublique => {
    const haut = d.niveau === 1 && d.parentId ? parId.get(d.parentId) : undefined;
    if (haut) return porteur(haut);
    const enfants = enfantsDe.get(d.id) ?? [];
    const seule = enfants.length === 1 ? enfants[0] : undefined;
    return seule && seule.slug === d.slug ? porteur(seule) : d;
  };

  const pages = new Map<string, PageDivision<E>>();
  for (const d of divisions) {
    if (porteur(d).id !== d.id) continue;
    pages.set(d.id, {
      division: d,
      fusionnees: [],
      adresse: [],
      chemin: [],
      noms: [],
      parent: null,
      enfants: [],
      ecoles: [],
      releve: false,
    });
  }
  const pageDe = (d: DivisionPublique): PageDivision<E> | undefined => pages.get(porteur(d).id);

  for (const d of divisions) {
    const page = pageDe(d);
    if (page && page.division.id !== d.id) page.fusionnees.push(d);
  }
  const ancetres = (d: DivisionPublique): DivisionPublique[] => {
    const haut = d.parentId ? parId.get(d.parentId) : undefined;
    return [...(haut ? ancetres(haut) : []), d];
  };
  for (const page of pages.values()) {
    const chaine = ancetres(page.division);
    page.adresse = sansRepetition(chaine.map((x) => x.slug));
    page.chemin = cheminPublic(chaine);
    page.noms = sansRepetition(chaine.map((x) => x.nom));
    page.releve = chaine.some((x) => x.ouverte);
    // Le parent : la page du premier ancêtre qui n'est pas confondu avec celle-ci.
    const haut = chaine
      .slice(0, -1)
      .reverse()
      .find((x) => pageDe(x) !== page);
    const parent = haut ? pageDe(haut) : undefined;
    if (parent) {
      page.parent = parent;
      parent.enfants.push(page);
    }
  }
  for (const e of ecoles) {
    const d = parId.get(e.divisionId);
    const page = d ? pageDe(d) : undefined;
    page?.ecoles.push(e);
  }

  // Les zones sans campus publié, ni dessus ni dessous, sortent de l'arbre, sauf celles où le relevé a été ouvert et celles
  // qui ont leur propre état public (« relevé en cours », « déploiement programmé » : Brazzaville n'a pas encore d'école,
  // mais la carte la montre et son lien doit mener quelque part). Leur page dit l'état de la carte (`etat-zone.ts`).
  // Ouvrir un pays ne crée pas la page de chacune de ses villes : seule la zone réglée elle-même en a une.
  // Le département du même nom que la ville (Pointe-Noire, Brazzaville) n'a pas de page : son état compte pour la ville.
  const departementDuMemeNom = (p: PageDivision<E>): DivisionPublique | undefined => {
    const haut = p.division.parentId ? parId.get(p.division.parentId) : undefined;
    return haut?.niveau === 1 && haut.slug === p.division.slug ? haut : undefined;
  };
  const regleeIci = (d: DivisionPublique | undefined): boolean =>
    !!d && (d.ouverte || d.deploiement !== null);
  const ouverteDirectement = (p: PageDivision<E>): boolean =>
    regleeIci(p.division) ||
    regleeIci(departementDuMemeNom(p)) ||
    (p.division.niveau !== 0 && p.fusionnees.some(regleeIci));
  const aUnePage = (p: PageDivision<E>): boolean =>
    p.ecoles.length > 0 || ouverteDirectement(p) || p.enfants.some(aUnePage);
  for (const p of pages.values()) p.enfants = p.enfants.filter(aUnePage);
  const gardees = [...pages.values()].filter(aUnePage);
  const tri = (a: PageDivision<E>, b: PageDivision<E>) =>
    (a.division.ordinal ?? 999) - (b.division.ordinal ?? 999) ||
    collateur.compare(a.division.nom, b.division.nom);
  for (const p of gardees) {
    p.enfants.sort(tri);
    p.ecoles.sort(parNom);
  }
  gardees.sort((a, b) => a.division.niveau - b.division.niveau || tri(a, b));

  const parAdresse = new Map<string, PageDivision<E>>();
  for (const p of gardees) parAdresse.set(p.adresse.join('/'), p);
  const parIdPublic = new Map<string, PageDivision<E>>();
  for (const p of gardees) {
    parIdPublic.set(p.division.id, p);
    for (const f of p.fusionnees) parIdPublic.set(f.id, p);
  }
  return {
    racines: gardees.filter((p) => p.parent === null).sort(tri),
    parAdresse,
    parId: parIdPublic,
    tous: gardees,
  };
}

/** Le niveau d'un genre de division, tel que le dit la base (voir `geo_divisions_genre_du_niveau`). */
export const NOM_NIVEAU: Readonly<Record<number, string>> = {
  0: 'pays',
  1: 'département',
  2: 'ville',
  3: 'arrondissement',
  4: 'quartier',
};

/** « 3 écoles » / « 1 école » */
export function compterEcoles(n: number): string {
  return n === 1 ? '1 école' : `${n} écoles`;
}

/**
 * Le compteur d'une page de zone, dit comme celui de l'accueil : « 2 écoles, dont 2 vues sur place et 1 confirmée par la
 * direction ». Un nombre seul, sans « dont », quand rien n'est vu ni confirmé.
 */
export function phraseDeCompte(total: number, vues: number, confirmees: number): string {
  const morceaux = [
    vues > 0 ? `${vues} vue${vues > 1 ? 's' : ''} sur place` : null,
    confirmees > 0 ? `${confirmees} confirmée${confirmees > 1 ? 's' : ''} par la direction` : null,
  ].filter((x): x is string => x !== null);
  return morceaux.length > 0
    ? `${compterEcoles(total)}, dont ${morceaux.join(' et ')}`
    : compterEcoles(total);
}

/** Le nom d'une zone tel qu'on l'écrit dans une phrase : le pays s'appelle « Congo-Brazzaville », jamais « Congo » seul. */
export function nomAffiche(nom: string, niveau: number): string {
  return niveau === 0 ? 'Congo-Brazzaville' : nom;
}

/** « à Pointe-Noire », « à Ngoyo », « au Congo-Brazzaville » : la préposition d'une zone. */
export function lieuAvecPreposition(nom: string, niveau: number): string {
  return niveau === 0 ? `au ${nomAffiche(nom, niveau)}` : `à ${nom}`;
}

/**
 * « du Congo-Brazzaville », « de Pointe-Noire », « d’Owando » : le complément d'une zone, comme dans « Les écoles du
 * Congo-Brazzaville » (ticket 146 : le titre disait « Les écoles de Congo »).
 */
export function deLieu(nom: string, niveau: number): string {
  if (niveau === 0) return `du ${nomAffiche(nom, niveau)}`;
  return /^[aeiouyàâäéèêëîïôöûü]/i.test(nom) ? `d’${nom}` : `de ${nom}`;
}

/**
 * La ligne de lieu d'une fiche, du plus fin au plus large, sans le pays et sans jamais répéter un nom :
 * « [Quartier] · Tié-Tié · Pointe-Noire ». Le département et la ville de Pointe-Noire portent le même
 * nom ; le quartier noté par le relais peut être celui de l'arrondissement.
 */
export function ligneDeLieu(quartier: string | null, noms: readonly string[]): string {
  const morceaux = [quartier, ...noms.slice(1).reverse()].filter((x): x is string => !!x);
  return morceaux.filter((x, i) => morceaux.indexOf(x) === i).join(' · ');
}

/**
 * Le lieu d'une fiche écrit dans une phrase (« à Loandjili, Pointe-Noire »), pour la description et le message WhatsApp
 * « Confirmer cette fiche » : le même ordre que `ligneDeLieu` (du plus fin au plus large, sans le pays, jamais deux fois le
 * même nom), séparé par des virgules. Ces phrases disaient « à Congo, Pointe-Noire, Loandjili » : le fil d'Ariane tel quel.
 */
export function lieuEnPhrase(quartier: string | null, noms: readonly string[]): string {
  return ligneDeLieu(quartier, noms).split(' · ').join(', ');
}

/** Le fil d'Ariane d'une division, sans la répétition ville/département de même nom : « Congo › Pointe-Noire › Tié-Tié ». */
export function cheminLisible(
  id: string,
  divisions: readonly { id: string; parentId: string | null; nom: string }[],
): string {
  const parId = new Map(divisions.map((d) => [d.id, d]));
  const noms: string[] = [];
  for (let d = parId.get(id); d; d = d.parentId ? parId.get(d.parentId) : undefined) {
    if (noms[0] !== d.nom) noms.unshift(d.nom);
  }
  return noms.join(' › ');
}
