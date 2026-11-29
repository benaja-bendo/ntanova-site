// Lot 4 bis (16/11/2026) : la vue Carte de « Les écoles » (planches de la version 46), sur le catalogue fictif et la mini-archive
// de tuiles de `aides-carte.ts` : jamais Internet. Le navigateur doit savoir créer un contexte WebGL2.
import { expect, test, type Page } from '@playwright/test';
import { servirLesTuiles } from './aides-carte';

test.use({
  launchOptions: {
    args: ['--use-angle=swiftshader', '--enable-unsafe-swiftshader', '--ignore-gpu-blocklist'],
  },
});

const cartes = (page: Page) => page.locator('[data-cartes] > li');

test.beforeEach(async ({ context }) => {
  await servirLesTuiles(context);
});

test.describe('la vue Carte', () => {
  test('« Carte » garde les filtres, montre les écoles situées, et « Liste » ramène la liste', async ({
    page,
  }) => {
    await page.goto('/ecoles/?ville=pointe-noire');
    await page.locator('.liste-vue[data-vue="carte"]').click();
    await expect(page).toHaveURL(/ville=pointe-noire&vue=carte/);
    const zone = page.locator('[data-zone-carte]');
    await expect(zone).toHaveAttribute('data-etat', 'prete', { timeout: 30_000 });
    await expect(zone).toBeVisible();
    // Refonte publique, lot 1 : l'en-tête du téléphone se réduit à la marque et à « Menu », qui garde les trois entrées.
    const menu = page.locator('summary.menu-bouton');
    if (await menu.isVisible()) {
      await menu.click();
      await expect(
        page.getByRole('navigation', { name: 'Navigation principale' }).getByRole('link'),
      ).toHaveCount(3);
      await menu.click();
    } else
      await expect(
        page.getByRole('navigation', { name: 'Navigation principale' }).getByRole('link'),
      ).toHaveCount(3);
    await page
      .locator('.liste-vue[data-vue="liste"], .liste-retour')
      .filter({ visible: true })
      .first()
      .click();
    await expect(page).toHaveURL(/\/ecoles\/\?ville=pointe-noire$/);
    await expect(cartes(page).first()).toBeVisible();
  });

  test('le lieu de « Où ? » passe de la Liste à la Carte et revient, avec les autres choix (refonte, lot 1)', async ({
    page,
  }) => {
    await page.goto('/ecoles/?ou=loandjili&niveau=P');
    await expect(page.locator('[data-puces] [data-retirer-ou]')).toBeVisible();
    const sousTitre = page.locator('[data-sous-titre]');
    const avant = await sousTitre.innerText();
    await page.locator('.liste-vue[data-vue="carte"]').click();
    await expect(page).toHaveURL(/\?ou=loandjili&niveau=P&vue=carte$/);
    await expect(page.locator('[data-zone-carte]')).toHaveAttribute('data-etat', 'prete', {
      timeout: 30_000,
    });
    await page
      .locator('.liste-vue[data-vue="liste"], .liste-retour')
      .filter({ visible: true })
      .first()
      .click();
    await expect(page).toHaveURL(/\/ecoles\/\?ou=loandjili&niveau=P$/);
    await expect(page.locator('[data-puces] [data-retirer-ou]')).toBeVisible();
    await expect(sousTitre).toHaveText(avant);
    await expect(cartes(page).first()).toBeVisible();
  });

  // Retour d'un relais (26/11/2026) : le nom et le quartier ensemble ne trouvaient rien ; la carte disait « Aucune de ces
  // écoles n'a de position sur la carte », sans aucune sortie, et seule la Liste montrait quoi faire.
  test('une recherche qui ne trouve rien garde ses sorties sur la vue Carte, sans parler de position', async ({
    page,
  }) => {
    await page.goto('/ecoles/?q=gse%20zzzz&vue=carte');
    await expect(page.locator('[data-zone-carte]')).toHaveAttribute('data-etat', 'prete', {
      timeout: 30_000,
    });
    const vide = page.locator('[data-vide]');
    await expect(vide).toBeVisible();
    await expect(page.locator('.zone-carte-aucune')).toBeHidden();
    await vide.getByRole('button', { name: /Chercher « gse » · 1 école/ }).click();
    await expect(page).toHaveURL(/\?q=gse&vue=carte$/);
    await expect(vide).toBeHidden();
  });

  test('/carte/?ecole=… rouvre l’école sur la vue Carte', async ({ page }) => {
    await page.goto('/carte/?ecole=482913');
    await expect(page).toHaveURL(/\/ecoles\//);
    await expect(page.locator('[data-zone-carte]')).toHaveAttribute('data-etat', 'prete', {
      timeout: 30_000,
    });
    await expect(page.locator('[data-liste]')).toHaveAttribute('data-vue-actuelle', 'carte');
  });
});

test('MapLibre ne se télécharge qu’au toucher de « Carte », et la position n’est jamais demandée', async ({
  page,
}) => {
  await page.addInitScript(() => {
    (window as unknown as { demandes: number }).demandes = 0;
    navigator.geolocation.getCurrentPosition = () => {
      (window as unknown as { demandes: number }).demandes++;
    };
  });
  const fichiers: string[] = [];
  page.on('request', (r) => fichiers.push(r.url()));
  await page.goto('/ecoles/');
  await page.locator('[data-puces] [data-groupe="ville"][data-valeur="pointe-noire"]').click();
  expect(fichiers.filter((u) => /maplibre|pmtiles|style\.json/.test(u))).toEqual([]);
  await page.locator('.liste-vue[data-vue="carte"]').click();
  await expect(page.locator('[data-zone-carte]')).toHaveAttribute('data-etat', 'prete', {
    timeout: 30_000,
  });
  expect(fichiers.some((u) => /style\.json/.test(u))).toBe(true);
  expect(await page.evaluate(() => (window as unknown as { demandes: number }).demandes)).toBe(0);
});

test('un fond de carte qui ne répond pas est dit calmement : les écoles restent', async ({
  page,
  context,
}) => {
  await context.unrouteAll();
  await context.route(/pmtiles/, (r) => r.abort());
  await page.goto('/ecoles/?vue=carte');
  const zone = page.locator('[data-zone-carte]');
  await expect(zone).toHaveAttribute('data-fond', 'absent', { timeout: 30_000 });
  await expect(zone).toHaveAttribute('data-etat', 'prete');
  await expect(page.locator('.zone-carte-fond')).toBeVisible();
});

test('sans WebGL2, rien de la carte n’est téléchargé : la carte le dit, la liste reste', async ({
  page,
}) => {
  await page.addInitScript(() => {
    const getContext = HTMLCanvasElement.prototype.getContext;
    HTMLCanvasElement.prototype.getContext = function (this: HTMLCanvasElement, type, ...reste) {
      return type === 'webgl2' ? null : getContext.call(this, type, ...reste);
    } as typeof getContext;
  });
  const fichiers: string[] = [];
  page.on('request', (r) => fichiers.push(r.url()));
  await page.goto('/ecoles/?vue=carte');
  await expect(page.locator('[data-zone-carte]')).toHaveAttribute('data-etat', 'sans-carte');
  await expect(page.locator('.zone-carte-sans')).toBeVisible();
  expect(fichiers.filter((u) => /maplibre|pmtiles|style\.json/.test(u))).toEqual([]);
  await page.locator('.zone-carte-sans').getByRole('link', { name: 'Voir la liste' }).click();
  await expect(cartes(page).first()).toBeVisible();
});

test.describe('au téléphone', () => {
  test.skip(
    ({ viewport }) => (viewport?.width ?? 0) >= 1024,
    'l’aperçu en bas est celui du téléphone',
  );
  test('toucher une école ouvre l’aperçu en bas : Voir la fiche, Y aller', async ({ page }) => {
    await page.goto('/carte/?ecole=482913');
    const apercu = page.locator('[data-apercu]');
    await expect(apercu).toBeVisible({ timeout: 30_000 });
    await expect(apercu).toContainText('[Complexe scolaire Exemple]');
    await expect(apercu.getByRole('link', { name: 'Voir la fiche' })).toHaveAttribute(
      'href',
      '/ecoles/complexe-scolaire-exemple-482913/',
    );
    await expect(apercu.getByRole('link', { name: 'Y aller' })).toHaveAttribute(
      'href',
      /google\.com\/maps/,
    );
    await apercu.getByRole('button', { name: 'Fermer l’aperçu' }).click();
    await expect(apercu).toBeHidden();
  });

  // Ticket 243 (29/11/2026, option C du fondateur) : une seule bascule, « Liste » en bas ; au cadrage proposé, ni ville ni
  // école dessous. Vu en ligne : la pastille « Brazzaville » entière sous le bouton à 360 × 640, un groupe filtré aussi.
  test('une seule bascule, et rien sous « Liste » au cadrage proposé : le pays entier, puis une ville', async ({
    page,
    context,
  }) => {
    // Une école de Pointe-Noire posée plus au sud, au milieu : la sélection est plus haute que large, et son école la plus
    // basse tombait sous le bouton.
    await context.route('**/carte/ecoles.geojson', async (route) => {
      const r = await route.fetch();
      const d = (await r.json()) as { features: { geometry: { coordinates: number[] } }[] };
      for (const f of d.features)
        if (String(f.geometry.coordinates) === '11.94,-4.815')
          f.geometry.coordinates = [11.915, -4.9];
      await route.fulfill({ response: r, json: d });
    });
    await page.goto('/ecoles/?vue=carte');
    await expect(page.locator('[data-zone-carte]')).toHaveAttribute('data-etat', 'prete', {
      timeout: 30_000,
    });
    await expect(page.locator('.liste-vues')).toBeHidden();
    await expect(page.locator('.liste-retour')).toBeVisible();
    const [ouest, sud, est, nord] = (await carteImmobile(page)).boite;
    expect([ouest! <= 11.1, sud! <= -5.1, est! >= 18.7, nord! >= 3.8]).toEqual([
      true,
      true,
      true,
      true,
    ]);
    expect(await dessineSousLeBouton(page)).toEqual([]);
    expect(await dessine(page, 'villes-pastille')).toBe(2);

    const villePN = page.locator('[data-puces] [data-groupe="ville"][data-valeur="pointe-noire"]');
    await villePN.click();
    await expect.poll(async () => (await carteImmobile(page)).zoom).toBeGreaterThan(9);
    expect(await dessine(page, 'ecoles-epingles')).toBeGreaterThan(0);
    expect(await dessineSousLeBouton(page)).toEqual([]);

    // La rangée des puces poussée au bout, un niveau choisi : « Filtres » reste entier à gauche.
    await villePN.click();
    await expect(page.locator('[data-puces] .puce-choisie')).toHaveCount(0);
    await page.locator('.liste-barre').evaluate((e) => (e.scrollLeft = e.scrollWidth));
    await page.locator('[data-puces] [data-groupe="niveau"]').last().click();
    await expect(page.locator('[data-puces] .puce-choisie')).toHaveCount(1);
    expect((await page.locator('[data-ouvrir-filtres]').boundingBox())!.x).toBeGreaterThanOrEqual(
      0,
    );
  });

  test('faire défiler la rangée des puces au premier geste ne la ramène pas au début', async ({
    page,
  }) => {
    await page.goto('/ecoles/');
    const barre = page.locator('.liste-barre');
    await barre.evaluate((e) => (e.scrollLeft = 120));
    // Le premier geste lit le fichier de la recherche et redessine la rangée, pendant que le doigt la fait défiler.
    await page.evaluate(() => {
      (window as unknown as { avant: Element }).avant = document.querySelector('[data-puces] > *')!;
    });
    await barre.dispatchEvent('pointerdown');
    await page.waitForFunction(() => !(window as unknown as { avant: Element }).avant.isConnected);
    expect(await barre.evaluate((e) => e.scrollLeft)).toBe(120);
  });
});

// Ticket 242 (29/11/2026, option C du fondateur) : la carte s'ouvre sans les écoles ni les vignettes de la liste cachée ; elles
// arrivent au premier geste, qui aboutit du premier coup ; un lien qui demande une école, une zone ou un filtre les lit tout
// de suite (les parcours de « /carte/?ecole= », de « Où ? » et de l'aperçu le couvrent).
test.describe('au téléphone, les écoles de la carte au premier geste', () => {
  const demandesDe = (page: Page) => {
    const demandes: string[] = [];
    page.on('request', (r) => demandes.push(new URL(r.url()).pathname));
    return demandes;
  };
  const ecoles = (demandes: string[]) =>
    demandes.filter((u) => u === '/recherche.json' || u === '/carte/ecoles.geojson');

  test('le lien vers la carte ne lit rien des écoles avant un geste ; toucher une ville y va du premier coup', async ({
    page,
  }) => {
    const demandes = demandesDe(page);
    await page.goto('/ecoles/?vue=carte');
    await expect(page.locator('[data-zone-carte]')).toHaveAttribute('data-etat', 'prete', {
      timeout: 30_000,
    });
    await carteImmobile(page);
    expect(ecoles(demandes)).toEqual([]);
    // La liste cachée : seules ses deux premières vignettes partent (chargées d'emblée), aucune `loading="lazy"`.
    expect(
      demandes.filter((u) => /^\/(medias|photos\/vignettes)\//.test(u)).length,
    ).toBeLessThanOrEqual(2);
    expect(await dessine(page, 'villes-pastille')).toBe(2);

    await page.locator('[data-puces] [data-groupe="ville"][data-valeur="pointe-noire"]').click();
    await expect.poll(async () => (await carteImmobile(page)).zoom).toBeGreaterThan(9);
    await expect.poll(() => dessine(page, 'ecoles-epingles')).toBeGreaterThan(0);
    expect(ecoles(demandes).sort()).toEqual(['/carte/ecoles.geojson', '/recherche.json']);
  });

  test('de la liste à « Carte » : rien avant un geste sur la carte ; un zoom lit chaque fichier une fois', async ({
    page,
  }) => {
    await page.goto('/ecoles/');
    const demandes = demandesDe(page);
    await page.locator('.liste-vue[data-vue="carte"]').click();
    await expect(page.locator('[data-zone-carte]')).toHaveAttribute('data-etat', 'prete', {
      timeout: 30_000,
    });
    await carteImmobile(page);
    expect(ecoles(demandes)).toEqual([]);
    await page.getByRole('button', { name: 'Zoomer', exact: true }).click();
    await expect
      .poll(() => ecoles(demandes).sort())
      .toEqual(['/carte/ecoles.geojson', '/recherche.json']);
  });

  test('une attente se dit sur la carte, un échec aussi, et le geste suivant réessaie', async ({
    page,
    context,
  }) => {
    let echouer = true;
    await context.route('**/carte/ecoles.geojson', async (route) => {
      if (echouer) return route.abort();
      await new Promise((r) => setTimeout(r, 1000));
      return route.continue();
    });
    await page.goto('/ecoles/?vue=carte');
    await expect(page.locator('[data-zone-carte]')).toHaveAttribute('data-etat', 'prete', {
      timeout: 30_000,
    });
    const etat = page.locator('[data-ecoles-etat]');
    const zoomer = page.getByRole('button', { name: 'Zoomer', exact: true });
    await zoomer.click();
    await expect(etat).toHaveText(/Les écoles ne se chargent pas/);
    echouer = false;
    await zoomer.click();
    await expect(etat).toHaveText('Chargement des écoles…');
    await expect(etat).toBeHidden();
  });
});

// Ticket 243 : à 320 × 568, l'aperçu d'un nom long dépassait la carte par le haut et sortait ses actions de l'écran.
test.describe('au plus petit téléphone (320 × 568)', () => {
  test.use({ viewport: { width: 320, height: 568 } });

  test('l’aperçu d’un nom long tient dans la carte, actions et croix entières ; « Liste » revient avec la recherche', async ({
    page,
    context,
  }) => {
    const long = (debut: string, n: number) => `${debut} `.repeat(10).slice(0, n).trim();
    const nom = `${long('[Complexe scolaire privé bilingue Exemple Notre-Dame de la Grâce et de la Réussite, annexe de Mpaka', 199)}]`;
    await context.route('**/recherche.json', async (route) => {
      const r = await route.fetch();
      const d = (await r.json()) as { u: string; n: string; r?: string }[];
      for (const x of d)
        if (x.u.endsWith('-482913/')) {
          x.n = nom;
          x.r = long(
            'derrière le marché central, à côté de l’ancienne station-service, deuxième avenue',
            299,
          );
        }
      await route.fulfill({ response: r, json: d });
    });
    await page.goto('/ecoles/?q=exemple&ville=pointe-noire&vue=carte&ecole=482913');
    const apercu = page.locator('[data-apercu]');
    await expect(apercu).toBeVisible({ timeout: 30_000 });
    await expect(apercu).toContainText(nom.slice(0, 40));
    // Le bouton « Liste », que l'aperçu recouvre, se cache.
    await expect(page.locator('.liste-retour')).toBeHidden();
    await carteImmobile(page);
    const zone = (await page.locator('[data-zone-carte]').boundingBox())!;
    const ecran = page.viewportSize()!;
    const dedans = async (
      nomDe: string,
      b: { x: number; y: number; width: number; height: number } | null,
    ) => {
      expect(b, nomDe).not.toBeNull();
      expect([b!.y >= zone.y, b!.y + b!.height <= zone.y + zone.height], nomDe).toEqual([
        true,
        true,
      ]);
      expect([b!.y >= 0, b!.y + b!.height <= ecran.height], nomDe).toEqual([true, true]);
    };
    await dedans('aperçu', await apercu.boundingBox());
    // Le nom se lit en tête : rien n'est caché au-dessus de ce qui défile.
    expect((await apercu.getByText(nom.slice(0, 40)).boundingBox())!.y).toBeGreaterThanOrEqual(
      (await apercu.boundingBox())!.y,
    );
    await dedans(
      'Voir la fiche',
      await apercu.getByRole('link', { name: 'Voir la fiche' }).boundingBox(),
    );
    await dedans('Y aller', await apercu.getByRole('link', { name: 'Y aller' }).boundingBox());
    const croix = apercu.getByRole('button', { name: 'Fermer l’aperçu' });
    await dedans('la croix', await croix.boundingBox());

    await croix.click();
    await expect(apercu).toBeHidden();
    await page.locator('.liste-retour').click();
    await expect(page).toHaveURL(/\/ecoles\/\?q=exemple&ville=pointe-noire$/);
    await expect(page.locator('#liste-q')).toHaveValue('exemple');
    await expect(cartes(page).first()).toBeVisible();
  });
});

// La carte qui suit la personne (17/11/2026, feu vert du fondateur) : le pays entier, un vol vers la ville choisie, et le
// premier clic sur une école de la liste qui fait voler la carte vers elle (option A).
const carteDeLaPage = (page: Page) =>
  page.evaluate(() => {
    const c = (
      window as unknown as {
        ntanovaCarte: {
          getZoom(): number;
          getBounds(): { toArray(): number[][] };
          isMoving(): boolean;
        };
      }
    ).ntanovaCarte;
    return { zoom: c.getZoom(), boite: c.getBounds().toArray().flat(), bouge: c.isMoving() };
  });
const carteImmobile = async (page: Page) => {
  await expect.poll(async () => (await carteDeLaPage(page)).bouge, { timeout: 10_000 }).toBe(false);
  return carteDeLaPage(page);
};

/** Ticket 243 : ce que la carte dessine (villes, groupes, épingles) dans un rectangle de la toile, tout entière sans lui. */
type CarteDessinee = {
  getContainer(): HTMLElement;
  getLayer(id: string): unknown;
  triggerRepaint(): void;
  once(evenement: 'idle', rappel: () => void): void;
  queryRenderedFeatures(
    boite: [[number, number], [number, number]],
    o: { layers: string[] },
  ): { layer: { id: string }; properties: { nom?: string } }[];
};
const dessinee = (page: Page, couches: string[], sousLeBouton: boolean) =>
  page.evaluate(
    async ([couches, sousLeBouton]) => {
      const c = (window as unknown as { ntanovaCarte: CarteDessinee }).ntanovaCarte;
      // Les noms et les épingles se placent après le vol, en fondu : on lit la carte au repos (`idle`).
      await new Promise<void>((r) => {
        c.once('idle', r);
        c.triggerRepaint();
      });
      const toile = c.getContainer().getBoundingClientRect();
      let boite: [[number, number], [number, number]] = [
        [0, 0],
        [toile.width, toile.height],
      ];
      if (sousLeBouton) {
        const b = document.querySelector('.liste-retour')!.getBoundingClientRect();
        boite = [
          [b.left - toile.left, b.top - toile.top],
          [b.right - toile.left, b.bottom - toile.top],
        ];
      }
      return c
        .queryRenderedFeatures(boite, { layers: couches.filter((i) => c.getLayer(i)) })
        .map((f) => `${f.layer.id} ${f.properties.nom ?? ''}`);
    },
    [couches, sousLeBouton] as const,
  );
const dessineSousLeBouton = (page: Page) =>
  carteImmobile(page).then(() =>
    dessinee(page, ['villes-pastille', 'villes-nom', 'ecoles-groupes', 'ecoles-epingles'], true),
  );
const dessine = async (page: Page, couche: string) =>
  new Set(await dessinee(page, [couche], false)).size;

test.describe('sur ordinateur, la carte suit la personne', () => {
  test.use({ viewport: { width: 1280, height: 800 }, isMobile: false, hasTouch: false });

  test('sans choix, le pays entier est à l’écran, nord compris', async ({ page }) => {
    await page.goto('/ecoles/?vue=carte');
    await expect(page.locator('[data-zone-carte]')).toHaveAttribute('data-etat', 'prete', {
      timeout: 30_000,
    });
    const [ouest, sud, est, nord] = (await carteImmobile(page)).boite;
    expect(ouest).toBeLessThanOrEqual(11.1);
    expect(sud).toBeLessThanOrEqual(-5.1);
    expect(est).toBeGreaterThanOrEqual(18.7);
    expect(nord).toBeGreaterThanOrEqual(3.8);
  });

  test('choisir Pointe-Noire fait voler la carte vers la ville', async ({ page }) => {
    await page.goto('/ecoles/?vue=carte');
    await expect(page.locator('[data-zone-carte]')).toHaveAttribute('data-etat', 'prete', {
      timeout: 30_000,
    });
    const avant = await carteImmobile(page);
    await page.locator('[data-puces] [data-groupe="ville"][data-valeur="pointe-noire"]').click();
    await expect.poll(async () => (await carteImmobile(page)).zoom).toBeGreaterThan(11);
    expect(avant.zoom).toBeLessThan(7);
  });

  test('le premier clic sur une école la montre sur la carte ; le second ouvre sa fiche', async ({
    page,
  }) => {
    await page.goto('/ecoles/?vue=carte');
    await expect(page.locator('[data-zone-carte]')).toHaveAttribute('data-etat', 'prete', {
      timeout: 30_000,
    });
    await carteImmobile(page);
    const ecole = page.locator('[data-cartes] a[href="/ecoles/complexe-scolaire-exemple-482913/"]');
    await ecole.click();
    await expect(page).toHaveURL(/\/ecoles\/\?vue=carte$/);
    await expect(ecole).toHaveClass(/carte-ecole-active/);
    const apercu = page.locator('[data-apercu]');
    await expect(apercu).toBeVisible();
    await expect(apercu.getByRole('link', { name: 'Voir la fiche' })).toHaveAttribute(
      'href',
      '/ecoles/complexe-scolaire-exemple-482913/',
    );
    await expect.poll(async () => (await carteImmobile(page)).zoom).toBeGreaterThanOrEqual(15);
    await ecole.click();
    await expect(page).toHaveURL(/\/ecoles\/complexe-scolaire-exemple-482913\/$/);
  });
});

test('après un aller-retour Carte → Liste, une école de la liste ouvre toujours sa fiche', async ({
  page,
}) => {
  // Le 17/11 : `<body data-vue>` captait le clic d'une école et la vue rebasculait au lieu d'ouvrir la fiche.
  await page.goto('/ecoles/');
  await page.locator('.liste-vue[data-vue="carte"]').click();
  await expect(page).toHaveURL(/vue=carte/);
  // L'adresse change avant la vue : au téléphone, la bascule du haut disparaît en vue Carte (ticket 243) ; attendre la vue
  // Carte avant de toucher « Liste ».
  await expect(page.locator('[data-liste]')).toHaveAttribute('data-vue-actuelle', 'carte');
  await page
    .locator('.liste-vue[data-vue="liste"], .liste-retour')
    .filter({ visible: true })
    .first()
    .click();
  await expect(page).toHaveURL(/\/ecoles\/$/);
  await page.locator('[data-cartes] a[href="/ecoles/complexe-scolaire-exemple-482913/"]').click();
  await expect(page).toHaveURL(/\/ecoles\/complexe-scolaire-exemple-482913\/$/);
});

// Décision du fondateur du 17/11/2026 (option B) : une école ajoutée par NTanova, située, a son épingle en tirets ; aucune
// école de la liste n'est absente de la carte (vu en ligne : « La Colombe de Mavie », trois sites sans épingle).
test.describe('sur ordinateur, une école ajoutée par NTanova', () => {
  test.use({ viewport: { width: 1280, height: 800 }, isMobile: false, hasTouch: false });

  test('« Voir sur la carte » l’ouvre choisie, en épingle en tirets, avec sa mention', async ({
    page,
  }) => {
    await page.goto('/ecoles/ecole-ajoutee-exemple-639158/');
    await page.getByRole('link', { name: 'Voir sur la carte', exact: true }).click();
    await expect(page.locator('[data-zone-carte]')).toHaveAttribute('data-etat', 'prete', {
      timeout: 30_000,
    });
    const apercu = page.locator('[data-apercu]');
    await expect(apercu).toBeVisible();
    await expect(apercu).toContainText('[École ajoutée Exemple]');
    await expect(apercu).toContainText('Ajoutée par NTanova · pas encore vue sur place');
    // L'épingle choisie est celle en tirets (et l'école n'est pas cachée de la carte).
    await expect
      .poll(() =>
        page.evaluate(() =>
          (window as unknown as { ntanovaCarte: { listImages(): string[] } }).ntanovaCarte
            .listImages()
            .some((n) => /^epingle-.*-ajoutee-choisie$/.test(n)),
        ),
      )
      .toBe(true);
    await expect(page.locator('[data-zone-carte]')).toHaveAttribute('data-aucune', 'non');
  });
});
