import { servirLesTuiles } from './aides-carte';
import { expect, test, type Locator, type Page } from '@playwright/test';
import {
  seConnecter,
  textesPeuLisibles,
  ouvrirGestion,
  uneFicheEnvoyee,
  ouvrirLaFiche,
  ouvrirContacts,
  prendrePhotoEtPosition,
  retourAuxEcoles,
  toutesLesEcoles,
  fermerContacts,
  ficheOuverte,
  ouvrirLesEcoles,
} from './aides';
test.beforeEach(async ({ page, context }) => {
  await page.addInitScript(() =>
    Object.defineProperty(navigator, 'connection', {
      value: { saveData: true },
      configurable: true,
    }),
  );
  await servirLesTuiles(context);
});

/** Le nom d'une cible pour le message d'erreur : son texte, ou celui qu'elle donne au lecteur d'écran (un lien de la carte, en SVG). */
const nomDe = async (cible: Locator) =>
  (await cible.getAttribute('aria-label')) ?? (await cible.textContent()) ?? '';

// La mise en page selon la largeur de l'écran. Ce fichier tourne à trois largeurs
// (les projets de playwright.config.ts) : 360 px (téléphone), 768 px (tablette) et
// 1 280 px (ordinateur). L'administration est pensée pour l'ordinateur : au téléphone
// elle reste utilisable, mais ses tableaux défilent dans leur cadre et ce n'est pas
// un objectif. Le site public, lui, ne change pas sous 768 px (48 rem) : une colonne
// de 36 rem, comme sur un téléphone ; au-delà, il prend le cadre de 75 rem de la planche
// « Accueil sur ordinateur ».

/** 64 rem : jusqu'à cette largeur, la barre de l'administration est en haut ; au-delà, sur le côté. */
const CHARNIERE_ADMIN = 1024;

const largeurDe = (page: Page) => page.viewportSize()?.width ?? 0;

/** La barre de l'administration : en haut sans s'étirer, ou une colonne sur toute la hauteur. */
async function verifierLaBarre(page: Page, nom: string) {
  // Admin v2 : sous 1 024 px, une barre en haut (le titre) et une barre en bas à cinq cases ; au-delà, la barre de côté
  // sur toute la hauteur.
  const fenetre = page.viewportSize();
  if (!fenetre) throw new Error('fenêtre inconnue');
  if (fenetre.width < 1024) {
    const haut = await page.locator('header.admin-haut').boundingBox();
    const bas = await page.locator('nav.admin-bas').boundingBox();
    if (!haut || !bas) throw new Error(`${nom} : les barres du téléphone sont introuvables`);
    expect(haut.width, `${nom} : barre du haut sur toute la largeur`).toBeGreaterThanOrEqual(
      fenetre.width - 1,
    );
    expect(haut.height, `${nom} : barre du haut sans s’étirer`).toBeLessThanOrEqual(72);
    expect(bas.height, `${nom} : barre du bas sans s’étirer`).toBeLessThanOrEqual(80);
    expect(bas.y + bas.height, `${nom} : barre du bas collée en bas`).toBeLessThanOrEqual(
      fenetre.height + 1,
    );
  } else {
    const barre = await page.locator('aside.admin-cote').boundingBox();
    if (!barre) throw new Error('la barre de l’administration est introuvable');
    expect(barre.width, `${nom} : colonne sur le côté`).toBeLessThanOrEqual(300);
    expect(barre.height, `${nom} : colonne sur toute la hauteur`).toBeGreaterThanOrEqual(
      fenetre.height - 1,
    );
  }
}

/** Aucun tableau de l'écran ne défile dans son cadre. */
async function verifierLesTableaux(page: Page, nom: string) {
  // Admin v2 : les tableaux des planches (un `table` dans sa carte, ou une grille `role="table"`) ; Zones n'en a pas.
  await page.waitForLoadState('networkidle');
  for (const t of await page.locator('main table, main [role="table"]').all()) {
    if (!(await t.isVisible())) continue;
    const [contenu, visible] = await t.evaluate((e) => {
      const cadre = e.tagName === 'TABLE' ? (e.parentElement ?? e) : e;
      return [cadre.scrollWidth, cadre.clientWidth] as const;
    });
    expect(contenu, `${nom} : un tableau défile dans son cadre`).toBeLessThanOrEqual(visible);
  }
}

async function aucunDefilementDeCote(page: Page, nom: string) {
  const [contenu, fenetre] = await page.evaluate(
    () => [document.documentElement.scrollWidth, window.innerWidth] as const,
  );
  expect(contenu, `${nom} : la page défile de côté`).toBeLessThanOrEqual(fenetre);
}

test.describe('administration', () => {
  test(
    'la barre est en haut jusqu’à 1 024 px sans s’étirer, puis sur le côté sur toute la hauteur ; « Voir le site » y mène au site public',
    { tag: '@largeurs' },
    async ({ page }) => {
      await seConnecter(page, '/admin/');
      await expect(page.getByRole('heading', { name: 'Aujourd’hui' })).toBeAttached();
      await verifierLaBarre(page, 'Aujourd’hui');
      // Retours du 04/12 (ticket 280) : revenir au site public sans taper l'adresse. Sur le côté (ordinateur), un lien
      // au pied de la barre ; en haut (téléphone, tablette), dans le menu du compte. Le logo y mène aussi.
      const logo = page
        .getByRole('link', { name: 'NTanova, accueil du site' })
        .locator('visible=true');
      await expect(logo).toHaveAttribute('href', '/');
      let voirLeSite;
      if (largeurDe(page) < CHARNIERE_ADMIN) {
        await page.getByRole('button', { name: 'Mon compte' }).click();
        voirLeSite = page.getByRole('menuitem', { name: 'Voir le site' });
      } else {
        voirLeSite = page.locator('aside.admin-cote').getByRole('link', { name: 'Voir le site' });
      }
      await expect(voirLeSite).toBeVisible();
      await voirLeSite.click();
      await expect.poll(() => new URL(page.url()).pathname).toBe('/');
    },
  );

  test('quand les cinq onglets ne tiennent plus sur une ligne (340 px), ils passent sur une deuxième sans étirer la barre', async ({
    page,
  }, info) => {
    test.skip(info.project.name !== 'android-360', 'une seule fois, au téléphone');
    await seConnecter(page, '/admin/');
    await page.setViewportSize({ width: 340, height: 640 });
    await expect(page.locator('h1').locator('visible=true').first()).toBeVisible();
    await verifierLaBarre(page, 'à 340 px');
  });

  for (const ecran of ['accueil', 'valider', 'ecoles', 'zones', 'relais', 'sante', 'paie']) {
    test(`« ${ecran} » : la page ne défile pas de côté, la barre garde sa forme`, async ({
      page,
    }) => {
      await seConnecter(page, '/admin/');
      await page.goto(`/admin/#${ecran}`);
      await expect(page.locator('h1').locator('visible=true').first()).toBeVisible();
      await aucunDefilementDeCote(page, ecran);
      await verifierLaBarre(page, ecran);
    });
  }

  test(
    'aux largeurs charnières, la barre et les tableaux suivent',
    { tag: '@largeurs' },
    async ({ page }, info) => {
      test.skip(
        info.project.name !== 'ordinateur-1280',
        'une seule fois, avec ses propres largeurs',
      );
      await seConnecter(page, '/admin/');
      for (const largeur of [820, 1000, CHARNIERE_ADMIN, CHARNIERE_ADMIN + 1, 1440]) {
        await page.setViewportSize({ width: largeur, height: 800 });
        for (const ecran of ['accueil', 'ecoles', 'zones', 'relais', 'sante', 'paie']) {
          await page.goto(`/admin/#${ecran}`);
          await expect(page.locator('h1').locator('visible=true').first()).toBeVisible();
          const nom = `${ecran} à ${largeur} px`;
          await aucunDefilementDeCote(page, nom);
          await verifierLaBarre(page, nom);
          if (ecran !== 'accueil') await verifierLesTableaux(page, nom);
        }
      }
    },
  );
});

