// « S’orienter » en vrai : choix direct, six questions, retours, ancres, sans script, clavier et doigt.
// La cible doit publier une formation en informatique à Brazzaville et au moins une ville sans cette offre.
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

// Les contrôles de retour se poursuivent après un échec, pour dire d’un coup tout ce qui ne va pas.
const echecs = [];
async function epreuve(nom, geste) {
  try {
    await geste();
    reussi(nom);
  } catch (erreur) {
    echecs.push(nom);
    console.log('✗ ' + nom + ' : ' + erreur.message.split('\n')[0]);
  }
}
const appareils = [
  { nom: '390 px au doigt', largeur: 390, hauteur: 844, options: { hasTouch: true, isMobile: true }, doigt: true },
  { nom: '1 512 px à la souris', largeur: 1512, hauteur: 900, options: {}, doigt: false },
];
const appuyer = (appareil, cible) => (appareil.doigt ? cible.tap() : cible.click());

/** Six réponses dont deux « J’aime » (téléphone, dossiers), puis la piste Informatique suivie. */
async function suivreInformatique(page, appareil) {
  await appuyer(appareil, page.getByRole('button', { name: 'Répondre à six questions' }));
  // Sinon Safari prend deux réponses rapprochées pour un double appui et agrandit la page.
  assert.equal(await page.locator('[data-choix="oui"]').evaluate((b) => getComputedStyle(b).touchAction), 'manipulation');
  // Sinon Safari peint la barre avec son vert et son gris à lui.
  assert.equal(await page.locator('progress').first().evaluate((b) => getComputedStyle(b).appearance), 'none');
  await repondre(page, ['oui', 'non', 'non', 'non', 'non', 'oui']);
  const retenues = await pistes(page);
  await page.evaluate(() => (window.gardee = true));
  const lien = page.locator('[data-piste] li:visible a[href*="/domaines/informatique/"]');
  await lien.scrollIntoViewIfNeeded();
  await lien.focus();
  const hauteur = await page.evaluate(() => scrollY);
  await appuyer(appareil, lien);
  await page.waitForURL((url) => url.pathname === '/orienter/domaines/informatique/');
  return { retenues, hauteur, piste: retenues.find((adresse) => adresse.includes('/informatique/')) };
}

/** Un seul appui sur « Revenir à mes activités ». Dit si le navigateur a rendu la page ou s’il l’a relue. */
async function revenir(page, appareil, depart) {
  // Si le navigateur relit la page, dire pourquoi : une machine à court de mémoire la jette, sans défaut du site.
  const cdp = await page.context().newCDPSession(page);
  await cdp.send('Page.enable');
  cdp.on('Page.backForwardCacheNotUsed', (e) => console.log('  page non gardée par Chrome : ' + e.notRestoredExplanations.map((x) => x.reason).join(', ')));
  await appuyer(appareil, page.getByRole('link', { name: 'Revenir à mes activités' }));
  await page.waitForURL((url) => url.pathname === '/orienter/', { waitUntil: 'commit' });
  await page.waitForTimeout(900);
  if (!(await page.evaluate(() => window.gardee === true))) return false;
  assert.deepEqual(await pistes(page), depart.retenues);
  assert.ok(Math.abs((await page.evaluate(() => scrollY)) - depart.hauteur) < 4, 'la position est perdue');
  assert.equal(await page.evaluate(() => document.activeElement.href?.split('#')[0]), depart.piste);
  return true;
}

