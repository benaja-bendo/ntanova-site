// Les gestes de l’accueil, en mouvement : dessins, menu, suggestions, idée et villes.
// Depuis la racine : node outils/espaces/verifier-accueil.mjs
// Autre cible : NTANOVA_ACCUEIL=https://… ; accès protégé : NTANOVA_HTTP=identifiant:mot-de-passe (jamais écrit).
import assert from 'node:assert/strict';
import { chromium } from '@playwright/test';

const adresse = process.env.NTANOVA_ACCUEIL || 'http://ntanova.localhost:2127/';
const [utilisateur, ...passe] = (process.env.NTANOVA_HTTP || '').split(':');
const acces = utilisateur
  ? { httpCredentials: { origin: new URL(adresse).origin, username: utilisateur, password: passe.join(':') } }
  : {};
const navigateur = await chromium.launch({ channel: 'chrome', ignoreDefaultArgs: ['--disable-back-forward-cache'] });
const incidents = [];

async function ouvrir(largeur, hauteur, options = {}) {
  const contexte = await navigateur.newContext({
    viewport: { width: largeur, height: hauteur },
    locale: 'fr-FR',
    ...acces,
    ...options,
  });
  contexte.setDefaultTimeout(7500);
  const page = await contexte.newPage();
  page.on('pageerror', (e) => incidents.push(e.message));
  page.on('console', (m) => m.type() === 'error' && incidents.push(m.text()));
  const reponse = await page.goto(adresse);
  assert.equal(reponse.status(), 200);
  await page.evaluate(() => document.fonts.ready);
  return page;
}

const enMouvement = (lien) =>
  lien.evaluate((a) => [...a.querySelectorAll('[data-geste]')].filter((g) => g.getAnimations().length).length);
const etat = (lien) =>
  lien.evaluate((a) => ({
    titre: getComputedStyle(a.querySelector('strong')).color,
    chevron: getComputedStyle(a.querySelector(':scope > svg:last-of-type')).transform,
    pieces: [...a.querySelectorAll('[data-geste]')].map((g) => getComputedStyle(g).transform),
  }));
const reussi = (etape) => console.log('✓ ' + etape);

