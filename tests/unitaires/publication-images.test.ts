// Lot 3b (ticket 316) : dans la publication ciblée, une image ou une page de photos construite ne sort que si la base la dit
// encore publique, pour la même fiche et dans la même version. Le Worker et ses vraies lectures (`fiche-ciblee`,
// `versions-images`), sur des vues publiques, un registre et un serveur de fichiers en mémoire. Écoles et images fictives.
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { imagesConstruites } from '../../outils/publication.mjs';
import * as ciblee from '../../src/infra/supabase/fiche-ciblee';
import {
  aUnePreuveDeSource,
  cleDImage,
  empreinteDeSource,
  imageDuFichier,
  validateurDeReponse,
} from '../../src/modele/image-servie';
import { couvertureDeLaFiche, vignetteDeLaCarte } from '../../src/modele/fiche-mince';
import type { EcolePubliee } from '../../src/modele/ports';
import { decisionDImage, demandeDe } from '../../src/modele/publication';
import {
  rattacheALaNouvelle,
  rattacheALEtablissement,
  rattacheAuSite,
} from '../../src/modele/rattachement-images';
import type { EnvPublication } from '../../src/publication/environnement';
import { sansImagesAbsentes } from '../../src/publication/images';
import type { Manifeste } from '../../src/publication/manifeste';
import worker from '../../src/publication/worker';

const courant = vi.hoisted(() => ({ manifeste: null as unknown }));
vi.mock('../../src/infra/index', () => ({
  obtenirLecturesDeFiche: () => import('../../src/infra/supabase/fiche-ciblee'),
}));
const rendu = vi.hoisted(() => ({
  galerie: null as
    | ((g: {
        numero: number;
        slug: string;
        nom: string;
        photos: readonly { id: string; legende: string | null }[];
      }) => string)
    | null,
  fiche: null as
    ((slug: string, numero: number, controles?: Map<string, boolean>) => string | null) | null,
}));
vi.mock('../../src/publication/rendu', () => ({
  base: () => ({ url: 'http://127.0.0.1:56421', cle: 'cle-essai' }),
  rendrePhotos: async (
    _env: unknown,
    _ctx: unknown,
    g: {
      numero: number;
      slug: string;
      nom: string;
      photos: readonly { id: string; legende: string | null }[];
    },
  ) =>
    rendu.galerie
      ? rendu.galerie(g)
      : `<html><title>Photos · ${g.nom}</title>${g.photos.map((p) => `<img src="/medias/${p.id}-vignette.webp" data-grande="/medias/${p.id}-grande.webp">${p.legende ?? ''}`).join('')}</html>`,
  rendreFicheALaVisite: async (
    _env: unknown,
    _ctx: unknown,
    slug: string,
    numero: number,
    controles?: Map<string, boolean>,
  ) =>
    rendu.fiche
      ? rendu.fiche(slug, numero, controles)
      : `<html><title>Fiche recalculée ${slug}-${numero}</title></html>`,
}));
vi.mock('../../src/ui/formulaires/ouverture', () => ({ formulairesOuverts: false }));
vi.mock('../../src/publication/registre', () => ({ RegistrePublication: class {} }));
vi.mock('../../src/publication/manifeste', () => ({
  CHEMIN_MANIFESTE: '/_publication.json',
  brancher: () => {},
  lireManifeste: async () => courant.manifeste,
}));

const uuid = (debut: string, n: number) => `${debut}-0000-4000-8000-${String(n).padStart(12, '0')}`;
const INSTITUTION = uuid('10000000', 1);
// A et B : deux sites d'un même établissement, donc un même logo. T : le témoin.
const SITES = { a: uuid('20000000', 1), b: uuid('20000000', 2), t: uuid('20000000', 3) };
const NUMEROS = { a: 482913, b: 731590, t: 564971 };
const LOGO = uuid('30000000', 1);
const PHOTOS_A = [1, 2, 3, 4, 5].map((n) => uuid('31000000', n));
const COUVERTURE_T = uuid('32000000', 1);
const ENSEIGNE_A = uuid('40000000', 1);
const NOUVELLE_A = uuid('50000000', 1);
const GALERIE_A = `/ecoles/ecole-a-${NUMEROS.a}/photos/`;
const FICHE_A = `/ecoles/ecole-a-${NUMEROS.a}/`;
const COURT_A = `/ecoles/${NUMEROS.a}/`;
const FICHE_T = `/ecoles/temoin-${NUMEROS.t}/`;
/** Les écritures que le serveur de fichiers renvoie à la page construite, en 307. */
const ecritures = (page: string) =>
  ['/index', '/index/', '.html', '/index/index', '/index/index.html'].map(
    (fin) => `${page.slice(0, -1)}${fin}`,
  );

const URLS = {
  enseigne: `/photos/${ENSEIGNE_A}.webp`,
  enseigneCarree: `/photos/vignettes/${ENSEIGNE_A}-carree.webp`,
  enseigneLarge: `/photos/vignettes/${ENSEIGNE_A}-large.webp`,
  photo: `/medias/${PHOTOS_A[0]}-vignette.webp`,
  photoGrande: `/medias/${PHOTOS_A[0]}-grande.webp`,
  nouvelle: `/medias/${NOUVELLE_A}-vignette.webp`,
  logo: `/medias/${LOGO}-logo.webp`,
  temoin: `/medias/${COUVERTURE_T}-couverture.webp`,
};
const DE_A = [
  URLS.enseigne,
  URLS.enseigneCarree,
  URLS.enseigneLarge,
  URLS.photo,
  URLS.photoGrande,
  URLS.nouvelle,
];

interface Media {
  id: string;
  campus_id: string | null;
  institution_id: string | null;
  kind: string;
  subject: string;
  caption: string | null;
  taken_at: string | null;
  storage_path: string;
  thumb_path: string | null;
  sort_order: number;
}
const media = (id: string, kind: string, o: Partial<Media> = {}): Media => ({
  id,
  campus_id: null,
  institution_id: null,
  kind,
  subject: 'batiment',
  caption: null,
  taken_at: null,
  storage_path: `ecoles/prive/${id}.webp`,
  thumb_path: null,
  sort_order: 0,
  ...o,
});

