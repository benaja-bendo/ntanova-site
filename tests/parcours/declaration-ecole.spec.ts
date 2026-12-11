import { expect, test } from '@playwright/test';
import { ouvrirFiche, seConnecter, toutesLesEcoles } from './aides';

test('déclaration école : date et transmission explicites, brouillon et origine conservés', async ({
  page,
}) => {
  await seConnecter(page, '/admin/#ecoles');
  await toutesLesEcoles(page);
  await page
    .getByRole('button', { name: 'Ajouter une école', exact: true })
    .filter({ visible: true })
    .click();
  await page.getByRole('button', { name: 'Déclaration d’une école', exact: true }).click();
  const f = page.getByRole('form', { name: 'Ajouter une école' });
  await expect(f.getByLabel('Date de déclaration de l’école')).toHaveValue('');
  await expect(
    f.getByRole('checkbox', { name: 'L’école a transmis ces informations pour publication.' }),
  ).not.toBeChecked();
  await expect(f.getByLabel("Numéro sur l'enseigne")).toHaveCount(0);
  await f.getByLabel('Nom de l’école', { exact: true }).fill('[École déclarée Exemple]');
  await f.getByRole('button', { name: 'Ajouter l’école', exact: true }).click();
  await expect(f).toContainText('Indique une date réelle');
  await f.getByLabel('Date de déclaration de l’école').fill('2026-11-01');
  await f
    .getByRole('checkbox', { name: 'L’école a transmis ces informations pour publication.' })
    .check();
  await f.getByRole('button', { name: 'Ajouter l’école', exact: true }).click();
  const row = page.getByRole('row', { name: /\[École déclarée Exemple\]/ });
  await expect(row).toContainText(/Sans position|Pas sur la carte/);
  await expect(row).not.toContainText('Publiée');
  await expect(row).not.toContainText('vérifiée par la direction');
  // Planche : l'origine datée se lit dans l'historique de la fiche.
  await page.reload();
  await toutesLesEcoles(page);
  await ouvrirFiche(row);
  const fiche = page.getByRole('article', { name: 'Fiche de [École déclarée Exemple]' });
  await expect(fiche.getByRole('region', { name: 'Historique' }).first()).toContainText(
    'Déclarée par l’école',
  );
  await expect(fiche).not.toContainText('vérifiée par la direction');
});
test('public : origine déclarée datée, sans preuve terrain et porte ouverte au Congo', async ({
  page,
}) => {
  await page.goto('/ecoles/ecole-de-brazzaville-exemple-731590/');
  await expect(page.getByText('Déclarée par l’école · 1 nov. 2026', { exact: true })).toBeVisible();
  await expect(page.locator('.preuves')).not.toContainText('Vue sur place');
  await expect(page.getByText('Confirmée par la direction', { exact: true })).toHaveCount(0);
  await page.goto('/pour-les-ecoles/#referencer');
  // Lot 5 de la refonte (25/11) : l'ancre reste, sur « Ajouter mon école » ; confirmer sa fiche est une démarche à part.
  const section = page.getByRole('region', { name: /Votre école n.est pas encore sur NTanova/ });
  await expect(section).toBeInViewport();
  await expect(section).toContainText('Partout au Congo-Brazzaville');
  await expect(section).toContainText('ne publie pas automatiquement');
  await expect(section.getByRole('link', { name: 'Ajouter mon école' })).toHaveAttribute(
    'href',
    /wa.me/,
  );
});

// 11/12 : la mention « Déclarée par l'école » se pose aussi sur une fiche qui existe déjà (ajoutée par NTanova), sans la recréer.
test('déclaration sur une fiche existante : la mention se pose, une seule fois, sans rien publier', async ({
  page,
}) => {
  await seConnecter(page, '/admin/#ecoles');
  await toutesLesEcoles(page);
  await page
    .getByRole('button', { name: 'Ajouter une école', exact: true })
    .filter({ visible: true })
    .click();
  const f = page.getByRole('form', { name: 'Ajouter une école' });
  await f.getByLabel('Nom de l’école', { exact: true }).fill('[École ajoutée puis déclarée]');
  await f.getByRole('button', { name: 'Ajouter l’école', exact: true }).click();
  const row = page.getByRole('row', { name: /\[École ajoutée puis déclarée\]/ });
  await expect(row).toBeVisible();
  await ouvrirFiche(row);
  const fiche = page.getByRole('article', { name: 'Fiche de [École ajoutée puis déclarée]' });
  await expect(fiche.getByRole('region', { name: 'Historique' }).first()).not.toContainText(
    'Déclarée par l’école',
  );
  // Ajoutée par NTanova, ni passée par un relais ni confirmée : la visite sur place manque.
  await expect(fiche.getByRole('region', { name: 'À compléter' })).toContainText(
    'Visite sur place',
  );

  const ouvrirLeMenu = () =>
    page
      .locator('summary[aria-label^="Autres actions pour "]')
      .filter({ visible: true })
      .first()
      .click();
  const geste = () =>
    page
      .getByRole('button', { name: 'L’école a transmis ses informations', exact: true })
      .filter({ visible: true });
  await ouvrirLeMenu();
  await geste().click();
  const formulaire = page.getByRole('form', {
    name: 'L’école a transmis ses informations : [École ajoutée puis déclarée]',
  });
  // Rien sans date ni confirmation ; la mention « Confirmée par la direction » demande en plus l'accord daté, dit dans le tiroir.
  await expect(formulaire).toContainText('Confirmée par la direction');
  await expect(formulaire).toContainText('accord daté de la direction');
  await formulaire.getByRole('button', { name: 'Noter la déclaration de l’école' }).click();
  await expect(
    page.getByRole('alert').filter({ hasText: 'Indique une date réelle' }),
  ).toBeVisible();
  await formulaire.getByLabel('Date de déclaration de l’école').fill('2026-12-11');
  await formulaire
    .getByRole('checkbox', { name: 'L’école a transmis ces informations pour publication.' })
    .check();
  await formulaire.getByRole('button', { name: 'Noter la déclaration de l’école' }).click();
  await expect(page.getByRole('status').first()).toContainText('Déclarée par l’école');

  // Une seule fois : le geste n'est plus proposé, la fiche porte la mention datée, rien n'est publié ni « confirmé ».
  // Rechargée à l'adresse de la fiche : l'état vient du serveur, pas de l'écran.
  await page.reload();
  await expect(
    page
      .getByRole('article', { name: 'Fiche de [École ajoutée puis déclarée]' })
      .getByRole('region', { name: 'Historique' })
      .first(),
  ).toContainText('Déclarée par l’école');
  await ouvrirLeMenu();
  await expect(geste()).toHaveCount(0);
  await expect(
    page.getByRole('article', { name: /Fiche de \[École ajoutée puis déclarée\]/ }),
  ).not.toContainText('vérifiée par la direction');
  // 11/12 : l'école a transmis elle-même ses informations, la visite d'un relais n'est plus un manque.
  await expect(
    page
      .getByRole('article', { name: 'Fiche de [École ajoutée puis déclarée]' })
      .getByRole('region', { name: 'À compléter' }),
  ).not.toContainText('Visite sur place');
});