// --- Le site public -------------------------------------------------------------------------

const pagesPubliques = [
  ['accueil', '/'],
  ['liste d’un arrondissement', '/ecoles/pointe-noire/tie-tie/'],
  ['fiche d’une école', '/ecoles/complexe-scolaire-exemple-482913/'],
  ['une ville et ses arrondissements', '/ecoles/pointe-noire/'],
  ['la page « Écoles » (recherche et autour de moi)', '/ecoles/'],
  ['« Pour les écoles »', '/pour-les-ecoles/'],
  // Refonte publique, lot 5 (25/11).
  ['« Outils en préparation »', '/pour-les-ecoles/outils/'],
  ['« À propos »', '/a-propos/'],
  ['« Fiabilité des informations »', '/methode/'],
  ['la fiche de démonstration', '/demo/fiche-ecole/'],
  ['« Données »', '/donnees/'],
  // Refonte publique, lot 4 (24/11) : « Toutes les villes ».
  ['« Toutes les villes »', '/villes/'],
  ['« Confidentialité »', '/confidentialite/'],
  ['« Mentions légales »', '/mentions-legales/'],
  ['page introuvable', '/cette-page-n-existe-pas/'],
] as const;

/** 48 rem : à partir de là, le site prend le cadre de la planche ordinateur. */
const TABLETTE = 768;
/** 64 rem : à partir de là, les pages passent sur deux colonnes. */
const ORDINATEUR = 1024;
/** Une ligne de texte ne dépasse jamais 36 rem (576 px). */
const LARGEUR_TEXTE = 576;
const LARGEUR_PAGE = 1200;

/** La boîte d'un titre de la page. */
async function position(page: Page, nom: string | RegExp) {
  const boite = await page.getByRole('heading', { name: nom }).boundingBox();
  if (!boite) throw new Error(`le titre ${String(nom)} est introuvable`);
  return boite;
}

