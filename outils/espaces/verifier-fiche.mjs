// La fiche d’une école dans un vrai navigateur, sur une base fictive : retour, galerie, offre, partage, sans JavaScript.
// NTANOVA_FICHE=<origine> (défaut : http://ntanova.localhost:2127), NTANOVA_HTTP=<nom:secret> pour un site protégé.
// NTANOVA_GALERIE, NTANOVA_GRANDE : numéros d’une école avec photos et d’une école de plus de huit formations.
import assert from 'node:assert/strict';
import { chromium } from '@playwright/test';

const site = (process.env.NTANOVA_FICHE ?? 'http://ntanova.localhost:2127').replace(/\/$/, '');
const [nom, ...secret] = (process.env.NTANOVA_HTTP ?? '').split(':');
const seulement = process.argv[2];
const navigateur = await chromium.launch({ channel: 'chrome' });
const epreuves = [];
const epreuve = (titre, essai) => epreuves.push([titre, essai]);
const appareils = [
  { nom: 'téléphone', viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true },
  { nom: 'ordinateur', viewport: { width: 1512, height: 797 } },
];
const erreurs = new Map();
const ouvrir = async (chemin, { nom: _, avant, ...options } = appareils[1]) => {
  const contexte = await navigateur.newContext({ locale: 'fr-FR', ...options, ...(nom ? { httpCredentials: { username: nom, password: secret.join(':') } } : {}) });
  await avant?.(contexte);
  const page = await contexte.newPage();
  erreurs.set(page, []);
  page.on('pageerror', (e) => erreurs.get(page).push(e.message));
  if (chemin) await page.goto(site + chemin);
  return page;
};
const fermer = async (page) => {
  assert.deepEqual(erreurs.get(page), [], 'Aucune erreur dans la page');
  await page.context().close();
};
const appuyer = (lieu) => (lieu.page().viewportSize().width < 700 ? lieu.tap() : lieu.click());
const place = (lieu) => lieu.evaluate((e) => { const { x, y } = e.getBoundingClientRect(); return [Math.round(x), Math.round(y)]; });

for (const appareil of appareils) {
  epreuve(appareil.nom + ' : réseau lent, le fil ne change pas et le retour paraît sans rien pousser', async () => {
    const page = await ouvrir('/ecoles/?type=privee&tri=nom', appareil);
    const retenir = (motif) => page.route(motif, async (route) => {
      await new Promise((suite) => setTimeout(suite, 1500));
      await route.continue().catch(() => {});
    });
    // Le partage et les photos tardent sans fin : le retour n’en dépend pas.
    await page.route(/\/fiche-[\w-]+\.js|\/partage-[\w-]+\.js/, () => {});
    await retenir(/\/retour-fiche-[\w-]+\.js/);
    await Promise.all([page.waitForURL((u) => u.pathname !== '/ecoles/', { waitUntil: 'commit' }), appuyer(page.locator('[data-liste] h3 a').first())]);
    const fil = page.locator('.chemin a').first();
    const titre = page.locator('h1');
    await titre.waitFor();
    const avant = [await fil.innerText(), await fil.getAttribute('href'), await place(fil), await place(titre)];
    assert.equal(avant[0], 'Écoles');
    const retour = page.locator('[data-retour]');
    assert.ok(await retour.isHidden(), 'Aucun retour avant que son origine soit sûre');
    await retour.waitFor();
    assert.deepEqual([await fil.innerText(), await fil.getAttribute('href'), await place(fil), await place(titre)], avant);
    assert.equal((await retour.innerText()).replace(/\s+/g, ' '), 'Retour aux résultats');
    await Promise.all([page.waitForURL((u) => u.searchParams.get('type') === 'privee' && u.searchParams.get('tri') === 'nom', { waitUntil: 'commit' }), appuyer(retour)]);
    await fermer(page);
  });
}

epreuve('Accès direct : aucun retour inventé, et rien de la recherche dans le lien partagé', async () => {
  const page = await ouvrir('/ecoles/?type=privee');
  const lien = await page.locator('[data-liste] h3 a').first().getAttribute('href');
  const direct = await ouvrir(new URL(lien, site).pathname);
  await direct.waitForLoadState('networkidle');
  assert.ok(await direct.locator('[data-retour]').isHidden());
  await fermer(direct);
  await page.locator('[data-liste] h3 a').first().click();
  await page.locator('[data-retour]').waitFor();
  assert.match(await page.locator('#lien-partage').inputValue(), /\/ecoles\/\d{6}\/$/);
  await fermer(page);
});

let echecs = 0;
for (const [titre, essai] of epreuves) {
  if (seulement && !titre.includes(seulement)) continue;
  try {
    const sauf = await essai();
    console.log((sauf ? '○ ' : '✓ ') + titre + (sauf ? ' : non éprouvé ici, ' + sauf : ''));
  } catch (erreur) {
    echecs++;
    console.log('✗ ' + titre + '\n  ' + erreur.message.split('\n').slice(0, 12).join('\n  '));
  }
}
await navigateur.close();
console.log(echecs ? echecs + ' en échec' : 'Tout passe.');
process.exitCode = echecs ? 1 : 0;
