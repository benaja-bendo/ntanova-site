// Lot 3b (ticket 316) : dans la publication ciblée, l'accueil, « Toutes les villes », la page « Les écoles », les lieux, la recherche,
// les points et les compteurs de la carte, le plan du site et `llms.txt` disent ce que la base publie au moment de la visite, jamais
// ce qu'elle publiait à la construction. Le Worker et ses vraies lectures, sur des vues publiques et un serveur de fichiers en mémoire. L'attendu vient toujours
// d'une construction propre de l'état courant, par le catalogue entier. Écoles et zones fictives.
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { APIContext } from 'astro';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { creerCatalogue } from '../../src/infra/supabase/catalogue';
import { versionDeLigne, versionPhotoDeLigne } from '../../src/infra/supabase/versions-images';
import { MENTION_ODBL, type FeatureZone } from '../../src/modele/carte/donnees';
import {
  niveauxDeLAccueil,
  profilsDeLAccueil,
  villesDeLAccueil,
  type EcoleOrientee,
} from '../../src/modele/accueil';
import { carteDeLAccueil, type EcoleSituee } from '../../src/modele/carte-accueil';
import { avecContoursConstruits, donneesDeLaCarte } from '../../src/modele/carte/instantane';
import { adressesDesEcoles } from '../../src/modele/adresses-ecoles';
import { boiteDes } from '../../src/modele/carte/cadrage';
import { lienCarteDuLieu } from '../../src/modele/carte/navigation';
import {
  construireArbre,
  ecolesSous,
  lienDivision,
  lieuxAvecEcoles,
  parentAvecEcoles,
  lienEcole,
  type ArbrePublic,
} from '../../src/modele/geo-divisions';
import { isolerLesLieuxAmbigus, lieuIsole } from '../../src/modele/lieux-distincts';
import { ligneDeEcole } from '../../src/modele/ligne-ecole';
import { lignesDeRecherche } from '../../src/modele/recherche';
import type { DivisionPublique, DomainePublic, EcolePubliee } from '../../src/modele/ports';
import { demandeDe } from '../../src/modele/publication';
import { rattacheALEtablissement, rattacheAuSite } from '../../src/modele/rattachement-images';
import { pageDesVilles } from '../../src/modele/villes';
import { lireLAccueil, lireLesVilles } from '../../src/publication/compteurs';
import type { EnvPublication } from '../../src/publication/environnement';
import { empreinteDeSource, type SourceImage } from '../../src/modele/image-servie';
import { sansImagesAbsentes, sourcesVerifieesParLot } from '../../src/publication/images';
import type { ImageConstruite } from '../../src/publication/manifeste';
import { lireFicheCiblee, lireVoisinesAuRetour } from '../../src/infra/supabase/fiche-ciblee';
import { lireLeLieu, type Lieu } from '../../src/publication/lieu';
import { lireLaListe } from '../../src/publication/liste';
import { GET as llmsConstruit } from '../../src/pages/llms.txt';
import { GET as planConstruit } from '../../src/pages/sitemap.xml';
import worker from '../../src/publication/worker';

const BASE = { url: 'http://127.0.0.1:56421', cle: 'cle-essai' };
vi.mock('../../src/infra/index', () => ({
  obtenirLecturesDeFiche: () => import('../../src/infra/supabase/fiche-ciblee'),
  /** Le site que lisent les pages d'une construction de la publication ciblée. */
  obtenirSite: async () => {
    const catalogue = creerCatalogue(BASE.url, BASE.cle);
    const [divisions, ecoles] = await Promise.all([catalogue.divisions(), catalogue.ecoles()]);
    return { arbre: isolerLesLieuxAmbigus(construireArbre(divisions, ecoles), divisions), ecoles };
  },
}));
const formulaires = vi.hoisted(() => ({ ouverts: false }));
vi.mock('../../src/ui/formulaires/ouverture', () => ({
  get formulairesOuverts() {
    return formulaires.ouverts;
  },
}));
/** Ce dont la page « Les écoles » se fait ; son rendu par Astro se prouve dans `tests/constructions/ecoles-a-la-visite.test.ts`. */
const matiereDeLaListe = (site: {
  divisions: DivisionPublique[];
  ecoles: EcolePubliee[];
  domaines: DomainePublic[];
  arbre: ArbrePublic;
}) =>
  JSON.stringify({
    recherche: lignesDeRecherche(site.ecoles, site.divisions),
    villes: villesDeLAccueil(site.arbre),
    cadre: donneesDeLaCarte(site).cadre,
    domaines: site.domaines,
  });
/** De même, l'accueil et « Toutes les villes ». */
const matiereDeLAccueil = (site: {
  arbre: ArbrePublic<EcoleSituee>;
  ecoles: readonly EcoleOrientee[];
}) =>
  JSON.stringify({
    total: site.ecoles.length,
    villes: villesDeLAccueil(site.arbre),
    niveaux: niveauxDeLAccueil(site.ecoles),
    profils: profilsDeLAccueil(site.ecoles),
    carte: carteDeLAccueil(site.arbre),
  });
const matiereDesVilles = (site: {
  arbre: ArbrePublic<EcoleSituee>;
  divisions: DivisionPublique[];
}) =>
  JSON.stringify({
    ...pageDesVilles(site.arbre, site.divisions),
    carte: carteDeLAccueil(site.arbre),
  });
/** De même, la page d'un lieu ou le renvoi d'un ancien lien. */
const matiereDuLieu = (lieu: Lieu) => {
  if ('vers' in lieu) return JSON.stringify(lieu);
  const { division, chemin, noms, ecoles, enfants } = lieu.page;
  const sous = ecolesSous(lieu.page);
  const parent = parentAvecEcoles(lieu.page);
  return JSON.stringify({
    ...{ chemin, noms, nom: division.nom, ordinal: division.ordinal, compte: sous.length },
    ecoles: ecoles.map((e) => ligneDeEcole(e)),
    enfants: lieuxAvecEcoles(enfants).map((p) => [lienDivision(p.chemin), ecolesSous(p).length]),
    retour: parent && lienDivision(parent.chemin),
    carte: lienCarteDuLieu({
      contour: division.contour,
      position: division.position,
      ecoles: sous,
    }),
  });
};
vi.mock('../../src/publication/rendu', () => ({
  rendreLieu: async (_: unknown, __: unknown, chemin: string) => {
    const lieu = await lireLeLieu(BASE, chemin);
    return lieu && matiereDuLieu(lieu);
  },
  base: () => BASE,
  rendreListe: async () => matiereDeLaListe(await lireLaListe(BASE)),
  rendrePage: async (_: unknown, __: unknown, page: string) =>
    page === 'accueil'
      ? matiereDeLAccueil(await lireLAccueil(BASE))
      : matiereDesVilles(await lireLesVilles(BASE)),
}));
vi.mock('../../src/publication/registre', () => ({ RegistrePublication: class {} }));
vi.mock('../../src/publication/manifeste', () => ({
  CHEMIN_MANIFESTE: '/_publication.json',
  brancher: () => {},
  lireManifeste: async () => ({
    entetes: {},
    fichiers: FICHIERS,
    images: imagesManifeste,
    pages: {},
    construitLe: '',
    ...lieuxConstruits,
  }),
  lireZonesConstruites: async () =>
    (JSON.parse(disque[ZONES]!) as { features: FeatureZone[] }).features,
}));

const RECHERCHE = '/recherche.json';
const POINTS = '/carte/ecoles.geojson';
const ZONES = '/carte/zones.geojson';
const VUES = [RECHERCHE, POINTS, ZONES];
const LISTE = '/ecoles/';
const PLAN = '/sitemap.xml';
const LLMS = '/llms.txt';
/** Les deux fichiers qui énumèrent les lieux et les fiches : du texte, aux adresses de `ntanova.com`. */
const INDEX = [PLAN, LLMS];
const ACCUEIL = '/';
const VILLES = '/villes/';
const COMPTEURS = [ACCUEIL, VILLES];
const SURFACES = [...VUES, LISTE, ...INDEX, ...COMPTEURS];

const uuid = (n: number) => `20000000-0000-4000-8000-${String(n).padStart(12, '0')}`;
const CARRE = [
  [
    [
      [11.8, -4.8],
      [11.9, -4.8],
      [11.9, -4.7],
      [11.8, -4.7],
      [11.8, -4.8],
    ],
  ],
];
const zone = (id: string, parent: string | null, level: number, name: string, o: object = {}) => ({
  id,
  parent_id: parent,
  level,
  kind: ['country', 'department', 'city', 'arrondissement'][level],
  name,
  slug: name.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replaceAll(' ', '-'),
  ordinal: null,
  aliases: [] as string[],
  verified_on: null,
  open_for_fieldwork: true,
  public_status: null as string | null,
  position: null as object | null,
  boundary: null as object | null,
  ...o,
});
const ecole = (n: number, numero: number, nom: string, division: string, o: object = {}) => ({
  id: uuid(n),
  institution_id: uuid(1000 + n),
  institution_name: nom,
  institution_acronym: null as string | null,
  label: null as string | null,
  kind: 'privee',
  slug: `ecole-${n}`,
  public_number: numero,
  division_id: division,
  neighbourhood: 'Quartier exemple',
  landmark: 'Repère exemple',
  public_phone: null,
  public_phone_agreed_on: null,
  latitude: -4.79 as number | null,
  longitude: 11.87 as number | null,
  verification_state: 'relevee',
  verified_on: null as string | null,
  curriculum_note: null,
  surveyed_at: '2026-11-02T08:00:00+00:00' as string | null,
  located_at: null,
  updated_at: '2026-11-02T10:00:00+00:00',
  origin: 'field',
  school_declared_on: null,
  facts: [],
  statement_revision: null,
  contact_revision: null,
  contact_deadlines: [],
  publiee: true,
  ...o,
});
const image = (n: number, kind: string, o: object) => ({
  id: uuid(n),
  campus_id: null as string | null,
  institution_id: null as string | null,
  kind,
  subject: 'batiment',
  caption: null,
  sort_order: 0,
  taken_at: null,
  storage_path: `ecoles/prive/${uuid(n)}.webp`,
  thumb_path: null as string | null,
  ...o,
});

/** Les images écrites par la dernière construction : toutes celles de la base de départ, sauf `fichiersAbsents`. */
let fichiersAbsents = new Set<string>([uuid(34)]);
const FICHIERS = { has: (f: string) => ![...fichiersAbsents].some((motif) => f.includes(motif)) };
let imagesManifeste: Record<string, ImageConstruite> | undefined;

async function snapshotImages(): Promise<Record<string, ImageConstruite>> {
  const sorties: Record<string, ImageConstruite> = {};
  for (const p of b.enseignes) {
    if (!FICHIERS.has(`/photos/${p.id}.webp`)) continue;
    const ec = b.ecoles.find((e) => e.id === p.campus_id);
    if (!ec) continue;
    const attendu = rattacheAuSite(p.campus_id);
    const version = await versionPhotoDeLigne(p, attendu);
    if (version) {
      sorties[`photos/${p.id}`] = {
        numeros: [ec.public_number],
        attendu,
        version,
      };
    }
  }
  for (const m of b.images) {
    if (!FICHIERS.has(`/medias/${m.id}-`)) continue;
    const attendu = m.campus_id
      ? rattacheAuSite(m.campus_id)
      : m.institution_id
        ? rattacheALEtablissement(m.institution_id)
        : null;
    if (!attendu) continue;
    const numeros = b.ecoles
      .filter((e) => (m.campus_id ? e.id === m.campus_id : e.institution_id === m.institution_id))
      .map((e) => e.public_number);
    const version = await versionDeLigne(m, attendu);
    if (version) {
      sorties[`medias/${m.id}`] = {
        numeros,
        attendu,
        version,
      };
    }
  }
  return sorties;
}

const A = 482913;
const T = 564971;
const N = 731590;
/** La base du moment. A, à Tié-Tié, a tout ce qu'une vue peut montrer ; T est le témoin, à Moungali ; N n'est pas publiée. */
const baseNeuve = () => ({
  coupee: null as string | null,
  /** Joué après chaque page lue, avant que le Worker la reçoive : un changement entre deux pages. */
  entrePages: null as ((vue: string, debut: number) => void) | null,
  lectures: [] as string[],
  demandes: [] as string[],
  zones: [
    zone('cg', null, 0, 'Congo'),
    zone('pn', 'cg', 1, 'Pointe-Noire'),
    zone('pnv', 'pn', 2, 'Pointe-Noire', {
      position: { type: 'Point', coordinates: [11.85, -4.79] },
    }),
    zone('tt', 'pnv', 3, 'Tié-Tié', {
      aliases: ['Tietie'],
      public_status: 'actif',
      boundary: { type: 'MultiPolygon', coordinates: CARRE },
    }),
    zone('ng', 'pnv', 3, 'Ngoyo', {
      public_status: 'actif',
      boundary: { type: 'MultiPolygon', coordinates: CARRE },
    }),
    zone('bz', 'cg', 1, 'Brazzaville'),
    zone('bzv', 'bz', 2, 'Brazzaville', {
      position: { type: 'Point', coordinates: [15.26, -4.26] },
      public_status: 'programme',
    }),
    zone('mo', 'bzv', 3, 'Moungali'),
  ],
  ecoles: [
    ecole(1, A, 'École A', 'tt', {
      verification_state: 'verifiee',
      verified_on: '2026-11-20',
      institution_acronym: 'EA',
    }),
    ecole(2, T, 'Le Témoin', 'mo', { latitude: -4.256, longitude: 15.264 }),
    ecole(3, N, 'École Neuve', 'tt', { publiee: false }),
  ],
  domaines: [{ id: uuid(80), slug: 'sciences', name: 'Sciences', sort_order: 1 }],
  cycles: [
    { campus_id: uuid(1), cycle: 'primaire' },
    { campus_id: uuid(1), cycle: 'lycee' },
    { campus_id: uuid(2), cycle: 'college' },
    { campus_id: uuid(3), cycle: 'maternelle' },
  ],
  formations: [
    {
      campus_id: uuid(1),
      cycle: 'lycee',
      title: 'Série C',
      domain_slug: 'sciences',
      domain_name: 'Sciences',
      bac_track: 'c',
      diploma: 'bac',
      rhythms: ['jour'],
      program_id: uuid(60),
    },
  ],
  frais: [
    {
      id: uuid(70),
      campus_id: uuid(1),
      cycle: 'primaire',
      program_id: null,
      period: 'mois',
      minimum: 15000,
      maximum: null,
      confirmed_on: '2026-11-20',
      created_at: '2026-11-20T08:00:00Z',
    },
  ],
  /** Les adresses d'avant que la base sait résoudre (`public_campus_address_resolutions`). */
  resolutions: [] as {
    kind: string;
    lookup_slug: string;
    address_path: string;
    target_number: number;
    target_slug: string;
  }[],
  enseignes: [
    { id: uuid(41), campus_id: uuid(1), taken_at: null, storage_path: `releves/${uuid(41)}.webp` },
    { id: uuid(42), campus_id: uuid(2), taken_at: null, storage_path: `releves/${uuid(42)}.webp` },
  ],
  images: [
    image(31, 'logo', { institution_id: uuid(1001) }),
    image(32, 'cover', { campus_id: uuid(1) }),
    image(33, 'gallery', { campus_id: uuid(1) }),
  ],
});
let b: ReturnType<typeof baseNeuve>;
const campus = (numero: number) => b.ecoles.find((e) => e.public_number === numero)!;

