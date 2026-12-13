// Lot 3a (ticket 314), revue du pilote : réutiliser des octets ne vaut jamais autorisation. Chaque rendu relit la version
// publique, avec ou sans dépôt ; une image retirée ou remplacée pendant la construction, même après son dernier format, fait
// échouer la construction. Images, octets témoins et dossiers fictifs.
import { mkdtemp, mkdir, readdir, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createContext } from 'astro/middleware';
import sharp from 'sharp';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { controlerLesImages } from '../../outils/controle-variantes.mjs';
import {
  depotDossier,
  preparerVariantes,
  type DepotVariantes,
  type Variantes,
} from '../../src/partage/variantes';

const ID_A = '97000000-0000-4000-8000-00000000000a';
const ID_B = '97000000-0000-4000-8000-00000000000b';
const REGISTRE = Symbol.for('ntanova.controles-variantes');

let dossier: string;
beforeEach(async () => {
  dossier = await mkdtemp(join(tmpdir(), 'variantes-droits-'));
  delete (globalThis as Record<symbol, unknown>)[REGISTRE];
});
afterEach(async () => {
  vi.doUnmock('../../src/infra/index');
  vi.unstubAllEnvs();
  vi.resetModules();
  delete (globalThis as Record<symbol, unknown>)[REGISTRE];
  await rm(dossier, { recursive: true, force: true });
});

/** Des octets témoins : la « variante » rend la source telle quelle, pour voir laquelle a servi. */
const temoin = async (source: Uint8Array, formats: readonly string[]): Promise<Variantes> => ({
  fichiers: Object.fromEntries(formats.map((f) => [f, source])),
  portrait: false,
});
const texte = (v: Variantes, format = 'carree') => Buffer.from(v.fichiers[format]!).toString();
const FORMATS = ['couverture', 'carree'] as const;

/** Un catalogue dont on change les droits : `droits.get(id)` est la version publique, absente si retirée, 'panne' si injoignable. */
function preparateur(depot: DepotVariantes | null, droits: Map<string, string>) {
  const lectures: string[] = [];
  const controles: string[] = [];
  const obtenir = preparerVariantes({
    genre: 'medias',
    depot,
    version: async (id) => {
      controles.push(id);
      const v = droits.get(id) ?? null;
      if (v === 'panne') throw new Error('Base injoignable');
      return v;
    },
    lire: async (id) => {
      lectures.push(id);
      return new Uint8Array(Buffer.from(`${id.slice(-1)}:${droits.get(id)}`));
    },
    decliner: temoin,
  });
  return { obtenir, lectures, controles };
}