try {
  const pieces = [2, 1, 2, 2];

  // Le dessin du livre se pose sur le papier : aucun bord peint, quel que soit le fichier choisi par le navigateur.
  for (const [largeur, densite, fichier] of [[320, 1, 480], [320, 3, 480], [390, 1, 480], [390, 3, 850], [1512, 1, 850], [1512, 2, 850]]) {
    const vue = await ouvrir(largeur, 844, { deviceScaleFactor: densite });
    const dessin = await vue.locator('.ouverture picture img').evaluate(async (img) => {
      await img.decode();
      const toile = Object.assign(document.createElement('canvas'), { width: img.naturalWidth, height: img.naturalHeight });
      const encre = toile.getContext('2d');
      const image = await createImageBitmap(await (await fetch(img.currentSrc)).blob());
      toile.width = image.width;
      toile.height = image.height;
      encre.drawImage(image, 0, 0);
      const { data } = encre.getImageData(0, 0, image.width, image.height);
      let bord = 0;
      for (let i = 0; i < data.length; i += 4) {
        const x = (i / 4) % image.width;
        const y = Math.floor(i / 4 / image.width);
        if (!x || !y || x === image.width - 1 || y === image.height - 1) bord = Math.max(bord, data[i + 3]);
      }
      const style = (e) => [getComputedStyle(e).mixBlendMode, getComputedStyle(e).filter];
      return { fichier: image.width, bord, fusion: [...style(img), ...style(img.parentElement)] };
    });
    assert.deepEqual(dessin, { fichier, bord: 0, fusion: ['normal', 'none', 'normal', 'none'] }, `dessin du livre à ${largeur} px, densité ${densite}`);
    await vue.context().close();
  }
  reussi('dessin du livre : bords transparents, sans fusion, aux deux tailles');

  // Souris puis clavier : chaque dessin bouge de l’intérieur, le titre se colore, le chevron avance, tout revient.
  let page = await ouvrir(1512, 797);
  let liens = page.locator('.pistes a');
  assert.equal(await liens.count(), 4);
  await liens.first().scrollIntoViewIfNeeded();
  await page.waitForTimeout(2200);
  for (let i = 0; i < 4; i++) {
    const lien = liens.nth(i);
    await page.mouse.move(1, 1);
    await page.waitForTimeout(250);
    const repos = await etat(lien);
    await lien.hover();
    await page.waitForTimeout(280);
    assert.equal(await enMouvement(lien), pieces[i], 'pièces en mouvement au survol, dessin ' + (i + 1));
    const milieu = await etat(lien);
    assert.notDeepEqual(milieu.pieces, repos.pieces, 'le dessin ne bouge pas');
    assert.notEqual(milieu.titre, repos.titre, 'le titre garde sa couleur');
    assert.notEqual(milieu.chevron, repos.chevron, 'le chevron reste en place');
    await page.waitForTimeout(850);
    assert.equal(await enMouvement(lien), 0, 'le geste ne s’arrête pas');
    assert.deepEqual((await etat(lien)).pieces, repos.pieces, 'le dessin ne revient pas au repos');
  }
  reussi('survol : sept pièces, titre, chevron, retour au repos');

  for (let n = 0; n < 12; n++) await liens.nth(n % 3).hover();
  for (let i = 0; i < 4; i++) assert.ok((await enMouvement(liens.nth(i))) <= pieces[i]);
  assert.ok(await page.evaluate(() => [...document.querySelectorAll('[data-geste]')].every((g) => g.getAnimations().length < 2)));
  reussi('passages rapides : jamais deux gestes empilés sur une pièce');

  await page.mouse.move(1, 1);
  await page.waitForTimeout(1200);
  await liens.first().focus();
  await page.keyboard.press('Tab');
  await page.keyboard.press('Shift+Tab');
  for (let i = 0; i < 4; i++) {
    if (i) await page.keyboard.press('Tab');
    await page.waitForTimeout(200);
    assert.ok(await liens.nth(i).evaluate((a) => a.matches(':focus-visible')));
    assert.equal(await enMouvement(liens.nth(i)), pieces[i], 'pièces en mouvement au clavier, dessin ' + (i + 1));
  }
  reussi('clavier : même geste au focus');

  const destinations = await liens.evaluateAll((as) => as.map((a) => a.href));
  for (const destination of destinations) {
    const statut = (await page.request.get(destination)).status();
    assert.equal(statut, 200, destination);
  }
  await liens.first().click();
  await page.waitForURL(destinations[0]);
  await page.goBack();
  liens = page.locator('.pistes a');
  await liens.nth(1).scrollIntoViewIfNeeded();
  await page.waitForTimeout(2000);
  await page.mouse.move(1, 1);
  await liens.nth(1).hover();
  await page.waitForTimeout(150);
  assert.equal(await enMouvement(liens.nth(1)), 1, 'plus de geste après le retour arrière');
  reussi('liens réels et retour arrière');

  // La vague d’entrée : rien tant que les dessins sont sous l’écran, puis l’un après l’autre.
  page = await ouvrir(1512, 420);
  assert.equal(await page.locator('.pistes [data-geste]').evaluateAll((g) => g.filter((x) => x.getAnimations().length).length), 0);
  await page.locator('.pistes').scrollIntoViewIfNeeded();
  await page.waitForFunction(() => document.querySelector('.pistes [data-geste]').getAnimations().length);
  const departs = await page.locator('.pistes a').evaluateAll((as) =>
    // La première pièce de chaque dessin ; la seconde suit 60 ms plus tard.
    as.map((a) => Math.min(...[...a.querySelectorAll('[data-geste]')].flatMap((g) => g.getAnimations().map((x) => x.effect.getTiming().delay)))),
  );
  assert.deepEqual(departs, [0, 285, 570, 855]);
  reussi('entrée au défilement : quatre départs décalés');

  // Mouvement réduit : la couleur répond, rien ne bouge.
  page = await ouvrir(1512, 797, { reducedMotion: 'reduce' });
  liens = page.locator('.pistes a');
  await liens.first().scrollIntoViewIfNeeded();
  const calme = await etat(liens.first());
  await liens.first().hover();
  await page.waitForTimeout(250);
  assert.equal(await enMouvement(liens.first()), 0);
  assert.deepEqual((await etat(liens.first())).pieces, calme.pieces);
  assert.notEqual((await etat(liens.first())).titre, calme.titre);
  await liens.first().focus();
  assert.equal(await enMouvement(liens.first()), 0);
  reussi('mouvement réduit : aucun geste, survol toujours lisible');

  // Au doigt : le premier appui suit le lien.
  for (const rang of [0, 3]) {
    page = await ouvrir(390, 844, { hasTouch: true, isMobile: true });
    const lien = page.locator('.pistes a').nth(rang);
    const destination = await lien.evaluate((a) => a.href);
    await lien.scrollIntoViewIfNeeded();
    await lien.tap();
    await page.waitForURL(destination);
  }
  reussi('tactile : un seul appui');

  // Menu replié : panneau sur toute la largeur, croix, fermeture au clavier.
  page = await ouvrir(390, 844, { hasTouch: true, isMobile: true });
  const menu = page.locator('.bandeau .menu');
  await menu.locator('summary').tap();
  assert.equal(Math.round((await menu.locator(':scope > div').boundingBox()).width), 390);
  assert.equal(await menu.locator('summary svg').filter({ visible: true }).count(), 1);
  await page.keyboard.press('Escape');
  await menu.locator(':scope > div').waitFor({ state: 'hidden' });
  reussi('menu replié');

  // Suggestions au clavier.
  page = await ouvrir(1512, 797);
  await page.locator('#q').fill('prim');
  const option = page.locator('[role=option]').first();
  await option.waitFor();
  assert.equal(await option.locator('svg').count(), 2, 'pictogramme et chevron');
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('Enter');
  assert.match(await page.locator('#q').inputValue(), /^Primaire$/i);
  reussi('suggestions');

  // Une liste ou un message ouvert ne fait pas rater l’appui qui le referme.
  for (const [largeur, tactile] of [[1512, false], [390, true]]) {
    page = await ouvrir(largeur, 844, tactile ? { hasTouch: true, isMobile: true } : {});
    for (const terme of ['pri', 'zzzzzz']) {
      await page.locator('#q').fill(terme);
      await page.locator(terme === 'pri' ? '[role=option]' : '.aucune-suggestion').first().waitFor();
      const autre = page.locator('#ou');
      if (tactile) await autre.tap();
      else await autre.click({ delay: 400 });
      assert.equal(await page.evaluate(() => document.activeElement.id), 'ou');
      await page.locator('#suggestions-q').waitFor({ state: 'hidden' });
    }
    await page.locator('#ou').fill('');
    await page.locator('#q').fill('zzzzzz');
    const effacer = page.getByRole('button', { name: 'Effacer le filtre' });
    await page.locator('.filtre-villes').waitFor();
    if (tactile) await effacer.tap();
    else await effacer.click({ delay: 400 });
    await page.locator('.filtre-villes').waitFor({ state: 'hidden' });
    assert.equal(await page.locator('#q').inputValue(), '');
  }
  reussi('fermeture des suggestions sans appui perdu');

  // Idée au hasard.
  await page.locator('.depart [aria-controls=idee]').click();
  const idee = page.locator('#idee');
  const premiere = await idee.locator('strong').innerText();
  await idee.locator('[data-idee=autre]').click();
  assert.notEqual(await idee.locator('strong').innerText(), premiere);
  assert.equal((await page.request.get(await idee.locator('a').evaluate((a) => a.href))).status(), 200);
  await idee.locator('[data-idee=fermer]').click();
  await idee.waitFor({ state: 'hidden' });
  reussi('idée au hasard');

  // Villes : la liste et le dessin se désignent, puis suivent les mots cherchés.
  page = await ouvrir(1512, 797);
  const ville = page.locator('.lieux a').first();
  const [titre, liste] = [await page.locator('#titre-villes').boundingBox(), await page.locator('.lieux').boundingBox()];
  assert.ok(liste.y - (titre.y + titre.height) >= 20, 'la liste des villes colle à son titre');
  const point = page.locator(`.point-ville[data-lieu="${await ville.getAttribute('data-lieu')}"]`);
  await ville.hover();
  assert.match(await point.getAttribute('class'), /est-lie/);
  await page.mouse.move(1, 1);
  assert.doesNotMatch(await point.getAttribute('class'), /est-lie/);
  const avant = await page.locator('.lieux').innerText();
  await page.locator('#q').fill('primaire');
  await page.locator('.filtre-villes').waitFor();
  assert.match(await page.locator('.filtre-villes').innerText(), /Résultats pour « primaire »/);
  assert.match(await page.locator('.lieux a:visible').first().innerText(), /résultats?/);
  await page.locator('#q').fill('zzzzzz');
  await page.getByText('Aucun résultat pour « zzzzzz »').waitFor();
  assert.ok(await page.locator('.lieux').isHidden());
  await page.getByRole('button', { name: 'Effacer le filtre' }).click();
  await page.locator('.filtre-villes').waitFor({ state: 'hidden' });
  assert.equal(await page.locator('.lieux').innerText(), avant);
  reussi('villes : survol lié, filtre et effacement');

  // La dernière ville de la liste, masquée au repos quand il y en a plus de huit : le filtre la montre, puis la reprend.
  page = await ouvrir(390, 844, { hasTouch: true, isMobile: true });
  const derniere = page.locator('.lieux a').last();
  const cle = await derniere.getAttribute('data-cle');
  const masquee = await derniere.isHidden();
  const repos = await page.locator('.lieux').innerText();
  let repondre = (route) => route.fulfill({ json: { villes: { [cle]: 1 } } });
  await page.route('**/villes.json?*', (route) => repondre(route));
  await page.locator('#q').fill('mots');
  await page.locator('.filtre-villes').waitFor();
  assert.equal(await page.locator('.lieux a:visible').count(), 1);
  assert.ok(await derniere.isVisible(), 'la ville trouvée reste invisible');
  assert.match(await derniere.innerText(), new RegExp((await derniere.getAttribute('data-ville')) + '\\s+1 résultat'));
  assert.equal(new URL(await derniere.evaluate((a) => a.href)).searchParams.get('q'), 'mots');

  const effacerAuClavier = page.getByRole('button', { name: 'Effacer le filtre' });
  await effacerAuClavier.focus();
  await page.keyboard.press('Enter');
  await page.locator('.filtre-villes').waitFor({ state: 'hidden' });
  assert.equal(await derniere.isHidden(), masquee);
  assert.equal(await page.locator('.lieux').innerText(), repos);
  assert.equal(await page.evaluate(() => document.activeElement.id), 'titre-villes');

  // Une réponse en retard ne remplace pas celle des derniers mots.
  repondre = async (route) => {
    const ancienne = new URL(route.request().url()).searchParams.get('q') === 'ancien';
    if (ancienne) await new Promise((fin) => setTimeout(fin, 900));
    await route.fulfill({ json: { villes: { [cle]: ancienne ? 9 : 2 } } }).catch(() => {});
  };
  await page.locator('#q').fill('ancien');
  await page.waitForTimeout(450);
  await page.locator('#q').fill('recent');
  await page.waitForTimeout(1200);
  assert.match(await derniere.innerText(), /2 résultats/);

  repondre = (route) => route.abort();
  const erreurs = incidents.length;
  await page.locator('#q').fill('sans reseau');
  await page.locator('.filtre-villes').waitFor({ state: 'hidden' });
  assert.equal(await page.locator('.lieux').innerText(), repos, 'sans réseau, la liste du repos revient');
  incidents.splice(erreurs); // la panne provoquée se lit dans la console

  repondre = (route) => route.fulfill({ json: { villes: { [cle]: 1 } } });
  await page.locator('#q').fill('mots');
  await page.locator('.filtre-villes').waitFor();
  const cible = await derniere.evaluate((a) => a.href);
  await derniere.focus();
  await page.keyboard.press('Enter');
  await page.waitForURL(cible);
  reussi('ville au-delà de la liste : trouvée, effacée, réponse tardive, panne et clavier');

  for (const [largeur, hauteur] of [[320, 690], [390, 844], [768, 844], [1512, 797]]) {
    page = await ouvrir(largeur, hauteur, largeur < 800 ? { hasTouch: true, isMobile: true } : {});
    const contenu = await page.evaluate(() => document.documentElement.scrollWidth);
    assert.ok(contenu <= largeur, `débordement à ${largeur} px : ${contenu}`);
  }
  reussi('320, 390, 768 et 1 512 px sans débordement');

  assert.deepEqual(incidents, []);
  reussi('aucune erreur de page');
} finally {
  await navigateur.close();
}
