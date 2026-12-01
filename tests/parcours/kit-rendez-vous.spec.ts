// Le kit du rendez-vous (étape 6 du chantier « page de l'école », D1, ticket 252) : dans l'administration, le lien stable, le
// QR construit avec le site et le message à la direction ; sur le site, l'affiche A4 d'une page confirmée, sans script, et
// aucune affiche pour une page qui ne l'est pas. Sans violation de la politique de sécurité du contenu.
import { expect, test, type Page } from '@playwright/test';
import { ouvrirFiche } from './aides';

test.beforeEach(async ({ context }) => {
  await context.addInitScript(() => {
    const w = window as unknown as { __violations: string[] };
    w.__violations = [];
    document.addEventListener('securitypolicyviolation', (e) =>
      w.__violations.push(`${e.effectiveDirective} ${e.blockedURI}`),
    );
  });
});

const violations = (page: Page) =>
  page.evaluate(() => (window as unknown as { __violations: string[] }).__violations);

// Le scénario des planches admin : « Complexe scolaire Les Palmiers · Site 1 », publiée, confirmée, avec un numéro publié ;
// « Centre préscolaire du Marché », publiée sans confirmation ni numéro. Le faux serveur donne à toute page le numéro 158427.
async function ouvrirLeKit(page: Page, nom: RegExp) {
  await page.goto('/admin/?scenario=admin#ecoles');
  await page.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
  await expect(page.getByRole('heading', { name: 'Écoles', level: 1 })).toBeAttached();
  await ouvrirFiche(page.getByRole('row', { name: nom }).first());
  await page.getByRole('button', { name: 'Kit du rendez-vous' }).click();
  return page.getByRole('dialog', { name: /Kit du rendez-vous/ });
}

const messageDe = async (kit: ReturnType<Page['getByRole']>) =>
  decodeURIComponent(
    (await kit.getByRole('link', { name: 'Ouvrir dans WhatsApp' }).getAttribute('href'))!,
  );

test('l’administration : le lien stable, son QR, le message à la direction ; pas d’affiche sans confirmation', async ({
  page,
  context,
}) => {
  await context.grantPermissions(['clipboard-read', 'clipboard-write']);
  const kit = await ouvrirLeKit(page, /Centre préscolaire du Marché/);

  // Le lien court du site public, celui que le QR encode : il survit à un changement de nom.
  await expect(kit.getByText('https://ntanova.com/ecoles/158427/', { exact: true })).toBeVisible();
  await kit.getByRole('button', { name: 'Copier' }).click();
  await expect(kit.getByRole('status')).toHaveText('Lien copié.');
  expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(
    'https://ntanova.com/ecoles/158427/',
  );

  // Le QR est le fichier construit avec le site, chargé (pas une image cassée), et se télécharge.
  const qr = kit.getByRole('img', { name: 'QR de la page de Centre préscolaire du Marché' });
  await expect(qr).toHaveAttribute('src', '/partage/qr/158427.svg');
  await expect.poll(() => qr.evaluate((i: HTMLImageElement) => i.naturalWidth)).toBeGreaterThan(0);
  await expect(kit.getByRole('link', { name: 'Télécharger le QR' })).toHaveAttribute(
    'download',
    'qr-ntanova-158427.svg',
  );

  // L'affiche parle au nom de l'école : seulement pour une page confirmée par la direction (registre, 29/10).
  await expect(kit.getByRole('link', { name: /Affiche à imprimer/ })).toHaveCount(0);
  await expect(kit).toContainText('L’affiche se fait quand la direction a confirmé sa page.');

  // Le message : le lien public, rien de demandé (D2), relu avant publication (D3). Sans numéro publié, WhatsApp demande
  // à qui écrire ; rien ne part seul.
  const message = await messageDe(kit);
  expect(message).toMatch(/^https:\/\/wa\.me\/\?text=/);
  expect(message).toContain(
    'Voici la page de Centre préscolaire du Marché sur NTanova\u00a0: https://ntanova.com/ecoles/158427/',
  );
  expect(message).toContain('On ne vous demande rien pour votre page.');
  expect(await violations(page)).toEqual([]);
});

test('l’administration : une page confirmée a son affiche, et WhatsApp s’ouvre sur le numéro publié', async ({
  page,
}) => {
  const kit = await ouvrirLeKit(page, /Site 1/);
  await expect(kit.getByRole('link', { name: /Affiche à imprimer/ })).toHaveAttribute(
    'href',
    '/partage/affiche/158427/',
  );
  await expect(kit).toContainText('Numéro publié avec son accord');
  expect(await messageDe(kit)).toMatch(/^https:\/\/wa\.me\/242060000001\?text=/);
  expect(await violations(page)).toEqual([]);
});

test('le site : l’affiche A4 d’une page confirmée, sans script ni indexation ; aucune pour une page non confirmée', async ({
  page,
}) => {
  const r = await page.goto('/partage/affiche/158427/');
  expect(r?.status()).toBe(200);
  await expect(page.locator('h1')).toHaveText('[Groupe scolaire Exemple]');
  await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', 'noindex');
  await expect(
    page.getByRole('img', { name: 'QR de la page de [Groupe scolaire Exemple]' }),
  ).toBeVisible();
  await expect(page.locator('.lien')).toHaveText('ntanova.com/ecoles/158427');
  expect(await page.locator('script:not([type="application/ld+json"])').count()).toBe(0);
  expect(await violations(page)).toEqual([]);

  // Une page relevée, non confirmée : son QR existe, son affiche non.
  expect((await page.request.get('/partage/affiche/482913/')).status()).toBe(404);
  const qr = await page.request.get('/partage/qr/482913.svg');
  expect(qr.headers()['content-type']).toContain('image/svg+xml');
  expect(await qr.text()).toContain('<title>QR de la page de [Complexe scolaire Exemple]');
});