/** Les vues publiques, déduites de la base du moment ; une colonne demandée et inconnue est une erreur, comme PostgREST. */
function vue(nom: string): Record<string, unknown>[] {
  const publiee = (id: unknown) => b.ecoles.some((e) => e.id === id && e.publiee);
  const deLEcole = <L extends { campus_id: string | null }>(lignes: L[]) =>
    lignes.filter((l) => publiee(l.campus_id));
  const parents = (id: string | null): (typeof b.zones)[number][] => {
    const z = b.zones.find((x) => x.id === id);
    return z ? [...parents(z.parent_id), z] : [];
  };
  if (nom === 'geo_divisions') return b.zones;
  if (nom === 'education_domains') return b.domaines;
  if (nom === 'public_campuses')
    return b.ecoles
      .filter((e) => e.publiee)
      .map((e) => ({
        ...e,
        division_slugs: parents(e.division_id).map((z) => z.slug),
        division_names: parents(e.division_id).map((z) => z.name),
      }));
  if (nom === 'public_campus_address_resolutions')
    return b.resolutions.filter((r) =>
      b.ecoles.some((e) => e.public_number === r.target_number && e.publiee),
    );
  if (nom === 'public_campus_cycles') return deLEcole(b.cycles);
  if (nom === 'public_campus_programs') return deLEcole(b.formations);
  if (nom === 'campus_fees') return deLEcole(b.frais);
  if (nom === 'public_campus_photos') return deLEcole(b.enseignes);
  if (nom === 'public_campus_media')
    return b.images.filter((m) =>
      m.campus_id
        ? publiee(m.campus_id)
        : b.ecoles.some((e) => e.publiee && e.institution_id === m.institution_id),
    );
  return [];
}
const postgrest = async (adresse: string | URL | Request, init?: RequestInit) => {
  const u = new URL(String(adresse));
  const nom = u.pathname.split('/').at(-1)!;
  b.lectures.push(nom);
  b.demandes.push(u.href);
  expect(init?.method ?? 'GET').toBe('GET');
  const colonnes = u.searchParams.get('select') ?? '*';
  if (b.coupee === '*' || b.coupee === nom || colonnes.includes(`${b.coupee}(`))
    return new Response('{}', { status: 503 });
  let lignes = vue(nom);
  for (const [champ, valeur] of u.searchParams)
    if (valeur.startsWith('in.('))
      lignes = lignes.filter((l) => valeur.slice(4, -1).split(',').includes(String(l[champ])));
    else if (/^n?eq\./.test(valeur))
      lignes = lignes.filter(
        (l) => (String(l[champ]) === valeur.replace(/^n?eq\./, '')) === valeur.startsWith('eq.'),
      );
  const cles = u.searchParams.get('order')?.split(',') ?? [];
  const rang = (x: unknown, y: unknown) => (x === y ? 0 : (x as string) < (y as string) ? -1 : 1);
  lignes = [...lignes].sort((x, y) => cles.reduce((r, c) => r || rang(x[c], y[c]), 0));
  // `vue(colonne)` : les lignes d'une vue liée pour cette école, filtrées par `vue.colonne=ov.{…}`.
  const demandees = colonnes.split(',').map((c) => {
    const [, liee, colonne] = /^(\w+)\((\w+)\)$/.exec(c) ?? [];
    if (!liee || !colonne) return (l: Record<string, unknown>) => [c, l[c]];
    const parmi = /^ov\.\{(.*)\}$/.exec(u.searchParams.get(`${liee}.${colonne}`) ?? '')?.[1];
    const siennes = vue(liee).filter(
      (x) => !parmi || parmi.split(',').some((v) => (x[colonne] as string[]).includes(v)),
    );
    return (l: Record<string, unknown>) => [
      liee,
      siennes.filter((x) => x.campus_id === l.id).map((x) => ({ [colonne]: x[colonne] })),
    ];
  });
  if (colonnes !== '*') lignes = lignes.map((l) => Object.fromEntries(demandees.map((d) => d(l))));
  return Response.json(lignes);
};
/** La même, une page à la fois, comme l'API. */
const parPages = async (adresse: string | URL | Request, init?: RequestInit) => {
  const r = await postgrest(adresse, init);
  if (!r.ok) return r;
  const u = new URL(String(adresse));
  const debut = Number(u.searchParams.get('offset') ?? 0);
  const fin = debut + Number(u.searchParams.get('limit') ?? 1000);
  const page = Response.json(((await r.json()) as unknown[]).slice(debut, fin));
  b.entrePages?.(u.pathname.split('/').at(-1)!, debut);
  return page;
};

/** Ce qu'écrirait une construction propre faite maintenant ; sans preuve de lot, les vues omettent les références d'images invérifiables (V2). */
async function construire(o: { avecImages?: boolean } = {}): Promise<Record<string, string>> {
  const catalogue = creerCatalogue(BASE.url, BASE.cle);
  const [divisions, ecolesBrutes, domaines] = await Promise.all([
    catalogue.divisions(),
    catalogue.ecoles(),
    catalogue.domaines(),
  ]);
  const ecoles = o.avecImages
    ? ecolesBrutes
    : ecolesBrutes.map((e) => ({
        ...e,
        photo: null,
        ...(e.medias ? { medias: { logo: null, couverture: null, galerie: [] } } : {}),
      }));
  const carte = donneesDeLaCarte({ divisions, ecoles });
  const demande = { site: new URL('https://ntanova.com') } as APIContext;
  const index = {
    [PLAN]: await (await planConstruit(demande)).text(),
    [LLMS]: await (await llmsConstruit(demande)).text(),
  };
  b.lectures.length = 0;
  const arbre = isolerLesLieuxAmbigus(construireArbre(divisions, ecoles), divisions);
  return {
    ...index,
    [ACCUEIL]: matiereDeLAccueil({ arbre, ecoles }),
    [VILLES]: matiereDesVilles({ arbre, divisions }),
    [RECHERCHE]: JSON.stringify(lignesDeRecherche(ecoles, divisions)),
    [POINTS]: JSON.stringify(carte.ecoles),
    [ZONES]: JSON.stringify({ ...carte.zones, ...MENTION_ODBL }),
    [LISTE]: matiereDeLaListe({ divisions, ecoles, domaines, arbre }),
  };
}

/** De même, les adresses sans numéro : les lieux et leurs anciens liens d'un côté, celles d'avant des écoles de l'autre. */
async function construireLesLieux() {
  const catalogue = creerCatalogue(BASE.url, BASE.cle);
  const [divisions, ecoles] = await Promise.all([catalogue.divisions(), catalogue.ecoles()]);
  const arbre = isolerLesLieuxAmbigus(construireArbre(divisions, ecoles), divisions);
  const fiches = new Set(ecoles.map(lienEcole));
  const pages: Record<string, string> = {};
  const desEcoles: Record<string, string> = {};
  const adresses = adressesDesEcoles({ arbre, ecoles, redirections: [], anciennesAdresses: [] });
  for (const [chemin, cas] of adresses) {
    if (cas.genre === 'zone')
      pages[chemin] = matiereDuLieu({ page: arbre.parAdresse.get(cas.cle)! });
    else if (cas.genre === 'renvoi' && !/^(?:[a-z0-9-]+-)?\d{6}$/.test(chemin))
      (fiches.has(cas.vers) ? desEcoles : pages)[chemin] = matiereDuLieu({ vers: cas.vers });
  }
  b.lectures.length = 0;
  const etendues = Object.fromEntries(
    divisions.flatMap((d) => (d.contour ? [[d.id, boiteDes(d.contour.flat(2))!]] : [])),
  );
  return {
    adresses,
    pages,
    desEcoles,
    manifeste: { lieux: new Set(Object.keys(pages)), etendues },
  };
}

let lieuxConstruits: Partial<Awaited<ReturnType<typeof construireLesLieux>>['manifeste']> & {
  anciennes?: Record<string, number[]>;
};
let disque: Record<string, string>;
const type = (chemin: string) =>
  chemin.startsWith(LISTE) || COMPTEURS.includes(chemin)
    ? 'text/html; charset=utf-8'
    : ({
        [RECHERCHE]: 'application/json',
        [PLAN]: 'application/xml; charset=utf-8',
        [LLMS]: 'text/plain; charset=utf-8',
      }[chemin] ?? 'application/geo+json');
const env = (droits: string, perimetre = 'tout') =>
  ({
    PUBLICATION_DROITS: droits,
    PUBLICATION_PERIMETRE: perimetre,
    REGISTRE: {
      idFromName: () => 1,
      get: () => ({ fetch: async () => Response.json({ decision: 'construite', montre: [] }) }),
    },
    ASSETS: {
      fetch: async (entree: string | Request) => {
        const q = typeof entree === 'string' ? new Request(entree) : entree;
        const chemin = new URL(q.url).pathname;
        const corps = disque[chemin];
        if (corps === undefined) return new Response('Page introuvable', { status: 404 });
        const headers = {
          'Content-Type': type(chemin),
          'Cache-Control': 'public, max-age=0, must-revalidate',
          ETag: '"fichier"',
          'X-Content-Type-Options': 'nosniff',
          ...(chemin.startsWith('/carte/') ? { 'Permissions-Policy': 'geolocation=(self)' } : {}),
        };
        if (q.headers.get('If-None-Match') === '"fichier"')
          return new Response(null, { status: 304, headers });
        return new Response(q.method === 'HEAD' ? null : corps, { headers });
      },
    },
  }) as unknown as EnvPublication;
const demander = (chemin: string, init?: RequestInit, droits = 'base') =>
  worker.fetch(new Request(`https://ntanova.com${chemin}`, init), env(droits), {
    waitUntil: () => {},
  });
const conditionnel = (etag: string, method = 'GET') => ({
  method,
  headers: { 'If-None-Match': etag },
});

/** Chaque surface dit exactement, octet pour octet, ce que dirait une construction propre de cet instant. */
async function aJour(surfaces = SURFACES) {
  const attendu = await construire();
  for (const v of surfaces) {
    const r = await demander(v);
    expect(r.status, v).toBe(200);
    expect(await r.text(), v).toBe(attendu[v]);
    expect((await demander(v, conditionnel('"fichier"'))).status, `${v}, ETag du fichier`).toBe(
      200,
    );
  }
  return attendu;
}
/** Refus neutre sous toutes les formes : ni ancien contenu, ni 304, ni renvoi, ni cache. */
async function refuse(chemin: string, anciens: string[] = []) {
  for (const init of [
    {},
    { method: 'HEAD' },
    { headers: { Range: 'bytes=0-20' } },
    ...['"fichier"', ...anciens].flatMap((e) => [conditionnel(e), conditionnel(e, 'HEAD')]),
  ])
    for (const adresse of [chemin, `${chemin}?v=2`]) {
      const r = await demander(adresse, init);
      const nom = `${JSON.stringify(init)} ${adresse}`;
      expect(r.status, nom).toBe(503);
      expect(r.headers.get('Cache-Control'), nom).toBe('no-store');
      for (const entete of ['ETag', 'Location', 'Content-Range'])
        expect(r.headers.get(entete), nom).toBeNull();
      expect(await r.text(), nom).not.toMatch(/482913|564971|École A|Témoin|Tié-Tié/);
    }
}

beforeEach(async () => {
  b = baseNeuve();
  fichiersAbsents = new Set([uuid(34)]);
  vi.stubGlobal('fetch', parPages);
  formulaires.ouverts = false;
  imagesManifeste = await snapshotImages();
  disque = await construire();
  lieuxConstruits = {};
});
afterEach(() => vi.unstubAllGlobals());

it('au retour, classe les proches depuis la page recalculée, même de l’autre côté du rayon', async () => {
  Object.assign(campus(N), { publiee: true, latitude: -4.75 });
  b.cycles.push({ campus_id: uuid(3), cycle: 'primaire' });
  const voisines = (sans: number[]) =>
    lireVoisinesAuRetour(BASE, A, new Set([N, T]), new Set(sans));
  expect(await voisines([])).toEqual([N]);
  // Trois écoles au-delà de 5 km de A mais toutes plus proches de N.
  for (const i of [4, 5, 6]) {
    b.ecoles.push(ecole(i, 300000 + i, 'Autre ' + i, 'tt', { latitude: -4.74 + i / 1000 }));
    b.cycles.push({ campus_id: uuid(i), cycle: 'primaire' });
  }
  expect(await voisines([])).toEqual([]);
  expect(await voisines([300004])).toEqual([N]);
  expect(await voisines([300004, N])).toEqual([]);
});

