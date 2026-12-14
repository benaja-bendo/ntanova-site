// Lot 3b (ticket 316) : dans la publication ciblée, une image ou une page de photos construite ne sort que si la base la dit
// encore publique, pour la même fiche et dans la même version. Le Worker et ses vraies lectures (`fiche-ciblee`,
// `versions-images`), sur des vues publiques, un registre et un serveur de fichiers en mémoire. Écoles et images fictives.
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { imagesConstruites } from '../../outils/publication.mjs';
import * as ciblee from '../../src/infra/supabase/fiche-ciblee';
import { cleDImage, imageDuFichier } from '../../src/modele/image-servie';
import { decisionDImage, demandeDe } from '../../src/modele/publication';
import {
  rattacheALaNouvelle,
  rattacheALEtablissement,
  rattacheAuSite,
} from '../../src/modele/rattachement-images';
import type { EnvPublication } from '../../src/publication/environnement';
import type { Manifeste } from '../../src/publication/manifeste';
import worker from '../../src/publication/worker';

const courant = vi.hoisted(() => ({ manifeste: null as unknown }));
vi.mock('../../src/infra/index', () => ({
  obtenirLecturesDeFiche: () => import('../../src/infra/supabase/fiche-ciblee'),
}));
vi.mock('../../src/publication/rendu', () => ({
  base: () => ({ url: 'http://127.0.0.1:56421', cle: 'cle-essai' }),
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
const baseNeuve = () => ({
  coupee: false,
  lectures: [] as string[],
  campuses: [
    { id: SITES.a, numero: NUMEROS.a, slug: 'ecole-a', nom: 'École A', publiee: true },
    { id: SITES.b, numero: NUMEROS.b, slug: 'ecole-b', nom: 'École A', publiee: true },
    { id: SITES.t, numero: NUMEROS.t, slug: 'temoin', nom: 'Témoin', publiee: true },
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
        public_number: c.numero,
        slug: c.slug,
        institution_name: c.nom,
      }));
  if (nom === 'public_campus_media')
    return b.medias
      .filter((m) => (m.campus_id ? publie(m.campus_id) : publie(SITES.a) || publie(SITES.b)))
      .sort((x, y) => x.sort_order - y.sort_order) as unknown as Record<string, unknown>[];
  if (nom === 'public_campus_photos') return b.photos.filter((p) => publie(p.campus_id));
  if (nom === 'public_campus_posts') return b.nouvelles.filter((n) => publie(n.campus_id));
  // Aucun doublon fusionné dans ces écoles : le Worker y cherche une école retirée (ticket 316).
  if (nom === 'public_campus_redirects') return [];
  throw new Error(`Vue inattendue : ${nom}`);
}
const postgrest = async (adresse: string | URL | Request) => {
  const u = new URL(String(adresse));
  b.lectures.push(u.pathname);
  if (b.coupee) return new Response('{}', { status: 503 });
  let lignes = vue(u.pathname.split('/').at(-1)!);
  for (const [champ, valeur] of u.searchParams)
    if (valeur.startsWith('eq.'))
      lignes = lignes.filter((l) => String(l[champ]) === valeur.slice(3));
  return Response.json(lignes);
};

/** Ce qu'écrirait une construction faite maintenant. */
async function construire(): Promise<Manifeste> {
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
    b.medias.filter((m) => m.kind === 'gallery').map((m) => `/medias/${m.id}-vignette.webp`),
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
  b.lectures.length = 0;
  return {
    construitLe: '2026-12-13T10:00:00.000Z',
    jour: '2026-12-13',
    entetes: {},
    fichiers: new Set(chemins),
    pages: avecPage
      ? { [GALERIE_A]: { numero: NUMEROS.a, genre: 'photos', renvoi: false, montre: [NUMEROS.a] } }
      : {},
    ...(await imagesConstruites(chemins, avecPage ? [NUMEROS.a] : [], {
      versions,
      ecoles,
      galeries: new Map(galerie ? [[String(NUMEROS.a), galerie]] : []),
    })),
  };
}

const retires = new Set<number>();
const lusDansLesFichiers: string[] = [];
/** Les fichiers du disque, dont le manifeste peut ne pas tout dire. */
let disque: Set<string>;
const env = {
  PUBLICATION_DROITS: 'base',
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
const deployer = async () => {
  const m = await construire();
  courant.manifeste = m;
  disque = new Set([...m.fichiers, ...Object.keys(m.pages), FICHE_A, COURT_A, FICHE_T]);
  return m;
};

/** Refus neutre, sous toutes les formes de la demande : ni octet, ni renvoi, ni 304, ni cache. */
async function refuse(chemin: string, attendu: 404 | 503) {
  lusDansLesFichiers.length = 0;
  const c = { 'If-None-Match': '"octets"' };
  for (const init of [
    {},
    { method: 'HEAD' },
    { headers: c },
    { method: 'HEAD', headers: c },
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
      expect(b.lectures).toHaveLength(1);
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

  it('retrait puis rétablissement, registre encore en retard : tout revient, sauf une photo retirée entre-temps et sa page', async () => {
    retires.add(NUMEROS.a);
    expect(await statuts([...DE_A, GALERIE_A])).toEqual(Array(7).fill(200));
    b.medias = b.medias.filter((m) => m.id !== PHOTOS_A[0]);
    await refuse(URLS.photo, 404);
    await refuse(GALERIE_A, 503);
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
    expect(b.lectures).toHaveLength(2);
    const r = await demander(GALERIE_A.slice(0, -1));
    expect([r.status, r.headers.get('Location')]).toEqual([307, GALERIE_A]);
  });

  it.each<[string, () => void]>([
    ['photo retirée', () => void b.medias.splice(1, 1)],
    [
      'photo ajoutée',
      () =>
        void b.medias.push(
          media(uuid('31000000', 9), 'gallery', { campus_id: SITES.a, sort_order: 9 }),
        ),
    ],
    ['ordre', () => void (b.medias[1]!.sort_order = 8)],
    ['légende', () => void (b.medias[1]!.caption = 'Autre')],
    ['sujet', () => void (b.medias[1]!.subject = 'activite')],
    ['date', () => void (b.medias[1]!.taken_at = '2026-12-01')],
    ['octets', () => void (b.medias[1]!.storage_path = 'ecoles/prive/autre.webp')],
    ['nom de l’école', () => void (site('a').nom = 'École A bis')],
    ['adresse', () => void (site('a').slug = 'ecole-a-bis')],
  ])('%s : 503 jusqu’à la construction suivante, puis servie', async (_, changer) => {
    changer();
    await refuse(GALERIE_A, 503);
    if (site('a').slug === 'ecole-a') {
      await deployer();
      expect(await statut(GALERIE_A)).toBe(200);
    }
  });

  it('plus assez de photos pour une page : 404', async () => {
    b.medias = b.medias.filter((m) => ![PHOTOS_A[0], PHOTOS_A[1]].includes(m.id));
    await refuse(GALERIE_A, 404);
  });

  it('retour à une ancienne construction, contrôle actif : ni la photo retirée ni sa page ne reviennent', async () => {
    const ancienne = courant.manifeste as Manifeste;
    const disqueAncien = disque;
    b.medias = b.medias.filter((m) => m.id !== PHOTOS_A[0]);
    await deployer();
    expect(await statut(GALERIE_A)).toBe(200);
    courant.manifeste = ancienne;
    disque = disqueAncien;
    await refuse(URLS.photo, 404);
    await refuse(GALERIE_A, 503);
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

  it('galerie périmée : 503 dès le premier saut ; la fiche et son lien court renvoient encore', async () => {
    b.medias = b.medias.filter((m) => m.id !== PHOTOS_A[0]);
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
