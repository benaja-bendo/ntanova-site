// Ticket 205 (20/11/2026), la saisie : un agrément cité par l'école sans date, le site web de l'école dans « En bref »,
// un prospectus gardé en document privé, « En couverture », et le numéro de l'école lu sur l'enseigne. Faux serveur.
import { expect, test, type Page } from '@playwright/test';
import { ficheOuverte, ouvrirFiche, ouvrirGestion, ouvrirLesEcoles, seConnecter } from './aides';

const photo = new URL('./fichiers/enseigne.jpg', import.meta.url).pathname;
const hier = () => new Date(Date.now() - 86_400_000).toISOString().slice(0, 10);

async function gerer(page: Page, section: string) {
  await seConnecter(page, '/admin/#valider');
  await ouvrirLesEcoles(page);
  await ouvrirGestion(page.getByRole('row', { name: /\[École à situer\]/ }), section);
  return ficheOuverte(page);
}

test('un agrément cité par l’école se note sans la date du document ; le site web va dans « En bref »', async ({
  page,
}) => {
  await gerer(page, 'Agrément');
  const agrement = page.getByRole('form', { name: 'Agrément de [École à situer]' });
  await agrement.getByLabel('Intitulé du document').selectOption('agrement');
  await agrement.getByLabel(/^Référence, telle/).fill('arrêté n° 0445');
  await agrement.getByLabel(/^Source, en mots/).fill('Le prospectus de l’école');
  await agrement
    .getByRole('group', { name: 'Vue sur' })
    .getByRole('button', { name: 'Cité par l’école, document pas encore vu' })
    .click();
  await expect(agrement.getByLabel('Date du document (facultative)')).toHaveValue('');
  await agrement.getByLabel(/^Jour où l’école l’a dit/).fill(hier());
  await agrement.getByRole('button', { name: 'Enregistrer l’agrément' }).click();
  await expect(agrement.getByRole('list')).toContainText('arrêté n° 0445');
  await expect(agrement.getByRole('list')).toContainText('document pas encore vu');

  const enBref = page.getByRole('form', { name: 'Modifier [École à situer]' });
  await enBref.getByLabel(/^Site web/).fill('http://ecole.cg');
  await enBref.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(enBref).toContainText('Un lien commence par https://');
  await enBref.getByLabel(/^Site web/).fill('https://ecole.cg');
  await enBref.getByLabel(/^Créée en/).fill('2009');
  await enBref.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(page.getByRole('status').first()).toContainText('est modifiée');
});

// 29/11 : « mi-temps ou plein temps ? », demandé par une famille de Brazzaville ; `set_campus_profile` n'avait aucun écran.
test('les horaires d’une maternelle se notent avec qui les dit et quand, sans rien de choisi ni de daté d’avance', async ({
  page,
}) => {
  await gerer(page, 'Informations');
  const enBref = page.getByRole('form', { name: 'Modifier [École à situer]' });
  const horaires = enBref.getByRole('group', { name: 'Horaires' });
  for (const nom of ['Le matin', 'L’après-midi', 'Toute la journée', 'Le soir'])
    await expect(horaires.getByRole('button', { name: nom })).toHaveAttribute(
      'aria-pressed',
      'false',
    );
  await expect(enBref.getByRole('group', { name: 'Qui le dit' })).toHaveCount(0);
  await expect(enBref.getByText(/^Une maternelle/)).toHaveCount(0);
  await enBref
    .getByRole('group', { name: 'Niveaux' })
    .getByRole('button', { name: 'Maternelle', exact: true })
    .click();
  await expect(
    enBref.getByText('Une maternelle : le matin seulement, ou toute la journée.'),
  ).toBeVisible();

  await horaires.getByRole('button', { name: 'Le matin' }).click();
  const qui = enBref.getByRole('group', { name: 'Qui le dit' });
  for (const nom of ['L’école', 'NTanova'])
    await expect(qui.getByRole('button', { name: nom })).toHaveAttribute('aria-pressed', 'false');
  await expect(enBref.getByLabel('Dit le')).toHaveValue('');
  await enBref.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(enBref).toContainText('Dis qui le dit : l’école, ou NTanova.');
  await expect(enBref).toContainText('Indique le jour où ce fut dit, pas une date future.');

  await qui.getByRole('button', { name: 'L’école' }).click();
  await enBref.getByLabel('Dit le').fill(hier());
  await enBref.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(page.getByRole('status').first()).toContainText('est modifiée');
  const fiche = page.getByRole('article', { name: 'Fiche de [École à situer]' });
  await expect(fiche).toContainText('Maternelle · Le matin seulement');

  // Rouverte, la saisie part de ce qui est noté et le dit ; le jour n'est pas repris d'avance.
  await fiche
    .getByRole('button', { name: 'Modifier les informations', exact: true })
    .filter({ visible: true })
    .first()
    .click();
  await expect(horaires.getByRole('button', { name: 'Le matin' })).toHaveAttribute(
    'aria-pressed',
    'true',
  );
  await expect(enBref.getByLabel('Dit le')).toHaveValue('');
  // Lot 2 SaaS : chaque rubrique dit sa provenance ; les langues, jamais notées, n'en ont pas.
  await expect(enBref).toContainText(/Déjà noté : horaires dits par l’école le [^;.]+\./);
  await expect(enBref).not.toContainText('langues dites');
  await expect(qui.getByRole('button', { name: 'L’école' })).toHaveAttribute(
    'aria-pressed',
    'false',
  );
});

