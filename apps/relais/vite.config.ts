import { fileURLToPath, URL } from 'node:url';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import { defineConfig, loadEnv, type Plugin } from 'vite';
import { VitePWA } from 'vite-plugin-pwa';

/**
 * Site muet ou réseau trop faible : après deux secondes sans réponse, l'application gardée sur le téléphone s'ouvre au
 * lieu d'une page blanche. La limite s'arrête dès que le serveur répond : une page qui arrive lentement n'est pas coupée.
 * Recopié tel quel dans le service worker : ne rien y utiliser de l'extérieur.
 */
const limiteDOuverture = {
  requestWillFetch: async ({ request, state }: { request: Request; state?: MapLikeObject }) => {
    const controle = new AbortController();
    state!.minuterie = setTimeout(() => controle.abort(), 2000);
    return new Request(request, { signal: controle.signal });
  },
  fetchDidSucceed: async ({ response, state }: { response: Response; state?: MapLikeObject }) => {
    clearTimeout(state!.minuterie);
    return response;
  },
};
type MapLikeObject = Record<string, ReturnType<typeof setTimeout>>;

/**
 * Dans l'en-tête, une feuille de style qui n'arrive pas laisse la page blanche. Après le message d'attente, elle le laisse
 * paraître, et le script l'attend toujours avant d'ouvrir l'application.
 */
const messageAvantLesStyles: Plugin = {
  name: 'message-avant-les-styles',
  transformIndexHtml: {
    order: 'post',
    handler(html) {
      const feuilles = html.match(/[ \t]*<link rel="stylesheet"[^>]*>\n?/g) ?? [];
      return feuilles
        .reduce((page, feuille) => page.replace(feuille, ''), html)
        .replace('</body>', () => feuilles.join('') + '</body>');
    },
  },
};

export default defineConfig(({ mode }) => {
  const laravel = process.env.VITE_API_DRIVER === 'laravel';
  const env = laravel ? process.env : loadEnv(mode, process.cwd(), 'VITE_');
  const base = env.VITE_BASE || '/';
  const versionApp = (process.env.GITHUB_SHA ?? 'local').slice(0, 7);

  return {
    base,
    ...(laravel ? { envDir: false as const } : {}),
    resolve: {
      alias: [
        ...(laravel
          ? [
              {
                find: /^@\/api$/,
                replacement: fileURLToPath(new URL('./src/api/laravel/entree.ts', import.meta.url)),
              },
            ]
          : []),
        { find: '@', replacement: fileURLToPath(new URL('./src', import.meta.url)) },
      ],
    },
    define: { __VERSION_APP__: JSON.stringify(versionApp) },
    plugins: [
      react(),
      tailwindcss(),
      messageAvantLesStyles,
      VitePWA({
        // Le relais décide quand recharger : jamais de rechargement tout seul, une saisie ne se coupe pas.
        registerType: 'prompt',
        includeAssets: ['favicon.svg', 'apple-touch-icon.png', 'polices/*.woff2'],
        manifest: {
          name: 'NTanova · Espace relais',
          short_name: 'NTanova relais',
          lang: 'fr',
          start_url: base,
          scope: base,
          display: 'standalone',
          orientation: 'portrait',
          background_color: '#f9f4ec',
          theme_color: '#f9f4ec',
          icons: [
            { src: 'icones/icone-192.png', sizes: '192x192', type: 'image/png' },
            { src: 'icones/icone-512.png', sizes: '512x512', type: 'image/png' },
            {
              src: 'icones/icone-512.png',
              sizes: '512x512',
              type: 'image/png',
              purpose: 'maskable',
            },
          ],
        },
        workbox: {
          // L'application entière se garde pour marcher sans réseau ; Supabase et Google ne passent jamais par le cache.
          globPatterns: ['**/*.{js,css,html,svg,png,woff2}'],
          // Seuls le code et ses ressources sont publics. L'entrée en ligne passe toujours par les droits
          // du serveur. Ni une réponse personnelle, ni une redirection de connexion ne sont stockées.
          ...(laravel
            ? {
                directoryIndex: '',
                navigateFallback: null,
                runtimeCaching: [
                  {
                    urlPattern: ({ request, url }: { request: Request; url: URL }) =>
                      request.mode === 'navigate' &&
                      url.origin === self.location.origin &&
                      url.pathname === '/',
                    handler: 'NetworkOnly' as const,
                    options: {
                      precacheFallback: { fallbackURL: '/index.html' },
                      plugins: [limiteDOuverture],
                    },
                  },
                ],
              }
            : { navigateFallback: 'index.html' }),
          cleanupOutdatedCaches: true,
          // La première installation prend la main tout de suite ; une mise à jour attend le relais (`prompt`).
          clientsClaim: true,
        },
        devOptions: { enabled: false },
      }),
    ],
    server: { port: 5174, strictPort: false },
    build: { sourcemap: false },
  };
});