test.describe('site public', () => {
  for (const [nom, adresse] of pagesPubliques) {
    test(`${nom} : cadre, cibles de 44 px et textes lisibles sans débordement`, async ({
      page,
    }) => {
      await page.goto(adresse);
      await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
      await aucunDefilementDeCote(page, nom);
      for (const cible of await page.locator('a, button').all()) {
        if (!(await cible.isVisible())) continue;
        const boite = await cible.boundingBox();
        expect(
          boite?.height,
          `${nom} : « ${await nomDe(cible)} » est trop basse`,
        ).toBeGreaterThanOrEqual(44);
      }
      expect(await textesPeuLisibles(page, 'body'), nom).toEqual([]);
      // Même page et même largeur : vérifier aussi le cadre sans refaire toute la navigation.
      const largeur = largeurDe(page);
      const cadre = page.locator('main .cadre').first();
      await expect(cadre).toBeVisible();
      const boite = await cadre.boundingBox();
      // Sous 768 px, une colonne de 576 px au plus ; au-delà, le cadre de 1 200 px au plus.
      const attendu = Math.min(largeur, largeur < TABLETTE ? LARGEUR_TEXTE : LARGEUR_PAGE);
      expect(
        Math.abs((boite?.width ?? 0) - attendu),
        `${nom} : largeur du cadre`,
      ).toBeLessThanOrEqual(1);
      for (const p of await page.locator('main p').all()) {
        if (!(await p.isVisible())) continue;
        const ligne = await p.boundingBox();
        expect(
          ligne?.width ?? 0,
          `${nom} : « ${(await p.innerText()).slice(0, 40)} » est trop large pour la lecture`,
        ).toBeLessThanOrEqual(LARGEUR_TEXTE + 1);
      }
    });
  }

  test('accueil : les trois entrées dans l’en-tête dès 768 px, derrière « Menu » avant ; rien ne sort de l’écran', async ({
    page,
  }) => {
    // Refonte publique, lot 1 (canevas « Points de repère », lancement du 24/11) : le menu du téléphone remplace les trois
    // piliers toujours visibles du 15/11.
    await page.goto('/');
    const menu = page.locator('summary.menu-bouton');
    if (largeurDe(page) < TABLETTE) {
      await expect(menu).toBeVisible();
      await menu.click();
    } else await expect(menu).toBeHidden();
    const navigation = page.getByRole('navigation', { name: 'Navigation principale' });
    await expect(navigation).toBeVisible();
    await expect(navigation.getByRole('link')).toHaveText([
      'Trouver une école',
      'S’orienter',
      'Pour les écoles',
    ]);
    await expect(navigation.getByRole('link', { name: 'Trouver une école' })).toHaveAttribute(
      'aria-current',
      'page',
    );
    for (const lien of await navigation.getByRole('link').all()) {
      const boite = await lien.boundingBox();
      expect(boite!.x + boite!.width, 'une entrée sort de l’écran').toBeLessThanOrEqual(
        largeurDe(page),
      );
    }
    // Pas de mise à jour automatique : tant que ce n'est pas vrai, on ne le dit pas.
    await expect(page.getByText(/mettent la fiche à jour/)).toHaveCount(0);
    const pied = page.getByRole('contentinfo');
    for (const nom of ['Fiabilité des informations', 'Données de l’annuaire', 'À propos']) {
      await expect(pied.getByRole('link', { name: nom, exact: true })).toBeVisible();
    }
  });

  test('accueil : les villes par ordre alphabétique, chacune avec son nombre et ses arrondissements les plus fournis', async ({
    page,
  }) => {
    // Ticket 147 : les villes, jamais leur département (Dolisie, et non le Niari). Une troisième ville paraît d'elle-même.
    await page.goto('/');
    const villes = page.getByRole('region', { name: 'Par ville' });
    await expect(villes.locator('.ville-texte b')).toHaveText([
      'Brazzaville',
      'Dolisie',
      'Pointe-Noire',
    ]);
    const pointeNoire = villes.getByRole('link', { name: /^Pointe-Noire/ });
    await expect(pointeNoire).toContainText('7 écoles');
    await expect(pointeNoire).toContainText('Tié-Tié, Loandjili…');
    // Les cartes des villes ne dépassent pas l'écran, une ou plusieurs par ligne.
    for (const carte of await villes.getByRole('link').all()) {
      const boite = (await carte.boundingBox())!;
      expect(boite.x + boite.width).toBeLessThanOrEqual(largeurDe(page));
    }
  });

  test('accueil : le dessin à droite du titre dès 1 024 px, sous la recherche avant ; aucune carte interactive', async ({
    page,
  }) => {
    await page.goto('/');
    const titre = (await page.getByRole('heading', { level: 1 }).boundingBox())!;
    const recherche = (await page
      .getByRole('search', { name: 'Chercher une école' })
      .boundingBox())!;
    const dessin = (await page.locator('.dessin-congo').boundingBox())!;
    if (largeurDe(page) >= ORDINATEUR) {
      expect(dessin.x, 'à droite du titre').toBeGreaterThanOrEqual(titre.x + titre.width);
    } else {
      expect(dessin.y, 'sous la recherche').toBeGreaterThan(recherche.y + recherche.height);
    }
    // La recherche se lit au premier écran, à toutes les largeurs.
    expect(recherche.y + recherche.height).toBeLessThanOrEqual(page.viewportSize()!.height);
    await expect(page.locator('main canvas, .explorateur, #carte')).toHaveCount(0);
  });

  // Ticket 238 (retours de testeurs, 28/11) : « Chercher » était posé à 4 px du haut du champ et collé à son bord bas.
  test(
    '« Les écoles » : le bouton « Chercher » est centré dans le champ, 44 px au moins',
    { tag: '@largeurs' },
    async ({ page }) => {
      await page.goto('/ecoles/');
      const bouton = page.locator('.liste-recherche').getByRole('button', { name: 'Chercher' });
      test.skip(!(await bouton.isVisible()), 'le bouton ne paraît qu’à partir de 1 024 px');
      const champ = await page.getByRole('searchbox', { name: 'Chercher une école' }).boundingBox();
      const b = await bouton.boundingBox();
      expect(b!.height).toBeGreaterThanOrEqual(44);
      const enHaut = b!.y - champ!.y;
      const enBas = champ!.y + champ!.height - (b!.y + b!.height);
      expect(
        Math.abs(enHaut - enBas),
        `écart en haut ${enHaut}, en bas ${enBas}`,
      ).toBeLessThanOrEqual(1);
    },
  );

  test('liste : les écoles se rangent en grille, une fiche ne s’étire pas sur toute la page', async ({
    page,
  }) => {
    await page.goto('/ecoles/pointe-noire/tie-tie/');
    const largeur = largeurDe(page);
    const ecole = await page.locator('a.ligne-ecole').first().boundingBox();
    if (largeur >= TABLETTE) {
      expect(ecole?.width ?? 0).toBeLessThanOrEqual(480);
    } else {
      expect(ecole?.width ?? 0).toBeGreaterThan(largeur - 40);
    }
  });

  // Planche « Fiche mince » de la version 44 (lot 4, 16/11) : « Vous dirigez cette école ? » suit « À savoir » dans la colonne
  // principale ; à droite, « Où trouver ». Avant : l'appel passait à droite à partir de 1 024 px.
  test('fiche : à partir de 1 024 px, « Où trouver » à droite, l’appel aux directions sous « À savoir »', async ({
    page,
  }) => {
    await page.goto('/ecoles/complexe-scolaire-exemple-482913/');
    const savoir = await page.locator('.proprietes').boundingBox();
    const appel = await page.getByRole('complementary').boundingBox();
    const ou = await page.getByRole('region', { name: /Où est l.école/ }).boundingBox();
    expect(appel?.y ?? 0).toBeGreaterThan((savoir?.y ?? 0) + (savoir?.height ?? 0));
    if (largeurDe(page) >= ORDINATEUR) {
      expect(ou?.x ?? 0).toBeGreaterThanOrEqual((savoir?.x ?? 0) + (savoir?.width ?? 0));
    }
  });

  test(
    'fiche : les panneaux suivent le cadre et les paragraphes restent lisibles',
    { tag: '@largeurs' },
    async ({ page }) => {
      const largeurInitiale = largeurDe(page);
      const largeurs = largeurInitiale >= ORDINATEUR ? [1024, 1280, 1920] : [largeurInitiale];
      for (const largeur of largeurs) {
        await page.setViewportSize({ width: largeur, height: 900 });
        await page.goto('/ecoles/complexe-scolaire-exemple-482913/');
        const mesures = await page.locator('article.fiche').evaluate((el) => {
          const cadre = el.getBoundingClientRect(),
            style = getComputedStyle(el);
          // v2 (13/11) : sur téléphone les colonnes s'effacent (`display: contents`) ; on mesure alors le corps de la fiche.
          const colonne = (sel: string) => {
            const c = el.querySelector(sel)!;
            return getComputedStyle(c).display === 'contents'
              ? el.querySelector('.fiche-corps')!.getBoundingClientRect()
              : c.getBoundingClientRect();
          };
          const principale = colonne('.fiche-principale');
          const cote = colonne('.fiche-cote');
          return {
            gauche: cadre.left + parseFloat(style.paddingLeft),
            droite: cadre.right - parseFloat(style.paddingRight),
            principale: { gauche: principale.left, droite: principale.right },
            cote: { gauche: cote.left, droite: cote.right },
            paragraphes: [...el.querySelectorAll('p, .photo-ecole figcaption')].map(
              (p) => p.getBoundingClientRect().width,
            ),
            debordement: document.documentElement.scrollWidth > innerWidth,
          };
        });
        expect(mesures.debordement).toBe(false);
        expect(Math.abs(mesures.principale.gauche - mesures.gauche)).toBeLessThanOrEqual(1);
        for (const largeurTexte of mesures.paragraphes)
          expect(largeurTexte).toBeLessThanOrEqual(576);
        if (largeur >= ORDINATEUR) {
          expect(mesures.cote.gauche).toBeGreaterThan(mesures.principale.droite);
          expect(Math.abs(mesures.cote.droite - mesures.droite)).toBeLessThanOrEqual(1);
        }
      }
    },
  );

  // Lot 5 (25/11/2026) : les planches « Pour les écoles » et « Outils, en préparation » ; le test de la page du 05/11 (gains avant
  // l'action, deux colonnes) est réécrit sur elles. Une seule visite par page et par largeur : ce qui change avec elle.
  test(
    '« Pour les écoles » et « Outils en préparation » : le titre avant son dessin ou à sa gauche, la recherche au premier écran, le tableau qui s’empile, rien ne déborde',
    { tag: '@largeurs' },
    async ({ page }) => {
      for (const adresse of ['/pour-les-ecoles/', '/pour-les-ecoles/outils/']) {
        await page.goto(adresse);
        for (const d of await page.locator('main details').all())
          await d.evaluate((e) => e.setAttribute('open', ''));
        await aucunDefilementDeCote(page, adresse);
        const petites = await page
          .locator('main :is(a, button, summary, input)')
          .evaluateAll((l) =>
            l
              .filter(
                (e) => e.getClientRects().length > 0 && e.getBoundingClientRect().height < 43.5,
              )
              .map((e) => e.textContent?.trim() ?? e.tagName),
          );
        expect(petites, `${adresse} : des cibles sous 44 px`).toEqual([]);
        const titre = (await page.getByRole('heading', { level: 1 }).boundingBox())!;
        const dessin = (await page.locator('.pe-dessin').boundingBox())!;
        if (largeurDe(page) >= ORDINATEUR)
          expect(dessin.x).toBeGreaterThanOrEqual(titre.x + titre.width);
        else expect(dessin.y).toBeGreaterThanOrEqual(titre.y + titre.height);
      }
      // Le tableau des dossiers : des cartes sur téléphone, des colonnes ensuite.
      const ligne = page.getByRole('row', { name: /^016/ });
      const enTete = (await ligne.getByRole('rowheader').boundingBox())!;
      const cellule = (await ligne.getByRole('cell').first().boundingBox())!;
      if (largeurDe(page) >= TABLETTE) expect(cellule.y).toBeLessThan(enTete.y + enTete.height);
      else expect(cellule.y).toBeGreaterThanOrEqual(enTete.y + enTete.height - 1);
      await page.goto('/pour-les-ecoles/');
      await expect(
        page.getByRole('searchbox', { name: 'Retrouver la fiche de mon école' }),
      ).toBeInViewport();
    },
  );

  // Lot 4 (24/11/2026) : la planche « À propos » ; le test de la page courte du 08/11 est réécrit sur elle.
  test('« À propos » : à partir de la tablette, les deux missions sont côte à côte ; sur téléphone, l’une sous l’autre', async ({
    page,
  }) => {
    await page.goto('/a-propos/');
    const familles = await position(page, /^Pour les familles$/);
    const ecoles = await position(page, /^Pour les écoles$/);
    if (largeurDe(page) >= TABLETTE) {
      expect(ecoles.y).toBe(familles.y);
      expect(ecoles.x).toBeGreaterThan(familles.x);
    } else {
      expect(ecoles.y).toBeGreaterThan(familles.y);
    }
  });

  test('« Fiabilité des informations » : le tableau champ par champ se lit sans défiler de côté, une ligne par information sur téléphone', async ({
    page,
  }) => {
    await page.goto('/methode/');
    await aucunDefilementDeCote(page, 'Fiabilité');
    const frais = await position(page, 'Les frais publics et les comptes privés');
    expect(frais.width).toBeGreaterThan(0);
    const ligne = page.getByRole('row', { name: /^Position/ });
    const enTete = await ligne.getByRole('rowheader').boundingBox();
    const cellule = await ligne.getByRole('cell').first().boundingBox();
    if (largeurDe(page) >= TABLETTE) expect(cellule!.y).toBeLessThan(enTete!.y + enTete!.height);
    else expect(cellule!.y).toBeGreaterThanOrEqual(enTete!.y + enTete!.height - 1);
  });
});

