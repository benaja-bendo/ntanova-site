// Le serveur de développement ne touche jamais la base en ligne sans le dire (lot 0, ticket 248).
//
// Essai et production lisent la même base : un `astro dev` branché dessus écrit en production sous le compte connecté.
// `pnpm dev` part donc sur le faux serveur (données fictives) ; `pnpm dev:locale` sur la pile Supabase locale. Cette garde
// refuse au démarrage de `astro dev` tout adaptateur Supabase qui viserait une autre base que `127.0.0.1` ou `localhost`,
// y compris si un ancien `.env` pointe encore vers la base en ligne. Exception explicite, à ne prendre qu'en
// connaissance de cause : `NTANOVA_DEV_EN_LIGNE=oui`. Les constructions (`astro build`) ne sont pas concernées.
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { parseEnv } from 'node:util';

// Les fichiers que lit `astro dev`, du plus faible au plus fort, puis l'environnement, qui l'emporte toujours.
/** @param {string} dossier */
function environnementDuDev(dossier) {
  /** @type {Record<string, string | undefined>} */
  const env = {};
  for (const nom of ['.env', '.env.local', '.env.development', '.env.development.local']) {
    const chemin = join(dossier, nom);
    if (existsSync(chemin)) Object.assign(env, parseEnv(readFileSync(chemin, 'utf8')));
  }
  return { ...env, ...process.env };
}

/**
 * @param {{ adaptateur?: string, url?: string, enLigne?: string }} reglages
 * @returns {{ ok: true, cible: string } | { ok: false, raison: string }}
 */
export function cibleDuDev({ adaptateur, url, enLigne }) {
  if ((adaptateur ?? 'supabase') === 'faux')
    return { ok: true, cible: 'faux serveur (données fictives)' };
  const lireHote = () => {
    try {
      return url ? new URL(url).hostname : '';
    } catch {
      return '';
    }
  };
  const hote = lireHote();
  if (hote === '127.0.0.1' || hote === 'localhost')
    return { ok: true, cible: `pile locale (${hote})` };
  if (enLigne === 'oui' && hote)
    return { ok: true, cible: `BASE EN LIGNE (${hote}), sur demande explicite` };
  return {
    ok: false,
    raison:
      `astro dev refusé : l'adaptateur Supabase vise ${hote || 'aucune base'}, pas la pile locale. ` +
      'Essai et production partagent la base en ligne. Utiliser `pnpm dev` (faux serveur) ou `pnpm dev:locale` ' +
      "(pile locale) ; pour la base en ligne, l'écrire : NTANOVA_DEV_EN_LIGNE=oui.",
  };
}

/** @returns {import('astro').AstroIntegration} */
export default function gardeDev() {
  return {
    name: 'ntanova-garde-dev',
    hooks: {
      'astro:config:setup': ({ command, logger }) => {
        if (command !== 'dev') return;
        const env = environnementDuDev(process.cwd());
        const verdict = cibleDuDev({
          adaptateur: env.PUBLIC_ADAPTATEUR,
          url: env.PUBLIC_SUPABASE_URL,
          enLigne: env.NTANOVA_DEV_EN_LIGNE,
        });
        if (!verdict.ok) throw new Error(verdict.raison);
        logger.info(`Données : ${verdict.cible}`);
      },
    },
  };
}
