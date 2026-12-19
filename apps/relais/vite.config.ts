import { fileURLToPath, URL } from 'node:url';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import { defineConfig, loadEnv } from 'vite';
import { VitePWA } from 'vite-plugin-pwa';

export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), 'VITE_');
  const base = env.VITE_BASE || '/';
  const versionApp = (process.env.GITHUB_SHA ?? 'local').slice(0, 7);

  return {
    base,
    resolve: { alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) } },
    define: { __VERSION_APP__: JSON.stringify(versionApp) },
    plugins: [
      react(),
      tailwindcss(),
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
          navigateFallback: 'index.html',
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