test.use({
  launchOptions: {
    args: ['--use-angle=swiftshader', '--enable-unsafe-swiftshader', '--ignore-gpu-blocklist'],
  },
});

test('administration : accueil et écoles tiennent dans l’écran, gestion et focus au clavier', async ({
  page,
}) => {
  await seConnecter(page, '/admin/');
  // Admin v2 : « Aujourd'hui » ; le détail (relevés par jour, zones) est replié.
  await expect(page.getByRole('heading', { name: 'Aujourd’hui', level: 1 })).toBeAttached();
  await expect(page.getByRole('region', { name: 'Ce qui t’attend' })).toBeVisible();
  expect(
    await page.evaluate(
      () => document.documentElement.scrollWidth <= document.documentElement.clientWidth,
    ),
  ).toBe(true);
  await ouvrirLesEcoles(page);
  const ligne = page.getByRole('row', { name: /\[École à situer\]/ });
  const gerer = ligne.getByRole('link').first();
  await expect(gerer).toBeVisible();
  expect(
    await page
      .getByRole('table', { name: 'Écoles' })
      .evaluate((e) => e.scrollWidth <= e.clientWidth),
  ).toBe(true);
  // La fiche s'ouvre au clavier, en plein écran, sans défiler de côté.
  await gerer.focus();
  await page.keyboard.press('Enter');
  const panneau = page.getByRole('article', { name: 'Fiche de [École à situer]' });
  await expect(panneau).toBeVisible();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  const boite = await panneau.boundingBox();
  expect(boite!.x).toBeGreaterThanOrEqual(0);
  expect(boite!.x + boite!.width).toBeLessThanOrEqual(largeurDe(page));
  expect(
    await page.evaluate(
      () => document.documentElement.scrollWidth <= document.documentElement.clientWidth,
    ),
  ).toBe(true);
  // Une carte de rubrique s'ouvre au clavier ; Échap referme son tiroir et rend le focus à la carte.
  const carte = panneau.getByRole('button', { name: 'Contact et inscriptions : ouvrir' });
  await carte.focus();
  await page.keyboard.press('Enter');
  const tiroir = page.getByRole('dialog', { name: 'Contact et inscriptions · [École à situer]' });
  await expect(tiroir).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(tiroir).toHaveCount(0);
  await expect(carte).toBeFocused();
  // Le menu « ⋯ » de la fiche se parcourt au clavier et Échap le referme.
  const menu = page
    .locator('summary[aria-label^="Autres actions pour "]')
    .filter({ visible: true })
    .first();
  await menu.focus();
  await page.keyboard.press('Enter');
  await page.keyboard.press('Tab');
  await expect(
    page
      .getByRole('button', { name: 'Confier à un relais', exact: true })
      .filter({ visible: true }),
  ).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(menu).toBeFocused();
  await retourAuxEcoles(page);
  await expect(panneau).toHaveCount(0);
});