test('un prospectus reste un document privé ; une image de la galerie passe « En couverture »', async ({
  page,
}) => {
  await gerer(page, 'Images');
  const images = page.getByRole('region', { name: 'Images de l’école' });
  const form = images.getByRole('form', { name: 'Ajouter une image' });

  await form.getByLabel('C’est').selectOption('document');
  await expect(form.getByLabel('Elle montre')).toHaveCount(0);
  await expect(form.getByRole('checkbox')).toHaveCount(0);
  await form.getByLabel('Le fichier').setInputFiles(photo);
  await form.getByLabel('Légende').fill('[Prospectus 2026]');
  await form.getByLabel(/^D’où vient l’image/).fill('Reçu par WhatsApp');
  await form.getByRole('button', { name: 'Ajouter l’image' }).click();
  const document = images.getByRole('listitem').filter({ hasText: '[Prospectus 2026]' });
  await expect(document).toContainText('Jamais publique');
  await expect(document).toContainText('Vient de : Reçu par WhatsApp');
  await expect(document.getByRole('button', { name: /publier/i })).toHaveCount(0);

  for (const [genre, legende] of [
    ['cover', '[Ancienne couverture]'],
    ['gallery', '[La cour]'],
  ] as const) {
    await form.getByLabel('C’est').selectOption(genre);
    await form.getByLabel('Le fichier').setInputFiles(photo);
    await form.getByLabel('Légende').fill(legende);
    await form.getByRole('button', { name: 'Ajouter l’image' }).click();
    await expect(images.getByRole('listitem').filter({ hasText: legende })).toBeVisible();
  }
  await images
    .getByRole('listitem')
    .filter({ hasText: '[La cour]' })
    .getByRole('button', { name: 'En couverture' })
    .click();
  await expect(page.getByRole('status').first()).toContainText('mise en couverture');
  await expect(
    images
      .getByRole('listitem')
      .filter({ hasText: '[Ancienne couverture]' })
      .getByRole('button', { name: 'En couverture' }),
  ).toBeVisible();
});

test('le numéro de l’école lu sur l’enseigne, illisible en partie, se garde en mots', async ({
  page,
}) => {
  await seConnecter(page, '/admin/#valider');
  await ouvrirLesEcoles(page);
  await ouvrirFiche(page.getByRole('row', { name: /\[École à situer\]/ }));
  const carte = page.getByRole('region', { name: 'Contacts de l’école, privé' });
  await carte.getByRole('button', { name: 'Gérer les contacts de l’école' }).click();
  await page.getByRole('button', { name: 'Ajouter le numéro de l’école' }).click();
  const form = page.getByRole('form', { name: 'Numéro de l’école' });
  await expect(form.getByLabel('Lu sur')).toHaveValue('');
  await form.getByLabel('Lu sur').selectOption('enseigne');
  await form.getByLabel('Numéro').fill('06 506');
  await form.getByRole('button', { name: 'Enregistrer le numéro' }).click();
  await expect(form.getByRole('alert')).toContainText('Illisible en partie');
  await form.getByLabel('Illisible en partie').check();
  await form.getByLabel('Ce qu’on lit').fill('06 506 ou 508 40 46');
  await form.getByRole('button', { name: 'Enregistrer le numéro' }).click();
  await expect(page.getByRole('status').first()).toContainText('numéro de l’école est noté');
  await expect(page.getByRole('list', { name: 'Personnes à contacter' }).first()).toContainText(
    'Numéro de l’école · lu sur l’enseigne',
  );
});
