// Lot 3a (ticket 314) : une version autorisée d'une image donne une seule préparation de ses variantes, réutilisable après un
// redémarrage, et jamais une image qui n'est plus autorisée. Images et dossiers fictifs.
import { mkdtemp, mkdir, readdir, rm, utimes, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createContext } from 'astro/middleware';
import sharp from 'sharp';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const ID_COUVERTURE = '97000000-0000-4000-8000-000000000001';
const ID_GALERIE = '98000000-0000-4000-8000-000000000001';
const ID_LOGO = '96000000-0000-4000-8000-000000000001';
const ID_ENSEIGNE = '94000000-0000-4000-8000-000000000001';

const image = (largeur = 900, hauteur = 600) =>
  sharp({ create: { width: largeur, height: hauteur, channels: 3, background: 'teal' } })
    .jpeg()
    .withMetadata({ orientation: 1 })
    .withExifMerge({ IFD0: { Artist: 'SECRET314' } })
    .toBuffer()
    .then((b) => new Uint8Array(b));

let dossier: string;
beforeEach(async () => {
  dossier = await mkdtemp(join(tmpdir(), 'variantes-'));
});
afterEach(async () => {
  vi.doUnmock('../../src/infra/index');
  vi.unstubAllEnvs();
  vi.resetModules();
  await rm(dossier, { recursive: true, force: true });
});

/** Un site fictif : une couverture, une galerie, un logo, une enseigne. `publics` décide ce que le catalogue autorise. */
function catalogue(source: Uint8Array) {
  const publics = new Map<string, string>([
    [ID_COUVERTURE, 'v1'],
    [ID_GALERIE, 'v1'],
    [ID_LOGO, 'v1'],
    [ID_ENSEIGNE, 'v1'],
  ]);
  const m = (id: string) => ({ id, sujet: 'batiment', legende: null, prisLe: null });
  const lectures: string[] = [];
  const faux = {
    publics,
    lectures,
    obtenirSite: vi.fn(async () => ({
      ecoles: [
        {
          id: 'site',
          photo: publics.has(ID_ENSEIGNE) ? { id: ID_ENSEIGNE, prisLe: null } : null,
          medias: {
            logo: publics.has(ID_LOGO) ? m(ID_LOGO) : null,
            couverture: publics.has(ID_COUVERTURE) ? m(ID_COUVERTURE) : null,
            galerie: publics.has(ID_GALERIE) ? [m(ID_GALERIE)] : [],
          },
          nouvelles: [],
        },
      ],
    })),
    obtenirMedia: vi.fn(async (id: string) => {
      lectures.push(id);
      if (!publics.has(id)) throw new Error('Image non publiée.');
      return source;
    }),
    obtenirPhotoPublique: vi.fn(async (id: string) => {
      lectures.push(id);
      if (!publics.has(id)) throw new Error('Photo non publiée.');
      return source;
    }),
    obtenirVersionMedia: vi.fn(async (id: string) => publics.get(id) ?? null),
    obtenirVersionPhotoPublique: vi.fn(async (id: string) => publics.get(id) ?? null),
    obtenirVersionsMedia: vi.fn(
      async (ids: readonly string[]) => new Map(ids.map((id) => [id, publics.get(id) ?? null])),
    ),
    obtenirVersionsPhotosPubliques: vi.fn(
      async (ids: readonly string[]) => new Map(ids.map((id) => [id, publics.get(id) ?? null])),
    ),
  };
  return faux;
}

type Faux = ReturnType<typeof catalogue>;

