// La fiche d’une école dans un vrai navigateur, sur une base fictive : retour, galerie, offre, partage, sans JavaScript.
// NTANOVA_FICHE=<origine> (défaut : http://ntanova.localhost:2127), NTANOVA_HTTP=<nom:secret> pour un site protégé.
// NTANOVA_GALERIE, NTANOVA_GRANDE : numéros d’une école avec photos et d’une école de plus de huit formations.
// NTANOVA_COMPTE=<adresse:secret> et NTANOVA_CHOIX=« 910008/?formation=anglais&groupe=soir … » : un compte fictif et des fiches
// qui reçoivent des questions, sur une base jetable seulement. Rien n’est envoyé.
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
    // Rien ne s’affiche avant la feuille de style : on mesure à partir de là.
    await page.waitForFunction(() => getComputedStyle(document.querySelector('.fiche-fil')).display === 'flex');
    await page.evaluate(() => document.fonts.ready);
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

const galerie = process.env.NTANOVA_GALERIE;
const grande = process.env.NTANOVA_GRANDE;
const SANS_GALERIE = 'aucune fiche avec plusieurs photos indiquée';
const SANS_GRANDE = 'aucune fiche de plus de huit formations indiquée';

for (const appareil of appareils) {
  epreuve(appareil.nom + ' : la galerie s’ouvre, avance, se ferme et rend sa place', async () => {
    if (!galerie) return SANS_GALERIE;
    const page = await ouvrir(null, appareil);
    const grands = [];
    page.on('request', (r) => /\/grand\.webp|\/grand(\?|$)/.test(r.url()) && grands.push(r.url()));
    await page.goto(site + '/ecoles/' + galerie + '/', { waitUntil: 'networkidle' });
    assert.deepEqual(grands, [], 'Aucun grand format avant l’ouverture');
    const photos = page.locator('.photo-couverture [data-photo], .galerie [data-photo]');
    const total = await photos.count();
    const visionneuse = page.locator('.visionneuse');
    const rang = visionneuse.locator('[data-rang]');
    await appuyer(photos.nth(1));
    await visionneuse.waitFor();
    assert.equal(await rang.innerText(), '2 / ' + total);
    assert.equal(await visionneuse.locator('[data-vignettes] button').count(), total);
    await page.keyboard.press('ArrowRight');
    assert.equal(await rang.innerText(), (total > 2 ? 3 : 1) + ' / ' + total);
    await appuyer(visionneuse.locator('[data-pas="-1"]'));
    assert.equal(await rang.innerText(), '2 / ' + total);
    await appuyer(visionneuse.locator('[data-vignettes] button').first());
    assert.equal(await rang.innerText(), '1 / ' + total);
    await page.keyboard.press('ArrowLeft');
    assert.equal(await rang.innerText(), total + ' / ' + total, 'La première mène à la dernière');
    if (appareil.hasTouch) {
      await visionneuse.locator('.scene').evaluate((scene) => {
        const doigt = (x) => new Touch({ identifier: 1, target: scene, clientX: x, clientY: 200 });
        scene.dispatchEvent(new TouchEvent('touchstart', { bubbles: true, touches: [doigt(300)], changedTouches: [doigt(300)] }));
        scene.dispatchEvent(new TouchEvent('touchend', { bubbles: true, touches: [], changedTouches: [doigt(120)] }));
      });
      assert.equal(await rang.innerText(), '1 / ' + total, 'Glisser vers la gauche avance');
    }
    await page.keyboard.press('Escape');
    await visionneuse.waitFor({ state: 'hidden' });
    assert.ok(await photos.nth(1).evaluate((e) => e === document.activeElement), 'Le focus revient à la photo ouverte');
    // Le bouton retour ferme la photo sans quitter la fiche.
    await appuyer(photos.first());
    await visionneuse.waitFor();
    await page.goBack();
    await visionneuse.waitFor({ state: 'hidden' });
    assert.match(page.url(), new RegExp(galerie + '/$'));
    // Retirée entre-temps : une phrase, pas une image cassée.
    await page.route(/\/grand/, (r) => r.abort());
    await appuyer(photos.last());
    await visionneuse.getByText('Cette photo n’est plus disponible.').waitFor();
    assert.ok(await visionneuse.locator('.scene img').isHidden());
    await fermer(page);
  });

  epreuve(appareil.nom + ' : chercher et filtrer les formations, puis retrouver la liste', async () => {
    if (!grande) return SANS_GRANDE;
    const page = await ouvrir('/ecoles/' + grande + '/', appareil);
    const lignes = page.locator('[data-formation]:visible');
    const total = await page.locator('[data-formation]').count();
    assert.equal(await lignes.count(), 6);
    const demandes = [];
    // Les photos différées qui approchent de l’écran ne disent rien de la recherche.
    page.on('request', (r) => r.resourceType() !== 'image' && demandes.push(r.url()));
    const diplome = page.locator('.filtre-diplomes button').nth(1);
    await appuyer(diplome);
    const attendu = Number(await diplome.locator('span').innerText());
    assert.equal(await lignes.count(), attendu);
    assert.match(await page.locator('.filtre-bilan').innerText(), new RegExp('^' + attendu + ' formation'));
    await page.locator('#dans-les-cours').fill('zzzz');
    assert.equal(await lignes.count(), 0);
    assert.match(await page.locator('.filtre-bilan').innerText(), /Aucune formation trouvée/);
    await page.locator('#dans-les-cours').fill('');
    await appuyer(page.locator('.filtre-diplomes button').first());
    assert.equal(await lignes.count(), 6, 'La liste reprend sa longueur');
    await appuyer(page.locator('.formations-suite summary'));
    assert.equal(await lignes.count(), total);
    assert.deepEqual([demandes, new URL(page.url()).search], [[], ''], 'Rien ne part, rien dans l’adresse');
    await fermer(page);
  });

  epreuve(appareil.nom + ' : chaque section existe, se voit sous la barre et s’annonce', async () => {
    const page = await ouvrir('/ecoles/' + (grande ?? galerie ?? (await premiere())) + '/', appareil);
    const liens = page.locator('.sections a');
    for (let i = 0; i < (await liens.count()); i++) {
      await liens.nth(i).focus();
      await page.keyboard.press('Enter');
      const cible = page.locator(await liens.nth(i).getAttribute('href'));
      await page.locator('.sections a[aria-current=location][href="' + (await liens.nth(i).getAttribute('href')) + '"]').waitFor({ timeout: 2000 });
      const [haut, bas] = await cible.evaluate((e) => [e.getBoundingClientRect().top, document.querySelector('.sections').getBoundingClientRect().bottom]);
      assert.ok(haut >= bas - 1, 'La barre ne cache pas ' + (await cible.getAttribute('id')) + ' : ' + haut + ' < ' + bas);
      assert.ok(haut < page.viewportSize().height, 'La section est à l’écran');
    }
    await fermer(page);
  });
}

