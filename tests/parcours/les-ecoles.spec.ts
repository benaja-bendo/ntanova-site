// Lot 4 bis (16/11/2026) : « Les écoles », une page, deux vues (planches « Les écoles » de la version 46). Sur le catalogue
// fictif : 9 écoles publiées (7 à Pointe-Noire, 1 à Brazzaville, 1 dans le Niari), dont 5 vues sur place et situées.
import { expect, test, type Locator, type Page } from '@playwright/test';

const cartes = (page: Page) => page.locator('[data-cartes] > li');
const option = (page: Page, groupe: string, valeur: string) =>
  page.locator(`[data-filtres-corps] [data-groupe="${groupe}"][data-valeur="${valeur}"]`);

test.describe('la liste', () => {
  test('construite : les écoles déjà là, la première au premier écran du téléphone, sans JavaScript', async ({
    browser,
    baseURL,
  }) => {
    const contexte = await browser.newContext({
      javaScriptEnabled: false,
      baseURL: baseURL ?? '',
      viewport: { width: 360, height: 740 },
    });
    const page = await contexte.newPage();
    await page.goto('/ecoles/');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Les écoles');
    await expect(cartes(page)).toHaveCount(9);
    const premiere = await cartes(page).first().boundingBox();
    expect(premiere!.y).toBeLessThan(740);
    // Les vues sur place d'abord, la plus récente en tête ; les ajoutées par NTanova à la fin.
    await expect(cartes(page).first()).toContainText('Vue sur place');
    await expect(cartes(page).last()).toContainText('Ajoutée par NTanova');
    // Chaque carte est un seul lien vers sa fiche.
    for (const c of await cartes(page).all()) await expect(c.getByRole('link')).toHaveCount(1);
    await contexte.close();
  });

  // Ticket 238 (28/11) : « Compris » laissait une ligne repliée à chaque visite. Le guide part de la page, « Aide » le rouvre,
  // et le navigateur s'en souvient d'une visite à l'autre.
  test('« Comment chercher » : ouvert à la première visite, « Compris » le retire, « Aide » le rouvre', async ({
    page,
  }) => {
    await page.goto('/ecoles/');
    const guide = page.locator('[data-guide]');
    const aide = page.getByRole('button', { name: 'Aide', exact: true });
    await expect(guide).toBeVisible();
    await expect(guide.getByRole('link', { name: /sur la carte/ })).toBeVisible();
    await expect(aide).toBeHidden();

    await guide.locator('summary').click();
    await expect(guide).toBeHidden();
    await expect(aide).toBeVisible();
    await expect(aide).toBeFocused();

    await page.reload();
    await expect(guide).toBeHidden();
    await expect(aide).toBeVisible();
    // Retiré au chargement, le guide ne vole pas le focus.
    await expect(aide).not.toBeFocused();

    await aide.click();
    await expect(guide).toBeVisible();
    await expect(guide.getByRole('link', { name: /sur la carte/ })).toBeVisible();
    await expect(aide).toBeHidden();
  });

  test('un choix filtre, compte, se lit dans l’adresse ; le lien partagé rouvre la même liste', async ({
    page,
  }) => {
    await page.goto('/ecoles/');
    await page.locator('[data-puces] [data-groupe="ville"][data-valeur="pointe-noire"]').click();
    await expect(page).toHaveURL(/\/ecoles\/\?ville=pointe-noire$/);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Les écoles à Pointe-Noire');
    await expect(cartes(page)).toHaveCount(7);
    await expect(page.locator('[data-sous-titre]')).toContainText('7 écoles');
    // Les compteurs suivent : sous Pointe-Noire, un arrondissement paraît, avec son nombre.
    await page.locator('[data-ouvrir-filtres]').click();
    await expect(
      page.locator('[data-filtres-corps] [data-groupe="arrondissement"]').first(),
    ).toBeVisible();
    await expect(page.locator('[data-nombre-filtres]').first()).toHaveText('1');
    await option(page, 'niveau', 'P').click();
    await expect(page).toHaveURL(/ville=pointe-noire&niveau=P/);
    const nombre = await cartes(page).count();
    await expect(page.locator('[data-voir]')).toHaveText(new RegExp(`^Voir ${nombre} école`));
    await page.locator('[data-voir]').click();
    // Le même lien, ouvert ailleurs : la même liste.
    const adresse = page.url();
    await page.goto(adresse);
    await expect(cartes(page)).toHaveCount(nombre);
  });

  test('une option cochée qui tombe à 0 reste, grisée ; une option à 0 non cochée disparaît', async ({
    page,
  }) => {
    await page.goto('/ecoles/?ville=brazzaville&niveau=S');
    await page.locator('[data-ouvrir-filtres]').click();
    const superieur = option(page, 'niveau', 'S');
    await expect(superieur).toHaveAttribute('aria-pressed', 'true');
    await expect(superieur).toHaveClass(/filtre-vide/);
    await expect(superieur).toContainText('(0)');
    await expect(
      page.locator('[data-filtres-corps] .filtre-option:not([aria-pressed="true"])'),
    ).not.toContainText(['(0)']);
  });

  test('un résultat vide propose toujours une sortie, avec ce qu’elle débloque', async ({
    page,
  }) => {
    await page.goto('/ecoles/?q=zzzz');
    const vide = page.locator('[data-vide]');
    await expect(vide).toBeVisible();
    await expect(cartes(page)).toHaveCount(0);
    const sortie = vide.getByRole('button', { name: /Retirer « zzzz » · 9 écoles/ });
    await sortie.click();
    await expect(cartes(page)).toHaveCount(9);
    await expect(page).toHaveURL(/\/ecoles\/$/);
  });

  test('la recherche trouve le sigle et le repère ; « Effacer tout » rend la liste entière', async ({
    page,
  }) => {
    await page.goto('/ecoles/');
    await page.getByRole('searchbox', { name: 'Chercher une école' }).fill('gse');
    await expect(cartes(page)).toHaveCount(1);
    await expect(cartes(page).first()).toContainText('[Groupe scolaire Exemple]');
    await page.getByRole('searchbox', { name: 'Chercher une école' }).fill('marché');
    await expect(cartes(page)).toHaveCount(1);
    await page.locator('[data-ouvrir-filtres]').click();
    await page.locator('.filtres-pied [data-effacer]').click();
    await expect(page.locator('[data-nombre-filtres]').first()).toBeHidden();
  });

  test('« Autour de moi » refusé : la liste reste, le message dit quoi faire', async ({ page }) => {
    await page.goto('/ecoles/');
    await page.locator('[data-puces] [data-rayon="3000"]').click();
    await expect(page.locator('[data-message]')).toContainText('Position refusée');
    await expect(cartes(page)).toHaveCount(9);
  });

  test.describe('position donnée', () => {
    test.use({
      geolocation: { latitude: -4.79105, longitude: 11.925 },
      permissions: ['geolocation'],
    });
    test('« Autour de moi » : 3 km, la plus proche d’abord, les rayons comptés', async ({
      page,
    }) => {
      await page.goto('/ecoles/');
      await page.locator('[data-puces] [data-rayon="3000"]').click();
      await expect(page).toHaveURL(/rayon=3000&tri=proches/);
      await expect(cartes(page).first()).toContainText(/ · \d+ m/);
      await page.locator('[data-ouvrir-filtres]').click();
      await expect(page.locator('[data-filtres-corps] [data-rayon="10000"]')).toContainText(
        /\(\d+\)/,
      );
      // La position ne quitte jamais le téléphone : ni dans l'adresse, ni gardée dans le navigateur.
      expect(page.url()).not.toMatch(/-4\.79|11\.92/);
      const garde = await page.evaluate(() =>
        JSON.stringify({ ...localStorage, ...sessionStorage }),
      );
      expect(garde).not.toMatch(/-4\.79|11\.92/);
    });
  });
});

