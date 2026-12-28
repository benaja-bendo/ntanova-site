// Chercher une école pour un proche, pour de vrai : affiner, page 2, situer, ouvrir la fiche, revenir au même endroit.
// Aussi : champs de l’accueil au retour, panneau des filtres, carte et liste liées, pannes, réponses lentes, sans script.
// Depuis la racine : NTANOVA_RECHERCHE=http://127.0.0.1:8098 node outils/espaces/verifier-recherche.mjs
// Accès protégé : NTANOVA_HTTP=identifiant:mot-de-passe (jamais écrit). Aucune écriture sur la cible.
// La pagination ne se vérifie que si la recherche donne plus d’une page ; sinon c’est dit.
import assert from 'node:assert/strict';
import { chromium } from '@playwright/test';

const site = new URL(process.env.NTANOVA_RECHERCHE || 'http://ntanova.localhost:2127/').origin;
const [utilisateur, ...passe] = (process.env.NTANOVA_HTTP || '').split(':');
const acces = utilisateur ? { httpCredentials: { origin: site, username: utilisateur, password: passe.join(':') } } : {};
const quoi = process.env.NTANOVA_MOTS || 'Primaire';
const navigateur = await chromium.launch({ channel: 'chrome', ignoreDefaultArgs: ['--disable-back-forward-cache'] });
const doigt = { hasTouch: true, isMobile: true };
const echecs = [];
const nonVerifies = [];

async function ouvrir(largeur, chemin, { attendus = [], avant, statut = 200, ...options } = {}) {
  const contexte = await navigateur.newContext({ viewport: { width: largeur, height: largeur < 700 ? 844 : 900 }, locale: 'fr-FR', ...acces, ...options });
  // Un site distant sert quatre visites neuves à la fois : il lui faut plus de temps qu’au poste local.
  contexte.setDefaultTimeout(utilisateur ? 25000 : 9000);
  const page = await contexte.newPage();
  page.incidents = [];
  page.demandes = [];
  const noter = (texte) => attendus.some((a) => a.test(texte)) || page.incidents.push(texte);
  page.on('pageerror', (e) => noter(e.message));
  page.on('console', (m) => m.type() === 'error' && noter(m.text() + ' ' + m.location().url));
  page.on('request', (r) => page.demandes.push(r.url() + ' ' + (r.postData() || '')));
  await avant?.(contexte, page);
  assert.equal((await page.goto(site + chemin)).status(), statut);
  return page;
}

// Les épreuves sont indépendantes : quatre à la fois. Un mot en argument n’en garde que quelques-unes.
const file = [];
const epreuve = (nom, geste) => nom.includes(process.argv[2] ?? '') && file.push([nom, geste]);
async function derouler() {
  for (let suivante = file.shift(); suivante; suivante = file.shift()) {
    const [nom, geste] = suivante;
    try {
      await geste();
      console.log('✓ ' + nom);
    } catch (erreur) {
      echecs.push(nom);
      console.log('✗ ' + nom + ' : ' + erreur.message.split('\n').slice(0, 9).join(' '));
    }
  }
}
const fermer = async (page) => {
  assert.deepEqual(page.incidents, []);
  await page.context().close();
};
const criteres = (page) => Object.fromEntries(new URL(page.url()).searchParams);
const total = async (page) => parseInt(await page.locator('#resultats').innerText(), 10);
const numeros = (page) => page.locator('[data-liste] [data-resultat]').evaluateAll((lignes) => lignes.map((l) => l.dataset.resultat));
const aLEcran = (cible) => cible.evaluate((e) => {
  const { top, bottom } = e.getBoundingClientRect();
  return top < innerHeight && bottom > 0;
});
const cartePrete = async (page) => {
  await page.locator('[data-fond] canvas').waitFor({ timeout: 20000 });
  await page.locator('[data-recentrer]').waitFor({ timeout: 20000 });
};
const deborde = (page) => page.evaluate(() => document.documentElement.scrollWidth - innerWidth);

// Le lieu vient d’une vraie page de la cible : l’outil marche sur toute base fictive.
const eclaireur = await ouvrir(1280, '/ecoles/?q=' + quoi);
const deuxPages = (await total(eclaireur)) > 12;
const lieu = process.env.NTANOVA_LIEU || (await eclaireur.locator('.ligne-lieu').first().innerText()).trim().split(' · ').at(-1);
await fermer(eclaireur);
const recherche = '/ecoles/?' + new URLSearchParams({ q: quoi, ou: lieu });
console.log('Cible : ' + site + ' · ' + quoi + ' · ' + lieu);

