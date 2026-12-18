import { readFile } from 'node:fs/promises';
import { expect, test, type Page } from '@playwright/test';

// Lot 04 de la migration Laravel (18/12/2026) : l'accueil Blade face à l'accueil Astro de la construction fictive.
// L'en-tête, le pied et le bouton « Haut » sont identiques ; le corps a la même structure, ses nombres viennent du catalogue
// Laravel (deux fiches) et non des neuf écoles fictives d'Astro.

/** Le HTML d'un bloc, sans les attributs propres à Astro, attributs triés et blancs réduits. */
async function blocNormalise(page: Page, selecteur: string): Promise<string> {
  return page.evaluate((s) => {
    const copie = document.querySelector(s)?.cloneNode(true) as Element | undefined;
    if (!copie) return '';
    for (const el of [copie, ...copie.querySelectorAll('*')]) {
      const attributs = [...el.attributes]
        .filter((a) => !a.name.startsWith('data-astro-cid'))
        .map((a) => [a.name, a.value] as const)
        .sort(([a], [b]) => a.localeCompare(b));
      for (const a of [...el.attributes]) el.removeAttribute(a.name);
      for (const [nom, valeur] of attributs) el.setAttribute(nom, valeur);
    }
    return copie.outerHTML.replace(/>\s+</g, '><').replace(/\s+/g, ' ');
  }, selecteur);
}

async function pageAstro(page: Page): Promise<Page> {
  const astro = await page.context().newPage();
  await astro.setContent(await readFile('dist/index.html', 'utf8'));
  return astro;
}

test('l’en-tête, le pied et « Haut » sont ceux de l’accueil Astro', async ({ page }) => {
  await page.goto('/');
  const astro = await pageAstro(page);
  for (const bloc of ['header', 'footer', 'a.remonter']) {
    expect(await blocNormalise(page, bloc), bloc).toBe(await blocNormalise(astro, bloc));
  }
  // Le corps : mêmes sections, mêmes titres, dans le même ordre.
  const titres = (p: Page) => p.locator('main h1, main h2, main h3, main h4').allTextContents();
  expect(await titres(page)).toEqual(await titres(astro));
});

for (const largeur of [360, 1280]) {
  test(`à ${largeur} px, sans script : rien ne déborde, tout se lit au clavier`, async ({
    page,
    baseURL,
  }) => {
    await page.setViewportSize({ width: largeur, height: 900 });
    const externes: string[] = [];
    page.on('request', (r) => {
      if (new URL(r.url()).origin !== baseURL) externes.push(r.url());
    });
    const reponse = await page.goto('/');
    expect(reponse?.status()).toBe(200);
    expect(reponse?.headers()['set-cookie']).toBeUndefined();
    expect(await page.context().cookies()).toEqual([]);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
      largeur,
    );
    await expect(page.locator('script:not([type="application/ld+json"])')).toHaveCount(0);

    // Le premier arrêt du clavier est la marque, puis la navigation ; la recherche s'atteint sans souris.
    await page.keyboard.press('Tab');
    await expect(page.locator(':focus')).toHaveAttribute('href', '/');
    for (let i = 0; i < 12 && !(await page.locator('#accueil-q:focus').count()); i++) {
      await page.keyboard.press('Tab');
    }
    await expect(page.locator('#accueil-q')).toBeFocused();
    await page.keyboard.type('lycée');
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/ecoles\/\?q=lyc%C3%A9e&ou=$/);
    expect(externes).toEqual([]);
  });
}