test('une coupure de réseau : le message le dit, et le geste suivant relit le fichier', async ({
  page,
}) => {
  await page.goto('/ecoles/');
  await page.route('**/recherche.json', (r) => r.abort());
  await page.locator('[data-puces] [data-groupe="ville"][data-valeur="pointe-noire"]').click();
  await expect(page.locator('[data-message]')).toContainText('vérifiez la connexion');
  await expect(cartes(page)).toHaveCount(9);
  await page.unroute('**/recherche.json');
  await page.locator('[data-puces] [data-groupe="ville"][data-valeur="pointe-noire"]').click();
  await expect(cartes(page)).toHaveCount(7);
  await expect(page.locator('[data-message]')).toHaveText('');
});

// Ticket 316 : dans la publication ciblée, la page vient de la base à chaque visite. Le site des parcours est construit ; le repère
// et le bouton que le Worker ajoute sont posés ici, et le script de la page fait le reste.
test.describe('la page calculée à la visite', () => {
  const echec = { status: 503, body: 'Fiche momentanément indisponible' };
  const reessayer = (page: Page) => page.getByRole('button', { name: 'Réessayer' });
  const message = (page: Page) => page.locator('[data-message]');
  async function ouvrir(page: Page, adresse = '/ecoles/', bouton = false) {
    await page.route(/\/ecoles\/(\?.*)?$/, async (route) => {
      const reponse = await route.fetch();
      const html = (await reponse.text())
        .replace(' data-liste', ' data-liste data-a-la-visite')
        .replace(
          /(data-message[^>]*><\/p>)/,
          '$1<button type="button" class="bouton bouton-secondaire liste-reessayer" data-reessayer hidden>Réessayer</button>',
        );
      await route.fulfill({ response: reponse, body: html });
    });
    await page.goto(adresse);
    await expect(page.locator('[data-liste][data-pret][data-a-la-visite]')).toBeVisible();
    await expect(page.locator('[data-reessayer]')).toBeVisible({ visible: bouton });
  }

  test('un choix sans réponse : aucune ancienne carte ni compte, le message le dit, « Réessayer » refait le choix', async ({
    page,
  }) => {
    await ouvrir(page);
    await page.route('**/recherche.json', (r) => r.fulfill(echec));
    const ville = page.locator('[data-puces] [data-groupe="ville"][data-valeur="pointe-noire"]');
    await ville.click();
    await expect(page.getByRole('status')).toContainText('ne se met pas à jour');
    await expect(cartes(page)).toHaveCount(0);
    await expect(page.locator('[data-sous-titre]')).toHaveText('');
    await expect(page.locator('[data-puces] .filtre-nombre').first()).toBeHidden();
    // Toujours en panne : rien ne revient.
    await reessayer(page).click();
    await expect(message(page)).toContainText('ne se met pas à jour');
    await expect(cartes(page)).toHaveCount(0);
    await page.unroute('**/recherche.json');
    await reessayer(page).click();
    await expect(cartes(page)).toHaveCount(7);
    await expect(ville).toHaveAttribute('aria-pressed', 'true');
    await expect(message(page)).toHaveText('');
    await expect(reessayer(page)).toBeHidden();
    await expect(page.getByRole('heading', { level: 1 })).toBeFocused();
  });

  test('le premier toucher : une école partie depuis l’ouverture quitte la liste, sans rien choisir', async ({
    page,
  }) => {
    await ouvrir(page);
    const partie = await cartes(page).first().getByRole('link').getAttribute('href');
    await page.route('**/recherche.json', async (route) => {
      const reponse = await route.fetch();
      const lignes = (await reponse.json()) as { u: string }[];
      await route.fulfill({ response: reponse, json: lignes.filter((l) => l.u !== partie) });
    });
    await page.getByRole('heading', { level: 1 }).click();
    await expect(cartes(page)).toHaveCount(8);
    await expect(cartes(page).locator(`a[href="${partie}"]`)).toHaveCount(0);
    await expect(page.locator('[data-sous-titre]')).toContainText('8 écoles');
  });

  test('le premier toucher en panne : refus, plus de cartes ; réseau coupé, des cartes datées de l’ouverture', async ({
    page,
  }) => {
    await ouvrir(page);
    await page.route('**/recherche.json', (r) => r.abort());
    await page.getByRole('heading', { level: 1 }).click();
    await expect(message(page)).toContainText('celles de l’ouverture de la page');
    await expect(cartes(page)).toHaveCount(9);
    await expect(reessayer(page)).toBeVisible();
    await page.unroute('**/recherche.json');
    await page.route('**/recherche.json', (r) => r.fulfill(echec));
    await page.locator('[data-sous-titre]').click();
    await expect(cartes(page)).toHaveCount(0);
    await page.unroute('**/recherche.json');
    await reessayer(page).click();
    await expect(cartes(page)).toHaveCount(9);
  });

  test('au clavier : le focus suit l’école sur laquelle il est, et revient au titre si elle est partie', async ({
    page,
  }) => {
    // L'école retirée : une autre que celle du focus, puis celle du focus.
    for (const partie of [0, 1]) {
      await ouvrir(page);
      const liens = cartes(page).getByRole('link');
      const retiree = await liens.nth(partie).getAttribute('href');
      const suivie = await liens.nth(1).getAttribute('href');
      await page.route('**/recherche.json', async (route) => {
        const reponse = await route.fetch();
        const lignes = (await reponse.json()) as { u: string }[];
        await route.fulfill({ response: reponse, json: lignes.filter((l) => l.u !== retiree) });
      });
      await liens.nth(1).focus();
      await expect(cartes(page)).toHaveCount(8);
      await expect(
        partie === 0
          ? page.locator(`[data-cartes] a[href="${suivie}"]`)
          : page.getByRole('heading', { level: 1 }),
      ).toBeFocused();
      await page.unroute('**/recherche.json');
    }
  });

  type Images = { u: string; vc?: string; vl?: string; lg?: string };
  /** La recherche répond avec les images d'une école changées ; rien d'autre ne bouge. */
  const changerLImage = (page: Page, u: string, changer: (l: Images, toutes: Images[]) => void) =>
    page.route('**/recherche.json', async (route) => {
      const reponse = await route.fetch();
      const lignes = (await reponse.json()) as Images[];
      changer(
        lignes.find((l) => l.u.includes(u))!,
        lignes,
      );
      await route.fulfill({ response: reponse, json: lignes });
    });
  /** Ce que la carte montre vraiment : le fichier choisi pour cette largeur, chargé, et tout ce qu'elle nomme. */
  const imageMontree = (carte: Locator) =>
    carte.evaluate((a) => {
      const i = a.querySelector('img');
      return {
        montree: i?.complete && i.naturalWidth > 0 ? new URL(i.currentSrc).pathname : null,
        nommees: [...a.innerHTML.matchAll(/\/(?:medias|photos)\/[^"]+/g)].map((m) => m[0]),
      };
    });
  const COUVERTE = 'groupe-scolaire-exemple-158427';
  const AUTRE = 'groupe-scolaire-exemple-904316';

  test('le premier toucher : une couverture retirée seule quitte la carte, à toutes les largeurs ; les autres cartes restent', async ({
    page,
  }) => {
    await ouvrir(page);
    const carte = page.locator(`[data-cartes] a[href*="${COUVERTE}"]`);
    await carte.scrollIntoViewIfNeeded();
    const avant = (await imageMontree(carte)).nommees;
    expect(avant).toHaveLength(2);
    const autres = cartes(page).filter({ hasNot: page.locator(`[href*="${COUVERTE}"]`) });
    const temoins = await autres.evaluateAll((l) => l.map((x) => x.innerHTML));
    // Sa photo d'enseigne prend la place de la couverture.
    let neuves: string[] = [];
    await changerLImage(page, COUVERTE, (l, toutes) => {
      const { vc, vl } = toutes.find((x) => x.u.includes(AUTRE))!;
      Object.assign(l, { vc, vl });
      neuves = [vl!, vc!];
    });
    await page.getByRole('heading', { level: 1 }).click();
    await expect.poll(async () => (await imageMontree(carte)).nommees).not.toEqual(avant);
    expect((await imageMontree(carte)).nommees).toEqual(neuves);
    expect(await autres.evaluateAll((l) => l.map((x) => x.innerHTML))).toEqual(temoins);
    for (const largeur of [360, 1280, 360]) {
      await page.setViewportSize({ width: largeur, height: 740 });
      await carte.scrollIntoViewIfNeeded();
      await expect
        .poll(async () => (await imageMontree(carte)).montree, { message: `${largeur} px` })
        .toBe(neuves[largeur === 360 ? 1 : 0]);
    }
  });

  test('le premier geste : sans couverture, le logo ; sans logo, le dessin ; au clavier, le focus reste sur l’école', async ({
    page,
  }) => {
    for (const [sans, reste] of [
      [['vc', 'vl'], /\/medias\/[^/]+-logo\.webp$/],
      [['vc', 'vl', 'lg'], null],
    ] as const) {
      await ouvrir(page);
      const carte = page.locator(`[data-cartes] a[href*="${COUVERTE}"]`);
      await changerLImage(page, COUVERTE, (l) => sans.forEach((k) => delete l[k]));
      await carte.focus();
      await expect(carte.locator('picture')).toHaveCount(0);
      await expect(carte).toBeFocused();
      if (reste) {
        await carte.scrollIntoViewIfNeeded();
        await expect.poll(async () => (await imageMontree(carte)).montree).toMatch(reste);
      } else {
        expect((await imageMontree(carte)).nommees).toEqual([]);
        await expect(carte.locator('.rond-dessin')).toHaveCount(1);
      }
      await page.unroute('**/recherche.json');
    }
  });

  test('le premier toucher, rien de changé : les cartes ne sont pas redessinées, aucune image n’est redemandée', async ({
    page,
  }) => {
    await ouvrir(page);
    const premiere = await cartes(page).first().elementHandle();
    const images: string[] = [];
    page.on('request', (r) => r.resourceType() === 'image' && images.push(r.url()));
    const lue = page.waitForResponse('**/recherche.json');
    await page.locator('[data-sous-titre]').click();
    await lue;
    await page.waitForTimeout(700); // le doigt levé, puis 400 ms : la liste se redessinerait alors
    expect(await premiere!.evaluate((x) => x.isConnected)).toBe(true);
    expect(images).toEqual([]);
  });

  test('après un échec : coupure, refus ou choix, « Réessayer » ne remet jamais une image retirée', async ({
    page,
  }) => {
    const carte = page.locator(`[data-cartes] a[href*="${COUVERTE}"]`);
    for (const cas of ['coupure', 'refus', 'choix'] as const) {
      await ouvrir(page);
      const { nommees } = await imageMontree(carte);
      await page.route('**/recherche.json', (r) =>
        cas === 'refus' ? r.fulfill(echec) : r.abort(),
      );
      if (cas === 'choix')
        await page
          .locator('[data-puces] [data-groupe="ville"][data-valeur="pointe-noire"]')
          .click();
      else await page.getByRole('heading', { level: 1 }).click();
      await expect(reessayer(page), cas).toBeVisible();
      // Seule une coupure sans choix garde les cartes, datées de l'ouverture.
      await expect(cartes(page), cas).toHaveCount(cas === 'coupure' ? 9 : 0);
      await page.unroute('**/recherche.json');
      await changerLImage(page, COUVERTE, (l) => (delete l.vc, delete l.vl));
      await reessayer(page).click();
      await expect(reessayer(page), cas).toBeHidden();
      await expect(carte, cas).toHaveCount(1);
      for (const image of nommees)
        expect(await page.locator('[data-liste]').innerHTML(), cas).not.toContain(image);
      await page.unroute('**/recherche.json');
    }
  });

  test('une réponse coupée en route n’est pas une absence de réponse : les cartes de l’ouverture partent', async ({
    page,
  }) => {
    await page.addInitScript(() => {
      Response.prototype.json = () => Promise.reject(new TypeError('connexion perdue'));
    });
    await ouvrir(page);
    await page.getByRole('heading', { level: 1 }).click();
    await expect(reessayer(page)).toBeVisible();
    await expect(message(page)).not.toContainText('ouverture de la page');
    await expect(cartes(page)).toHaveCount(0);
  });

  // Revue de la PR 321 : deux appuis annulaient le choix ; arriver sur le bouton au clavier le faisait disparaître, focus perdu.
  const ville = (page: Page) =>
    page.locator('[data-puces] [data-groupe="ville"][data-valeur="pointe-noire"]');
  const titre = (page: Page) => page.locator('h1[data-titre]');
  /** La recherche revient, mais attend `repondre` : le temps d'un second geste. */
  async function repriseLente(page: Page) {
    const suivi = { demandes: 0, repondre: () => {} };
    const attente = new Promise<void>((r) => (suivi.repondre = r));
    await page.unroute('**/recherche.json');
    await page.route('**/recherche.json', async (route) => {
      suivi.demandes += 1;
      await attente;
      await route.continue();
    });
    return suivi;
  }

  test('« Réessayer » touché deux fois : le choix se fait une seule fois, avec ce qui est choisi entre-temps', async ({
    page,
  }) => {
    const niveau = page.locator('[data-puces] [data-groupe="niveau"][data-valeur="P"]');
    for (const cas of ['rien', 'même puce', 'autre puce', 'lecture d’un autre geste'] as const) {
      await ouvrir(page);
      await page.route('**/recherche.json', (r) => r.fulfill(echec));
      await ville(page).click();
      await expect(reessayer(page), cas).toBeVisible();
      const reprise = await repriseLente(page);
      if (cas === 'lecture d’un autre geste') await titre(page).click();
      await reessayer(page).click();
      if (cas === 'même puce') await ville(page).click();
      if (cas === 'autre puce') await niveau.click();
      await reessayer(page).click();
      reprise.repondre();
      await expect(reessayer(page), cas).toBeHidden();
      await expect(ville(page), cas).toHaveAttribute('aria-pressed', 'true');
      await expect(page, cas).toHaveURL(
        cas === 'autre puce' ? /\?ville=pointe-noire&niveau=P$/ : /\?ville=pointe-noire$/,
      );
      if (cas !== 'autre puce') await expect(cartes(page), cas).toHaveCount(7);
      await expect(titre(page), cas).toBeFocused();
      expect(reprise.demandes, cas).toBe(1);
      await page.unroute('**/recherche.json');
    }
  });

  test('« Réessayer » au clavier : y arriver ne relit rien ; Entrée ou Espace refait le choix ; un nouvel échec garde le focus', async ({
    page,
  }) => {
    for (const touche of ['Enter', 'Space']) {
      await ouvrir(page);
      let refus = 0;
      await page.route('**/recherche.json', (r) => ((refus += 1), r.fulfill(echec)));
      await ville(page).click();
      await expect(reessayer(page)).toBeVisible();
      // Le contrôle d'avant, puis le bouton, par la touche de tabulation.
      await reessayer(page).focus();
      await page.keyboard.press('Shift+Tab');
      await expect(reessayer(page)).not.toBeFocused();
      await page.waitForLoadState('networkidle');
      const avant = refus;
      await page.keyboard.press('Tab');
      await expect(reessayer(page)).toBeFocused();
      await page.waitForTimeout(300);
      expect(refus).toBe(avant);
      // Toujours en panne : le bouton reste, et le focus avec lui.
      await page.keyboard.press(touche);
      await expect.poll(() => refus).toBe(avant + 1);
      await expect(message(page)).toContainText('ne se met pas à jour');
      await expect(reessayer(page)).toBeFocused();
      const reprise = await repriseLente(page);
      await page.waitForTimeout(300);
      expect(reprise.demandes).toBe(0);
      await expect(cartes(page)).toHaveCount(0);
      await page.keyboard.press(touche);
      await page.keyboard.press(touche);
      reprise.repondre();
      await expect(cartes(page)).toHaveCount(7);
      await expect(ville(page)).toHaveAttribute('aria-pressed', 'true');
      await expect(page).toHaveURL(/\?ville=pointe-noire$/);
      await expect(titre(page)).toBeFocused();
      expect(reprise.demandes).toBe(1);
      await page.unroute('**/recherche.json');
    }
  });

  test('« Réessayer » : le focus ne se perd ni quand un autre geste a relu, ni en vue Carte ; « Carte » ne l’éteint pas', async ({
    page,
  }) => {
    await ouvrir(page);
    await page.route('**/recherche.json', (r) => r.fulfill(echec));
    await ville(page).click();
    await expect(reessayer(page)).toBeVisible();
    let reprise = await repriseLente(page);
    await titre(page).click();
    await reessayer(page).focus();
    reprise.repondre();
    await expect(reessayer(page)).toBeHidden();
    await expect(titre(page)).toBeFocused();
    await expect(ville(page)).toHaveAttribute('aria-pressed', 'true');

    for (const vue of ['', '&vue=carte']) {
      await page.unroute('**/recherche.json');
      await page.route('**/recherche.json', (r) => r.fulfill(echec));
      await ouvrir(page, `/ecoles/?ville=pointe-noire${vue}`, true);
      reprise = await repriseLente(page);
      if (!vue) {
        // « Carte » lit pour elle, et réussit : la liste attend encore « Réessayer ».
        reprise.repondre();
        await page.locator('.liste-vue[data-vue="carte"]').click();
        await expect.poll(() => reprise.demandes).toBe(1);
        await page.waitForLoadState('networkidle');
        await expect(reessayer(page)).toBeVisible();
      }
      await reessayer(page).focus();
      await page.keyboard.press('Enter');
      reprise.repondre();
      await expect(reessayer(page)).toBeHidden();
      await expect(cartes(page)).toHaveCount(7);
      await expect(page).toHaveURL(/\?ville=pointe-noire&vue=carte$/);
      await expect(titre(page)).toBeFocused();
      expect(reprise.demandes).toBe(1);
    }
  });

  test('toucher une école l’ouvre, même si la liste change pendant le geste', async ({ page }) => {
    await ouvrir(page);
    const lien = cartes(page).first().getByRole('link');
    const vers = (await lien.getAttribute('href'))!;
    await page.route('**/recherche.json', (r) => r.fulfill({ json: [] }));
    await lien.click({ delay: 300 });
    await page.waitForURL(`**${vers}`);
  });

  test('une adresse avec un choix, ouverte en panne, en liste ou en carte : le message et « Réessayer » se voient', async ({
    page,
  }) => {
    const erreurs: string[] = [];
    page.on('pageerror', (e) => erreurs.push(e.message));
    await page.route('**/recherche.json', (r) => r.fulfill(echec));
    for (const choix of ['?ou=Pointe-Noire', '?ou=Pointe-Noire&vue=carte', '?ecole=482913']) {
      await ouvrir(page, `/ecoles/${choix}`, true);
      await expect(message(page), choix).toContainText('ne se met pas à jour');
      await expect(cartes(page), choix).toHaveCount(0);
    }
    expect(erreurs).toEqual([]);
  });
});

test.describe('les anciennes adresses', () => {
  test('/carte/, /recherche/ et /formations/ renvoient vers « Les écoles », les paramètres suivent', async ({
    request,
  }) => {
    for (const [de, vers] of [
      ['/carte/', '/ecoles/'],
      ['/recherche/?q=lycee', '/ecoles/?q=lycee'],
      ['/formations/', '/ecoles/'],
    ] as const) {
      const r = await request.get(de, { maxRedirects: 0 });
      expect(r.status(), de).toBe(301);
      expect(
        new URL(r.headers()['location']!, 'http://x').pathname +
          new URL(r.headers()['location']!, 'http://x').search,
      ).toBe(vers);
    }
  });

  test('le plan du site n’a plus /carte/ ni de lieu sans fiche', async ({ request }) => {
    const plan = await (await request.get('/sitemap.xml')).text();
    expect(plan).not.toContain('/carte/');
    expect(plan).toContain('/ecoles/');
  });
});