const appareils = [
  { nom: '390 px au doigt', largeur: 390, options: doigt, doigt: true },
  { nom: '1 512 px à la souris', largeur: 1512, options: {}, doigt: false },
];

for (const appareil of appareils) {
  const appuyer = (cible) => (appareil.doigt ? cible.tap() : cible.click());

  epreuve(appareil.nom + ' : le parcours entier, de l’accueil à la fiche et retour', async () => {
    const p = await ouvrir(appareil.largeur, '/', appareil.options);
    await p.locator('#q').fill(quoi);
    await p.locator('#ou').fill(lieu);
    await Promise.all([p.waitForURL('**/ecoles/**'), p.keyboard.press('Enter')]);
    const avant = await total(p);
    assert.ok(avant > 0);

    // Affiner : un choix coché, appliqué une fois.
    if (appareil.doigt) await appuyer(p.locator('.ouvrir-filtres'));
    await p.locator('.filtres input[name=niveau]').nth(1).check();
    await Promise.all([p.waitForURL(/niveau=/), appuyer(p.locator('.filtres-pied button'))]);
    assert.ok(await total(p) <= avant);
    assert.equal(await p.locator('.criteres-actifs a').count(), 2);
    assert.equal(await deborde(p), 0);
    const suivi = { ...criteres(p) };

    // Page 2, quand elle existe.
    if (await p.locator('.pagination a[rel=next]').count()) {
      await Promise.all([p.waitForURL(/page=2/), appuyer(p.locator('.pagination a[rel=next]'))]);
    } else if (!nonVerifies.includes('page 2')) nonVerifies.push('page 2');
    const page = criteres(p).page;
    const lignes = await numeros(p);

    // Situer la dernière école de la page qui a un point.
    const situer = p.locator('[data-liste] [data-situer]').last();
    const numero = await situer.evaluate((a) => a.closest('[data-resultat]').dataset.resultat);
    const nom = await p.locator('#site-' + numero + ' h3').innerText();
    await Promise.all([p.waitForURL(/vue=carte/), appuyer(situer)]);
    await cartePrete(p);
    assert.equal(await p.locator('[data-apercu] h3').innerText(), nom);
    assert.deepEqual({ ...criteres(p), vue: undefined, ecole: undefined, page: undefined }, { ...suivi, vue: undefined, ecole: undefined, page: undefined });
    assert.equal(criteres(p).page, page);
    assert.deepEqual(await numeros(p), lignes);
    assert.ok(await aLEcran(p.locator('[data-fond]')), 'La carte est à l’écran');
    assert.ok(await aLEcran(p.locator('[data-apercu] h3')), 'L’aperçu est à l’écran');

    // La fiche, puis le retour au même endroit.
    await Promise.all([p.waitForURL(new RegExp(numero)), appuyer(p.locator('[data-apercu] .actions a').first())]);
    assert.equal(await p.locator('h1').innerText(), nom);
    await Promise.all([p.waitForURL(/vue=carte/), appuyer(p.getByText('Retour à la carte', { exact: true }))]);
    await cartePrete(p);
    assert.equal(await p.locator('[data-apercu] h3').innerText(), nom);
    assert.equal(criteres(p).page, page);

    // Et la liste : même page, bonne ligne, à l’écran.
    await Promise.all([p.waitForURL(/vue=liste/), appuyer(p.locator('[data-vers-liste]'))]);
    assert.deepEqual(await numeros(p), lignes);
    assert.ok(await aLEcran(p.locator('#site-' + numero)));
    assert.equal(criteres(p).q, quoi);
    assert.equal(criteres(p).ou, lieu);
    await fermer(p);
  });

  epreuve(appareil.nom + ' : liste, fiche, puis « Retour aux résultats » et retour du navigateur', async () => {
    const p = await ouvrir(appareil.largeur, recherche + (deuxPages ? '&page=2' : ''), appareil.options);
    const ligne = p.locator('[data-liste] [data-resultat]').last();
    const numero = await ligne.getAttribute('data-resultat');
    await Promise.all([p.waitForURL((u) => u.pathname !== '/ecoles/'), appuyer(ligne.locator('h3 a'))]);
    await Promise.all([p.waitForURL(/\/ecoles\/\?/), appuyer(p.locator('[data-retour]'))]);
    assert.equal(criteres(p).page, deuxPages ? '2' : undefined);
    assert.ok(await aLEcran(p.locator('#site-' + numero)));
    await Promise.all([p.waitForURL((u) => u.pathname !== '/ecoles/'), appuyer(p.locator('#site-' + numero + ' h3 a'))]);
    await p.goBack();
    await p.waitForTimeout(500);
    assert.ok(await aLEcran(p.locator('#site-' + numero)));
    await fermer(p);
  });

  for (const stockage of [true, false]) {
    epreuve(appareil.nom + ' : au retour, l’accueil garde les deux champs' + (stockage ? '' : ', stockage refusé'), async () => {
      const p = await ouvrir(appareil.largeur, '/', { ...appareil.options, avant: (contexte) => stockage || contexte.addInitScript(() => {
        Object.defineProperty(window, 'sessionStorage', { get() { throw new Error('refusé'); } });
        Object.defineProperty(window, 'localStorage', { get() { throw new Error('refusé'); } });
      }) });
      await p.locator('#q').fill(quoi);
      await p.locator('#ou').fill(lieu);
      await Promise.all([p.waitForURL('**/ecoles/**'), p.keyboard.press('Enter')]);
      await p.goBack();
      await p.waitForTimeout(700);
      const lus = async () => [await p.locator('#q').inputValue(), await p.locator('#ou').inputValue()];
      assert.deepEqual(await lus(), [quoi, lieu]);
      assert.equal(new URL(p.url()).search, '');
      await p.goForward();
      await p.goBack();
      await p.waitForTimeout(500);
      assert.deepEqual(await lus(), [quoi, lieu]);
      // Un autre onglet n’en sait rien.
      const autre = await p.context().newPage();
      await autre.goto(site + '/');
      assert.equal(await autre.locator('#q').inputValue(), '');
      await fermer(p);
    });
  }

  epreuve(appareil.nom + ' : la carte et la liste désignent la même école', async () => {
    const p = await ouvrir(appareil.largeur, recherche + '&vue=carte', appareil.options);
    await cartePrete(p);
    const avecPoint = p.locator('[data-liste] [data-resultat]:has([data-situer])');
    const premier = await avecPoint.first().getAttribute('data-resultat');
    await appuyer(p.locator('#site-' + premier + ' [data-situer]'));
    await p.locator('[data-apercu] h3').waitFor();
    assert.equal(criteres(p).ecole, premier);
    assert.ok(await p.locator('#site-' + premier + '.est-choisie').count());
    assert.match(await p.locator('[data-vers-liste]').getAttribute('href'), new RegExp('ecole=' + premier + '.*#site-' + premier));
    // Fermer rend le focus à « Situer » et retire la sélection de l’adresse et de la bascule.
    await p.keyboard.press('Escape');
    assert.ok(await p.locator('[data-apercu]').isHidden());
    assert.ok(await p.locator('#site-' + premier + ' [data-situer]:focus').count());
    assert.equal(criteres(p).ecole, undefined);
    assert.doesNotMatch(await p.locator('[data-vers-liste]').getAttribute('href'), /ecole=/);
    // Survoler ou parcourir au clavier ne déplace rien et ne choisit rien : le même point répond ensuite au même endroit.
    const autre = avecPoint.nth(Math.min(1, await avecPoint.count() - 1));
    if (!appareil.doigt) await autre.hover();
    await autre.locator('h3 a').focus();
    assert.ok(await p.locator('[data-apercu]').isHidden());
    await p.locator('[data-fond]').scrollIntoViewIfNeeded();
    // On ne touche qu’une épingle visible : « La carte se charge » s’efface quand elle est dessinée.
    await p.locator('[data-carte-attente]').waitFor({ state: 'detached' });
    await p.waitForTimeout(400);
    const cadre = await p.locator('[data-fond]').boundingBox();
    const centre = [cadre.x + cadre.width / 2, cadre.y + cadre.height / 2];
    if (appareil.doigt) await p.touchscreen.tap(...centre);
    else await p.mouse.click(...centre);
    await p.locator('[data-apercu] h3').waitFor();
    assert.equal(criteres(p).ecole, premier);
    assert.ok(await p.locator('[data-zone]').isHidden(), 'Aucun geste sur la carte : pas de « Chercher ici »');
    await fermer(p);
  });

  epreuve(appareil.nom + ' : « Chercher ici » s’applique, se voit et se retire dans les deux vues', async () => {
    const p = await ouvrir(appareil.largeur, recherche + '&vue=carte&tri=nom', appareil.options);
    await cartePrete(p);
    const avant = await total(p);
    await p.locator('.maplibregl-ctrl-zoom-in').click();
    await p.waitForTimeout(600);
    const c = await p.locator('[data-fond]').boundingBox();
    await p.mouse.move(c.x + c.width / 2, c.y + c.height / 2);
    await p.mouse.down();
    await p.mouse.move(c.x + c.width / 2 - 60, c.y + c.height / 2, { steps: 6 });
    await p.mouse.up();
    await p.locator('[data-zone]').waitFor();
    assert.equal(await total(p), avant, 'Bouger ne filtre rien');
    await Promise.all([p.waitForURL(/cadre=/), appuyer(p.locator('[data-zone]'))]);
    assert.deepEqual([criteres(p).q, criteres(p).ou, criteres(p).tri], [quoi, lieu, 'nom']);
    await p.getByText('seules les fiches avec un point sont retenues').first().waitFor();
    const enCarte = await total(p);
    await Promise.all([p.waitForNavigation(), appuyer(p.locator('[data-vers-liste]'))]);
    assert.equal(await total(p), enCarte);
    await Promise.all([p.waitForNavigation(), appuyer(p.locator('.criteres-actifs a').filter({ hasText: 'Zone de la carte' }))]);
    assert.equal(await total(p), avant);
    await fermer(p);
  });
}