/** Ouvre le lien direct d’une ville sans offre dans le même onglet : réponse nommée, élargissement qui garde le domaine. */
async function ouvrirVilleSansOffre(page, ville) {
  const adresse = new URL(page.url());
  adresse.search = new URLSearchParams({ ville });
  await page.evaluate((href) => { window.location.href = href; }, adresse.href);
  await page.waitForURL((url) => url.searchParams.get('ville') === ville);
  assert.match(await page.locator('main [role="status"]').innerText(), new RegExp('publiée à ' + ville));
  const elargir = page.getByRole('link', { name: /dans toutes les villes$/ });
  assert.equal(new URL(await elargir.evaluate((a) => a.href)).search, '?domaine=informatique');
}
/** Les villes de l’accueil que la page du domaine ne propose pas. */
async function villesSansOffre(page) {
  const accueil = await (await page.request.get(new URL('/', depart).href)).text();
  const proposees = await page.locator('.or-lignes strong').allInnerTexts();
  const villes = await page.evaluate((html) =>
    [...new DOMParser().parseFromString(html, 'text/html').querySelectorAll('.lieux a')]
      .map((a) => (a.querySelector('strong') || a).textContent.trim()), accueil);
  return villes.filter((ville) => !proposees.includes(ville));
}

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
  await page.waitForURL(/\/orienter\/domaines\/[a-z-]+\/#depuis-mes-activites[.\w-]*$/);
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
  await page.waitForURL((url) => url.href.startsWith(destination + '#depuis-mes-activites'));
  reussi('au doigt : un appui sur la carte ouvre le domaine');
  page = await ouvrir(1512, 900);
  const survolee = page.locator('.or-carte-unique').first();
  await survolee.scrollIntoViewIfNeeded();
  const coin = await survolee.boundingBox();
  await page.mouse.click(coin.x + coin.width - 12, coin.y + coin.height - 8, { delay: 250 });
  await page.waitForURL((url) => url.href.startsWith(destination + '#depuis-mes-activites'));
  reussi('à la souris : un appui long dans un coin de la carte l’ouvre aussi');

  // Deux pistes : deux lignes séparées, chacune touchée jusqu’au bord de la carte.
  for (const appareil of appareils) {
    page = await ouvrir(appareil.largeur, appareil.hauteur, appareil.options);
    const double = page.locator('.or-carte:not(.or-carte-unique)').first();
    await double.scrollIntoViewIfNeeded();
    const cadre = await double.boundingBox();
    const lignes = await double.locator('a').evaluateAll((liens) => liens.map((a) => {
      const r = a.getBoundingClientRect();
      return { haut: r.top, bas: r.bottom, large: r.width, href: a.href };
    }));
    assert.equal(lignes.length, 2);
    assert.ok(lignes.every((l) => l.large > cadre.width - 40 && l.bas - l.haut >= 44), 'une piste n’occupe pas toute la carte');
    assert.ok(lignes[1].haut >= lignes[0].bas, 'les deux pistes se touchent');
    const guider = await page.getByRole('button', { name: 'Répondre à six questions' }).boundingBox();
    const premiereCarte = await page.locator('.or-carte').first().boundingBox();
    assert.ok(guider.y < premiereCarte.y, 'le questionnaire est après les activités');
    const x = cadre.x + cadre.width - 22;
    const y = lignes[1].haut + 22;
    await (appareil.doigt ? page.touchscreen.tap(x, y) : page.mouse.click(x, y));
    await page.waitForURL((url) => url.href.startsWith(lignes[1].href));
  }
  reussi('deux pistes : deux lignes touchées au bord de la carte ; questionnaire près du titre');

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

  // La première question se quitte sans répondre, à l’arrivée, après « précédent » et après « recommencer ».
  for (const appareil of appareils) {
    for (const [moment, avant] of [
      ['à l’arrivée', async () => {}],
      ['après retour de la question 2', async (p) => {
        await repondre(p, ['oui']);
        await appuyer(appareil, p.getByRole('button', { name: 'Revenir à l’activité précédente' }));
      }],
      ['après « Recommencer »', async (p) => {
        await repondre(p, Array(6).fill('non'));
        await appuyer(appareil, p.getByRole('button', { name: 'Recommencer' }));
      }],
    ]) {
      await epreuve('question 1 ' + moment + ', ' + appareil.nom + ' : « Revenir au choix direct » agit sans répondre', async () => {
        const p = await ouvrir(appareil.largeur, appareil.hauteur, appareil.options);
        const entrer = p.getByRole('button', { name: 'Répondre à six questions' });
        const sortir = p.getByRole('button', { name: 'Revenir au choix direct' });
        const revenu = async () => {
          assert.ok(await p.locator('[data-direct]').isVisible(), 'le choix direct ne revient pas');
          assert.ok(await entrer.evaluate((b) => b === document.activeElement), 'le focus ne revient pas au bouton');
        };
        await appuyer(appareil, entrer);
        await avant(p);
        assert.equal(await p.locator('[data-question]:visible .note').innerText(), 'Activité 1 sur 6');
        assert.ok(await p.locator('[data-precedent]').isHidden());
        assert.ok(await p.locator('[data-recommencer]').isHidden());
        assert.ok(await sortir.isVisible(), 'le bouton est masqué');
        await appuyer(appareil, sortir);
        await revenu();
        // Puis au clavier seul : de la question jusqu’au bouton par tabulation.
        await p.keyboard.press('Enter');
        for (let i = 0; i < 8 && !(await sortir.evaluate((b) => b === document.activeElement)); i++) await p.keyboard.press('Tab');
        assert.ok(await sortir.evaluate((b) => b === document.activeElement), 'le bouton n’est pas atteint au clavier');
        await p.keyboard.press('Enter');
        await revenu();
        await p.context().close();
      });
    }
  }

  // « Revenir à mes activités » : un seul appui, quel que soit le détour depuis la piste.
  for (const appareil of appareils) {
    const commencer = () => ouvrir(appareil.largeur, appareil.hauteur, appareil.options, depart + '#o-activites');

    await epreuve('retour immédiat, ' + appareil.nom + ' : page rendue avec réponses, position et focus', async () => {
      const p = await commencer();
      const etat = await suivreInformatique(p, appareil);
      assert.ok(await revenir(p, appareil, etat), 'page rechargée au lieu d’être rendue');
      await p.context().close();
    });

    await epreuve('ville sans offre, plusieurs fois, ' + appareil.nom + ' : un appui rend les pistes', async () => {
      const p = await commencer();
      const etat = await suivreInformatique(p, appareil);
      const villes = await villesSansOffre(p);
      assert.ok(villes.length, 'aucune ville sans offre sur cette cible');
      assert.equal(await p.locator('main select').count(), 0, 'la page propose un détour par une ville sans offre');
      for (const ville of villes.slice(0, 3)) await ouvrirVilleSansOffre(p, ville);
      console.log('  villes ouvertes : ' + villes.slice(0, 3).join(', '));
      assert.ok(await revenir(p, appareil, etat), 'page rechargée au lieu d’être rendue');
      // Rien des réponses dans l’adresse ni gardé par le navigateur.
      assert.equal(new URL(p.url()).search, '');
      assert.deepEqual(await p.evaluate(() => [localStorage.length, document.cookie]), [0, '']);
      await p.context().close();
    });

    await epreuve('Informatique, Brazzaville, liste, fiche, retours, ' + appareil.nom + ' : un appui rend les pistes', async () => {
      const p = await commencer();
      const etat = await suivreInformatique(p, appareil);
      const domaine = p.url();
      await appuyer(appareil, p.getByRole('link', { name: /^Brazzaville/ }));
      await p.waitForURL(/\/ecoles\/\?domaine=informatique&ville=Brazzaville/);
      const liste = p.url();
      const fiche = await p.locator('main a').evaluateAll((liens) =>
        liens.map((l) => l.getAttribute('href')).find((href) => /\/ecoles\/[^?]+-\d+\/$/.test(href || '')));
      assert.ok(fiche, 'aucune fiche dans la liste');
      await appuyer(appareil, p.locator('main a[href="' + fiche + '"]').first());
      await p.waitForURL(/\/ecoles\/.+-\d+\//);
      // Ces pages sont relues au retour : attendre la relecture avant le geste suivant.
      for (const attendue of [liste, domaine]) {
        await p.goBack();
        await p.waitForURL(attendue);
        await p.waitForTimeout(900);
      }
      assert.ok(await revenir(p, appareil, etat), 'page rechargée au lieu d’être rendue');
      await p.context().close();
    });

    await epreuve('autre piste depuis un domaine, ' + appareil.nom + ' : un appui rend les pistes', async () => {
      const p = await commencer();
      const etat = await suivreInformatique(p, appareil);
      await appuyer(appareil, p.getByRole('link', { name: /^Autre piste/ }));
      await p.waitForURL((url) => !url.pathname.includes('/informatique/'));
      assert.ok(await revenir(p, appareil, etat), 'page rechargée au lieu d’être rendue');
      await p.context().close();
    });
  }

  // La marque de l’adresse ne prouve rien : ouvert après une autre page, le lien reste un lien ordinaire.
  for (const marque of ['#depuis-mes-activites', '#depuis-mes-activites.00000000-0000-0000-0000-000000000000']) {
    await epreuve('accès direct marqué « ' + marque.slice(0, 30) + ' » : le lien mène aux activités', async () => {
      const appareil = appareils[0];
      const p = await ouvrir(390, 844, appareil.options, new URL('/ecoles/', depart).href);
      await p.goto(new URL('/orienter/domaines/informatique/' + marque, depart).href);
      await appuyer(appareil, p.getByRole('link', { name: 'Revenir à mes activités' }));
      await p.waitForURL(new URL('/orienter/#o-activites', depart).href);
      assert.ok(await p.locator('[data-direct]').isVisible());
      await p.context().close();
    });
  }

  // Navigateur qui ne garde pas la page : le même appui ramène aux activités, les réponses effacées.
  const sansCache = await chromium.launch({ channel: 'chrome' });
  try {
    await epreuve('sans cache de navigation : un appui, page rechargée, réponses effacées', async () => {
      const appareil = appareils[0];
      const contexte = await sansCache.newContext({ viewport: { width: 390, height: 844 }, locale: 'fr-FR', ...acces, ...appareil.options });
      contexte.setDefaultTimeout(7500);
      const p = await contexte.newPage();
      await p.goto(depart + '#o-activites');
      const etat = await suivreInformatique(p, appareil);
      const villes = await villesSansOffre(p);
      await ouvrirVilleSansOffre(p, villes[0]);
      assert.equal(await revenir(p, appareil, etat), false, 'la page a été gardée : ce contrôle ne prouve rien');
      assert.ok(await p.locator('[data-direct]').isVisible());
      assert.ok(await p.locator('[data-quiz]').isHidden());
    });
  } finally {
    await sansCache.close();
  }

  assert.deepEqual(echecs, []);
  assert.deepEqual(incidents, []);
  reussi('aucune erreur de page');
} finally {
  await navigateur.close();
}
