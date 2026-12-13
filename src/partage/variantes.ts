/**
 * Lot 3a (ticket 314) : une version autorisée d'une image donne une seule préparation de ses variantes WebP.
 *
 * Sans dépôt (par défaut), la préparation vit le temps d'une construction, comme depuis le lot 1 (ticket 309) : une lecture de la
 * source par version, toutes ses variantes en une fois. Avec un dossier (`NTANOVA_VARIANTES`, chemin absolu, hors du site
 * servi), les variantes survivent au redémarrage : une version déjà préparée ne se relit ni ne se transforme.
 *
 * Le dépôt ne décide jamais d'une autorisation. Avant de rendre une variante, le préparateur relit la version publique ; une
 * version retirée, refusée ou remplacée n'est jamais rendue, et une panne de cette lecture arrête la construction. Un
 * retrait pendant le calcul fait abandonner l'écriture. Le dépôt ne garde ni original ni métadonnée.
 */
import { createHash, randomUUID } from 'node:crypto';
import { mkdir, readdir, readFile, rename, rm, stat, writeFile } from 'node:fs/promises';
import { isAbsolute, join, relative, resolve } from 'node:path';

export interface Variantes {
  fichiers: Record<string, Uint8Array>;
  portrait: boolean;
}

/** Changer ce numéro quand une recette (taille, qualité, budget) change : les anciennes préparations ne servent plus. */
export const RECETTE_VARIANTES = 1;

const IDENTIFIANT = /^[a-z0-9-]{1,64}$/;
const VERSION = /^[a-z0-9]{1,64}$/;

export function cleVariantes(
  genre: string,
  id: string,
  version: string,
  formats: readonly string[],
) {
  if (!IDENTIFIANT.test(genre) || !IDENTIFIANT.test(id) || !VERSION.test(version))
    throw new Error('Clé de variantes invalide.');
  const recette = createHash('sha256')
    .update(`${RECETTE_VARIANTES}:${[...formats].sort().join(',')}`)
    .digest('hex')
    .slice(0, 12);
  return `${genre}/${id}/${version}-${recette}`;
}

export interface DepotVariantes {
  /** Les variantes complètes et intactes de cette clé, sinon `null` (une préparation abîmée est effacée). */
  lire(cle: string): Promise<Variantes | null>;
  /** Réserve la préparation de la clé entre processus ; rend la fonction qui la libère. */
  reserver(cle: string): Promise<() => Promise<void>>;
  /** Écrit toutes les variantes d'un coup (dossier temporaire puis renommage) et efface les autres versions de l'image. */
  ecrire(cle: string, variantes: Variantes): Promise<void>;
  /** Efface les images d'un genre qui ne sont plus publiques, et les restes d'une préparation interrompue. */
  elaguer(genre: string, publiques: ReadonlySet<string>): Promise<void>;
}

const ABANDON_MS = 120_000;
const pause = (ms: number) => new Promise((r) => setTimeout(r, ms));
const empreinte = (octets: Uint8Array) => createHash('sha256').update(octets).digest('hex');
const absent = (e: unknown) => (e as NodeJS.ErrnoException).code === 'ENOENT';

