// Lot 3a (ticket 314), revue du pilote : réutiliser des octets ne vaut jamais autorisation. Chaque rendu relit la version
// publique, pour la fiche qui attend l'image, avec ou sans dépôt ; une image retirée, remplacée ou rattachée à une autre fiche
// pendant la construction, même après son dernier format, fait échouer la construction. Les dossiers `medias/` et `photos/` ne
// gardent que les octets rendus. Images, octets témoins et dossiers fictifs.
import { createHash } from 'node:crypto';
import { mkdtemp, mkdir, readdir, readFile, rm, symlink, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { createContext } from 'astro/middleware';
import sharp from 'sharp';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import controleVariantes, { controlerLesImages } from '../../outils/controle-variantes.mjs';
import {
  depotDossier,
  preparerVariantes,
  type DepotVariantes,
  type Variantes,
} from '../../src/partage/variantes';

const ID_A = '97000000-0000-4000-8000-00000000000a';
const ID_B = '97000000-0000-4000-8000-00000000000b';
const SITE_A = 'site:20000000-0000-4000-8000-00000000000a';
const SITE_B = 'site:20000000-0000-4000-8000-00000000000b';
const ETABLISSEMENT = 'etablissement:10000000-0000-4000-8000-00000000000a';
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
const empreinte = (octets: string | Uint8Array) =>
  createHash('sha256').update(octets).digest('hex');
const FORMATS = ['couverture', 'carree'] as const;

/**
 * Un catalogue dont on change les droits : `droits.get(id)` est la version publique, absente si retirée, 'panne' si
 * injoignable ; `rattachements.get(id)` la fiche à laquelle la base rattache l'image (le site A par défaut). Comme la
 * projection, une image rattachée à une autre fiche n'est pas publique pour celle qui l'attend.
 */
function preparateur(
  depot: DepotVariantes | null,
  droits: Map<string, string>,
  rattachements = new Map<string, string>(),
) {
  const lectures: string[] = [];
  const version = async (id: string, attendu: string) => {
    const v = droits.get(id) ?? null;
    if (v === 'panne') throw new Error('Base injoignable');
    return v && (rattachements.get(id) ?? SITE_A) === attendu ? v : null;
  };
  let retenue: Promise<void> | null = null;
  const obtenir = preparerVariantes({
    genre: 'medias',
    depot,
    version,
    lire: async (id) => {
      lectures.push(id);
      return new Uint8Array(Buffer.from(`${id.slice(-1)}:${droits.get(id)}`));
    },
    decliner: async (s, f) => {
      await retenue;
      return temoin(s, f);
    },
  });
  /** Retient le prochain calcul jusqu'à `liberer()`. */
  const retenir = () => {
    let liberer!: () => void;
    retenue = new Promise<void>((r) => (liberer = r));
    return () => {
      retenue = null;
      liberer();
    };
  };
  return { obtenir, lectures, retenir };
}

describe.each([
  ['sans dépôt', () => null],
  ['avec le dépôt', () => depotDossier(dossier)],
])('à préparateur constant, %s', (_, depot) => {
  it('refus, panne puis remplacement : jamais l’ancienne version', async () => {
    const droits = new Map([[ID_A, 'a']]);
    const p = preparateur(depot(), droits);
    expect(texte(await p.obtenir(ID_A, FORMATS, SITE_A))).toBe('a:a');
    droits.delete(ID_A);
    await expect(p.obtenir(ID_A, FORMATS, SITE_A)).rejects.toThrow(/autorisée/);
    droits.set(ID_A, 'panne');
    await expect(p.obtenir(ID_A, FORMATS, SITE_A)).rejects.toThrow('Base injoignable');
    droits.set(ID_A, 'b');
    expect(texte(await p.obtenir(ID_A, FORMATS, SITE_A))).toBe('a:b');
    // Une seule lecture de la source par version.
    expect(p.lectures).toEqual([ID_A, ID_A]);
  });

  it('deux écoles aux droits distincts, même version : chacune ses octets, le retrait de l’une n’ouvre rien à l’autre', async () => {
    const droits = new Map([
      [ID_A, 'v1'],
      [ID_B, 'v1'],
    ]);
    const rattachements = new Map([[ID_B, SITE_B]]);
    const p = preparateur(depot(), droits, rattachements);
    expect(texte(await p.obtenir(ID_A, FORMATS, SITE_A))).toBe('a:v1');
    expect(texte(await p.obtenir(ID_B, FORMATS, SITE_B))).toBe('b:v1');
    droits.delete(ID_B);
    await expect(p.obtenir(ID_B, FORMATS, SITE_B)).rejects.toThrow(/autorisée/);
    expect(texte(await p.obtenir(ID_A, FORMATS, SITE_A))).toBe('a:v1');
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
    const ancienne = obtenir(ID_A, FORMATS, SITE_A);
    await vi.waitFor(() => expect(enCours).toBe(true));
    droits.set(ID_A, 'b');
    const nouvelle = obtenir(ID_A, FORMATS, SITE_A);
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

describe.each([
  ['sans dépôt', () => null],
  ['avec le dépôt', () => depotDossier(dossier)],
])('le rattachement attendu par la fiche, %s', (_, depot) => {
  it('transfert à chemin inchangé avant la première lecture : refusé dès le premier rendu, rien n’est lu', async () => {
    const droits = new Map([
      [ID_A, 'v1'],
      [ID_B, 'v1'],
    ]);
    const rattachements = new Map([[ID_B, SITE_B]]);
    const p = preparateur(depot(), droits, rattachements);
    // La fiche B garde son image.
    expect(texte(await p.obtenir(ID_B, FORMATS, SITE_B))).toBe('b:v1');
    // L'image de la fiche A passe au site B après la lecture du catalogue, avant tout rendu, sans changer de chemin.
    rattachements.set(ID_A, SITE_B);
    await expect(p.obtenir(ID_A, FORMATS, SITE_A)).rejects.toThrow(/autorisée/);
    expect(p.lectures).toEqual([ID_B]);
  });

  it('transfert pendant le calcul ou entre deux formats : refusé ; après le dernier format : signalé', async () => {
    const droits = new Map([
      [ID_A, 'v1'],
      [ID_B, 'v1'],
    ]);
    const rattachements = new Map<string, string>();
    const p = preparateur(depot(), droits, rattachements);
    // Pendant le calcul.
    const liberer = p.retenir();
    const pendant = p.obtenir(ID_A, ['couverture'], SITE_A);
    await vi.waitFor(() => expect(p.lectures).toEqual([ID_A]));
    rattachements.set(ID_A, SITE_B);
    liberer();
    await expect(pendant).rejects.toThrow(/retirée|remplacée/);
    // Entre deux formats.
    expect(texte(await p.obtenir(ID_B, ['couverture'], SITE_A), 'couverture')).toBe('b:v1');
    rattachements.set(ID_B, SITE_B);
    await expect(p.obtenir(ID_B, ['carree'], SITE_A)).rejects.toThrow(/autorisée/);
    // Après le dernier format.
    rattachements.delete(ID_A);
    rattachements.delete(ID_B);
    await p.obtenir(ID_A, FORMATS, SITE_A);
    expect((await p.obtenir.controler()).signalees).toEqual([]);
    rattachements.set(ID_A, SITE_B);
    expect((await p.obtenir.controler()).signalees).toEqual([ID_A]);
  });

  it('un logo partagé par deux sites du même établissement : une préparation, rendu pour chacun, confirmé', async () => {
    const droits = new Map([[ID_A, 'v1']]);
    const p = preparateur(depot(), droits, new Map([[ID_A, ETABLISSEMENT]]));
    // Les fiches des deux sites attendent le logo de leur établissement.
    const premier = await p.obtenir(ID_A, ['logo'], ETABLISSEMENT);
    const second = await p.obtenir(ID_A, ['logo'], ETABLISSEMENT);
    expect(texte(second, 'logo')).toBe(texte(premier, 'logo'));
    expect(p.lectures).toEqual([ID_A]);
    const bilan = await p.obtenir.controler();
    expect(bilan.signalees).toEqual([]);
    expect(bilan.confirmees.map(([id]) => id)).toEqual([ID_A]);
    // Une fiche d'un autre site n'en tire rien.
    await expect(p.obtenir(ID_A, ['logo'], SITE_B)).rejects.toThrow(/autorisée/);
  });

  it('une image rendue pour deux rattachements dans la même construction est signalée', async () => {
    const droits = new Map([[ID_A, 'v1']]);
    const rattachements = new Map<string, string>();
    const p = preparateur(depot(), droits, rattachements);
    await p.obtenir(ID_A, ['couverture'], SITE_A);
    rattachements.set(ID_A, SITE_B);
    await p.obtenir(ID_A, ['carree'], SITE_B);
    expect(await p.obtenir.controler()).toEqual({
      signalees: [ID_A],
      confirmees: [],
      versions: [],
    });
  });
});

describe('le dépôt partagé', () => {
  it('après l’attente du verrou, une préparation terminée par un autre n’est pas rendue si le droit a disparu', async () => {
    const droits = new Map([[ID_A, 'b']]);
    const vrai = depotDossier(dossier);
    // Un autre processus a préparé B.
    await preparateur(vrai, droits).obtenir(ID_A, FORMATS, SITE_A);
    let tour = 0;
    const concurrent = preparateur(
      {
        ...vrai,
        lire: async (cle) => (++tour === 1 ? null : vrai.lire(cle)),
        // Le verrou s'est fait attendre ; le droit a disparu pendant ce temps.
        reserver: async (cle) => {
          droits.delete(ID_A);
          return Object.assign(await vrai.reserver(cle), { attente: true });
        },
      },
      droits,
    );
    await expect(concurrent.obtenir(ID_A, FORMATS, SITE_A)).rejects.toThrow(/retirée|remplacée/);
    // Refusé avant de reprendre ce que l'autre a laissé.
    expect(tour).toBe(1);
  });

  it('un verrou obtenu sans attente : un retrait juste avant le calcul est refusé avant d’écrire, puis au rendu', async () => {
    const droits = new Map([[ID_A, 'v1']]);
    const vrai = depotDossier(dossier);
    const ecrites: string[] = [];
    const p = preparateur(
      {
        ...vrai,
        reserver: async (cle) => {
          const liberer = await vrai.reserver(cle);
          expect(liberer.attente).toBe(false);
          droits.delete(ID_A);
          return liberer;
        },
        ecrire: async (cle, v) => {
          ecrites.push(cle);
          return vrai.ecrire(cle, v);
        },
      },
      droits,
    );
    await expect(p.obtenir(ID_A, FORMATS, SITE_A)).rejects.toThrow(/retirée|remplacée/);
    expect(ecrites).toEqual([]);
    // Un retrait pendant l'écriture reste refusé au rendu.
    droits.set(ID_A, 'v2');
    const q = preparateur(
      {
        ...vrai,
        ecrire: async (cle, v) => {
          await vrai.ecrire(cle, v);
          droits.delete(ID_A);
        },
      },
      droits,
    );
    await expect(q.obtenir(ID_A, FORMATS, SITE_A)).rejects.toThrow(/retirée|remplacée/);
  });
});

/** Ce qu'un préparateur inscrit pour le contrôle final : les chemins attendus et les empreintes des octets rendus. */
const confirmes = (fichiers: Record<string, string>) => async () => ({
  signalees: [] as string[],
  fichiers: Object.fromEntries(
    Object.entries(fichiers).map(([chemin, octets]) => [chemin, [empreinte(octets)]]),
  ),
});
const lister = async (racine: string) =>
  (await readdir(racine, { recursive: true, withFileTypes: true }))
    .filter((e) => !e.isDirectory())
    .map((e) =>
      join(e.parentPath, e.name)
        .slice(racine.length + 1)
        .split('\\')
        .join('/'),
    )
    .sort();
const poser = async (racine: string, fichiers: Record<string, string>) => {
  for (const [f, octets] of Object.entries(fichiers)) {
    await mkdir(join(racine, f, '..'), { recursive: true });
    await writeFile(join(racine, f), octets);
  }
};

describe('le contrôle final des images produites', () => {
  it('signale une image retirée ou remplacée après son dernier format, et lève sur une panne', async () => {
    const droits = new Map([
      [ID_A, 'v1'],
      [ID_B, 'v1'],
    ]);
    const p = preparateur(null, droits);
    const va = await p.obtenir(ID_A, FORMATS, SITE_A);
    await p.obtenir(ID_B, FORMATS, SITE_A);
    const bilan = await p.obtenir.controler();
    expect(bilan.signalees).toEqual([]);
    expect(bilan.confirmees.map(([id, f]) => [id, Object.keys(f).sort()])).toEqual([
      [ID_A, [...FORMATS].sort()],
      [ID_B, [...FORMATS].sort()],
    ]);
    // Les empreintes des octets rendus, format par format.
    expect(bilan.confirmees[0]![1]['carree']).toEqual([empreinte(va.fichiers['carree']!)]);
    droits.delete(ID_A);
    droits.set(ID_B, 'v2');
    expect((await p.obtenir.controler()).signalees.sort()).toEqual([ID_A, ID_B]);
    droits.set(ID_A, 'panne');
    await expect(p.obtenir.controler()).rejects.toThrow('Base injoignable');
  });

  it('une image rendue sous deux versions dans la même construction est signalée', async () => {
    const droits = new Map([[ID_A, 'v1']]);
    const p = preparateur(null, droits);
    await p.obtenir(ID_A, ['couverture'], SITE_A);
    droits.set(ID_A, 'v2');
    await p.obtenir(ID_A, ['carree'], SITE_A);
    expect(await p.obtenir.controler()).toEqual({
      signalees: [ID_A],
      confirmees: [],
      versions: [],
    });
  });

  it('relit par lots de 100 avec le rattachement attendu ; un transfert ou une absence dans le second lot est signalé', async () => {
    const ids = Array.from(
      { length: 150 },
      (_, i) => `98000000-0000-4000-8000-${String(i).padStart(12, '0')}`,
    );
    const droits = new Map(ids.map((id) => [id, 'v1']));
    const rattachements = new Map<string, string>();
    const lots: number[] = [];
    let unitaires = 0;
    const obtenir = preparerVariantes({
      genre: 'medias',
      depot: null,
      version: async (id, attendu) => (
        unitaires++,
        attendu === (rattachements.get(id) ?? SITE_A) ? (droits.get(id) ?? null) : null
      ),
      versions: async (attendus) => {
        lots.push(attendus.size);
        const lot = [...attendus.keys()];
        if (droits.get(lot[0]!) === 'panne') throw new Error('Base injoignable');
        // La réponse omet la dernière image du second lot.
        return new Map(
          lot
            .filter((id) => id !== ids[149])
            .map((id) => [
              id,
              attendus.get(id) === (rattachements.get(id) ?? SITE_A)
                ? (droits.get(id) ?? null)
                : null,
            ]),
        );
      },
      lire: async () => new Uint8Array([1]),
      decliner: temoin,
    });
    for (const id of ids) await obtenir(id, ['vignette'], SITE_A);
    const rendus = unitaires;
    droits.delete(ids[3]!);
    // Le second lot : une image passe à un autre site sans changer de chemin.
    rattachements.set(ids[120]!, SITE_B);
    const bilan = await obtenir.controler();
    expect(lots).toEqual([100, 50]);
    expect(unitaires).toBe(rendus);
    expect(bilan.signalees).toEqual([ids[3], ids[120], ids[149]]);
    expect(bilan.confirmees).toHaveLength(147);
    droits.set(ids[0]!, 'panne');
    await expect(obtenir.controler()).rejects.toThrow('Base injoignable');
  });

  it('après la construction : efface les fichiers signalés et refuse ; sans contrôle inscrit, refuse aussi', async () => {
    const racine = join(dossier, 'dist');
    const tous = {
      [`medias/${ID_A}-couverture.webp`]: 'a1',
      [`medias/${ID_A}-carree.webp`]: 'a2',
      [`medias/${ID_B}-carree.webp`]: 'b2',
      [`photos/${ID_A}.webp`]: 'a3',
      [`photos/vignettes/${ID_A}-large.webp`]: 'a4',
    };
    await poser(racine, tous);
    await expect(controlerLesImages(racine, undefined)).rejects.toThrow(/indisponible/);
    expect(await lister(racine)).toEqual([]);
    await poser(racine, tous);
    expect(await controlerLesImages(racine, new Map([['medias', confirmes(tous)]]))).toBe(5);
    const registre = new Map([
      [
        'medias',
        async () => ({
          signalees: [ID_A],
          fichiers: { [`medias/${ID_B}-carree.webp`]: [empreinte('b2')] },
        }),
      ],
    ]);
    await expect(controlerLesImages(racine, registre)).rejects.toThrow(/retirée|remplacée/);
    expect(await lister(racine)).toEqual([`medias/${ID_B}-carree.webp`]);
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
    expect(await lister(racine)).toEqual([]);
    // Rien à contrôler : rien à dire.
    expect(await controlerLesImages(join(dossier, 'vide'), undefined)).toBe(0);
  });

  it('seuls les fichiers des variantes confirmées restent : id inconnu, format inattendu, deux dossiers, registre partiel', async () => {
    const racine = join(dossier, 'dist');
    const attendus = {
      medias: { [`medias/${ID_A}-couverture.webp`]: 'a1', [`medias/${ID_A}-carree.webp`]: 'a2' },
      enseignes: { [`photos/${ID_B}.webp`]: 'b1', [`photos/vignettes/${ID_B}-large.webp`]: 'b2' },
    };
    const intrus = {
      // Un identifiant qu'aucun préparateur n'a rendu.
      'medias/9b000000-0000-4000-8000-000000000099-couverture.webp': 'x',
      // Un format qu'aucune image confirmée n'a préparé, d'un identifiant connu.
      [`medias/${ID_A}-grande.webp`]: 'x',
      [`photos/vignettes/${ID_B}-carree.webp`]: 'x',
      // Le bon nom au mauvais endroit.
      [`photos/${ID_A}-couverture.webp`]: 'x',
      [`medias/sous/${ID_A}-carree.webp`]: 'a2',
    };
    const complet = new Map([
      ['medias', confirmes(attendus.medias)],
      ['enseignes', confirmes(attendus.enseignes)],
    ]);
    const valides = Object.keys({ ...attendus.medias, ...attendus.enseignes }).sort();

    await poser(racine, { ...attendus.medias, ...attendus.enseignes, ...intrus });
    await expect(controlerLesImages(racine, complet)).rejects.toThrow(
      /5 fichier\(s\) sans variante autorisée/,
    );
    expect(await lister(racine)).toEqual(valides);
    // Une fois les intrus partis, la même construction passe.
    expect(await controlerLesImages(racine, complet)).toBe(4);

    // Registre partiel : un préparateur inscrit ne couvre pas les images de l'autre.
    await expect(
      controlerLesImages(racine, new Map([['medias', confirmes(attendus.medias)]])),
    ).rejects.toThrow(/2 fichier\(s\) sans variante autorisée/);
    expect(await lister(racine)).toEqual(Object.keys(attendus.medias).sort());
  });

  it('tout autre fichier des deux dossiers est refusé, quelle que soit son extension, et un homonyme aux autres octets aussi', async () => {
    const racine = join(dossier, 'dist');
    const rendus = { [`medias/${ID_A}-logo.webp`]: 'rendu', [`photos/${ID_B}.webp`]: 'rendu-b' };
    const registre = new Map([['medias', confirmes(rendus)]]);
    await poser(racine, {
      ...rendus,
      'medias/original-prive.jpg': 'x',
      'medias/9b000000-0000-4000-8000-000000000099-couverture.WEBP': 'x',
      'medias/sans-extension': 'x',
      'photos/fuite.png': 'x',
      'photos/vignettes/note.txt': 'x',
    });
    await expect(controlerLesImages(racine, registre)).rejects.toThrow(
      /5 fichier\(s\) sans variante autorisée/,
    );
    expect(await lister(racine)).toEqual(Object.keys(rendus).sort());
    expect(await controlerLesImages(racine, registre)).toBe(2);
    // Un fichier au chemin exact d'une variante, mais pas ses octets (copié de public/, par exemple).
    await writeFile(join(racine, `medias/${ID_A}-logo.webp`), 'homonyme');
    await expect(controlerLesImages(racine, registre)).rejects.toThrow(
      /1 fichier\(s\) sans variante autorisée/,
    );
    expect(await lister(racine)).toEqual([`photos/${ID_B}.webp`]);
  });

  it('ne suit jamais un lien : le lien est refusé et effacé, sa cible reste intacte', async () => {
    const racine = join(dossier, 'dist');
    const ailleurs = join(dossier, 'ailleurs');
    await poser(ailleurs, { 'prive.jpg': 'original', 'sous/autre.webp': 'autre' });
    const rendus = { [`medias/${ID_A}-logo.webp`]: 'rendu' };
    const registre = new Map([['medias', confirmes(rendus)]]);
    await poser(racine, rendus);
    await mkdir(join(racine, 'photos'), { recursive: true });
    await symlink(join(ailleurs, 'prive.jpg'), join(racine, 'medias', 'lien.jpg'));
    await symlink(join(ailleurs, 'sous'), join(racine, 'photos', 'vignettes'));
    // Un lien qui porte exactement le nom d'une variante attendue, vers ses octets.
    await rm(join(racine, `medias/${ID_A}-logo.webp`));
    await writeFile(join(ailleurs, 'logo.webp'), 'rendu');
    await symlink(join(ailleurs, 'logo.webp'), join(racine, `medias/${ID_A}-logo.webp`));
    await expect(controlerLesImages(racine, registre)).rejects.toThrow(
      /3 fichier\(s\) sans variante autorisée/,
    );
    expect(await lister(racine)).toEqual([]);
    expect(await lister(ailleurs)).toEqual(['logo.webp', 'prive.jpg', 'sous/autre.webp']);
    expect(await readFile(join(ailleurs, 'prive.jpg'), 'utf8')).toBe('original');
    // Le dossier lui-même remplacé par un lien : refusé, sa cible intacte.
    await rm(join(racine, 'medias'), { recursive: true });
    await symlink(ailleurs, join(racine, 'medias'));
    await expect(controlerLesImages(racine, registre)).rejects.toThrow(/medias/);
    expect(await lister(ailleurs)).toEqual(['logo.webp', 'prive.jpg', 'sous/autre.webp']);
  });
});

describe('les dossiers réservés aux images générées', () => {
  /** La construction lit public/ ; l'intégration refuse tout apport dans `medias/` et `photos/`. */
  const demarrer = async (publique: string, command: 'build' | 'dev' = 'build') => {
    const hooks = controleVariantes().hooks as Record<string, (o: unknown) => Promise<void>>;
    const logger = { info: () => {}, warn: () => {} };
    await hooks['astro:config:setup']!({
      config: { publicDir: pathToFileURL(`${publique}/`) },
      command,
      logger,
    });
  };

  it.each([
    ['une image hors format dans medias', { 'medias/temoin.jpg': 'x' }],
    [
      'un homonyme d’une variante',
      { 'medias/95000000-0000-4000-8000-000000000001-logo.webp': 'x' },
    ],
    ['une image dans photos', { 'photos/temoin.png': 'x' }],
    ['un dossier à la casse différente', { 'Medias/temoin.WEBP': 'x' }],
  ])('refuse %s', async (_, fichiers) => {
    const publique = join(dossier, 'public');
    await poser(publique, { 'robots.txt': 'x', ...fichiers });
    await expect(demarrer(publique)).rejects.toThrow(/réservés aux images générées/);
    await expect(demarrer(publique, 'dev')).rejects.toThrow(/réservés aux images générées/);
  });

  it('refuse un dossier vide et un lien, sans suivre sa cible ; continue sans apport', async () => {
    const publique = join(dossier, 'public');
    await poser(publique, { 'robots.txt': 'x', 'images/logo.webp': 'x' });
    await demarrer(publique);
    await mkdir(join(publique, 'photos'));
    await expect(demarrer(publique)).rejects.toThrow(/réservés aux images générées/);
    await rm(join(publique, 'photos'), { recursive: true });
    await symlink(join(publique, 'images'), join(publique, 'medias'));
    await expect(demarrer(publique)).rejects.toThrow(/réservés aux images générées/);
    expect(await lister(publique)).toEqual(['images/logo.webp', 'medias', 'robots.txt']);
  });
});

describe('les routes statiques des images', () => {
  const SITE = '20000000-0000-4000-8000-00000000000a';
  async function route(
    droits: Map<string, string>,
    dev = false,
    rattachements = new Map<string, string>(),
  ) {
    const source = new Uint8Array(
      await sharp({ create: { width: 900, height: 600, channels: 3, background: 'teal' } })
        .jpeg()
        .toBuffer(),
    );
    const m = { id: ID_A, sujet: 'batiment', legende: null, prisLe: null };
    const autorise = (id: string, attendu: string) =>
      attendu === (rattachements.get(id) ?? `site:${SITE}`) ? (droits.get(id) ?? null) : null;
    const faux = {
      obtenirSite: vi.fn(async () => ({
        ecoles: [
          {
            id: SITE,
            institutionId: '10000000-0000-4000-8000-00000000000a',
            medias: { logo: null, couverture: m, galerie: [] },
            nouvelles: [],
          },
        ],
      })),
      obtenirMedia: vi.fn(async () => source),
      obtenirVersionMedia: vi.fn(async (id: string, attendu: string) => autorise(id, attendu)),
      obtenirVersionsMedia: vi.fn(
        async (attendus: ReadonlyMap<string, string>) =>
          new Map([...attendus].map(([id, a]) => [id, autorise(id, a)])),
      ),
      obtenirVersionsPhotosPubliques: vi.fn(),
      obtenirPhotoPublique: vi.fn(),
      obtenirVersionPhotoPublique: vi.fn(),
      obtenirSourceMedia: vi.fn(async () => undefined),
      obtenirSourcePhotoPublique: vi.fn(async () => undefined),
      verifierSourceMedia: vi.fn(async () => true),
      verifierSourcePhotoPublique: vi.fn(async () => true),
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

  it('une couverture passée à un autre site après la lecture du catalogue n’est jamais rendue', async () => {
    const droits = new Map([[ID_A, 'v1']]);
    const rattachements = new Map<string, string>();
    const { rendre, faux } = await route(droits, false, rattachements);
    rattachements.set(ID_A, 'site:20000000-0000-4000-8000-00000000000b');
    await expect(rendre(0)).rejects.toThrow(/autorisée/);
    expect(faux.obtenirMedia).not.toHaveBeenCalled();
  });

  it.each([
    ['construction', false],
    ['construction sous NODE_ENV=test (chemin de développement)', true],
  ])('%s : un retrait après le dernier format est refusé par le contrôle final', async (_, dev) => {
    const droits = new Map([[ID_A, 'v1']]);
    const { chemins, rendre, faux } = await route(droits, dev);
    const octets = new Map<string, string>();
    for (let i = 0; i < chemins.length; i++)
      octets.set(
        `medias/${chemins[i]!.params['fichier']}.webp`,
        empreinte(new Uint8Array(await (await rendre(i)).arrayBuffer())),
      );
    type Registre = Map<
      string,
      () => Promise<{ signalees: string[]; fichiers: Record<string, string[]> }>
    >;
    const registre = (globalThis as Record<symbol, Registre>)[REGISTRE];
    expect(registre?.has('medias')).toBe(true);
    // Avant le retrait, les fichiers exacts de la route sont attendus, eux seuls, avec les octets rendus.
    expect(await registre!.get('medias')!()).toEqual({
      signalees: [],
      fichiers: Object.fromEntries(
        ['carree', 'couverture', 'vignette'].map((f) => {
          const chemin = `medias/${ID_A}-${f}.webp`;
          return [chemin, [octets.get(chemin)]];
        }),
      ),
      versions: Object.fromEntries(
        ['carree', 'couverture', 'vignette'].map((f) => [
          `medias/${ID_A}-${f}.webp`,
          { attendu: SITE_A, version: 'v1' },
        ]),
      ),
    });
    expect(faux.obtenirVersionsMedia).toHaveBeenCalledTimes(1);
    droits.delete(ID_A);
    expect(await registre!.get('medias')!()).toEqual({
      signalees: [ID_A],
      fichiers: {},
      versions: {},
    });
  });

  it('chaque format porte le rattachement de sa fiche ; un logo partagé par l’établissement, un conflit arrête', async () => {
    const etablissement = '10000000-0000-4000-8000-00000000000e';
    const site = (n: number) => `20000000-0000-4000-8000-00000000000${n}`;
    const m = (id: string) => ({ id, sujet: 'batiment', legende: null, prisLe: null });
    const logo = m('96000000-0000-4000-8000-000000000001');
    const nouvelle = m('9d000000-0000-4000-8000-000000000001');
    const ecoles = [1, 2].map((n) => ({
      id: site(n),
      institutionId: etablissement,
      medias: {
        logo,
        couverture: m(`97000000-0000-4000-8000-00000000000${n}`),
        galerie: [],
      },
      nouvelles: n === 1 ? [{ id: nouvelle.id, media: nouvelle }] : [],
    }));
    const faux = {
      obtenirSite: vi.fn(async () => ({ ecoles })),
      obtenirMedia: vi.fn(),
      obtenirVersionMedia: vi.fn(),
      obtenirVersionsMedia: vi.fn(),
      obtenirVersionsPhotosPubliques: vi.fn(),
      obtenirPhotoPublique: vi.fn(),
      obtenirVersionPhotoPublique: vi.fn(),
      obtenirSourceMedia: vi.fn(async () => undefined),
      obtenirSourcePhotoPublique: vi.fn(async () => undefined),
      verifierSourceMedia: vi.fn(async () => true),
      verifierSourcePhotoPublique: vi.fn(async () => true),
    };
    vi.resetModules();
    vi.stubEnv('DEV', false);
    vi.doMock('../../src/infra/index', () => faux);
    const medias = await import('../../src/pages/medias/[fichier].webp');
    const chemins = (await (medias.getStaticPaths as (o: never) => unknown)({} as never)) as {
      params: Record<string, string>;
      props: { id: string; attendu: string };
    }[];
    const attendus = new Map(chemins.map((c) => [c.props.id, c.props.attendu]));
    expect(attendus).toEqual(
      new Map([
        [logo.id, `etablissement:${etablissement}`],
        ['97000000-0000-4000-8000-000000000001', `site:${site(1)}`],
        ['97000000-0000-4000-8000-000000000002', `site:${site(2)}`],
        [nouvelle.id, `nouvelle:${site(1)}`],
      ]),
    );
    expect(chemins.filter((c) => c.props.id === logo.id)).toHaveLength(1);
    // La même couverture sur deux fiches de sites différents : la construction s'arrête.
    ecoles[1]!.medias.couverture = ecoles[0]!.medias.couverture;
    await expect((medias.getStaticPaths as (o: never) => unknown)({} as never)).rejects.toThrow(
      /deux fiches/,
    );
  });
});