/** Une construction : chaque fichier que les routes statiques écrivent, dans un module neuf (un redémarrage). */
async function construire(faux: Faux) {
  vi.resetModules();
  vi.stubEnv('DEV', false);
  vi.doMock('../../src/infra/index', () => faux);
  const medias = await import('../../src/pages/medias/[fichier].webp');
  const photo = await import('../../src/pages/photos/[id].webp');
  const vignettes = await import('../../src/pages/photos/vignettes/[fichier].webp');
  const fichiers = new Map<string, Uint8Array>();
  const servir = async (
    route: {
      getStaticPaths: (o: never) => unknown;
      GET: (c: never) => Promise<Response> | Response;
    },
    prefixe: string,
    nom: (p: Record<string, string>) => string,
  ) => {
    const chemins = (await route.getStaticPaths({} as never)) as {
      params: Record<string, string>;
      props?: Record<string, unknown>;
    }[];
    // Astro sert les pages d'une route en parallèle : on reproduit des requêtes simultanées.
    await Promise.all(
      chemins.map(async ({ params, props }) => {
        const contexte = createContext({
          request: new Request(`https://exemple.invalid${prefixe}`),
          defaultLocale: 'fr',
          params,
        });
        Object.assign(contexte.props, props ?? {});
        const r = await route.GET(contexte as never);
        fichiers.set(prefixe + nom(params), new Uint8Array(await r.arrayBuffer()));
      }),
    );
  };
  await servir(medias, '/medias/', (p) => `${p['fichier']}.webp`);
  await servir(photo, '/photos/', (p) => `${p['id']}.webp`);
  await servir(vignettes, '/photos/vignettes/', (p) => `${p['fichier']}.webp`);
  return fichiers;
}

describe('les routes des images', () => {
  it('lisent une seule fois chaque version, pour tous ses formats', async () => {
    const faux = catalogue(await image());
    const fichiers = await construire(faux);
    expect(fichiers.size).toBe(1 + 3 + 2 + 3);
    const compte = (id: string) => faux.lectures.filter((l) => l === id).length;
    for (const id of [ID_COUVERTURE, ID_GALERIE, ID_LOGO, ID_ENSEIGNE]) expect(compte(id)).toBe(1);
    for (const [nom, octets] of fichiers) {
      const m = await sharp(octets).metadata();
      expect(m.format, nom).toBe('webp');
      expect(m.exif, nom).toBeUndefined();
      expect(Buffer.from(octets).includes('SECRET314'), nom).toBe(false);
    }
  });

  it('sans dépôt, relisent tout après un redémarrage (comportement par défaut)', async () => {
    const faux = catalogue(await image());
    await construire(faux);
    await construire(faux);
    expect(faux.lectures).toHaveLength(8);
  });

  it('avec le dépôt, ne relisent ni ne transforment rien après un redémarrage, octets identiques', async () => {
    vi.stubEnv('NTANOVA_VARIANTES', dossier);
    const faux = catalogue(await image());
    const premiere = await construire(faux);
    expect(faux.lectures).toHaveLength(4);
    vi.stubEnv('NTANOVA_VARIANTES', dossier);
    const seconde = await construire(faux);
    expect(faux.lectures).toHaveLength(4);
    expect([...seconde.keys()].sort()).toEqual([...premiere.keys()].sort());
    for (const [nom, octets] of premiere)
      expect(Buffer.compare(seconde.get(nom)!, octets), nom).toBe(0);
    // Le dépôt ne garde que des variantes : aucun original, aucune métadonnée.
    const tout = await readdir(dossier, { recursive: true });
    expect(tout.some((f) => /\.(jpe?g|png)$/i.test(f))).toBe(false);
  });

  it('un retrait efface ses variantes du dépôt et ses fichiers de la construction ; un rétablissement les rend', async () => {
    vi.stubEnv('NTANOVA_VARIANTES', dossier);
    const faux = catalogue(await image());
    await construire(faux);
    faux.publics.delete(ID_COUVERTURE);
    faux.publics.delete(ID_ENSEIGNE);
    vi.stubEnv('NTANOVA_VARIANTES', dossier);
    const apres = await construire(faux);
    for (const nom of apres.keys()) {
      expect(nom).not.toContain(ID_COUVERTURE);
      expect(nom).not.toContain(ID_ENSEIGNE);
    }
    const reste = await readdir(dossier, { recursive: true });
    expect(reste.some((f) => f.includes(ID_COUVERTURE) || f.includes(ID_ENSEIGNE))).toBe(false);
    faux.publics.set(ID_COUVERTURE, 'v1');
    vi.stubEnv('NTANOVA_VARIANTES', dossier);
    const retour = await construire(faux);
    expect(retour.has(`/medias/${ID_COUVERTURE}-couverture.webp`)).toBe(true);
  });
});

