// Ticket 316, lot 3b : vraie construction Astro (`FICHES_GENEREES=oui` sur le catalogue fictif, zéro réseau) face au
// mode statique par défaut (`FICHES_GENEREES=''`), puis contrôle du vrai manifeste `_publication.json` et des vrais fichiers
// construits servis par `worker.ts` sous mutations (remplacement, ajout absent, retrait, panne, affiche, partage).
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import { join } from 'node:path';
import sharp from 'sharp';
import { afterAll, beforeAll, expect, it, vi } from 'vitest';
import { versionDeLigne, versionPhotoDeLigne } from '../../src/infra/supabase/versions-images';
import {
  cheminsImagesDuHtml,
  empreinteDeSource,
  galerieLieeDuHtml,
  partageDuHtml,
} from '../../src/modele/image-servie';
import { rattacheALEtablissement, rattacheAuSite } from '../../src/modele/rattachement-images';
import type { EnvPublication } from '../../src/publication/environnement';
import type { Manifeste } from '../../src/publication/manifeste';

const etatTest = vi.hoisted(() => ({ manifeste: null as Manifeste | null }));
vi.mock('../../src/infra/index', () => ({
  obtenirLecturesDeFiche: () => import('../../src/infra/supabase/fiche-ciblee'),
}));
vi.mock('../../src/ui/formulaires/ouverture', () => ({ formulairesOuverts: false }));
vi.mock('../../src/publication/registre', () => ({ RegistrePublication: class {} }));
vi.mock('../../src/publication/manifeste', () => ({
  CHEMIN_MANIFESTE: '/_publication.json',
  brancher: () => {},
  lireManifeste: async () => etatTest.manifeste!,
  lireZonesConstruites: async () => [],
}));
vi.mock('../../src/publication/rendu', () => ({
  base: () => ({ url: 'http://127.0.0.1:56429', cle: 'cle-essai' }),
  rendreFicheALaVisite: async (_env: unknown, _ctx: unknown, slug: string, numero: number) =>
    `<html><title>Recalculée ${slug}-${numero}</title></html>`,
  rendrePhotos: async (
    _env: unknown,
    _ctx: unknown,
    g: { nom: string; photos: readonly { id: string }[] },
  ) =>
    `<html><title>Photos ${g.nom}</title>${g.photos.map((p) => `<img src="/medias/${p.id}-vignette.webp" data-grande="/medias/${p.id}-grande.webp">`).join('')}</html>`,
  rendreListe: async () => '<html><title>Liste recalculée</title></html>',
  rendreLieu: async () => null,
  rendrePage: async () => '<html></html>',
}));

import worker from '../../src/publication/worker';

const SITE_158 = '20000000-0000-4000-8000-000000000005';
const INST_158 = '10000000-0000-4000-8000-000000000005';
const SITE_482 = '20000000-0000-4000-8000-000000000001';
const LOGO_158 = '95000000-0000-4000-8000-000000000001';
const COUV_158 = '95000000-0000-4000-8000-000000000002';
const GAL_158 = [3, 4, 5, 6, 7].map(
  (n) => `95000000-0000-4000-8000-${String(n).padStart(12, '0')}`,
);
const SITE_904 = '20000000-0000-4000-8000-000000000006';
const ENS_482 = '93000000-0000-4000-8000-000000000001';
const ENS_904 = '93000000-0000-4000-8000-000000000002';
const NOUVELLE_158 = '96000000-0000-4000-8000-000000000001';
const COUV_482_NEUVE = '95000000-0000-4000-8000-000000000099';

mkdirSync('.publication', { recursive: true });
const dossier = mkdtempSync(join(process.cwd(), '.publication/medias-'));
let c0Client: string;
let statique: string;

function construire(nom: string, publication: boolean): string {
  const sortie = join(dossier, nom);
  execFileSync('pnpm', ['exec', 'astro', 'build', '--outDir', sortie], {
    env: {
      ...process.env,
      CLOUDFLARE_LOAD_DEV_VARS_FROM_DOT_ENV: 'false',
      PUBLIC_ADAPTATEUR: 'faux',
      PUBLIC_WHATSAPP: '242000000000',
      PUBLIC_SUPABASE_URL: '',
      PUBLIC_SUPABASE_PUBLISHABLE_KEY: '',
      FICHES_GENEREES: publication ? 'oui' : '',
    },
    stdio: ['ignore', 'ignore', 'inherit'],
  });
  rmSync('.wrangler/deploy', { recursive: true, force: true });
  return publication ? join(sortie, 'client') : sortie;
}

beforeAll(() => {
  statique = construire('statique', false);
  c0Client = construire('c0', true);
});

afterAll(() => {
  vi.unstubAllGlobals();
  rmSync(dossier, { recursive: true, force: true });
});