describe.each([
  ['sans dépôt', () => null],
  ['avec le dépôt', () => depotDossier(dossier)],
])('à préparateur constant, %s', (_, depot) => {
  it('refus, panne puis remplacement : jamais l’ancienne version', async () => {
    const droits = new Map([[ID_A, 'a']]);
    const p = preparateur(depot(), droits);
    expect(texte(await p.obtenir(ID_A, FORMATS))).toBe('a:a');
    droits.delete(ID_A);
    await expect(p.obtenir(ID_A, FORMATS)).rejects.toThrow(/autorisée/);
    droits.set(ID_A, 'panne');
    await expect(p.obtenir(ID_A, FORMATS)).rejects.toThrow('Base injoignable');
    droits.set(ID_A, 'b');
    expect(texte(await p.obtenir(ID_A, FORMATS))).toBe('a:b');
    // Une seule lecture de la source par version.
    expect(p.lectures).toEqual([ID_A, ID_A]);
  });

  it('deux écoles aux droits distincts, même version : chacune ses octets, le retrait de l’une n’ouvre rien à l’autre', async () => {
    const droits = new Map([
      [ID_A, 'v1'],
      [ID_B, 'v1'],
    ]);
    const p = preparateur(depot(), droits);
    expect(texte(await p.obtenir(ID_A, FORMATS))).toBe('a:v1');
    expect(texte(await p.obtenir(ID_B, FORMATS))).toBe('b:v1');
    droits.delete(ID_B);
    await expect(p.obtenir(ID_B, FORMATS)).rejects.toThrow(/autorisée/);
    expect(texte(await p.obtenir(ID_A, FORMATS))).toBe('a:v1');
    expect(await p.obtenir.controler()).toEqual([ID_B]);
  });

  it('une ancienne tâche, remplacée pendant son calcul, ne rend ni ne garde rien ; la nouvelle rend B', async () => {
    const droits = new Map([[ID_A, 'a']]);
    let liberer!: () => void;
    const retenue = new Promise<void>((r) => (liberer = r));
    let enCours = false;
    const d = depot();
    const obtenir = preparerVariantes({
      genre: 'medias',
      depot: d,
      version: async (id) => droits.get(id) ?? null,
      lire: async (id) => new Uint8Array(Buffer.from(`${droits.get(id)}`)),
      decliner: async (s, f) => {
        if (Buffer.from(s).toString() === 'a') {
          enCours = true;
          await retenue;
        }
        return temoin(s, f);
      },
    });
    const ancienne = obtenir(ID_A, FORMATS);
    await vi.waitFor(() => expect(enCours).toBe(true));
    droits.set(ID_A, 'b');
    const nouvelle = obtenir(ID_A, FORMATS);
    liberer();
    await expect(ancienne).rejects.toThrow(/retirée|remplacée/);
    expect(texte(await nouvelle)).toBe('b');
    if (d) {
      const restes = (await readdir(dossier, { recursive: true })).filter((f) =>
        f.endsWith('manifeste.json'),
      );
      expect(restes).toHaveLength(1);
    }
  });
});

describe('le dépôt partagé', () => {
  it('après l’attente du verrou, une préparation terminée par un autre n’est pas rendue si le droit a disparu', async () => {
    const droits = new Map([[ID_A, 'b']]);
    const vrai = depotDossier(dossier);
    // Un autre processus a préparé B.
    await preparateur(vrai, droits).obtenir(ID_A, FORMATS);
    let tour = 0;
    const concurrent = preparateur(
      {
        ...vrai,
        lire: async (cle) => (++tour === 1 ? null : vrai.lire(cle)),
        reserver: async (cle) => {
          droits.delete(ID_A);
          return vrai.reserver(cle);
        },
      },
      droits,
    );
    await expect(concurrent.obtenir(ID_A, FORMATS)).rejects.toThrow(/retirée|remplacée/);
  });
});

describe('le contrôle final des images produites', () => {
  it('signale une image retirée ou remplacée après son dernier format, et lève sur une panne', async () => {
    const droits = new Map([
      [ID_A, 'v1'],
      [ID_B, 'v1'],
    ]);
    const p = preparateur(null, droits);
    await p.obtenir(ID_A, FORMATS);
    await p.obtenir(ID_B, FORMATS);
    expect(await p.obtenir.controler()).toEqual([]);
    droits.delete(ID_A);
    droits.set(ID_B, 'v2');
    expect((await p.obtenir.controler()).sort()).toEqual([ID_A, ID_B]);
    droits.set(ID_A, 'panne');
    await expect(p.obtenir.controler()).rejects.toThrow('Base injoignable');
  });

  it('une image rendue sous deux versions dans la même construction est signalée', async () => {
    const droits = new Map([[ID_A, 'v1']]);
    const p = preparateur(null, droits);
    await p.obtenir(ID_A, ['couverture']);
    droits.set(ID_A, 'v2');
    await p.obtenir(ID_A, ['carree']);
    expect(await p.obtenir.controler()).toEqual([ID_A]);
  });

  it('après la construction : efface les fichiers signalés et refuse ; sans contrôle inscrit, refuse aussi', async () => {
    const racine = join(dossier, 'dist');
    await mkdir(join(racine, 'medias'), { recursive: true });
    await mkdir(join(racine, 'photos', 'vignettes'), { recursive: true });
    const poser = async () => {
      for (const f of [
        `medias/${ID_A}-couverture.webp`,
        `medias/${ID_A}-carree.webp`,
        `medias/${ID_B}-carree.webp`,
        `photos/${ID_A}.webp`,
        `photos/vignettes/${ID_A}-large.webp`,
      ])
        await writeFile(join(racine, f), 'x');
    };
    const webp = async () =>
      (await readdir(racine, { recursive: true })).filter((f) => f.endsWith('.webp'));
    await poser();
    await expect(controlerLesImages(racine, undefined)).rejects.toThrow(/indisponible/);
    expect(await webp()).toEqual([]);
    await poser();
    expect(await controlerLesImages(racine, new Map([['medias', async () => []]]))).toBe(5);
    const registre = new Map([['medias', async () => [ID_A]]]);
    await expect(controlerLesImages(racine, registre)).rejects.toThrow(/retirée|remplacée/);
    const reste = await readdir(racine, { recursive: true });
    expect(reste.filter((f) => f.includes(ID_A))).toEqual([]);
    expect(reste).toContain(join('medias', `${ID_B}-carree.webp`));
    // Une panne du contrôle ne laisse aucune image dans la construction.
    const panne = new Map([
      [
        'medias',
        async () => {
          throw new Error('Base injoignable');
        },
      ],
    ]);
    await expect(controlerLesImages(racine, panne)).rejects.toThrow();
    expect(await webp()).toEqual([]);
    // Rien à contrôler : rien à dire.
    expect(await controlerLesImages(join(dossier, 'vide'), undefined)).toBe(0);
  });
});