const premiere = async () => {
  const page = await ouvrir('/ecoles/');
  const lien = await page.locator('[data-liste] h3 a').first().getAttribute('href');
  await page.context().close();
  return new URL(lien, site).pathname.match(/(\d{6})\/$/)[1];
};
const partager = (mode) => (contexte) => contexte.addInitScript((mode) => {
  window.partages = [];
  const natif = mode.startsWith('natif');
  Object.defineProperty(navigator, 'share', { configurable: true, value: !natif ? undefined : async (envoi) => {
    window.partages.push(envoi);
    await new Promise((suite) => setTimeout(suite, 150));
    if (mode === 'natif-annule') throw new DOMException('', 'AbortError');
    if (mode === 'natif-refuse') throw new DOMException('', 'NotAllowedError');
  } });
  Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: async (texte) => {
    if (mode === 'refuse') throw new DOMException('', 'NotAllowedError');
    window.copie = texte;
  } } });
}, mode);

for (const [mode, attendu] of [['natif', ''], ['natif-annule', ''], ['natif-refuse', 'Lien copié.'], ['copie', 'Lien copié.'], ['refuse', 'Copiez le lien sélectionné.']]) {
  epreuve('Partager, ' + mode + ' : un seul appel, le lien public, le bon message', async () => {
    const numero = grande ?? galerie ?? (await premiere());
    const page = await ouvrir('/ecoles/' + numero + '/', { ...appareils[0], avant: partager(mode) });
    const mesures = [];
    page.on('request', (r) => r.url().endsWith('/mesure') && mesures.push(r.postData()));
    const bouton = page.locator('.partage summary');
    const titre = await place(page.locator('.sections'));
    await bouton.evaluate((e) => { e.click(); e.click(); });
    await page.waitForTimeout(350);
    const lien = await page.locator('#lien-partage').inputValue();
    assert.match(lien, new RegExp('/ecoles/' + numero + '/$'));
    const partages = await page.evaluate(() => window.partages);
    assert.equal(partages.length, mode.startsWith('natif') ? 1 : 0);
    if (partages[0]) assert.equal(partages[0].url, lien);
    assert.equal(await page.locator('.partage [role=status]').textContent(), attendu);
    assert.equal(await page.locator('.partage').evaluate((e) => e.open), attendu !== '');
    assert.equal(mesures.length, mode === 'natif-annule' || mode === 'refuse' ? 0 : 1, 'Seul un vrai partage se compte');
    if (mode === 'refuse') assert.equal(await page.evaluate(() => getSelection().toString() || document.activeElement.value), lien);
    assert.deepEqual(await place(page.locator('.sections')), titre, 'Le panneau ne pousse rien');
    if (attendu) {
      await page.keyboard.press('Escape');
      assert.ok(!(await page.locator('.partage').evaluate((e) => e.open)));
    }
    await fermer(page);
  });
}

