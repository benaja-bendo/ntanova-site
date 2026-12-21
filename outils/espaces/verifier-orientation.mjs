import assert from 'node:assert/strict';
import { dansChrome, site, tel, bureau, largeur } from './chrome.mjs';
import { setTimeout as pause } from 'node:timers/promises';

await dansChrome(async (profil) => {
  for (const taille of [tel, bureau]) {
    const contexte = await profil(taille);
    const page = await contexte.newPage();
    await page.goto(site + '/orienter/');
    const demandes = [];
    page.on('request', (req) => {
      if (['fetch', 'xhr', 'document'].includes(req.resourceType())) demandes.push(req.url());
    });
    for (const choix of ['non', 'oui']) {
      const bouton = page.locator('[data-choix="' + choix + '"]');
      await bouton.focus();
      for (let i = 0; i < 6; i++) {
        // L’interface ignore les doubles appuis pendant 350 ms.
        await pause(370);
        await page.keyboard.press('Enter');
        assert.ok(await page.locator('[data-quiz] h3:focus').count());
        if (i < 5) await page.keyboard.press('Tab');
        if (i < 5 && choix === 'non') {
          await page.keyboard.press('Tab');
          await page.keyboard.press('Tab');
        }
      }
      assert.ok(await page.locator('[data-resultats]').isVisible());
      assert.equal(await page.locator('[data-aucune]').isVisible(), choix === 'non');
      await largeur(page);
      if (choix === 'non') await page.locator('[data-recommencer]').click();
    }
    assert.deepEqual(demandes, []);
    const lien = page.locator('[data-piste] a:visible').first();
    await lien.press('Enter');
    await page.waitForURL(/\/ecoles\//);
    assert.equal(await page.locator('h1').count(), 1);
    await largeur(page);
    console.log(taille.width, 'px, sortie vers', page.url());
    await contexte.close();
  }
});
