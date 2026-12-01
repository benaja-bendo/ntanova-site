// Le kit du rendez-vous (étape 6 du chantier « page de l'école », D1, ticket 252) : dans l'administration, le lien stable, le
// QR construit avec le site et le message à la direction ; sur le site, l'affiche A4 d'une page confirmée, sans script, et
// aucune affiche pour une page qui ne l'est pas. Sans violation de la politique de sécurité du contenu.
import { expect, test, type Page } from '@playwright/test';
import { lienDeLaPage } from '../../src/modele/kit-rendez-vous';
import { svgDuQr } from '../../src/modele/qr';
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

// Le scénario des planches admin : « Complexe scolaire Les Palmiers · Site 1 », publiée, confirmée, avec un numéro publié, page
// n° 158427 (confirmée dans le faux catalogue : son affiche est construite) ; « Centre préscolaire du Marché », publiée sans
// confirmation ni numéro, page n° 482913 (publiée, non confirmée : son QR existe, son affiche non).
async function ouvrirLeKit(page: Page, nom: RegExp) {
  await page.goto('/admin/?scenario=admin#ecoles');
  // La connexion du faux serveur se garde : au deuxième kit d'un même parcours, la liste paraît sans elle.
  const connexion = page.getByRole('button', { name: 'Continuer avec mon compte Google' });
  const titre = page.getByRole('heading', { name: 'Écoles', level: 1 });
  await expect(connexion.or(titre).first()).toBeVisible();
  if (await connexion.isVisible()) await connexion.click();
  await expect(titre).toBeAttached();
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
  await expect(kit.getByText('https://ntanova.com/ecoles/482913/', { exact: true })).toBeVisible();
  await kit.getByRole('button', { name: 'Copier' }).click();
  await expect(kit.getByRole('status')).toHaveText('Lien copié.');
  expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(
    'https://ntanova.com/ecoles/482913/',
  );

  // Le QR est le fichier construit avec le site, chargé (pas une image cassée), et se télécharge.
  const qr = kit.getByRole('img', { name: 'QR de la page de Centre préscolaire du Marché' });
  await expect(qr).toHaveAttribute('src', '/partage/qr/482913.svg');
  await expect.poll(() => qr.evaluate((i: HTMLImageElement) => i.naturalWidth)).toBeGreaterThan(0);
  await expect(kit.getByRole('link', { name: 'Télécharger le QR' })).toHaveAttribute(
    'download',
    'qr-ntanova-482913.svg',
  );

  // L'affiche parle au nom de l'école : seulement pour une page confirmée par la direction (registre, 29/10).
  await expect(kit.getByRole('link', { name: /Affiche à imprimer/ })).toHaveCount(0);
  await expect(kit).toContainText('L’affiche se fait quand la direction a confirmé sa page.');

  // Le message : le lien public, rien de demandé (D2), relu avant publication (D3). Sans numéro publié, WhatsApp demande
  // à qui écrire ; rien ne part seul.
  const message = await messageDe(kit);
  expect(message).toMatch(/^https:\/\/wa\.me\/\?text=/);
  expect(message).toContain(
    'Voici la page de Centre préscolaire du Marché sur NTanova\u00a0: https://ntanova.com/ecoles/482913/',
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

/** Le tracé du QR (le seul chemin rempli de `svgDuQr`, pas la coche de l'affiche) : il dit à lui seul quel lien le QR encode. */
const traceDuQr = (svg: string) => /<path fill="[^"]*" d="([^"]+)"/.exec(svg)?.[1];

test('deux sites, deux numéros : chacun son lien, son QR et son affiche, jamais ceux de l’autre', async ({
  page,
}) => {
  const sites = [
    { nom: /Site 1/, titre: 'Complexe scolaire Les Palmiers', numero: 158427, affiche: true },
    {
      nom: /Centre préscolaire du Marché/,
      titre: 'Centre préscolaire du Marché',
      numero: 482913,
      affiche: false,
    },
  ];
  for (const s of sites) {
    const kit = await ouvrirLeKit(page, s.nom);
    const lien = lienDeLaPage(s.numero);
    await expect(kit.getByText(lien, { exact: true })).toBeVisible();
    const autre = sites.find((x) => x !== s)!;
    await expect(kit).not.toContainText(lienDeLaPage(autre.numero));

    // Le QR montré est celui du numéro du site, et son tracé est exactement celui de son lien.
    const qr = kit.getByRole('img', { name: `QR de la page de ${s.titre}` });
    await expect(qr).toHaveAttribute('src', `/partage/qr/${s.numero}.svg`);
    const servi = await (await page.request.get(`/partage/qr/${s.numero}.svg`)).text();
    expect(servi).toContain(`: ${lien}</title>`);
    expect(traceDuQr(servi)).toBe(traceDuQr(svgDuQr(lien)));
    expect(traceDuQr(servi)).not.toBe(traceDuQr(svgDuQr(lienDeLaPage(autre.numero))));

    if (s.affiche) {
      // L'affiche du site confirmé : son numéro, son lien et son QR, ceux du bon site.
      const a = kit.getByRole('link', { name: /Affiche à imprimer/ });
      await expect(a).toHaveAttribute('href', `/partage/affiche/${s.numero}/`);
      const html = await (await page.request.get(`/partage/affiche/${s.numero}/`)).text();
      expect(html).toContain(`ntanova.com/ecoles/${s.numero}<`);
      expect(traceDuQr(html)).toBe(traceDuQr(svgDuQr(lien)));
    } else {
      await expect(kit.getByRole('link', { name: /Affiche à imprimer/ })).toHaveCount(0);
      expect((await page.request.get(`/partage/affiche/${s.numero}/`)).status()).toBe(404);
    }
  }
  expect(await violations(page)).toEqual([]);
});

test('une page confirmée à l’instant : l’affiche attend la mise à jour du site, sans lien mort, puis paraît', async ({
  page,
  context,
}) => {
  await context.grantPermissions(['clipboard-read', 'clipboard-write']);
  // La base dit « confirmée », mais le site en ligne a été construit avant : il ne sert pas encore l'affiche.
  let construite = false;
  await page.route('**/partage/affiche/158427/', (r) =>
    construite ? r.fallback() : r.fulfill({ status: 404, body: 'Introuvable' }),
  );
  const kit = await ouvrirLeKit(page, /Site 1/);

  await expect(
    kit
      .getByRole('status')
      .filter({ hasText: 'l’affiche paraît après la prochaine mise à jour du site' }),
  ).toBeVisible();
  await expect(kit.getByRole('link', { name: /Affiche à imprimer/ })).toHaveCount(0);
  await expect(kit.locator('a[href^="/partage/affiche/"]')).toHaveCount(0);

  // Le lien court reste là, et se copie.
  await kit.getByRole('button', { name: 'Copier' }).click();
  await expect(kit.getByRole('status').filter({ hasText: 'Lien copié.' })).toBeVisible();
  expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(lienDeLaPage(158427));

  // La mise à jour du site est passée : « Vérifier à nouveau » trouve l'affiche servie, et le lien mène au bon site.
  construite = true;
  await kit.getByRole('button', { name: 'Vérifier à nouveau' }).click();
  const a = kit.getByRole('link', { name: /Affiche à imprimer/ });
  await expect(a).toHaveAttribute('href', '/partage/affiche/158427/');
  await expect(
    kit.getByText('l’affiche paraît après la prochaine mise à jour du site'),
  ).toHaveCount(0);
  const [onglet] = await Promise.all([context.waitForEvent('page'), a.click()]);
  await onglet.waitForLoadState();
  await expect(onglet.locator('.lien')).toHaveText('ntanova.com/ecoles/158427');
  expect(await violations(page)).toEqual([]);
});
