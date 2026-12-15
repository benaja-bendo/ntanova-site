/**
 * Toutes les adresses sous `/ecoles/` (ticket 147) : les lieux, les fiches, leurs photos et les renvois. Une seule règle : la
 * construction en fait ses pages (`pages/ecoles/[...chemin].astro`), la publication ciblée y cherche, à la visite, ce qu'est une
 * adresse sans numéro (`publication/lieu.ts`, ticket 316). Pur.
 */
import { lienCarteDuLieu } from './carte/navigation';
import {
  cheminDeDivision,
  ecolesSous,
  lienDivision,
  lienEcole,
  sansRepetition,
} from './geo-divisions';
import type { ArbrePublic, PageDivision } from './geo-divisions';
import type {
  AncienneAdresse,
  DivisionPublique,
  EcolePubliee,
  Redirection,
  ResolutionAdresse,
} from './ports';
import { VIGNETTES_SUR_LA_FICHE } from './vitrine';

export type Cas =
  | { genre: 'zone'; cle: string }
  | { genre: 'ecole'; cle: string }
  | { genre: 'photos'; cle: string }
  // `ecole` : le lien court d'une école (D1, 01/12) ; il montre l'aperçu de la page où il mène.
  | { genre: 'renvoi'; vers: string; ecole?: string };

/** Le relevé n'avait commencé que là : seuls ces arrondissements ont eu une adresse sans leur ville. */
export const PREMIERS_ARRONDISSEMENTS = ['tie-tie', 'ngoyo'];

/** Un chemin sans numéro susceptible d'être une ancienne adresse géographique d'école (ticket 316). */
export function estPrefixeAncienneAdresse(chemin: string): boolean {
  return /^(?:congo\/.+|tie-tie|ngoyo)\/[a-z0-9-]+$/.test(chemin);
}

