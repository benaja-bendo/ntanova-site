import { fileURLToPath } from 'node:url';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

/** Un dossier du site Astro, à la racine du dépôt. */
const racine = (/** @type {string} */ chemin) =>
  fileURLToPath(new URL(`../../${chemin}`, import.meta.url));

export default defineConfig({
  plugins: [laravel({ input: ['resources/css/app.css'], refresh: true })],
  resolve: {
    // Pendant la coexistence, les jetons et les polices d'Astro restent la seule source. Vite les copie et les
    // empreinte dans public/build : la version construite de Laravel ne dépend plus du reste du dépôt.
    alias: {
      '@ui-astro': racine('src/ui'),
      '@polices': racine('public/polices'),
    },
  },
});
