// « S’orienter » en vrai : choix direct, six questions, retour, ancres, sans script, clavier et doigt.
// Depuis la racine : node outils/espaces/verifier-orientation.mjs
// Autre cible : NTANOVA_ORIENTATION=https://… ; accès protégé : NTANOVA_HTTP=identifiant:mot-de-passe (jamais écrit).
import assert from 'node:assert/strict';
import { chromium } from '@playwright/test';

const depart = new URL('/orienter/', process.env.NTANOVA_ORIENTATION || 'http://ntanova.localhost:2127/').href;
const [utilisateur, ...passe] = (process.env.NTANOVA_HTTP || '').split(':');
const acces = utilisateur
  ? { httpCredentials: { origin: new URL(depart).origin, username: utilisateur, password: passe.join(':') } }
  : {};
const navigateur = await chromium.launch({ channel: 'chrome', ignoreDefaultArgs: ['--disable-back-forward-cache'] });
const incidents = [];
const reussi = (etape) => console.log('✓ ' + etape);
// L’interface ignore les doubles appuis pendant 350 ms.
const ENTRE_DEUX = 380;

async function ouvrir(largeur, hauteur, options = {}, adresse = depart) {
  const contexte = await navigateur.newContext({ viewport: { width: largeur, height: hauteur }, locale: 'fr-FR', ...acces, ...options });
  contexte.setDefaultTimeout(7500);
  const page = await contexte.newPage();
  page.on('pageerror', (e) => incidents.push(e.message));
  page.on('console', (m) => m.type() === 'error' && incidents.push(m.text()));
  assert.equal((await page.goto(adresse)).status(), 200);
  return page;
}

async function repondre(page, reponses) {
  for (const choix of reponses) {
    await page.locator('[data-choix="' + choix + '"]').click();
    await page.waitForTimeout(ENTRE_DEUX);
  }
}

const question = (page) => page.locator('[data-question]:visible h3').innerText();
// Sans la marque de retour que le script ajoute au lien suivi.
const pistes = (page) => page.locator('[data-piste] li:visible a').evaluateAll((liens) => liens.map((a) => a.href.split('#')[0]));