const [courriel, ...motDePasse] = (process.env.NTANOVA_COMPTE ?? '').split(':');
const choix = (process.env.NTANOVA_CHOIX ?? '').split(/\s+/).filter(Boolean);
for (const appareil of [appareils[0], { ...appareils[1], nom: 'sans JavaScript', javaScriptEnabled: false }]) {
  epreuve(appareil.nom + ' : le choix tient de la fiche à la question, puis au retour et à la question rouverte', async () => {
    if (!courriel || !choix.length) return 'ni compte fictif ni fiche indiqués';
    const page = await ouvrir(null, appareil);
    page.setDefaultTimeout(10000);
    const poser = page.locator('.actions a[href*="/poser-une-question"]');
    const lu = async () => {
      await page.locator('[data-fiche]').waitFor();
      return (await page.locator('.choix-recu').allInnerTexts()).join().replace(/\s+/g, ' ');
    };
    const contexte = async () => {
      await page.locator('#question').waitFor();
      return page.locator('p.contexte').allInnerTexts();
    };
    for (const chemin of choix) {
      await page.goto(site + '/ecoles/' + chemin);
      const attendu = await lu();
      assert.equal(attendu !== '', chemin.includes('?'));
      await appuyer(poser);
      await page.locator('#password, #question').first().waitFor();
      if (await page.locator('#password').count()) {
        await page.locator('#email').fill(courriel);
        await page.locator('#password').fill(motDePasse.join(':'));
        await appuyer(page.locator('main form button[type=submit]').first());
      }
      const premier = await contexte();
      assert.equal(premier.length, chemin.includes('?') ? 2 : 1);
      await appuyer(page.getByRole('link', { name: 'Revenir à la page de l’établissement' }));
      assert.equal(await lu(), attendu, 'La fiche garde le choix à l’arrivée : ' + chemin);
      const codes = (adresse) => [...new URL(adresse).searchParams].sort().join('&');
      assert.equal(codes(page.url()), codes(site + '/' + chemin), 'Les codes publics du choix, rien d’autre');
      await appuyer(poser);
      assert.deepEqual(await contexte(), premier, 'La question rouverte garde le choix : ' + chemin);
    }
    await fermer(page);
  });
}

epreuve('Sans JavaScript : la fiche se lit, le lien se copie, chaque photo s’ouvre', async () => {
  const page = await ouvrir('/ecoles/' + (grande ?? galerie ?? (await premiere())) + '/', { ...appareils[0], javaScriptEnabled: false });
  assert.ok(await page.locator('[data-retour]').isHidden());
  assert.equal(await page.locator('.filtre-cours:visible, .filtre-diplomes:visible, [data-copier]:visible').count(), 0, 'Aucun bouton qui ne ferait rien');
  await page.locator('.partage summary').tap();
  assert.match(await page.locator('#lien-partage').inputValue(), /\/ecoles\/\d{6}\/$/);
  assert.ok(await page.locator('#lien-partage').isVisible());
  if (galerie) {
    await page.goto(site + '/ecoles/' + galerie + '/');
    const reponse = await page.request.get(await page.locator('[data-photo]').first().evaluate((a) => a.href));
    assert.match(reponse.headers()['content-type'], /^image\//);
  }
  await fermer(page);
});

epreuve('Mouvement réduit : aucun déplacement sur la fiche', async () => {
  const page = await ouvrir('/ecoles/' + (grande ?? galerie ?? (await premiere())) + '/', { ...appareils[1], reducedMotion: 'reduce' });
  const durees = await page.evaluate(() => [...document.querySelectorAll('.fiche *')].filter((e) => {
    const s = getComputedStyle(e);
    return s.animationName !== 'none' || (s.transitionProperty.includes('transform') && parseFloat(s.transitionDuration) > 0.01);
  }).length);
  assert.equal(durees, 0);
  await fermer(page);
});

epreuve('Zoom à 200 % et 320 px : rien ne dépasse, tout s’atteint au doigt', async () => {
  const numero = grande ?? galerie ?? (await premiere());
  for (const viewport of [{ width: 320, height: 640 }, { width: 756, height: 398 }]) {
    const page = await ouvrir('/ecoles/' + numero + '/', { viewport });
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'Déborde à ' + viewport.width);
    const petits = await page.evaluate(() => [...document.querySelectorAll('.fiche :is(a,button,summary)')].filter((e) => {
      const r = e.getBoundingClientRect();
      return r.width && r.height < 43.5 && !e.matches('h3 a, .fiche p:not(.preuves) a, .niveau-lien');
    }).map((e) => e.textContent.trim().slice(0, 40) + ' ' + Math.round(e.getBoundingClientRect().height)));
    assert.deepEqual(petits, []);
    await fermer(page);
  }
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
