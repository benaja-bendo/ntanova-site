import { expect, test, type BrowserContext, type Page } from '@playwright/test';
import {
  ajouterUneEcole,
  attendreLaLecture,
  envoyerSansBonus,
  fichesDuTelephone,
  ligneDeFiche,
  ouvrirMaFiche,
  prendrePhotoEtPosition,
  regler,
  seConnecter,
  serveur,
  toutEstEnvoye,
} from './aides';

// La file d'envoi de l'espace relais, construite avec le faux pilote. Réglages dans `localStorage` :
//   - `ntanova-faux-rejet` = « code|message » : la base REFUSE le relevé (refus comptés dans `ntanova-faux-refus`) ;
//   - `ntanova-faux-panne` = « 1 » : une panne dont on ne sait rien (erreur serveur).

test.use({ permissions: ['geolocation'] });

/** Le lot est gardé dans le téléphone avant que la position soit jugée. */
async function ouvrirLEspace(page: Page, context: BrowserContext) {
  await context.setGeolocation({ latitude: -4.7982, longitude: 11.9, accuracy: 8 });
  await seConnecter(page, '/');
  await attendreLaLecture(page);
}

test.describe('une fiche que la base refuse', () => {
  test(
    'sort de la file avec sa raison, n’est pas rejouée, et part après « Réessayer »',
    { tag: '@critique' },
    async ({ page, context }) => {
      test.setTimeout(60_000);
      await ouvrirLEspace(page, context);
      await regler(page, 'ntanova-faux-rejet', '42501|Compte relais inactif.');
      await ajouterUneEcole(page, 1);

      // Sur « Mon secteur » : plus de fiche qui « attend », mais une fiche à regarder.
      await expect(page.getByText(/1 fiche n'a pas pu être envoyée/)).toBeVisible({
        timeout: 15_000,
      });
      await expect(page.getByText(/attend d'être envoyée/)).toHaveCount(0);

      await page.getByRole('link', { name: 'Mes fiches' }).click();
      await expect(
        ligneDeFiche(page, '[École 1]').getByText('Refusée', { exact: true }),
      ).toBeVisible();
      const fiche = await ouvrirMaFiche(page, '[École 1]');
      await expect(fiche.getByText(/Compte relais inactif\./)).toBeVisible();
      await expect(fiche.getByRole('button', { name: /Réessayer/ })).toBeVisible();
      await expect(fiche.getByRole('button', { name: 'Retirer du téléphone' })).toBeVisible();

      // La base a refusé une fois ; rouvrir l'application ne rejoue pas ce qu'elle refuse.
      expect((await serveur(page)).refus).toBe(1);
      await page.goto('/#/fiches');
      await page.reload();
      await expect(
        ligneDeFiche(page, '[École 1]').getByText('Refusée', { exact: true }),
      ).toBeVisible();
      await page.waitForTimeout(1500);
      expect((await serveur(page)).refus).toBe(1);

      // Le relais a écrit à NTanova, le compte est actif : « Réessayer » remet la fiche en file.
      await regler(page, 'ntanova-faux-rejet', null);
      await (
        await ouvrirMaFiche(page, '[École 1]')
      )
        .getByRole('button', { name: /Réessayer/ })
        .click();
      await page.goto('/#/fiches');
      await expect(
        ligneDeFiche(page, '[École 1]').getByText('En attente', { exact: true }),
      ).toBeVisible({
        timeout: 15_000,
      });
      expect((await serveur(page)).noms).toEqual(['[École 1]']);
    },
  );

  test('se retire du téléphone, après confirmation', async ({ page, context }) => {
    await ouvrirLEspace(page, context);
    await regler(page, 'ntanova-faux-rejet', '23514|Une règle de la base n’est pas respectée.');
    await ajouterUneEcole(page, 1);
    await page.getByRole('link', { name: 'Mes fiches' }).click();
    await expect(ligneDeFiche(page, '[École 1]').getByText('Refusée', { exact: true })).toBeVisible(
      {
        timeout: 15_000,
      },
    );
    const fiche = await ouvrirMaFiche(page, '[École 1]');

    await fiche.getByRole('button', { name: 'Retirer du téléphone' }).click();
    const confirmation = page.getByRole('alertdialog');
    await expect(confirmation).toContainText('Cette fiche n’a pas été envoyée');
    await confirmation.getByRole('button', { name: 'Annuler', exact: true }).click();
    expect(await fichesDuTelephone(page)).toBe(1);
    await expect(
      fiche.getByRole('button', { name: 'Retirer du téléphone', exact: true }),
    ).toBeFocused();
    await fiche.getByRole('button', { name: 'Retirer du téléphone', exact: true }).click();
    await page
      .getByRole('alertdialog')
      .getByRole('button', { name: 'Oui, retirer du téléphone', exact: true })
      .click();
    await expect(page.getByText('Aucune fiche pour le moment.')).toBeVisible();
    expect(await fichesDuTelephone(page)).toBe(0);
    expect((await serveur(page)).noms).toEqual([]);
  });
});

test.describe('une panne dont on ne sait rien', () => {
  test('laisse la fiche dans la file, compte les essais, et prévient après plusieurs', async ({
    page,
    context,
  }) => {
    test.setTimeout(90_000);
    await ouvrirLEspace(page, context);
    await regler(page, 'ntanova-faux-panne', '1');
    await ajouterUneEcole(page, 1);

    // Ce n'est pas un refus : la fiche attend, et « Envoyer maintenant » la rejoue.
    await expect(page.getByText(/1 fiche attend d'être envoyée/)).toBeVisible({ timeout: 15_000 });
    await expect(page.getByText(/Un envoi a échoué/)).toBeVisible();
    await page.getByRole('link', { name: 'Mes fiches' }).click();
    await expect(ligneDeFiche(page, '[École 1]').getByText('Refusée', { exact: true })).toHaveCount(
      0,
    );

    const envoyer = page.getByRole('button', { name: 'Envoyer maintenant' });
    for (let i = 0; i < 4; i++) {
      await expect(envoyer).toBeEnabled({ timeout: 10_000 });
      await envoyer.click();
    }
    await expect(ligneDeFiche(page, '[École 1]').getByText(/a échoué 5 fois de suite/)).toBeVisible(
      {
        timeout: 15_000,
      },
    );

    // La panne passe : la fiche part.
    await regler(page, 'ntanova-faux-panne', null);
    await expect(envoyer).toBeEnabled({ timeout: 10_000 });
    await envoyer.click();
    await expect(
      ligneDeFiche(page, '[École 1]').getByText('En attente', { exact: true }),
    ).toBeVisible({
      timeout: 15_000,
    });
  });
});

test.describe('modifier une fiche enregistrée', () => {
  test('est possible tant que NTanova ne l’a pas reçue, et la fiche modifiée part à sa place', async ({
    page,
    context,
  }) => {
    test.setTimeout(60_000);
    await ouvrirLEspace(page, context);
    await regler(page, 'ntanova-faux-panne', '1');
    await ajouterUneEcole(page, 1);
    await page.getByRole('link', { name: 'Mes fiches' }).click();

    await expect(
      ligneDeFiche(page, '[École 1]').getByText('Sur le téléphone', { exact: true }).first(),
    ).toBeVisible();
    const fiche = await ouvrirMaFiche(page, '[École 1]');
    await fiche.getByRole('button', { name: 'Modifier' }).click();

    // Les trois étapes sont rouvertes avec ce qui avait été saisi, la photo comprise.
    await expect(page.getByRole('banner').getByText('Ajouter une école')).toBeVisible();
    await expect(page.getByAltText("La photo de l'enseigne")).toBeVisible();
    await page.getByRole('button', { name: 'Suivant' }).click();
    await expect(page.getByLabel("Nom de l'établissement")).toHaveValue('[École 1]');
    await page.getByLabel("Nom de l'établissement").fill('[École 1, nom corrigé]');
    await page.getByRole('button', { name: 'Suivant' }).click();
    await envoyerSansBonus(page);
    await expect(page.getByRole('heading', { name: 'Mes fiches' })).toBeVisible();
    // L'envoi lancé par l'enregistrement a bien rencontré la panne : on attend de le voir avant de la lever.
    await expect(page.getByText(/Un envoi a échoué/)).toBeVisible({ timeout: 10_000 });

    // La panne passe : c'est la fiche modifiée qui part, une seule fois.
    await regler(page, 'ntanova-faux-panne', null);
    const envoyer = page.getByRole('button', { name: 'Envoyer maintenant' });
    await expect(envoyer).toBeEnabled({ timeout: 10_000 });
    await envoyer.click();
    // v2 : « Mes fiches » ne dit plus « Tout est envoyé » (planche) ; la fiche partie est « En attente » chez NTanova.
    await expect(
      ligneDeFiche(page, '[École 1, nom corrigé]').getByText('En attente', { exact: true }),
    ).toBeVisible({ timeout: 15_000 });
    expect((await serveur(page)).noms).toEqual(['[École 1, nom corrigé]']);
    expect(await fichesDuTelephone(page)).toBe(1);
  });

  test('n’est plus proposée quand NTanova a reçu la fiche', async ({ page, context }) => {
    await ouvrirLEspace(page, context);
    await ajouterUneEcole(page, 1);
    await page.getByRole('link', { name: 'Mes fiches' }).click();
    await expect(
      ligneDeFiche(page, '[École 1]').getByText('En attente', { exact: true }),
    ).toBeVisible({
      timeout: 15_000,
    });
    const fiche = await ouvrirMaFiche(page, '[École 1]');
    await expect(fiche.getByRole('button', { name: 'Modifier' })).toHaveCount(0);
    await expect(fiche.getByRole('button', { name: 'Retirer du téléphone' })).toHaveCount(0);
  });
});

test.describe('abandonner une fiche en cours', () => {
  for (const etape of [2, 3]) {
    test(`est possible à l’étape ${etape}/3, et efface la fiche du téléphone`, async ({
      page,
      context,
    }) => {
      await ouvrirLEspace(page, context);
      await prendrePhotoEtPosition(page);
      await page.getByRole('button', { name: 'Suivant' }).click();
      if (etape === 3) {
        await page.getByLabel("Nom de l'établissement").fill('[École 1]');
        await page.getByRole('button', { name: 'Suivant' }).click();
      }
      await expect(page.getByRole('banner').getByText(`${etape} sur 3`)).toBeVisible();

      await page.getByRole('button', { name: 'Abandonner cette fiche' }).click();
      await page
        .getByRole('alertdialog')
        .getByRole('button', { name: 'Oui, abandonner la fiche', exact: true })
        .click();
      await expect(page.getByRole('region', { name: 'Cette semaine' })).toBeVisible();
      await expect(page.getByRole('button', { name: 'Ajouter une école' })).toBeVisible();
      expect(await fichesDuTelephone(page)).toBe(0);
    });
  }
});

test('retirer une copie dont NTanova a reçu le relevé conserve la fiche du serveur', async ({
  page,
  context,
}) => {
  await ouvrirLEspace(page, context);
  await regler(page, 'ntanova-faux-reseau-photo', '1');
  await ajouterUneEcole(page, 1);
  await expect(page.getByText(/Un envoi a échoué/)).toBeVisible({ timeout: 15000 });
  expect((await serveur(page)).noms).toEqual(['[École 1]']);
  // Le serveur a reçu le relevé ; la photo encore sur le téléphone est refusée.
  await page.evaluate(
    () =>
      new Promise<void>((resoudre, rejeter) => {
        const ouverture = indexedDB.open('ntanova-relais');
        ouverture.onerror = () => rejeter(ouverture.error);
        ouverture.onsuccess = () => {
          const db = ouverture.result;
          const transaction = db.transaction('fiches', 'readwrite');
          const curseur = transaction.objectStore('fiches').openCursor();
          curseur.onsuccess = () => {
            const ligne = curseur.result;
            if (ligne) {
              const fiche = ligne.value as { etat: string };
              fiche.etat = 'refusee';
              ligne.update(fiche);
            }
          };
          transaction.oncomplete = () => {
            db.close();
            resoudre();
          };
          transaction.onerror = () => rejeter(transaction.error);
        };
      }),
  );
  await page.goto('/#/fiches');
  await page.reload();
  const fiche = await ouvrirMaFiche(page, '[École 1]');
  await fiche.getByRole('button', { name: 'Retirer du téléphone', exact: true }).click();
  const confirmation = page.getByRole('alertdialog');
  await expect(confirmation).toContainText('NTanova a déjà reçu la fiche');
  await expect(confirmation).toContainText('La fiche reçue par NTanova est conservée');
  await confirmation
    .getByRole('button', { name: 'Oui, retirer du téléphone', exact: true })
    .click();
  await expect(confirmation).toHaveCount(0);
  await expect(
    ligneDeFiche(page, '[École 1]').getByText('En attente', { exact: true }),
  ).toBeVisible();
  expect(await fichesDuTelephone(page)).toBe(0);
  expect((await serveur(page)).noms).toEqual(['[École 1]']);
});

test.describe('première installation incomplète', () => {
  test.use({ serviceWorkers: 'block' });

  test('avertit avant une coupure et permet de saisir dès que le réseau revient', async ({
    page,
    context,
  }) => {
    await ouvrirLEspace(page, context);
    await expect(page.getByText(/Le mode hors ligne n’est pas encore prêt/)).toBeVisible();
    const ajouter = page.getByRole('button', { name: 'Ajouter une école' });
    await expect(ajouter).toBeEnabled();
    await context.setOffline(true);
    await expect(ajouter).toBeDisabled();
    await context.setOffline(false);
    await ajouter.click();
    await expect(page.getByRole('heading', { name: 'Photo et lieu' })).toBeVisible();
  });
});

async function ouvrirPuisCouper(page: Page, context: BrowserContext) {
  await ouvrirLEspace(page, context);
  await page.waitForFunction(() => navigator.serviceWorker.controller !== null);
  await context.setOffline(true);
}

test('un autre relais et une fiche sans auteur restent invisibles et en attente sur un téléphone partagé', async ({
  page,
  context,
}) => {
  test.setTimeout(60_000);
  await ouvrirPuisCouper(page, context);
  await ajouterUneEcole(page, 1);
  await expect(page.getByText(/1 fiche attend le réseau/)).toBeVisible();
  await page.evaluate(
    () =>
      new Promise<void>((ok, non) => {
        const ouverture = indexedDB.open('ntanova-relais');
        ouverture.onerror = () => non(ouverture.error);
        ouverture.onsuccess = () => {
          const tx = ouverture.result.transaction('fiches', 'readwrite');
          const table = tx.objectStore('fiches');
          const lecture = table.getAll();
          lecture.onsuccess = () => {
            const modele = lecture.result[0];
            table.put({ ...modele, compteId: 'autre-relais', nomEnseigne: 'Autre personne' });
            table.put({
              ...modele,
              id: crypto.randomUUID(),
              compteId: null,
              nomEnseigne: 'Ancien relevé',
            });
            table.put({ ...modele, id: crypto.randomUUID(), nomEnseigne: 'Mon relevé' });
          };
          tx.oncomplete = () => ok();
          tx.onabort = () => non(tx.error);
        };
      }),
  );
  await page.reload();
  await expect(page.getByText(/1 fiche attend le réseau/)).toBeVisible();
  await context.setOffline(false);
  await expect.poll(async () => (await serveur(page)).noms).toEqual(['Mon relevé']);
  await expect(page.getByText('Tout est envoyé', { exact: true })).toBeVisible();
  expect(await fichesDuTelephone(page)).toBe(3);
  expect((await serveur(page)).noms).toEqual(['Mon relevé']);
});

test('une suspension entre la collecte hors ligne et le retour du réseau garde le relevé sur place', async ({
  page,
  context,
}) => {
  test.setTimeout(60_000);
  await ouvrirPuisCouper(page, context);
  await ajouterUneEcole(page, 1);
  await expect(page.getByText(/1 fiche attend le réseau/)).toBeVisible();
  await regler(page, 'ntanova-faux-statut', 'suspendu');
  await context.setOffline(false);
  await expect(page.getByText('Compte suspendu')).toBeVisible();
  expect((await serveur(page)).noms).toEqual([]);
  expect(await fichesDuTelephone(page)).toBe(1);
  await regler(page, 'ntanova-faux-statut', 'actif');
  await page.reload();
  await expect.poll(async () => (await serveur(page)).noms).toEqual(['[École 1]']);
});

test('sur un téléphone partagé, la question du doublon ne nomme jamais la fiche d’un autre relais', async ({
  page,
  context,
}) => {
  test.setTimeout(60_000);
  await ouvrirPuisCouper(page, context);
  await ajouterUneEcole(page, 1);
  await expect(page.getByText(/1 fiche attend le réseau/)).toBeVisible();
  await page.evaluate(
    () =>
      new Promise<void>((ok, non) => {
        const ouverture = indexedDB.open('ntanova-relais');
        ouverture.onerror = () => non(ouverture.error);
        ouverture.onsuccess = () => {
          const tx = ouverture.result.transaction('fiches', 'readwrite');
          const table = tx.objectStore('fiches');
          const lecture = table.getAll();
          lecture.onsuccess = () =>
            table.put({
              ...lecture.result[0],
              compteId: 'autre-relais',
              nomEnseigne: 'Autre personne',
            });
          tx.oncomplete = () => ok();
          tx.onabort = () => non(tx.error);
        };
      }),
  );
  await prendrePhotoEtPosition(page);
  await expect(page.getByText('Autre personne')).toHaveCount(0);
});

test('téléphone plein : l’écran le dit, et la fiche part entière quand la place revient', async ({
  page,
  context,
}) => {
  // Le navigateur refuse l'écriture avec cette erreur quand le téléphone n'a plus de place.
  await page.addInitScript(() => {
    const ecrire = IDBObjectStore.prototype.put;
    IDBObjectStore.prototype.put = function (...valeurs) {
      if (this.name === 'fiches' && localStorage.getItem('essai-plein'))
        throw new DOMException('Plus de place.', 'QuotaExceededError');
      return ecrire.apply(this, valeurs);
    };
  });
  const avis = page.getByRole('alert').filter({ hasText: 'Cette fiche n’est pas gardée.' });
  const reessayer = avis.getByRole('button', { name: 'Réessayer' });
  await ouvrirLEspace(page, context);
  await regler(page, 'essai-plein', '1');
  await prendrePhotoEtPosition(page);
  await expect(avis).toContainText('Votre téléphone n’a plus de place.');
  await reessayer.click();
  await expect(avis).toContainText('Il manque encore de la place.');
  expect(await fichesDuTelephone(page)).toBe(0);

  // On continue sans place : d'une étape à l'autre, rien ne disparaît de la page.
  await page.getByRole('button', { name: 'Suivant' }).click();
  await page.getByLabel("Nom de l'établissement").fill('[École pleine]');
  await page.getByRole('button', { name: 'Primaire' }).click();
  await page.getByRole('button', { name: 'Suivant' }).click();
  await page.getByRole('button', { name: 'Personne', exact: true }).click();
  await envoyerSansBonus(page);
  await expect(avis).toBeVisible();
  expect((await serveur(page)).noms).toEqual([]);

  // La place revient : « Réessayer » finit l'envoi demandé.
  await regler(page, 'essai-plein', null);
  await reessayer.click();
  await expect(page.getByRole('heading', { name: 'Mes fiches' })).toBeVisible();
  await toutEstEnvoye(page);
  expect(await serveur(page)).toMatchObject({ noms: ['[École pleine]'], photos: 1 });
});