epreuve('Une école d’une autre page : « Voir dans la liste » mène à sa ligne', async () => {
  if (!deuxPages) return nonVerifies.push('école d’une autre page');
  const loin = await ouvrir(1512, recherche + '&page=2');
  const numero = await loin.locator('[data-liste] [data-resultat]:has([data-situer])').first().getAttribute('data-resultat');
  await fermer(loin);
  const p = await ouvrir(1512, recherche + '&vue=carte&ecole=' + numero);
  await p.locator('[data-apercu] h3').waitFor({ timeout: 20000 });
  await Promise.all([p.waitForURL(/page=2/), p.getByText('Voir dans la liste').click()]);
  assert.ok(await aLEcran(p.locator('#site-' + numero)));
  await fermer(p);
});

epreuve('Le panneau des filtres : annuler remet tout, appliquer une fois, focus rendu', async () => {
  const p = await ouvrir(390, recherche, doigt);
  const bouton = p.locator('.ouvrir-filtres');
  for (const annuler of [() => p.keyboard.press('Escape'), () => p.locator('[data-annuler]').tap()]) {
    await bouton.tap();
    await p.locator('dialog[open]').waitFor();
    await p.locator('dialog input[name=type]').first().check();
    await annuler();
    await p.locator('dialog .filtres').waitFor({ state: 'detached' });
    assert.ok(await p.locator('.ouvrir-filtres:focus').count());
    assert.equal(await p.locator('.filtres input:checked').count(), 0);
  }
  await bouton.tap();
  await p.waitForTimeout(300);
  const pied = await p.locator('.filtres-pied button').boundingBox();
  assert.ok(pied.y + pied.height <= 844, '« Appliquer » reste visible');
  await p.locator('dialog input[name=niveau]').nth(0).check();
  await p.locator('dialog input[name=niveau]').nth(1).check();
  await Promise.all([p.waitForURL(/niveau=/), p.locator('.filtres-pied button').tap()]);
  // Une seule valeur par filtre et rien de vide : une adresse à transmettre.
  assert.match(p.url(), /niveau=\w%2C\w/);
  assert.doesNotMatch(p.url(), /=(&|$)/);
  assert.match(await bouton.innerText(), /\(1\)/);
  await Promise.all([p.waitForNavigation(), p.locator('.criteres-actifs .tout-effacer').tap()]);
  assert.deepEqual(criteres(p), { q: quoi, ou: lieu });
  await fermer(p);
});

