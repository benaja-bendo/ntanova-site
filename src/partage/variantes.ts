/**
 * Lot 3a (ticket 314) : une version autorisée d'une image donne une seule préparation de ses variantes WebP.
 *
 * Sans dépôt (par défaut), la préparation vit le temps d'une construction, comme depuis le lot 1 (ticket 309) : une lecture de la
 * source par version, toutes ses variantes en une fois. Avec un dossier (`NTANOVA_VARIANTES`, chemin absolu, hors du site
 * servi), les variantes survivent au redémarrage : une version déjà préparée ne se relit ni ne se transforme.
 *
 * Réutiliser des octets ne vaut jamais autorisation (revue du pilote). Avec ou sans dépôt, chaque rendu relit la version
 * publique : une version retirée, refusée ou remplacée n'est jamais rendue, et une panne de cette lecture arrête la
 * construction. Les octets se retrouvent par version, jamais ceux d'une autre. Après l'attente d'un calcul ou d'un verrou, la
 * version est relue ; un retrait pendant le calcul fait abandonner l'écriture. Une fois toutes les pages écrites, le contrôle
 * final (`outils/controle-variantes.mjs`) relit, par lots, la version de chaque image rendue et n'accepte dans la construction
 * que les fichiers des variantes ainsi confirmées. Le dépôt ne garde ni original ni métadonnée.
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

/** Ce qu'une construction a rendu d'une image : les versions servies et les formats préparés sous ces versions. */
export interface Rendue {
  versions: Set<string>;
  formats: Set<string>;
}

export interface OptionsVariantes {
  genre: string;
  depot: DepotVariantes | null;
  /**
   * La version publique de l'image, `null` si elle n'est pas (ou plus) autorisée ; une panne lève. Relue à chaque rendu. Absente
   * (développement, préparation du lot 1), aucun contrôle et aucun dépôt.
   */
  version?: (id: string) => Promise<string | null>;
  /**
   * Les versions publiques de plusieurs images en une consultation (`null` pour celles qui ne sont pas autorisées ; une panne
   * lève). Sert au contrôle final ; absente, il relit image par image.
   */
  versions?: (ids: readonly string[]) => Promise<ReadonlyMap<string, string | null>>;
  lire: (id: string, formats: readonly string[]) => Promise<Uint8Array>;
  decliner: (source: Uint8Array, formats: readonly string[]) => Promise<Variantes>;
  /** Ce qui a été rendu par image, partagé entre préparateurs d'un même genre (un par requête en développement). */
  suivi?: Map<string, Rendue>;
}

export interface BilanVariantes {
  /** Les images retirées ou remplacées depuis leur rendu, ou rendues sous deux versions. */
  signalees: string[];
  /** Les autres, avec les formats préparés sous leur version, toujours publique. */
  confirmees: [string, string[]][];
}

export interface PreparateurVariantes {
  (id: string, formats: readonly string[]): Promise<Variantes>;
  /** Relit la version de chaque image rendue, par lots. */
  controler(): Promise<BilanVariantes>;
}

const REGISTRE = Symbol.for('ntanova.controles-variantes');
const retiree = () => new Error('Image retirée ou remplacée pendant la préparation.');

