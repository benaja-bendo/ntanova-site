// Lot 3a (ticket 314), revue du pilote : dernier contrôle des images produites, une fois toutes les pages écrites. Chaque
// préparateur d'images (src/partage/variantes.ts) inscrit ici de quoi relire, par lots, la version publique de ce qu'il a rendu,
// et le chemin de chaque variante ainsi confirmée. Seuls ces fichiers restent dans `medias/` et `photos/` : une image retirée ou
// remplacée pendant la construction (même après son dernier format), un format qu'aucune image confirmée n'a préparé, un fichier
// copié d'ailleurs ou le dossier d'un préparateur non inscrit sont effacés, et la construction est refusée. Une panne de ce
// contrôle efface toutes les images et refuse aussi. Des images sans aucun contrôle inscrit : refus.
import { readdir, rm } from 'node:fs/promises';
import { basename, join, relative, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const REGISTRE = Symbol.for('ntanova.controles-variantes');
const DOSSIERS = ['medias', 'photos'];

async function images(racine) {
  const trouvees = [];
  for (const d of DOSSIERS) {
    const entrees = await readdir(join(racine, d), { recursive: true, withFileTypes: true }).catch(
      (e) => {
        if (e.code === 'ENOENT') return [];
        throw e;
      },
    );
    for (const e of entrees)
      if (e.isFile() && e.name.endsWith('.webp')) trouvees.push(join(e.parentPath, e.name));
  }
  return trouvees;
}

/**
 * @param {string} racine le dossier construit
 * @param {Map<string, () => Promise<{ signalees: string[], fichiers: string[] }>> | undefined} registre
 * @returns {Promise<number>} le nombre d'images contrôlées
 */
export async function controlerLesImages(racine, registre) {
  const fichiers = await images(racine);
  if (!fichiers.length) return 0;
  const effacer = (liste) => Promise.all(liste.map((f) => rm(f, { force: true })));
  if (!registre?.size) {
    await effacer(fichiers);
    throw new Error('Contrôle final des images indisponible : construction refusée.');
  }
  const retirees = new Set();
  const attendus = new Set();
  try {
    for (const controler of registre.values()) {
      const { signalees, fichiers: confirmes } = await controler();
      for (const id of signalees) retirees.add(id);
      for (const f of confirmes) attendus.add(f);
    }
  } catch (e) {
    await effacer(fichiers);
    throw new Error('Contrôle final des images en panne : construction refusée.', { cause: e });
  }
  const deRetiree = (f) => [...retirees].some((id) => basename(f).startsWith(id));
  // Correspondance exacte : le chemin relatif d'une variante confirmée, rien d'autre.
  const refuses = fichiers.filter(
    (f) => deRetiree(f) || !attendus.has(relative(racine, f).split(sep).join('/')),
  );
  if (refuses.length || retirees.size) {
    await effacer(refuses);
    const sansVariante = refuses.filter((f) => !deRetiree(f)).length;
    const causes = [
      ...(retirees.size
        ? [`${retirees.size} image(s) retirée(s) ou remplacée(s) pendant la construction`]
        : []),
      ...(sansVariante ? [`${sansVariante} fichier(s) image sans variante autorisée`] : []),
    ];
    throw new Error(
      `${causes.join(' ; ')} : fichiers effacés, construction refusée, reconstruire.`,
    );
  }
  return fichiers.length;
}

/** @returns {import('astro').AstroIntegration} */
export default function controleVariantes() {
  return {
    name: 'ntanova-controle-variantes',
    hooks: {
      'astro:build:done': async ({ dir, logger }) => {
        const n = await controlerLesImages(fileURLToPath(dir), globalThis[REGISTRE]);
        if (n) logger.info(`${n} images contrôlées après la construction.`);
      },
    },
  };
}
