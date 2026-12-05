import { expect, test, type Page } from '@playwright/test';
import { ouvrirEcranAdmin, seConnecter, texteDuMenu } from './aides';

// Lot C des retours du 03/12 : « Utilisateurs » dans l'administration, sur le faux serveur et ses personnes fictives (un
// compte simple, un ancien relais d'origine à vérifier, une candidate datée, deux homonymes, une administratrice, un relais
// mandaté par deux écoles). Ce faux ne prouve pas les droits : la base les prouve
// (`supabase/tests/utilisateurs_admin.supabase.test.sql`) et la vraie API aussi (`outils/recette/exercice-utilisateurs.mjs`).
const CODE = '123456';

/** Connecté à l'administration, la session déjà passée en `aal2` (un appareil vérifié). */
async function adminVerifie(page: Page, adresse = '/admin/#utilisateurs', depart = '/admin/') {
  await seConnecter(page, depart);
  // La connexion est enregistrée : l'administration est ouverte avant qu'on recharge.
  await expect(
    page
      .getByRole('link', { name: /^Aujourd’hui/ })
      .filter({ visible: true })
      .first(),
  ).toBeVisible();
  await page.evaluate(() =>
    localStorage.setItem(
      'ntanova-faux-double',
      JSON.stringify({
        exige: false,
        niveau: 'aal2',
        facteurs: [{ id: 'f1', nom: 'Téléphone', verifie: true }],
      }),
    ),
  );
  await page.goto(adresse);
  await page.reload();
  await expect(
    page
      .getByRole('link', { name: /^Aujourd’hui/ })
      .filter({ visible: true })
      .first(),
  ).toBeVisible();
}

const personnes = (page: Page) =>
  page.getByRole('list', { name: 'Personnes' }).getByRole('listitem');
const ligne = (page: Page, texte: string | RegExp) => personnes(page).filter({ hasText: texte });
const chercher = async (page: Page, texte: string) => {
  await page.getByLabel('Nom ou adresse').fill(texte);
  await page.getByRole('button', { name: 'Chercher' }).click();
};
const filtre = (page: Page, nom: string) =>
  page.getByRole('group', { name: 'Filtrer' }).getByRole('button', { name: new RegExp(`^${nom}`) });