try {
  // Au clavier seul : ouvrir le questionnaire, répondre six fois, le focus suit la question.
  let page = await ouvrir(1280, 856);
  await page.getByRole('button', { name: 'Répondre à six questions' }).focus();
  await page.keyboard.press('Enter');
  for (let i = 0; i < 6; i++) {
    assert.ok(await page.locator('[data-quiz] h3:focus').count(), 'le focus ne suit pas la question ' + (i + 1));
    await page.waitForTimeout(ENTRE_DEUX);
    await page.keyboard.press('Tab');
    await page.keyboard.press('Enter');
  }
  assert.ok(await page.locator('[data-resultats] > h3:focus').count());
  assert.equal((await pistes(page)).length, 10);
  await page.getByRole('button', { name: 'Revenir au choix direct' }).click();
  assert.ok(await page.locator('[data-direct]').isVisible());
  assert.ok(await page.getByRole('button', { name: 'Répondre à six questions' }).evaluate((b) => b === document.activeElement));
  reussi('clavier : six réponses, dix pistes, retour au choix direct');

  page = await ouvrir(390, 844);
  const demandes = [];
  page.on('request', (requete) => {
    if (['fetch', 'xhr', 'document', 'ping'].includes(requete.resourceType())) demandes.push(requete.url());
  });
  await page.getByRole('button', { name: 'Répondre à six questions' }).click();
  assert.ok(await page.locator('[data-direct]').isHidden());
  for (const reponse of ['non', 'peut']) {
    await repondre(page, Array(6).fill(reponse));
    assert.ok(await page.locator('[data-aucune]').isVisible(), 'aucune activité retenue avec « ' + reponse + ' »');
    await page.getByRole('button', { name: 'Recommencer' }).click();
  }
  reussi('six « non » et six « je ne sais pas » : aucune piste, et une sortie');

  const premiere = await question(page);
  await page.locator('[data-choix="oui"]').dblclick();
  assert.notEqual(await question(page), premiere);
  assert.equal(await page.locator('[data-question]:visible .note').innerText(), 'Activité 2 sur 6');
  reussi('double appui : une seule réponse');

  await page.waitForTimeout(ENTRE_DEUX);
  await page.getByRole('button', { name: 'Revenir à l’activité précédente' }).click();
  assert.equal(await question(page), premiere);
  await repondre(page, ['oui', 'non', 'oui', 'peut', 'non', 'non']);
  const retenues = await pistes(page);
  assert.equal(retenues.length, 4, 'deux activités à deux pistes les gardent toutes les deux');
  assert.deepEqual(demandes, []);
  assert.equal(new URL(page.url()).search, '');
  assert.deepEqual(await page.evaluate(() => [localStorage.length, sessionStorage.length, document.cookie]), [0, 0, '']);
  reussi('réponse changée, quatre pistes ; ni requête, ni adresse, ni stockage');

  // Vers un domaine puis retour : la page revient telle quelle quand le navigateur l’a gardée. Un retour
  // servi par ce cache n’émet pas « load » : on attend l’adresse, pas le chargement.
  await page.evaluate(() => (window.gardee = true));
  const piste = page.locator('[data-piste] li:visible a').nth(1);
  await piste.focus();
  const hauteur = await page.evaluate(() => scrollY);
  await page.keyboard.press('Enter');
  await page.waitForURL(/\/orienter\/domaines\/[a-z-]+\/#depuis-mes-activites$/);
  await page.getByRole('link', { name: 'Revenir à mes activités' }).click();
  await page.waitForURL((url) => url.pathname === '/orienter/', { waitUntil: 'commit' });
  await page.waitForTimeout(800);
  if (await page.evaluate(() => window.gardee === true)) {
    assert.deepEqual(await pistes(page), retenues);
    assert.ok(Math.abs((await page.evaluate(() => scrollY)) - hauteur) < 4, 'la position est perdue');
    assert.equal(await page.evaluate(() => document.activeElement.href.split('#')[0]), retenues[1]);
    reussi('« Revenir à mes activités » : réponses, position et focus retrouvés');
    await page.goForward({ waitUntil: 'commit' });
    await page.waitForTimeout(800);
    await page.goBack({ waitUntil: 'commit' });
    await page.waitForTimeout(800);
    assert.deepEqual(await pistes(page), retenues);
    reussi('précédent et suivant : les pistes restent');
  } else {
    console.log('– ce navigateur n’a pas gardé la page : les réponses sont effacées au retour, comme au rechargement');
  }

  await page.reload();
  assert.ok(await page.locator('[data-quiz]').isHidden());
  assert.ok(await page.locator('[data-direct]').isVisible());
  reussi('rechargement : les réponses sont effacées');

  // Choix direct, au doigt : toute la carte d’une activité à une piste suit le lien au premier appui.
  page = await ouvrir(390, 844, { hasTouch: true, isMobile: true });
  const carte = page.locator('.or-carte-unique').first();
  const destination = await carte.locator('a').evaluate((a) => a.href);
  await carte.scrollIntoViewIfNeeded();
  const dessin = await carte.locator('img').boundingBox();
  await page.touchscreen.tap(dessin.x + dessin.width / 2, dessin.y + dessin.height / 2);
  await page.waitForURL(destination + '#depuis-mes-activites');
  reussi('au doigt : un appui sur la carte ouvre le domaine');
  page = await ouvrir(1512, 900);
  const survolee = page.locator('.or-carte-unique').first();
  await survolee.scrollIntoViewIfNeeded();
  const coin = await survolee.boundingBox();
  await page.mouse.click(coin.x + coin.width - 12, coin.y + coin.height - 8, { delay: 250 });
  await page.waitForURL(destination + '#depuis-mes-activites');
  reussi('à la souris : un appui long dans un coin de la carte l’ouvre aussi');

  // Ouvert seul, sans historique : le retour aux activités est un lien ordinaire.
  page = await ouvrir(390, 844, {}, destination);
  await page.getByRole('link', { name: 'Revenir à mes activités' }).click();
  await page.waitForURL(new URL('/orienter/#o-activites', depart).href);
  reussi('nouvel onglet : le lien ramène aux activités');

  // Domaine publié, liste filtrée, retour, fiche, retour.
  page = await ouvrir(1512, 900, {}, new URL('/orienter/domaines/', depart).href);
  const publie = page.locator('.or-familles .or-ligne').first();
  if (await publie.count()) {
    await publie.click();
    await page.waitForURL(/\/orienter\/domaines\/[a-z-]+\/$/);
    const domaine = page.url();
    const tous = page.getByRole('link', { name: /^Tous les lieux/ });
    const annonce = Number((await tous.innerText()).match(/(\d+)\s+sites?/)[1]);
    await tous.click();
    await page.waitForURL(/\/ecoles\/\?domaine=/);
    const liste = page.url();
    assert.match(await page.locator('body').innerText(), new RegExp('\\b' + annonce + ' résultats?\\b'));
    const adresseFiche = await page.locator('main a').evaluateAll((liens) =>
      liens.map((l) => l.getAttribute('href')).find((href) => /\/ecoles\/[^?]+-\d+\/$/.test(href || '')));
    if (adresseFiche) {
      await page.locator('main a[href="' + adresseFiche + '"]').first().click();
      await page.waitForURL(/\/ecoles\/.+-\d+\//);
      await page.goBack();
      await page.waitForURL(liste);
    }
    await page.goBack();
    await page.waitForURL(domaine);
    reussi('domaine, liste au nombre annoncé, fiche, puis deux retours');
  } else {
    console.log('– aucun domaine publié sur cette cible');
  }

  // Ancres : chargement direct et clic ouvrent ce qui est replié.
  for (const ancre of ['o-situation', 'o-activites', 'o-domaines', 'o-faq', 'o-parcours', 'sources-parcours']) {
    page = await ouvrir(390, 844, {}, depart + '#' + ancre);
    await page.waitForTimeout(500);
    const cible = page.locator('#' + ancre);
    assert.ok(await cible.isVisible(), ancre);
    const haut = await cible.evaluate((element) => element.getBoundingClientRect().top);
    assert.ok(haut > -5 && haut < 844, ancre + ' hors de l’écran : ' + haut);
    if (ancre.endsWith('parcours')) assert.ok(await page.locator('#o-parcours').evaluate((d) => d.open), ancre + ' reste replié');
    if (ancre === 'sources-parcours') assert.ok(await cible.evaluate((d) => d.open));
  }
  page = await ouvrir(1512, 900);
  await page.getByText('Le CEPE existe-t-il encore ?').click();
  const versSources = page.getByRole('link', { name: 'Consulter les sources du parcours' });
  await versSources.click();
  await page.locator('#sources-parcours ul').waitFor();
  await page.locator('#sources-parcours > summary').click();
  await versSources.click();
  await page.locator('#sources-parcours ul').waitFor();
  reussi('ancres : chargement direct, clic, puis le même lien une seconde fois');

  page = await ouvrir(390, 844, { javaScriptEnabled: false });
  assert.ok(await page.locator('[data-direct] a').first().isVisible());
  assert.ok(await page.locator('[data-guider]').isHidden());
  assert.ok(await page.locator('#o-domaines a').first().isVisible());
  await page.locator('#o-parcours > summary').click();
  await page.locator('#sources-parcours > summary').click();
  assert.ok(await page.locator('#sources-parcours a').first().isVisible());
  reussi('sans script : activités, domaines, parcours et sources lisibles');

  // Les quatre portes reprennent les dessins de l’accueil : un geste au survol, aucun si le mouvement est réduit.
  page = await ouvrir(1512, 900);
  const porte = page.locator('.pistes a').nth(1);
  await page.waitForTimeout(2200);
  await porte.hover();
  await page.waitForTimeout(200);
  assert.ok(await porte.evaluate((a) => [...a.querySelectorAll('[data-geste]')].some((g) => g.getAnimations().length)), 'aucun geste au survol');
  page = await ouvrir(1512, 900, { reducedMotion: 'reduce' });
  await page.locator('.pistes a').first().hover();
  await page.waitForTimeout(250);
  assert.equal(await page.evaluate(() => document.getAnimations().length), 0);
  reussi('portes dessinées : geste au survol, rien en mouvement réduit');

  const autres = ['/orienter/', '/orienter/domaines/', new URL(destination).pathname, '/orienter/pour-un-enfant/',
    '/orienter/apres-le-bac/', '/orienter/me-former/'];
  for (const [largeur, hauteurVue] of [[320, 690], [390, 844], [768, 844], [1512, 797]]) {
    page = await ouvrir(largeur, hauteurVue, largeur < 800 ? { hasTouch: true, isMobile: true } : {});
    for (const chemin of autres) {
      assert.equal((await page.goto(new URL(chemin, depart).href)).status(), 200, chemin);
      const contenu = await page.evaluate(() => document.documentElement.scrollWidth);
      assert.ok(contenu <= largeur, chemin + ' déborde à ' + largeur + ' px : ' + contenu);
      assert.equal(await page.locator('h1').count(), 1, chemin);
      // Toute cible d’action fait au moins 44 px, hors liens pris dans une phrase.
      const petites = await page.locator('main :is(a,button,select,summary):visible').evaluateAll((elements) =>
        elements
          .filter((e) => !(e.matches('a') && e.closest('p')) && e.getBoundingClientRect().height < 43)
          .map((e) => e.textContent.trim().slice(0, 40)));
      assert.deepEqual(petites, [], chemin + ' à ' + largeur);
    }
  }
  reussi('320, 390, 768 et 1 512 px : six pages sans débordement, un seul titre, cibles de 44 px');

  assert.deepEqual(incidents, []);
  reussi('aucune erreur de page');
} finally {
  await navigateur.close();
}
