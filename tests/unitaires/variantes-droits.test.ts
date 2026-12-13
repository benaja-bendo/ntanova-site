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
    expect((await p.obtenir.controler()).signalees).toEqual([ID_B]);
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
    expect(await p.obtenir.controler()).toEqual({
      signalees: [],
      confirmees: [
        [ID_A, [...FORMATS]],
        [ID_B, [...FORMATS]],
      ],
    });
    droits.delete(ID_A);
    droits.set(ID_B, 'v2');
    expect((await p.obtenir.controler()).signalees.sort()).toEqual([ID_A, ID_B]);
    droits.set(ID_A, 'panne');
    await expect(p.obtenir.controler()).rejects.toThrow('Base injoignable');
  });

  it('une image rendue sous deux versions dans la même construction est signalée', async () => {
    const droits = new Map([[ID_A, 'v1']]);
    const p = preparateur(null, droits);
    await p.obtenir(ID_A, ['couverture']);
    droits.set(ID_A, 'v2');
    await p.obtenir(ID_A, ['carree']);
    expect(await p.obtenir.controler()).toEqual({ signalees: [ID_A], confirmees: [] });
  });

  it('relit par lots de 100 avec la lecture groupée ; une image absente de la réponse compte comme retirée', async () => {
    const ids = Array.from(
      { length: 150 },
      (_, i) => `98000000-0000-4000-8000-${String(i).padStart(12, '0')}`,
    );
    const droits = new Map(ids.map((id) => [id, 'v1']));
    const lots: number[] = [];
    let unitaires = 0;
    const obtenir = preparerVariantes({
      genre: 'medias',
      depot: null,
      version: async (id) => (unitaires++, droits.get(id) ?? null),
      versions: async (lot) => {
        lots.push(lot.length);
        if (droits.get(lot[0]!) === 'panne') throw new Error('Base injoignable');
        // La réponse omet la dernière image du second lot.
        return new Map(
          lot.filter((id) => id !== ids[149]).map((id) => [id, droits.get(id) ?? null]),
        );
      },
      lire: async () => new Uint8Array([1]),
      decliner: temoin,
    });
    for (const id of ids) await obtenir(id, ['vignette']);
    const rendus = unitaires;
    droits.delete(ids[3]!);
    const bilan = await obtenir.controler();
    expect(lots).toEqual([100, 50]);
    expect(unitaires).toBe(rendus);
    expect(bilan.signalees).toEqual([ids[3], ids[149]]);
    expect(bilan.confirmees).toHaveLength(148);
    droits.set(ids[0]!, 'panne');
    await expect(obtenir.controler()).rejects.toThrow('Base injoignable');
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
    const tous = [
      `medias/${ID_A}-couverture.webp`,
      `medias/${ID_A}-carree.webp`,
      `medias/${ID_B}-carree.webp`,
      `photos/${ID_A}.webp`,
      `photos/vignettes/${ID_A}-large.webp`,
    ];
    expect(
      await controlerLesImages(
        racine,
        new Map([['medias', async () => ({ signalees: [], fichiers: tous })]]),
      ),
    ).toBe(5);
    const registre = new Map([
      ['medias', async () => ({ signalees: [ID_A], fichiers: [`medias/${ID_B}-carree.webp`] })],
    ]);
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

  it('seuls les fichiers des variantes confirmées restent : id inconnu, format inattendu, deux dossiers, registre partiel', async () => {
    const racine = join(dossier, 'dist');
    const attendus = {
      medias: [`medias/${ID_A}-couverture.webp`, `medias/${ID_A}-carree.webp`],
      enseignes: [`photos/${ID_B}.webp`, `photos/vignettes/${ID_B}-large.webp`],
    };
    const intrus = [
      // Un identifiant qu'aucun préparateur n'a rendu, copié par la construction (public/medias).
      'medias/9b000000-0000-4000-8000-000000000099-couverture.webp',
      // Un format qu'aucune image confirmée n'a préparé, d'un identifiant connu.
      `medias/${ID_A}-grande.webp`,
      `photos/vignettes/${ID_B}-carree.webp`,
      // Le bon nom au mauvais endroit.
      `photos/${ID_A}-couverture.webp`,
      `medias/sous/${ID_A}-carree.webp`,
    ];
    const poser = async (liste: string[]) => {
      for (const f of liste) {
        await mkdir(join(racine, f, '..'), { recursive: true });
        await writeFile(join(racine, f), 'x');
      }
    };
    const reste = async () =>
      (await readdir(racine, { recursive: true }))
        .filter((f) => f.endsWith('.webp'))
        .map((f) => f.split('\\').join('/'))
        .sort();
    const confirmes = (nom: keyof typeof attendus) => async () => ({
      signalees: [],
      fichiers: attendus[nom],
    });
    const complet = new Map([
      ['medias', confirmes('medias')],
      ['enseignes', confirmes('enseignes')],
    ]);
    const valides = [...attendus.medias, ...attendus.enseignes].sort();

    await poser([...valides, ...intrus]);
    await expect(controlerLesImages(racine, complet)).rejects.toThrow(
      /5 fichier\(s\) image sans variante autorisée/,
    );
    expect(await reste()).toEqual(valides);
    // Une fois les intrus partis, la même construction passe.
    expect(await controlerLesImages(racine, complet)).toBe(4);

    // Registre partiel : un préparateur inscrit ne couvre pas les images de l'autre.
    await expect(
      controlerLesImages(racine, new Map([['medias', confirmes('medias')]])),
    ).rejects.toThrow(/2 fichier\(s\) image sans variante autorisée/);
    expect(await reste()).toEqual([...attendus.medias].sort());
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
      obtenirVersionsMedia: vi.fn(
        async (ids: readonly string[]) => new Map(ids.map((id) => [id, droits.get(id) ?? null])),
      ),
      obtenirVersionsPhotosPubliques: vi.fn(),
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
    const { chemins, rendre, faux } = await route(droits, dev);
    for (let i = 0; i < chemins.length; i++) await rendre(i);
    type Registre = Map<string, () => Promise<{ signalees: string[]; fichiers: string[] }>>;
    const registre = (globalThis as Record<symbol, Registre>)[REGISTRE];
    expect(registre?.has('medias')).toBe(true);
    // Avant le retrait, les fichiers exacts de la route sont attendus, et eux seuls.
    droits.set(ID_A, 'v1');
    expect(await registre!.get('medias')!()).toEqual({
      signalees: [],
      fichiers: ['carree', 'couverture', 'vignette'].map((f) => `medias/${ID_A}-${f}.webp`),
    });
    expect(faux.obtenirVersionsMedia).toHaveBeenCalledTimes(1);
    droits.delete(ID_A);
    expect(await registre!.get('medias')!()).toEqual({ signalees: [ID_A], fichiers: [] });
  });
});
