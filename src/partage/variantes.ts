/**
 * Lot 3a (ticket 314) : une version autorisée d'une image donne une seule préparation de ses variantes WebP.
 *
 * Sans dépôt (par défaut), la préparation vit le temps d'une construction, comme depuis le lot 1 (ticket 309) : une lecture de la
 * source par version, toutes ses variantes en une fois. Avec un dossier (`NTANOVA_VARIANTES`, chemin absolu, hors du site
 * servi), les variantes survivent au redémarrage : une version déjà préparée ne se relit ni ne se transforme.
 *
 * Réutiliser des octets ne vaut jamais autorisation (revue du pilote). Avec ou sans dépôt, chaque rendu relit la version
 * publique pour la fiche qui attend l'image (son rattachement, arbitrage du 13/12) : une version retirée, refusée, remplacée ou
 * rattachée à une autre fiche n'est jamais rendue, et une panne de cette lecture arrête la construction. Les octets se
 * retrouvent par version, jamais ceux d'une autre. Après l'attente d'un calcul ou d'un verrou, la version est relue ; un
 * retrait pendant le calcul fait abandonner l'écriture, un retrait pendant l'écriture refuse le rendu. Une fois toutes les
 * pages écrites, le contrôle final (`outils/controle-variantes.mjs`) relit, par lots, la version de chaque image rendue et
 * n'accepte dans la construction que les octets rendus pour les variantes ainsi confirmées. Le dépôt ne garde ni original ni
 * métadonnée.
 *
 * Réserves avant d'activer le dépôt (désactivé par défaut ; revue Gemini et arbitrage du 13/12). Aucune ne permet de rendre une
 * version non autorisée, puisque chaque rendu relit le droit et que le contrôle final compare les octets rendus ; elles coûtent
 * des recalculs ou font échouer une construction concurrente :
 * - `elaguer` efface le dossier d'une image retirée du catalogue de cette construction, verrou et dossier temporaire compris,
 *   même si une autre construction, au catalogue différent, les utilise encore ;
 * - entre la relecture qui suit le calcul et l'écriture, une autre construction peut avoir écrit une version plus récente :
 *   l'écriture de l'ancienne l'efface, et elle se recalculera ;
 * - un verrou est jugé abandonné à 120 s (date du dossier, non rafraîchie) : deux attentes peuvent le reprendre ensemble, et une
 *   préparation plus longue peut être doublée ; après un arrêt brutal, la même image attend jusqu'à 120 s.
 * Avant activation : une seule construction à la fois par dépôt, sur un disque local, jamais un dossier servi ni partagé entre
 * deux machines.
 */
import { createHash, randomUUID } from 'node:crypto';
import { mkdir, readdir, readFile, rename, rm, stat, writeFile } from 'node:fs/promises';
import { isAbsolute, join, relative, resolve } from 'node:path';
import { aUnePreuveDeSource, type SourceImage } from '../modele/image-servie';

export interface Variantes {
  fichiers: Record<string, Uint8Array>;
  portrait: boolean;
  /** Empreinte(s) d'un validateur HTTP fort du stockage, jamais un original ni un chemin privé. */
  source?: Readonly<SourceImage>;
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
  /**
   * Réserve la préparation de la clé entre processus ; rend la fonction qui la libère. `attente` dit si le verrou était déjà
   * pris (absent : on le suppose, et le droit est relu).
   */
  reserver(cle: string): Promise<Liberation>;
  /** Écrit toutes les variantes d'un coup (dossier temporaire puis renommage) et efface les autres versions de l'image. */
  ecrire(cle: string, variantes: Variantes): Promise<void>;
  /** Efface les images d'un genre qui ne sont plus publiques, et les restes d'une préparation interrompue. */
  elaguer(genre: string, publiques: ReadonlySet<string>): Promise<void>;
}