/** La base du moment : les vues publiques s'en déduisent comme dans les migrations. */
const U0 = '2026-12-13T10:00:00.000000+00:00';
const baseNeuve = () => ({
  coupee: false,
  stockageCoupe: false,
  objetsEnPanne: new Set<string>(),
  stockageEtags: new Map<string, string>(),
  stockageEntetes: new Map<string, Record<string, string>>(),
  lectures: [] as string[],
  campuses: [
    {
      id: SITES.a,
      institution_id: INSTITUTION,
      numero: NUMEROS.a,
      slug: 'ecole-a',
      nom: 'École A',
      updated_at: U0,
      publiee: true,
    },
    {
      id: SITES.b,
      institution_id: INSTITUTION,
      numero: NUMEROS.b,
      slug: 'ecole-b',
      nom: 'École A',
      updated_at: U0,
      publiee: true,
    },
    {
      id: SITES.t,
      institution_id: uuid('10000000', 2),
      numero: NUMEROS.t,
      slug: 'temoin',
      nom: 'Témoin',
      updated_at: U0,
      publiee: true,
    },
  ],
  medias: [
    media(LOGO, 'logo', { institution_id: INSTITUTION, subject: 'logo' }),
    ...PHOTOS_A.map((id, i) =>
      media(id, 'gallery', { campus_id: SITES.a, sort_order: i, caption: `Photo ${i + 1}` }),
    ),
    media(COUVERTURE_T, 'cover', { campus_id: SITES.t }),
  ],
  photos: [{ id: ENSEIGNE_A, campus_id: SITES.a, storage_path: 'releves/a.webp' }],
  nouvelles: [
    {
      id: NOUVELLE_A,
      campus_id: SITES.a,
      media_path: 'ecoles/prive/nouvelle.webp' as string | null,
      media_thumb_path: null,
    },
  ],
});
let b: ReturnType<typeof baseNeuve>;
const site = (cle: keyof typeof SITES) => b.campuses.find((c) => c.id === SITES[cle])!;

function vue(nom: string): Record<string, unknown>[] {
  const publie = (id: string | null) => b.campuses.some((c) => c.id === id && c.publiee);
  if (nom === 'public_campuses')
    return b.campuses
      .filter((c) => c.publiee)
      .map((c) => ({
        id: c.id,
        institution_id: c.institution_id,
        public_number: c.numero,
        slug: c.slug,
        institution_name: c.nom,
        updated_at: c.updated_at,
      }));
  if (nom === 'public_campus_media')
    return b.medias
      .filter((m) => (m.campus_id ? publie(m.campus_id) : publie(SITES.a) || publie(SITES.b)))
      .sort((x, y) => x.sort_order - y.sort_order) as unknown as Record<string, unknown>[];
  if (nom === 'public_campus_photos') return b.photos.filter((p) => publie(p.campus_id));
  if (nom === 'public_campus_posts') return b.nouvelles.filter((n) => publie(n.campus_id));
  // Aucun doublon fusionné dans ces écoles : le Worker y cherche une école retirée (ticket 316).
  if (nom === 'public_campus_redirects' || nom === 'public_campus_address_resolutions') return [];
  throw new Error(`Vue inattendue : ${nom}`);
}
const postgrest = async (adresse: string | URL | Request, init?: RequestInit) => {
  const u = new URL(String(adresse));
  b.lectures.push(`${init?.method ?? 'GET'} ${u.pathname}`);
  if (u.pathname.startsWith('/storage/v1/object/releves/')) {
    const chemin = u.pathname.slice('/storage/v1/object/releves/'.length);
    if (b.stockageCoupe || b.objetsEnPanne.has(chemin)) return new Response(null, { status: 503 });
    const entetes = b.stockageEntetes.get(chemin);
    if (entetes !== undefined) return new Response(null, { status: 200, headers: entetes });
    const etag = b.stockageEtags.get(chemin);
    if (!etag) return new Response(null, { status: 404 });
    return new Response(null, { status: 200, headers: { ETag: etag } });
  }
  if (b.coupee) return new Response('{}', { status: 503 });
  let lignes = vue(u.pathname.split('/').at(-1)!);
  for (const [champ, valeur] of u.searchParams)
    if (valeur.startsWith('eq.'))
      lignes = lignes.filter((l) => String(l[champ]) === valeur.slice(3));
    else if (valeur.startsWith('in.('))
      lignes = lignes.filter((l) => valeur.slice(4, -1).split(',').includes(String(l[champ])));
  return Response.json(lignes);
};

/** Ce qu'écrirait une construction faite maintenant. */
async function construire(
  sources?: Map<string, { plein?: string; mini?: string }>,
): Promise<Manifeste> {
  const ecoles = new Map<string, number[]>([
    [rattacheALEtablissement(INSTITUTION), [NUMEROS.a, NUMEROS.b]],
    ...Object.entries(SITES).flatMap(([c, id]): [string, number[]][] => [
      [rattacheAuSite(id), [NUMEROS[c as keyof typeof SITES]]],
      [rattacheALaNouvelle(id), [NUMEROS[c as keyof typeof SITES]]],
    ]),
  ]);
  const attendus: Record<string, string> = {
    [LOGO]: rattacheALEtablissement(INSTITUTION),
    [COUVERTURE_T]: rattacheAuSite(SITES.t),
    [NOUVELLE_A]: rattacheALaNouvelle(SITES.a),
  };
  const versions = new Map<string, { attendu: string; version: string }>();
  for (const url of Object.values(URLS).concat(
    b.medias
      .filter((m) => m.kind === 'gallery')
      .flatMap((m) => [`/medias/${m.id}-vignette.webp`, `/medias/${m.id}-grande.webp`]),
  )) {
    const i = imageDuFichier(url)!;
    const attendu = attendus[i.id] ?? rattacheAuSite(SITES.a);
    const version = await ciblee.lireVersionImage(
      { url: 'http://127.0.0.1:56421', cle: 'x' },
      i.dossier,
      i.id,
      attendu,
    );
    if (version) versions.set(url.slice(1), { attendu, version });
  }
  const galerie = await ciblee.lireGalerie({ url: 'http://127.0.0.1:56421', cle: 'x' }, NUMEROS.a);
  const chemins = [...versions.keys()].map((c) => `/${c}`);
  const avecPage = (galerie?.photos.length ?? 0) > 3;
  const imagesFicheA = [
    URLS.logo,
    URLS.enseigne,
    URLS.nouvelle,
    ...b.medias
      .filter((m) => m.kind === 'gallery' && m.campus_id === SITES.a)
      .flatMap((m) => [`/medias/${m.id}-vignette.webp`, `/medias/${m.id}-grande.webp`]),
  ].filter((c) => chemins.includes(c));
  b.lectures.length = 0;
  return {
    construitLe: '2026-12-13T10:00:00.000Z',
    jour: '2026-12-13',
    entetes: {},
    fichiers: new Set([...chemins, `/partage/ecoles/ecole-a-${NUMEROS.a}.png`]),
    ressources: new Set([
      `/partage/affiche/${NUMEROS.a}/`,
      `/partage/ecoles/ecole-a-${NUMEROS.a}.png`,
    ]),
    versions: { [String(NUMEROS.a)]: U0, [String(NUMEROS.b)]: U0, [String(NUMEROS.t)]: U0 },
    affichesLogo: { [String(NUMEROS.a)]: `medias/${LOGO}` },
    pages: {
      [FICHE_A]: {
        numero: NUMEROS.a,
        genre: 'fiche',
        renvoi: false,
        montre: [NUMEROS.a],
        images: imagesFicheA,
        partage: `/partage/ecoles/ecole-a-${NUMEROS.a}.png`,
        ...(avecPage ? { galerie: GALERIE_A } : {}),
      },
      [COURT_A]: {
        numero: NUMEROS.a,
        genre: 'lienCourt',
        renvoi: true,
        montre: [NUMEROS.a],
        partage: `/partage/ecoles/ecole-a-${NUMEROS.a}.png`,
      },
      ...(avecPage
        ? {
            [GALERIE_A]: { numero: NUMEROS.a, genre: 'photos', renvoi: false, montre: [NUMEROS.a] },
          }
        : {}),
    },
    ...(await imagesConstruites(chemins, avecPage ? [NUMEROS.a] : [], {
      versions,
      ecoles,
      galeries: new Map(galerie ? [[String(NUMEROS.a), galerie]] : []),
      ...(sources ? { sources } : {}),
    })),
  };
}

