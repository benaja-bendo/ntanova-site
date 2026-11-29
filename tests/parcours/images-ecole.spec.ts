// L'écran des images d'une école (fondateur, 17/11/2026) : cinq défauts vus en ajoutant les 9 photos de La Colombe de Mavie.
// 1. « Changer la couverture » ouvrait le formulaire sur « Galerie » (« Ajouter le logo » aussi).
// 2. Après un envoi, le formulaire ne se vidait qu'à moitié : le fichier restait joint, la liste restait sur une option grisée.
// 3. Le message de réussite se disait deux fois, et suivait sur la fiche d'un autre site.
// 4. La rubrique « Photos » de la fiche ne montrait pas les images ajoutées par l'administration.
// 5. Une seule image par envoi.
import { readFileSync } from 'node:fs';
import { expect, test, type Page } from '@playwright/test';
import {
  ficheOuverte,
  ouvrirFiche,
  ouvrirLesEcoles,
  remplirSansLimite,
  seConnecter,
} from './aides';

const octets = readFileSync(new URL('./fichiers/enseigne.jpg', import.meta.url));
const fichier = (name: string) => ({ name, mimeType: 'image/jpeg', buffer: octets });

async function laFiche(page: Page, nom = '[École à situer]') {
  await ouvrirFiche(page.getByRole('row', { name: new RegExp(nom.replace(/[[\]]/g, '\\$&')) }));
  return ficheOuverte(page);
}

test.beforeEach(async ({ page }) => {
  await seConnecter(page, '/admin/#valider');
  await ouvrirLesEcoles(page);
});

test('1 et 2. « Changer la couverture » ouvre sur Couverture ; après l’envoi le formulaire est vide et sur une place libre', async ({
  page,
}) => {
  test.setTimeout(60_000);
  await laFiche(page);
  await page
    .getByRole('button', { name: 'Changer la couverture' })
    .filter({ visible: true })
    .click();
  const form = page.getByRole('form', { name: 'Ajouter une image' });
  await expect(form.getByLabel('C’est')).toHaveValue('cover');

  await form.getByLabel('Elle montre').selectOption('batiment');
  await form.getByLabel('Le fichier').setInputFiles(fichier('batiment.jpg'));
  await form.getByLabel('Légende').fill('[Le bâtiment]');
  await form.getByLabel(/Sans enfant/).check();
  await form.getByRole('button', { name: 'Ajouter l’image' }).click();
  const images = page.getByRole('region', { name: 'Images de l’école' });
  await expect(images.getByRole('listitem').filter({ hasText: '[Le bâtiment]' })).toContainText(
    'Publique',
  );
  // Tout est vide, et la liste n'est plus sur la couverture, désormais prise.
  await expect(form.getByLabel('C’est')).toHaveValue('gallery');
  await expect(form.getByLabel('Le fichier')).toHaveValue('');
  await expect(form.getByLabel('Légende')).toHaveValue('');
  await expect(form.getByLabel(/Sans enfant/)).not.toBeChecked();
  await expect(form.getByRole('button', { name: 'Ajouter l’image' })).toBeEnabled();

  // « Ajouter le logo » ouvre sur Logo.
  await page.keyboard.press('Escape');
  await page.getByRole('button', { name: 'Ajouter le logo' }).filter({ visible: true }).click();
  await expect(
    page.getByRole('form', { name: 'Ajouter une image' }).getByLabel('C’est'),
  ).toHaveValue('logo');
});

test('3. le message de réussite se dit une fois, et ne suit pas sur une autre fiche', async ({
  page,
}) => {
  test.setTimeout(60_000);
  // Une seconde école, pour passer d'une fiche à l'autre.
  await page
    .getByRole('button', { name: 'Ajouter une école', exact: true })
    .filter({ visible: true })
    .click();
  const creation = page.getByRole('form', { name: 'Ajouter une école' });
  await creation.getByLabel('Nom de l’école').fill('[Autre école]');
  await creation.getByLabel(/^Position/).fill('-4.70000, 11.80000');
  await creation.getByRole('button', { name: 'Ajouter l’école' }).click();
  await expect(page.getByRole('status').first()).toContainText('[Autre école] est ajoutée');

  await laFiche(page);
  await page
    .getByRole('button', { name: 'Changer la couverture' })
    .filter({ visible: true })
    .click();
  const form = page.getByRole('form', { name: 'Ajouter une image' });
  await form.getByLabel('Le fichier').setInputFiles(fichier('cour.jpg'));
  await form.getByRole('button', { name: 'Ajouter l’image' }).click();
  const message = page.getByRole('status').filter({ hasText: 'Image ajoutée' });
  await expect(message.filter({ visible: true })).toHaveCount(1);
  await expect(message).toHaveCount(1);
  await page.keyboard.press('Escape');
  await expect(message).toHaveCount(1);

  // La fiche d'un autre site : plus de message.
  await page.evaluate(() => (location.hash = '#ecoles'));
  await ouvrirFiche(page.getByRole('row', { name: /\[Autre école\]/ }));
  await expect(page.locator('article[aria-label^="Fiche de "]')).not.toHaveAttribute(
    'aria-label',
    'Fiche de [École à situer]',
  );
  await expect(page.getByRole('status').filter({ hasText: 'Image ajoutée' })).toHaveCount(0);
});

