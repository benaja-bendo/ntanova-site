// Lot 3a (ticket 314), revue du pilote : dernier contrôle des images produites, une fois toutes les pages écrites. Chaque
// préparateur d'images (src/partage/variantes.ts) inscrit ici de quoi relire la version publique de ce qu'il a rendu. Une image
// retirée ou remplacée pendant la construction, même après son dernier format, voit ses fichiers effacés et la construction
// refusée ; une panne de ce contrôle efface toutes les images et refuse aussi. Des images sans contrôle inscrit : refus.
import { readdir, rm } from 'node:fs/promises';
import { basename, join } from 'node:path';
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
 * @param {Map<string, () => Promise<string[]>> | undefined} registre
 * @returns {Promise<number>} le nombre d'images contrôlées
 */
export async function controlerLesImages(racine, registre) {
  const fichiers = await images(racine);
  if (!fichiers.length) return 0;
  const effacer = (garder) =>
    Promise.all(fichiers.filter((f) => !garder(f)).map((f) => rm(f, { force: true })));
  if (!registre?.size) {
    await effacer(() => false);
    throw new Error('Contrôle final des images indisponible : construction refusée.');
  }
  const retirees = new Set();
  try {
    for (const controler of registre.values()) for (const id of await controler()) retirees.add(id);
  } catch (e) {
    await effacer(() => false);
    throw new Error('Contrôle final des images en panne : construction refusée.', { cause: e });
  }
  if (retirees.size) {
    await effacer((f) => ![...retirees].some((id) => basename(f).startsWith(id)));
    throw new Error(
      `${retirees.size} image(s) retirée(s) ou remplacée(s) pendant la construction : fichiers effacés, reconstruire.`,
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