it('construit le manifeste complet en mode publication sans altérer le mode statique par défaut', () => {
  expect(existsSync(join(statique, '_publication.json'))).toBe(false);
  expect(existsSync(join(statique, 'ecoles/groupe-scolaire-exemple-158427/index.html'))).toBe(true);

  const brut = readFileSync(join(c0Client, '_publication.json'), 'utf8');
  expect(brut).not.toMatch(/ecoles\/prive|releves\//);
  const m = JSON.parse(brut);

  const FICHE_158 = '/ecoles/groupe-scolaire-exemple-158427/';
  const COURT_158 = '/ecoles/158427/';
  const GALERIE_158 = '/ecoles/groupe-scolaire-exemple-158427/photos/';
  const PARTAGE_158 = '/partage/ecoles/groupe-scolaire-exemple-158427.png';

  expect(m.pages[FICHE_158].partage).toBe(PARTAGE_158);
  expect(m.pages[FICHE_158].galerie).toBe(GALERIE_158);
  expect(m.pages[FICHE_158].images).toContain(`/medias/${LOGO_158}-logo.webp`);
  expect(m.pages[FICHE_158].images).toContain(`/medias/${COUV_158}-couverture.webp`);
  expect(m.pages[COURT_158].partage).toBe(PARTAGE_158);
  expect(m.affichesLogo['158427']).toBe(`medias/${LOGO_158}`);
  expect(m.images[`medias/${LOGO_158}`]).toBeDefined();
  expect(m.images[`medias/${COUV_158}`]).toBeDefined();
  expect(m.images[`photos/${ENS_482}`]).toBeDefined();

  // Chaque image et ressource référencée par les vrais HTML construits existe sur disque.
  for (const page of [
    FICHE_158,
    GALERIE_158,
    '/partage/affiche/158427/',
    '/ecoles/complexe-scolaire-exemple-482913/',
  ]) {
    const html = readFileSync(join(c0Client, page, 'index.html'), 'utf8');
    for (const img of cheminsImagesDuHtml(html)) {
      expect(existsSync(join(c0Client, img)), `${page} -> ${img}`).toBe(true);
    }
    const partage = partageDuHtml(html);
    if (partage) expect(existsSync(join(c0Client, partage)), `${page} -> ${partage}`).toBe(true);
    const galerie = galerieLieeDuHtml(html);
    if (galerie)
      expect(existsSync(join(c0Client, galerie, 'index.html')), `${page} -> ${galerie}`).toBe(true);
  }
});

it('sert les vrais fichiers construits via worker.ts et neutralise chaque remplacement, écrasement ou emprunt', async () => {
  const brut = JSON.parse(readFileSync(join(c0Client, '_publication.json'), 'utf8'));
  const FICHE_158 = '/ecoles/groupe-scolaire-exemple-158427/';
  const COURT_158 = '/ecoles/158427/';
  const GALERIE_158 = '/ecoles/groupe-scolaire-exemple-158427/photos/';
  const PARTAGE_158 = '/partage/ecoles/groupe-scolaire-exemple-158427.png';
  const AFFICHE_158 = '/partage/affiche/158427/';
  const FICHE_482 = '/ecoles/complexe-scolaire-exemple-482913/';

  // État SQL + Storage aligné sur les vrais fichiers construits, avec vraies versions SHA-256 + validateurs Storage.
  const ecolesFaux = await (await import('../../src/infra/faux/catalogue')).catalogueFaux.ecoles();
  const campuses = ecolesFaux.map((e) => ({
    id: e.id,
    institution_id: e.institutionId,
    public_number: Number(e.numero),
    slug: e.slug,
    institution_name: e.nom,
    updated_at: (brut.versions[e.numero] as string | undefined) ?? e.misAJourLe,
    publiee: true,
  }));
  let medias = [
    {
      id: LOGO_158,
      campus_id: null as string | null,
      institution_id: INST_158 as string | null,
      kind: 'logo',
      subject: 'logo',
      caption: null as string | null,
      taken_at: null as string | null,
      storage_path: `ecoles/prive/${LOGO_158}.webp`,
      thumb_path: null as string | null,
      sort_order: 0,
    },
    {
      id: COUV_158,
      campus_id: SITE_158 as string | null,
      institution_id: null as string | null,
      kind: 'cover',
      subject: 'batiment',
      caption: null as string | null,
      taken_at: null as string | null,
      storage_path: `ecoles/prive/${COUV_158}.webp`,
      thumb_path: null as string | null,
      sort_order: 0,
    },
    ...GAL_158.map((id, i) => ({
      id,
      campus_id: SITE_158 as string | null,
      institution_id: null as string | null,
      kind: 'gallery',
      subject: 'batiment',
      caption: `Photo ${i + 1}` as string | null,
      taken_at: null as string | null,
      storage_path: `ecoles/prive/${id}.webp`,
      thumb_path: null as string | null,
      sort_order: i,
    })),
  ];
  const photos = [
    { id: ENS_482, campus_id: SITE_482, storage_path: `releves/${ENS_482}.webp`, taken_at: null },
    { id: ENS_904, campus_id: SITE_904, storage_path: `releves/${ENS_904}.webp`, taken_at: null },
  ];
  const nouvelles = [
    {
      id: NOUVELLE_158,
      campus_id: SITE_158,
      media_path: `ecoles/prive/${NOUVELLE_158}.webp` as string | null,
      media_thumb_path: null as string | null,
    },
  ];
  const stockageEtags = new Map<string, string>();
  for (const m of medias) stockageEtags.set(m.storage_path, `"v1-${m.id}"`);
  for (const p of photos) stockageEtags.set(p.storage_path, `"v1-${p.id}"`);
  stockageEtags.set(nouvelles[0]!.media_path!, `"v1-${NOUVELLE_158}"`);

  // Aligne les empreintes du manifeste réel sur nos lignes SQL/Storage fictives.
  const imagesManifeste = { ...brut.images };
  for (const m of medias) {
    const attendu =
      m.kind === 'logo' ? rattacheALEtablissement(m.institution_id!) : rattacheAuSite(m.campus_id!);
    imagesManifeste[`medias/${m.id}`] = {
      ...imagesManifeste[`medias/${m.id}`],
      attendu,
      version: (await versionDeLigne(m, attendu))!,
      source: { plein: await empreinteDeSource(`etag:"v1-${m.id}"`) },
    };
  }
  for (const p of photos) {
    imagesManifeste[`photos/${p.id}`] = {
      ...imagesManifeste[`photos/${p.id}`],
      attendu: rattacheAuSite(p.campus_id),
      version: (await versionPhotoDeLigne(p, rattacheAuSite(p.campus_id)))!,
      source: { plein: await empreinteDeSource(`etag:"v1-${p.id}"`) },
    };
  }
  imagesManifeste[`medias/${NOUVELLE_158}`] = {
    ...imagesManifeste[`medias/${NOUVELLE_158}`],
    version: (await import('../../src/infra/supabase/versions-images')).versionNouvelleDeLigne(
      nouvelles[0]!,
      imagesManifeste[`medias/${NOUVELLE_158}`].attendu,
    ),
    source: { plein: await empreinteDeSource(`etag:"v1-${NOUVELLE_158}"`) },
  };
  imagesManifeste[`medias/${NOUVELLE_158}`].version =
    await imagesManifeste[`medias/${NOUVELLE_158}`].version;

  let coupee = false;
  let stockageCoupe = false;
  const pub = (id: string | null) => campuses.some((c) => c.id === id && c.publiee);
  vi.stubGlobal('fetch', async (adresse: string | URL | Request) => {
    const u = new URL(String(adresse));
    if (u.pathname.startsWith('/storage/v1/object/releves/')) {
      if (stockageCoupe) return new Response(null, { status: 503 });
      const chemin = u.pathname.slice('/storage/v1/object/releves/'.length);
      const etag = stockageEtags.get(chemin);
      return etag
        ? new Response(null, { status: 200, headers: { ETag: etag } })
        : new Response(null, { status: 404 });
    }
    if (coupee) return new Response('{}', { status: 503 });
    const table = u.pathname.split('/').at(-1)!;
    let lignes: Record<string, unknown>[] = [];
    if (table === 'public_campuses') lignes = campuses.filter((c) => c.publiee);
    else if (table === 'public_campus_media')
      lignes = medias
        .filter((m) =>
          m.campus_id
            ? pub(m.campus_id)
            : campuses.some((c) => c.publiee && c.institution_id === m.institution_id),
        )
        .sort((x, y) => x.sort_order - y.sort_order) as unknown as Record<string, unknown>[];
    else if (table === 'public_campus_photos') lignes = photos.filter((p) => pub(p.campus_id));
    else if (table === 'public_campus_posts') lignes = nouvelles.filter((n) => pub(n.campus_id));
    else if (table === 'public_campus_redirects' || table === 'public_campus_address_resolutions')
      lignes = [];
    for (const [champ, valeur] of u.searchParams) {
      if (valeur.startsWith('eq.'))
        lignes = lignes.filter((l) => String(l[champ]) === valeur.slice(3));
      else if (valeur.startsWith('in.('))
        lignes = lignes.filter((l) => valeur.slice(4, -1).split(',').includes(String(l[champ])));
    }
    return Response.json(lignes);
  });

  try {
    // Calcule la version de galerie correspondant aux lignes SQL alignées.
    const gal158Initiale = await (
      await import('../../src/infra/supabase/fiche-ciblee')
    ).lireGalerie({ url: 'http://127.0.0.1:56429', cle: 'cle-essai' }, 158427);
    const { empreinteDeGalerie } = await import('../../src/modele/image-servie');
    etatTest.manifeste = {
      ...brut,
      fichiers: new Set(brut.fichiers),
      ressources: new Set(brut.ressources),
      lieux: new Set(brut.lieux),
      images: imagesManifeste,
      galeries: { '158427': await empreinteDeGalerie(gal158Initiale!) },
    };

    const env = {
      PUBLICATION_DROITS: 'base',
      PUBLICATION_PERIMETRE: 'tout',
      REGISTRE: {
        idFromName: () => 1,
        get: () => ({
          fetch: async (_url: string, init?: RequestInit) => {
            const corps = init?.body
              ? (JSON.parse(String(init.body)) as { montre?: number[] })
              : {};
            return Response.json({ decision: 'construite', montre: corps.montre ?? [] });
          },
        }),
      },
      ASSETS: {
        fetch: async (entree: string | Request) => {
          const q = typeof entree === 'string' ? new Request(entree) : entree;
          const p = new URL(q.url).pathname;
          const fichier = p.endsWith('/') ? join(c0Client, p, 'index.html') : join(c0Client, p);
          if (!existsSync(fichier)) return new Response('Page introuvable', { status: 404 });
          const octets = readFileSync(fichier);
          const headers = {
            'Content-Type': p.endsWith('.webp')
              ? 'image/webp'
              : p.endsWith('.png')
                ? 'image/png'
                : 'text/html; charset=utf-8',
            ETag: '"c0-etag"',
          };
          if (q.headers.get('If-None-Match') === '"c0-etag"')
            return new Response(null, { status: 304, headers });
          return new Response(q.method === 'HEAD' ? null : octets, { headers });
        },
      },
    } as unknown as EnvPublication;

    const demander = (chemin: string, init?: RequestInit) =>
      worker.fetch(new Request(`https://ntanova.com${chemin}`, init), env, { waitUntil: () => {} });

    // 1. État initial : les vrais fichiers construits sortent en 200.
    expect((await demander(FICHE_158)).headers.get('X-NTanova-Fiche')).toBe('construite');
    expect((await demander(GALERIE_158)).headers.get('X-NTanova-Fiche')).toBe('construite');
    expect((await demander(AFFICHE_158)).status).toBe(200);
    expect((await demander(PARTAGE_158)).status).toBe(200);
    expect((await demander(`/medias/${COUV_158}-couverture.webp`)).status).toBe(200);
    expect((await demander(`/photos/${ENS_482}.webp`)).status).toBe(200);

    // 2. Écrasement au même storage_path (Storage ETag changé) sur le logo : direct 503, affiche 503, fiche recalculée.
    stockageEtags.set(`ecoles/prive/${LOGO_158}.webp`, '"v2-ecrase"');
    expect(
      (
        await demander(`/medias/${LOGO_158}-logo.webp`, {
          headers: { 'If-None-Match': 'W/"c0-etag"' },
        })
      ).status,
    ).toBe(503);
    expect(
      (await demander(AFFICHE_158, { headers: { 'If-None-Match': '"c0-etag"' } })).status,
    ).toBe(503);
    const fLogo = await demander(FICHE_158, { headers: { 'If-None-Match': '"c0-etag"' } });
    expect([fLogo.status, fLogo.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
    stockageEtags.set(`ecoles/prive/${LOGO_158}.webp`, `"v1-${LOGO_158}"`);

    // 2b. Couverture COUV_158 remplacée sous le même ID : direct 503 et fiche 158427 recalculée (jamais 304).
    const couv158 = medias.find((m) => m.id === COUV_158)!;
    const ancienCheminCouv = couv158.storage_path;
    couv158.storage_path = 'ecoles/prive/couv-158-v2.webp';
    expect((await demander(`/medias/${COUV_158}-couverture.webp`)).status).toBe(503);
    const fCouv = await demander(FICHE_158, { headers: { 'If-None-Match': '"c0-etag"' } });
    expect([fCouv.status, fCouv.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
    couv158.storage_path = ancienCheminCouv;
    expect((await demander(FICHE_158)).headers.get('X-NTanova-Fiche')).toBe('construite');

    // 2c. Enseigne ENS_482 remplacée sous le même ID : direct 503 et fiche 482913 recalculée.
    const ens482 = photos.find((p) => p.id === ENS_482)!;
    const ancienChemin482 = ens482.storage_path;
    ens482.storage_path = 'releves/ens-482-v2.webp';
    expect((await demander(`/photos/${ENS_482}.webp`)).status).toBe(503);
    const fEns = await demander(FICHE_482, { headers: { 'If-None-Match': '"c0-etag"' } });
    expect([fEns.status, fEns.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
    ens482.storage_path = ancienChemin482;
    expect((await demander(FICHE_482)).headers.get('X-NTanova-Fiche')).toBe('construite');

    // 3. Ajout d'une couverture absente de c0 sur 482913 : la vraie fiche construite (qui montrait l'enseigne) se recalcule.
    medias.push({
      id: COUV_482_NEUVE,
      campus_id: SITE_482,
      institution_id: null,
      kind: 'cover',
      subject: 'batiment',
      caption: null,
      taken_at: null,
      storage_path: `ecoles/prive/${COUV_482_NEUVE}.webp`,
      thumb_path: null,
      sort_order: 0,
    });
    const f482 = await demander(FICHE_482, { headers: { 'If-None-Match': '"c0-etag"' } });
    expect([f482.status, f482.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
    medias.pop();

    // 4. Photo de galerie écrasée au même chemin : galerie recalculée avec 4 valides ; 2e remplacée -> 503.
    stockageEtags.set(`ecoles/prive/${GAL_158[0]}.webp`, '"v2-gal0"');
    const g1 = await demander(GALERIE_158, { headers: { 'If-None-Match': '"c0-etag"' } });
    expect([g1.status, g1.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
    const htmlG1 = await g1.text();
    expect(htmlG1).not.toContain(GAL_158[0]);
    expect(htmlG1).toContain(GAL_158[1]);
    medias.find((m) => m.id === GAL_158[1])!.storage_path = 'ecoles/prive/remplacee.webp';
    expect(
      (await demander(GALERIE_158, { headers: { 'If-None-Match': '"c0-etag"' } })).status,
    ).toBe(503);

    // 5. Partage périmé (updated_at) : PNG 503, fiche recalculée, lien court 307 vers fiche canonique.
    const campus158 = campuses.find((c) => c.public_number === 158427)!;
    campus158.updated_at = '2026-12-14T12:00:00.000000+00:00';
    expect((await demander(PARTAGE_158)).status).toBe(503);
    const court = await demander(COURT_158, { headers: { 'If-None-Match': '"c0-etag"' } });
    expect([court.status, court.headers.get('Location')]).toEqual([307, FICHE_158]);

    // 6. Panne base et panne Storage puis retrait de 158427 sans toucher le témoin, puis rétablissement.
    coupee = true;
    expect((await demander(`/photos/${ENS_482}.webp`)).status).toBe(503);
    expect((await demander(FICHE_482)).status).toBe(503);
    coupee = false;
    stockageCoupe = true;
    expect((await demander(`/photos/${ENS_482}.webp`)).status).toBe(503);
    stockageCoupe = false;
    expect((await demander(`/photos/${ENS_482}.webp`)).status).toBe(200);

    campus158.publiee = false;
    expect((await demander(FICHE_158)).status).toBe(404);
    expect((await demander(`/medias/${COUV_158}-couverture.webp`)).status).toBe(404);
    // Protection 319 préservée : 482913 (voisine qui montre 158427) passe en 503 ; le témoin 731590 reste 200.
    expect((await demander(FICHE_482)).status).toBe(503);
    expect(
      (await demander('/ecoles/ecole-de-brazzaville-exemple-731590/')).headers.get(
        'X-NTanova-Fiche',
      ),
    ).toBe('construite');

    campus158.publiee = true;
    medias = medias.filter((m) => m.id !== GAL_158[0]);
    expect((await demander(`/medias/${GAL_158[0]}-vignette.webp`)).status).toBe(404);
    expect((await demander(`/medias/${COUV_158}-couverture.webp`)).status).toBe(200);
  } finally {
    vi.unstubAllGlobals();
  }
});

it('V2 (ticket 316) : vraie construction Astro Supabase + vrai Worker Wrangler sur 400002 (logo sans ETag, couverture/enseigne a->b, coûts HEAD sur 2 tailles)', async () => {
  const u = (n: number) => `20000000-0000-4000-8000-${String(n).padStart(12, '0')}`;
  const SITE_TEMOIN = u(1001);
  const INST_TEMOIN = u(2001);
  const SITE_BETA = u(1002);
  const INST_BETA = u(2002);
  const ENS_TEMOIN = u(5001);
  const ENS_BETA = u(5002);
  const COUV_TEMOIN = u(6001);
  const COUV_BETA = u(6002);
  const LOGO_TEMOIN = u(6101);
  const LOGO_BETA = u(6102);
  const GAL_BETA = [7001, 7002, 7003, 7004, 7005].map(u);

  const png = async (r: number, g: number, b: number) =>
    new Uint8Array(
      await sharp({ create: { width: 120, height: 120, channels: 3, background: { r, g, b } } })
        .png()
        .toBuffer(),
    );
  const [pngBleu, pngVert, pngCouv, pngEns, pngGal] = await Promise.all([
    png(20, 80, 220),
    png(20, 180, 80),
    png(180, 120, 60),
    png(90, 90, 90),
    png(120, 60, 180),
  ]);

  const ZONES = [
    {
      id: 'cg',
      parent_id: null,
      level: 0,
      kind: 'country',
      name: 'Congo',
      slug: 'congo',
      ordinal: null,
      aliases: [],
      verified_on: null,
      open_for_fieldwork: false,
      public_status: null,
      position: null,
      boundary: null,
    },
    {
      id: 'pn',
      parent_id: 'cg',
      level: 1,
      kind: 'department',
      name: 'Pointe-Noire',
      slug: 'pointe-noire',
      ordinal: null,
      aliases: [],
      verified_on: null,
      open_for_fieldwork: false,
      public_status: null,
      position: null,
      boundary: null,
    },
    {
      id: 'pnv',
      parent_id: 'pn',
      level: 2,
      kind: 'city',
      name: 'Pointe-Noire',
      slug: 'pointe-noire',
      ordinal: null,
      aliases: [],
      verified_on: null,
      open_for_fieldwork: true,
      public_status: 'actif',
      position: { type: 'Point', coordinates: [11.86, -4.78] },
      boundary: null,
    },
    {
      id: 'tt',
      parent_id: 'pnv',
      level: 3,
      kind: 'arrondissement',
      name: 'Tié-Tié',
      slug: 'tie-tie',
      ordinal: 3,
      aliases: [],
      verified_on: null,
      open_for_fieldwork: true,
      public_status: 'actif',
      position: null,
      boundary: null,
    },
  ];
  const MAJ = '2026-12-13T10:00:00.000000+00:00';
  const creerCampus = (
    id: string,
    instId: string,
    numero: number,
    slug: string,
    nom: string,
    lat: number,
    lon: number,
  ) => ({
    id,
    institution_id: instId,
    institution_name: nom,
    institution_acronym: null,
    label: null,
    kind: 'privee',
    slug,
    division_id: 'tt',
    division_slugs: ['congo', 'pointe-noire', 'pointe-noire', 'tie-tie'],
    division_names: ['Congo', 'Pointe-Noire', 'Pointe-Noire', 'Tié-Tié'],
    neighbourhood: 'Quartier exemple',
    landmark: 'Repère exemple',
    signboard_phone: null,
    public_phone_on_signboard: null,
    public_phone: null,
    public_phone_agreed_on: null,
    latitude: lat,
    longitude: lon,
    verification_state: 'verifiee',
    verified_on: '2026-11-20',
    curriculum_note: null,
    surveyed_at: '2026-11-02T08:00:00+00:00',
    located_at: null,
    position_source: 'relais',
    updated_at: MAJ,
    origin: 'field',
    school_declared_on: null,
    public_number: numero,
    shifts: ['jour'],
    teaching_languages: ['fr'],
    shifts_revision: null,
    facts_revision: null,
    facts: [],
    statement_revision: null,
    statement_body: null,
    statement_stated_on: null,
    contact_revision: null,
    contact_deadlines: [],
    facebook_url: null,
    vitrine_revisions: {},
    publiee: true,
  });

  let campuses = [
    creerCampus(SITE_TEMOIN, INST_TEMOIN, 400001, 'lycee-temoin', 'Lycée Témoin', -4.781, 11.861),
    creerCampus(SITE_BETA, INST_BETA, 400002, 'complexe-beta', 'Complexe Beta', -4.782, 11.862),
  ];
  const photos = [
    {
      id: ENS_TEMOIN,
      campus_id: SITE_TEMOIN,
      storage_path: 'releves/ens-400001.png',
      taken_at: null,
    },
    { id: ENS_BETA, campus_id: SITE_BETA, storage_path: 'releves/ens-400002.png', taken_at: null },
  ];
  const medias = [
    {
      id: LOGO_TEMOIN,
      campus_id: null as string | null,
      institution_id: INST_TEMOIN as string | null,
      kind: 'logo',
      subject: 'logo',
      caption: null as string | null,
      sort_order: 0,
      taken_at: null as string | null,
      alt_text: null,
      source: 'ecole',
      storage_path: 'ecoles/400001/logo.png',
      thumb_path: null as string | null,
    },
    {
      id: COUV_TEMOIN,
      campus_id: SITE_TEMOIN as string | null,
      institution_id: null as string | null,
      kind: 'cover',
      subject: 'batiment',
      caption: null as string | null,
      sort_order: 0,
      taken_at: null as string | null,
      alt_text: null,
      source: 'ecole',
      storage_path: 'ecoles/400001/couv.png',
      thumb_path: null as string | null,
    },
    {
      id: LOGO_BETA,
      campus_id: null as string | null,
      institution_id: INST_BETA as string | null,
      kind: 'logo',
      subject: 'logo',
      caption: null as string | null,
      sort_order: 0,
      taken_at: null as string | null,
      alt_text: null,
      source: 'ecole',
      storage_path: 'ecoles/400002/logo.png',
      thumb_path: null as string | null,
    },
    {
      id: COUV_BETA,
      campus_id: SITE_BETA as string | null,
      institution_id: null as string | null,
      kind: 'cover',
      subject: 'batiment',
      caption: null as string | null,
      sort_order: 0,
      taken_at: null as string | null,
      alt_text: null,
      source: 'ecole',
      storage_path: 'ecoles/400002/couv.png',
      thumb_path: null as string | null,
    },
    ...GAL_BETA.map((id, i) => ({
      id,
      campus_id: SITE_BETA as string | null,
      institution_id: null as string | null,
      kind: 'gallery',
      subject: 'batiment',
      caption: `Photo ${i + 1}` as string | null,
      sort_order: i,
      taken_at: null as string | null,
      alt_text: null,
      source: 'ecole',
      storage_path: `ecoles/400002/gal-${i + 1}.png`,
      thumb_path: null as string | null,
    })),
  ];

  // Stockage : 400002/logo.png est servi SANS ETag ni Last-Modified ; tout le reste porte un ETag fort `"a"`.
  const stockage = new Map<string, { octets: Uint8Array; headers: Record<string, string> }>([
    ['ecoles/400002/logo.png', { octets: pngBleu, headers: {} }],
    ['ecoles/400002/couv.png', { octets: pngCouv, headers: { ETag: '"a"' } }],
    ['releves/ens-400002.png', { octets: pngEns, headers: { ETag: '"a"' } }],
    ...GAL_BETA.map(
      (_, i) =>
        [`ecoles/400002/gal-${i + 1}.png`, { octets: pngGal, headers: { ETag: '"a"' } }] as const,
    ),
    ['ecoles/400001/logo.png', { octets: pngBleu, headers: { ETag: '"a"' } }],
    ['ecoles/400001/couv.png', { octets: pngCouv, headers: { ETag: '"a"' } }],
    ['releves/ens-400001.png', { octets: pngEns, headers: { ETag: '"a"' } }],
  ]);

  let apiCoupee = false;
  let stockageCoupe = false;
  let panneIsolee: string | undefined;
  let headStockage = 0;

  const filtreRest = (
    lignes: Record<string, unknown>[],
    params: URLSearchParams,
  ): Record<string, unknown>[] => {
    let res = lignes;
    for (const [champ, valeur] of params) {
      if (['select', 'order', 'limit', 'offset'].includes(champ)) continue;
      if (champ === 'or') {
        const clauses = valeur.slice(1, -1).match(/[^,(]+(?:\([^)]*\))?/g) ?? [];
        res = res.filter((l) =>
          clauses.some((cl) => {
            const idx = cl.indexOf('.');
            const c = cl.slice(0, idx);
            const cond = cl.slice(idx + 1);
            if (cond.startsWith('eq.')) return String(l[c]) === cond.slice(3);
            if (cond.startsWith('in.(')) return cond.slice(4, -1).split(',').includes(String(l[c]));
            return false;
          }),
        );
      } else if (valeur.startsWith('eq.'))
        res = res.filter((l) => String(l[champ]) === valeur.slice(3));
      else if (valeur.startsWith('neq.'))
        res = res.filter((l) => String(l[champ]) !== valeur.slice(4));
      else if (valeur.startsWith('in.('))
        res = res.filter((l) => valeur.slice(4, -1).split(',').includes(String(l[champ])));
      else if (valeur.startsWith('gte.'))
        res = res.filter((l) => Number(l[champ]) >= Number(valeur.slice(4)));
      else if (valeur.startsWith('lte.'))
        res = res.filter((l) => Number(l[champ]) <= Number(valeur.slice(4)));
    }
    return res;
  };

  const serveurApi = createServer((req, res) => {
    const url = new URL(req.url ?? '/', 'http://127.0.0.1');
    if (url.pathname.startsWith('/storage/v1/object/releves/')) {
      if (req.method === 'HEAD') headStockage += 1;
      const chemin = url.pathname.slice('/storage/v1/object/releves/'.length);
      if (stockageCoupe || chemin === panneIsolee) {
        res.writeHead(503);
        res.end();
        return;
      }
      const obj = stockage.get(chemin);
      if (!obj) {
        res.writeHead(404);
        res.end();
        return;
      }
      res.writeHead(200, { 'Content-Type': 'image/png', ...obj.headers });
      res.end(req.method === 'HEAD' ? undefined : obj.octets);
      return;
    }
    if (apiCoupee) {
      res.writeHead(503, { 'Content-Type': 'application/json' });
      res.end('{}');
      return;
    }
    const table = url.pathname.split('/').at(-1)!;
    const pub = (id: string | null) => campuses.some((c) => c.id === id && c.publiee);
    let lignes: Record<string, unknown>[];
    if (table === 'geo_divisions') lignes = ZONES;
    else if (table === 'public_campuses') lignes = campuses.filter((c) => c.publiee);
    else if (table === 'public_campus_cycles')
      lignes = campuses.filter((c) => c.publiee).map((c) => ({ campus_id: c.id, cycle: 'lycee' }));
    else if (table === 'public_campus_photos') lignes = photos.filter((p) => pub(p.campus_id));
    else if (table === 'public_campus_media')
      lignes = medias.filter((m) =>
        m.campus_id
          ? pub(m.campus_id)
          : campuses.some((c) => c.publiee && c.institution_id === m.institution_id),
      );
    else lignes = [];
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify(filtreRest(lignes, url.searchParams)));
  });

  await new Promise<void>((r) => serveurApi.listen(0, '127.0.0.1', r));
  const portApi = (serveurApi.address() as AddressInfo).port;
  const sortieV2 = join(dossier, 'v2-400002');
  const PORT_W = 4498;
  const SITE = `http://127.0.0.1:${PORT_W}`;
  let wrangler: ChildProcess | undefined;

  const envSansProxy = Object.fromEntries(
    Object.entries(process.env).filter(([k]) => !/^(?:http|https|all)_proxy$/i.test(k)),
  );
  try {
    // Vraie construction Astro (`FICHES_GENEREES=oui`, `PUBLIC_ADAPTATEUR=supabase` sur notre API/Storage local).
    await new Promise<void>((resolve, reject) => {
      const enfant = spawn('pnpm', ['exec', 'astro', 'build', '--outDir', sortieV2], {
        env: {
          ...envSansProxy,
          CLOUDFLARE_LOAD_DEV_VARS_FROM_DOT_ENV: 'false',
          PUBLIC_ADAPTATEUR: 'supabase',
          PUBLIC_WHATSAPP: '242000000000',
          PUBLIC_SUPABASE_URL: `http://127.0.0.1:${portApi}`,
          PUBLIC_SUPABASE_PUBLISHABLE_KEY: 'cle-essai',
          FICHES_GENEREES: 'oui',
        },
        stdio: ['ignore', 'ignore', 'inherit'],
      });
      enfant.on('close', (code) =>
        code === 0 ? resolve() : reject(new Error(`Construction v2-400002 : ${String(code)}`)),
      );
    });
    rmSync('.wrangler/deploy', { recursive: true, force: true });

    const manifeste = JSON.parse(readFileSync(join(sortieV2, 'client/_publication.json'), 'utf8'));
    // Le logo sans ETag n'a aucune preuve `source` au vrai manifeste ; couverture, enseigne et témoin portent leur preuve forte.
    expect(manifeste.images[`medias/${LOGO_BETA}`].source).toBeUndefined();
    expect(manifeste.images[`medias/${COUV_BETA}`].source?.plein).toMatch(/^[a-f0-9]{24}$/);
    expect(manifeste.images[`photos/${ENS_BETA}`].source?.plein).toMatch(/^[a-f0-9]{24}$/);
    expect(manifeste.images[`medias/${LOGO_TEMOIN}`].source?.plein).toMatch(/^[a-f0-9]{24}$/);
    expect(manifeste.affichesLogo['400002']).toBe(`medias/${LOGO_BETA}`);
    expect(manifeste.affichesLogo['400001']).toBe(`medias/${LOGO_TEMOIN}`);

    // Lancement du vrai Worker Wrangler.
    wrangler = spawn(
      'node_modules/.bin/wrangler',
      [
        'dev',
        '-c',
        join(sortieV2, 'server/wrangler.json'),
        '--ip',
        '127.0.0.1',
        // La liste calculée à la visite ne cite plus l'image remplacée : le périmètre `tout`, fixé ici (par défaut, `fiches`,
        // la liste est un fichier construit).
        '--var',
        'PUBLICATION_PERIMETRE:tout',
        '--port',
        String(PORT_W),
        '--inspector-port',
        '9498',
        '--persist-to',
        join(dossier, 'etat-v2'),
      ],
      {
        env: {
          ...envSansProxy,
          CLOUDFLARE_LOAD_DEV_VARS_FROM_DOT_ENV: 'false',
          WRANGLER_SEND_METRICS: 'false',
        },
        stdio: 'ignore',
        detached: true,
      },
    );
    const pause = (ms: number) => new Promise((r) => setTimeout(r, ms));
    let pret = false;
    for (let i = 0; i < 120; i += 1) {
      if ((await fetch(`${SITE}/robots.txt`).catch(() => null))?.ok) {
        pret = true;
        break;
      }
      await pause(500);
    }
    expect(pret).toBe(true);

    const req = async (chemin: string, init: RequestInit = {}) => {
      headStockage = 0;
      const r = await fetch(`${SITE}${chemin}`, { redirect: 'manual', ...init });
      const corps = await r.text();
      return { r, corps, heads: headStockage };
    };
    const exige503 = async (chemin: string, etagConnu = '"etag-inconnu"') => {
      for (const init of [
        {},
        { method: 'HEAD' },
        { headers: { 'If-None-Match': etagConnu } },
        { headers: { 'If-None-Match': `W/${etagConnu}` } },
        { headers: { Range: 'bytes=0-10' } },
      ]) {
        const { r, corps } = await req(chemin, init);
        expect(r.status, `${chemin} ${JSON.stringify(init)}`).toBe(503);
        expect(r.headers.get('Cache-Control'), chemin).toBe('no-store');
        expect(r.headers.get('ETag'), chemin).toBeNull();
        expect(r.headers.get('Content-Range'), chemin).toBeNull();
        expect(corps, chemin).not.toContain('RIFF');
      }
    };

    // 1. Blocage 1 : logo bleu -> vert au même chemin, SQL inchangé, sans ETag ni Last-Modified.
    stockage.set('ecoles/400002/logo.png', { octets: pngVert, headers: {} });
    await exige503(`/medias/${LOGO_BETA}-logo.webp`);
    await exige503('/partage/affiche/400002/');

    // Fiche 400002 : omet le logo 6102, conserve couverture 6002 et galerie 7001, et ne double pas les HEAD au recalcul !
    const fBeta0 = await req('/ecoles/complexe-beta-400002/');
    expect([fBeta0.r.status, fBeta0.r.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
    expect(fBeta0.corps).not.toContain(LOGO_BETA);
    expect(fBeta0.corps).toContain(COUV_BETA);
    expect(fBeta0.corps).toContain(GAL_BETA[0]);
    const etagFicheBeta0 = fBeta0.r.headers.get('ETag')!;
    const headsFicheInitiale = fBeta0.heads;
    const fBetaCond = await req('/ecoles/complexe-beta-400002/', {
      headers: { 'If-None-Match': etagFicheBeta0 },
    });
    expect(fBetaCond.r.status).toBe(304);

    // La carte de 400001 ne montre que sa couverture, y compris au recalcul de 400002.
    expect(fBeta0.corps).toContain(COUV_TEMOIN);
    expect(fBeta0.corps).not.toContain(LOGO_TEMOIN);
    expect(fBeta0.corps).not.toContain(ENS_TEMOIN);
    for (const [objet, direct] of [
      ['ecoles/400001/logo.png', `/medias/${LOGO_TEMOIN}-logo.webp`],
      ['releves/ens-400001.png', `/photos/${ENS_TEMOIN}.webp`],
    ] as const) {
      panneIsolee = objet;
      await exige503(direct);
      const page = await req('/ecoles/complexe-beta-400002/');
      expect([page.r.status, page.heads]).toEqual([200, GAL_BETA.length + 3]);
      expect(page.corps).toContain(COUV_TEMOIN);
      const cond = await req('/ecoles/complexe-beta-400002/', {
        headers: { 'If-None-Match': etagFicheBeta0 },
      });
      expect(cond.heads).toBe(page.heads);
      if (cond.r.status === 200) {
        expect(cond.r.headers.get('ETag')).not.toBe(etagFicheBeta0);
        expect(cond.corps).toContain(COUV_TEMOIN);
      } else expect(cond.r.status).toBe(304);
      panneIsolee = undefined;
      expect((await req(direct)).r.status).toBe(200);
    }

    // Témoin sain 400001 (preuve forte `"a"`) : fiche, logo, couverture, enseigne et affiche servis en 200/304/206 !
    const tLogo = await req(`/medias/${LOGO_TEMOIN}-logo.webp`);
    expect([tLogo.r.status, tLogo.heads]).toEqual([200, 1]);
    const etagTLogo = tLogo.r.headers.get('ETag')!;
    expect(
      (await req(`/medias/${LOGO_TEMOIN}-logo.webp`, { headers: { 'If-None-Match': etagTLogo } })).r
        .status,
    ).toBe(304);
    // En local, le serveur d'actifs Wrangler peut répondre 206 (partiel) ou 200 (entier) à `Range` sur un témoin sain.
    expect([200, 206]).toContain(
      (await req(`/medias/${LOGO_TEMOIN}-logo.webp`, { headers: { Range: 'bytes=0-3' } })).r.status,
    );
    expect((await req('/partage/affiche/400001/')).r.status).toBe(200);
    const tFiche = await req('/ecoles/lycee-temoin-400001/');
    expect([tFiche.r.status, tFiche.r.headers.get('X-NTanova-Fiche')]).toEqual([200, 'construite']);
    expect(tFiche.corps).toContain(LOGO_TEMOIN);
    expect(tFiche.corps).toContain(COUV_TEMOIN);

    // Une même couverture figure en bandeau sur la page construite et en vignette sur la page recalculée.
    const directTemoin = `/medias/${COUV_TEMOIN}-couverture.webp`;
    const etagDirect = (await req(directTemoin)).r.headers.get('ETag')!;
    panneIsolee = 'ecoles/400001/couv.png';
    await exige503(directTemoin, etagDirect);
    expect((await req(directTemoin)).corps).toBe('');
    for (const [adresse, saine, autre] of [
      ['/ecoles/lycee-temoin-400001/', tFiche, LOGO_TEMOIN],
      ['/ecoles/complexe-beta-400002/', fBeta0, COUV_BETA],
    ] as const) {
      const headers = { 'If-None-Match': saine.r.headers.get('ETag')! };
      for (const method of ['GET', 'HEAD']) {
        const page = await req(adresse, { method, headers });
        expect([page.r.status, page.heads]).toEqual([200, saine.heads]);
        expect(page.r.headers.get('ETag')).not.toBe(headers['If-None-Match']);
        if (method === 'HEAD') expect(page.corps).toBe('');
        else {
          expect(page.corps).not.toContain(COUV_TEMOIN);
          expect(page.corps).not.toContain(ENS_TEMOIN);
          expect(page.corps).toContain(autre);
        }
      }
    }
    panneIsolee = undefined;
    expect((await req('/ecoles/lycee-temoin-400001/')).corps).toContain(COUV_TEMOIN);
    expect((await req('/ecoles/complexe-beta-400002/')).corps).toContain(COUV_TEMOIN);

    // Validateurs faibles / date seule / date+taille identiques sur le témoin (/medias/ et /photos/) -> 503 no-store.
    const tEns = await req(`/photos/${ENS_TEMOIN}.webp`);
    expect(tEns.r.status).toBe(200);
    const etagTEns = tEns.r.headers.get('ETag')!;
    for (const headersInvalides of [
      {},
      { ETag: 'W/"a"' },
      { 'Last-Modified': 'Mon, 14 Dec 2026 00:00:00 GMT' },
      {
        'Last-Modified': 'Mon, 14 Dec 2026 00:00:00 GMT',
        'Content-Length': String(pngBleu.length),
      },
    ] as Record<string, string>[]) {
      stockage.set('ecoles/400001/logo.png', { octets: pngVert, headers: headersInvalides });
      stockage.set('releves/ens-400001.png', { octets: pngVert, headers: headersInvalides });
      await exige503(`/medias/${LOGO_TEMOIN}-logo.webp`, etagTLogo);
      await exige503(`/photos/${ENS_TEMOIN}.webp`, etagTEns);
    }
    stockage.set('ecoles/400001/logo.png', { octets: pngBleu, headers: { ETag: '"a"' } });
    stockage.set('releves/ens-400001.png', { octets: pngEns, headers: { ETag: '"a"' } });
    expect((await req(`/medias/${LOGO_TEMOIN}-logo.webp`)).r.status).toBe(200);
    expect((await req(`/photos/${ENS_TEMOIN}.webp`)).r.status).toBe(200);

    // 2. Blocage 2 : /ecoles/, /recherche.json, /carte/ecoles.geojson — 0 lien 503, 0 HEAD sur 2 écoles.
    const vuesInitiales = new Map<string, { etag: string; heads: number }>();
    for (const v of ['/ecoles/', '/recherche.json', '/carte/ecoles.geojson']) {
      const res = await req(v);
      expect(res.r.status, v).toBe(200);
      expect(res.heads, `${v} 2 écoles`).toBe(0);
      expect(res.corps, v).not.toMatch(/\/(?:medias|photos)\//);
      vuesInitiales.set(v, { etag: res.r.headers.get('ETag')!, heads: res.heads });
    }

    // 2a. Remplacement couverture 6002 ("a" -> "b"), SQL inchangé.
    const cAvant = await req(`/medias/${COUV_BETA}-carree.webp`);
    const etagCouv = cAvant.r.headers.get('ETag')!;
    stockage.set('ecoles/400002/couv.png', { octets: pngVert, headers: { ETag: '"b"' } });
    await exige503(`/medias/${COUV_BETA}-carree.webp`, etagCouv);
    const fBetaCouv = await req('/ecoles/complexe-beta-400002/', {
      headers: { 'If-None-Match': etagFicheBeta0 },
    });
    expect([fBetaCouv.r.status, fBetaCouv.r.headers.get('X-NTanova-Fiche')]).toEqual([
      200,
      'calculee',
    ]);
    expect(fBetaCouv.corps).not.toContain(COUV_BETA);
    expect(fBetaCouv.corps).not.toContain(ENS_BETA);
    const headsFicheRemplacee = fBetaCouv.heads;
    // Pas de doublement des HEAD grâce à la réutilisation intra-visite !
    expect(headsFicheRemplacee).toBeLessThanOrEqual(headsFicheInitiale);
    for (const v of ['/ecoles/', '/recherche.json', '/carte/ecoles.geojson']) {
      const res = await req(v);
      expect(res.corps, `${v} après couv b`).not.toContain(COUV_BETA);
      expect(res.corps, `${v} après couv b`).not.toContain(ENS_BETA);
      expect(res.heads, `${v} après couv b`).toBe(0);
      const cond = await req(v, { headers: { 'If-None-Match': vuesInitiales.get(v)!.etag } });
      expect([cond.r.status, cond.heads], `${v} cond`).toEqual([304, 0]);
    }
    stockage.set('ecoles/400002/couv.png', { octets: pngCouv, headers: { ETag: '"a"' } });

    // 2b. Remplacement enseigne 5002 ("a" -> "b"), SQL inchangé.
    const eAvant = await req(`/photos/${ENS_BETA}.webp`);
    const etagEns = eAvant.r.headers.get('ETag')!;
    stockage.set('releves/ens-400002.png', { octets: pngVert, headers: { ETag: '"b"' } });
    await exige503(`/photos/${ENS_BETA}.webp`, etagEns);
    for (const v of ['/ecoles/', '/recherche.json', '/carte/ecoles.geojson']) {
      const res = await req(v);
      expect(res.corps, `${v} après ens b`).not.toContain(ENS_BETA);
      expect(res.heads, `${v} après ens b`).toBe(0);
      const cond = await req(v, { headers: { 'If-None-Match': vuesInitiales.get(v)!.etag } });
      expect([cond.r.status, cond.heads], `${v} cond ens`).toEqual([304, 0]);
    }
    stockage.set('releves/ens-400002.png', { octets: pngEns, headers: { ETag: '"a"' } });

    // 2c. Galerie 400002 : 1re photo "a" -> "b" => passe à 4 photos, ancien ETag -> 200.
    const gal0 = await req('/ecoles/complexe-beta-400002/photos/');
    expect([gal0.r.status, gal0.r.headers.get('X-NTanova-Fiche')]).toEqual([200, 'construite']);
    const etagGal0 = gal0.r.headers.get('ETag')!;
    stockage.set('ecoles/400002/gal-1.png', { octets: pngVert, headers: { ETag: '"b"' } });
    const gal1 = await req('/ecoles/complexe-beta-400002/photos/', {
      headers: { 'If-None-Match': etagGal0 },
    });
    expect([gal1.r.status, gal1.r.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
    expect(gal1.corps).not.toContain(GAL_BETA[0]);
    expect(gal1.corps).toContain(GAL_BETA[1]);
    stockage.set('ecoles/400002/gal-1.png', { octets: pngGal, headers: { ETag: '"a"' } });

    // 2d. Mesure des trois vues sur une seconde taille (25 écoles) : toujours 0 HEAD stockage !
    const originales = [...campuses];
    for (let i = 3; i <= 25; i += 1) {
      campuses.push(
        creerCampus(
          u(1000 + i),
          u(2000 + i),
          400000 + i,
          `ecole-taille-${i}`,
          `École Taille ${i}`,
          -4.78 - i * 0.001,
          11.86 + i * 0.001,
        ),
      );
    }
    for (const v of ['/ecoles/', '/recherche.json', '/carte/ecoles.geojson']) {
      const res = await req(v);
      expect(res.r.status, `${v} 25 écoles`).toBe(200);
      expect(res.heads, `${v} 25 écoles`).toBe(0);
      expect(res.corps, `${v} 25 écoles`).not.toMatch(/\/(?:medias|photos)\//);
      const cond = await req(v, { headers: { 'If-None-Match': res.r.headers.get('ETag')! } });
      expect([cond.r.status, cond.heads], `${v} 25 écoles cond`).toEqual([304, 0]);
    }
    campuses = originales;

    // 3. Panne API, panne stockage, retrait de 400002 (404 partout) puis rétablissement.
    apiCoupee = true;
    expect((await req(`/medias/${COUV_BETA}-carree.webp`)).r.status).toBe(503);
    expect((await req('/ecoles/complexe-beta-400002/')).r.status).toBe(503);
    apiCoupee = false;
    stockageCoupe = true;
    expect((await req(`/medias/${COUV_BETA}-carree.webp`)).r.status).toBe(503);
    stockageCoupe = false;
    expect((await req(`/medias/${COUV_BETA}-carree.webp`)).r.status).toBe(200);

    campuses[1]!.publiee = false;
    for (const p of [
      '/ecoles/complexe-beta-400002/',
      '/ecoles/complexe-beta-400002/photos/',
      `/medias/${LOGO_BETA}-logo.webp`,
      `/medias/${COUV_BETA}-carree.webp`,
      `/photos/${ENS_BETA}.webp`,
      '/partage/affiche/400002/',
      '/partage/ecoles/complexe-beta-400002.png',
    ]) {
      const res = await req(p);
      expect([res.r.status, res.r.headers.get('Cache-Control')], `retrait ${p}`).toEqual([
        404,
        'no-store',
      ]);
    }
    // Témoin 400001 : ses médias restent en 200.
    expect((await req(`/medias/${LOGO_TEMOIN}-logo.webp`)).r.status).toBe(200);
    expect((await req(`/medias/${COUV_TEMOIN}-couverture.webp`)).r.status).toBe(200);
    expect((await req(`/photos/${ENS_TEMOIN}.webp`)).r.status).toBe(200);

    campuses[1]!.publiee = true;
    expect((await req(`/medias/${COUV_BETA}-carree.webp`)).r.status).toBe(200);
    expect((await req('/partage/ecoles/complexe-beta-400002.png')).r.status).toBe(200);
  } finally {
    if (wrangler?.pid) {
      try {
        process.kill(-wrangler.pid);
      } catch {
        // Déjà arrêté.
      }
    }
    serveurApi.closeAllConnections?.();
    serveurApi.close();
    await new Promise((r) => setTimeout(r, 500));
  }
}, 120_000);