test('administration : un enregistrement lent annonce son travail, une panne garde les valeurs et permet le réessai', async ({
  page,
  context,
}) => {
  await seConnecter(page, '/admin/#ecoles');
  await toutesLesEcoles(page);
  const ligne = page.getByRole('row', { name: /\[École à situer\]/ });
  await ouvrirGestion(ligne, 'Informations');
  const panneau = ficheOuverte(page);
  await panneau.getByLabel('Nom', { exact: true }).fill('[Nom corrigé]');
  await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '1200'));
  await context.setOffline(true);
  await panneau.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(
    panneau.getByRole('button', { name: 'Enregistrement…', exact: true }),
  ).toBeDisabled();
  await expect(panneau).toBeVisible();
  await expect(panneau.getByRole('alert')).toBeVisible();
  await expect(panneau.getByLabel('Nom', { exact: true })).toHaveValue('[Nom corrigé]');
  await expect(panneau.getByRole('button', { name: 'Enregistrer', exact: true })).toBeEnabled();
  await context.setOffline(false);
  await panneau.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(page.getByRole('status').first()).toContainText('[Nom corrigé]');
  await retourAuxEcoles(page);
  await expect(page.getByRole('row', { name: /\[Nom corrigé\]/ })).toBeVisible();
});

test('administration : rechercher sans accent et confirmer une fusion sans perdre le focus', async ({
  page,
  context,
}) => {
  await context.grantPermissions(['geolocation']);
  await uneFicheEnvoyee(page, context);
  await ouvrirLaFiche(page);
  await fermerContacts(page);
  await page.getByRole('button', { name: 'Accepter', exact: true }).click();
  await ouvrirLesEcoles(page);
  const recherche = page.getByLabel('Rechercher une école');
  await recherche.fill('ecole a situer');
  await expect(page.getByRole('row', { name: /\[École à situer\]/ })).toBeVisible();
  await expect(page.getByRole('row', { name: /\[École 1\]/ })).toHaveCount(0);
  await recherche.fill('');
  // Planche : la fusion est dans le menu « ⋯ » de la fiche ; Échap rend le focus à ce menu.
  const ligne = page.getByRole('row', { name: /\[École 1\]/ });
  await ouvrirGestion(ligne, 'fusionner');
  const confirmation = page.getByRole('alertdialog', { name: 'Fusionner · [École 1]' });
  await expect(confirmation).toBeVisible();
  await expect(
    confirmation.getByRole('button', { name: 'Fusionner (cette fiche est retirée)', exact: true }),
  ).toBeDisabled();
  await page.keyboard.press('Escape');
  await expect(confirmation).toHaveCount(0);
  await expect(
    page.locator('summary[aria-label^="Autres actions pour "]').filter({ visible: true }).first(),
  ).toBeFocused();
  await ouvrirGestion(ligne, 'fusionner');
  await confirmation
    .getByLabel("C'est la même école que…")
    .selectOption({ label: '[École à situer]' });
  await confirmation
    .getByRole('button', { name: 'Fusionner (cette fiche est retirée)', exact: true })
    .click();
  await expect(confirmation).toHaveCount(0);
  await expect(page.getByRole('status')).toContainText('est fusionnée');
});

