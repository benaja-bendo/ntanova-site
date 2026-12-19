import { defineConfig, devices } from '@playwright/test';

// 360 px de large : la taille des écrans des relais. L'application est construite avec le faux pilote,
// puis servie par `vite preview`, avec son service worker (les parcours hors ligne en ont besoin).
const port = Number(process.env.PLAYWRIGHT_PORT ?? 4330);

export default defineConfig({
  testDir: 'tests/parcours',
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 1 : 0,
  reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
  use: {
    baseURL: `http://127.0.0.1:${port}`,
    trace: 'retain-on-failure',
  },
  projects: [{ name: 'android-360', use: { ...devices['Moto G4'] } }],
  webServer: {
    command: `VITE_API_DRIVER=faux pnpm exec vite build && pnpm exec vite preview --host 127.0.0.1 --port ${port} --strictPort`,
    url: `http://127.0.0.1:${port}`,
    reuseExistingServer: !process.env.CI,
    timeout: 180_000,
  },
});