describe('le dépôt des variantes', () => {
  const recette = async (source: Uint8Array, formats: readonly string[]) => {
    const fichiers: Record<string, Uint8Array> = {};
    for (const f of formats)
      fichiers[f] = new Uint8Array(await sharp(source).resize(40).webp().toBuffer());
    return { fichiers, portrait: false };
  };

  async function preparateur(options: {
    version: (id: string) => Promise<string | null>;
    lire?: (id: string) => Promise<Uint8Array>;
    decliner?: typeof recette;
  }) {
    const { preparerVariantes, depotDossier } = await import('../../src/partage/variantes');
    const source = await image(60, 40);
    const lire = vi.fn(options.lire ?? (async () => source));
    const decliner = vi.fn(options.decliner ?? recette);
    const obtenir = preparerVariantes({
      genre: 'medias',
      depot: depotDossier(dossier),
      version: options.version,
      lire: (id) => lire(id),
      decliner,
    });
    return { obtenir, lire, decliner };
  }

  it('deux préparateurs simultanés sur le même dossier ne préparent qu’une fois', async () => {
    const version = async () => 'v1';
    let liberer!: () => void;
    const retenue = new Promise<void>((r) => (liberer = r));
    const a = await preparateur({
      version,
      decliner: async (s, f) => {
        await retenue;
        return recette(s, f);
      },
    });
    const b = await preparateur({ version });
    const pa = a.obtenir(ID_GALERIE, ['vignette', 'grande']);
    await vi.waitFor(async () =>
      expect(
        (await readdir(join(dossier, 'medias', ID_GALERIE))).some((f) => f.endsWith('.verrou')),
      ).toBe(true),
    );
    const pb = b.obtenir(ID_GALERIE, ['vignette', 'grande']);
    liberer();
    const [va, vb] = await Promise.all([pa, pb]);
    expect(a.decliner).toHaveBeenCalledTimes(1);
    expect(b.decliner).not.toHaveBeenCalled();
    expect(b.lire).not.toHaveBeenCalled();
    expect(Buffer.compare(va.fichiers['grande']!, vb.fichiers['grande']!)).toBe(0);
  });

  it('un échec entre deux variantes ne laisse rien de servi ; la reprise prépare tout', async () => {
    let fois = 0;
    const p = await preparateur({
      version: async () => 'v1',
      decliner: async (s, f) => {
        if (fois++ === 0) {
          await recette(s, f.slice(0, 1));
          throw new Error('Panne entre deux variantes');
        }
        return recette(s, f);
      },
    });
    await expect(p.obtenir(ID_GALERIE, ['vignette', 'grande'])).rejects.toThrow('Panne');
    expect(await readdir(dossier, { recursive: true })).not.toContainEqual(
      expect.stringMatching(/manifeste\.json$/),
    );
    const v = await p.obtenir(ID_GALERIE, ['vignette', 'grande']);
    expect(Object.keys(v.fichiers).sort()).toEqual(['grande', 'vignette']);
  });

  it('reprend après un arrêt brutal : verrou abandonné et dossier temporaire laissés', async () => {
    const base = join(dossier, 'medias', ID_GALERIE);
    await mkdir(base, { recursive: true });
    const p = await preparateur({ version: async () => 'v1' });
    const { cleVariantes } = await import('../../src/partage/variantes');
    const cle = cleVariantes('medias', ID_GALERIE, 'v1', ['vignette']);
    const verrou = join(dossier, `${cle}.verrou`);
    const temporaire = join(base, '.tmp-abandon');
    await mkdir(verrou);
    await mkdir(temporaire);
    await writeFile(join(temporaire, 'vignette.webp'), 'incomplet');
    const ancien = new Date(Date.now() - 10 * 60 * 1000);
    await utimes(verrou, ancien, ancien);
    await utimes(temporaire, ancien, ancien);
    const v = await p.obtenir(ID_GALERIE, ['vignette']);
    expect(v.fichiers['vignette']).toBeDefined();
    const restes = await readdir(base);
    expect(restes.some((f) => f.startsWith('.tmp-') || f.endsWith('.verrou'))).toBe(false);
  });

  it('une variante altérée dans le dépôt est refaite, jamais servie', async () => {
    const p = await preparateur({ version: async () => 'v1' });
    await p.obtenir(ID_GALERIE, ['vignette']);
    const { cleVariantes } = await import('../../src/partage/variantes');
    await writeFile(
      join(dossier, cleVariantes('medias', ID_GALERIE, 'v1', ['vignette']), 'vignette.webp'),
      'x',
    );
    const q = await preparateur({ version: async () => 'v1' });
    const v = await q.obtenir(ID_GALERIE, ['vignette']);
    expect(q.decliner).toHaveBeenCalledTimes(1);
    expect((await sharp(v.fichiers['vignette']!).metadata()).format).toBe('webp');
  });

  it('un remplacement prépare la nouvelle version et efface l’ancienne', async () => {
    let version = 'v1';
    const p = await preparateur({ version: async () => version });
    await p.obtenir(ID_GALERIE, ['vignette']);
    version = 'v2';
    const q = await preparateur({ version: async () => version });
    await q.obtenir(ID_GALERIE, ['vignette']);
    expect(q.decliner).toHaveBeenCalledTimes(1);
    const dossiers = (await readdir(join(dossier, 'medias', ID_GALERIE))).filter(
      (f) => !f.startsWith('.'),
    );
    expect(dossiers).toHaveLength(1);
    expect(dossiers[0]).toMatch(/^v2-/);
  });

  it('refus, retrait pendant le calcul et panne du contrôle : rien n’est rendu ni gardé', async () => {
    const refus = await preparateur({ version: async () => null });
    await expect(refus.obtenir(ID_GALERIE, ['vignette'])).rejects.toThrow(/autorisée/);
    expect(refus.lire).not.toHaveBeenCalled();

    let autorise = true;
    const retrait = await preparateur({
      version: async () => (autorise ? 'v1' : null),
      decliner: async (s, f) => {
        autorise = false;
        return recette(s, f);
      },
    });
    await expect(retrait.obtenir(ID_GALERIE, ['vignette'])).rejects.toThrow(/retirée|remplacée/);

    let appels = 0;
    const panne = await preparateur({
      version: async () => {
        if (appels++ > 0) throw new Error('Base injoignable');
        return 'v1';
      },
    });
    await expect(panne.obtenir(ID_GALERIE, ['vignette'])).rejects.toThrow('Base injoignable');
    expect(await readdir(dossier, { recursive: true })).not.toContainEqual(
      expect.stringMatching(/manifeste\.json$/),
    );
  });

  it('une variante déjà préparée n’est pas rendue si la version n’est plus autorisée', async () => {
    let version: string | null = 'v1';
    const p = await preparateur({ version: async () => version });
    await p.obtenir(ID_GALERIE, ['vignette']);
    version = null;
    const q = await preparateur({ version: async () => version });
    await expect(q.obtenir(ID_GALERIE, ['vignette'])).rejects.toThrow(/autorisée/);
    const r = await preparateur({
      version: async () => {
        throw new Error('Base injoignable');
      },
    });
    await expect(r.obtenir(ID_GALERIE, ['vignette'])).rejects.toThrow('Base injoignable');
  });

  it('refuse un dossier servi par le site', async () => {
    const { depotDossier } = await import('../../src/partage/variantes');
    expect(() => depotDossier(join(process.cwd(), 'dist', 'variantes'))).toThrow();
    expect(() => depotDossier(join(process.cwd(), 'public'))).toThrow();
    expect(() => depotDossier('relatif')).toThrow();
  });
});