epreuve('Au téléphone, « Modifier » ouvre les champs, Échap les referme', async () => {
  const p = await ouvrir(390, recherche, doigt);
  assert.ok(await p.locator('#q').isHidden());
  assert.ok(await aLEcran(p.locator('[data-liste] [data-resultat]').first()));
  await p.locator('.an-resume').tap();
  assert.ok(await p.locator('#q:focus').count());
  await p.locator('#ou').fill(lieu.slice(0, 3));
  await p.locator('[role=option]:visible').first().waitFor();
  for (const cible of await p.locator('[role=option]:visible').all()) assert.ok((await cible.boundingBox()).height >= 44);
  await p.keyboard.press('Escape');
  await p.keyboard.press('Escape');
  assert.ok(await p.locator('.an-resume:focus').count());
  assert.equal(await p.locator('#ou').inputValue(), lieu.slice(0, 3), 'Fermer n’efface pas la saisie');
  await fermer(p);
});

epreuve('Une suggestion en retard ne remplace pas la bonne', async () => {
  const p = await ouvrir(1280, '/ecoles/', { avant: (contexte) => contexte.route('**/suggestions*', async (route) => {
    const mots = new URL(route.request().url()).searchParams.get('q') ?? '';
    await new Promise((ok) => setTimeout(ok, mots.length < 4 ? 1200 : 50));
    await route.continue().catch(() => {});
  }) });
  await p.locator('#q').pressSequentially('ang', { delay: 30 });
  await p.waitForTimeout(350);
  await p.locator('#q').pressSequentially('lais', { delay: 30 });
  await p.waitForTimeout(1600);
  const textes = await p.locator('[role=option]:visible strong').allInnerTexts();
  for (const texte of textes) assert.match(texte, /anglais/i);
  await fermer(p);
});