test('à valider : décider dans la barre, contacts dans un tiroir et saisie conservée au clavier', async ({
  page,
  context,
}) => {
  await context.grantPermissions(['geolocation']);
  await uneFicheEnvoyee(page, context);
  await ouvrirLaFiche(page);
  // Planche : la décision est dans la barre du bas ; le privé ne s'affiche pas, la ligne « Contacts » ouvre son tiroir.
  const fiche = page.getByRole('region', { name: 'Envoi sélectionné' });
  const ligne = page.getByRole('button', { name: 'Contact et échanges avec la direction' });
  await expect(fiche.getByText('1 personne · 1 accord', { exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Accepter', exact: true })).toBeVisible();
  await expect(page.getByText('+242 06 123 45 61')).toHaveCount(0);
  await ligne.focus();
  await page.keyboard.press('Enter');
  const tiroir = page.getByRole('dialog', { name: 'Contact et échanges avec la direction' });
  await expect(
    tiroir.getByRole('region', { name: 'Partie privée' }).getByText('+242 06 123 45 61'),
  ).toBeVisible();
  await tiroir.getByRole('button', { name: 'Ajouter une personne', exact: true }).click();
  const formulaire = tiroir.getByRole('form', { name: 'Nouvelle personne' });
  const note = formulaire.getByRole('textbox', { name: /^Note/ });
  await note.fill('À rappeler demain');
  await formulaire.getByLabel('Fonction', { exact: true }).selectOption('directeur');
  await context.setOffline(true);
  await formulaire.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(tiroir.getByRole('alert')).toBeVisible();
  await expect(note).toHaveValue('À rappeler demain');
  await context.setOffline(false);
  await formulaire.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(formulaire).toHaveCount(0);
  await expect(tiroir.getByRole('alert')).toHaveCount(0);
  // « Fermer » referme le tiroir et rend le focus à la ligne, qui compte la nouvelle personne.
  await tiroir.getByRole('button', { name: 'Fermer', exact: true }).click();
  await expect(tiroir).toHaveCount(0);
  await expect(ligne).toBeFocused();
  await expect(fiche.getByText('2 personnes · 1 accord', { exact: true })).toBeVisible();

  expect(
    await page.evaluate(
      () => document.documentElement.scrollWidth <= document.documentElement.clientWidth,
    ),
  ).toBe(true);
});

test('relais : confirmation accessible, annulation sans perte et suppression réessayable hors ligne', async ({
  page,
  context,
}) => {
  await context.grantPermissions(['geolocation']);
  await context.setGeolocation({ latitude: -4.8, longitude: 11.9, accuracy: 8 });
  await seConnecter(page, '/relais/');
  await prendrePhotoEtPosition(page);
  await page.getByRole('button', { name: 'Suivant', exact: true }).click();
  const nom = page.getByLabel("Nom de l'établissement");
  await nom.fill('[Fiche conservée]');
  await context.setOffline(true);
  const ouvrir = page.getByRole('button', { name: 'Abandonner cette fiche', exact: true });
  await ouvrir.click();
  const confirmation = page.getByRole('alertdialog', { name: 'Abandonner cette fiche ?' });
  await expect(confirmation).toContainText('Ce qui a été saisi sera effacé du téléphone');
  const annuler = confirmation.getByRole('button', { name: 'Annuler', exact: true });
  const supprimer = confirmation.getByRole('button', {
    name: 'Oui, abandonner la fiche',
    exact: true,
  });
  await expect(annuler).toBeFocused();
  await page.keyboard.press('Shift+Tab');
  await expect(supprimer).toBeFocused();
  await page.keyboard.press('Tab');
  await expect(annuler).toBeFocused();
  expect(await confirmation.evaluate((e) => e.scrollWidth <= e.clientWidth)).toBe(true);
  const boite = await confirmation.boundingBox();
  expect(boite!.x).toBeGreaterThanOrEqual(0);
  expect(boite!.x + boite!.width).toBeLessThanOrEqual(largeurDe(page));
  await page.keyboard.press('Escape');
  await expect(confirmation).toHaveCount(0);
  await expect(ouvrir).toBeFocused();
  await expect(nom).toHaveValue('[Fiche conservée]');
  await ouvrir.click();
  await annuler.click();
  await expect(nom).toHaveValue('[Fiche conservée]');
  // Une panne de la base locale doit se voir et laisser la fiche intacte.
  await page.evaluate(() => {
    const retirer = IDBObjectStore.prototype.delete;
    let premiere = true;
    IDBObjectStore.prototype.delete = function (cle) {
      if (premiere && this.name === 'fiches') {
        premiere = false;
        throw new DOMException('Échec simulé', 'UnknownError');
      }
      return retirer.call(this, cle);
    };
  });
  await ouvrir.click();
  await supprimer.click();
  await expect(confirmation.getByRole('alert')).toHaveText('L’action n’a pas abouti. Réessayez.');
  await expect(supprimer).toBeEnabled();
  await annuler.click();
  await expect(nom).toHaveValue('[Fiche conservée]');
  await ouvrir.click();
  await supprimer.click();
  await expect(confirmation).toHaveCount(0);
  await expect(page.getByRole('heading', { name: /Bonjour/ })).toBeVisible();
  await expect(page.getByRole('heading', { name: /Bonjour/ })).toBeFocused();
});

test(
  'en-tête public : polices retardées et texte agrandi sans débordement',
  { tag: '@largeurs' },
  async ({ page }, info) => {
    let liberer!: () => void;
    const attente = new Promise<void>((fin) => {
      liberer = fin;
    });
    await page.route('**/polices/*.woff2', async (route) => {
      await attente;
      await route.continue();
    });
    try {
      await page.goto('/ecoles/pointe-noire/', { waitUntil: 'domcontentloaded' });
      await expect(page.getByRole('heading', { name: 'Pointe-Noire', exact: true })).toBeVisible();
      await aucunDefilementDeCote(page, 'page ville avant les polices');
    } finally {
      liberer();
    }
    await page.evaluate(() => document.fonts.ready);
    // Un texte de navigation plus grand reproduit aussi les métriques d'une police de repli large.
    await page.addStyleTag({ content: '.entete { font-size: 18px; }' });
    const largeurs =
      info.project.name === 'tablette-768' ? [767, 768, 769, 820, 1023, 1024] : [largeurDe(page)];
    for (const largeur of largeurs) {
      await page.setViewportSize({ width: largeur, height: 1024 });
      await aucunDefilementDeCote(page, `en-tête avec texte agrandi à ${largeur} px`);
      if (largeur >= 768) {
        const navigation = page.getByRole('navigation', { name: 'Navigation principale' });
        await expect(navigation).toBeVisible();
        for (const lien of await navigation.getByRole('link').all()) {
          const boite = await lien.boundingBox();
          expect(boite!.x).toBeGreaterThanOrEqual(0);
          expect(boite!.x + boite!.width).toBeLessThanOrEqual(largeur);
          expect(boite!.height).toBeGreaterThanOrEqual(44);
          await lien.focus();
          await expect(lien).toBeFocused();
        }
      }
    }
  },
);

test('divisions : noms longs et chemin complet restent lisibles dans le cadre', async ({
  page,
}) => {
  await page.goto('/ecoles/pointe-noire/');
  await page.evaluate(() => document.fonts.ready);
  const nom = `Ville${'Exemple'.repeat(18)}`;
  await page.getByRole('heading', { level: 1 }).evaluate((e, nom) => {
    e.textContent = nom;
  }, nom);
  await page
    .locator('.zone-nom')
    .first()
    .evaluate((e) => {
      e.textContent = `Quartier${'Exemple'.repeat(18)}`;
    });
  await page.locator('.titre-vue .texte-doux span').evaluate((e) => {
    e.textContent = `Département${'Exemple'.repeat(18)} › Congo-Brazzaville`;
  });
  await aucunDefilementDeCote(page, 'noms longs des divisions');
  await expect(page.getByRole('heading', { name: nom, exact: true })).toBeVisible();
  for (const cible of await page.locator('main .titre-vue, main .zone').all()) {
    expect(await cible.evaluate((e) => e.scrollWidth <= e.clientWidth)).toBe(true);
  }
});

test('décision : attente explicite, choix protégés et message conservé après une coupure', async ({
  page,
  context,
}) => {
  await context.grantPermissions(['geolocation']);
  await uneFicheEnvoyee(page, context);
  await ouvrirLaFiche(page);
  await fermerContacts(page);
  await page.getByRole('button', { name: 'Demander une correction', exact: true }).click();
  await page.getByLabel('Motif', { exact: true }).selectOption('autre');
  const message = page.getByLabel('Message au relais', { exact: false });
  await message.fill('Reprenez la photo de face, sans enfant.');
  await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '1000'));
  await context.setOffline(true);
  await page.getByRole('button', { name: 'Envoyer la demande', exact: true }).click();
  const attente = page.getByRole('button', { name: 'Envoi de la demande…', exact: true });
  await expect(attente).toBeDisabled();
  await expect(attente).toHaveAttribute('aria-busy', 'true');
  await expect(message).toBeDisabled();
  await expect(page.getByRole('alert')).toBeVisible();
  await expect(message).toHaveValue('Reprenez la photo de face, sans enfant.');
  await expect(message).toBeEnabled();
  await context.setOffline(false);
  await page.getByRole('button', { name: 'Envoyer la demande', exact: true }).click();
  await expect(page.getByRole('status')).toContainText('correction part au relais');
});

test('contacts : enregistrement et confirmation de fonction montrent leur attente sans perdre la saisie', async ({
  page,
  context,
}) => {
  await context.grantPermissions(['geolocation']);
  await uneFicheEnvoyee(page, context);
  await ouvrirLaFiche(page);
  await ouvrirContacts(page);
  await page.getByRole('button', { name: 'Ajouter une personne', exact: true }).click();
  const formulaire = page.getByRole('form', { name: 'Nouvelle personne' });
  await formulaire.getByLabel('Fonction', { exact: true }).selectOption('directeur');
  const note = formulaire.getByRole('textbox', { name: /^Note/ });
  await note.fill('À rappeler demain.');
  await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '1000'));
  await context.setOffline(true);
  await formulaire.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(
    formulaire.getByRole('button', { name: 'Enregistrement…', exact: true }),
  ).toBeDisabled();
  await expect(formulaire.getByRole('button', { name: 'Annuler', exact: true })).toBeDisabled();
  await expect(note).toBeDisabled();
  await expect(
    page.getByRole('dialog', { name: 'Contact et échanges avec la direction' }).getByRole('alert'),
  ).toBeVisible();
  await expect(note).toHaveValue('À rappeler demain.');
  await context.setOffline(false);
  await formulaire.getByRole('button', { name: 'Enregistrer', exact: true }).click();
  await expect(formulaire).toHaveCount(0);
  const pont = page.getByRole('region', { name: 'Écrire à la direction' });
  await context.setOffline(true);
  await pont.getByRole('button', { name: 'Confirmer sa fonction', exact: true }).click();
  await expect(pont.getByRole('button', { name: 'Confirmation…', exact: true })).toBeDisabled();
  await expect(pont.getByLabel('Fonction de la personne qui a répondu')).toBeDisabled();
  await expect(pont.getByRole('alert')).toBeVisible();
  await context.setOffline(false);
  await pont.getByRole('button', { name: 'Confirmer sa fonction', exact: true }).click();
  await expect(pont.getByText('Fonction confirmée', { exact: true })).toBeVisible();
});

