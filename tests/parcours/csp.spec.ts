import { expect, test, type Page } from '@playwright/test';
import { prendrePhotoEtPosition, seConnecter } from './aides';
import { servirLesTuiles } from './aides-carte';

// La politique de sécurité du contenu (lot 0, volet 3, ticket 248), BLOQUANTE, telle que Wrangler la sert depuis
// `dist/_headers` : l'en-tête reçu, puis aucune violation sur les pages qui exécutent du code (scripts en ligne, carte et
// son worker, relais avec photo et position, administration avec code QR, formulaires). Sur le faux serveur : les appels
// à la vraie base et Google se vérifient dans `outils/recette/exercice-mfa.mjs` (pile éphémère).

test.use({ permissions: ['geolocation'], geolocation: { latitude: -4.8, longitude: 11.9 } });

test.beforeEach(async ({ context }) => {
  await servirLesTuiles(context);
  await context.addInitScript(() => {
    const w = window as unknown as { __violations: string[] };
    w.__violations = [];
    document.addEventListener('securitypolicyviolation', (e) =>
      w.__violations.push(
        `${e.effectiveDirective} ${e.blockedURI} ${e.sourceFile}:${e.lineNumber}`,
      ),
    );
  });
});

const violations = (page: Page) =>
  page.evaluate(() => (window as unknown as { __violations: string[] }).__violations);

test('l’en-tête reçu est la politique bloquante, avec les scripts en ligne par leur empreinte', async ({
  page,
}) => {
  const r = await page.goto('/');
  const csp = r?.headers()['content-security-policy'] ?? '';
  expect(r?.headers()['content-security-policy-report-only']).toBeUndefined();
  expect(csp).toMatch(/^default-src 'self'; script-src 'self' 'sha256-/);
  expect(csp).not.toContain("script-src 'self' 'unsafe-inline'");
  expect(csp).not.toContain('unsafe-eval');
  expect(csp).toContain("object-src 'none'");
  expect(csp).toContain("frame-ancestors 'none'");
  expect(csp).toContain("worker-src 'self' blob:");
  // La même politique sur l'administration et le relais, avec leurs propres permissions.
  for (const adresse of ['/admin/', '/relais/']) {
    const h = (await page.request.get(adresse)).headers();
    expect(h['content-security-policy']).toBe(csp);
  }
  expect((await page.request.get('/relais/')).headers()['permissions-policy']).toBe(
    'camera=(self), microphone=(), geolocation=(self)',
  );
});

test('le site public : aucune violation (accueil, liste, carte, fiche, formulaires, S’orienter)', async ({
  page,
}) => {
  await page.addInitScript(() => {
    Object.defineProperty(navigator, 'share', { value: undefined, configurable: true });
    Object.defineProperty(navigator, 'clipboard', {
      value: { writeText: async () => {} },
      configurable: true,
    });
  });
  await page.route('https://wa.me/**', (route) => route.abort());
  const visiter = async (adresse: string) => {
    expect(await violations(page), page.url()).toEqual([]);
    await page.goto(adresse);
  };
  await page.goto('/');
  await visiter('/ecoles/');
  const ecole = page.getByRole('link', { name: /Exemple/ }).first();
  await expect(ecole).toBeVisible();
  expect(await violations(page), page.url()).toEqual([]);
  await ecole.click();
  await expect(page.locator('h1')).toBeVisible();
  // Le résultat visible prouve que le script de partage a bien été autorisé.
  const partager = page.locator('[data-partager]').first();
  await partager.click();
  await expect(partager).toHaveText('Lien copié');
  await visiter('/ecoles/?vue=carte');
  await expect(page.locator('canvas.maplibregl-canvas')).toBeVisible();
  await visiter('/contact/');
  await visiter('/contribuer/');
  await visiter('/orienter/');
  await page.locator('main button').first().click();
  expect(await violations(page)).toEqual([]);
});

test('le relais : connexion, photo et position, sans violation', async ({ page }) => {
  await seConnecter(page, '/relais/');
  await expect(page.getByRole('button', { name: 'Ajouter une école' })).toBeVisible();
  await prendrePhotoEtPosition(page);
  expect(await violations(page)).toEqual([]);
});

test('l’administration : connexion et code QR de la double vérification, sans violation', async ({
  page,
}) => {
  await seConnecter(page, '/admin/#connexion');
  await page.getByRole('button', { name: 'Ajouter un appareil' }).click();
  await page.getByRole('button', { name: 'Afficher le code QR' }).click();
  await expect(page.getByRole('img', { name: 'Code QR de la double vérification' })).toBeVisible();
  expect(await violations(page)).toEqual([]);
});