const pannes = [
  ['positions', '**/carte/ecoles.geojson*', /Positions indisponibles/],
  ['script de la carte', '**/fond-*.js', /La carte n’a pas pu s’ouvrir/],
  ['fond et tuiles', /\.pmtiles|style\.json|zones\.geojson/, null],
];
for (const [nom, motif, message] of pannes) {
  epreuve('Panne « ' + nom + ' » : la recherche et les fiches restent', async () => {
    const p = await ouvrir(390, recherche + '&vue=carte', { ...doigt, attendus: [/./], avant: (contexte) => contexte.route(motif, (route) => route.abort()) });
    if (message) await p.locator('[data-info]').filter({ hasText: message }).waitFor({ timeout: 20000 });
    else await p.waitForTimeout(2500);
    assert.ok((await numeros(p)).length > 0);
    assert.equal(await deborde(p), 0);
    await Promise.all([p.waitForURL((u) => u.pathname !== '/ecoles/'), p.locator('[data-liste] h3 a').first().tap()]);
    await p.context().close();
  });
}

epreuve('Positions lentes : la liste est utilisable tout de suite', async () => {
  const p = await ouvrir(390, recherche + '&vue=carte', { ...doigt, avant: (contexte) => contexte.route('**/carte/ecoles.geojson*', async (route) => {
    await new Promise((ok) => setTimeout(ok, 4000));
    await route.continue().catch(() => {});
  }) });
  assert.ok(await p.locator('[data-carte-attente]').isVisible());
  await Promise.all([p.waitForURL((u) => u.pathname !== '/ecoles/'), p.locator('[data-liste] h3 a').first().tap()]);
  await p.context().close();
});

epreuve('Sans script : chercher, filtrer, paginer, ouvrir une fiche', async () => {
  const p = await ouvrir(390, recherche, { ...doigt, javaScriptEnabled: false });
  await p.locator('.an-resume').tap();
  assert.ok(await p.locator('#q').isVisible());
  await p.locator('.ouvrir-filtres').tap();
  await p.locator('.filtres input[name=niveau]').nth(1).check();
  await Promise.all([p.waitForURL(/niveau=/), p.locator('.filtres-pied button').tap()]);
  assert.ok(await total(p) > 0);
  assert.equal((await p.goto(site + recherche + '&vue=carte')).status(), 200);
  assert.ok(await p.locator('[data-exploration] noscript').isVisible());
  await Promise.all([p.waitForURL((u) => u.pathname !== '/ecoles/'), p.locator('[data-liste] h3 a').first().tap()]);
  await p.context().close();
});

