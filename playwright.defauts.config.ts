import { defineConfig, devices } from '@playwright/test';
import { portDesParcours } from './playwright.port';

// U00a : les quatre défauts de la recherche publique, reproduits sur le site construit avec le faux serveur
// (`pnpm test:parcours:preparer` d'abord, dans une copie du dépôt sans `.env`). À part des parcours : ces tests décrivent
// des défauts présents, et aucun correctif Astro n'est décidé. Ordinateur, comme la constatation du 20/12.
const port = portDesParcours();

export default defineConfig({
  testDir: 'tests/defauts',
  reporter: 'list',
  use: {
    ...devices['Desktop Chrome'],
    viewport: { width: 1366, height: 800 },
    baseURL: `http://127.0.0.1:${port}`,
    // Sans lui, `/recherche.json` pourrait venir du cache au lieu du jeu fictif.
    serviceWorkers: 'block',
  },
  webServer: {
    command: `pnpm exec wrangler dev --ip 127.0.0.1 --port ${port}`,
    env: { WRANGLER_SEND_METRICS: 'false' },
    url: `http://127.0.0.1:${port}`,
    reuseExistingServer: false,
  },
});
