// Lot 3a (ticket 314), revue du pilote et arbitrage du 13/12 : les dossiers `medias/` et `photos/` du site construit sont
// réservés aux images générées. Au démarrage, la construction refuse tout apport de `public/` dans ces dossiers (un fichier, un
// dossier vide, un lien, quelle que soit la casse). Une fois toutes les pages écrites, chaque préparateur d'images
// (src/partage/variantes.ts) inscrit ici de quoi relire, par lots, la version publique de ce qu'il a rendu, le chemin de chaque
// variante ainsi confirmée et l'empreinte des octets rendus. Seuls ces fichiers, avec ces octets, restent : tout autre fichier
// des deux dossiers (quelle que soit son extension), un lien (jamais suivi), un dossier remplacé par un lien, une image retirée,
// remplacée ou rattachée à une autre fiche pendant la construction (même après son dernier format), un format qu'aucune image
// confirmée n'a préparé, un homonyme aux autres octets ou le dossier d'un préparateur non inscrit sont effacés, et la
// construction est refusée. Une panne de ce contrôle efface tout et refuse aussi. Des fichiers sans aucun contrôle inscrit : refus.
import { createHash } from 'node:crypto';
import { lstat, readdir, readFile, rm } from 'node:fs/promises';
import { basename, join, relative, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const REGISTRE = Symbol.for('ntanova.controles-variantes');
const DOSSIERS = ['medias', 'photos'];

/** Refuse tout apport statique dans les dossiers des images générées, sans rien suivre ni rien changer. */
export async function refuserLesApportsStatiques(publique) {
  const entrees = await readdir(publique, { withFileTypes: true }).catch((e) => {
    if (e.code === 'ENOENT') return [];
    throw e;
  });
  const apports = entrees.filter((e) => DOSSIERS.includes(e.name.toLowerCase()));
  if (apports.length)
    throw new Error(
      `public/${apports.map((e) => e.name).join(', public/')} : les dossiers medias/ et photos/ sont réservés aux images générées. Construction refusée.`,
    );
}

/**
 * Toutes les entrées des deux dossiers qui ne sont pas des dossiers : fichiers, liens (jamais suivis) et autres. Un des deux
 * dossiers remplacé par un lien ou un fichier est rendu à part.
 */
async function entrees(racine) {
  const trouvees = [];
  const remplaces = [];
  for (const d of DOSSIERS) {
    const dossier = join(racine, d);
    const info = await lstat(dossier).catch((e) => {
      if (e.code === 'ENOENT') return null;
      throw e;
    });
    if (!info) continue;
    if (!info.isDirectory()) {
      remplaces.push(dossier);
      continue;
    }
    for (const e of await readdir(dossier, { recursive: true, withFileTypes: true }))
      if (!e.isDirectory())
        trouvees.push({ chemin: join(e.parentPath, e.name), fichier: e.isFile() });
  }
  return { trouvees, remplaces };
}

const empreinte = async (chemin) =>
  createHash('sha256')
    .update(await readFile(chemin))
    .digest('hex');

/**
 * @param {string} racine le dossier construit
 * @param {Map<string, () => Promise<{ signalees: string[], fichiers: Record<string, string[]>, versions?: Record<string, { attendu: string, version: string }> }>> | undefined} registre
 * @param {Map<string, { attendu: string, version: string }>} [versions] reçoit la version de chaque fichier confirmé (ticket 316)
 * @returns {Promise<number>} le nombre de fichiers contrôlés
 */
export async function controlerLesImages(racine, registre, versions) {
  const { trouvees, remplaces } = await entrees(racine);
  const tous = trouvees.map((t) => t.chemin);
  // `rm` sans `recursive` efface un lien, jamais sa cible.
  const effacer = (liste) => Promise.all(liste.map((f) => rm(f, { force: true })));
  if (remplaces.length) {
    await effacer([...remplaces, ...tous]);
    throw new Error(
      `${remplaces.map((d) => basename(d)).join(', ')} : dossier d'images remplacé par un lien ou un fichier, effacé, construction refusée.`,
    );
  }
  if (!trouvees.length) return 0;
  if (!registre?.size) {
    await effacer(tous);
    throw new Error('Contrôle final des images indisponible : construction refusée.');
  }
  const retirees = new Set();
  /** Le chemin relatif de chaque variante confirmée, et les empreintes des octets rendus pour elle. */
  const attendus = new Map();
  try {
    for (const controler of registre.values()) {
      const { signalees, fichiers, versions: confirmees } = await controler();
      for (const [f, v] of Object.entries(confirmees ?? {})) versions?.set(f, v);
      for (const id of signalees) retirees.add(id);
      for (const [f, empreintes] of Object.entries(fichiers))
        attendus.set(f, new Set([...(attendus.get(f) ?? []), ...empreintes]));
    }
  } catch (e) {
    await effacer(tous);
    throw new Error('Contrôle final des images en panne : construction refusée.', { cause: e });
  }
  const deRetiree = (f) => [...retirees].some((id) => basename(f).startsWith(id));
  const refuses = [];
  for (const { chemin, fichier } of trouvees) {
    // Correspondance exacte : un fichier ordinaire, au chemin d'une variante confirmée, avec les octets rendus pour elle.
    const acceptes = attendus.get(relative(racine, chemin).split(sep).join('/'));
    const valide = fichier && !deRetiree(chemin) && acceptes?.has(await empreinte(chemin)) === true;
    if (!valide) refuses.push(chemin);
  }
  if (refuses.length || retirees.size) {
    await effacer(refuses);
    const sansVariante = refuses.filter((f) => !deRetiree(f)).length;
    const causes = [
      ...(retirees.size
        ? [`${retirees.size} image(s) retirée(s) ou remplacée(s) pendant la construction`]
        : []),
      ...(sansVariante ? [`${sansVariante} fichier(s) sans variante autorisée`] : []),
    ];
    throw new Error(
      `${causes.join(' ; ')} : fichiers effacés, construction refusée, reconstruire.`,
    );
  }
  return trouvees.length;
}

/** @returns {import('astro').AstroIntegration} */
export default function controleVariantes() {
  return {
    name: 'ntanova-controle-variantes',
    hooks: {
      'astro:config:setup': async ({ config, command }) => {
        if (command === 'build' || command === 'dev')
          await refuserLesApportsStatiques(fileURLToPath(config.publicDir));
      },
      'astro:build:done': async ({ dir, logger }) => {
        const n = await controlerLesImages(
          fileURLToPath(dir),
          globalThis[REGISTRE],
          // Seulement pour la publication ciblée (`outils/publication.mjs`), qui suit ce contrôle.
          globalThis[Symbol.for('ntanova.publication-images')]?.versions,
        );
        if (n) logger.info(`${n} images contrôlées après la construction.`);
      },
    },
  };
}