test('nouvelle école : corriger avant d’accepter, conserver l’original et reprendre après une coupure', async ({
  page,
  context,
}) => {
  await context.grantPermissions(['geolocation']);
  await uneFicheEnvoyee(page, context);
  await ouvrirLaFiche(page);
  await page.getByRole('button', { name: 'Corriger le type' }).click();
  const edition = page.getByRole('form', { name: 'Corriger avant d’accepter' });
  await expect(edition.getByLabel('Nom', { exact: true })).toBeFocused();
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(
    true,
  );
  const accepter = page.getByRole('button', { name: 'Accepter', exact: true });
  await edition.getByLabel('Nom', { exact: true }).fill('');
  await edition.getByRole('button', { name: 'Utiliser ces valeurs' }).click();
  await expect(edition.getByText('Écris le nom de l’école.')).toBeVisible();
  await edition.getByLabel('Nom', { exact: true }).fill('[École corrigée]');
  await edition.getByLabel("Type d'école").selectOption('publique');
  const niveaux = edition.getByRole('group', { name: 'Niveaux', exact: true });
  await niveaux.getByRole('button', { name: 'Primaire', exact: true }).click();
  await niveaux.getByRole('button', { name: 'Collège', exact: true }).click();
  await edition.getByLabel('Repère', { exact: false }).fill('En face du marché');
  await edition.getByLabel("Numéro sur l'enseigne").fill('06 123 45 67');
  // Ticket 236 : le sigle, et l'e-mail lu sur l'enseigne, qui reste privé.
  await edition.getByLabel(/^Sigle/).fill('EC');
  await edition.getByLabel(/^E-mail lu sur l’enseigne/).fill('contact@exemple.cg');
  await edition.getByRole('button', { name: 'Utiliser ces valeurs' }).click();
  // Planche : les faits montrent les valeurs retenues ; le relevé du relais reste lisible.
  const retenues = page.getByRole('region', { name: 'Partie publique' });
  await expect(retenues).toContainText('[École corrigée]');
  await expect(retenues).toContainText('Relevé : [École 1]');
  // Ticket 236 : « Où » dit le repère corrigé, plus celui du relevé.
  await expect(retenues).toContainText('repère : En face du marché');
  await expect(retenues).toContainText('E-mail (privé, jamais publié)');
  await expect(retenues).toContainText('Collège');
  await context.setOffline(true);
  await accepter.click();
  await expect(page.getByRole('alert')).toBeVisible();
  await expect(retenues).toContainText('[École corrigée]');
  await context.setOffline(false);
  await accepter.click();
  await expect(page.getByRole('status')).toContainText('prête');
  await page.getByRole('button', { name: 'Décidées', exact: true }).click();
  await page.getByRole('link', { name: /\[École 1\]/ }).click();
  // Une fois décidée, la fiche montre ce qui a été retenu.
  await expect(page.getByRole('region', { name: 'Partie publique' })).toContainText(
    'repère : En face du marché',
  );
  await ouvrirLesEcoles(page);
  await expect(page.getByRole('heading', { name: 'Écoles', exact: true })).toBeVisible();
  await expect(page.getByText('[École corrigée]', { exact: true }).first()).toBeVisible();
  const catalogue = await page.evaluate(() => {
    const e = JSON.parse(localStorage.getItem('ntanova-faux-serveur') ?? '{}') as {
      campus: Record<string, { nom: string }>;
    };
    return Object.values(e.campus).find((c) => c.nom === '[École corrigée]');
  });
  expect(catalogue).toMatchObject({
    publication: 'prete',
    niveaux: ['college'],
    typeEcole: 'publique',
    numeroEnseigne: '242061234567',
    repere: 'En face du marché',
    sigle: 'EC',
  });
  expect(
    await page.evaluate(() => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-serveur') ?? '{}') as {
        contacts: Record<string, { genre?: string; email?: string }>;
      };
      return Object.values(e.contacts).filter((c) => c.genre === 'email_ecole');
    }),
  ).toEqual([expect.objectContaining({ email: 'contact@exemple.cg' })]);
});