const retires = new Set<number>();
const lusDansLesFichiers: string[] = [];
/** Les fichiers du disque, dont le manifeste peut ne pas tout dire. */
let disque: Set<string>;
const env = {
  PUBLICATION_DROITS: 'base',
  PUBLICATION_PERIMETRE: 'tout',
  REGISTRE: {
    idFromName: () => 1,
    get: () => ({
      fetch: async (adresse: string, init?: RequestInit) => {
        const o = JSON.parse(String(init?.body)) as { numero: number; numeros: number[] };
        return Response.json({
          decision: adresse.endsWith('/images')
            ? decisionDImage(
                o.numeros.map((n) => ({ retiree: retires.has(n), retablieDepuis: false })),
              )
            : retires.has(o.numero)
              ? 'retiree'
              : 'construite',
          montre: [],
        });
      },
    }),
  },
  ASSETS: {
    fetch: async (entree: string | Request) => {
      const q = typeof entree === 'string' ? new Request(entree) : entree;
      const chemin = new URL(q.url).pathname;
      lusDansLesFichiers.push(`${q.method} ${chemin}`);
      // Comme Cloudflare (`auto-trailing-slash`) : la page existe, son autre écriture y renvoie.
      const page = chemin.replace(/(?:\/index\/index(?:\.html)?|\/index\/?|\.html)$/, '/');
      if (page !== chemin && disque.has(page)) {
        const vers = chemin.includes('/index/index') ? `${page}index` : page;
        return new Response(null, { status: 307, headers: { Location: vers } });
      }
      if (!disque.has(chemin))
        return new Response('<title>Page introuvable · NTanova</title>', { status: 404 });
      const headers = { 'Content-Type': 'image/webp', ETag: '"octets"' };
      if (q.headers.get('If-None-Match') === '"octets"')
        return new Response(null, { status: 304, headers });
      if (q.headers.get('Range'))
        return new Response('oct', {
          status: 206,
          headers: { ...headers, 'Content-Range': 'bytes 0-2/99' },
        });
      return new Response(q.method === 'HEAD' ? null : `octets de ${chemin}`, { headers });
    },
  },
} as unknown as EnvPublication;
const demander = (chemin: string, init?: RequestInit, droits = 'base') =>
  worker.fetch(
    new Request(`https://ntanova.com${chemin}`, init),
    { ...env, PUBLICATION_DROITS: droits },
    { waitUntil: () => {} },
  );
const statut = async (chemin: string) => (await demander(chemin)).status;
const statuts = (chemins: string[]) => Promise.all(chemins.map(statut));
const deployer = async (sources?: Map<string, { plein?: string; mini?: string }>) => {
  let effectives = sources;
  if (!effectives) {
    effectives = new Map();
    const etagDe = async (chemin: string) => {
      const etag = b.stockageEtags.get(chemin) ?? `"v1-${chemin}"`;
      b.stockageEtags.set(chemin, etag);
      return empreinteDeSource(`etag:${etag}`);
    };
    for (const m of b.medias)
      effectives.set(`medias/${m.id}`, { plein: await etagDe(m.storage_path) });
    for (const p of b.photos)
      effectives.set(`photos/${p.id}`, { plein: await etagDe(p.storage_path) });
    for (const n of b.nouvelles)
      if (n.media_path) effectives.set(`medias/${n.id}`, { plein: await etagDe(n.media_path) });
  }
  const m = await construire(effectives);
  courant.manifeste = m;
  disque = new Set([
    ...m.fichiers,
    ...Object.keys(m.pages),
    `/partage/affiche/${NUMEROS.a}/`,
    FICHE_A,
    COURT_A,
    FICHE_T,
  ]);
  return m;
};

/** Refus neutre, sous toutes les formes de la demande : ni octet, ni renvoi, ni 304, ni cache. */
async function refuse(chemin: string, attendu: 404 | 503) {
  lusDansLesFichiers.length = 0;
  const c = { 'If-None-Match': '"octets"' };
  const cFaible = { 'If-None-Match': 'W/"octets"' };
  for (const init of [
    {},
    { method: 'HEAD' },
    { headers: c },
    { headers: cFaible },
    { method: 'HEAD', headers: c },
    { method: 'HEAD', headers: cFaible },
    { headers: { Range: 'bytes=0-2' } },
  ])
    for (const ecriture of [
      chemin,
      `${chemin}?v=2`,
      chemin.replace('webp', '%77ebp'),
      chemin.replace('-', '%2d'),
    ]) {
      const r = await demander(ecriture, init);
      const nom = `${JSON.stringify(init)} ${ecriture}`;
      expect(r.status, nom).toBe(attendu);
      expect(r.headers.get('Cache-Control'), nom).toBe('no-store');
      for (const entete of ['Location', 'ETag', 'Content-Range'])
        expect(r.headers.get(entete), nom).toBeNull();
      expect(await r.text(), nom).not.toMatch(/octets|École A|482913|prive/);
    }
  expect(lusDansLesFichiers.filter((l) => l.startsWith('GET') && !l.includes('__'))).toEqual([]);
}

beforeEach(async () => {
  b = baseNeuve();
  retires.clear();
  vi.stubGlobal('fetch', postgrest);
  await deployer();
});
afterEach(() => vi.unstubAllGlobals());

describe('lot 3b (ticket 316) : les adresses des images', () => {
  it('toute adresse de /photos/ et /medias/ passe par le Worker, sous une seule écriture', () => {
    const reglage = readFileSync(
      join(import.meta.dirname, '../../wrangler.publication.jsonc'),
      'utf8',
    );
    for (const motif of ['"/photos/*"', '"/medias/*"']) expect(reglage).toContain(motif);
    for (const chemin of [URLS.photo, URLS.photo.replace('-', '%2d'), `/${URLS.photo}`])
      expect(demandeDe(chemin)).toEqual({ genre: 'image', canonique: URLS.photo });
    expect(imageDuFichier(URLS.enseigneCarree)).toEqual(imageDuFichier(URLS.enseigne));
    expect(cleDImage(imageDuFichier(URLS.logo)!)).toBe(`medias/${LOGO}`);
    for (const autre of ['/medias/vignettes/x.webp', '/medias/logo.webp', `${URLS.logo}/`])
      expect(imageDuFichier(autre), autre).toBeNull();
  });

  it('construction : un fichier ou une galerie qu’on ne saurait pas juger l’arrête ; aucun chemin privé au manifeste', async () => {
    const m = courant.manifeste as Manifeste;
    expect(JSON.stringify([m.images, m.galeries])).not.toMatch(/prive|releves/);
    expect(m.images![`medias/${LOGO}`]!.numeros).toEqual([NUMEROS.a, NUMEROS.b]);
    const releve = { versions: new Map(), ecoles: new Map(), galeries: new Map() };
    await expect(imagesConstruites([URLS.photo], [], releve)).rejects.toThrow('sans version');
    await expect(imagesConstruites([], [NUMEROS.a], releve)).rejects.toThrow('sans version');
    await expect(imagesConstruites(['/photos/x.txt'], [], undefined)).rejects.toThrow('x.txt');
  });
});