describe('la version publique lue dans la projection', () => {
  it('suit les chemins, sans les révéler ; absente si l’image n’est pas publique', async () => {
    const { versionMedia, versionPhotoPublique } =
      await import('../../src/infra/supabase/versions-images');
    const lignes = new Map<string, unknown[]>();
    const lireTout = (async (chemin: string) => {
      const vue = chemin.split('?')[0]!;
      return lignes.get(vue) ?? [];
    }) as <T>(chemin: string) => Promise<T[]>;
    lignes.set('public_campus_media', [
      { storage_path: 'ecoles/a/plein.webp', thumb_path: 'ecoles/a/mini.webp' },
    ]);
    const v1 = await versionMedia(lireTout, ID_COUVERTURE);
    expect(v1).toMatch(/^[a-f0-9]{24}$/);
    expect(v1).not.toContain('ecoles');
    expect(await versionMedia(lireTout, ID_COUVERTURE)).toBe(v1);
    lignes.set('public_campus_media', [
      { storage_path: 'ecoles/a/autre.webp', thumb_path: 'ecoles/a/mini.webp' },
    ]);
    expect(await versionMedia(lireTout, ID_COUVERTURE)).not.toBe(v1);
    lignes.delete('public_campus_media');
    expect(await versionMedia(lireTout, ID_COUVERTURE)).toBeNull();
    lignes.set('public_campus_posts', [{ media_path: 'nouvelles/n.webp', media_thumb_path: null }]);
    expect(await versionMedia(lireTout, ID_COUVERTURE)).toMatch(/^[a-f0-9]{24}$/);
    expect(await versionPhotoPublique(lireTout, ID_ENSEIGNE)).toBeNull();
    await expect(versionMedia(lireTout, 'x&id=neq.0')).rejects.toThrow();
  });
  it('par lots : les mêmes versions qu’image par image, une lecture par lot de 100, les nouvelles pour le reste', async () => {
    const { versionMedia, versionsMedia, versionPhotoPublique, versionsPhotosPubliques } =
      await import('../../src/infra/supabase/versions-images');
    const id = (p: string, i: number) => `${p}-0000-4000-8000-${String(i).padStart(12, '0')}`;
    const medias = Array.from({ length: 120 }, (_, i) => ({
      id: id('9a000000', i),
      storage_path: `ecoles/${i}/plein.webp`,
      thumb_path: i % 2 ? null : `ecoles/${i}/mini.webp`,
    }));
    const posts = [
      { id: id('9d000000', 1), media_path: 'nouvelles/1.webp', media_thumb_path: null },
      { id: id('9d000000', 2), media_path: null, media_thumb_path: null },
    ];
    const photos = [{ id: ID_ENSEIGNE, storage_path: 'releves/e.webp' }];
    const chemins: string[] = [];
    const tables: Record<string, { id: string }[]> = {
      public_campus_media: medias,
      public_campus_posts: posts,
      public_campus_photos: photos,
    };
    const lireTout = (async (chemin: string) => {
      chemins.push(chemin);
      const [vue, requete] = chemin.split('?') as [string, string];
      const dans = /id=in\.\(([^)]*)\)/.exec(requete)?.[1]?.split(',');
      const egal = /id=eq\.([^&]*)/.exec(requete)?.[1];
      return (tables[vue] ?? []).filter((l) =>
        dans ? dans.includes(l.id) : l.id === egal || !egal,
      );
    }) as <T>(chemin: string) => Promise<T[]>;
    const ids = [...medias.map((m) => m.id), ...posts.map((n) => n.id), id('9a000000', 999)];
    const lues = await versionsMedia(lireTout, ids);
    // 123 images : deux lots pour les images d'école, les nouvelles lues seulement pour le second.
    expect(chemins.filter((c) => c.startsWith('public_campus_media'))).toHaveLength(2);
    expect(chemins.filter((c) => c.startsWith('public_campus_posts'))).toHaveLength(1);
    expect(chemins.every((c) => c.includes('&order=id'))).toBe(true);
    expect(lues.size).toBe(123);
    for (const i of ids) {
      chemins.length = 0;
      // La lecture unitaire ne filtre que la première ligne : n'en rendre qu'une.
      const une = (async (c: string) => (await lireTout(c)).slice(0, 1)) as typeof lireTout;
      expect(lues.get(i)).toBe(await versionMedia(une, i));
    }
    expect(lues.get(id('9d000000', 2))).toBeNull();
    expect(lues.get(id('9a000000', 999))).toBeNull();
    const enseignes = await versionsPhotosPubliques(lireTout, [ID_ENSEIGNE, id('93000000', 9)]);
    expect(enseignes.get(ID_ENSEIGNE)).toBe(await versionPhotoPublique(lireTout, ID_ENSEIGNE));
    expect(enseignes.get(id('93000000', 9))).toBeNull();
    await expect(versionsMedia(lireTout, [ID_COUVERTURE, 'x)&id=neq.0'])).rejects.toThrow();
    await expect(versionsPhotosPubliques(lireTout, ['x'])).rejects.toThrow();
  });
});
