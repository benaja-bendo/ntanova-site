import { defineConfig, devices } from '@playwright/test';

// Le parcours privé des comptes Laravel, à 360 px sans JavaScript. Il ne se lance que par
// `node outils/recette/recette-laravel.mjs parcours-portable`, qui restaure une copie jetable (56632) et lui passe ses
// réglages ; la base en cours n'est pas utilisée. Les parcours publics (playwright.laravel.config.ts) restent à part.
const port = 8012;
const baseURL = `http://127.0.0.1:${port}`;
if (process.env['NTANOVA_COMPTES_PORT'] !== '56632')
  throw new Error('Lancer par : node outils/recette/recette-laravel.mjs parcours-portable');
// Ni Playwright ni le serveur qu'il lance ne reçoivent le mot de passe du superutilisateur de la copie (réservé aux
// tests HTTP, `postgres-laravel.sh essai-http`).
if ('NTANOVA_ESSAI_SUPER_MDP' in process.env)
  throw new Error('Mot de passe du superutilisateur de la copie présent : refusé.');

export default defineConfig({
  testDir: 'tests/parcours',
  testMatch: '**/*.compte-laravel.ts',
  reporter: 'list',
  workers: 1,
  use: { ...devices['Moto G4'], baseURL, javaScriptEnabled: false },
  webServer: {
    cwd: 'apps/laravel',
    command: `php artisan serve --host=127.0.0.1 --port=${port} --tries=1 --no-reload`,
    env: { ...(process.env as Record<string, string>), APP_URL: baseURL },
    url: `${baseURL}/up`,
    reuseExistingServer: false,
  },
});
