import { readFile } from 'node:fs/promises';
import { expect, test, type Page } from '@playwright/test';

// Lot 05 de la migration Laravel (18/12/2026) : les pages de texte portées, face à leur construction fictive d'Astro.
// Le HTML de l'en-tête, du contenu, du pied et de « Haut » est le même, et la page tient à 360 et 1280 px, sans script.

const PAGES = ['/mentions-legales/'];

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

for (const chemin of PAGES) {
  test(`${chemin} · le même HTML que la page Astro`, async ({ page }) => {
    await page.goto(chemin);
    const astro = await page.context().newPage();
    await astro.setContent(await readFile(`dist${chemin}index.html`, 'utf8'));
    for (const bloc of ['header', 'main', 'footer', 'a.remonter']) {
      expect(await blocNormalise(page, bloc), bloc).toBe(await blocNormalise(astro, bloc));
    }
    expect(await page.title()).toBe(await astro.title());
  });

  for (const largeur of [360, 1280]) {
    test(`${chemin} · à ${largeur} px, sans script ni cookie, lisible au clavier`, async ({
      page,
      baseURL,
    }) => {
      await page.setViewportSize({ width: largeur, height: 900 });
      const externes: string[] = [];
      page.on('request', (r) => {
        if (new URL(r.url()).origin !== baseURL) externes.push(r.url());
      });
      const reponse = await page.goto(chemin);
      expect(reponse?.status()).toBe(200);
      expect(reponse?.headers()['set-cookie']).toBeUndefined();
      expect(await page.context().cookies()).toEqual([]);
      await expect(page.locator('script')).toHaveCount(0);
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
        largeur,
      );

      // Chaque lien du contenu s'atteint au clavier et montre où il est.
      const liens = await page.locator('main a').count();
      let atteints = 0;
      for (let i = 0; i < 40 && atteints < liens; i++) {
        await page.keyboard.press('Tab');
        const focus = page.locator('main a:focus');
        if (await focus.count()) {
          atteints++;
          expect(await focus.evaluate((el) => getComputedStyle(el).outlineStyle)).not.toBe('none');
        }
      }
      expect(atteints).toBe(liens);
      expect(externes).toEqual([]);
    });
  }
}