export function adressesDesEcoles({
  arbre,
  ecoles,
  redirections,
  anciennesAdresses,
  resolutions,
}: {
  arbre: ArbrePublic;
  ecoles: readonly EcolePubliee[];
  redirections: readonly Redirection[];
  anciennesAdresses: readonly AncienneAdresse[];
  resolutions?: readonly ResolutionAdresse[];
}): Map<string, Cas> {
  const chemins = new Map<string, Cas>();
  // Une vraie page n'a qu'une adresse, et deux pages ne la partagent jamais : la construction s'arrête plutôt que d'en
  // cacher une (deux villes de même nom dans deux départements, par exemple).
  const poserPage = (chemin: string, cas: Cas) => {
    const deja = chemins.get(chemin);
    if (deja)
      throw new Error(`Deux pages pour /ecoles/${chemin}/ : ${JSON.stringify([deja, cas])}`);
    chemins.set(chemin, cas);
  };
  // Un renvoi ne remplace jamais une vraie page, ni un renvoi déjà posé.
  const poser = (chemin: string, cas: Cas) => {
    if (chemin !== '' && !chemins.has(chemin)) chemins.set(chemin, cas);
  };
  const sousEcoles = (lien: string) => lien.replace(/^\/ecoles\//, '').replace(/\/$/, '');

  // Les pages (ticket 147) : les lieux sans le pays ni le département, les fiches par leur nom et leur identifiant.
  const partagee = (p: PageDivision) => arbre.partagees?.has(p.adresse.join('/')) ?? false;
  for (const p of arbre.tous) {
    if (p.chemin.length > 0)
      poserPage(p.chemin.join('/'), {
        genre: 'zone',
        cle: (partagee(p) ? p.chemin : p.adresse).join('/'),
      });
  }
  for (const e of ecoles) poserPage(sousEcoles(lienEcole(e)), { genre: 'ecole', cle: e.id });
  // v2 (13/11) : toutes les photos d'une école, quand la fiche n'en montre qu'une partie (« Voir les N »).
  for (const e of ecoles)
    if ((e.medias?.galerie.length ?? 0) > VIGNETTES_SUR_LA_FICHE)
      poserPage(`${sousEcoles(lienEcole(e))}/photos`, { genre: 'photos', cle: e.id });

  // Les renvois, chacun en un seul saut vers l'adresse d'aujourd'hui.
  const parNumero = new Map(ecoles.map((e) => [e.numero, e]));
  // Une seule étape de fusion, jamais une chaîne. La destination doit être publiée.
  const fusions = new Map(redirections.map((r) => [r.de.numero, r.versNumero]));
  const destination = (numero: string) =>
    parNumero.get(numero) ?? parNumero.get(fusions.get(numero) ?? '');
  // Le lien court, celui du QR imprimé et du message du kit : un aperçu de lien (WhatsApp) ne suit pas le renvoi, il
  // montre donc lui-même l'aperçu de la page.
  const lienCourt = (numero: string): Cas | null => {
    const e = parNumero.get(numero);
    return e ? { genre: 'renvoi', vers: lienEcole(e), ecole: e.id } : null;
  };
  // Résolution SQL fournie (`public_campus_address_resolutions`, ticket 316 V2) : seule une cible unique et actuellement
  // publiée dans cet instantané est posée ; deux cibles différentes pour un même chemin s'annulent mutuellement.
  const resolues =
    resolutions !== undefined
      ? (() => {
          const carte = new Map<string, EcolePubliee | null>();
          for (const r of resolutions) {
            const e = parNumero.get(r.versNumero) ?? null;
            if (!e) {
              carte.set(r.chemin, null);
              continue;
            }
            const deja = carte.get(r.chemin);
            if (deja === undefined) carte.set(r.chemin, e);
            else if (deja !== e) carte.set(r.chemin, null);
          }
          return carte;
        })()
      : null;
  const adresses = resolues
    ? null
    : titulairesSansNumero({ ecoles, redirections, anciennesAdresses });
  const poserAncienne = (forme: string) => {
    if (chemins.has(forme)) return;
    if (resolues) {
      const e = resolues.get(forme);
      if (e) poser(forme, { genre: 'renvoi', vers: lienEcole(e) });
      return;
    }
    const numeros = adresses!.get(forme);
    if (!numeros?.length) return;
    const e = destination(String(numeros[0]));
    if (e && numeros.every((n) => destination(String(n)) === e))
      poser(forme, { genre: 'renvoi', vers: lienEcole(e) });
  };
  for (const e of ecoles) {
    poser(e.numero, lienCourt(e.numero)!);
    // Le nom actuel sous sa forme longue passe avant un ancien lien de lieu.
    poserAncienne([...e.adresse, e.slug].join('/'));
  }
  // Les lieux d'avant : `/ecoles/congo/pointe-noire/tie-tie/` ; le pays (`/ecoles/congo/`) mène à la liste, comme une adresse que
  // deux lieux demandent (publication ciblée).
  for (const p of arbre.tous)
    poser(p.adresse.join('/'), {
      genre: 'renvoi',
      vers: lienDivision(partagee(p) ? [] : p.chemin),
    });
  for (const r of redirections) {
    const court = lienCourt(r.versNumero);
    if (court) poser(r.de.numero, court);
  }
  if (!resolues) {
    for (const a of [...anciennesAdresses, ...redirections.map((r) => r.de)]) {
      const e = destination(a.numero);
      if (e) poser(`${a.slug}-${a.numero}`, { genre: 'renvoi', vers: lienEcole(e) });
    }
  }
  // Les adresses d'avant les villes (`/ecoles/tie-tie/…`) : le relevé n'avait commencé qu'à Tié-Tié et à Ngoyo.
  for (const arrondissement of PREMIERS_ARRONDISSEMENTS) {
    const page = arbre.parAdresse.get(`congo/pointe-noire/${arrondissement}`);
    if (!page) continue;
    poser(arrondissement, { genre: 'renvoi', vers: lienDivision(page.chemin) });
    // Son ancien plan dessiné mène à la carte du site, cadrée sur lui (ticket 146) ; les « coins » de ce plan renvoient
    // ici par `public/_redirects`.
    poser(`${arrondissement}/carte`, {
      genre: 'renvoi',
      vers: lienCarteDuLieu({
        contour: page.division.contour,
        position: page.division.position,
        ecoles: ecolesSous(page),
      }),
    });
  }
  for (const forme of (resolues ?? adresses!).keys()) poserAncienne(forme);
  return chemins;
}

/**
 * Les écritures sans numéro qu'une adresse d'école (son lieu sans répétition, son nom) a pu recevoir à la construction : celle
 * d'avant le 08/11 et, sous les premiers arrondissements, celle sans la ville. Sans `/ecoles/` ni barre finale.
 */
export function formesSansNumero(adresse: readonly string[], slug: string): string[] {
  const arrondissement = PREMIERS_ARRONDISSEMENTS.find(
    (a) => adresse.slice(0, 3).join('/') === `congo/pointe-noire/${a}`,
  );
  return [[...adresse, slug].join('/'), ...(arrondissement ? [`${arrondissement}/${slug}`] : [])];
}

/** Une adresse de l'école, en ce moment : publiée sous ce nom, ou l'ayant porté (`adresse` : son lieu, sans répétition). */
export interface AdresseRevendiquee {
  numero: number;
  slug: string;
  adresse: readonly string[];
}

/**
 * Les écoles qui revendiquent chaque écriture sans numéro d'une adresse d'école à la construction (ticket 316), chacune par son
 * propre numéro : celles qui portent ce nom, celles qui l'ont porté, et le doublon fusionné qui l'a porté (jamais l'école gardée à
 * sa place). La base ne suffit pas à la visite : une école retirée depuis n'y a plus de nom d'avant, et l'adresse qu'elle
 * disputait passerait à l'autre.
 */
export function titulairesSansNumero({
  ecoles,
  redirections,
  anciennesAdresses,
}: {
  ecoles: readonly { adresse: readonly string[]; slug: string; numero: string }[];
  redirections: readonly Redirection[];
  anciennesAdresses: readonly AncienneAdresse[];
}): Map<string, number[]> {
  const titulaires = new Map<string, Set<number>>();
  const noter = (adresse: readonly string[], slug: string, numero: string) => {
    for (const forme of formesSansNumero(adresse, slug))
      titulaires.set(forme, (titulaires.get(forme) ?? new Set<number>()).add(Number(numero)));
  };
  for (const e of ecoles) noter(e.adresse, e.slug, e.numero);
  for (const a of anciennesAdresses) noter(a.chemin, a.slug, a.numero);
  for (const r of redirections) noter(r.de.chemin, r.de.slug, r.de.numero);
  return new Map([...titulaires].map(([forme, n]) => [forme, [...n].sort((a, b) => a - b)]));
}

/**
 * Où mène une adresse sans numéro (ticket 316), d'après les écoles qui la revendiquaient à la construction (`titulaires`) :
 * chacune doit mener en ce moment à la même école publiée (elle-même, ou l'école gardée d'une fusion directe que la base
 * confirme), et aucune autre école ne doit la revendiquer aujourd'hui, sous son nom, un nom d'avant ou celui d'un doublon fusionné
 * en elle. Sinon nulle part : une adresse disputée à la construction le reste jusqu'à la suivante, même si l'autre école
 * disparaît ; une fusion absente, en chaîne ou vers deux écoles ne mène à rien ; jamais une autre école sur un nom seul.
 */
export function ecoleDeLAncienneAdresse(o: {
  chemin: string;
  titulaires: readonly number[];
  publiees: readonly AdresseRevendiquee[];
  anciennes: readonly AdresseRevendiquee[];
  fusions: readonly (AdresseRevendiquee & { vers: number; versSlug: string })[];
}): { numero: number; slug: string } | null {
  const versOu = (n: number) => {
    const elle = o.publiees.find((e) => e.numero === n);
    if (elle) return { numero: elle.numero, slug: elle.slug };
    const siennes = o.fusions.filter((f) => f.numero === n);
    const [f] = siennes;
    return f && siennes.every((x) => x.vers === f.vers)
      ? { numero: f.vers, slug: f.versSlug }
      : null;
  };
  const cibles = o.titulaires.map(versOu);
  const [cible] = cibles;
  if (!cible || cibles.some((c) => c?.numero !== cible.numero)) return null;
  const designe = (a: AdresseRevendiquee) => formesSansNumero(a.adresse, a.slug).includes(o.chemin);
  const qui = [
    ...o.publiees.filter(designe).map((e) => e.numero),
    ...o.anciennes.filter(designe).map((a) => a.numero),
    ...o.fusions.filter(designe).map((f) => f.vers),
  ];
  return qui.every((n) => n === cible.numero) ? cible : null;
}

/**
 * Cette adresse est-elle celle d'une division, d'aujourd'hui ou d'avant, qu'elle ait ou non une page en ce moment ? Les divisions
 * suffisent à le dire : le reste n'a pas à lire les écoles.
 */
export function designeUnLieu(chemin: string, divisions: readonly DivisionPublique[]): boolean {
  const parId = new Map(divisions.map((d) => [d.id, d]));
  return (
    PREMIERS_ARRONDISSEMENTS.some((a) => chemin === a || chemin === `${a}/carte`) ||
    divisions.some(
      (d) =>
        chemin === cheminDeDivision(d, parId).join('/') ||
        chemin === sansRepetition(d.adresse).join('/'),
    )
  );
}