export function preparerVariantes(o: OptionsVariantes): PreparateurVariantes {
  if (o.depot && !o.version) throw new Error('Un dépôt de variantes demande la version publique.');
  const relire = o.version;

  const avecDepot = async (
    depot: DepotVariantes,
    lireVersion: (id: string) => Promise<string | null>,
    id: string,
    version: string,
    formats: readonly string[],
  ) => {
    const cle = cleVariantes(o.genre, id, version, formats);
    const deja = await depot.lire(cle);
    if (deja) return deja;
    const liberer = await depot.reserver(cle);
    try {
      // L'attente du verrou a pu durer : le droit est relu avant de prendre ce qu'une autre préparation a laissé.
      if ((await lireVersion(id)) !== version) throw retiree();
      const pendant = await depot.lire(cle);
      if (pendant) return pendant;
      const variantes = await o.decliner(await o.lire(id, formats), formats);
      if ((await lireVersion(id)) !== version) throw retiree();
      await depot.ecrire(cle, variantes);
      return variantes;
    } finally {
      await liberer();
    }
  };

  const demandes = new Map<string, { id: string; version: string; formats: readonly string[] }>();
  const calculer = memoire(async (cle: string) => {
    const { id, version, formats } = demandes.get(cle)!;
    if (!o.depot || !relire) return o.decliner(await o.lire(id, formats), formats);
    return avecDepot(o.depot, relire, id, version, formats);
  });
  const terminees = new WeakSet<Promise<Variantes>>();
  const cleDe = (id: string, version: string, formats: readonly string[]) => {
    // La version fait partie de la clé : un remplacement n'est jamais servi avec les octets de l'ancienne version.
    const cle = `${id}|${version}|${[...formats].sort().join(',')}`;
    demandes.set(cle, { id, version, formats });
    return cle;
  };
  const rendues = o.suivi ?? new Map<string, Rendue>();

  const obtenir = (id: string, formats: readonly string[]): Promise<Variantes> => {
    // Sans lecture de version (développement, lot 1) : la même promesse pour la même image, tant qu'elle reste en mémoire.
    if (!relire) return calculer(cleDe(id, '', formats));
    return (async () => {
      const version = await relire(id);
      if (!version) throw new Error('Image non autorisée.');
      const promesse = calculer(cleDe(id, version, formats));
      const attendue = !terminees.has(promesse);
      const variantes = await promesse;
      terminees.add(promesse);
      // Après l'attente d'un calcul, la version est relue au moment de rendre.
      if (attendue && (await relire(id)) !== version) throw retiree();
      let rendue = rendues.get(id);
      if (!rendue) rendues.set(id, (rendue = { versions: new Set(), formats: new Set() }));
      rendue.versions.add(version);
      for (const f of formats) rendue.formats.add(f);
      return variantes;
    })();
  };

  return Object.assign(obtenir, {
    async controler(): Promise<BilanVariantes> {
      const bilan: BilanVariantes = { signalees: [], confirmees: [] };
      if (!relire) return bilan;
      // Une consultation par lot de 100 images ; sans lecture groupée, 16 lectures à la fois.
      const [taille, lireLot] = o.versions
        ? [100, o.versions]
        : [
            16,
            async (lot: readonly string[]) =>
              new Map(await Promise.all(lot.map(async (id) => [id, await relire(id)] as const))),
          ];
      const ids = [...rendues.keys()];
      for (let i = 0; i < ids.length; i += taille) {
        const lot = ids.slice(i, i + taille);
        const lues = await lireLot(lot);
        for (const id of lot) {
          const v = lues.get(id);
          const { versions, formats } = rendues.get(id)!;
          // Une image absente de la réponse compte comme retirée.
          if (!v || versions.size !== 1 || !versions.has(v)) bilan.signalees.push(id);
          else bilan.confirmees.push([id, [...formats]]);
        }
      }
      return bilan;
    },
  });
}

/** Ce que le contrôle final reçoit d'un préparateur : les images signalées et les fichiers attendus dans la construction. */
export interface ControleFinal {
  signalees: string[];
  fichiers: string[];
}

/**
 * Inscrit le contrôle final d'un préparateur : `outils/controle-variantes.mjs` l'appelle une fois toutes les pages écrites, dans
 * le même processus que la construction. `chemin` donne le fichier écrit pour un format d'une image, relatif au dossier construit
 * (celui de sa route) : tout autre fichier image y est refusé.
 */
export function inscrireControleFinal(
  nom: string,
  preparateur: PreparateurVariantes,
  chemin: (id: string, format: string) => string,
) {
  const g = globalThis as { [REGISTRE]?: Map<string, () => Promise<ControleFinal>> };
  (g[REGISTRE] ??= new Map()).set(nom, async () => {
    const { signalees, confirmees } = await preparateur.controler();
    return {
      signalees,
      fichiers: confirmees.flatMap(([id, formats]) => formats.map((f) => chemin(id, f))),
    };
  });
}
