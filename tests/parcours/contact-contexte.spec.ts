import { expect, test, type Page } from '@playwright/test';

const COMPLEXE = '/ecoles/complexe-scolaire-exemple-482913/';
const CONFIRMEE = '/ecoles/groupe-scolaire-exemple-158427/';

const pret = (page: Page) => page.locator('[data-formulaire][data-etat="pret"]').waitFor();
const sansDebordement = async (page: Page) => {
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
    page.viewportSize()!.width,
  );
};

test.describe('Contact centralisé avec contexte conservé', () => {
  test('fiche non confirmée : Compléter mène à Contact avec l’école, ses canaux et l’envoi ; Appeler, Partager et Signaler gardent leur rôle', async ({
    page,
  }) => {
    await page.goto(COMPLEXE);
    // Les gestes propres à l'école ou à un signalement ne sont pas détournés vers Contact.
    await expect(page.getByRole('link', { name: 'Appeler' }).first()).toHaveAttribute(
      'href',
      /^tel:/,
    );
    await expect(page.locator('[data-partager]').first()).toBeVisible();
    await expect(page.getByRole('link', { name: 'Y aller' }).first()).toHaveAttribute(
      'href',
      /^https:\/\/www\.google\.com\/maps\/dir\//,
    );
    const signaler = page.locator('main').getByRole('link', { name: 'Signaler une erreur' });
    await expect(signaler).not.toHaveAttribute('href', /\/contact\//);

    // « Compléter cette fiche » mène à Contact avec le seul numéro public et le motif.
    await page.getByRole('link', { name: 'Compléter cette fiche' }).click();
    await expect(page).toHaveURL(
      /\/contact\/\?sujet=ecole&motif=completer&ecole=482913&depuis=fiche$/,
    );
    await pret(page);
    await sansDebordement(page);

    const contexte = page.locator('[data-contexte]');
    await expect(contexte).toBeVisible();
    await expect(contexte.locator('[data-fiche-choisie]')).toBeVisible();
    await expect(contexte.locator('[data-fiche-nom]')).toHaveText('[Complexe scolaire Exemple]');
    await expect(contexte.locator('[data-fiche-lieu]')).toContainText('Tié-Tié · Pointe-Noire');
    await expect(contexte.locator('[data-fiche-num]')).toHaveText('482913');
    await expect(contexte.locator('[data-motif="completer"]')).toBeVisible();
    await expect(contexte.locator('[data-motif="maj"]')).toBeHidden();
    await expect(contexte.getByRole('link', { name: /Retour à la fiche/ })).toHaveAttribute(
      'href',
      COMPLEXE,
    );
    await expect(page.getByLabel(/Sujet/)).toHaveValue('ecole');

    // WhatsApp garde le nom, le lieu, l'identifiant et l'adresse de la fiche.
    const wa = page.locator('[data-canaux] a[data-canal="wa"]');
    const texteWa = decodeURIComponent((await wa.getAttribute('href')) ?? '');
    expect(texteWa).toContain('[Complexe scolaire Exemple]');
    expect(texteWa).toContain('482913');
    expect(texteWa).toContain(COMPLEXE);

    // Envoi par le formulaire : le contexte part dans le message enregistré et paraît à la confirmation.
    await page.getByLabel(/Votre message/).fill('Voici nos horaires : 7h30 à 12h30.');
    await page.getByLabel('Non, merci').check();
    await page.getByRole('button', { name: 'Envoyer le message' }).click();
    await expect(page.locator('[data-confirmation]')).toBeVisible();
    await expect(page.locator('[data-ok-concerne]')).toContainText('[Complexe scolaire Exemple]');
    await expect(page.locator('[data-ok-concerne]')).toContainText('482913');
    await expect(
      page.locator('[data-confirmation]').getByRole('link', { name: /Retour à la fiche/ }),
    ).toHaveAttribute('href', COMPLEXE);

    const messages = await page.evaluate(() => {
      const etat = JSON.parse(localStorage.getItem('ntanova-faux-messages') ?? '{}') as {
        messages?: { versions?: { contenu?: { message?: string } }[] }[];
      };
      return etat.messages ?? [];
    });
    const recu = messages.at(-1)?.versions?.at(-1)?.contenu?.message;
    expect(recu).toContain(
      'Fiche : [Complexe scolaire Exemple] (n° 482913) · Compléter cette fiche',
    );
    expect(recu).toContain('Voici nos horaires : 7h30 à 12h30.');
  });

  test('fiche confirmée : Mettre à jour mène à Contact ; Appeler et WhatsApp de l’école visent toujours l’école', async ({
    page,
  }) => {
    await page.goto(CONFIRMEE);
    await expect(page.locator('main a[href^="tel:"]').first()).toBeVisible();
    await expect(page.locator('main a[href^="https://wa.me/"]').first()).toBeVisible();
    await expect(page.locator('[data-partager]').first()).toBeVisible();

    await page.getByRole('link', { name: 'Mettre à jour cette fiche', exact: true }).click();
    await expect(page).toHaveURL(/\/contact\/\?sujet=ecole&motif=maj&ecole=158427&depuis=fiche$/);
    await pret(page);
    await expect(page.locator('[data-contexte]')).toContainText('[Groupe scolaire Exemple]');
    await expect(page.locator('[data-contexte]')).toContainText('Mettre à jour cette fiche');

    // Retirer la fiche efface l'école mais garde le motif.
    await page.getByRole('button', { name: 'Retirer' }).click();
    await expect(page.locator('[data-fiche-choisie]')).toBeHidden();
    await expect(page.locator('[data-contexte]')).toContainText('Mettre à jour cette fiche');
  });

  test('photos et prospectus : Contact dit que le formulaire ne reçoit pas de pièce jointe et garde le contexte sur WhatsApp', async ({
    page,
  }) => {
    await page.goto('/pour-les-ecoles/');
    await page.getByRole('link', { name: 'Envoyer mes photos' }).click();
    await expect(page).toHaveURL(/\/contact\/\?sujet=ecole&motif=photos&depuis=pour-les-ecoles$/);
    await pret(page);
    await expect(page.locator('[data-contexte]')).toContainText('ne reçoit pas de pièce jointe');
    const waPhotos = decodeURIComponent(
      (await page.locator('[data-canaux] a[data-canal="wa"]').getAttribute('href')) ?? '',
    );
    expect(waPhotos).toContain('photos');

    await page.goto('/contact/?sujet=ecole&motif=prospectus&ecole=482913&depuis=fiche');
    await pret(page);
    await expect(page.locator('[data-contexte]')).toContainText('[Complexe scolaire Exemple]');
    await expect(page.locator('[data-contexte]')).toContainText('ne reçoit pas de photo');
    const waProspectus = decodeURIComponent(
      (await page.locator('[data-canaux] a[data-canal="wa"]').getAttribute('href')) ?? '',
    );
    expect(waProspectus).toContain('prospectus');
    expect(waProspectus).toContain('482913');
  });

  test('code de fiche de liaison : transmis de Pour les écoles à Contact, gardé dans le badge, WhatsApp et le formulaire', async ({
    page,
  }) => {
    await page.goto('/pour-les-ecoles/');
    await page.getByText('J’ai un code de fiche de liaison').click();
    await page.getByLabel('Le code à 4 chiffres écrit sur la fiche').fill('4821');
    await page.getByRole('button', { name: 'Continuer vers Contact' }).click();
    await expect(page).toHaveURL(
      /\/contact\/\?sujet=ecole&motif=liaison&depuis=pour-les-ecoles&code=4821$/,
    );
    await pret(page);
    await sansDebordement(page);

    await expect(page.locator('[data-code]')).toHaveText('Code 4821');
    const waCode = decodeURIComponent(
      (await page.locator('[data-canaux] a[data-canal="wa"]').getAttribute('href')) ?? '',
    );
    expect(waCode).toContain('4821');

    await page.getByLabel(/Votre message/).fill('Bonjour, je souhaite relire notre fiche.');
    await page.getByLabel('Non, merci').check();
    await page.getByRole('button', { name: 'Envoyer le message' }).click();
    await expect(page.locator('[data-confirmation]')).toBeVisible();
    await expect(page.locator('[data-ok-concerne]')).toContainText('4821');
  });

  test('formulaire fermé : le contexte reste visible, WhatsApp dans le refus garde l’école, et Copier inclut le contexte sans coordonnée', async ({
    page,
  }) => {
    await page.addInitScript(() => {
      localStorage.setItem('ntanova-faux-envois', 'fermes');
      Object.defineProperty(navigator, 'clipboard', {
        value: {
          writeText: async (texte: string) => {
            (window as unknown as { __copie?: string }).__copie = texte;
          },
        },
        configurable: true,
      });
    });
    await page.goto('/contact/?sujet=ecole&motif=completer&ecole=482913&depuis=fiche');
    await pret(page);
    await sansDebordement(page);

    await page.getByLabel(/Votre message/).fill('Nouveaux horaires de rentrée.');
    await expect(page.locator('[data-refus]')).toBeVisible();
    await expect(page.locator('[data-refus]')).toContainText('ne reçoit pas encore d’envois');
    await expect(page.locator('[data-contexte]')).toContainText('[Complexe scolaire Exemple]');

    const waRefus = decodeURIComponent(
      (await page.locator('[data-refus] a[data-canal="wa"]').getAttribute('href')) ?? '',
    );
    expect(waRefus).toContain('[Complexe scolaire Exemple]');
    expect(waRefus).toContain('482913');

    await page.getByRole('button', { name: 'Copier mon texte' }).click();
    await expect(page.locator('[data-copie]')).toHaveText('Texte copié.');
    const copie = await page.evaluate(
      () => (window as unknown as { __copie?: string }).__copie ?? '',
    );
    expect(copie).toContain('Fiche : [Complexe scolaire Exemple] (n° 482913)');
    expect(copie).toContain('Nouveaux horaires de rentrée.');
  });

  test('sans JavaScript : de la fiche à Contact, les canaux et la consigne restent lisibles sans débordement', async ({
    browser,
    baseURL,
  }) => {
    const contexte = await browser.newContext({
      javaScriptEnabled: false,
      baseURL: baseURL ?? '',
      viewport: { width: 360, height: 800 },
    });
    const page = await contexte.newPage();
    await page.goto(COMPLEXE);
    await page.getByRole('link', { name: 'Compléter cette fiche' }).click();
    await expect(page).toHaveURL(
      /\/contact\/\?sujet=ecole&motif=completer&ecole=482913&depuis=fiche$/,
    );
    await expect(page.locator('form[data-form]')).toBeHidden();
    await expect(page.locator('[data-sans-script]')).toBeVisible();
    await expect(page.locator('[data-sans-script]')).toContainText('identifiant NTanova');
    await expect(
      page.locator('[data-sans-script]').getByRole('link', { name: 'Écrire sur WhatsApp' }),
    ).toBeVisible();
    await sansDebordement(page);
    await contexte.close();
  });

  test('paramètres inconnus ou fabriqués ignorés sans erreur, et guide relais vers Contact', async ({
    page,
  }) => {
    const erreurs: string[] = [];
    page.on('pageerror', (e) => erreurs.push(e.message));
    await page.goto(
      '/contact/?ecole=999999&motif=%3Cscript%3E&code=abcd&email=secret@exemple.test',
    );
    await pret(page);
    await expect(page.locator('[data-contexte]')).toBeHidden();
    expect(erreurs).toEqual([]);

    for (const guide of ['/guide-relais/', '/relais/guide/']) {
      await page.goto(guide);
      await expect(page.getByRole('link', { name: 'Écrire à NTanova' })).toHaveAttribute(
        'href',
        '/contact/?sujet=autre&motif=relais&depuis=direct',
      );
    }
  });
});