test('4 et 5. plusieurs images d’un coup, chacune sa légende ; la rubrique « Photos » de la fiche les montre', async ({
  page,
}) => {
  test.setTimeout(60_000);
  await laFiche(page);
  await page
    .getByRole('button', { name: 'Changer la couverture' })
    .filter({ visible: true })
    .click();
  const form = page.getByRole('form', { name: 'Ajouter une image' });
  await form.getByLabel('C’est').selectOption('gallery');
  await form.getByLabel('Elle montre').selectOption('enseigne');
  await form.getByLabel('Le fichier').setInputFiles([fichier('a.jpg'), fichier('b.jpg')]);
  await form.getByLabel('Légende de a.jpg').fill('[Image A]');
  await form.getByLabel('Légende de b.jpg').fill('[Image B]');
  await form.getByLabel(/Sans enfant/).check();
  await form.getByRole('button', { name: 'Ajouter les 2 images' }).click();
  const images = page.getByRole('region', { name: 'Images de l’école' });
  await expect(images).toContainText('2 sur 12');
  await expect(images.getByRole('listitem').filter({ hasText: '[Image A]' })).toContainText(
    'Publique',
  );
  await expect(images.getByRole('listitem').filter({ hasText: '[Image B]' })).toContainText(
    'Publique',
  );
  await expect(
    page.getByRole('status').filter({ hasText: '2 images ajoutées et publiées' }),
  ).toHaveCount(1);

  await page.keyboard.press('Escape');
  const photos = page.getByRole('region', { name: 'Photos' });
  await expect(photos.getByRole('button', { name: 'Image de la fiche : [Image A]' })).toBeVisible();
  await expect(photos.getByRole('button', { name: 'Image de la fiche : [Image B]' })).toBeVisible();
});

// 29/11 : la base refuse une légende de plus de 60 caractères et une provenance de plus de 300, en anglais. L'écran dit les
// limites, et refuse en français, avant tout envoi, ce qu'un remplissage automatique fait passer sous la limite de saisie.
test('légende et provenance : limites dites, un texte trop long refusé avant l’envoi', async ({
  page,
}) => {
  test.setTimeout(60_000);
  await laFiche(page);
  await page
    .getByRole('button', { name: 'Changer la couverture' })
    .filter({ visible: true })
    .click();
  const form = page.getByRole('form', { name: 'Ajouter une image' });
  const ajouter = form.getByRole('button', { name: /^Ajouter (l’image|les 2 images)$/ });
  const refus = page.getByRole('region', { name: 'Images de l’école' }).getByRole('alert');
  const images = () =>
    page.evaluate(() => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-serveur') ?? '{}') as {
        medias?: { legende: string | null }[];
      };
      return (e.medias ?? []).map((m) => m.legende);
    });
  const legende = form.getByLabel('Légende');
  const source = form.getByLabel(/D’où vient l’image/);
  await expect(legende).toHaveAccessibleDescription('60 caractères au plus.');
  await expect(source).toHaveAccessibleDescription(/^300 caractères au plus/);

  await form.getByLabel('Le fichier').setInputFiles(fichier('cour.jpg'));
  await remplirSansLimite(legende, 'é'.repeat(61));
  await ajouter.click();
  await expect(refus).toHaveText('La légende dépasse 60 caractères : raccourcis-la.');
  await legende.fill('[La cour]');
  await remplirSansLimite(source, 'x'.repeat(301));
  await ajouter.click();
  await expect(refus).toContainText('« D’où vient l’image ? » dépasse 300 caractères');
  expect(await images()).toEqual([]);

  // Plusieurs fichiers : le refus nomme celui dont la légende dépasse.
  await form.getByLabel('C’est').selectOption('gallery');
  await form.getByLabel('Le fichier').setInputFiles([fichier('a.jpg'), fichier('b.jpg')]);
  await source.fill('[Remise par l’école]');
  await remplirSansLimite(form.getByLabel('Légende de b.jpg'), 'y'.repeat(61));
  await ajouter.click();
  await expect(refus).toHaveText('La légende de b.jpg dépasse 60 caractères : raccourcis-la.');
  expect(await images()).toEqual([]);

  // 60 caractères exactement passent.
  await form.getByLabel('Légende de b.jpg').fill('z'.repeat(60));
  await ajouter.click();
  await expect(page.getByRole('status').filter({ hasText: '2 images ajoutées' })).toHaveCount(1);
  await expect(refus).toHaveCount(0);
  expect(await images()).toEqual([null, 'z'.repeat(60)]);
});

// Ticket 236 : un logo remis en SVG est converti en image dans le navigateur ; le stockage ne reçoit jamais de SVG.
test('un logo en SVG est accepté et converti avant l’envoi', async ({ page }) => {
  test.setTimeout(60_000);
  await laFiche(page);
  await page.getByRole('button', { name: 'Ajouter le logo' }).filter({ visible: true }).click();
  const form = page.getByRole('form', { name: 'Ajouter une image' });
  await form.getByLabel('Le fichier').setInputFiles({
    name: 'logo.svg',
    mimeType: 'image/svg+xml',
    buffer: Buffer.from(
      '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 80"><circle cx="60" cy="40" r="30"/></svg>',
    ),
  });
  await form.getByLabel(/Sans enfant/).check();
  await form.getByRole('button', { name: 'Ajouter l’image' }).click();
  await expect(
    page.getByRole('status').filter({ hasText: 'Image ajoutée et publiée' }),
  ).toHaveCount(1);
});