describe('lot 3b (ticket 316) : la recherche et la carte à la visite', () => {
  it('sans changement : les octets et les en-têtes du fichier construit, HEAD, 304, partie et paramètres', async () => {
    expect(disque[RECHERCHE]).toContain(`-${A}/`);
    for (const v of SURFACES) {
      const r = await demander(v);
      expect(r.status, v).toBe(200);
      expect(await r.text(), v).toBe(disque[v]);
      expect(r.headers.get('Content-Type'), v).toBe(type(v));
      expect(r.headers.get('Cache-Control'), v).toBe('public, max-age=0, must-revalidate');
      expect(r.headers.get('X-Content-Type-Options'), v).toBe('nosniff');
      expect(r.headers.get('Permissions-Policy'), v).toBe(
        v.startsWith('/carte/') ? 'geolocation=(self)' : null,
      );
      const etag = r.headers.get('ETag')!;
      const tete = await demander(v, { method: 'HEAD' });
      expect([tete.status, tete.headers.get('ETag'), await tete.text()]).toEqual([200, etag, '']);
      // Cloudflare affaiblit l'ETag d'une réponse compressée ; un navigateur peut en envoyer plusieurs.
      for (const e of [etag, `W/${etag}`, `"autre", W/${etag}`]) {
        const c = await demander(v, conditionnel(e));
        expect([c.status, await c.text()], e).toEqual([304, '']);
      }
      expect(await (await demander(`${v}?v=2`)).text(), v).toBe(disque[v]);
      const partie = await demander(v, { headers: { Range: 'bytes=0-9' } });
      expect([partie.status, await partie.text()]).toEqual([200, disque[v]]);
    }
  });

  it('école retirée : plus une ligne, un point, une image ni un compteur dès la visite suivante ; le témoin reste', async () => {
    const etags = new Map<string, string>();
    for (const v of SURFACES) etags.set(v, (await demander(v)).headers.get('ETag')!);
    campus(A).publiee = false;
    const attendu = await aJour();
    for (const v of SURFACES) {
      expect(attendu[v], v).not.toBe(disque[v]);
      for (const ancien of ['"fichier"', etags.get(v)!]) {
        expect((await demander(v, conditionnel(ancien))).status, v).toBe(200);
        expect((await demander(v, conditionnel(ancien, 'HEAD'))).status, v).toBe(200);
      }
    }
    for (const v of [RECHERCHE, POINTS, LISTE, ...INDEX]) {
      const corps = await (await demander(v)).text();
      expect(corps).not.toMatch(new RegExp([A, 'École A', ...[31, 32, 41].map(uuid)].join('|')));
      expect(corps).toContain(`-${T}/`);
    }
    const { features } = (await (await demander(ZONES)).json()) as {
      features: { properties: { slug: string; ecoles: number; confirmees: number } }[];
    };
    const compteur = (slug: string) =>
      features.filter((f) => f.properties.slug === slug).map((f) => f.properties.ecoles);
    // La zone vidée reste dessinée, à zéro.
    expect(compteur('tie-tie')).toEqual([0]);
    expect(compteur('pointe-noire')).toEqual([0]);
    expect(compteur('brazzaville')).toEqual([1]);
  });

  it('ajout, renommage, déplacement, position, cycle, formation, frais et zone : chaque vue suit', async () => {
    const changements: [string, () => void, string[]?][] = [
      ['ajout', () => void (campus(N).publiee = true)],
      ['renommage', () => Object.assign(campus(A), { institution_name: 'École Z', slug: 'z' })],
      ['autre zone', () => void (campus(A).division_id = 'ng')],
      ['position retirée', () => Object.assign(campus(N), { latitude: null, longitude: null })],
      ['passage effacé', () => void (campus(T).surveyed_at = null)],
      ['cycle', () => void b.cycles.splice(0, 1)],
      ['formation', () => void (b.formations.length = 0)],
      ['frais', () => void (b.frais[0]!.minimum = 9000)],
      ['autre écriture de zone', () => void (b.zones[4]!.aliases = ['Ngoio'])],
      ['zone sortie de la carte', () => void (b.zones[3]!.public_status = null)],
      // Un contour ne change que par une migration : la liste garde l'étendue construite jusqu'à la construction qui la suit.
      ['contour', () => void (b.zones[4]!.boundary = null), VUES],
    ];
    let avant = JSON.stringify(disque);
    for (const [nom, changer, surfaces] of changements) {
      changer();
      const apres = JSON.stringify(await aJour(surfaces));
      // Chaque changement se voit dans une construction propre : sinon ce cas ne prouverait rien.
      expect(apres, nom).not.toBe(avant);
      avant = apres;
    }
  });

  it('image retirée seule, sans que l’école change : sa référence part, l’école reste', async () => {
    const maj = campus(A).updated_at;
    b.enseignes.splice(0, 1);
    await aJour();
    expect(await (await demander(POINTS)).text()).not.toContain(uuid(41));
    b.images.splice(0, 2);
    await aJour();
    for (const v of [RECHERCHE, LISTE]) {
      const corps = await (await demander(v)).text();
      expect(corps).not.toMatch(new RegExp([31, 32, 41].map(uuid).join('|')));
      expect(corps).toContain(`-${A}/`);
    }
    expect(campus(A).updated_at).toBe(maj);
  });

  it('retrait, rétablissement et nouveau nom rapprochés : chaque visite voit son état, l’ETag d’origine revient avec lui', async () => {
    const etag = (await demander(RECHERCHE)).headers.get('ETag')!;
    campus(A).publiee = false;
    await aJour();
    campus(A).publiee = true;
    await aJour();
    expect((await demander(RECHERCHE, conditionnel(etag))).status).toBe(304);
    campus(A).institution_name = 'École B';
    await aJour();
    expect((await demander(RECHERCHE, conditionnel(etag))).status).toBe(200);
  });

  it('une visite ne partage jamais la lecture d’une visite plus ancienne', async () => {
    let liberer!: () => void;
    const barriere = new Promise<void>((r) => (liberer = r));
    let retenue = true;
    vi.stubGlobal('fetch', async (a: string, i?: RequestInit) => {
      const r = await parPages(a, i);
      if (retenue) await barriere;
      return r;
    });
    const ancienne = demander(RECHERCHE);
    await vi.waitFor(() => expect(b.lectures.length).toBeGreaterThan(0));
    retenue = false;
    campus(A).publiee = false;
    const neuve = demander(RECHERCHE);
    expect(await (await neuve).text()).not.toContain(String(A));
    liberer();
    await ancienne;
  });

  it('base en panne, entière ou sur une seule lecture : 503 neutre ; puis retour', async () => {
    const etags: Record<string, string> = {};
    for (const v of SURFACES) etags[v] = (await demander(v)).headers.get('ETag')!;
    const lues: Record<string, string[]> = {};
    for (const v of SURFACES) {
      b.lectures.length = 0;
      await demander(v);
      lues[v] = [...b.lectures];
      for (const coupee of ['*', ...lues[v]!]) {
        b.coupee = coupee;
        await refuse(v, [etags[v]!]);
        b.coupee = null;
      }
      expect((await demander(v)).status, v).toBe(200);
    }
    // Le coût d'une visite, en lectures : seulement ce que la vue montre.
    expect(SURFACES.map((v) => lues[v]!.length)).toEqual([7, 4, 2, 8, 2, 2, 2, 2]);
  });

  it('retour à une ancienne construction, contrôle actif : rien d’elle ne ressort', async () => {
    const ancienne = disque;
    campus(A).publiee = false;
    disque = await construire();
    await aJour();
    disque = ancienne;
    await aJour();
  });

  it('réglage `registre` : le registre ne sait rien d’un ajout ni d’une image, la base reste lue', async () => {
    campus(A).publiee = false;
    const attendu = await construire();
    for (const v of [RECHERCHE, LISTE, ...INDEX, ...COMPTEURS])
      expect(await (await demander(v, {}, 'registre')).text()).toBe(attendu[v]);
    b.coupee = '*';
    for (const v of [RECHERCHE, LISTE, ...INDEX, ...COMPTEURS])
      expect((await demander(v, {}, 'registre')).status).toBe(503);
  });

  it('la liste en panne parle d’elle et redemande la même adresse ; un domaine renommé y paraît', async () => {
    b.domaines[0]!.name = 'Sciences exactes';
    expect(await (await demander(LISTE)).text()).toContain('Sciences exactes');
    b.coupee = 'education_domains';
    const r = await demander(`${LISTE}?ou=Brazzaville`);
    const corps = await r.text();
    expect([r.status, r.headers.get('Retry-After')]).toEqual([503, '30']);
    expect(corps).toContain('<h1>Liste momentanément indisponible</h1>');
    expect(corps).toContain('<a href="">Réessayer</a>');
    expect(corps).not.toContain('Brazzaville');
    b.coupee = 'geo_divisions';
    for (const v of INDEX) expect(await (await demander(v)).text(), v).toBe(corps);
  });

  it('une couverture posée depuis la construction n’a pas de fichier : aucune vue ne l’annonce et l’enseigne n’est pas empruntée', async () => {
    const ligne = async () =>
      ((await (await demander(RECHERCHE)).json()) as { i: string; vc?: string }[]).find(
        (l) => l.i === uuid(2),
      )!;
    // Sans preuve de lot au contrat SQL/stockage, les références invérifiables sont omises dès le départ.
    expect((await ligne()).vc).toBeUndefined();
    b.images.push(image(34, 'cover', { campus_id: uuid(2) }));
    for (const v of [LISTE, RECHERCHE]) {
      const corps = await (await demander(v)).text();
      expect(corps, v).toContain(`-${T}/`);
      expect(corps, v).not.toContain(uuid(34));
      expect(corps, v).not.toContain(uuid(42));
    }
    expect((await ligne()).vc).toBeUndefined();
    b.images.pop();
    b.enseignes.splice(1, 1);
    expect((await ligne()).vc).toBeUndefined();
  });

  it('médias remplacés sous le même identifiant (A3), enseigne absente sur la carte (A4), rattachement, variante partielle et manifeste sans images', async () => {
    const etagsAvant = new Map<string, string>();
    for (const v of [LISTE, RECHERCHE, POINTS])
      etagsAvant.set(v, (await demander(v)).headers.get('ETag')!);

    // Sans preuve de lot, les vues n'émettent déjà aucune référence vers 31, 32, 41 ou 42 ; le corps reste identique (304 légitime) et sans aucun lien 503.
    b.images.find((m) => m.id === uuid(32))!.storage_path = 'ecoles/prive/couv-v2.webp';
    b.images.find((m) => m.id === uuid(31))!.storage_path = 'ecoles/prive/logo-v2.webp';
    for (const v of [LISTE, RECHERCHE]) {
      const r = await demander(v);
      expect(r.status, v).toBe(200);
      const corps = await r.text();
      expect(corps, v).not.toContain(uuid(32));
      expect(corps, v).not.toContain(uuid(31));
      expect(corps, v).not.toContain(uuid(41));
      expect(corps, v).not.toContain(uuid(42));
      expect((await demander(v, conditionnel(etagsAvant.get(v)!))).status, v).toBe(304);
    }

    // A3 sur l'enseigne du témoin (42) remplacée sous le même identifiant -> absente de toutes les vues, y compris /carte/ecoles.geojson.
    b.enseignes.find((p) => p.id === uuid(42))!.storage_path = 'releves/42-v2.webp';
    for (const v of [LISTE, RECHERCHE, POINTS]) {
      const r = await demander(v);
      expect(r.status, v).toBe(200);
      expect(await r.text(), v).not.toContain(uuid(42));
    }

    // A4 : nouvelle enseigne posée depuis la construction (absente des fichiers/manifeste) -> jamais annoncée sur /carte/ecoles.geojson ni ailleurs.
    fichiersAbsents.add(uuid(49));
    b.enseignes = [
      { id: uuid(49), campus_id: uuid(2), taken_at: null, storage_path: 'releves/49.webp' },
    ];
    for (const v of [LISTE, RECHERCHE, POINTS])
      expect(await (await demander(v)).text(), v).not.toContain(uuid(49));
    const points = (await (await demander(POINTS)).json()) as {
      features: { properties: { id: string; photo: string | null } }[];
    };
    expect(points.features.find((f) => f.properties.id === uuid(2))!.properties.photo).toBeNull();

    // Variante partielle absente (-carree.webp absente) -> image exclue.
    b = baseNeuve();
    fichiersAbsents = new Set([uuid(34), `${uuid(42)}-carree.webp`]);
    imagesManifeste = await snapshotImages();
    for (const v of [LISTE, RECHERCHE, POINTS])
      expect(await (await demander(v)).text(), v).not.toContain(uuid(42));

    // Image rattachée ailleurs en base (campus_id changé) -> exclue.
    b = baseNeuve();
    fichiersAbsents = new Set([uuid(34)]);
    imagesManifeste = await snapshotImages();
    b.images.find((m) => m.id === uuid(32))!.campus_id = uuid(2);
    for (const v of [LISTE, RECHERCHE, POINTS])
      expect(await (await demander(v)).text(), v).not.toContain(uuid(32));

    // Manifeste sans `images` -> échec fermé : aucune image annoncée.
    imagesManifeste = undefined;
    for (const v of [LISTE, RECHERCHE, POINTS]) {
      const corps = await (await demander(v)).text();
      expect(corps, v).not.toMatch(new RegExp([31, 32, 41, 42].map(uuid).join('|')));
    }
  });

  it('le cadre de la carte : l’étendue des zones construites suffit, même pour un contour irrégulier', async () => {
    b.zones[3]!.boundary = {
      type: 'MultiPolygon',
      coordinates: [
        [
          [
            [11.81, -4.83],
            [11.93, -4.78],
            [11.88, -4.71],
            [11.81, -4.83],
          ],
        ],
      ],
    };
    disque = await construire();
    const catalogue = creerCatalogue(BASE.url, BASE.cle);
    const [divisions, ecoles] = await Promise.all([catalogue.divisions(), catalogue.ecoles()]);
    const { features } = JSON.parse(disque[ZONES]!) as { features: FeatureZone[] };
    const sans = divisions.map((d) => ({ ...d, contour: null }));
    const cadre = (d: DivisionPublique[]) => donneesDeLaCarte({ divisions: d, ecoles }).cadre;
    expect(cadre(avecContoursConstruits(sans, features))).toEqual(cadre(divisions));
    expect(cadre(sans)).not.toEqual(cadre(divisions));
  });

  it('le Worker passe avant ces fichiers, l’accueil et « Toutes les villes », et aucun autre de la carte ; les autres écritures y renvoient', async () => {
    const reglage = readFileSync(
      join(import.meta.dirname, '../../wrangler.publication.jsonc'),
      'utf8',
    );
    const premiers = /"run_worker_first":\s*\[([^\]]*)\]/.exec(reglage)?.[1] ?? '';
    for (const v of [...VUES, ...INDEX, ...COMPTEURS]) expect(premiers, v).toContain(`"${v}"`);
    expect(premiers).not.toMatch(/"\/(?:carte\/|villes\/?)?\*"|style\.json/);
    for (const [ecriture, vers] of [
      ['/recherche%2ejson?v=2', '/recherche.json?v=2'],
      ['/carte%2fecoles.geojson', POINTS],
      ['/carte//zones.geojson', ZONES],
      ['/sitemap%2exml?v=2', '/sitemap.xml?v=2'],
      ['//llms.txt', LLMS],
      ['/ecoles/index.html?ou=Brazzaville', '/ecoles/?ou=Brazzaville'],
      ['/ecoles//', LISTE],
      ['//', ACCUEIL],
      ['/%76illes/?v=2', '/villes/?v=2'],
    ] as const) {
      const r = await demander(ecriture);
      expect([r.status, r.headers.get('Location'), r.headers.get('Cache-Control')]).toEqual([
        307,
        vers,
        'no-store',
      ]);
    }
    expect(premiers).toContain('"/ecoles/*"');
    disque['/carte/style.json'] = '{}';
    expect(await (await demander('/carte/style.json')).text()).toBe('{}');
    // Le serveur de fichiers renvoie lui-même ces écritures à l'adresse exacte : le Worker ne les reçoit pas.
    for (const autre of ['/index.html', '/villes', '/villes/index.html', '/orienter/', '/donnees/'])
      expect(demandeDe(autre), autre).toEqual({ genre: 'passe' });
  });
});

