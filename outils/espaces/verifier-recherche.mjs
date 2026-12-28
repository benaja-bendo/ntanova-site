// Chercher une école pour un proche, pour de vrai : affiner, page 2, situer, ouvrir la fiche, revenir au même endroit.
// Aussi : champs de l’accueil au retour, panneau des filtres, carte et liste liées, pannes, réponses lentes, sans script.
// Depuis la racine : NTANOVA_RECHERCHE=http://127.0.0.1:8098 node outils/espaces/verifier-recherche.mjs
// Accès protégé : NTANOVA_HTTP=identifiant:mot-de-passe (jamais écrit). Aucune écriture sur la cible.
// ✓ réussie · ○ ignorée, la cible n’a pas de quoi l’éprouver · ✗ en échec. Une réussite partielle nomme ce qui lui manque.
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { chromium } from '@playwright/test';

const site = new URL(process.env.NTANOVA_RECHERCHE || 'http://ntanova.localhost:2127/').origin;
const [utilisateur, ...passe] = (process.env.NTANOVA_HTTP || '').split(':');
const acces = utilisateur ? { httpCredentials: { origin: site, username: utilisateur, password: passe.join(':') } } : {};
const quoi = process.env.NTANOVA_MOTS || 'Primaire';
const navigateur = await chromium.launch({ channel: 'chrome', ignoreDefaultArgs: ['--disable-back-forward-cache'] });
const doigt = { hasTouch: true, isMobile: true };
const echecs = [];
const ignorees = [];
const partielles = [];
let reussies = 0;

async function ouvrir(largeur, chemin, { attendus = [], avant, statut = 200, base = site, ...options } = {}) {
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
  assert.equal((await page.goto(base + chemin)).status(), statut);
  return page;
}

// Laravel envoie « no-store » : Chrome reconstruit alors la page au retour. D’autres navigateurs la gardent en mémoire, et
// elle se relit d’elle-même (public.js). Ce relais local retire l’en-tête, sans rien changer d’autre, pour éprouver ce cas.
const relais = createServer(async (demande, reponse) => {
  const lue = await fetch(site + demande.url, { redirect: 'manual', headers: utilisateur ? { authorization: 'Basic ' + btoa(process.env.NTANOVA_HTTP) } : {} }).catch(() => null);
  if (!lue) return reponse.writeHead(502).end();
  const ici = 'http://' + demande.headers.host;
  const entetes = { 'content-type': lue.headers.get('content-type') ?? '' };
  if (lue.headers.has('location')) entetes.location = lue.headers.get('location').replaceAll(site, ici);
  const texte = /html|json|css|javascript/.test(entetes['content-type']);
  reponse.writeHead(lue.status, entetes).end(texte ? (await lue.text()).replaceAll(site, ici) : Buffer.from(await lue.arrayBuffer()));
});
await new Promise((pret) => relais.listen(0, '127.0.0.1', pret));
const sansNoStore = 'http://127.0.0.1:' + relais.address().port;