test('fiche déclarée par l’école : l’accord daté de la direction la confirme, sans relevé de relais', async ({
  page,
}) => {
  await seConnecter(page, '/admin/#ecoles');
  await toutesLesEcoles(page);
  await page
    .getByRole('button', { name: 'Ajouter une école', exact: true })
    .filter({ visible: true })
    .click();
  const f = page.getByRole('form', { name: 'Ajouter une école' });
  await f.getByLabel('Nom de l’école', { exact: true }).fill('[École déclarée puis confirmée]');
  await f.getByRole('button', { name: 'Ajouter l’école', exact: true }).click();
  const row = page.getByRole('row', { name: /\[École déclarée puis confirmée\]/ });
  await expect(row).toBeVisible();
  await ouvrirFiche(row);
  const fiche = () =>
    page.getByRole('article', { name: 'Fiche de [École déclarée puis confirmée]' });

  const ouvrirLeMenu = () =>
    page
      .locator('summary[aria-label^="Autres actions pour "]')
      .filter({ visible: true })
      .first()
      .click();
  const gesteAccord = () =>
    page
      .getByRole('button', { name: 'La direction a donné son accord', exact: true })
      .filter({ visible: true });

  // Ajoutée par NTanova et jamais relevée : le badge garde sa règle, le geste n'est pas proposé.
  await ouvrirLeMenu();
  await expect(gesteAccord()).toHaveCount(0);
  await page
    .getByRole('button', { name: 'L’école a transmis ses informations', exact: true })
    .filter({ visible: true })
    .click();
  const declaration = page.getByRole('form', {
    name: 'L’école a transmis ses informations : [École déclarée puis confirmée]',
  });
  await declaration.getByLabel('Date de déclaration de l’école').fill('2026-12-01');
  await declaration
    .getByRole('checkbox', { name: 'L’école a transmis ces informations pour publication.' })
    .check();
  await declaration.getByRole('button', { name: 'Noter la déclaration de l’école' }).click();
  await expect(page.getByRole('status').first()).toContainText('Déclarée par l’école');

  // Déclarée : le geste apparaît, l'accord se date à la main (jamais « aujourd'hui » d'office).
  await page.reload();
  await ouvrirLeMenu();
  await gesteAccord().click();
  const formulaire = page.getByRole('form', {
    name: 'La direction a donné son accord : [École déclarée puis confirmée]',
  });
  await expect(formulaire.getByLabel('Jour de l’accord de la direction')).toHaveValue('');
  await expect(formulaire).toContainText('l’épingle de la carte reste en tirets');
  await formulaire.getByRole('button', { name: 'Noter l’accord de la direction' }).click();
  await expect(
    page
      .getByRole('alert')
      .filter({ hasText: 'Indique le jour où la direction a donné son accord' }),
  ).toBeVisible();
  await formulaire.getByLabel('Jour de l’accord de la direction').fill('2026-12-02');
  await formulaire.getByLabel('Fonction de la personne').selectOption('directeur');
  await formulaire.getByLabel('Comment l’accord a été donné').selectOption('whatsapp');
  await formulaire.getByRole('button', { name: 'Noter l’accord de la direction' }).click();
  await expect(page.getByRole('status').first()).toContainText(
    'L’accord de la direction est noté au 02/12/2026',
  );

  // Rechargée : l'état vient du serveur. La mention est datée dans l'historique, rien n'est publié, le geste ne revient pas.
  await page.reload();
  await expect(fiche().getByRole('region', { name: 'Historique' }).first()).toContainText(
    '02/12 · Confirmée par la direction',
  );
  await expect(fiche()).not.toContainText('Publiée');
  await ouvrirLeMenu();
  await expect(gesteAccord()).toHaveCount(0);
});