describe('les routes statiques des images', () => {
  async function route(droits: Map<string, string>, dev = false) {
    const source = new Uint8Array(
      await sharp({ create: { width: 900, height: 600, channels: 3, background: 'teal' } })
        .jpeg()
        .toBuffer(),
    );
    const m = { id: ID_A, sujet: 'batiment', legende: null, prisLe: null };
    const faux = {
      obtenirSite: vi.fn(async () => ({
        ecoles: [{ id: 'site', medias: { logo: null, couverture: m, galerie: [] }, nouvelles: [] }],
      })),
      obtenirMedia: vi.fn(async () => source),
      obtenirVersionMedia: vi.fn(async (id: string) => droits.get(id) ?? null),
      obtenirPhotoPublique: vi.fn(),
      obtenirVersionPhotoPublique: vi.fn(),
    };
    vi.resetModules();
    vi.stubEnv('DEV', dev);
    vi.doMock('../../src/infra/index', () => faux);
    const medias = await import('../../src/pages/medias/[fichier].webp');
    const chemins = (await (medias.getStaticPaths as (o: never) => unknown)({} as never)) as {
      params: Record<string, string>;
      props: Record<string, unknown>;
    }[];
    const rendre = async (i: number) => {
      const contexte = createContext({
        request: new Request('https://exemple.invalid/medias/'),
        defaultLocale: 'fr',
        params: chemins[i]!.params,
      });
      Object.assign(contexte.props, chemins[i]!.props);
      return medias.GET(contexte as never);
    };
    return { chemins, rendre, faux };
  }

  it('sans dépôt, un retrait entre deux formats d’une couverture arrête la construction', async () => {
    const droits = new Map([[ID_A, 'v1']]);
    const { chemins, rendre, faux } = await route(droits);
    expect(chemins).toHaveLength(3);
    expect((await rendre(0)).status).toBe(200);
    droits.delete(ID_A);
    await expect(rendre(1)).rejects.toThrow(/autorisée/);
    expect(faux.obtenirMedia).toHaveBeenCalledTimes(1);
  });

  it.each([
    ['construction', false],
    ['construction sous NODE_ENV=test (chemin de développement)', true],
  ])('%s : un retrait après le dernier format est refusé par le contrôle final', async (_, dev) => {
    const droits = new Map([[ID_A, 'v1']]);
    const { chemins, rendre } = await route(droits, dev);
    for (let i = 0; i < chemins.length; i++) await rendre(i);
    droits.delete(ID_A);
    const registre = (globalThis as Record<symbol, Map<string, () => Promise<string[]>>>)[REGISTRE];
    expect(registre?.has('medias')).toBe(true);
    expect(await registre!.get('medias')!()).toEqual([ID_A]);
  });
});
