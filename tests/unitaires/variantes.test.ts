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
const ICI = 'site:20000000-0000-4000-8000-000000000001';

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
          institutionId: 'etablissement',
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
      async (attendus: ReadonlyMap<string, string>) =>
        new Map([...attendus.keys()].map((id) => [id, publics.get(id) ?? null])),
    ),
    obtenirVersionsPhotosPubliques: vi.fn(
      async (attendus: ReadonlyMap<string, string>) =>
        new Map([...attendus.keys()].map((id) => [id, publics.get(id) ?? null])),
    ),
    obtenirSourceMedia: vi.fn(async () => undefined),
    obtenirSourcePhotoPublique: vi.fn(async () => undefined),
    verifierSourceMedia: vi.fn(async () => true),
    verifierSourcePhotoPublique: vi.fn(async () => true),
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
    const preparateur = preparerVariantes({
      genre: 'medias',
      depot: depotDossier(dossier),
      version: options.version,
      lire: (id) => lire(id),
      decliner,
    });
    const obtenir = (id: string, formats: readonly string[]) => preparateur(id, formats, ICI);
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

  it('un manifeste sans tous les formats demandés est refait, jamais servi (revue Gemini, correction du 13/12)', async () => {
    const p = await preparateur({ version: async () => 'v1' });
    await p.obtenir(ID_GALERIE, ['vignette']);
    const { cleVariantes } = await import('../../src/partage/variantes');
    await writeFile(
      join(dossier, cleVariantes('medias', ID_GALERIE, 'v1', ['vignette']), 'manifeste.json'),
      JSON.stringify({ portrait: false, fichiers: {} }),
    );
    const q = await preparateur({ version: async () => 'v1' });
    const v = await q.obtenir(ID_GALERIE, ['vignette']);
    expect(q.decliner).toHaveBeenCalledTimes(1);
    expect((await sharp(v.fichiers['vignette']!).metadata()).format).toBe('webp');
    // Réparé dans le dépôt : la construction suivante ne recalcule plus.
    const r = await preparateur({ version: async () => 'v1' });
    await r.obtenir(ID_GALERIE, ['vignette']);
    expect(r.decliner).not.toHaveBeenCalled();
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
  const SITE_A = '20000000-0000-4000-8000-00000000000a';
  const SITE_B = '20000000-0000-4000-8000-00000000000b';
  const ETABLISSEMENT = '10000000-0000-4000-8000-00000000000a';
  const ID_NOUVELLE = '9d000000-0000-4000-8000-000000000001';
  type Ligne = Record<string, string | null>;

  /** Les trois vues telles que la base les sert, et chaque requête reçue. */
  function base() {
    const tables: Record<string, Ligne[]> = {
      public_campus_media: [],
      public_campus_posts: [],
      public_campus_photos: [],
    };
    const chemins: string[] = [];
    const lireTout = (async (chemin: string) => {
      chemins.push(chemin);
      const [vue, requete] = chemin.split('?') as [string, string];
      const dans = /id=in\.\(([^)]*)\)/.exec(requete)?.[1]?.split(',');
      const egal = /id=eq\.([^&]*)/.exec(requete)?.[1];
      return (tables[vue] ?? []).filter((l) => (dans ? dans.includes(l['id']!) : l['id'] === egal));
    }) as <T>(chemin: string) => Promise<T[]>;
    return { tables, chemins, lireTout };
  }

  it('suit les chemins et le rattachement, sans les révéler ; nulle pour une autre fiche ou une image non publique', async () => {
    const { versionMedia, versionPhotoPublique } =
      await import('../../src/infra/supabase/versions-images');
    const { tables, chemins, lireTout } = base();
    const couverture: Ligne = {
      id: ID_COUVERTURE,
      campus_id: SITE_A,
      institution_id: null,
      kind: 'cover',
      storage_path: 'ecoles/a/plein.webp',
      thumb_path: 'ecoles/a/mini.webp',
    };
    tables['public_campus_media'] = [couverture];
    const v1 = await versionMedia(lireTout, ID_COUVERTURE, `site:${SITE_A}`);
    expect(v1).toMatch(/^[a-f0-9]{24}$/);
    expect(v1).not.toContain('ecoles');
    expect(await versionMedia(lireTout, ID_COUVERTURE, `site:${SITE_A}`)).toBe(v1);
    // Un autre chemin : une autre version.
    couverture['storage_path'] = 'ecoles/a/autre.webp';
    const v2 = await versionMedia(lireTout, ID_COUVERTURE, `site:${SITE_A}`);
    expect(v2).not.toBe(v1);
    // Le même chemin rattaché à un autre site : rien pour la fiche A, une autre version pour B.
    couverture['campus_id'] = SITE_B;
    expect(await versionMedia(lireTout, ID_COUVERTURE, `site:${SITE_A}`)).toBeNull();
    const vb = await versionMedia(lireTout, ID_COUVERTURE, `site:${SITE_B}`);
    expect(vb).toMatch(/^[a-f0-9]{24}$/);
    expect(vb).not.toBe(v2);
    tables['public_campus_media'] = [];
    expect(await versionMedia(lireTout, ID_COUVERTURE, `site:${SITE_B}`)).toBeNull();
    // Le logo appartient à l'établissement, pour chacun de ses sites ; jamais à un site.
    tables['public_campus_media'] = [
      {
        id: ID_LOGO,
        campus_id: null,
        institution_id: ETABLISSEMENT,
        kind: 'logo',
        storage_path: 'logos/l.webp',
        thumb_path: null,
      },
    ];
    expect(await versionMedia(lireTout, ID_LOGO, `etablissement:${ETABLISSEMENT}`)).toMatch(
      /^[a-f0-9]{24}$/,
    );
    expect(await versionMedia(lireTout, ID_LOGO, `site:${SITE_A}`)).toBeNull();
    // La photo d'enseigne appartient à son site.
    const photo: Ligne = { id: ID_ENSEIGNE, campus_id: SITE_A, storage_path: 'releves/e.webp' };
    tables['public_campus_photos'] = [photo];
    expect(await versionPhotoPublique(lireTout, ID_ENSEIGNE, `site:${SITE_A}`)).toMatch(
      /^[a-f0-9]{24}$/,
    );
    photo['campus_id'] = SITE_B;
    expect(await versionPhotoPublique(lireTout, ID_ENSEIGNE, `site:${SITE_A}`)).toBeNull();
    // L'image d'une nouvelle se lit dans les seules nouvelles, en une requête, sous l'identifiant de la nouvelle.
    const nouvelle: Ligne = {
      id: ID_NOUVELLE,
      campus_id: SITE_A,
      media_path: 'nouvelles/n.webp',
      media_thumb_path: null,
    };
    tables['public_campus_posts'] = [nouvelle];
    chemins.length = 0;
    expect(await versionMedia(lireTout, ID_NOUVELLE, `nouvelle:${SITE_A}`)).toMatch(
      /^[a-f0-9]{24}$/,
    );
    expect(chemins.map((c) => c.split('?')[0])).toEqual(['public_campus_posts']);
    expect(await versionMedia(lireTout, ID_NOUVELLE, `site:${SITE_A}`)).toBeNull();
    nouvelle['campus_id'] = SITE_B;
    expect(await versionMedia(lireTout, ID_NOUVELLE, `nouvelle:${SITE_A}`)).toBeNull();
    nouvelle['campus_id'] = SITE_A;
    nouvelle['media_path'] = null;
    expect(await versionMedia(lireTout, ID_NOUVELLE, `nouvelle:${SITE_A}`)).toBeNull();
    // Un identifiant ou un rattachement douteux n'atteint jamais la base.
    chemins.length = 0;
    await expect(versionMedia(lireTout, 'x&id=neq.0', `site:${SITE_A}`)).rejects.toThrow();
    await expect(versionMedia(lireTout, ID_COUVERTURE, 'site:x)&or=(')).rejects.toThrow();
    await expect(versionMedia(lireTout, ID_COUVERTURE, undefined as never)).rejects.toThrow();
    await expect(
      versionPhotoPublique(lireTout, ID_ENSEIGNE, 'nouvelle:' + SITE_A),
    ).rejects.toThrow();
    expect(chemins).toEqual([]);
  });

  it('par lots : les mêmes versions qu’image par image ; un transfert ou une absence dans le second lot ; les nouvelles à part', async () => {
    const { versionMedia, versionsMedia, versionPhotoPublique, versionsPhotosPubliques } =
      await import('../../src/infra/supabase/versions-images');
    const id = (p: string, i: number) => `${p}-0000-4000-8000-${String(i).padStart(12, '0')}`;
    const { tables, chemins, lireTout } = base();
    const medias: Ligne[] = Array.from({ length: 150 }, (_, i) => ({
      id: id('9a000000', i),
      campus_id: i % 3 ? SITE_A : null,
      institution_id: i % 3 ? null : ETABLISSEMENT,
      kind: i % 3 ? 'gallery' : 'logo',
      storage_path: `ecoles/${i}/plein.webp`,
      thumb_path: i % 2 ? null : `ecoles/${i}/mini.webp`,
    }));
    tables['public_campus_media'] = medias;
    tables['public_campus_posts'] = [
      { id: id('9d000000', 1), campus_id: SITE_A, media_path: 'n/1.webp', media_thumb_path: null },
      { id: id('9d000000', 2), campus_id: SITE_A, media_path: null, media_thumb_path: null },
    ];
    const attendus = new Map<string, string>([
      ...medias.map(
        (l) =>
          [
            l['id']!,
            l['kind'] === 'logo' ? `etablissement:${ETABLISSEMENT}` : `site:${SITE_A}`,
          ] as [string, string],
      ),
      [id('9d000000', 1), `nouvelle:${SITE_A}`],
      [id('9d000000', 2), `nouvelle:${SITE_A}`],
      [id('9a000000', 999), `site:${SITE_A}`],
    ]);
    const lues = await versionsMedia(lireTout, attendus);
    // 153 images : deux lots d'images d'école, un lot de nouvelles.
    expect(chemins.filter((c) => c.startsWith('public_campus_media'))).toHaveLength(2);
    expect(chemins.filter((c) => c.startsWith('public_campus_posts'))).toHaveLength(1);
    expect(chemins.every((c) => c.includes('&order=id'))).toBe(true);
    expect(lues.size).toBe(153);
    for (const [i, a] of attendus) expect(lues.get(i), i).toBe(await versionMedia(lireTout, i, a));
    expect(lues.get(id('9a000000', 0))).not.toBeNull();
    expect(lues.get(id('9d000000', 2))).toBeNull();
    expect(lues.get(id('9a000000', 999))).toBeNull();
    // Dans le second lot, une image passe à un autre site sans changer de chemin, une autre disparaît.
    medias[121]!['campus_id'] = SITE_B;
    tables['public_campus_media'] = medias.filter((l) => l['id'] !== id('9a000000', 130));
    const apres = await versionsMedia(lireTout, attendus);
    expect(apres.get(id('9a000000', 121))).toBeNull();
    expect(apres.get(id('9a000000', 130))).toBeNull();
    expect(apres.get(id('9a000000', 122))).toBe(lues.get(id('9a000000', 122)));
    expect([...apres.values()].filter((v) => v === null)).toHaveLength(4);
    // Les enseignes, par site.
    const photo: Ligne = { id: ID_ENSEIGNE, campus_id: SITE_A, storage_path: 'releves/e.webp' };
    tables['public_campus_photos'] = [photo];
    const deux = new Map([
      [ID_ENSEIGNE, `site:${SITE_A}`],
      [id('93000000', 9), `site:${SITE_A}`],
    ]);
    const enseignes = await versionsPhotosPubliques(lireTout, deux);
    expect(enseignes.get(ID_ENSEIGNE)).toBe(
      await versionPhotoPublique(lireTout, ID_ENSEIGNE, `site:${SITE_A}`),
    );
    expect(enseignes.get(id('93000000', 9))).toBeNull();
    photo['campus_id'] = SITE_B;
    expect((await versionsPhotosPubliques(lireTout, deux)).get(ID_ENSEIGNE)).toBeNull();
    await expect(
      versionsMedia(
        lireTout,
        new Map([
          [ID_COUVERTURE, `site:${SITE_A}`],
          ['x)&id=neq.0', `site:${SITE_A}`],
        ]),
      ),
    ).rejects.toThrow();
    await expect(versionsMedia(lireTout, new Map([[ID_COUVERTURE, 'site:x)']]))).rejects.toThrow();
    await expect(
      versionsPhotosPubliques(lireTout, new Map([['x', `site:${SITE_A}`]])),
    ).rejects.toThrow();
  });

  it('l’adaptateur télécharge les chemins de la version qu’il vient de lire, sans les redemander ; sinon il les relit', async () => {
    const { creerCatalogue } = await import('../../src/infra/supabase/catalogue');
    const requetes: string[] = [];
    const lignes: Record<string, Ligne[]> = {
      public_campus_media: [
        {
          id: ID_COUVERTURE,
          campus_id: SITE_A,
          institution_id: null,
          kind: 'cover',
          storage_path: 'ecoles/a/plein.webp',
          thumb_path: 'ecoles/a/mini.webp',
        },
      ],
      public_campus_posts: [
        {
          id: ID_NOUVELLE,
          campus_id: SITE_A,
          media_path: 'nouvelles/n.webp',
          media_thumb_path: null,
        },
      ],
      public_campus_photos: [
        { id: ID_ENSEIGNE, campus_id: SITE_A, storage_path: 'releves/e.webp' },
      ],
    };
    // Un faux transport local : la base et le stockage répondent, chaque requête est comptée.
    vi.stubGlobal('fetch', async (adresse: string | URL) => {
      const u = new URL(String(adresse));
      requetes.push(decodeURIComponent(u.pathname));
      const objet = '/storage/v1/object/releves/';
      if (u.pathname.startsWith(objet))
        return new Response(new Uint8Array(Buffer.from(u.pathname.slice(objet.length))));
      const vue = u.pathname.slice('/rest/v1/'.length);
      const filtre = u.searchParams.get('id') ?? '';
      const ids = filtre.startsWith('in.(') ? filtre.slice(4, -1).split(',') : [filtre.slice(3)];
      return Response.json((lignes[vue] ?? []).filter((l) => ids.includes(l['id']!)));
    });
    try {
      // Deux adaptateurs, comme deux appels à `obtenirCatalogue()` pendant la construction.
      const lecture = () => creerCatalogue('https://base.invalid', 'cle-publique');
      const v = await lecture().versionMedia!(ID_COUVERTURE, `site:${SITE_A}`);
      expect(requetes).toEqual(['/rest/v1/public_campus_media']);
      requetes.length = 0;
      const plein = await lecture().lireMedia!(ID_COUVERTURE, false, v!);
      expect(Buffer.from(plein).toString()).toBe('ecoles/a/plein.webp');
      expect(Buffer.from(await lecture().lireMedia!(ID_COUVERTURE, true, v!)).toString()).toBe(
        'ecoles/a/mini.webp',
      );
      expect(requetes).toEqual([
        '/storage/v1/object/releves/ecoles/a/plein.webp',
        '/storage/v1/object/releves/ecoles/a/mini.webp',
      ]);
      // La nouvelle : une requête pour la version, puis le seul téléchargement.
      requetes.length = 0;
      const vn = await lecture().versionMedia!(ID_NOUVELLE, `nouvelle:${SITE_A}`);
      await lecture().lireMedia!(ID_NOUVELLE, true, vn!);
      expect(requetes).toEqual([
        '/rest/v1/public_campus_posts',
        '/storage/v1/object/releves/nouvelles/n.webp',
      ]);
      // L'enseigne, de même, et par lot.
      requetes.length = 0;
      const ve = (
        await lecture().versionsPhotosPubliques!(new Map([[ID_ENSEIGNE, `site:${SITE_A}`]]))
      ).get(ID_ENSEIGNE);
      await lecture().lirePhotoPublique!(ID_ENSEIGNE, ve!);
      expect(requetes).toEqual([
        '/rest/v1/public_campus_photos',
        '/storage/v1/object/releves/releves/e.webp',
      ]);
      // Une version que l'adaptateur n'a pas lue : il relit les chemins, comme sans version.
      requetes.length = 0;
      expect(
        Buffer.from(await lecture().lireMedia!(ID_COUVERTURE, false, 'autre')).toString(),
      ).toBe('ecoles/a/plein.webp');
      expect(Buffer.from(await lecture().lireMedia!(ID_COUVERTURE, false)).toString()).toBe(
        'ecoles/a/plein.webp',
      );
      expect(requetes.filter((r) => r.startsWith('/rest/'))).toHaveLength(2);
    } finally {
      vi.unstubAllGlobals();
    }
  });

  it('V2 (ticket 316) : le dépôt NTANOVA_VARIANTES vérifie l’ETag fort du stockage, rejette un écrasement au même chemin et ne cache jamais sans preuve forte', async () => {
    const { creerCatalogue } = await import('../../src/infra/supabase/catalogue');
    const { depotDossier, preparerVariantes } = await import('../../src/partage/variantes');
    const { aUnePreuveDeSource, empreinteDeSource } = await import('../../src/modele/image-servie');
    const bleu = new Uint8Array(
      await sharp({
        create: { width: 40, height: 40, channels: 3, background: { r: 0, g: 0, b: 255 } },
      })
        .png()
        .toBuffer(),
    );
    const vert = new Uint8Array(
      await sharp({
        create: { width: 40, height: 40, channels: 3, background: { r: 0, g: 255, b: 0 } },
      })
        .png()
        .toBuffer(),
    );
    let octetsCourants = bleu;
    let entetesCourants: Record<string, string> = { ETag: '"etag-bleu"' };
    const appels: string[] = [];
    const cheminStockage = 'ecoles/400002/logo.png';
    const ligne = {
      id: ID_LOGO,
      campus_id: null,
      institution_id: ETABLISSEMENT,
      kind: 'logo',
      storage_path: cheminStockage,
      thumb_path: null,
    };
    const attendu = `etablissement:${ETABLISSEMENT}`;
    vi.stubGlobal('fetch', async (adresse: string | URL, init?: RequestInit) => {
      const u = new URL(String(adresse));
      const methode = init?.method ?? 'GET';
      appels.push(`${methode} ${u.pathname}`);
      if (u.pathname === `/storage/v1/object/releves/${cheminStockage}`) {
        return new Response(methode === 'HEAD' ? null : octetsCourants, {
          status: 200,
          headers: entetesCourants,
        });
      }
      if (u.pathname.endsWith('/public_campus_media')) return Response.json([ligne]);
      return Response.json([]);
    });
    const releve = { sources: new Map(), sourcesInvalides: new Set<string>() };
    const REG = Symbol.for('ntanova.publication-images');
    (globalThis as Record<symbol, unknown>)[REG] = releve;
    try {
      const fairePreparateur = () => {
        const cat = creerCatalogue('https://stockage-v2.invalid', 'cle-publique');
        return preparerVariantes({
          genre: 'medias',
          depot: depotDossier(dossier),
          version: (id, a) => cat.versionMedia!(id, a),
          lire: (id, _f, v) => cat.lireMedia!(id, false, v),
          verifierSource: async (id, v, s) =>
            aUnePreuveDeSource(s) ? cat.verifierSourceMedia!(id, v, s) : false,
          sourceLue: async (id, v) => cat.sourceMedia!(id, v),
          decliner: async (src, fmts) => ({
            portrait: false,
            fichiers: Object.fromEntries(
              await Promise.all(
                fmts.map(async (f) => [f, new Uint8Array(await sharp(src).webp().toBuffer())]),
              ),
            ),
          }),
        });
      };

      // 1. Construction 1 avec ETag fort -> télécharge, met en dépôt avec preuve et alimente `releve.sources`.
      const v1 = await fairePreparateur()(ID_LOGO, ['logo'], attendu);
      expect(appels.filter((a) => a.startsWith('GET /storage/'))).toHaveLength(1);
      expect(releve.sources.get(`medias/${ID_LOGO}`)).toEqual({
        plein: await empreinteDeSource('etag:"etag-bleu"'),
      });

      // 2. Construction 2 (redémarrage) avec le même ETag fort -> succès dépôt (0 GET, 1 HEAD), `releve.sources` toujours alimenté.
      appels.length = 0;
      releve.sources.clear();
      const v2 = await fairePreparateur()(ID_LOGO, ['logo'], attendu);
      expect(appels.filter((a) => a.startsWith('GET /storage/'))).toHaveLength(0);
      expect(appels.filter((a) => a.startsWith('HEAD /storage/'))).toHaveLength(1);
      expect(Buffer.compare(v2.fichiers['logo']!, v1.fichiers['logo']!)).toBe(0);
      expect(releve.sources.get(`medias/${ID_LOGO}`)).toEqual({
        plein: await empreinteDeSource('etag:"etag-bleu"'),
      });

      // 3. Remplacement bleu -> vert au même chemin, SQL inchangé, ETag fort changé -> HEAD rejette le dépôt, re-télécharge le vert.
      octetsCourants = vert;
      entetesCourants = { ETag: '"etag-vert"' };
      appels.length = 0;
      releve.sources.clear();
      const v3 = await fairePreparateur()(ID_LOGO, ['logo'], attendu);
      expect(appels.filter((a) => a.startsWith('HEAD /storage/'))).toHaveLength(1);
      expect(appels.filter((a) => a.startsWith('GET /storage/'))).toHaveLength(1);
      expect(Buffer.compare(v3.fichiers['logo']!, v1.fichiers['logo']!)).not.toBe(0);
      expect(releve.sources.get(`medias/${ID_LOGO}`)).toEqual({
        plein: await empreinteDeSource('etag:"etag-vert"'),
      });

      // 4. Ancienne entrée de dépôt sans champ `source` -> jamais réutilisée, re-téléchargée.
      const dossierImage = join(dossier, 'medias', ID_LOGO);
      const [entree] = await readdir(dossierImage);
      const fichierManifeste = join(dossierImage, entree!, 'manifeste.json');
      const brut = JSON.parse(
        await (await import('node:fs/promises')).readFile(fichierManifeste, 'utf8'),
      );
      delete brut.source;
      await writeFile(fichierManifeste, JSON.stringify(brut));
      appels.length = 0;
      await fairePreparateur()(ID_LOGO, ['logo'], attendu);
      expect(appels.filter((a) => a.startsWith('GET /storage/'))).toHaveLength(1);

      // 5. Stockage sans ETag fort (absent, ETag faible, date+taille) -> jamais mis en dépôt et `releve.sources` reste vide.
      for (const headersInvalides of [
        {},
        { ETag: 'W/"etag-vert"' },
        { 'Last-Modified': 'Mon, 14 Dec 2026 00:00:00 GMT' },
        {
          'Last-Modified': 'Mon, 14 Dec 2026 00:00:00 GMT',
          'Content-Length': String(vert.length),
        },
      ] as Record<string, string>[]) {
        await rm(dossierImage, { recursive: true, force: true });
        entetesCourants = headersInvalides;
        releve.sources.clear();
        releve.sourcesInvalides.clear();
        await fairePreparateur()(ID_LOGO, ['logo'], attendu);
        expect(releve.sources.has(`medias/${ID_LOGO}`)).toBe(false);
        const restes = await readdir(dossierImage).catch(() => []);
        expect(restes.filter((n) => !n.endsWith('.verrou'))).toEqual([]);
      }
    } finally {
      delete (globalThis as Record<symbol, unknown>)[REG];
      vi.unstubAllGlobals();
    }
  });
});