epreuve('Rien trouvé : chaque recherche voisine donne le nombre annoncé', async () => {
  const p = await ouvrir(390, '/ecoles/?' + new URLSearchParams({ q: 'zzxqj', ou: lieu }), doigt);
  assert.equal(await total(p), 0);
  const pistes = await p.locator('.pistes-secours a').evaluateAll((liens) => liens.map((a) => [a.href, parseInt(a.querySelector('span').textContent, 10)]));
  assert.ok(pistes.length > 0);
  for (const [lien, annonce] of pistes) {
    await p.goto(lien);
    assert.equal(await total(p), annonce);
  }
  await fermer(p);
});

epreuve('Page trop loin : elle le dit et ramène à la recherche', async () => {
  const p = await ouvrir(390, recherche + '&page=999', { ...doigt, statut: 404, attendus: [/404/] });
  await Promise.all([p.waitForNavigation(), p.locator('main .bouton').tap()]);
  assert.deepEqual([criteres(p).q, criteres(p).ou], [quoi, lieu]);
  assert.ok((await numeros(p)).length > 0);
  await fermer(p);
});

epreuve('Près de moi : la position ne quitte pas l’appareil', async () => {
  const p = await ouvrir(390, recherche + '&vue=carte', { ...doigt, permissions: ['geolocation'], geolocation: { latitude: -4.792117, longitude: 11.882213 } });
  await cartePrete(p);
  await p.locator('[data-gps]').tap();
  await p.locator('[data-proches] h3 a').first().waitFor();
  assert.ok(await p.locator('[data-zone]').isHidden());
  assert.equal(p.demandes.some((d) => /792117|882213/.test(d)), false);
  assert.doesNotMatch(p.url(), /792|882/);
  const stockage = await p.evaluate(() => JSON.stringify([{ ...sessionStorage }, { ...localStorage }, history.state, document.cookie]));
  assert.doesNotMatch(stockage, /792117|882213/);
  await p.locator('[data-oublier]').tap();
  assert.ok(await p.locator('[data-liste]').isVisible());
  await fermer(p);
});

epreuve('320 à 1 512 px et zoom 200 % : rien ne déborde, cibles d’au moins 44 px', async () => {
  await Promise.all([320, 390, 756, 768, 1024, 1512].map(async (largeur) => {
    for (const chemin of [recherche, recherche + '&vue=carte', '/ecoles/?q=zzxqj&niveau=P&type=privee', '/ecoles/?q=' + 'é'.repeat(90)]) {
      const p = await ouvrir(largeur, chemin, largeur < 700 ? doigt : {});
      if (chemin.includes('carte')) await cartePrete(p);
      assert.equal(await deborde(p), 0, largeur + ' ' + chemin);
      const petites = await p.locator('main :is(a,button,summary,select,input[type=checkbox])').evaluateAll((cibles) => cibles
        .filter((c) => c.checkVisibility({ visibilityProperty: true }) && !c.closest('p, .maplibregl-ctrl, .fil, li') && !c.matches('h3 a'))
        .map((c) => [(c.closest('label') ?? c).getBoundingClientRect(), c.outerHTML.slice(0, 70)])
        .filter(([r]) => r.height && (r.height < 43.5 || r.width < 43.5)).map(([r, h]) => Math.round(r.width) + '×' + Math.round(r.height) + ' ' + h));
      assert.deepEqual(petites, [], largeur + ' ' + chemin);
      await fermer(p);
    }
  }));
});

epreuve('Au clavier seul : trier, puis situer et fermer', async () => {
  const p = await ouvrir(1280, recherche);
  await p.locator('.tri summary').focus();
  await p.keyboard.press('Enter');
  await p.keyboard.press('Escape');
  assert.ok(await p.locator('.tri summary:focus').count());
  await p.keyboard.press('Enter');
  await p.locator('.tri a').filter({ hasText: 'Nom' }).focus();
  await Promise.all([p.waitForURL(/tri=nom/), p.keyboard.press('Enter')]);
  await p.locator('[data-liste] [data-situer]').first().focus();
  await Promise.all([p.waitForURL(/vue=carte/), p.keyboard.press('Enter')]);
  await cartePrete(p);
  await p.locator('.apercu-fermer').focus();
  await p.keyboard.press('Enter');
  assert.ok(await p.locator('[data-situer]:focus').count());
  await fermer(p);
});

await Promise.all([derouler(), derouler(), derouler(), derouler()]);
await navigateur.close();
if (nonVerifies.length) console.log('Non vérifiable ici, catalogue trop petit : ' + [...new Set(nonVerifies)].join(', '));
assert.deepEqual(echecs, []);