describe('lot 3b (ticket 316) : le plan du site et `llms.txt` à la visite', () => {
  const lire = async (v: string) => (await demander(v)).text();

  it('deux lectures, par les seules colonnes montrées, sans contours : le générateur n’en attend pas d’autre', async () => {
    for (const v of INDEX) {
      const lues: string[] = [];
      vi.stubGlobal('fetch', (a: string, i?: RequestInit) => {
        const u = new URL(a);
        lues.push(`${u.pathname.split('/').at(-1)} ${u.searchParams.get('select')}`);
        expect([...u.searchParams.keys()], v).toEqual(['select', 'order', 'limit', 'offset']);
        return parPages(a, i);
      });
      expect(await lire(v), v).toBe(disque[v]);
      expect(lues.sort(), v).toEqual([
        'geo_divisions id,parent_id,level,kind,name,slug,ordinal,aliases,verified_on,open_for_fieldwork,public_status,position',
        'public_campuses public_number,slug,institution_name,label,division_id,division_names,updated_at',
      ]);
    }
  });

  it('une date changée seule : la fiche et les lieux qui la contiennent, pas le témoin ; `llms.txt` ne change pas', async () => {
    const jour = async (chemin: string) =>
      new RegExp(`<loc>https://ntanova\\.com${chemin}</loc><lastmod>([^<]*)<`).exec(
        await lire(PLAN),
      )?.[1];
    const copies = await Promise.all(
      INDEX.map(async (v) => (await demander(v)).headers.get('ETag')!),
    );
    campus(A).updated_at = '2026-12-13T09:00:00+00:00';
    await aJour(INDEX);
    for (const a of [`ecole-1-${A}/`, 'pointe-noire/tie-tie/', 'pointe-noire/'])
      expect(await jour(`/ecoles/${a}`), a).toBe('2026-12-13');
    for (const a of [`ecole-2-${T}/`, 'brazzaville/moungali/', 'brazzaville/'])
      expect(await jour(`/ecoles/${a}`), a).toBe('2026-11-02');
    expect((await demander(PLAN, conditionnel(copies[0]!))).status).toBe(200);
    expect((await demander(LLMS, conditionnel(copies[1]!))).status).toBe(304);
  });

  it('un lieu vidé sort des deux fichiers et y revient avec son école ; même nom : l’adresse décide de l’ordre', async () => {
    const MOUNGALI = 'https://ntanova.com/ecoles/brazzaville/moungali/';
    for (const publiee of [true, false, true]) {
      campus(T).publiee = publiee;
      await aJour(INDEX);
      for (const v of INDEX) expect((await lire(v)).includes(MOUNGALI), v).toBe(publiee);
    }
    // La base rend les écoles par identifiant : sans le second critère, la fiche « b » sortirait avant la « a ».
    Object.assign(campus(A), { institution_name: 'Même nom', slug: 'b' });
    Object.assign(campus(N), { institution_name: 'Même nom', slug: 'a', publiee: true });
    Object.assign(campus(T), { institution_name: 'Autre nom' });
    await aJour(INDEX);
    for (const v of INDEX)
      expect((await lire(v)).match(/-\d{6}\//g), v).toEqual([`-${T}/`, `-${N}/`, `-${A}/`]);
  });

  it('contact et annuaire : dans les deux fichiers si les formulaires sont ouverts, comme à la construction', async () => {
    for (const ouverts of [true, false]) {
      formulaires.ouverts = ouverts;
      await aJour(INDEX);
      for (const v of INDEX)
        expect((await lire(v)).includes('https://ntanova.com/contact/'), v).toBe(ouverts);
    }
  });
});

describe('lot 3b (ticket 316) : l’accueil et « Toutes les villes » à la visite', () => {
  interface Vue {
    total: number;
    niveaux: { mot: string }[];
    profils: { lien: string; compte: string }[];
    villes: { lien: string; total: number; puces: { lien: string; total: number }[] }[];
    avecFiches: { lien: string; total: number; departement: string }[];
    sansFiche: { nom: string; departement: string }[];
    carte: { points: object[]; villes: { lien: string; x: number }[] };
  }
  const lire = async (v: string) => (await (await demander(v)).json()) as Vue;
  const copies = () =>
    Promise.all(COMPTEURS.map(async (v) => (await demander(v)).headers.get('ETag')!));
  /** Ce que vaut une copie d'avant : 304 tant que la page ne change pas. */
  const statuts = (etags: string[]) =>
    Promise.all(COMPTEURS.map(async (v, i) => (await demander(v, conditionnel(etags[i]!))).status));

  it('deux lectures, par les seules colonnes comptées : ni nom, ni contact, ni image ; les villes sans niveau ni rythme', async () => {
    for (const [v, liees] of [
      [ACCUEIL, ',public_campus_cycles(cycle),public_campus_programs(rhythms)'],
      [VILLES, ''],
    ] as const) {
      const lues: string[] = [];
      vi.stubGlobal('fetch', (a: string, i?: RequestInit) => {
        const u = new URL(a);
        lues.push(`${u.pathname.split('/').at(-1)} ${u.searchParams.get('select')}`);
        return parPages(a, i);
      });
      expect(await (await demander(v)).text(), v).toBe(disque[v]);
      expect(lues.sort(), v).toEqual([
        'geo_divisions id,parent_id,level,kind,name,slug,ordinal,aliases,verified_on,open_for_fieldwork,public_status,position',
        `public_campuses public_number,division_id,latitude,longitude${liees}`,
      ]);
    }
    const demande = b.demandes.findLast((x) => x.includes('public_campus_programs('))!;
    // Le jour n'est demandé pour aucune formation : le gros des lignes n'est pas lu.
    expect(new URL(demande).searchParams.get('public_campus_programs.rhythms')).toBe(
      'ov.{soir,weekend}',
    );
  });

  it('niveaux, rythmes et situations suivent ; le dernier établissement d’une situation l’emporte avec lui ; les villes n’en dépendent pas', async () => {
    const avant = await copies();
    b.cycles[1]!.cycle = 'superieur';
    b.formations[0]!.rhythms = ['jour', 'weekend'];
    await aJour(COMPTEURS);
    expect(await statuts(avant)).toEqual([200, 304]);
    const rythme = async () => (await lire(ACCUEIL)).profils.at(-1)!;
    expect(await rythme()).toMatchObject({ lien: '/ecoles/?rythme=weekend', compte: '1 école' });
    b.formations.push({ ...b.formations[0]!, campus_id: uuid(2), rhythms: ['soir'] });
    await aJour(COMPTEURS);
    expect(await rythme()).toMatchObject({ lien: '/ecoles/?rythme=soir', compte: '1 école' });
    campus(A).publiee = false;
    campus(T).publiee = false;
    campus(N).publiee = true;
    await aJour(COMPTEURS);
    const { niveaux, profils } = await lire(ACCUEIL);
    expect(niveaux.map((n) => n.mot)).toEqual(['Maternelle']);
    expect(profils.map((p) => p.lien)).toEqual(['/ecoles/?niveau=M,P']);
  });

  it('un horaire, un nom, un contact ou une image seuls ne changent aucune des deux pages : 304', async () => {
    const avant = await copies();
    Object.assign(campus(A), {
      ...{ shifts: ['matin'], shifts_revision: 'r2', updated_at: '2026-12-14T09:00:00+00:00' },
      ...{ institution_name: 'Autre nom', slug: 'autre', public_phone: '060000000' },
    });
    b.images.length = 0;
    expect(await statuts(avant)).toEqual([304, 304]);
    Object.assign(campus(A), { latitude: -4.2, longitude: 12.6 });
    expect(await statuts(avant)).toEqual([200, 200]);
    await aJour(COMPTEURS);
  });

  it('ville vidée, sans fiche, nouvelle, quittée : elle change de rubrique avec ses nombres, sans lien tant qu’elle est vide', async () => {
    campus(T).publiee = false;
    await aJour(COMPTEURS);
    expect((await lire(VILLES)).sansFiche).toEqual([
      { nom: 'Brazzaville', departement: 'Brazzaville' },
    ]);
    expect((await lire(ACCUEIL)).villes.map((x) => x.lien)).toEqual(['/ecoles/pointe-noire/']);
    b.zones.push(
      zone('ni', 'cg', 1, 'Niari', { open_for_fieldwork: false }),
      zone('do', 'ni', 2, 'Dolisie', { open_for_fieldwork: false }),
    );
    await aJour(COMPTEURS);
    expect((await lire(VILLES)).sansFiche.map((x) => x.nom)).toEqual(['Brazzaville', 'Dolisie']);
    campus(A).division_id = 'do';
    await aJour(COMPTEURS);
    expect((await lire(VILLES)).avecFiches).toMatchObject([
      { lien: '/ecoles/dolisie/', total: 1, departement: 'Niari' },
    ]);
    expect((await lire(VILLES)).sansFiche.map((x) => x.nom)).toEqual([
      'Brazzaville',
      'Pointe-Noire',
    ]);
    for (const e of b.ecoles) e.publiee = false;
    await aJour(COMPTEURS);
    expect(await lire(ACCUEIL)).toMatchObject({ total: 0, villes: [], niveaux: [], profils: [] });
  });

  it('deux villes du même nom, ou une ville au numéro d’une école : leur adresse n’est liée nulle part, quelles que soient leurs écoles', async () => {
    const lies = async () => JSON.stringify([await lire(ACCUEIL), await lire(VILLES)]);
    expect(await lies()).toContain('"/ecoles/brazzaville/"');
    b.zones.push(zone('ko', 'cg', 1, 'Kouilou'), zone('b2', 'ko', 2, 'Brazzaville'));
    for (const geste of [
      () => {},
      () => Object.assign(campus(N), { publiee: true, division_id: 'b2' }),
      () => void (campus(T).publiee = false),
    ]) {
      geste();
      await aJour(COMPTEURS);
      expect(await lies()).not.toContain('"/ecoles/brazzaville/"');
    }
    b.zones[2]!.slug = String(T);
    await aJour(COMPTEURS);
    expect(await lies()).not.toContain(`"/ecoles/${T}/"`);
  });

  it('une vue liée manque, entière ou dans une ligne : l’accueil se ferme, « Toutes les villes » reste ; puis retour', async () => {
    const [etag] = await copies();
    for (const liee of ['public_campus_cycles', 'public_campus_programs']) {
      b.coupee = liee;
      await refuse(ACCUEIL, [etag!]);
      expect((await demander(VILLES)).status).toBe(200);
      b.coupee = null;
      vi.stubGlobal('fetch', async (a: string, i?: RequestInit) => {
        const lignes = (await (await parPages(a, i)).json()) as Record<string, unknown>[];
        if (a.includes(`${liee}(`)) delete lignes[0]![liee];
        return Response.json(lignes);
      });
      await refuse(ACCUEIL, [etag!]);
      vi.stubGlobal('fetch', parPages);
    }
    const ferme = await ((b.coupee = '*'), demander(`${ACCUEIL}?q=x`));
    expect([ferme.headers.get('Retry-After'), await ferme.text()]).toEqual([
      '30',
      expect.stringContaining('<h1>Page momentanément indisponible</h1>'),
    ]);
    b.coupee = null;
    expect(await statuts([etag!, '"rien"'])).toEqual([304, 200]);
  });

  it('une ville créée avec son école entre les deux lectures : jamais un total qu’aucune ville n’explique ; la visite suivante est exacte', async () => {
    for (const v of COMPTEURS) {
      b = baseNeuve();
      const etag = (await demander(v)).headers.get('ETag')!;
      vi.stubGlobal('fetch', async (a: string, i?: RequestInit) => {
        if (a.includes('/public_campuses?')) {
          await vi.waitFor(() => expect(b.lectures).toContain('geo_divisions'));
          if (!b.zones.some((z) => z.id === 'oy'))
            b.zones = [...b.zones, zone('oy', 'cg', 2, 'Oyo')];
          campus(A).division_id = 'oy';
        }
        return parPages(a, i);
      });
      for (const init of [{}, conditionnel(etag)]) {
        b = baseNeuve();
        const r = await demander(v, init);
        expect([r.status, r.headers.get('ETag')], v).toEqual([503, null]);
      }
      vi.stubGlobal('fetch', parPages);
      await aJour([v]);
      expect(await (await demander(v)).text()).toContain('"/ecoles/oyo/"');
    }
  });
});

describe('lot 3b (ticket 316) : les lieux à la visite', () => {
  const TIE_TIE = '/ecoles/pointe-noire/tie-tie/';
  const sousEcoles = (c: string) => `/ecoles/${c}/`;
  /** Le site de la dernière construction : ses pages de lieux et les adresses d'avant de ses écoles. */
  const poser = async () => {
    const { pages, desEcoles, manifeste } = await construireLesLieux();
    lieuxConstruits = manifeste;
    for (const [c, corps] of Object.entries({ ...pages, ...desEcoles }))
      disque[sousEcoles(c)] = corps;
  };
  beforeEach(poser);
  /** Chaque adresse de lieu, d'ici ou de la construction servie, répond comme une construction propre de cet instant. */
  async function lieuxAJour() {
    const { pages, desEcoles } = await construireLesLieux();
    for (const c of lieuxConstruits.lieux!) if (desEcoles[c]) pages[c] = desEcoles[c];
    for (const c of new Set([...Object.keys(pages), ...lieuxConstruits.lieux!])) {
      const r = await demander(sousEcoles(c));
      const corps = await r.text();
      expect(r.status, c).toBe(pages[c] === undefined ? 404 : 200);
      if (pages[c] !== undefined) expect(corps, c).toBe(pages[c]);
      expect((await demander(sousEcoles(c), conditionnel('"fichier"'))).status, c).toBe(r.status);
    }
    return pages;
  }

  it('retrait, retour, ajout, nom, déplacement, confirmation, niveau, zone : le lieu, ceux qui le contiennent et ses anciens liens suivent', async () => {
    await lieuxAJour();
    // Moungali, fermé et vidé, perd sa page ; Brazzaville, ouverte, garde la sienne.
    b.zones.find((z) => z.id === 'mo')!.open_for_fieldwork = false;
    const changements: [string, () => void][] = [
      ['retrait', () => void (campus(T).publiee = false)],
      ['rétablissement', () => void (campus(T).publiee = true)],
      ['ajout', () => void (campus(N).publiee = true)],
      ['renommage', () => Object.assign(campus(A), { institution_name: 'École Z', slug: 'z' })],
      ['autre ville', () => void (campus(N).division_id = 'bzv')],
      ['preuve', () => Object.assign(campus(T), { verification_state: 'verifiee' })],
      ['niveau', () => void b.cycles.splice(0, 1)],
      ['lieu renommé', () => Object.assign(b.zones[4]!, { name: 'Ngoyo-Plage', slug: 'plage' })],
      ['lieu créé', () => void b.zones.push(zone('lo', 'pnv', 3, 'Loandjili'))],
      // Comme à la construction, l'adresse d'avant d'une école passe devant l'ancien lien d'un lieu.
      ['adresse partagée', () => Object.assign(campus(N), { division_id: 'pnv', slug: 'tie-tie' })],
    ];
    let avant = JSON.stringify(await lieuxAJour());
    for (const [nom, changer] of changements) {
      changer();
      const apres = await lieuxAJour();
      expect(JSON.stringify(apres), nom).not.toBe(avant);
      avant = JSON.stringify(apres);
    }
    const partagee = await demander('/ecoles/congo/pointe-noire/tie-tie/');
    expect(await partagee.text()).toBe(JSON.stringify({ vers: `/ecoles/tie-tie-${N}/` }));
  });

  it('les autres écritures d’un lieu y renvoient en un saut, paramètres compris ; ni une autre adresse', async () => {
    for (const ecriture of ['tie-tie', 'tie-tie/index.html', 'tie-tie.html', 'ti%65-tie//']) {
      const r = await demander(`/ecoles/pointe-noire/${ecriture}?v=2`);
      expect([r.status, r.headers.get('Location')], ecriture).toEqual([307, `${TIE_TIE}?v=2`]);
    }
    expect((await demander('/ecoles/pointe-noire/Tie-Tie/')).status).toBe(404);
    expect((await demander('/ecoles/pointe-noire/tie-tie/?v=2')).status).toBe(200);
  });

  it('trois lectures pour un lieu, une seule pour une adresse qui n’en est pas un ; l’adresse d’avant d’une école reste un fichier', async () => {
    const ancienne = '/ecoles/congo/pointe-noire/tie-tie/ecole-1/';
    expect(disque[ancienne]).toContain(`ecole-1-${A}`);
    const lectures = async (chemin: string) => {
      b.lectures.length = 0;
      const r = await demander(chemin);
      return [r.status, r.headers.get('X-NTanova-Fiche'), b.lectures.length];
    };
    expect(await lectures(TIE_TIE)).toEqual([200, 'calculee', 3]);
    expect(await lectures('/ecoles/inconnu/')).toEqual([404, null, 1]);
    expect(await lectures(ancienne)).toEqual([200, null, 1]);
    b.zones.push(zone('lo', 'pnv', 3, 'Loandjili'));
    expect(await lectures('/ecoles/pointe-noire/loandjili/')).toEqual([200, 'calculee', 3]);
    b.coupee = '*';
    expect(await lectures(ancienne)).toEqual([200, null, 1]);
  });

  it('une lecture manque, ou tout le manifeste des lieux : 503 neutre, ancien lien et adresse inconnue compris ; puis retour', async () => {
    const etag = (await demander(TIE_TIE)).headers.get('ETag')!;
    expect((await demander(TIE_TIE, conditionnel(etag))).status).toBe(304);
    for (const coupee of ['geo_divisions', 'public_campuses', 'public_campus_cycles']) {
      b.coupee = coupee;
      for (const a of [TIE_TIE, '/ecoles/congo/pointe-noire/tie-tie/', '/ecoles/tie-tie/carte/'])
        await refuse(a, [etag]);
    }
    await refuse('/ecoles/pointe-noire/tie-tie', [etag]);
    b.coupee = 'geo_divisions';
    await refuse('/ecoles/inconnu/');
    b.coupee = null;
    expect((await demander(TIE_TIE, conditionnel(etag))).status).toBe(304);
    const { lieux } = lieuxConstruits;
    lieuxConstruits = {};
    await refuse(TIE_TIE, [etag]);
    lieuxConstruits = { lieux: lieux! };
    await refuse(TIE_TIE, [etag]);
  });

  it('un nom qui finit par six chiffres ou reprend un mot réservé : le même contrôle, ancien lien et panne compris', async () => {
    const [tt, ng, mo] = ['tt', 'ng', 'mo'].map((id) => b.zones.find((z) => z.id === id)!);
    Object.assign(tt!, { name: 'Secteur 123456', slug: 'secteur-123456' });
    Object.assign(ng!, { name: 'Photos', slug: 'photos', open_for_fieldwork: true });
    Object.assign(mo!, { name: '654321', slug: '654321' });
    b.zones.push(zone('qp', 'tt', 4, 'Photos'), zone('bl', 'pnv', 3, 'Bloc 111111'));
    Object.assign(campus(A), { division_id: 'qp', slug: 'ecole-222222' });
    disque = {};
    await poser();
    const secteur = '/ecoles/pointe-noire/secteur-123456/';
    const adresses = [
      ...[secteur, `${secteur}photos/`, '/ecoles/brazzaville/654321/'],
      ...['/ecoles/congo/pointe-noire/secteur-123456/', '/ecoles/congo/brazzaville/654321/'],
    ];
    const depart = await lieuxAJour();
    for (const a of adresses) expect(Object.keys(depart), a).toContain(a.slice(8, -1));
    const etags = new Map<string, string>();
    for (const a of adresses) etags.set(a, (await demander(a)).headers.get('ETag')!);

    // L'adresse d'avant d'une école dont le nom finit de même reste un fichier.
    const ancienne = '/ecoles/congo/pointe-noire/secteur-123456/photos/ecole-222222/';
    campus(A).publiee = false;
    campus(N).division_id = 'bl';
    campus(N).publiee = true;
    expect((await lieuxAJour())['pointe-noire/bloc-111111']).toContain(String(N));
    expect((await demander(secteur, conditionnel(etags.get(secteur)!))).status).toBe(200);
    for (const coupee of ['*', 'public_campuses']) {
      b.coupee = coupee;
      for (const a of adresses) await refuse(a, [etags.get(a)!]);
      await refuse('/ecoles/pointe-noire/bloc-111111/');
      expect(await (await demander(ancienne)).text()).toBe(disque[ancienne]);
    }
    b.coupee = null;
    campus(A).publiee = true;
    await lieuxAJour();
    expect((await demander(secteur, conditionnel(etags.get(secteur)!))).status).toBe(304);
  });

  it('une ville qui a l’adresse d’une fiche, un lieu nommé `index` : jamais leur page ; dessous, tout suit', async () => {
    Object.assign(
      b.zones.find((z) => z.id === 'bzv')!,
      { slug: 'ville-654321' },
    );
    b.zones.push(zone('ko', 'cg', 1, 'Kouilou'), zone('iw', 'ko', 2, 'Index'));
    campus(A).division_id = 'iw';
    disque = {};
    await poser();
    expect(disque['/ecoles/ville-654321/']).toBeUndefined();
    expect(disque['/ecoles/congo/kouilou/index/']).toBe('{"vers":"/ecoles/"}');
    for (const droits of ['base', 'registre'])
      for (const coupee of [null, '*']) {
        b.coupee = coupee;
        const nom = `${droits}, ${coupee}`;
        const ville = await demander('/ecoles/ville-654321/', conditionnel('"fichier"'), droits);
        expect(ville.status, nom).toBe(coupee && droits === 'base' ? 503 : 404);
        const ancien = await demander('/ecoles/congo/kouilou/index/', {}, droits);
        expect(ancien.status, nom).toBe(coupee ? 503 : 404);
      }
    await refuse('/ecoles/congo/ville-654321/');
    b.coupee = null;
    campus(T).publiee = false;
    const moungali = await demander('/ecoles/ville-654321/moungali/', conditionnel('"fichier"'));
    expect([moungali.status, (await moungali.text()).includes(String(T))]).toEqual([200, false]);
  });

  /** Renommer la ville de Brazzaville, où est le témoin, depuis la construction. A est l'école de Tié-Tié, dans une autre ville. */
  const renommerLaVille = (slug: string) =>
    Object.assign(
      b.zones.find((z) => z.id === 'bzv')!,
      { slug },
    );
  /** Une fiche calculée garde les divisions dix minutes : chaque cas a son heure. */
  let heure = Date.now();
  const moungali = async (slug: string) => {
    const r = await demander(`/ecoles/${slug}/moungali/`);
    return [r.status, JSON.parse(await r.text())] as const;
  };
  it.each([
    ['lien court d’une école publiée', String(A)],
    ['fiche d’une école publiée', `ecole-1-${A}`],
    ['son numéro derrière un autre nom', `ville-${A}`],
    ['numéro libre', '765432'],
    ['numéro libre derrière un nom', 'ville-654321'],
    ['adresse de la liste', 'index'],
  ])(
    'ville renommée en %s : aucun lien ni renvoi n’y mène, et rien d’autre ne change',
    async (_, slug) => {
      const tieTie = await (await demander(TIE_TIE)).text();
      const accueil = await (await demander(LISTE)).text();
      expect(accueil).toContain('"/ecoles/brazzaville/"');
      renommerLaVille(slug);
      for (const droits of ['base', 'registre']) {
        // Ce que la ville contient garde son adresse ; le retour mène à la liste, sans passer par l'école.
        const [code, page] = await moungali(slug);
        expect([code, page.retour, page.compte], droits).toEqual([200, '/ecoles/', 1]);
        const ancien = await demander(`/ecoles/congo/brazzaville/${slug}/`, {}, droits);
        if (slug === 'index') expect(ancien.status).toBe(404);
        else expect([ancien.status, await ancien.text()]).toEqual([200, '{"vers":"/ecoles/"}']);
        const liste = JSON.parse(await (await demander(LISTE, {}, droits)).text());
        expect(liste.villes.map((v: { lien: string }) => v.lien)).toEqual([
          `/ecoles/${slug}/moungali/`,
          '/ecoles/pointe-noire/',
        ]);
        expect(await (await demander(TIE_TIE, {}, droits)).text()).toBe(tieTie);
      }
      // Le fil de la fiche, recalculée : le quartier, jamais la ville ; son nom reste écrit.
      const horloge = vi.spyOn(Date, 'now').mockReturnValue((heure += 3_600_000));
      const { zone: lue } = (await lireFicheCiblee(BASE, T, new Set()))!;
      horloge.mockRestore();
      expect([lue.chemin, lue.parent?.division.id, lue.noms]).toEqual([
        [slug, 'moungali'],
        'cg',
        ['Congo', 'Brazzaville', 'Moungali'],
      ]);
      b.coupee = 'geo_divisions';
      await refuse(`/ecoles/${slug}/moungali/`);
      b.coupee = null;
      expect((await moungali(slug))[0]).toBe(200);
      // De retour à son premier nom : la construction.
      renommerLaVille('brazzaville');
      await lieuxAJour();
      expect(await (await demander(LISTE)).text()).toBe(accueil);
    },
  );

  it.each([String(A), `ecole-1-${A}`, '765432'])(
    'ville construite sous le nom %s, puis rendue au sien : sa page n’est pas écrite, l’école garde ses deux adresses',
    async (slug) => {
      renommerLaVille(slug);
      disque = {};
      await poser();
      const { adresses } = await construireLesLieux();
      expect(adresses.get(String(A))).toMatchObject({ vers: `/ecoles/ecole-1-${A}/` });
      expect(adresses.get(`ecole-1-${A}`)).toMatchObject({ genre: 'ecole' });
      expect(lieuxConstruits.lieux!.has(slug)).toBe(false);
      expect(lieuxConstruits.lieux!.has(`${slug}/moungali`)).toBe(true);
      const ancien = `/ecoles/congo/brazzaville/${slug}/`;
      expect(disque[ancien]).toBe('{"vers":"/ecoles/"}');
      await lieuxAJour();
      renommerLaVille('brazzaville');
      await lieuxAJour();
      expect((await demander('/ecoles/brazzaville/')).status).toBe(200);
      expect((await demander(`/ecoles/${slug}/moungali/`)).status).toBe(404);
    },
  );

  it('deux lieux à la même adresse, un lieu nommé `index` : eux seuls n’ont pas de page, leurs écoles remontent d’un rang', async () => {
    const tieTie = await (await demander(TIE_TIE)).text();
    b.zones.push(zone('ko', 'cg', 1, 'Kouilou'), zone('b2', 'ko', 2, 'Brazzaville'));
    b.zones.push(zone('ix', 'pnv', 3, 'Index'), zone('qi', 'ix', 4, 'Centre'));
    Object.assign(campus(N), { publiee: true, division_id: 'ix' });
    b.ecoles.push(ecole(4, 731591, 'École Centrale', 'qi'));
    expect((await demander('/ecoles/brazzaville/')).status).toBe(404);
    expect((await moungali('brazzaville'))[1].retour).toBe('/ecoles/');
    expect(await (await demander(TIE_TIE)).text()).toBe(tieTie);
    const ville = JSON.parse(await (await demander('/ecoles/pointe-noire/')).text());
    expect(ville.compte).toBe(3);
    expect(JSON.stringify(ville.ecoles)).toContain(String(N));
    expect(ville.enfants).toContainEqual(['/ecoles/pointe-noire/index/centre/', 1]);
    expect(JSON.stringify(ville.enfants)).not.toContain('index/"');
    const centre = JSON.parse(await (await demander('/ecoles/pointe-noire/index/centre/')).text());
    expect(centre.retour).toBe('/ecoles/pointe-noire/');
    // « Voir les écoles de… », sous une fiche : proposé pour un quartier qui a sa page, pas pour un lieu isolé.
    const horloge = vi.spyOn(Date, 'now').mockReturnValue((heure += 3_600_000));
    const zoneDe = async (n: number) => (await lireFicheCiblee(BASE, n, new Set()))!.zone;
    expect([lieuIsole(await zoneDe(N)), lieuIsole(await zoneDe(731591))]).toEqual([true, false]);
    horloge.mockRestore();
  });

  /** Une zone fermée, sans état : elle n'a de page que par ses écoles. */
  const fermee = (id: string, parent: string, level: number, name: string) =>
    zone(id, parent, level, name, { open_for_fieldwork: false });
  /** Suivre une adresse jusqu'au bout : où elle arrive, et les écoles qu'on y lit. */
  const suivre = async (a: string, droits = 'base'): Promise<[number, string, number[]]> => {
    const r = await demander(a, {}, droits);
    const corps = await r.text();
    const vers = r.status === 200 && a !== LISTE ? JSON.parse(corps).vers : undefined;
    if (vers) return suivre(vers, droits);
    const lues = a === LISTE ? [] : [A, T, N].filter((n) => corps.includes(String(n)));
    return [r.status, a, lues];
  };
  /** Les liens de la liste, « ville par ville ». */
  const villesDeLaListe = async () =>
    JSON.parse(await (await demander(LISTE)).text()).villes.map((v: { lien: string }) => v.lien);
  const VILLE = '/ecoles/ville-temoin/';
  const AU_NIARI = '/ecoles/congo/niari/ville-temoin/';
  const AU_KOUILOU = '/ecoles/congo/kouilou/ville-temoin/';
  /** Deux villes du même nom : A est à l'une, au Niari ; N à l'autre, au Kouilou. Un quartier distinct dans chacune. */
  const deuxVilles = () => {
    b.zones.push(fermee('ni', 'cg', 1, 'Niari'), fermee('vn', 'ni', 2, 'Ville Témoin'));
    b.zones.push(fermee('ko', 'cg', 1, 'Kouilou'), fermee('vk', 'ko', 2, 'Ville Témoin'));
    b.zones.push(fermee('gare', 'vn', 3, 'Gare'), fermee('port', 'vk', 3, 'Port'));
  };

  it('deux villes du même nom : leur adresse n’est à aucune, quelles que soient les écoles publiées ; le reste ne bouge pas', async () => {
    deuxVilles();
    campus(A).division_id = 'vn';
    campus(N).division_id = 'vk';
    b.ecoles.push(ecole(4, 731591, 'École du Port', 'port', { publiee: false }));
    disque = await construire();
    await poser();
    expect(lieuxConstruits.lieux!.has('ville-temoin')).toBe(false);
    const temoin = await (await demander('/ecoles/brazzaville/moungali/')).text();
    for (const [aNiari, auKouilou, auPort] of [
      [true, false, false],
      [true, true, false],
      [false, true, true],
      [false, false, false],
      [true, false, true],
    ]) {
      campus(A).publiee = aNiari!;
      campus(N).publiee = auKouilou!;
      campus(731591).publiee = auPort!;
      await lieuxAJour();
      for (const droits of ['base', 'registre']) {
        const etat = `${aNiari} ${auKouilou} ${auPort} ${droits}`;
        expect(await suivre(VILLE, droits), etat).toEqual([404, VILLE, []]);
        // L'ancien lien d'une ville : la liste, ou rien quand elle n'a plus d'école ; jamais l'autre ville.
        for (const [a, pleine] of [
          [AU_NIARI, aNiari],
          [AU_KOUILOU, auKouilou || auPort],
        ] as const)
          expect(await suivre(a, droits), etat).toEqual(pleine ? [200, LISTE, []] : [404, a, []]);
        // Ce qu'une ville contient garde son adresse, et revient à la liste.
        const port = await demander(`${VILLE}port/`, {}, droits);
        expect(port.status, etat).toBe(auPort ? 200 : 404);
        if (auPort) expect(JSON.parse(await port.text())).toMatchObject({ retour: LISTE });
      }
      const liste = await (await demander(LISTE)).text();
      for (const [n, publiee] of [[A, aNiari] as const, [N, auKouilou] as const])
        expect(liste.includes(`-${n}/`), `${n}`).toBe(publiee);
      expect(await villesDeLaListe()).toEqual([
        '/ecoles/brazzaville/',
        ...(auPort ? [`${VILLE}port/`] : []),
      ]);
      // Le plan du site et `llms.txt` n'annoncent que des pages qui répondent : ni l'adresse commune, ni ce qui est vide.
      await aJour(INDEX);
      for (const v of INDEX) {
        const corps = await (await demander(v)).text();
        const lieux = corps.match(/(?<=https:\/\/ntanova\.com)\/ecoles\/(?:[a-z-]+\/)+(?=[<)])/g)!;
        expect(lieux, v).toContain('/ecoles/brazzaville/moungali/');
        expect(lieux.includes(`${VILLE}port/`), v).toBe(auPort);
        expect(lieux, v).not.toContain(VILLE);
        for (const a of lieux) expect((await demander(a)).status, `${v} : ${a}`).toBe(200);
      }
      expect(await (await demander('/ecoles/brazzaville/moungali/')).text()).toBe(temoin);
    }
  });

  it('ville homonyme créée depuis la construction : la première rend son adresse, ancienne copie et fiche comprises ; panne, puis retour', async () => {
    b.zones.push(fermee('ni', 'cg', 1, 'Niari'), fermee('vn', 'ni', 2, 'Ville Témoin'));
    campus(A).division_id = 'vn';
    disque = await construire();
    await poser();
    const r = await demander(VILLE);
    const etag = r.headers.get('ETag')!;
    const premiere = await r.text();
    expect([r.status, premiere.includes(String(A))]).toEqual([200, true]);
    expect((await demander(VILLE, conditionnel(etag))).status).toBe(304);

    b.zones.push(fermee('ko', 'cg', 1, 'Kouilou'), fermee('vk', 'ko', 2, 'Ville Témoin'));
    const neutre = async () => {
      for (const init of [{}, { method: 'HEAD' }, conditionnel(etag), conditionnel(etag, 'HEAD')]) {
        const rendue = await demander(VILLE, init);
        expect([rendue.status, (await rendue.text()).includes('cole')]).toEqual([404, false]);
      }
      expect(await suivre(AU_NIARI)).toEqual([200, LISTE, []]);
      expect(await villesDeLaListe()).not.toContain(VILLE);
      await lieuxAJour();
    };
    await neutre();
    // Une fiche ne lit que les écoles autour d'elle : elle ne verrait pas celle de l'autre ville.
    const horloge = vi.spyOn(Date, 'now').mockReturnValue((heure += 3_600_000));
    const { zone: lue } = (await lireFicheCiblee(BASE, A, new Set()))!;
    horloge.mockRestore();
    expect([lue.division.nom, lieuIsole(lue)]).toEqual(['Ville Témoin', true]);
    b.coupee = '*';
    for (const a of [VILLE, AU_NIARI]) await refuse(a, [etag]);
    b.coupee = null;
    // La première école change de ville : toujours rien à l'adresse commune.
    campus(A).division_id = 'vk';
    for (const init of [{}, conditionnel(etag)])
      expect((await demander(VILLE, init)).status).toBe(404);
    campus(A).division_id = 'vn';
    await neutre();
    // Sans l'homonyme, la première page, octet pour octet.
    b.zones.splice(-2);
    expect(await (await demander(VILLE)).text()).toBe(premiere);
    expect((await demander(VILLE, conditionnel(etag))).status).toBe(304);
  });

  it('un quartier du nom de son arrondissement n’est pas un homonyme : l’arrondissement garde sa page et montre ses écoles', async () => {
    const NGOYO = '/ecoles/pointe-noire/ngoyo/';
    b.zones.find((z) => z.id === 'ng')!.open_for_fieldwork = false;
    b.zones.push(fermee('qn', 'ng', 4, 'Ngoyo'), fermee('qm', 'ng', 4, 'Mpaka'));
    campus(N).division_id = 'qm';
    Object.assign(campus(A), { division_id: 'qn' });
    for (const [quartierNgoyo, mpaka] of [
      [false, true],
      [true, true],
      [true, false],
    ]) {
      campus(A).publiee = quartierNgoyo!;
      campus(N).publiee = mpaka!;
      await lieuxAJour();
      const page = JSON.parse(await (await demander(NGOYO)).text());
      expect([page.nom, page.compte, page.retour]).toEqual([
        'Ngoyo',
        Number(quartierNgoyo) + Number(mpaka),
        '/ecoles/pointe-noire/',
      ]);
      expect(page.enfants).toEqual(mpaka ? [[`${NGOYO}mpaka/`, 1]] : []);
      expect(JSON.stringify(page.ecoles).includes(String(A))).toBe(quartierNgoyo);
      expect((await suivre('/ecoles/congo/pointe-noire/ngoyo/')).slice(0, 2)).toEqual([200, NGOYO]);
    }
    const horloge = vi.spyOn(Date, 'now').mockReturnValue((heure += 3_600_000));
    const { zone: lue } = (await lireFicheCiblee(BASE, A, new Set()))!;
    horloge.mockRestore();
    expect(lienDivision(lue.chemin)).toBe(NGOYO);
  });

  it('une adresse d’avant ne change pas non plus de lieu : ni ville homonyme d’un ancien lien, ni district homonyme d’un arrondissement', async () => {
    b.zones.push(fermee('ko', 'cg', 1, 'Kouilou'), fermee('k1', 'ko', 2, 'Tié-Tié'));
    b.zones.push(fermee('k2', 'ko', 2, 'Congo'), fermee('k3', 'k2', 3, 'Pointe-Noire'));
    // Moungali : un arrondissement de Brazzaville, et un district de son département.
    b.zones.push(fermee('dm', 'bz', 2, 'Moungali'));
    b.zones.find((z) => z.id === 'mo')!.open_for_fieldwork = false;
    Object.assign(campus(N), { publiee: true });
    const [arrondissement, district] = ['/ecoles/brazzaville/moungali/', '/ecoles/moungali/'];
    const partagee = '/ecoles/congo/brazzaville/moungali/';
    for (const ou of ['k1', 'k2', 'k3', 'dm', 'tt']) {
      campus(N).division_id = ou;
      for (const temoin of [true, false]) {
        campus(T).publiee = temoin;
        await lieuxAJour();
        for (const [ancienne, lieu] of [
          ['/ecoles/tie-tie/', TIE_TIE],
          ['/ecoles/congo/', LISTE],
          ['/ecoles/congo/pointe-noire/', '/ecoles/pointe-noire/'],
        ] as const)
          expect((await suivre(ancienne)).slice(0, 2), `${ancienne}, ${ou}`).toEqual([200, lieu]);
        // Deux lieux, deux pages, chacune avec ses écoles ; leur adresse d'avant, commune, mène à la liste.
        const deux = [temoin, ou === 'dm'];
        expect(await suivre(arrondissement), ou).toEqual(
          temoin ? [200, arrondissement, [T]] : [404, arrondissement, []],
        );
        expect(await suivre(district), ou).toEqual(
          deux[1] ? [200, district, [N]] : [404, district, []],
        );
        expect(await suivre(partagee), ou).toEqual(
          deux.includes(true) ? [200, LISTE, []] : [404, partagee, []],
        );
      }
    }
  });

  it('réglage `registre` et retour à une ancienne construction : la base reste lue', async () => {
    campus(A).publiee = false;
    const corps = await (await demander(TIE_TIE, {}, 'registre')).text();
    expect(corps).not.toContain(String(A));
    const anciens = [disque, lieuxConstruits] as const;
    disque = {};
    await poser();
    [disque, lieuxConstruits] = anciens;
    await lieuxAJour();
  });
});

/**
 * Plus de 1 000 lignes : plusieurs pages, donc plusieurs instants. Deux écoles à Ngoyo, tout au bout ; toutes les autres, et
 * tous les changements, à Tié-Tié. La première école est `uuid(10)`.
 */
describe('lot 3b (ticket 316) : des écoles changent entre deux pages de la même visite', () => {
  const peupler = (n: number) => {
    b.ecoles = Array.from({ length: n }, (_, i) =>
      ecole(10 + i, 300000 + i, `Ecole ${i}`, i >= n - 2 ? 'ng' : 'tt'),
    );
  };
  const ajouter = () => void b.ecoles.unshift(ecole(9, 299999, 'Nouvelle', 'tt'));
  const retirer = () => void b.ecoles.shift();
  /** Une seule fois, juste après la page de `nom` qui commence à `debut`. */
  const unefois = (nom: string, debut: number, geste: () => void) => {
    b.entrePages = (vue, d) => {
      if (vue !== nom || d !== debut) return;
      b.entrePages = null;
      geste();
    };
  };
  const PAGINEES = [...VUES, ...INDEX, ...COMPTEURS];
  const identifiants = async (v: string, r: Response): Promise<string[]> => {
    if (INDEX.includes(v))
      return (await r.text()).match(/(?<=-)\d{6}(?=\/[<)])/g)!.map((n) => uuid(Number(n) - 299990));
    const d = await r.json();
    return v === POINTS
      ? (d as { features: { properties: { id: string } }[] }).features.map((f) => f.properties.id)
      : (d as { i: string }[]).map((l) => l.i);
  };
  const compteurs = async (r: Response) => {
    const { features } = (await r.json()) as {
      features: { properties: { slug: string; ecoles: number } }[];
    };
    const de = (slug: string) =>
      features.find((f) => f.properties.slug === slug)?.properties.ecoles;
    return { tieTie: de('tie-tie'), ngoyo: de('ngoyo') };
  };
  /** Chaque école publiée une fois, dans les bons compteurs, et les octets d'une construction propre de cet instant (`attendu`). */
  async function exacte(v: string, r: Response, attendu?: Record<string, string>) {
    expect(r.status, v).toBe(200);
    const copie = r.clone();
    if (v === ZONES)
      expect(await compteurs(r)).toEqual({
        tieTie: b.ecoles.filter((e) => e.division_id === 'tt').length,
        ngoyo: b.ecoles.filter((e) => e.division_id === 'ng').length,
      });
    else if (!COMPTEURS.includes(v))
      expect((await identifiants(v, r)).sort()).toEqual(b.ecoles.map((e) => e.id).sort());
    expect((await copie.text()) === (attendu ?? (await construire()))[v], `${v}, octets`).toBe(
      true,
    );
  }
  const pagesDEcoles = () => b.lectures.filter((l) => l === 'public_campuses').length;

  it.each([
    [999, 1],
    [1000, 2],
    [1001, 2],
    [1999, 3],
    [2500, 3],
  ])('%i écoles, rien ne change : toutes, une fois chacune, en %i pages', async (n, pages) => {
    peupler(n);
    const attendu = await construire();
    for (const v of PAGINEES) {
      b.lectures.length = 0;
      const r = await demander(v);
      expect(pagesDEcoles(), v).toBe(pages);
      await exacte(v, r, attendu);
    }
  });

  it.each([
    ['ajout', 1001, 0, ajouter],
    ['retrait', 1001, 0, retirer],
    ['retrait qui vide la seconde page', 1000, 0, retirer],
    ['ajout après la deuxième page', 2500, 1, ajouter],
    ['retrait après la deuxième page', 2500, 1, retirer],
  ] as const)(
    '%s (%i écoles) : la lecture reprend ; aucune école perdue ni double, ni compteur faux ailleurs',
    async (_, n, page, geste) => {
      let attendu: Record<string, string> | undefined;
      for (const v of PAGINEES) {
        peupler(n);
        let lues = 0;
        b.entrePages = (nom) => {
          if (nom !== 'public_campuses' || lues++ !== page) return;
          b.entrePages = null;
          geste();
        };
        const r = await demander(v);
        expect(b.entrePages, `${v}, changement joué`).toBeNull();
        // Le même état pour chaque surface : une seule construction propre.
        await exacte(v, r, (attendu ??= await construire()));
      }
    },
  );

  it('un autre changement pendant la reprise : 503 neutre, sans ancien 304 ; la visite suivante est exacte', async () => {
    for (const v of PAGINEES) {
      peupler(1005);
      const etag = (await demander(v)).headers.get('ETag')!;
      const bouger = (nom: string, debut: number) => {
        if (nom === 'public_campuses' && debut === 0) retirer();
      };
      for (const init of [{}, { method: 'HEAD' }, conditionnel(etag), conditionnel('"fichier"')]) {
        peupler(1005);
        b.entrePages = bouger;
        b.lectures.length = 0;
        const r = await demander(v, init);
        // Une reprise, pas davantage.
        expect(pagesDEcoles(), v).toBe(4);
        expect([r.status, r.headers.get('Cache-Control')], v).toEqual([503, 'no-store']);
        for (const e of ['ETag', 'Location']) expect(r.headers.get(e), v).toBeNull();
        expect(await r.text(), v).not.toMatch(/Ecole \d|30\d{4}/);
      }
      b.entrePages = null;
      await exacte(v, await demander(v));
    }
  });

  it('la reprise tient dans le délai de la visite : passé ce délai, 503', async () => {
    peupler(1001);
    unefois('public_campuses', 0, ajouter);
    const delai = new AbortController();
    const espion = vi.spyOn(AbortSignal, 'timeout').mockReturnValue(delai.signal);
    let pages = 0;
    vi.stubGlobal('fetch', async (a: string, i?: RequestInit) => {
      if (a.includes('/public_campuses?') && ++pages === 3) delai.abort();
      i?.signal?.throwIfAborted();
      return parPages(a, i);
    });
    expect((await demander(RECHERCHE)).status).toBe(503);
    expect([pages, espion.mock.calls]).toEqual([3, [[3000]]]);
    espion.mockRestore();
  });

  it('un ajout et un retrait qui se compensent ne se voient pas : les autres écoles restent exactes', async () => {
    for (const v of PAGINEES) {
      peupler(1001);
      const restees = b.ecoles.slice(1).map((e) => e.id);
      unefois('public_campuses', 0, () => {
        retirer();
        ajouter();
      });
      const r = await demander(v);
      expect(r.status).toBe(200);
      if (v === ZONES) expect(await compteurs(r)).toEqual({ tieTie: 999, ngoyo: 2 });
      else if (COMPTEURS.includes(v)) expect(await r.text()).toMatch(/"total":1001/);
      else {
        const ids = await identifiants(v, r);
        expect(new Set(ids).size).toBe(ids.length);
        expect(ids).toEqual(expect.arrayContaining(restees));
      }
      await exacte(v, await demander(v));
    }
  });

  it('un retrait déjà fait quand la visite commence n’y paraît jamais, même si une page bouge ensuite', async () => {
    for (const v of [RECHERCHE, POINTS, ...INDEX]) {
      peupler(1003);
      const retiree = b.ecoles[500]!.id;
      b.ecoles.splice(500, 1);
      unefois('public_campuses', 0, ajouter);
      expect(await identifiants(v, await demander(v)), v).not.toContain(retiree);
    }
  });

  // Les autres lectures ont leurs propres pages : le changement d'une école ne doit rien retirer au témoin.
  const temoin = uuid(1010);
  const parEcole = <T>(f: (e: (typeof b.ecoles)[number], i: number) => T) => b.ecoles.map(f);
  it.each([
    [
      'public_campus_cycles',
      RECHERCHE,
      () => (b.cycles = parEcole((e) => ({ campus_id: e.id, cycle: 'lycee' }))),
      () => b.cycles,
      /"c":\["lycee"\]/,
    ],
    [
      'public_campus_programs',
      RECHERCHE,
      () =>
        (b.formations = parEcole((e, i) => ({
          ...b.formations[0]!,
          campus_id: e.id,
          program_id: uuid(5000 + i),
        }))),
      () => b.formations,
      /"t":"Série C"/,
    ],
    [
      'campus_fees',
      RECHERCHE,
      () =>
        (b.frais = parEcole((e, i) => ({ ...b.frais[0]!, campus_id: e.id, id: uuid(5000 + i) }))),
      () => b.frais,
      /"fm":15000/,
    ],
    [
      'public_campus_photos',
      RECHERCHE,
      () =>
        (b.enseignes = parEcole((e, i) => ({
          id: uuid(5000 + i),
          campus_id: e.id,
          taken_at: null,
          storage_path: `releves/${uuid(5000 + i)}.webp`,
        }))),
      () => b.enseignes,
      new RegExp(uuid(6000)),
    ],
    [
      'public_campus_media',
      RECHERCHE,
      () =>
        (b.images = parEcole((e, i) =>
          image(5000 + i, 'logo', { institution_id: e.institution_id }),
        )),
      () => b.images,
      new RegExp(uuid(6000)),
    ],
    [
      'public_campus_cycles',
      POINTS,
      () => (b.cycles = parEcole((e) => ({ campus_id: e.id, cycle: 'lycee' }))),
      () => b.cycles,
      /"cycle":"lycee"/,
    ],
    [
      'public_campus_photos',
      POINTS,
      () =>
        (b.enseignes = parEcole((e, i) => ({
          id: uuid(5000 + i),
          campus_id: e.id,
          taken_at: null,
          storage_path: `releves/${uuid(5000 + i)}.webp`,
        }))),
      () => b.enseignes,
      new RegExp(uuid(6000)),
    ],
  ] as const)(
    '%s, page décalée (%s) : le témoin garde ce qui est à lui',
    async (nom, v, remplir, lignes, attendu) => {
      const duTemoin = async () => {
        const d = (await (await demander(v)).json()) as { i: string }[] & {
          features: { properties: { id: string } }[];
        };
        return JSON.stringify(
          v === POINTS
            ? d.features.find((f) => f.properties.id === temoin)
            : d.find((l) => l.i === temoin),
        );
      };
      peupler(1001);
      remplir();
      imagesManifeste = await snapshotImages();
      const vueCible = v === POINTS ? 'points' : 'recherche';
      const estMedia = nom === 'public_campus_photos' || nom === 'public_campus_media';
      const lireTemoin = async () => {
        if (!estMedia) return duTemoin();
        const cat = creerCatalogue(BASE.url, BASE.cle, { sansContours: true, vue: vueCible });
        const e = (await cat.ecoles()).find((x) => x.id === temoin);
        return JSON.stringify(e);
      };
      const avant = await lireTemoin();
      expect(avant).toMatch(attendu);
      unefois(nom, 0, () => void (lignes() as unknown[]).shift());
      expect(await lireTemoin()).toBe(avant);
      expect(b.entrePages).toBeNull();
    },
  );

  it('zones décalées pendant la lecture : aucune zone perdue ni double', async () => {
    // Tié-Tié est la première ligne de la seconde page.
    const base = b.zones;
    for (const v of PAGINEES) {
      b.zones = [
        zone('a0', null, 0, 'Ailleurs'),
        ...Array.from({ length: 992 }, (_, i) =>
          zone(`b${String(i).padStart(4, '0')}`, 'a0', 1, `Zone ${i}`),
        ),
        ...base,
      ];
      unefois('geo_divisions', 0, () => void b.zones.splice(1, 1));
      const r = await demander(v);
      expect(b.entrePages, v).toBeNull();
      expect([r.status, await r.text()], v).toEqual([200, (await construire())[v]]);
    }
  });

  it('la construction et les autres lectures gardent leurs requêtes : pages de 1 000, sans reprise', async () => {
    peupler(1001);
    const debuts: string[] = [];
    b.entrePages = (nom, debut) => void (nom === 'public_campuses' && debuts.push(String(debut)));
    expect(await creerCatalogue(BASE.url, BASE.cle).ecoles()).toHaveLength(1001);
    expect(debuts).toEqual(['0', '1000']);
  });
});