test('nouvelle école : annuler une saisie ou reprendre le relevé ne conserve aucune correction', async ({
  page,
  context,
}) => {
  await context.grantPermissions(['geolocation']);
  await uneFicheEnvoyee(page, context);
  await ouvrirLaFiche(page);
  const ouvrir = page.getByRole('button', { name: 'Corriger le type' });
  await ouvrir.click();
  const edition = page.getByRole('form', { name: 'Corriger avant d’accepter' });
  await edition.getByLabel('Nom', { exact: true }).fill('[Nom abandonné]');
  await page.getByRole('button', { name: 'Annuler', exact: true }).click();
  await expect(page.getByRole('region', { name: 'Partie publique' })).toContainText('[École 1]');
  await ouvrir.click();
  await expect(edition.getByLabel('Nom', { exact: true })).toHaveValue('[École 1]');
  await edition.getByLabel('Nom', { exact: true }).fill('[Nom temporaire]');
  await edition.getByRole('button', { name: 'Utiliser ces valeurs' }).click();
  await expect(page.getByRole('region', { name: 'Partie publique' })).toContainText(
    '[Nom temporaire]',
  );
  await ouvrir.click();
  await page.getByRole('button', { name: 'Reprendre les valeurs du relais' }).click();
  await expect(page.getByRole('region', { name: 'Partie publique' })).toContainText('[École 1]');
  await fermerContacts(page);
  await page.getByRole('button', { name: 'Accepter', exact: true }).click();
  await expect(page.getByRole('status')).toContainText('prête');
});

for (const [cas, chemin] of [
  ['terrain partiel', '/ecoles/groupe-scolaire-exemple-904316/'],
  ['fiche complète', '/ecoles/complexe-scolaire-exemple-482913/'],
  ['plusieurs sites', '/ecoles/groupe-scolaire-exemple-158427/'],
]) {
  test(`fiche refondue : ${cas}, lecture et actions sans débordement`, async ({ page }) => {
    await page.goto(chemin!);
    await expect(page.locator('.manque, .pastilles-vides')).toHaveCount(0);
    await expect(page.locator('.preuves')).not.toContainText('jeune');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
      page.viewportSize()!.width,
    );
    for (const a of await page.locator('.fiche-actions a').all()) {
      const b = await a.boundingBox();
      expect(b!.height).toBeGreaterThanOrEqual(44);
      expect(await a.evaluate((e) => e.scrollWidth <= e.clientWidth)).toBe(true);
    }
    await page.screenshot({
      path: `captures/fiches/${cas}-${page.viewportSize()!.width}.png`,
      fullPage: true,
      // À l'échelle de la page : au triple, une fiche longue dépasse les 8 192 px du rendu logiciel de ce fichier.
      scale: 'css',
    });
    // v2 (13/11) : sur téléphone, une seule colonne dans l'ordre du canevas (`o-…`) ; sur ordinateur, le côté à droite.
    if (page.viewportSize()!.width < 1024) {
      const blocs = await page.locator('.fiche-corps [class*="o-"]').evaluateAll((els) =>
        els
          .map((e) => ({
            rang: Number(/\bo-(\d+)\b/.exec(e.className)?.[1] ?? -1),
            y: e.getBoundingClientRect().top,
          }))
          .filter((b) => b.rang >= 0)
          .sort((a, b) => a.y - b.y)
          .map((b) => b.rang),
      );
      expect(blocs.length).toBeGreaterThan(2);
      expect(blocs).toEqual([...blocs].sort((a, b) => a - b));
    } else {
      const cote = await page.locator('.fiche-cote').boundingBox();
      const principal = await page.locator('.fiche-principale').boundingBox();
      expect(cote!.x).toBeGreaterThan(principal!.x + principal!.width);
    }
    if (cas === 'terrain partiel') {
      await expect(page.locator('.proprietes .libelle')).toContainText(['Langue d’enseignement']);
      await expect(page.locator('.proprietes')).toContainText('Français');
      // Lot 4 : la photo d'enseigne est la couverture, plus une photo dans la fiche.
      await expect(page.locator('.fiche-couverture img')).toBeVisible();
      await expect(page.locator('.preuve-direction')).toHaveCount(0);
      await expect(page.getByRole('region', { name: 'Frais déclarés par l’école' })).toHaveCount(0);
    }
    if (cas === 'plusieurs sites') {
      // v2 (13/11) : « Les 2 sites de l'école », une carte par site, celle où l'on est d'abord.
      const sites = page.getByRole('region', { name: 'Les sites de l’école' });
      await expect(sites.getByRole('link')).toHaveCount(2);
      await expect(sites.getByRole('link').first()).toHaveAttribute('aria-current', 'page');
      await sites.getByRole('link', { name: /Campus de Mongo-Mpoukou/ }).click();
      await expect(page.locator('.etiquette-campus')).toHaveText('Campus de Mongo-Mpoukou');
    }
    if (cas === 'fiche complète') {
      // Lot 4 (16/11) : la photo d'enseigne devient la couverture, au-dessus du nom ; elle ne revient pas dans la fiche.
      const image = await page.locator('.fiche-couverture img').boundingBox();
      const titre = await page.locator('.fiche h1').boundingBox();
      expect(image!.y).toBeLessThan(titre!.y);
      await expect(page.locator('.photo-ecole')).toHaveCount(0);
      await expect(page.getByRole('region', { name: 'Frais déclarés par l’école' })).toBeVisible();
    }
  });
}
