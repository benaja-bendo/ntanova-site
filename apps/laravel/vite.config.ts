import { fileURLToPath } from 'node:url';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

/** Un dossier du site Astro, à la racine du dépôt. */
const racine = (chemin: string): string => fileURLToPath(new URL(`../../${chemin}`, import.meta.url));

export default defineConfig({
    // Une entrée par besoin : le socle des pages publiques, la feuille propre à une page (resources/css/pages/), puis un script
    // TypeScript (resources/js/) par page qui en demande un, chargé par @vite dans cette seule vue.
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/css/pages/accueil.css',
                'resources/css/pages/texte.css',
                'resources/css/pages/essai-annuaire.css',
                'resources/css/pages/espace.css',
            ],
            refresh: true,
        }),
    ],
    resolve: {
        // Pendant la coexistence, les jetons et les polices d'Astro restent la seule source. Vite les copie et les
        // empreinte dans public/build : la version construite de Laravel ne dépend plus du reste du dépôt.
        alias: {
            '@ui-astro': racine('src/ui'),
            '@polices': racine('public/polices'),
        },
    },
    server: {
        // Le serveur de développement ne surveille ni les paquets PHP, ni les journaux, ni les fichiers des agents.
        watch: { ignored: ['**/vendor/**', '**/storage/**', '**/.agents/**', '**/.claude/**', '**/.codex/**'] },
    },
});