export function depotDossier(racine: string): DepotVariantes {
  if (!isAbsolute(racine)) throw new Error('Le dépôt des variantes demande un chemin absolu.');
  const r = resolve(racine);
  for (const servi of ['dist', 'public']) {
    const rel = relative(resolve(servi), r);
    if (rel === '' || (!rel.startsWith('..') && !isAbsolute(rel)))
      throw new Error('Le dépôt des variantes ne doit jamais être servi par le site.');
  }
  const chemin = (cle: string) => join(r, ...cle.split('/'));
  const vieux = async (p: string) => {
    try {
      return Date.now() - (await stat(p)).mtimeMs > ABANDON_MS;
    } catch (e) {
      if (absent(e)) return false;
      throw e;
    }
  };

  return {
    async lire(cle) {
      const dossier = chemin(cle);
      let manifeste: { portrait: boolean; fichiers: Record<string, string> };
      try {
        manifeste = JSON.parse(await readFile(join(dossier, 'manifeste.json'), 'utf8'));
      } catch (e) {
        if (absent(e)) return null;
        await rm(dossier, { recursive: true, force: true });
        return null;
      }
      const fichiers: Record<string, Uint8Array> = {};
      try {
        for (const [format, attendue] of Object.entries(manifeste.fichiers)) {
          const octets = new Uint8Array(await readFile(join(dossier, `${format}.webp`)));
          if (empreinte(octets) !== attendue) throw new Error('Variante altérée.');
          fichiers[format] = octets;
        }
      } catch {
        await rm(dossier, { recursive: true, force: true });
        return null;
      }
      return { fichiers, portrait: manifeste.portrait === true };
    },

    async reserver(cle) {
      const verrou = `${chemin(cle)}.verrou`;
      await mkdir(join(verrou, '..'), { recursive: true });
      for (;;) {
        try {
          await mkdir(verrou);
          return () => rm(verrou, { recursive: true, force: true });
        } catch (e) {
          if ((e as NodeJS.ErrnoException).code !== 'EEXIST') throw e;
          // Un verrou laissé par un processus arrêté net se reprend ; sinon on attend la fin de l'autre préparation.
          if (await vieux(verrou)) await rm(verrou, { recursive: true, force: true });
          else await pause(25);
        }
      }
    },

    async ecrire(cle, variantes) {
      const final = chemin(cle);
      const image = join(final, '..');
      const temporaire = join(image, `.tmp-${randomUUID()}`);
      await mkdir(temporaire, { recursive: true });
      try {
        const fichiers: Record<string, string> = {};
        for (const [format, octets] of Object.entries(variantes.fichiers)) {
          if (!IDENTIFIANT.test(format)) throw new Error('Format de variante invalide.');
          await writeFile(join(temporaire, `${format}.webp`), octets);
          fichiers[format] = empreinte(octets);
        }
        // Le manifeste en dernier : un dossier sans lui n'est jamais lu comme complet.
        await writeFile(
          join(temporaire, 'manifeste.json'),
          JSON.stringify({ portrait: variantes.portrait, fichiers }),
        );
        await rm(final, { recursive: true, force: true });
        await rename(temporaire, final);
      } catch (e) {
        await rm(temporaire, { recursive: true, force: true });
        throw e;
      }
      const garde = final.slice(image.length + 1);
      for (const nom of await readdir(image)) {
        if (nom === garde) continue;
        // Les restes d'une préparation interrompue partent seulement une fois abandonnés : une autre peut être en cours.
        const reste = nom.startsWith('.tmp-') || nom.endsWith('.verrou');
        if (!reste || (await vieux(join(image, nom))))
          await rm(join(image, nom), { recursive: true, force: true });
      }
    },

    async elaguer(genre, publiques) {
      if (!IDENTIFIANT.test(genre)) throw new Error('Genre de variantes invalide.');
      const dossier = join(r, genre);
      let images: string[];
      try {
        images = await readdir(dossier);
      } catch (e) {
        if (absent(e)) return;
        throw e;
      }
      for (const id of images) {
        const image = join(dossier, id);
        if (!publiques.has(id)) {
          await rm(image, { recursive: true, force: true });
          continue;
        }
        for (const nom of await readdir(image)) {
          if (
            (nom.startsWith('.tmp-') || nom.endsWith('.verrou')) &&
            (await vieux(join(image, nom)))
          )
            await rm(join(image, nom), { recursive: true, force: true });
        }
      }
    },
  };
}

/** Le dépôt choisi par `NTANOVA_VARIANTES`, sinon aucun : la construction garde son comportement d'avant le lot 3a. */
export function depotDeLEnvironnement(): DepotVariantes | null {
  const dossier = process.env['NTANOVA_VARIANTES'];
  return dossier ? depotDossier(dossier) : null;
}

// Une construction Astro traverse les fiches et les formats en plusieurs passes. Conserver les premières entrées évite de
// tout évincer à chaque passe (lot 1, ticket 309) : 512 images au plus en mémoire, hors traitements en cours. Au-delà, seule la
// dernière image supplémentaire reste, pour les formats voisins ; avec un dépôt, une image évincée se relit du dossier.
function memoire<T>(calculer: (cle: string) => Promise<T>) {
  const cache = new Map<string, Promise<T>>();
  let derniere: string | undefined;
  return (cle: string) => {
    const connue = cache.get(cle);
    if (connue) return connue;
    if (cache.size >= 511) {
      if (derniere !== undefined) cache.delete(derniere);
      derniere = cle;
    }
    const promesse = calculer(cle);
    cache.set(cle, promesse);
    // Un échec ne se garde pas : la reprise recommence.
    promesse.catch(() => {
      if (cache.get(cle) === promesse) cache.delete(cle);
    });
    return promesse;
  };
}

export interface OptionsVariantes {
  genre: string;
  depot: DepotVariantes | null;
  /** La version publique de l'image, `null` si elle n'est pas (ou plus) autorisée. Lue seulement avec un dépôt. */
  version: (id: string) => Promise<string | null>;
  lire: (id: string, formats: readonly string[]) => Promise<Uint8Array>;
  decliner: (source: Uint8Array, formats: readonly string[]) => Promise<Variantes>;
}

export function preparerVariantes(o: OptionsVariantes) {
  const avecDepot = async (depot: DepotVariantes, id: string, formats: readonly string[]) => {
    const version = await o.version(id);
    if (!version) throw new Error('Image non autorisée.');
    const cle = cleVariantes(o.genre, id, version, formats);
    const deja = await depot.lire(cle);
    if (deja) return deja;
    const liberer = await depot.reserver(cle);
    try {
      const pendant = await depot.lire(cle);
      if (pendant) return pendant;
      const variantes = await o.decliner(await o.lire(id, formats), formats);
      if ((await o.version(id)) !== version)
        throw new Error('Image retirée ou remplacée pendant la préparation.');
      await depot.ecrire(cle, variantes);
      return variantes;
    } finally {
      await liberer();
    }
  };

  const formatsDe = new Map<string, readonly string[]>();
  const calculer = memoire(async (cle: string) => {
    const [id] = cle.split('|') as [string];
    const formats = formatsDe.get(cle)!;
    if (!o.depot) return o.decliner(await o.lire(id, formats), formats);
    return avecDepot(o.depot, id, formats);
  });

  return (id: string, formats: readonly string[]): Promise<Variantes> => {
    const cle = `${id}|${[...formats].sort().join(',')}`;
    formatsDe.set(cle, formats);
    return calculer(cle);
  };
}