export type Liberation = (() => Promise<void>) & { attente?: boolean };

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
      let manifeste: {
        portrait: boolean;
        fichiers: Record<string, string>;
        source?: Readonly<SourceImage>;
      };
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
      return {
        fichiers,
        portrait: manifeste.portrait === true,
        ...(aUnePreuveDeSource(manifeste.source) ? { source: manifeste.source } : {}),
      };
    },

    async reserver(cle) {
      const verrou = `${chemin(cle)}.verrou`;
      await mkdir(join(verrou, '..'), { recursive: true });
      let attente = false;
      for (;;) {
        try {
          await mkdir(verrou);
          return Object.assign(() => rm(verrou, { recursive: true, force: true }), { attente });
        } catch (e) {
          if ((e as NodeJS.ErrnoException).code !== 'EEXIST') throw e;
          attente = true;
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
          JSON.stringify({
            portrait: variantes.portrait,
            fichiers,
            ...(aUnePreuveDeSource(variantes.source) ? { source: variantes.source } : {}),
          }),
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

/**
 * Ce qu'une construction a rendu d'une image : les versions servies, les fiches qui l'attendaient, et pour chaque format les
 * empreintes des octets rendus.
 */
export interface Rendue {
  versions: Set<string>;
  attendus: Set<string>;
  formats: Map<string, Set<string>>;
}

export interface OptionsVariantes {
  genre: string;
  depot: DepotVariantes | null;
  /**
   * La version publique de l'image pour la fiche qui l'attend (`attendu`), `null` si elle n'est pas (ou plus) autorisée ou si
   * elle est rattachée ailleurs ; une panne lève. Relue à chaque rendu. Absente (préparation du lot 1), aucun contrôle et aucun
   * dépôt.
   */
  version?: (id: string, attendu: string) => Promise<string | null>;
  /**
   * Les versions publiques de plusieurs images en une consultation, chacune pour la fiche qui l'attend (`null` pour celles qui
   * ne sont pas autorisées ; une panne lève). Sert au contrôle final ; absente, il relit image par image.
   */
  versions?: (attendus: ReadonlyMap<string, string>) => Promise<ReadonlyMap<string, string | null>>;
  /** La source de l'image ; `version`, quand elle vient d'être lue, évite de redemander ses chemins. */
  lire: (id: string, formats: readonly string[], version?: string) => Promise<Uint8Array>;
  decliner: (source: Uint8Array, formats: readonly string[]) => Promise<Variantes>;
  /**
   * Contrôle par `HEAD` qu'une entrée du dépôt `NTANOVA_VARIANTES` concorde toujours avec les octets actuels du stockage.
   * Si absent (faux catalogue), la preuve de stockage n'est pas exigée.
   */
  verifierSource?: (
    id: string,
    version: string,
    attendu: Readonly<SourceImage> | undefined,
  ) => Promise<boolean>;
  /**
   * Preuve forte relevée lors du dernier téléchargement de cette version : `SourceImage` si prouvée, `null` si le stockage
   * n'a renvoyé aucun ETag fort (ne pas mettre en dépôt), `undefined` hors stockage distant.
   */
  sourceLue?: (id: string, version: string) => Promise<SourceImage | null | undefined>;
  /** Ce qui a été rendu par image, partagé entre préparateurs d'un même genre (un par requête en développement). */
  suivi?: Map<string, Rendue>;
}

export interface BilanVariantes {
  /** Les images retirées ou remplacées depuis leur rendu, ou rendues sous deux versions. */
  signalees: string[];
  /** Les autres, avec pour chaque format rendu sous leur version, toujours publique, les empreintes des octets rendus. */
  confirmees: [string, Record<string, string[]>][];
  /** Pour chaque image confirmée, la fiche qui l'attend et la version de ses octets. */
  versions: [string, { attendu: string; version: string }][];
}

export interface PreparateurVariantes {
  /** Les variantes d'une image pour la fiche qui l'attend (`attendu`, voir `modele/rattachement-images.ts`). */
  (id: string, formats: readonly string[], attendu: string): Promise<Variantes>;
  /** Relit la version de chaque image rendue, par lots. */
  controler(): Promise<BilanVariantes>;
}

const REGISTRE = Symbol.for('ntanova.controles-variantes');
const retiree = () => new Error('Image retirée ou remplacée pendant la préparation.');

export function preparerVariantes(o: OptionsVariantes): PreparateurVariantes {
  if (o.depot && !o.version) throw new Error('Un dépôt de variantes demande la version publique.');
  const lireVersion = o.version;

  const avecDepot = async (
    depot: DepotVariantes,
    relire: (id: string) => Promise<string | null>,
    id: string,
    version: string,
    formats: readonly string[],
  ) => {
    const cle = cleVariantes(o.genre, id, version, formats);
    // Une préparation à qui manque un format demandé (manifeste incomplet) ou dont la source stockage n'est plus prouvée se
    // refait et se réécrit (revue Gemini 13/12, V2 ticket 316).
    const complete = (v: Variantes | null) => (v && formats.every((f) => v.fichiers[f]) ? v : null);
    const valide = async (v: Variantes | null): Promise<Variantes | null> => {
      const c = complete(v);
      if (!c) return null;
      if (!o.verifierSource) return c;
      return (await o.verifierSource(id, version, c.source)) ? c : null;
    };
    const deja = await valide(await depot.lire(cle));
    if (deja) return deja;
    const liberer = await depot.reserver(cle);
    try {
      // L'attente du verrou a pu durer : le droit est relu avant de prendre ce qu'une autre préparation a laissé. Sans attente,
      // aucune autre préparation n'a écrit entre-temps ; les relectures après le calcul et au rendu suffisent (arbitrage du 13/12).
      if (liberer.attente !== false) {
        if ((await relire(id)) !== version) throw retiree();
        const pendant = await valide(await depot.lire(cle));
        if (pendant) return pendant;
      }
      const variantes = await o.decliner(await o.lire(id, formats, version), formats);
      if ((await relire(id)) !== version) throw retiree();
      const source = o.sourceLue ? await o.sourceLue(id, version) : undefined;
      const preuve = source ?? undefined;
      if (source === undefined || aUnePreuveDeSource(preuve)) {
        await depot.ecrire(cle, preuve ? { ...variantes, source: preuve } : variantes);
      }
      return preuve ? { ...variantes, source: preuve } : variantes;
    } finally {
      await liberer();
    }
  };

  const demandes = new Map<
    string,
    { id: string; version: string; formats: readonly string[]; attendu: string }
  >();
  const calculer = memoire(async (cle: string) => {
    const { id, version, formats, attendu } = demandes.get(cle)!;
    if (!lireVersion) return o.decliner(await o.lire(id, formats), formats);
    if (!o.depot) return o.decliner(await o.lire(id, formats, version), formats);
    return avecDepot(o.depot, (i) => lireVersion(i, attendu), id, version, formats);
  });
  const terminees = new WeakSet<Promise<Variantes>>();
  const cleDe = (id: string, version: string, formats: readonly string[], attendu: string) => {
    // La version et la fiche font partie de la clé : un remplacement n'est jamais servi avec les octets de l'ancienne version.
    const cle = `${id}|${version}|${attendu}|${[...formats].sort().join(',')}`;
    demandes.set(cle, { id, version, formats, attendu });
    return cle;
  };
  const rendues = o.suivi ?? new Map<string, Rendue>();
  const empreintes = new WeakMap<Variantes, Map<string, string>>();
  const suivre = (
    id: string,
    version: string,
    attendu: string,
    formats: readonly string[],
    variantes: Variantes,
  ) => {
    let rendue = rendues.get(id);
    if (!rendue)
      rendues.set(id, (rendue = { versions: new Set(), attendus: new Set(), formats: new Map() }));
    rendue.versions.add(version);
    rendue.attendus.add(attendu);
    let connues = empreintes.get(variantes);
    if (!connues) empreintes.set(variantes, (connues = new Map()));
    for (const f of formats) {
      const octets = variantes.fichiers[f];
      if (!octets) continue;
      let e = connues.get(f);
      if (!e) connues.set(f, (e = empreinte(octets)));
      rendue.formats.set(f, (rendue.formats.get(f) ?? new Set()).add(e));
    }
  };

  const obtenir = (id: string, formats: readonly string[], attendu: string): Promise<Variantes> => {
    // Sans lecture de version (préparation du lot 1) : la même promesse pour la même image, tant qu'elle reste en mémoire.
    if (!lireVersion) return calculer(cleDe(id, '', formats, ''));
    const relire = (i: string) => lireVersion(i, attendu);
    return (async () => {
      const version = await relire(id);
      if (!version) throw new Error('Image non autorisée.');
      const promesse = calculer(cleDe(id, version, formats, attendu));
      const attendue = !terminees.has(promesse);
      const variantes = await promesse;
      terminees.add(promesse);
      // Après l'attente d'un calcul, la version est relue au moment de rendre.
      if (attendue && (await relire(id)) !== version) throw retiree();
      suivre(id, version, attendu, formats, variantes);
      return variantes;
    })();
  };

  return Object.assign(obtenir, {
    async controler(): Promise<BilanVariantes> {
      const bilan: BilanVariantes = { signalees: [], confirmees: [], versions: [] };
      if (!lireVersion) return bilan;
      // Une consultation par lot de 100 images ; sans lecture groupée, 16 lectures à la fois.
      const [taille, lireLot] = o.versions
        ? [100, o.versions]
        : [
            16,
            async (lot: ReadonlyMap<string, string>) =>
              new Map(
                await Promise.all(
                  [...lot].map(async ([id, a]) => [id, await lireVersion(id, a)] as const),
                ),
              ),
          ];
      const ids = [...rendues.keys()];
      for (let i = 0; i < ids.length; i += taille) {
        const lot = ids.slice(i, i + taille);
        // Une image attendue par deux fiches différentes est signalée sans consultation.
        const attendus = new Map(
          lot.flatMap((id) => {
            const { attendus: a } = rendues.get(id)!;
            return a.size === 1 ? [[id, [...a][0]!] as const] : [];
          }),
        );
        const lues = attendus.size ? await lireLot(attendus) : new Map<string, string | null>();
        for (const id of lot) {
          const v = lues.get(id);
          const { versions, formats } = rendues.get(id)!;
          // Une image absente de la réponse compte comme retirée.
          if (!v || !attendus.has(id) || versions.size !== 1 || !versions.has(v))
            bilan.signalees.push(id);
          else {
            bilan.confirmees.push([
              id,
              Object.fromEntries([...formats].map(([f, e]) => [f, [...e]])),
            ]);
            bilan.versions.push([id, { attendu: attendus.get(id)!, version: v }]);
          }
        }
      }
      return bilan;
    },
  });
}

/**
 * Ce que le contrôle final reçoit d'un préparateur : les images signalées et, pour chaque fichier attendu dans la construction,
 * les empreintes SHA-256 des octets rendus.
 */
export interface ControleFinal {
  signalees: string[];
  fichiers: Record<string, string[]>;
  /** Pour chacun de ces fichiers, la fiche qui l'attend et la version de ses octets (publication ciblée, ticket 316). */
  versions: Record<string, { attendu: string; version: string }>;
}

/**
 * Inscrit le contrôle final d'un préparateur : `outils/controle-variantes.mjs` l'appelle une fois toutes les pages écrites, dans
 * le même processus que la construction. `chemin` donne le fichier écrit pour un format d'une image, relatif au dossier construit
 * (celui de sa route) : tout autre fichier y est refusé, comme ce fichier s'il ne porte pas les octets rendus.
 */
export function inscrireControleFinal(
  nom: string,
  preparateur: PreparateurVariantes,
  chemin: (id: string, format: string) => string,
) {
  const g = globalThis as { [REGISTRE]?: Map<string, () => Promise<ControleFinal>> };
  (g[REGISTRE] ??= new Map()).set(nom, async () => {
    const { signalees, confirmees, versions } = await preparateur.controler();
    const versionDe = new Map(versions);
    return {
      signalees,
      fichiers: Object.fromEntries(
        confirmees.flatMap(([id, formats]) =>
          Object.entries(formats).map(([f, e]) => [chemin(id, f), e] as const),
        ),
      ),
      versions: Object.fromEntries(
        confirmees.flatMap(([id, formats]) =>
          Object.keys(formats).map((f) => [chemin(id, f), versionDe.get(id)!] as const),
        ),
      ),
    };
  });
}