describe('lot 3b (ticket 316) : une image à la visite', () => {
  it('sert l’image autorisée : octets, HEAD, 304, partie et renvoi ; une lecture de la base', async () => {
    for (const chemin of Object.values(URLS)) {
      b.lectures.length = 0;
      const r = await demander(chemin);
      expect(await r.text()).toBe(`octets de ${chemin}`);
      expect([r.status, r.headers.get('Content-Type')]).toEqual([200, 'image/webp']);
      // 1 lecture SQL des droits + 1 HEAD de preuve forte sur le stockage.
      expect(b.lectures).toHaveLength(2);
    }
    const c = { headers: { 'If-None-Match': '"octets"' } };
    expect((await demander(URLS.photo, { method: 'HEAD' })).status).toBe(200);
    expect((await demander(URLS.photo, c)).status).toBe(304);
    expect((await demander(URLS.photo, { headers: { Range: 'bytes=0-2' } })).status).toBe(206);
    const renvoi = await demander(`${URLS.photo.replace('-', '%2d')}?v=1`);
    expect([renvoi.status, renvoi.headers.get('Location')]).toEqual([307, `${URLS.photo}?v=1`]);
  });

  it('école retirée : toutes ses images en 404 dès la visite suivante ; le logo partagé et le témoin restent', async () => {
    site('a').publiee = false;
    for (const chemin of DE_A) await refuse(chemin, 404);
    await refuse(GALERIE_A, 404);
    expect(await statuts([URLS.logo, URLS.temoin])).toEqual([200, 200]);
    // Le dernier site qui montrait le logo se retire à son tour.
    site('b').publiee = false;
    await refuse(URLS.logo, 404);
  });

  it('image retirée seule, sans que l’école change : elle seule se ferme', async () => {
    b.medias = b.medias.filter((m) => m.id !== PHOTOS_A[0]);
    for (const chemin of [URLS.photo, URLS.photoGrande]) await refuse(chemin, 404);
    b.photos = [];
    for (const chemin of [URLS.enseigne, URLS.enseigneCarree]) await refuse(chemin, 404);
    b.nouvelles[0]!.media_path = null;
    await refuse(URLS.nouvelle, 404);
    expect(await statuts([URLS.logo, `/medias/${PHOTOS_A[1]}-vignette.webp`])).toEqual([200, 200]);
  });

  it('remplacée sous le même identifiant : 503 jusqu’à la construction ; rattachée ailleurs : 404', async () => {
    b.medias.find((m) => m.id === PHOTOS_A[0])!.storage_path = 'ecoles/prive/neuve.webp';
    b.photos[0]!.storage_path = 'releves/neuve.webp';
    for (const chemin of [URLS.photo, URLS.photoGrande, URLS.enseigne]) await refuse(chemin, 503);
    await deployer();
    expect(await statuts([URLS.photo, URLS.enseigne])).toEqual([200, 200]);
    b.medias.find((m) => m.id === COUVERTURE_T)!.campus_id = SITES.b;
    await refuse(URLS.temoin, 404);
  });

  it('retrait puis rétablissement, registre encore en retard : tout revient, sauf la photo retirée ; la galerie se recalcule sans elle', async () => {
    retires.add(NUMEROS.a);
    expect(await statuts([...DE_A, GALERIE_A])).toEqual(Array(7).fill(200));
    b.medias = b.medias.filter((m) => m.id !== PHOTOS_A[0]);
    await refuse(URLS.photo, 404);
    const g = await demander(GALERIE_A, { headers: { 'If-None-Match': '"octets"' } });
    expect([g.status, g.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
    const html = await g.text();
    expect(html).not.toContain(PHOTOS_A[0]);
    expect(html).toContain(PHOTOS_A[1]);
    expect(await statuts([URLS.enseigne, `/medias/${PHOTOS_A[1]}-vignette.webp`])).toEqual([
      200, 200,
    ]);
  });

  it('base en panne : 503, ou 404 si le registre connaît déjà le retrait de toutes ses écoles ; puis retour', async () => {
    b.coupee = true;
    for (const chemin of [...DE_A, URLS.logo, GALERIE_A]) await refuse(chemin, 503);
    retires.add(NUMEROS.a);
    for (const chemin of [...DE_A, GALERIE_A]) await refuse(chemin, 404);
    await refuse(URLS.logo, 503);
    retires.clear();
    b.coupee = false;
    expect(await statuts([...DE_A, URLS.logo, GALERIE_A])).toEqual(Array(8).fill(200));
  });

  it('manifeste ancien ou partiel : 503 si le fichier existe, 404 sinon', async () => {
    const complet = courant.manifeste as Manifeste;
    const { images, galeries, ...ancien } = complet;
    expect([images, galeries]).not.toContain(undefined);
    for (const m of [
      ancien,
      { ...complet, images: {}, galeries: {} },
      { ...ancien, fichiers: new Set<string>(), pages: {} },
    ]) {
      courant.manifeste = m;
      for (const chemin of [...DE_A, URLS.logo, GALERIE_A]) await refuse(chemin, 503);
      expect(await statuts([`/medias/${uuid('99999999', 1)}-logo.webp`, '/medias/'])).toEqual([
        404, 404,
      ]);
    }
  });

  it('réglage `registre` : les retraits qu’il connaît, sans lire la base', async () => {
    retires.add(NUMEROS.a);
    b.lectures.length = 0;
    expect((await demander(URLS.photo, {}, 'registre')).status).toBe(404);
    expect((await demander(URLS.logo, {}, 'registre')).status).toBe(200);
    expect((await demander(GALERIE_A, {}, 'registre')).status).toBe(404);
    expect(b.lectures).toEqual([]);
  });
});

describe('lot 3b (ticket 316) : la page des photos', () => {
  it('se sert tant qu’elle montrerait la même chose, en deux lectures, même si l’école change par ailleurs', async () => {
    site('b').nom = 'Autre nom';
    b.medias.find((m) => m.id === LOGO)!.storage_path = 'ecoles/prive/logo-neuf.webp';
    expect(await statut(GALERIE_A)).toBe(200);
    // 2 lectures SQL (public_campuses + public_campus_media) + 5 HEAD stockage (les 5 photos de galerie).
    expect(b.lectures.filter((l) => !l.includes('/storage/'))).toHaveLength(2);
    expect(b.lectures.filter((l) => l.includes('/storage/'))).toHaveLength(5);
    const r = await demander(GALERIE_A.slice(0, -1));
    expect([r.status, r.headers.get('Location')]).toEqual([307, GALERIE_A]);
  });

  it.each<[string, () => void, (html: string) => void]>([
    [
      'photo retirée',
      () => void b.medias.splice(1, 1),
      (html) => {
        expect(html).not.toContain(PHOTOS_A[0]);
        expect(html).toContain(PHOTOS_A[1]);
      },
    ],
    [
      'photo ajoutée absente de la construction',
      () =>
        void b.medias.push(
          media(uuid('31000000', 9), 'gallery', { campus_id: SITES.a, sort_order: 9 }),
        ),
      (html) => {
        expect(html).not.toContain(uuid('31000000', 9));
        expect(html).toContain(PHOTOS_A[0]);
      },
    ],
    [
      'ordre',
      () => void (b.medias[1]!.sort_order = 8),
      (html) => expect(html.indexOf(PHOTOS_A[1]!)).toBeLessThan(html.indexOf(PHOTOS_A[0]!)),
    ],
    [
      'légende',
      () => void (b.medias[1]!.caption = 'Autre'),
      (html) => expect(html).toContain('Autre'),
    ],
    [
      'sujet',
      () => void (b.medias[1]!.subject = 'activite'),
      (html) => expect(html).toContain(PHOTOS_A[0]),
    ],
    [
      'date',
      () => void (b.medias[1]!.taken_at = '2026-12-01'),
      (html) => expect(html).toContain(PHOTOS_A[0]),
    ],
    [
      'octets remplacés sur une photo (4 valides restantes)',
      () => void (b.medias[1]!.storage_path = 'ecoles/prive/autre.webp'),
      (html) => {
        expect(html).not.toContain(PHOTOS_A[0]);
        expect(html).toContain(PHOTOS_A[1]);
      },
    ],
    [
      'nom de l’école',
      () => void (site('a').nom = 'École A bis'),
      (html) => expect(html).toContain('École A bis'),
    ],
  ])(
    '%s : recalculée sans lien cassé ni 304 périmé (GET et HEAD)',
    async (_, changer, verifier) => {
      changer();
      const r = await demander(GALERIE_A, { headers: { 'If-None-Match': '"octets"' } });
      expect([r.status, r.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
      const etag = r.headers.get('ETag')!;
      expect(etag).toBeTruthy();
      expect(etag).not.toBe('"octets"');
      const html = await r.text();
      verifier(html);
      const head = await demander(GALERIE_A, {
        method: 'HEAD',
        headers: { 'If-None-Match': '"octets"' },
      });
      expect([head.status, head.headers.get('ETag'), await head.text()]).toEqual([200, etag, '']);
      expect((await demander(GALERIE_A, { headers: { 'If-None-Match': etag } })).status).toBe(304);
      await deployer();
      expect((await demander(GALERIE_A)).headers.get('X-NTanova-Fiche')).toBe('construite');
    },
  );

  it('une panne isolée laisse quatre photos accessibles, puis la galerie complète revient sans reconstruction', async () => {
    const chemin = (id: string) => b.medias.find((m) => m.id === id)!.storage_path;
    b.objetsEnPanne.add(chemin(PHOTOS_A[0]!));
    const headers = { 'If-None-Match': '"octets"' };
    const r = await demander(GALERIE_A, { headers });
    expect(r.status).toBe(200);
    expect(b.lectures.filter((l) => l.startsWith('HEAD '))).toHaveLength(5);
    const html = await r.text();
    expect(PHOTOS_A.filter((id) => html.includes(id))).toEqual(PHOTOS_A.slice(1));
    expect((await demander(GALERIE_A, { method: 'HEAD', headers })).status).toBe(200);

    b.objetsEnPanne.add(chemin(PHOTOS_A[4]!));
    await refuse(GALERIE_A, 503);
    b.objetsEnPanne.clear();
    const retour = await demander(GALERIE_A, {
      headers: { 'If-None-Match': r.headers.get('ETag')! },
    });
    expect([retour.status, retour.headers.get('X-NTanova-Fiche')]).toEqual([200, 'construite']);
  });

  it('adresse renommée : ancien /photos/ en 404 neutre, nouvelle adresse calculée en 200', async () => {
    site('a').slug = 'ecole-a-bis';
    await refuse(GALERIE_A, 404);
    const neuve = await demander(`/ecoles/ecole-a-bis-${NUMEROS.a}/photos/`);
    expect([neuve.status, neuve.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
  });

  it('galerie avec trop peu de photos servables (octets remplacés sur 2 photos sur 5) : 503 neutre sans 304', async () => {
    b.medias.find((m) => m.id === PHOTOS_A[0])!.storage_path = 'ecoles/prive/neuve-1.webp';
    b.medias.find((m) => m.id === PHOTOS_A[1])!.storage_path = 'ecoles/prive/neuve-2.webp';
    await refuse(GALERIE_A, 503);
  });

  it('plus assez de photos pour une page : 404', async () => {
    b.medias = b.medias.filter((m) => ![PHOTOS_A[0], PHOTOS_A[1]].includes(m.id));
    await refuse(GALERIE_A, 404);
  });

  it('retour à une ancienne construction, contrôle actif : ni la photo retirée ni l’ancienne page ne reviennent', async () => {
    const ancienne = courant.manifeste as Manifeste;
    const disqueAncien = disque;
    b.medias = b.medias.filter((m) => m.id !== PHOTOS_A[0]);
    await deployer();
    expect(await statut(GALERIE_A)).toBe(200);
    courant.manifeste = ancienne;
    disque = disqueAncien;
    await refuse(URLS.photo, 404);
    const r = await demander(GALERIE_A, { headers: { 'If-None-Match': '"octets"' } });
    expect([r.status, r.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
    expect(await r.text()).not.toContain(PHOTOS_A[0]);
    expect(await statuts([URLS.enseigne, URLS.logo, URLS.temoin])).toEqual([200, 200, 200]);
  });
});

describe('lot 3b (ticket 316) : /index, /index/index et .html ne contournent pas le contrôle', () => {
  const DE_L_ECOLE = [FICHE_A, COURT_A, GALERIE_A];
  /** Autorisée : le renvoi à l'adresse canonique, paramètres gardés, sans cache. */
  async function renvoie(page: string) {
    for (const chemin of ecritures(page))
      for (const init of [{}, { method: 'HEAD' }, { headers: { Range: 'bytes=0-2' } }]) {
        const r = await demander(`${chemin}?v=2`, init);
        expect(
          [r.status, r.headers.get('Location'), r.headers.get('Cache-Control')],
          chemin,
        ).toEqual([307, `${page}?v=2`, 'no-store']);
      }
  }

  it('école retirée : 404 dès le premier saut, comme un numéro inconnu ; le témoin garde ses renvois', async () => {
    site('a').publiee = false;
    const inconnues = ['/ecoles/inconnue-999999/', '/ecoles/999999/', '/ecoles/x-999999/photos/'];
    for (const page of [...DE_L_ECOLE, ...inconnues])
      for (const chemin of ecritures(page)) await refuse(chemin, 404);
    await renvoie(FICHE_T);
    site('a').publiee = true;
    for (const page of DE_L_ECOLE) await renvoie(page);
  });

  it('galerie indisponible (<= 3 photos servables sur 5) : 503 dès le premier saut ; la fiche et son lien court renvoient encore', async () => {
    b.medias.find((m) => m.id === PHOTOS_A[0])!.storage_path = 'ecoles/prive/neuve-1.webp';
    b.medias.find((m) => m.id === PHOTOS_A[1])!.storage_path = 'ecoles/prive/neuve-2.webp';
    for (const chemin of ecritures(GALERIE_A)) await refuse(chemin, 503);
    for (const page of [FICHE_A, COURT_A]) await renvoie(page);
  });

  it('base en panne : 503 dès le premier saut, puis retour', async () => {
    b.coupee = true;
    for (const page of DE_L_ECOLE) for (const chemin of ecritures(page)) await refuse(chemin, 503);
    b.coupee = false;
    for (const page of DE_L_ECOLE) await renvoie(page);
  });
});

describe('lot 3b (ticket 316) : médias remplacés, écrasés au même chemin, emprunt interdit et cohérence', () => {
  const etagInitial = async (chemin: string) => {
    const v = `etag:"v1-${chemin}"`;
    b.stockageEtags.set(chemin, `"v1-${chemin}"`);
    return empreinteDeSource(v);
  };

  async function deployerAvecSources() {
    const sources = new Map<string, { plein?: string; mini?: string }>();
    for (const m of b.medias) {
      sources.set(`medias/${m.id}`, { plein: await etagInitial(m.storage_path) });
    }
    for (const p of b.photos) {
      sources.set(`photos/${p.id}`, { plein: await etagInitial(p.storage_path) });
    }
    for (const n of b.nouvelles) {
      if (n.media_path) sources.set(`medias/${n.id}`, { plein: await etagInitial(n.media_path) });
    }
    return deployer(sources);
  }

  it('écrasement au même storage_path dans Storage : direct 503, fiche/galerie recalculées, affiche 503, panne Storage 503 et retour', async () => {
    await deployerAvecSources();
    expect(await statuts([URLS.enseigne, URLS.photo, URLS.logo, FICHE_A, GALERIE_A])).toEqual([
      200, 200, 200, 200, 200,
    ]);
    expect((await demander(`/partage/affiche/${NUMEROS.a}/`)).status).toBe(200);

    // 1. Écrasement des octets de la 1re photo de galerie au même storage_path (sans changer la ligne SQL).
    const cheminPhoto0 = b.medias.find((m) => m.id === PHOTOS_A[0])!.storage_path;
    b.stockageEtags.set(cheminPhoto0, '"v2-ecrase"');
    for (const u of [URLS.photo, URLS.photoGrande]) await refuse(u, 503);

    // Fiche recalculée immédiatement, jamais 304 sur ancien ETag fort ou faible.
    for (const inm of ['"octets"', 'W/"octets"']) {
      const f = await demander(FICHE_A, { headers: { 'If-None-Match': inm } });
      expect([f.status, f.headers.get('X-NTanova-Fiche')], inm).toEqual([200, 'calculee']);
      expect(f.headers.get('ETag')).not.toBe('"octets"');
    }

    // Galerie recalculée sans la photo écrasée (4 photos valides restantes > 3).
    const g = await demander(GALERIE_A, { headers: { 'If-None-Match': 'W/"octets"' } });
    expect([g.status, g.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
    const htmlG = await g.text();
    expect(htmlG).not.toContain(PHOTOS_A[0]);
    expect(htmlG).toContain(PHOTOS_A[1]);

    // 2. Écrasement d'une 2e photo de galerie -> <= 3 valides -> galerie 503 neutre.
    const cheminPhoto1 = b.medias.find((m) => m.id === PHOTOS_A[1])!.storage_path;
    b.stockageEtags.set(cheminPhoto1, '"v2-ecrase-2"');
    await refuse(GALERIE_A, 503);

    // 3. Écrasement du logo au même storage_path (campuses.updated_at inchangé) -> affiche 503 + direct 503.
    const cheminLogo = b.medias.find((m) => m.id === LOGO)!.storage_path;
    b.stockageEtags.set(cheminLogo, '"v2-logo-ecrase"');
    await refuse(URLS.logo, 503);
    await refuse(`/partage/affiche/${NUMEROS.a}/`, 503);

    // 4. Écrasement de l'enseigne au même storage_path -> direct 503.
    b.stockageEtags.set(b.photos[0]!.storage_path, '"v2-enseigne"');
    for (const u of [URLS.enseigne, URLS.enseigneCarree, URLS.enseigneLarge]) await refuse(u, 503);

    // 5. Panne Storage : refus 503 (ou 404 si retirée au registre), puis retour après rétablissement et reconstruction.
    b.stockageCoupe = true;
    await refuse(URLS.temoin, 503);
    retires.add(NUMEROS.t);
    await refuse(URLS.temoin, 404);
    retires.clear();
    b.stockageCoupe = false;
    expect(await statut(URLS.temoin)).toBe(200);

    await deployerAvecSources();
    expect(
      await statuts([
        URLS.enseigne,
        URLS.photo,
        URLS.logo,
        FICHE_A,
        GALERIE_A,
        `/partage/affiche/${NUMEROS.a}/`,
      ]),
    ).toEqual([200, 200, 200, 200, 200, 200]);
  });

  it('changement de kind (cover <-> gallery) au même storage_path change la version et ferme l’ancienne variante en 503', async () => {
    b.medias.find((m) => m.id === COUVERTURE_T)!.kind = 'gallery';
    await refuse(URLS.temoin, 503);
  });

  it('variante -grande.webp absente : la photo est exclue de la galerie (jamais de lien cassé)', async () => {
    const m = courant.manifeste as Manifeste;
    courant.manifeste = {
      ...m,
      fichiers: new Set([...m.fichiers].filter((f) => f !== URLS.photoGrande)),
    };
    const g = await demander(GALERIE_A, { headers: { 'If-None-Match': '"octets"' } });
    expect([g.status, g.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
    const html = await g.text();
    expect(html).not.toContain(PHOTOS_A[0]);
    expect(html).toContain(PHOTOS_A[1]);
  });

  it('fiche, lien court et affiche réagissent aux changements de médias sans 304 périmé', async () => {
    expect((await demander(FICHE_A)).headers.get('X-NTanova-Fiche')).toBe('construite');
    expect((await demander(COURT_A)).status).toBe(200);
    expect((await demander(`/partage/affiche/${NUMEROS.a}/`)).status).toBe(200);

    // Ajout d'une couverture (absente de la construction) alors que la fiche construite montrait l'enseigne : recalcul !
    b.medias.push(media(uuid('32000000', 9), 'cover', { campus_id: SITES.a }));
    const fCouv = await demander(FICHE_A, { headers: { 'If-None-Match': '"octets"' } });
    expect([fCouv.status, fCouv.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
    b.medias.pop();
    expect((await demander(FICHE_A)).headers.get('X-NTanova-Fiche')).toBe('construite');

    // Retrait du logo sans toucher updated_at : fiche recalculée et affiche en 503 neutre.
    const logoLigne = b.medias.shift()!;
    const fLogo = await demander(FICHE_A, { headers: { 'If-None-Match': '"octets"' } });
    expect([fLogo.status, fLogo.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
    await refuse(`/partage/affiche/${NUMEROS.a}/`, 503);
    b.medias.unshift(logoLigne);
    expect((await demander(`/partage/affiche/${NUMEROS.a}/`)).status).toBe(200);

    // Changement d'updated_at -> og:image /partage/ecoles/<slug>-<n>.png périmé : fiche recalculée et lien court renvoie en 307.
    site('a').updated_at = '2026-12-14T12:00:00.000000+00:00';
    const fPartage = await demander(FICHE_A, { headers: { 'If-None-Match': '"octets"' } });
    expect([fPartage.status, fPartage.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
    const court = await demander(COURT_A, { headers: { 'If-None-Match': '"octets"' } });
    expect([
      court.status,
      court.headers.get('Location'),
      court.headers.get('Cache-Control'),
    ]).toEqual([307, FICHE_A, 'no-store']);
    await refuse(`/partage/ecoles/ecole-a-${NUMEROS.a}.png`, 503);
    await refuse(`/partage/affiche/${NUMEROS.a}/`, 503);
  });

  it('sansImagesAbsentes : zéro emprunt de l’enseigne si la couverture choisie est absente ou remplacée, et variante partielle exclue', async () => {
    const idCouv = uuid('32000000', 88);
    const idPhoto = uuid('31000000', 88);
    const ecole = {
      id: SITES.a,
      institutionId: INSTITUTION,
      numero: String(NUMEROS.a),
      slug: 'ecole-a',
      nom: 'École A',
      etiquette: null,
      divisionId: 'tt',
      arrondissement: 'tie-tie',
      adresse: ['congo', 'pointe-noire', 'tie-tie'],
      divisionNoms: ['Congo', 'Pointe-Noire', 'Tié-Tié'],
      quartier: null,
      typeEcole: 'privee',
      niveaux: [],
      programme: null,
      photo: { id: ENSEIGNE_A, priseLe: null },
      medias: {
        logo: null,
        couverture: { id: idCouv, sujet: 'batiment', legende: null, priseLe: null },
        galerie: [{ id: idPhoto, sujet: 'batiment', legende: null, priseLe: null }],
      },
    } as unknown as EcolePubliee;
    const attenduSite = rattacheAuSite(SITES.a);
    const fichiers = new Set([
      URLS.enseigne,
      URLS.enseigneCarree,
      URLS.enseigneLarge,
      `/medias/${idPhoto}-vignette.webp`,
      // `-grande.webp` volontairement absente et couverture volontairement absente.
    ]);
    const preuveEns = await empreinteDeSource('etag:"v-ens"');
    const preuveGal = await empreinteDeSource('etag:"v-gal"');
    const images = {
      [`photos/${ENSEIGNE_A}`]: {
        numeros: [NUMEROS.a],
        attendu: attenduSite,
        version: 'v-ens',
        source: { plein: preuveEns },
      },
      [`medias/${idPhoto}`]: {
        numeros: [NUMEROS.a],
        attendu: attenduSite,
        version: 'v-gal',
        source: { plein: preuveGal },
      },
    };
    const versions = new Map([
      [`photos/${ENSEIGNE_A}|${attenduSite}`, { version: 'v-ens' }],
      [`medias/${idPhoto}|${attenduSite}`, { version: 'v-gal' }],
      [`medias/${idCouv}|${attenduSite}`, { version: 'v-couv-neuve' }],
    ]);
    const sourcesVerifiees = new Set([`photos/${ENSEIGNE_A}`, `medias/${idPhoto}`]);

    const filtree = sansImagesAbsentes(ecole, { fichiers, images, versions, sourcesVerifiees });
    // Couverture absente -> jamais d'emprunt de l'enseigne !
    expect(filtree.medias?.couverture).toBeNull();
    expect(filtree.photo).toBeNull();
    expect(couvertureDeLaFiche(filtree)).toBeNull();
    expect(vignetteDeLaCarte(filtree)).toBeNull();
    // Variante -grande absente -> exclue de la galerie !
    expect(filtree.medias?.galerie).toEqual([]);

    // Couverture retirée en base (medias.couverture = null) -> l'enseigne construite et vérifiée redevient légitime.
    const sansCouvEnBase: EcolePubliee = {
      ...ecole,
      medias: { ...ecole.medias!, couverture: null },
    };
    const filtreeEnseigne = sansImagesAbsentes(sansCouvEnBase, {
      fichiers,
      images,
      versions,
      sourcesVerifiees,
    });
    expect(filtreeEnseigne.photo?.id).toBe(ENSEIGNE_A);
    expect(couvertureDeLaFiche(filtreeEnseigne)?.genre).toBe('enseigne');
    expect(vignetteDeLaCarte(filtreeEnseigne)?.carree).toBe(URLS.enseigneCarree);

    // Sans source vérifiée (ex. vue sans preuve de lot ou image sans ETag fort) -> échec fermé : omise !
    const sansPreuve = sansImagesAbsentes(sansCouvEnBase, {
      fichiers,
      images,
      versions,
      sourcesVerifiees: new Set(),
    });
    expect(sansPreuve.photo).toBeNull();

    // Manifeste sans `images` -> échec fermé : aucune image annoncée.
    const echecFerme = sansImagesAbsentes(sansCouvEnBase, {
      fichiers,
      images: undefined,
      versions,
      sourcesVerifiees,
    });
    expect(echecFerme.photo).toBeNull();
    expect(echecFerme.medias?.galerie).toEqual([]);
  });
});

describe('lot 3b (ticket 316, V2) : preuve forte d’identité des octets obligatoire', () => {
  it('validateurDeReponse : seul un ETag fort est accepté ; absent, faible, date seule ou date+taille sont refusés', () => {
    expect(validateurDeReponse(new Headers({ ETag: '"a"' }))).toBe('etag:"a"');
    expect(validateurDeReponse(new Headers({ ETag: '"v1-abc.webp"' }))).toBe('etag:"v1-abc.webp"');
    for (const [cas, h] of [
      ['aucun en-tête', {}],
      ['ETag faible W/', { ETag: 'W/"a"' }],
      ['ETag faible w/', { ETag: 'w/"a"' }],
      ['ETag vide', { ETag: '""' }],
      ['ETag non quoté', { ETag: 'abc' }],
      ['Last-Modified seule', { 'Last-Modified': 'Mon, 14 Dec 2026 00:00:00 GMT' }],
      [
        'Last-Modified + Content-Length identiques',
        { 'Last-Modified': 'Mon, 14 Dec 2026 00:00:00 GMT', 'Content-Length': '128' },
      ],
      [
        'ETag faible + Last-Modified + Content-Length',
        {
          ETag: 'W/"a"',
          'Last-Modified': 'Mon, 14 Dec 2026 00:00:00 GMT',
          'Content-Length': '128',
        },
      ],
    ] as [string, Record<string, string>][]) {
      expect(validateurDeReponse(new Headers(h)), cas).toBeNull();
    }
    expect(aUnePreuveDeSource(undefined)).toBe(false);
    expect(aUnePreuveDeSource({})).toBe(false);
    expect(aUnePreuveDeSource({ plein: 'invalide' })).toBe(false);
    expect(aUnePreuveDeSource({ plein: '0123456789abcdef01234567' })).toBe(true);
  });

  it('sonde V1/V2 : sans preuve de source au manifeste, GET/HEAD/If-None-Match/Range refusent en 503 no-store sur /medias/ et /photos/', async () => {
    const pMedia = b.medias.find((x) => x.id === PHOTOS_A[0])!.storage_path;
    const pPhoto = b.photos[0]!.storage_path;
    for (const preuve of [false, true]) {
      await deployer(
        preuve
          ? new Map([
              [`medias/${PHOTOS_A[0]}`, { plein: await empreinteDeSource('etag:"avant"') }],
              [`photos/${ENSEIGNE_A}`, { plein: await empreinteDeSource('etag:"avant"') }],
            ])
          : new Map(),
      );
      b.stockageEtags.set(pMedia, '"apres"');
      b.stockageEtags.set(pPhoto, '"apres"');
      for (const cible of [URLS.photo, URLS.enseigne, URLS.enseigneCarree]) {
        const statuts: number[] = [];
        for (const init of [
          {},
          { method: 'HEAD' },
          { headers: { 'If-None-Match': '"octets"' } },
          { headers: { 'If-None-Match': 'W/"octets"' } },
          { headers: { Range: 'bytes=0-2' } },
        ]) {
          const r = await demander(cible, init);
          statuts.push(r.status);
          expect(r.headers.get('Cache-Control'), cible).toBe('no-store');
          expect(r.headers.get('ETag'), cible).toBeNull();
          expect(r.headers.get('Content-Range'), cible).toBeNull();
        }
        expect(statuts, `preuve=${String(preuve)} ${cible}`).toEqual([503, 503, 503, 503, 503]);
      }
    }
  });

  it('validateurs faibles ou incomplets au stockage à la visite (absent, ETag faible, date seule, date+taille) : 503 no-store ; témoin fort reste 200/304/206', async () => {
    const cheminLogo = b.medias.find((x) => x.id === LOGO)!.storage_path;
    const cheminEns = b.photos[0]!.storage_path;
    for (const [cas, headers] of [
      ['sans ETag ni Last-Modified', {}],
      ['ETag faible', { ETag: 'W/"v1"' }],
      ['date seule', { 'Last-Modified': 'Mon, 14 Dec 2026 00:00:00 GMT' }],
      [
        'date et taille identiques',
        { 'Last-Modified': 'Mon, 14 Dec 2026 00:00:00 GMT', 'Content-Length': '99' },
      ],
    ] as [string, Record<string, string>][]) {
      b.stockageEntetes.set(cheminLogo, headers);
      b.stockageEntetes.set(cheminEns, headers);
      for (const u of [URLS.logo, URLS.enseigne, URLS.enseigneCarree]) await refuse(u, 503);
      await refuse(`/partage/affiche/${NUMEROS.a}/`, 503);
      // Le témoin inchangé avec preuve forte reste servi normalement (GET, HEAD, 304, Range 206).
      expect((await demander(URLS.temoin)).status, cas).toBe(200);
      expect((await demander(URLS.temoin, { method: 'HEAD' })).status, cas).toBe(200);
      expect(
        (await demander(URLS.temoin, { headers: { 'If-None-Match': '"octets"' } })).status,
        cas,
      ).toBe(304);
      expect((await demander(URLS.temoin, { headers: { Range: 'bytes=0-2' } })).status, cas).toBe(
        206,
      );
    }
    b.stockageEntetes.clear();
  });

  it('ancien manifeste sans source : 503 no-store sur /medias/, /photos/, affiche et galerie ; fiche recalculée sans 304 ; retrait reste 404', async () => {
    const ancien = await deployer(new Map());
    delete ancien.affichesLogo;
    for (const page of Object.values(ancien.pages)) {
      delete page.images;
      delete page.partage;
      delete page.galerie;
    }
    for (const u of [
      URLS.logo,
      URLS.enseigne,
      URLS.photo,
      URLS.temoin,
      `/partage/affiche/${NUMEROS.a}/`,
    ])
      await refuse(u, 503);
    await refuse(GALERIE_A, 503);
    const f = await demander(FICHE_A, { headers: { 'If-None-Match': '"octets"' } });
    expect([f.status, f.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
    // Un retrait réel reste 404 (droits en vigueur avant la preuve).
    b.medias = b.medias.filter((m) => m.id !== COUVERTURE_T);
    await refuse(URLS.temoin, 404);
    site('a').publiee = false;
    await refuse(`/partage/affiche/${NUMEROS.a}/`, 404);
  });

  it('recalcul de fiche à la visite : transmet le mémo des contrôles stockage déjà faits (évite le doublement des HEAD)', async () => {
    let recu: Map<string, boolean> | undefined;
    rendu.fiche = (slug, numero, controles) => {
      recu = controles;
      return `<html><title>Recalculée ${slug}-${numero}</title></html>`;
    };
    try {
      const cheminPhoto0 = b.medias.find((x) => x.id === PHOTOS_A[0])!.storage_path;
      b.stockageEtags.set(cheminPhoto0, '"v2-ecrase"');
      b.lectures.length = 0;
      const r = await demander(FICHE_A, { headers: { 'If-None-Match': '"octets"' } });
      expect([r.status, r.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
      expect(recu).toBeInstanceOf(Map);
      expect(recu!.size).toBeGreaterThan(0);
      expect(
        [...recu!.entries()].some(
          ([k, v]) => k.startsWith(`medias/${PHOTOS_A[0]}|`) && v === false,
        ),
      ).toBe(true);
      expect(
        [...recu!.entries()].some(([k, v]) => k.startsWith(`medias/${LOGO}|`) && v === true),
      ).toBe(true);
    } finally {
      rendu.fiche = null;
    }
  });
});