describe('lot 3b (ticket 316, V2) : zéro lien 503 dans /ecoles/, /recherche.json et /carte/ecoles.geojson', () => {
  it('sans preuve de lot : omet les références invérifiables, 0 appel stockage sur 2 puis 30 écoles, chiffre la perte sur le témoin sain', async () => {
    const statiqueAvecImages = await construire({ avecImages: true });
    // Sur le témoin sain T (enseigne 42) et l'école A (couverture 32 + logo 31), la construction statique citait ces médias.
    expect(statiqueAvecImages[RECHERCHE]).toContain(uuid(31));
    expect(statiqueAvecImages[RECHERCHE]).toContain(uuid(32));
    expect(statiqueAvecImages[RECHERCHE]).toContain(uuid(42));
    expect(statiqueAvecImages[POINTS]).toContain(uuid(42));

    for (const taille of [2, 30]) {
      if (taille > 2) {
        b.ecoles = Array.from({ length: taille }, (_, i) =>
          ecole(i + 1, 480000 + i, `École ${i + 1}`, i % 2 === 0 ? 'tt' : 'mo'),
        );
        b.enseignes = b.ecoles.map((e, i) => ({
          id: uuid(500 + i),
          campus_id: e.id,
          taken_at: null,
          storage_path: `releves/${uuid(500 + i)}.webp`,
        }));
        b.images = b.ecoles.flatMap((e, i) => [
          image(700 + i, 'cover', { campus_id: e.id }),
          image(900 + i, 'logo', { institution_id: e.institution_id }),
        ]);
        imagesManifeste = await snapshotImages();
      }
      for (const v of [LISTE, RECHERCHE, POINTS]) {
        b.lectures.length = 0;
        const r = await demander(v);
        expect(r.status, `${taille} ${v}`).toBe(200);
        const corps = await r.text();
        expect(corps, `${taille} ${v}`).not.toMatch(/\/(?:medias|photos)\//);
        expect(
          b.lectures.filter((l) => l.includes('storage')),
          `${taille} ${v}`,
        ).toEqual([]);
        // Un corps déjà dépourvu des références invérifiables et inchangé peut rester en 304.
        const etag = r.headers.get('ETag')!;
        expect((await demander(v, conditionnel(etag))).status, `${taille} ${v} 304`).toBe(304);
      }
    }
  });

  it('avec preuve fiable par lot : conserve les images prouvées et retire immédiatement couverture ou enseigne passée de "a" à "b" sans emprunt', async () => {
    const hashA = await empreinteDeSource('etag:"a"');
    const hashB = await empreinteDeSource('etag:"b"');
    const imagesAvecSource = await snapshotImages();
    for (const img of Object.values(imagesAvecSource)) {
      img.source = { plein: hashA };
    }
    const cat = creerCatalogue(BASE.url, BASE.cle);
    const ecoles = await cat.ecoles();
    const versionsLot = new Map<string, { version: string; source?: Readonly<SourceImage> }>();
    for (const [cle, img] of Object.entries(imagesAvecSource)) {
      versionsLot.set(`${cle}|${img.attendu}`, { version: img.version, source: { plein: hashA } });
    }
    const filtrer = () => {
      const verif = {
        fichiers: FICHIERS as unknown as ReadonlySet<string>,
        images: imagesAvecSource,
        versions: versionsLot,
        sourcesVerifiees: sourcesVerifieesParLot(versionsLot, imagesAvecSource),
      };
      return ecoles.map((e) => sansImagesAbsentes(e, verif));
    };

    // 1. État initial sain : couverture 32 et logo 31 sur A, enseigne 42 sur le témoin T sont conservés.
    const initiales = filtrer();
    expect(initiales.find((e) => e.id === uuid(1))!.medias?.couverture?.id).toBe(uuid(32));
    expect(initiales.find((e) => e.id === uuid(1))!.medias?.logo?.id).toBe(uuid(31));
    expect(initiales.find((e) => e.id === uuid(2))!.photo?.id).toBe(uuid(42));

    // 2. Couverture 32 passe de "a" à "b" (SQL inchangé) -> retirée de A sans emprunter son enseigne 41 ; témoin T garde 42.
    versionsLot.get(`medias/${uuid(32)}|${rattacheAuSite(uuid(1))}`)!.source = { plein: hashB };
    const apresCouv = filtrer();
    expect(apresCouv.find((e) => e.id === uuid(1))!.medias?.couverture).toBeNull();
    expect(apresCouv.find((e) => e.id === uuid(1))!.photo).toBeNull();
    expect(apresCouv.find((e) => e.id === uuid(2))!.photo?.id).toBe(uuid(42));

    // 3. Enseigne 42 du témoin passe de "a" à "b" (SQL inchangé) -> retirée du témoin ; logo 31 de A reste sain.
    versionsLot.get(`photos/${uuid(42)}|${rattacheAuSite(uuid(2))}`)!.source = { plein: hashB };
    const apresEns = filtrer();
    expect(apresEns.find((e) => e.id === uuid(2))!.photo).toBeNull();
    expect(apresEns.find((e) => e.id === uuid(1))!.medias?.logo?.id).toBe(uuid(31));
  });
});

describe('lot 3b (ticket 316) : le périmètre de la publication', () => {
  const retirer = () => void (campus(A).publiee = false);
  /** Les appels au registre : en dehors des pages d'école, aucun ne doit avoir lieu. */
  let appelsAuRegistre = 0;
  const envPerimetre = (perimetre: string | undefined, plus: object = {}) =>
    ({
      ...env('base'),
      PUBLICATION_PERIMETRE: perimetre,
      REGISTRE: {
        idFromName: () => 1,
        get: () => ({
          fetch: async () => {
            appelsAuRegistre += 1;
            return Response.json({ decision: 'construite', montre: [] });
          },
        }),
      },
      ...plus,
    }) as unknown as EnvPublication;
  const visiter = (
    perimetre: string | undefined,
    chemin: string,
    init?: RequestInit,
    plus?: object,
  ) =>
    worker.fetch(new Request(`https://ntanova.com${chemin}`, init), envPerimetre(perimetre, plus), {
      waitUntil: () => {},
    });
  beforeEach(() => {
    appelsAuRegistre = 0;
  });

  it.each([
    ['absent', undefined],
    ['inconnu', 'partout'],
    ['`fiches`', 'fiches'],
  ])(
    'réglage %s : accueil, villes, liste, recherche, carte, plan du site et llms.txt sont les fichiers construits, sans lire la base ni le registre',
    async (_, reglage) => {
      retirer();
      b.lectures.length = 0;
      // La construction cite encore l'école retirée : c'est la contrepartie acceptée de ce périmètre.
      expect(disque[RECHERCHE]).toContain(`-${A}/`);
      for (const v of SURFACES) {
        const r = await visiter(reglage, v);
        expect([r.status, r.headers.get('X-NTanova-Fiche')], v).toEqual([200, 'construite']);
        expect(await r.text(), v).toBe(disque[v]);
        const tete = await visiter(reglage, v, { method: 'HEAD' });
        expect([tete.status, await tete.text()], v).toEqual([200, '']);
        expect((await visiter(reglage, v, conditionnel('"fichier"'))).status, `${v} 304`).toBe(304);
      }
      expect(b.lectures).toEqual([]);
      expect(appelsAuRegistre).toBe(0);
    },
  );

  it('`fiches` : les autres écritures de ces adresses renvoient à la canonique, sans lire la base', async () => {
    for (const [ecriture, vers] of [
      ['/recherche%2ejson?v=2', '/recherche.json?v=2'],
      ['/carte%2fecoles.geojson', POINTS],
      ['/sitemap%2exml?v=2', '/sitemap.xml?v=2'],
      ['//llms.txt', LLMS],
      ['/ecoles/index.html?ou=Brazzaville', '/ecoles/?ou=Brazzaville'],
      ['//', ACCUEIL],
      ['/%76illes/?v=2', '/villes/?v=2'],
    ] as const) {
      const r = await visiter('fiches', ecriture);
      expect(
        [r.status, r.headers.get('Location'), r.headers.get('Cache-Control')],
        ecriture,
      ).toEqual([307, vers, 'no-store']);
    }
    expect(b.lectures).toEqual([]);
  });

  it('`tout` : l’école retirée sort aussitôt de la recherche, par une lecture de la base ; le réglage change bien le comportement', async () => {
    retirer();
    const r = await visiter('tout', RECHERCHE);
    expect(r.headers.get('X-NTanova-Fiche')).toBe('calculee');
    expect(await r.text()).not.toContain(`-${A}/`);
    expect(b.lectures.length).toBeGreaterThan(0);
  });

  it('base en panne : au périmètre `fiches`, ces vues répondent comme à la construction', async () => {
    b.coupee = '*';
    for (const v of SURFACES) {
      const r = await visiter('fiches', v);
      expect([r.status, await r.text()], v).toEqual([200, disque[v]]);
    }
    expect(b.lectures).toEqual([]);
  });

  describe('les lieux', () => {
    const TIE_TIE = '/ecoles/pointe-noire/tie-tie/';
    const ANCIENNE = 'congo/pointe-noire/tie-tie/ecole-1';
    beforeEach(async () => {
      const { pages, desEcoles, manifeste } = await construireLesLieux();
      lieuxConstruits = { ...manifeste, anciennes: { [ANCIENNE]: [A] } };
      for (const [c, corps] of Object.entries({ ...pages, ...desEcoles }))
        disque[`/ecoles/${c}/`] = corps;
      b.lectures.length = 0;
    });

    it('`fiches` : une page de lieu construite est son fichier, sans lecture, même quand une école qu’elle cite est retirée', async () => {
      retirer();
      expect(disque[TIE_TIE]).toContain(`ecole-1-${A}`);
      const r = await visiter('fiches', TIE_TIE);
      expect([r.status, r.headers.get('X-NTanova-Fiche'), await r.text()]).toEqual([
        200,
        'construite',
        disque[TIE_TIE],
      ]);
      expect((await visiter('fiches', TIE_TIE, conditionnel('"fichier"'))).status).toBe(304);
      // Les autres écritures du lieu renvoient à la canonique, paramètres compris ; une adresse inconnue est la page 404 du site.
      const autre = await visiter('fiches', `${TIE_TIE}index.html?v=2`);
      expect([autre.status, autre.headers.get('Location')]).toEqual([307, `${TIE_TIE}?v=2`]);
      expect((await visiter('fiches', '/ecoles/inconnu/')).status).toBe(404);
      expect(b.lectures).toEqual([]);
      expect(appelsAuRegistre).toBe(0);
    });

    it('`fiches` : l’adresse d’avant d’une école se juge par la base seule, sans calculer le lieu ; jamais son renvoi construit', async () => {
      const chemin = `/ecoles/${ANCIENNE}/`;
      expect(disque[chemin]).toContain(`ecole-1-${A}`);
      b.resolutions.push({
        kind: 'geographique',
        lookup_slug: 'ecole-1',
        address_path: ANCIENNE,
        target_number: A,
        target_slug: 'ecole-1',
      });
      const vers = await visiter('fiches', `${chemin}?depuis=qr`);
      expect([vers.status, vers.headers.get('Location')]).toEqual([
        307,
        `/ecoles/ecole-1-${A}/?depuis=qr`,
      ]);
      expect(b.lectures).toEqual(['public_campus_address_resolutions']);
      // Retirée : rien de l'école, ni 304 sur la copie construite.
      retirer();
      b.lectures.length = 0;
      for (const init of [{}, { method: 'HEAD' }, conditionnel('"fichier"')]) {
        const r = await visiter('fiches', chemin, init);
        expect([r.status, r.headers.get('Cache-Control'), r.headers.get('Location')]).toEqual([
          404,
          'no-store',
          null,
        ]);
        expect(await r.text()).not.toContain(String(A));
      }
      // Base muette : 503 neutre.
      b.coupee = '*';
      const panne = await visiter('fiches', chemin);
      expect([panne.status, panne.headers.get('Cache-Control')]).toEqual([503, 'no-store']);
      expect(await panne.text()).not.toContain(String(A));
    });

    it('`fiches` sans la liste des lieux construits : 503 neutre, sans lecture', async () => {
      lieuxConstruits = {};
      const r = await visiter('fiches', TIE_TIE);
      expect([r.status, r.headers.get('Cache-Control')]).toEqual([503, 'no-store']);
      expect(b.lectures).toEqual([]);
    });
  });

  it('`aucun` : tous les fichiers construits, jusqu’à une école retirée ; le manifeste reste privé, l’administration protégée', async () => {
    disque['/ecoles/ecole-1-482913/'] = '<html>Fiche construite de l’école A</html>';
    disque['/ecoles/482913/'] = '<html>Lien court construit</html>';
    disque[`/ecoles/pointe-noire/tie-tie/`] = '<html>Lieu construit</html>';
    retirer();
    b.lectures.length = 0;
    for (const chemin of [
      ...SURFACES,
      '/ecoles/ecole-1-482913/',
      '/ecoles/482913/',
      '/ecoles/pointe-noire/tie-tie/',
    ]) {
      const r = await visiter('aucun', chemin);
      expect([r.status, r.headers.get('X-NTanova-Fiche')], chemin).toEqual([200, 'construite']);
      expect(await r.text(), chemin).toBe(disque[chemin]);
    }
    expect((await visiter('aucun', '/ecoles/inconnu/')).status).toBe(404);
    expect(b.lectures).toEqual([]);
    expect(appelsAuRegistre).toBe(0);
    // Le manifeste ne sort jamais ; l'administration garde son secret.
    disque['/_publication.json'] = '{}';
    expect((await visiter('aucun', '/_publication.json')).status).toBe(404);
    expect((await visiter('aucun', '/_publication/etat')).status).toBe(404);
    const secret = { PUBLICATION_SECRET: 'secret-essai' };
    expect(
      (
        await visiter(
          'aucun',
          '/_publication/etat',
          { headers: { Authorization: 'Bearer faux' } },
          secret,
        )
      ).status,
    ).toBe(401);
    expect(
      (
        await visiter(
          'aucun',
          '/_publication/etat',
          { headers: { Authorization: 'Bearer secret-essai' } },
          secret,
        )
      ).status,
    ).toBe(200);
  });
});
