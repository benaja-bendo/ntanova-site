import { defineConfig, devices } from '@playwright/test';
import { portDesParcours } from './playwright.port';

// Suite locale distincte. Les parcours existants et la CI Astro ne dépendent pas de PHP.
const port = portDesParcours();
const baseURL = `http://127.0.0.1:${port}`;

export default defineConfig({
  testDir: 'tests/parcours',
  testMatch: '**/*.laravel.ts',
  reporter: 'list',
  use: { ...devices['Moto G4'], baseURL, javaScriptEnabled: false },
  webServer: {
    cwd: 'apps/laravel',
    command: `php artisan serve --host=127.0.0.1 --port=${port} --tries=1 --no-reload`,
    // Les réglages publics de la construction fictive d'Astro (test:parcours:preparer), pour comparer les deux rendus.
    env: {
      APP_ENV: 'testing',
      APP_URL: baseURL,
      NTANOVA_WHATSAPP: '242000000000',
      NTANOVA_ESPACE_ECOLE: 'ouvert',
      NTANOVA_FORMULAIRES: 'fermes',
    },
    url: `${baseURL}/up`,
    reuseExistingServer: false,
  },
});
