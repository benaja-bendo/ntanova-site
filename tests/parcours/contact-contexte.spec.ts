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
  test('fiche non confirmée : Compléter mène à Contact avec l’école, ses canaux et les 2 000 caractères annoncés', async ({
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

    // « Compléter cette fiche » mène à la page Contact de cette fiche, sans exposer son nom dans l'adresse.
    await page.getByRole('link', { name: 'Compléter cette fiche' }).click();
    await expect(page).toHaveURL(
      /\/contact\/fiche\/482913\/\?sujet=ecole&motif=completer&depuis=fiche$/,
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

    // Essai décisif n° 2 : 2 001 caractères refusés, mais les 2 000 caractères annoncés passent en entier malgré la fiche et le motif.
    const champ = page.getByLabel(/Votre message/);
    await page.getByLabel('Non, merci').check();
    await champ.fill('é'.repeat(2001));
    await page.getByRole('button', { name: 'Envoyer le message' }).click();
    await expect(page.locator('[data-groupe="message"] [data-erreur]')).toContainText('2 000');

    const longMessage = 'é'.repeat(2000);
    await champ.fill(longMessage);
    await page.getByRole('button', { name: 'Envoyer le message' }).click();
    await expect(page.locator('[data-confirmation]')).toBeVisible();
    await expect(page.locator('[data-ok-concerne]')).toContainText('[Complexe scolaire Exemple]');
    await expect(page.locator('[data-ok-concerne]')).toContainText('482913');
    await expect(
      page.locator('[data-confirmation]').getByRole('link', { name: /Retour à la fiche/ }),
    ).toHaveAttribute('href', COMPLEXE);

    const messages = await page.evaluate(() => {
      const etat = JSON.parse(localStorage.getItem('ntanova-faux-messages') ?? '{}') as {
        messages?: {
          ficheId?: string | null;
          versions?: { contenu?: { message?: string; contexte?: string; fiche?: string } }[];
        }[];
      };
      return etat.messages ?? [];
    });
    const dernier = messages.at(-1);
    const contenu = dernier?.versions?.at(-1)?.contenu;
    expect(dernier?.ficheId).toBe('20000000-0000-4000-8000-000000000001');
    expect(contenu?.message).toBe(longMessage);
    expect(contenu?.message?.length).toBe(2000);
    expect(contenu?.contexte).toBe(
      'Fiche : [Complexe scolaire Exemple] (n° 482913) · Compléter cette fiche',
    );
  });

  test('fiche confirmée : Mettre à jour mène à Contact ; Appeler et WhatsApp de l’école visent toujours l’école', async ({
    page,
  }) => {
    await page.goto(CONFIRMEE);
    await expect(page.locator('main a[href^="tel:"]').first()).toBeVisible();
    await expect(page.locator('main a[href^="https://wa.me/"]').first()).toBeVisible();
    await expect(page.locator('[data-partager]').first()).toBeVisible();

    await page.getByRole('link', { name: 'Mettre à jour cette fiche', exact: true }).click();
    await expect(page).toHaveURL(/\/contact\/fiche\/158427\/\?sujet=ecole&motif=maj&depuis=fiche$/);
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

    await page.goto('/contact/fiche/482913/?sujet=ecole&motif=prospectus&depuis=fiche');
    await pret(page);
    await expect(page.locator('[data-contexte]')).toContainText('[Complexe scolaire Exemple]');
    await expect(page.locator('[data-contexte]')).toContainText('ne reçoit pas de photo');
    const waProspectus = decodeURIComponent(
      (await page.locator('[data-canaux] a[data-canal="wa"]').getAttribute('href')) ?? '',
    );
    expect(waProspectus).toContain('prospectus');
    expect(waProspectus).toContain('482913');
  });

  test('essai décisif n° 3 — code de fiche de liaison : transmis sur Contact sans jamais paraître dans la barre d’adresse', async ({
    page,
  }) => {
    await page.goto('/pour-les-ecoles/');
    await page.getByText('J’ai un code de fiche de liaison').click();
    await page.getByRole('link', { name: 'Transmettre mon code sur Contact' }).click();
    await expect(page).toHaveURL(
      /\/contact\/liaison\/\?sujet=ecole&motif=liaison&depuis=pour-les-ecoles$/,
    );
    await pret(page);
    await sansDebordement(page);

    const champCode = page.getByLabel('Le code à 4 chiffres écrit sur la fiche');
    await expect(champCode).toBeVisible();
    await expect(champCode).not.toHaveAttribute('type', 'password');

    // Un code invalide bloque l'envoi avec une erreur claire et ne part pas.
    await page.getByLabel(/Votre message/).fill('Bonjour, je souhaite relire notre fiche.');
    await page.getByLabel('Non, merci').check();
    for (const faux of ['123', '12a4']) {
      await champCode.fill(faux);
      await page.getByRole('button', { name: 'Envoyer le message' }).click();
      await expect(page.locator('#code-liaison-err')).toBeVisible();
      await expect(page.locator('[data-confirmation]')).toBeHidden();
    }

    // Saisie d'un code valide : badge, WhatsApp et envoi le portent, jamais l'adresse du navigateur.
    await champCode.fill('4821');
    await expect(page.locator('#code-liaison-err')).toBeHidden();
    await expect(page.locator('[data-code]')).toHaveText('Code 4821');
    expect(page.url()).not.toContain('4821');
    expect(page.url()).not.toContain('code=');

    const waCode = decodeURIComponent(
      (await page.locator('[data-canaux] a[data-canal="wa"]').getAttribute('href')) ?? '',
    );
    expect(waCode).toContain('4821');

    await page.getByRole('button', { name: 'Envoyer le message' }).click();
    await expect(page.locator('[data-confirmation]')).toBeVisible();
    await expect(page.locator('[data-ok-concerne]')).toContainText('4821');
    expect(page.url()).not.toContain('4821');
    expect(page.url()).not.toContain('code=');

    const messages = await page.evaluate(() => {
      const etat = JSON.parse(localStorage.getItem('ntanova-faux-messages') ?? '{}') as {
        messages?: { versions?: { contenu?: { message?: string; contexte?: string } }[] }[];
      };
      return etat.messages ?? [];
    });
    const contenu = messages.at(-1)?.versions?.at(-1)?.contenu;
    expect(contenu?.contexte).toBe('Code de fiche de liaison : 4821');
    expect(contenu?.message).toBe('Bonjour, je souhaite relire notre fiche.');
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
    await page.goto('/contact/fiche/482913/?sujet=ecole&motif=completer&depuis=fiche');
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

  test('essai décisif n° 1 — sans JavaScript : de la fiche à Contact, le lien WhatsApp porte déjà l’école', async ({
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
      /\/contact\/fiche\/482913\/\?sujet=ecole&motif=completer&depuis=fiche$/,
    );
    await expect(page.locator('form[data-form]')).toBeHidden();
    await expect(page.locator('[data-contexte]')).toBeVisible();
    await expect(page.locator('[data-fiche-nom]')).toHaveText('[Complexe scolaire Exemple]');
    await expect(page.locator('[data-fiche-num]')).toHaveText('482913');
    // Pas de bouton mort « Retirer » sans JavaScript.
    await expect(page.locator('[data-fiche-changer]')).toBeHidden();

    // Les deux liens WhatsApp visibles sans JavaScript portent déjà le nom, l'identifiant et l'adresse de la fiche.
    for (const selecteur of [
      '[data-sans-script] a[data-canal="wa"]',
      '[data-canaux] a[data-canal="wa"]',
    ]) {
      const lien = page.locator(selecteur);
      await expect(lien).toBeVisible();
      const texteWa = decodeURIComponent((await lien.getAttribute('href')) ?? '');
      expect(texteWa, selecteur).toContain('[Complexe scolaire Exemple]');
      expect(texteWa, selecteur).toContain('482913');
      expect(texteWa, selecteur).toContain(COMPLEXE);
    }
    await sansDebordement(page);

    // Même vérification sur une fiche confirmée (« Mettre à jour cette fiche »).
    await page.goto(CONFIRMEE);
    await page.getByRole('link', { name: 'Mettre à jour cette fiche', exact: true }).click();
    await expect(page).toHaveURL(/\/contact\/fiche\/158427\/\?sujet=ecole&motif=maj&depuis=fiche$/);
    const waConfirmee = decodeURIComponent(
      (await page.locator('[data-sans-script] a[data-canal="wa"]').getAttribute('href')) ?? '',
    );
    expect(waConfirmee).toContain('[Groupe scolaire Exemple]');
    expect(waConfirmee).toContain('158427');
    expect(waConfirmee).toContain('mettre à jour sa fiche');
    await contexte.close();
  });

  test('paramètres inconnus, code dans l’adresse ignoré, et guide relais vers Contact', async ({
    page,
  }) => {
    const erreurs: string[] = [];
    page.on('pageerror', (e) => erreurs.push(e.message));
    await page.goto(
      '/contact/?ecole=999999&motif=%3Cscript%3E&code=4821&email=secret@exemple.test',
    );
    await pret(page);
    await expect(page.locator('[data-contexte]')).toBeHidden();
    await expect(page.locator('[data-code]')).toBeHidden();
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
