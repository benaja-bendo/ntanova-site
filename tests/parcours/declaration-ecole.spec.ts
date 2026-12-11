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
  // Rien sans date ni confirmation ; la mention « Confirmée par la direction » garde sa règle, dite dans le tiroir.
  await expect(formulaire).toContainText('Confirmée par la direction');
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
});