test.describe('Utilisateurs dans l’administration', () => {
  test('sans second facteur : rien n’est lu, l’écran mène au code, puis la liste s’ouvre', async ({
    page,
  }) => {
    await seConnecter(page, '/admin/');
    await ouvrirEcranAdmin(page, 'Utilisateurs');
    await expect(
      page.getByText('Les comptes des personnes se lisent avec la double vérification.'),
    ).toBeVisible();
    await expect(page.getByRole('list', { name: 'Personnes' })).toHaveCount(0);
    await expect(page.getByLabel('Nom ou adresse')).toHaveCount(0);

    await page.getByRole('button', { name: 'Saisir le code de mon application' }).click();
    await expect(
      page.getByRole('heading', { name: 'Double vérification', level: 1 }),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Afficher le code QR' }).click();
    await page.getByLabel('Code à six chiffres').fill(CODE);
    await page.getByRole('button', { name: 'Confirmer' }).click();
    await expect(ligne(page, 'ada@exemple.test')).toBeVisible();
  });

  test('une ligne par personne, recherche, filtres, fiche et retour : téléphone 360 × 640', async ({
    page,
  }) => {
    await page.setViewportSize({ width: 360, height: 640 });
    await adminVerifie(page, '/admin/');
    await ouvrirEcranAdmin(page, 'Utilisateurs');
    await expect(page).toHaveURL(/#utilisateurs$/);

    // Rémi, relais et mandaté par deux écoles : une seule ligne, ses accès cumulés.
    await expect(ligne(page, 'remi@exemple.test')).toHaveCount(1);
    await expect(ligne(page, 'remi@exemple.test')).toContainText('Relais actif');
    await expect(ligne(page, 'remi@exemple.test')).toContainText('2 écoles');
    await expect(ligne(page, 'zoe@exemple.test')).toContainText('Sans accès');
    await expect(ligne(page, 'ada@exemple.test')).toContainText('Administration');
    await expect(ligne(page, 'bruno@exemple.test')).toContainText('Origine à vérifier');
    await expect(ligne(page, 'claire@exemple.test')).not.toContainText('Origine à vérifier');

    // Deux homonymes, distingués par leur adresse ; la recherche ne va jamais dans l'adresse de la page.
    await chercher(page, '  jean   EXEMPLE ');
    await expect(personnes(page)).toHaveCount(2);
    await expect(ligne(page, 'jean.exemple@exemple.test')).toBeVisible();
    await expect(ligne(page, 'j.exemple@exemple.test')).toBeVisible();
    expect(page.url()).not.toMatch(/jean|exemple/i);
    await chercher(page, 'quelqu’un qui n’existe pas');
    await expect(page.getByText('Personne ne correspond à cette recherche.')).toBeVisible();
    await expect(page.getByRole('list', { name: 'Personnes' })).toHaveCount(0);

    // Les filtres se recoupent : Rémi est dans « Relais actifs » et dans « Avec école ».
    await chercher(page, '');
    await filtre(page, 'Avec école').click();
    await expect(personnes(page)).toHaveCount(1);
    await expect(ligne(page, 'remi@exemple.test')).toBeVisible();
    await filtre(page, 'Relais actifs').click();
    await expect(ligne(page, 'remi@exemple.test')).toBeVisible();
    await filtre(page, 'Sans accès').click();
    await expect(personnes(page)).toHaveCount(3);
    await filtre(page, 'Administration').click();
    await expect(ligne(page, 'ada@exemple.test')).toBeVisible();
    await expect(ligne(page, 'remi@exemple.test')).toHaveCount(0);

    // Candidatures : l'ancienne inscription dit « Origine à vérifier », la fiche l'explique ; retour à la liste, filtre gardé.
    await filtre(page, 'Candidatures relais').click();
    await ligne(page, 'bruno@exemple.test').getByRole('link').click();
    await expect(page).toHaveURL(/#utilisateurs\/[0-9a-f-]{36}$/);
    const ficheBruno = new URL(page.url()).hash;
    const relais = page.getByRole('region', { name: 'Relais' });
    await expect(relais.getByText('Origine à vérifier')).toBeVisible();
    await expect(
      relais.getByText(/ne dit pas que la personne a demandé à être relais/),
    ).toBeVisible();
    await page.goBack();
    await expect(filtre(page, 'Candidatures relais')).toHaveAttribute('aria-pressed', 'true');
    await expect(ligne(page, 'bruno@exemple.test').getByRole('link')).toBeFocused();

    // Claire, candidate datée : l'effet exact de l'activation, rien d'autre ne change.
    await ligne(page, 'claire@exemple.test').getByRole('link').click();
    await expect(relais.getByText('Candidature envoyée le 3 décembre 2026')).toBeVisible();
    await expect(relais.getByText(/lui ouvre l’espace relais/)).toBeVisible();
    await relais.getByRole('button', { name: 'Activer comme relais' }).click();
    await expect(page.getByRole('status').filter({ hasText: 'est relais actif' })).toBeVisible();
    await expect(relais.getByText('Relais actif')).toBeVisible();
    await expect(relais.getByText('Activé le')).toBeVisible();
    await expect(relais.getByText('Candidature envoyée le 3 décembre 2026')).toBeVisible();
    await expect(relais.getByText('Sans lot')).toBeVisible();
    await expect(page.getByRole('region', { name: 'Écoles' })).toContainText(
      'Aucun accès à une école',
    );
    await expect(page.getByRole('region', { name: 'Compte' })).not.toContainText('Administration');

    // D'une fiche à une autre sans repasser par la liste : rien de la précédente ne reste (bandeau, état).
    await page.evaluate((h) => (location.hash = h), ficheBruno);
    await expect(page.getByRole('heading', { name: 'Bruno Exemple', level: 1 })).toBeVisible();
    await expect(page.getByRole('status').filter({ hasText: 'est relais actif' })).toHaveCount(0);

    // Le geste réussit, puis la relecture tombe sur un hoquet du réseau : la fiche et la confirmation restent.
    await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '1500'));
    await relais.getByRole('button', { name: 'Écarter' }).click();
    await page.waitForFunction(() =>
      (
        JSON.parse(localStorage.getItem('ntanova-faux-utilisateurs') ?? '[]') as {
          nom: string;
          relais: { statut: string } | null;
        }[]
      ).some((f) => f.nom === 'Bruno Exemple' && f.relais?.statut === 'suspendu'),
    );
    await page.context().setOffline(true);
    await expect(page.getByRole('status').filter({ hasText: 'est écarté' })).toBeVisible();
    await expect(page.getByText(/La fiche n’a pas pu être relue/)).toBeVisible();
    await expect(relais).toBeVisible();
    await page.context().setOffline(false);
    await page.evaluate(() => localStorage.removeItem('ntanova-faux-latence'));

    // La fiche n'a pas de défilement horizontal au téléphone.
    const deborde = await page.evaluate(() => document.documentElement.scrollWidth > innerWidth);
    expect(deborde).toBe(false);
  });

  test('la fiche réunit relais et écoles ; l’administration se lit seulement ; depuis Relais, la même fiche', async ({
    page,
  }) => {
    // Le scénario des planches : des écoles existent, l'accès de la première s'ouvre depuis la fiche.
    await adminVerifie(page, '/admin/#utilisateurs', '/admin/?scenario=admin');
    await chercher(page, 'remi');
    await ligne(page, 'remi@exemple.test').getByRole('link').click();
    // Relais activé avant que la candidature soit exigée : une mention neutre, pas d'avertissement.
    const relaisRemi = page.getByRole('region', { name: 'Relais' });
    await expect(relaisRemi).toContainText('Inscrit avant la candidature exigée');
    await expect(relaisRemi).not.toContainText('Origine à vérifier');
    await expect(relaisRemi).not.toContainText('Vérifie avec elle');
    const ecoles = page.getByRole('region', { name: 'Écoles' });
    await expect(ecoles.getByRole('listitem')).toHaveCount(2);
    await expect(ecoles).toContainText('Tout l’établissement');
    // Suspendre un accès d'école : un motif, puis l'état se relit.
    await ecoles.getByRole('button', { name: 'Suspendre' }).first().click();
    await page.getByLabel('Pourquoi').fill('Essai du lot C');
    await page.getByRole('button', { name: 'Suspendre', exact: true }).last().click();
    await expect(
      page.getByRole('status').filter({ hasText: 'L’accès est suspendu.' }),
    ).toBeVisible();
    await expect(ecoles.getByText(/^Suspendu le/)).toBeVisible();
    // Une école suspendue n'est pas montrée comme un accès actif.
    const compteRemi = page.getByRole('region', { name: 'Compte' });
    await expect(compteRemi.getByText('1 école', { exact: true })).toBeVisible();
    await expect(compteRemi.getByText('1 école (suspendue)')).toBeVisible();
    // Retirer l'autre accès : il passe dans les anciens, « clos le » (retiré ou quitté par la personne).
    await ecoles.getByRole('button', { name: 'Retirer' }).last().click();
    await page.getByLabel('Pourquoi').fill('Essai du lot C');
    await page.getByRole('button', { name: 'Retirer', exact: true }).last().click();
    await expect(page.getByRole('status').filter({ hasText: 'L’accès est retiré.' })).toBeVisible();
    await ecoles.getByText('1 ancien accès').click();
    await expect(ecoles.getByText(/clos le/)).toBeVisible();
    // L'accès scolaire concerné s'ouvre depuis la fiche : l'école, « Accès de l'école » déjà ouvert.
    await ecoles.getByRole('link', { name: 'Accès de l’école' }).first().click();
    await expect(page).toHaveURL(/#ecoles\/fiche\/[^/]+\/acces$/);
    await expect(page.getByRole('dialog', { name: /^Accès de l’école/ })).toBeVisible();

    await page.goto('/admin/#utilisateurs');
    await chercher(page, 'ada@');
    await ligne(page, 'ada@exemple.test').getByRole('link').click();
    const compte = page.getByRole('region', { name: 'Compte' });
    await expect(compte.getByText(/Lecture seule/)).toBeVisible();
    await expect(compte.getByRole('button')).toHaveCount(0);

    // Depuis « Relais », « Voir son compte » mène à la même fiche.
    await ouvrirEcranAdmin(page, 'Relais');
    await page.getByRole('link', { name: 'Voir son compte' }).first().click();
    await expect(page).toHaveURL(/#utilisateurs\/[0-9a-f-]{36}$/);
    // Ce relais du faux serveur n'a pas de candidature datée : un ancien compte, pas une candidature (PR 285).
    await expect(page.getByRole('region', { name: 'Relais' })).toContainText('Relais en attente');
  });

  test('ordinateur 1 280 × 800 : dans le volet, liste et fiche lisibles, retour à la liste', async ({
    page,
  }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await adminVerifie(page, '/admin/');
    await page
      .getByRole('link', { name: /^Utilisateurs/ })
      .filter({ visible: true })
      .click();
    await expect(page.getByRole('heading', { name: 'Utilisateurs', level: 1 })).toBeVisible();
    await filtre(page, 'Sans accès').click();
    await ligne(page, 'zoe@exemple.test').getByRole('link').click();
    await expect(page.getByRole('heading', { name: 'Zoé Exemple', level: 1 })).toBeVisible();
    await expect(page.getByRole('region', { name: 'Relais' })).toContainText('Pas relais');
    await page.getByRole('link', { name: '← Retour aux utilisateurs' }).click();
    await expect(filtre(page, 'Sans accès')).toHaveAttribute('aria-pressed', 'true');
    const deborde = await page.evaluate(() => document.documentElement.scrollWidth > innerWidth);
    expect(deborde).toBe(false);
  });

  test('« Candidatures » (K2, 04/12) ouvre la liste filtrée, sans changer le filtre gardé d’« Utilisateurs »', async ({
    page,
  }) => {
    await adminVerifie(page, '/admin/');
    await ouvrirEcranAdmin(page, 'Candidatures');
    await expect(page.getByRole('heading', { name: 'Candidatures', level: 1 })).toBeAttached();
    await expect(filtre(page, 'Candidatures relais')).toHaveAttribute('aria-pressed', 'true');
    await ligne(page, 'claire@exemple.test').getByRole('link').click();
    await expect(page).toHaveURL(/#utilisateurs\/[0-9a-f-]{36}$/);
    // « Utilisateurs » repart de « Tous » : le filtre des candidatures n'y a rien laissé.
    await page.goto('/admin/#utilisateurs');
    await expect(filtre(page, 'Tous')).toHaveAttribute('aria-pressed', 'true');
  });

  // PR 285 (consigne du 05/12) : une candidature datée (Claire) et un ancien compte relais en attente dont l'origine reste
  // à vérifier (Bruno). Le compteur du menu et celui d'Aujourd'hui valent le nombre de lignes de la liste qu'ils ouvrent ;
  // chaque ligne dit le geste attendu. Au téléphone (375 px : barre du bas) et à l'ordinateur (1 280 px : volet).
  for (const [largeur, hauteur] of [
    [375, 812],
    [1280, 800],
  ] as const) {
    test(`« Candidatures » à ${largeur} px : compteurs égaux à la liste, un geste par ligne`, async ({
      page,
    }) => {
      await page.setViewportSize({ width: largeur, height: hauteur });
      await adminVerifie(page, '/admin/');
      const carte = page
        .getByRole('region', { name: 'Ce qui t’attend' })
        .getByRole('link', { name: /relais en attente d’activation/ });
      await expect(carte).toBeVisible();
      const surAujourdhui = Number(await carte.locator('span').first().textContent());
      await expect.poll(async () => /\d/.test(await texteDuMenu(page, 'Candidatures'))).toBe(true);
      const auMenu = Number((await texteDuMenu(page, 'Candidatures')).match(/\d+/)?.[0]);
      expect(surAujourdhui).toBe(auMenu);

      await carte.click();
      await expect(page.getByRole('heading', { name: 'Candidatures', level: 1 })).toBeAttached();
      await expect(page.getByRole('status').filter({ hasText: /personnes?$/ })).toHaveText(
        `${auMenu} personne${auMenu > 1 ? 's' : ''}`,
      );
      await expect(personnes(page)).toHaveCount(auMenu);
      await expect(filtre(page, 'Candidatures relais')).toContainText(String(auMenu));

      const claire = ligne(page, 'claire@exemple.test');
      const bruno = ligne(page, 'bruno@exemple.test');
      await expect(claire).toContainText('Candidature relais');
      await expect(claire).toContainText('À faire : activer');
      await expect(bruno).toContainText('Origine à vérifier');
      await expect(bruno).toContainText('À faire : vérifier l’origine');
      // Bruno n'a rien demandé : il n'est pas dit « Candidature relais ».
      await expect(bruno).not.toContainText('Candidature relais');
      const deborde = await page.evaluate(() => document.documentElement.scrollWidth > innerWidth);
      expect(deborde).toBe(false);

      // Claire activée depuis sa fiche : le menu se relit et vaut encore la liste qu'il ouvre.
      await claire.getByRole('link').click();
      const relais = page.getByRole('region', { name: 'Relais' });
      await expect(relais).toContainText('À faire : activer');
      await relais.getByRole('button', { name: 'Activer comme relais' }).click();
      await expect(page.getByRole('status').filter({ hasText: 'est relais actif' })).toBeVisible();
      await expect
        .poll(async () => (await texteDuMenu(page, 'Candidatures')).match(/\d+/)?.[0])
        .toBe(String(auMenu - 1));
      await page.goto('/admin/#candidatures');
      await expect(personnes(page)).toHaveCount(auMenu - 1);
      await expect(bruno).toContainText('À faire : vérifier l’origine');
    });
  }
});