// Les épreuves sont indépendantes : quatre à la fois. Un mot en argument n’en garde que quelques-unes.
const file = [];
const epreuve = (nom, geste) => nom.includes(process.argv[2] ?? '') && file.push([nom, geste]);
async function derouler() {
  for (let suivante = file.shift(); suivante; suivante = file.shift()) {
    const [nom, geste] = suivante;
    const manques = [];
    try {
      const raison = await geste((manque) => manques.push(manque));
      if (raison) {
        ignorees.push(nom);
        console.log('○ ' + nom + ' : ignorée, ' + raison);
        continue;
      }
      reussies++;
      if (manques.length) partielles.push(nom);
      console.log('✓ ' + nom + (manques.length ? ' (non éprouvé ici : ' + manques.join(', ') + ')' : ''));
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
// Une page de résultats ne montre qu’une recherche : adresse, résumé, champs, filtres et envoi disent la même chose.
const concorde = async (page) => {
  const lu = await page.evaluate(() => {
    const envoi = {};
    for (const [cle, valeur] of new FormData(document.querySelector('#recherche'))) envoi[cle] = valeur;
    const montres = [...document.querySelectorAll('[form=recherche]:is(input,select)')].filter((c) => (c.type === 'checkbox' ? c.checked : c.value));
    return {
      envoi, resume: document.querySelector('.an-resume span').textContent.trim(), champs: ['q', 'ou'].map((id) => document.getElementById(id).value),
      filtres: montres.reduce((lus, c) => ({ ...lus, [c.name]: [lus[c.name], c.value].filter(Boolean).join(',') }), {}),
    };
  });
  const { page: _page, ecole: _ecole, vue, ...voulus } = criteres(page);
  if (vue === 'carte') voulus.vue = vue;
  assert.deepEqual(lu.champs, [voulus.q ?? '', voulus.ou ?? ''], 'Les champs suivent l’adresse');
  assert.equal(lu.resume, lu.champs.filter(Boolean).join(' · ') || 'École, formation, lieu', 'Le résumé suit l’adresse');
  assert.deepEqual(lu.envoi, voulus, 'Le formulaire enverrait la recherche affichée');
  const { q: _q, ou: _ou, vue: _vue, cadre: _cadre, tri: _tri, ...filtres } = voulus;
  assert.deepEqual(lu.filtres, filtres, 'Les filtres cochés suivent l’adresse');
};
const deborde = (page) => page.evaluate(() => document.documentElement.scrollWidth - innerWidth);

// Le lieu vient d’une vraie page de la cible : l’outil marche sur toute base fictive.
const eclaireur = await ouvrir(1280, '/ecoles/?q=' + quoi);
const lieu = process.env.NTANOVA_LIEU || (await eclaireur.locator('.ligne-lieu').first().innerText()).trim().split(' · ').at(-1);
const recherche = '/ecoles/?' + new URLSearchParams({ q: quoi, ou: lieu });
// Deux pages dans ce lieu, pas seulement dans tout le pays.
await eclaireur.goto(site + recherche);
const deuxPages = (await total(eclaireur)) > 12;
await fermer(eclaireur);
// La projection publique de la carte, et un visiteur fictif à un peu plus de 2 km au sud de l’école située la plus au sud de Pointe-Noire.
const positions = async (requete = '') => {
  const reponse = await fetch(site + '/carte/ecoles.geojson?' + requete, utilisateur ? { headers: { authorization: 'Basic ' + btoa(process.env.NTANOVA_HTTP) } } : {});
  return reponse.json();
};
const points = (await positions()).features.map((f) => f.geometry.coordinates);
const [longitude, sud] = points.filter(([lon]) => lon < 12.2).sort((a, b) => a[1] - b[1])[0];
const ici = { longitude: longitude + 0.000137, latitude: sud - 0.020137, accuracy: 25 };
const metres = ([lon, lat]) => {
  const rad = Math.PI / 180;
  const a = Math.sin((lat - ici.latitude) * rad / 2) ** 2 + Math.cos(ici.latitude * rad) * Math.cos(lat * rad) * Math.sin((lon - ici.longitude) * rad / 2) ** 2;
  return 12742000 * Math.asin(Math.sqrt(a));
};
const aPortee = (rayon) => points.filter((p) => metres(p) <= rayon).length;
console.log('Cible : ' + site + ' · ' + quoi + ' · ' + lieu);

const appareils = [
  { nom: '390 px au doigt', largeur: 390, options: doigt, doigt: true },
  { nom: '1 512 px à la souris', largeur: 1512, options: {}, doigt: false },
];

for (const appareil of appareils) {
  const appuyer = (cible) => (appareil.doigt ? cible.tap() : cible.click());

  epreuve(appareil.nom + ' : le parcours entier, de l’accueil à la fiche et retour', async (sans) => {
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
    } else sans('page 2');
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
    await Promise.all([p.waitForURL(/vue=carte/), appuyer(p.locator('[data-retour]:not([hidden])'))]);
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

  epreuve(appareil.nom + ' : liste, fiche, puis « Retour aux résultats » et retour du navigateur', async (sans) => {
    if (!deuxPages) sans('page 2');
    const p = await ouvrir(appareil.largeur, recherche + (deuxPages ? '&page=2' : ''), appareil.options);
    const ligne = p.locator('[data-liste] [data-resultat]').last();
    const numero = await ligne.getAttribute('data-resultat');
    await Promise.all([p.waitForURL((u) => u.pathname !== '/ecoles/'), appuyer(ligne.locator('h3 a'))]);
    await Promise.all([p.waitForURL(/\/ecoles\/\?/), appuyer(p.locator('[data-retour]:not([hidden])'))]);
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
    // Deux écoles au même point se présentent ensemble.
    await p.locator('[data-apercu] h3').first().waitFor();
    assert.equal(criteres(p).ecole, premier);
    assert.ok(await p.locator('#site-' + premier + '.est-choisie').count());
    assert.match(await p.locator('[data-vers-liste]').getAttribute('href'), new RegExp('ecole=' + premier + '.*#site-' + premier));
    // Au centre de la carte, ou plus haut quand l’aperçu l’y recouvrirait.
    const [apercu, fond] = await Promise.all(['[data-apercu]', '[data-fond]'].map((bloc) => p.locator(bloc).boundingBox()));
    const bas = fond.y + fond.height;
    const hausse = apercu.y < bas && fond.y + fond.height / 2 > apercu.y - 30 ? (apercu.y - bas) / 2 : 0;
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
    const centre = [cadre.x + cadre.width / 2, cadre.y + cadre.height / 2 + hausse];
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

  for (const cache of [true, false]) {
    epreuve(appareil.nom + ' : revenir en arrière ne laisse aucun critère caché' + (cache ? ', même gardée en mémoire' : ''), async () => {
      const base = cache ? sansNoStore : site;
      const p = await ouvrir(appareil.largeur, '/ecoles/', { ...appareil.options, base, avant: (contexte) => contexte.addInitScript(() => {
        window.addEventListener('pageshow', (event) => { if (event.persisted) sessionStorage.setItem('gardee', '1'); });
      }) });
      const saisir = async (champs) => {
        if (appareil.doigt) await appuyer(p.locator('.an-resume'));
        for (const [id, valeur] of Object.entries(champs)) await p.locator('#' + id).fill(valeur);
        await Promise.all([p.waitForEvent('load'), p.keyboard.press('Enter')]);
        await concorde(p);
      };
      const revenir = async (sens = 'goBack') => {
        await p[sens]();
        await p.waitForTimeout(400);
        await concorde(p);
      };
      const cocher = async (...choix) => {
        if (appareil.doigt) await appuyer(p.locator('.ouvrir-filtres'));
        for (const [nom, rang] of choix) await p.locator('.filtres input[name=' + nom + ']').nth(rang).check();
        await Promise.all([p.waitForEvent('load'), appuyer(p.locator('.filtres-pied button'))]);
        await concorde(p);
      };
      const tous = await total(p);

      // Le mot, puis « Précédent », puis un filtre seul.
      await saisir({ q: quoi });
      assert.ok(await total(p) < tous);
      await revenir();
      assert.equal(await total(p), tous);
      await cocher(['type', 0]);
      const prives = await total(p);
      assert.deepEqual(criteres(p), { type: 'privee' });
      const direct = await p.context().newPage();
      await direct.goto(site + '/ecoles/?type=privee');
      assert.equal(prives, await total(direct));
      await direct.close();

      // Plusieurs choix d’un même filtre, retour, puis avance.
      await cocher(['niveau', 1], ['niveau', 2]);
      assert.match(criteres(p).niveau, /^\w,\w$/);
      await revenir();
      assert.equal(criteres(p).niveau, undefined);
      await revenir('goForward');
      assert.match(criteres(p).niveau, /^\w,\w$/);

      // Le lieu, puis l’effacement d’un champ : chaque page retrouve le sien.
      await p.goto(base + '/ecoles/');
      await saisir({ ou: lieu });
      await revenir();
      await saisir({ q: quoi, ou: lieu });
      await saisir({ q: '' });
      assert.deepEqual(criteres(p), { ou: lieu });
      await revenir();
      assert.deepEqual(criteres(p), { q: quoi, ou: lieu });
      if (cache) assert.ok(await p.evaluate(() => sessionStorage.getItem('gardee')), 'Le navigateur a gardé au moins une page');
      await fermer(p);
    });
  }

  epreuve(appareil.nom + ' : un seul rayon, de la pastille aux liens, au compte et au retour de fiche', async () => {
    const p = await ouvrir(appareil.largeur, '/ecoles/?tri=proches&rayon=1000', { ...appareil.options, permissions: ['geolocation'], geolocation: ici });
    const resultats = await total(p);
    const verifier = async (rayon) => {
      const lu = await p.evaluate(() => {
        const visibles = (motif) => [...document.querySelectorAll(motif)].filter((e) => e.checkVisibility());
        const liens = [...document.querySelectorAll('.annuaire a[href]')].filter((a) => a.pathname === '/ecoles/' && !a.getAttribute('href').startsWith('#'));
        const du = (adresse) => new URL(adresse).searchParams.get('rayon');
        const enlever = /Retirer Distance|^\s*Effacer( les filtres)?\s*$/;
        return {
          adresse: du(location.href), origine: du(document.querySelector('[data-origine]').dataset.origine), panneau: document.querySelector('#rayon').value || null,
          pastilles: visibles('.criteres-actifs a').map((a) => a.textContent).filter((t) => t.includes('Distance')),
          bouton: document.querySelector('[data-choix-rayon][aria-pressed=true]')?.dataset.choixRayon,
          suivent: [...new Set(liens.filter((a) => !enlever.test(a.textContent)).map((a) => du(a.href)))],
          enlevent: [...new Set(liens.filter((a) => enlever.test(a.textContent)).map((a) => du(a.href)))],
          filtres: document.querySelector('.ouvrir-filtres').textContent.trim(), classes: visibles('[data-proches] [data-resultat]').length,
          titre: document.querySelector('#resultats').textContent.trim(), detail: document.querySelector('[data-distance]').textContent,
          attente: visibles('[data-attente-gps]').length,
        };
      });
      const voulu = rayon ? String(rayon) : null;
      assert.deepEqual([lu.adresse, lu.origine, lu.panneau, lu.suivent, lu.enlevent], [voulu, voulu, voulu, [voulu], [null]]);
      assert.equal(lu.pastilles.length, rayon ? 1 : 0);
      if (rayon) assert.match(lu.pastilles[0], new RegExp('moins de ' + rayon / 1000 + ' km'));
      assert.equal(/\(1\)/.test(lu.filtres), Boolean(rayon));
      return lu;
    };
    const localiser = async () => {
      await p.locator('[data-gps]').click();
      await p.locator('[data-rayons]').waitFor();
    };
    const choisir = async (rayon, attendus) => {
      await appuyer(p.locator('[data-choix-rayon="' + rayon + '"]'));
      return classer(rayon, attendus);
    };
    // Le compte dit ce qui est classé, et le détail pourquoi le reste ne l’est pas.
    const classer = async (rayon, attendus) => {
      const lu = await verifier(rayon);
      assert.equal(lu.classes, attendus);
      assert.equal(parseInt(lu.titre, 10), attendus);
      assert.equal(lu.bouton, String(rayon));
      const [loin, sansPoint] = [/(\d+) plus loin/, /(\d+) sans point/].map((motif) => parseInt(lu.detail.match(motif)?.[1] ?? 0, 10));
      assert.equal(attendus + loin + sansPoint, resultats, lu.detail);
      assert.match(lu.detail, new RegExp('\\b' + resultats + ' résultats'));
      assert.equal(lu.attente, 0);
    };
    await verifier(1000);
    await localiser();
    await appuyer(p.locator('[data-choix-rayon="10000"]'));
    await verifier(10000);
    // Un seul bouton se lit comme choisi, sans qu’on le survole.
    await p.mouse.move(0, 0);
    await p.waitForTimeout(300);
    const fonds = await p.locator('[data-choix-rayon]').evaluateAll((boutons) => boutons.map((bouton) => getComputedStyle(bouton).backgroundColor));
    assert.equal(new Set(fonds.slice(0, 3)).size, 1);
    assert.notEqual(fonds[3], fonds[0], 'La distance choisie se voit');
    await classer(10000, aPortee(10000));
    assert.ok(aPortee(10000) > 0);
    assert.equal(aPortee(1000), 0, 'Aucune école à moins de 1 km de ce point');
    await choisir(1000, 0);
    await choisir(10000, aPortee(10000));
    assert.equal(await deborde(p), 0);

    // La fiche d’une école classée, puis le retour : même rayon, bonne ligne.
    const ligne = p.locator('[data-proches] [data-resultat]').last();
    const numero = await ligne.getAttribute('data-resultat');
    await Promise.all([p.waitForURL((u) => u.pathname !== '/ecoles/'), appuyer(ligne.locator('h3 a'))]);
    await Promise.all([p.waitForURL(/\/ecoles\/\?/), appuyer(p.locator('[data-retour]:not([hidden])'))]);
    assert.ok(await aLEcran(p.locator('#site-' + numero)), 'Le retour mène à la ligne, même sur une autre page');
    assert.equal(criteres(p).rayon, '10000');
    // La position n’a pas suivi : la page le dit, garde le rayon et montre tout.
    assert.equal((await verifier(10000)).attente, 1);
    assert.equal(await total(p), resultats);

    // Carte, puis liste : le rayon suit, la position se redemande.
    await Promise.all([p.waitForURL(/vue=carte/), appuyer(p.locator('[data-vers-carte]'))]);
    await cartePrete(p);
    assert.equal((await verifier(10000)).attente, 1);
    await localiser();
    await classer(10000, aPortee(10000));
    await choisir(3000, aPortee(3000));
    await Promise.all([p.waitForNavigation(), appuyer(p.locator('[data-vers-liste]'))]);
    await verifier(3000);
    await localiser();
    await choisir(0, aPortee(Infinity));

    // Effacer la position, puis la refuser : tout revient, le rayon choisi reste seul.
    await choisir(1000, 0);
    await appuyer(p.locator('[data-oublier]'));
    assert.equal((await verifier(1000)).attente, 1);
    assert.equal(await total(p), resultats);
    assert.ok(await p.locator('[data-liste]').isVisible());
    await p.context().clearPermissions();
    await p.locator('[data-gps]').click();
    await p.locator('[data-distance]').filter({ hasText: 'refusée' }).waitFor();
    assert.equal((await verifier(1000)).attente, 1);
    assert.equal(await total(p), resultats);

    // Ni l’adresse, ni le réseau, ni un stockage ne connaissent la position.
    const secret = new RegExp([ici.latitude, ici.longitude].map((n) => String(n).split('.')[1].slice(0, 5)).join('|'));
    assert.equal(p.demandes.some((d) => secret.test(d)), false);
    assert.doesNotMatch(p.url() + await p.evaluate(() => JSON.stringify([{ ...sessionStorage }, { ...localStorage }, history.state, document.cookie])), secret);
    await fermer(p);
  });

  epreuve(appareil.nom + ' : une école sans point garde son retour, depuis le volet ou depuis sa ligne', async (sans) => {
    // De préférence une école qui n’est pas à la première page de la liste.
    const essais = await Promise.all([{ type: 'privee', tri: 'nom' }, { ou: lieu, tri: 'nom' }].map(async (choix) => ({ choix, ...await positions(new URLSearchParams(choix)) })));
    const possibles = essais.filter((e) => e.horsCarte.length && e.features.length);
    if (!possibles.length) return 'il faut des écoles avec et sans point';
    const { choix, horsCarte } = possibles.find((e) => e.horsCarte.at(-1).page > 1) ?? possibles[0];
    const filtres = { ...choix, vue: 'carte' };
    const carte = '/ecoles/?' + new URLSearchParams(filtres);
    const site_ = horsCarte.at(-1);
    if (site_.page < 2) sans('autre page');
    const versLaFiche = async (page, lien) => {
      await lien.scrollIntoViewIfNeeded();
      await Promise.all([page.waitForURL((u) => u.pathname !== '/ecoles/'), appuyer(lien)]);
    };
    const volet = async (page, numero) => {
      await page.locator('[data-hors-carte]').waitFor();
      await appuyer(page.locator('[data-hors-carte] summary'));
      await versLaFiche(page, page.locator('[data-hors-carte-liste] a[href*="-' + numero + '/"]'));
    };
    const revenue = async (page, numero, voulus) => {
      await cartePrete(page);
      const { ecole, page: rang, ...lus } = criteres(page);
      assert.deepEqual([lus, ecole], [voulus, String(numero)]);
      const ligne = page.locator('[data-liste] #site-' + numero);
      await page.waitForTimeout(500);
      assert.ok(await aLEcran(ligne), 'La ligne de l’école est à l’écran');
      assert.equal(await ligne.evaluate((e) => e.matches(':target')), true);
      assert.equal(await page.locator('[data-apercu] h3, .est-choisie').count(), 0, 'Aucune épingle inventée');
      assert.match(await page.locator('[data-apercu]').innerText(), /pas (encore )?de point/);
      return rang;
    };
    const p = await ouvrir(appareil.largeur, carte, appareil.options);
    await cartePrete(p);
    await volet(p, site_.id);
    assert.equal((await p.locator('[data-retour]:not([hidden])').innerText()).replace(/\s+/g, ' '), 'Retour à la carte');
    await Promise.all([p.waitForURL(/\/ecoles\/\?/), appuyer(p.locator('[data-retour]:not([hidden])'))]);
    assert.equal(await revenue(p, site_.id, filtres), site_.page > 1 ? String(site_.page) : undefined);
    // La ligne ordinaire, puis « Précédent » du navigateur. Les positions tardent : la page change encore de hauteur après s’être ouverte.
    await p.route('**/carte/ecoles.geojson*', async (route) => {
      await new Promise((suite) => setTimeout(suite, 1200));
      await route.continue();
    });
    await versLaFiche(p, p.locator('#site-' + site_.id + ' h3 a'));
    await p.goBack();
    await revenue(p, site_.id, filtres);

    // La même fiche depuis une autre recherche : chaque visite garde la sienne.
    await p.goto(site + '/ecoles/?tri=nom&vue=carte');
    await cartePrete(p);
    await volet(p, site_.id);
    assert.match(await p.locator('[data-retour]:not([hidden])').getAttribute('href'), /tri=nom/);
    assert.doesNotMatch(await p.locator('[data-retour]:not([hidden])').getAttribute('href'), /type=|ou=/);
    await p.goto(site + '/ecoles/?type=privee');
    await versLaFiche(p, p.locator('[data-liste] h3 a').first());
    const premiere = await p.locator('[data-retour]:not([hidden])').getAttribute('href');
    const fiche = p.url();
    await p.goto(site + '/ecoles/?q=' + encodeURIComponent(await p.locator('h1').innerText()));
    await versLaFiche(p, p.locator('[data-liste] h3 a[href="' + fiche + '"], [data-liste] h3 a[href="' + new URL(fiche).pathname + '"]').first());
    assert.match(await p.locator('[data-retour]:not([hidden])').getAttribute('href'), /q=/);
    await p.goBack();
    await p.goBack();
    await p.waitForFunction(() => document.querySelector('[data-retour]:not([hidden])'));
    assert.equal(await p.locator('[data-retour]:not([hidden])').getAttribute('href'), premiere, 'La première visite garde son retour');
    await fermer(p);

    // Stockage refusé : le fil d’Ariane et « Précédent » suffisent.
    const refus = await ouvrir(appareil.largeur, carte, { ...appareil.options, avant: (contexte) => contexte.addInitScript(() => {
      Object.defineProperty(window, 'sessionStorage', { get() { throw new Error('refusé'); } });
    }) });
    await cartePrete(refus);
    await volet(refus, site_.id);
    assert.ok(await refus.locator('[data-retour]').isHidden(), 'Aucun retour promis sans origine');
    assert.equal(await refus.locator('.chemin a').first().getAttribute('href'), '/ecoles/');
    await refus.goBack();
    await revenue(refus, site_.id, filtres);
    await fermer(refus);
  });
}

epreuve('Une école d’une autre page : « Voir dans la liste » mène à sa ligne', async () => {
  if (!deuxPages) return 'une seule page de résultats';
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
relais.close();
console.log([reussies + ' réussies, dont ' + partielles.length + ' en partie', ignorees.length + ' ignorées', echecs.length + ' en échec'].join(' · '));
assert.deepEqual(echecs, []);
