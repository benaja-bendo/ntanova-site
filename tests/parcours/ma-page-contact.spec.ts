// Lot C2-b : Contact et inscriptions de bout en bout, proposé depuis « Ma page » et relu dans « Corrections ».
// Sur le faux serveur (scénario `bicala-deux-ecoles`), qui rejoue les règles de la base ; la base elle-même (mandat limité
// au site, accord daté, repli enseigne, dates par année scolaire, révision servie, constat avant/après reconstruction) est
// éprouvée par `supabase/tests/lot_c2b_contact_propose.test.sql` et `outils/recette/exercice-contact.mjs` (vraie API et
// constructions réelles servies par Wrangler).
import { expect, test, type Page } from '@playwright/test';
import {
  BICALA_MOUNGALI,
  BICALA_PLATEAU,
  FLAMBOYANTS_LOANDJILI,
} from '../../src/infra/faux/scenario-bicala';
import { CLE_PAGE_SERVIE } from '../../src/infra/faux/espace-ecole';
import { CLE_SERVIE_CONTACT } from '../../src/infra/faux/relecture-vitrine';
import { allerA, choisirLeSite } from './aides';

const TEL_A_AFFICHE = '+242 05 000 00 02';
const TEL_B_SAISI = '06 600 44 55';
const TEL_B_AFFICHE = '+242 06 600 44 55';
const ENSEIGNE_PLATEAU = '+242 06 000 00 01';

const revenirSurLEcran = (page: Page) =>
  page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
const sansDebordement = async (page: Page) =>
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
    page.viewportSize()!.width,
  );

async function ouvrirEspace(page: Page, ecole: RegExp, site?: RegExp) {
  await page.goto('/mon-compte/?scenario=bicala-deux-ecoles');
  await page.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
  await page
    .getByRole('region', { name: 'Mes espaces' })
    .getByRole('button', { name: ecole })
    .first()
    .click();
  if (site) await choisirLeSite(page, site);
  await allerA(page, 'Ma page');
}

const blocContact = (page: Page) =>
  page.getByRole('main').getByRole('region', { name: 'Contact et inscriptions', exact: true });
const apercuFamille = (page: Page) =>
  page.getByRole('region', { name: 'Ce que verront les familles' });
const suiviContact = (page: Page) =>
  page.getByRole('region', { name: 'Votre dernière correction du contact et des inscriptions' });

test.describe('Ma page : Contact et inscriptions (lot C2-b)', () => {
  test('corriger un numéro, ajouter une date par année scolaire, réessayer après coupure sans doublon, accepter : A reste servi jusqu’à la reconstruction, page illisible garde le suivi accessible, puis B est constaté en ligne', async ({
    page,
    context,
  }) => {
    test.setTimeout(90_000);
    // Loandjili : page confirmée, numéro public A (+242 05 000 00 02), sans enseigne ni date limite.
    await ouvrirEspace(page, /Flamboyants/);

    await expect(blocContact(page).getByRole('term')).toHaveText('Sur votre page');
    await expect(blocContact(page).getByRole('definition')).toContainText(
      `${TEL_A_AFFICHE} (Appel et WhatsApp)`,
    );

    await blocContact(page)
      .getByRole('button', { name: 'Modifier : le contact et les inscriptions' })
      .click();
    await expect(
      page.getByRole('heading', { level: 2, name: 'Contact et inscriptions' }),
    ).toBeFocused();
    await expect(page.locator('[data-site-concerne]')).toContainText('Loandjili');
    await expect(page.locator('[data-hors-dossiers]')).toContainText('dossiers individuels');

    // Corriger le numéro vers B : sans case d'accord cochée, l'envoi est bloqué.
    await page.getByRole('button', { name: 'Corriger le numéro' }).click();
    await page.getByLabel('Nouveau numéro public de ce site').fill(TEL_B_SAISI);
    await page.getByRole('button', { name: 'Envoyer à NTanova' }).click();
    await expect(
      page.getByText(/Confirmez que vous pouvez publier ce numéro au nom de l’école/),
    ).toBeVisible();
    await page.getByLabel(/Je peux publier ce numéro au nom de l’école/).check();

    // Date limite : une date passée est refusée, une date future associée à 2027-2028 est acceptée.
    await page.getByRole('button', { name: 'Ajouter une date limite' }).click();
    await page.getByLabel('Année scolaire concernée').fill('2027-2028');
    await page.getByLabel('Date limite annoncée').fill('2025-01-10');
    await page.getByRole('button', { name: 'Appliquer cette date' }).click();
    await expect(page.getByText('La date limite ne peut pas être déjà passée.')).toBeVisible();

    await page.getByLabel('Date limite annoncée').fill('2027-09-30');
    await page.getByRole('button', { name: 'Appliquer cette date' }).click();
    const listeDates = page.getByRole('list', { name: 'Dates limites d’inscription du site' });
    await expect(listeDates).toContainText('Année 2027-2028');
    await expect(listeDates).toContainText('30 septembre 2027');

    // Aperçu famille (page confirmée) : Appeler + WhatsApp avec B, et la date limite 2027-2028.
    await expect(apercuFamille(page)).toContainText(TEL_B_AFFICHE);
    await expect(apercuFamille(page)).toContainText('Appeler');
    await expect(apercuFamille(page)).toContainText('WhatsApp');
    await expect(apercuFamille(page)).toContainText('2027-2028');
    await expect(apercuFamille(page)).toContainText('30 septembre 2027');

    // Le brouillon reste dans l'onglet (jamais dans localStorage / sessionStorage).
    await page.getByRole('button', { name: /Toutes les rubriques/ }).click();
    await expect(blocContact(page)).toContainText('Correction commencée, pas envoyée');
    await blocContact(page)
      .getByRole('button', { name: 'Reprendre la saisie : le contact et les inscriptions' })
      .click();
    await expect(page.getByLabel('Nouveau numéro public de ce site')).toHaveValue(TEL_B_SAISI);
    expect(
      await page.evaluate(
        (t) =>
          Object.values(localStorage).some((v) => v.includes(t)) ||
          Object.values(sessionStorage).some((v) => v.includes(t)),
        TEL_B_SAISI,
      ),
    ).toBe(false);

    // Nouvelle tentative après coupure : un seul enregistrement côté serveur.
    await page.evaluate(() => localStorage.setItem('ntanova-faux-ecole-perte', '1'));
    await page.getByRole('button', { name: 'Envoyer à NTanova' }).click();
    await expect(
      page.getByText(/La réponse n’est pas arrivée : votre proposition est peut-être déjà partie/),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Réessayer l’envoi' }).click();
    await expect(
      page.getByText('NTanova avait déjà reçu cette proposition : elle n’est partie qu’une fois.'),
    ).toBeVisible();
    const nombre = await page.evaluate(
      () =>
        (
          JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
            propositions?: { rubrique?: string }[];
          }
        ).propositions?.filter((p) => p.rubrique === 'contact').length,
    );
    expect(nombre).toBe(1);

    // Proposé : A reste ce qui est sur la page, B attend la relecture.
    await page.getByRole('button', { name: /Toutes les rubriques/ }).click();
    await expect(blocContact(page)).toContainText('Correction proposée');
    await expect(blocContact(page).getByRole('definition')).toContainText(TEL_A_AFFICHE);
    await expect(blocContact(page).locator('[data-correction]')).toContainText(TEL_B_AFFICHE);

    // Corrections (admin) : relecture puis acceptation.
    const admin = await context.newPage();
    await admin.goto('/admin/?scenario=admin#corrections');
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    const carte = admin.getByRole('article', {
      name: /Les Flamboyants.*Contact et inscriptions/,
    });
    await expect(carte).toContainText(TEL_A_AFFICHE);
    await expect(carte).toContainText(TEL_B_AFFICHE);
    await expect(carte).toContainText('2027-2028');
    await carte.getByRole('button', { name: 'Accepter' }).click();
    await expect(admin.getByText(/Acceptée · en attente de mise en ligne\.$/)).toBeVisible();

    // Avant reconstruction : A est toujours servi sur la page publique, B est accepté en attente.
    await revenirSurLEcran(page);
    await expect(blocContact(page)).toContainText('Acceptée, en attente de mise en ligne');
    await expect(blocContact(page).getByRole('definition')).toContainText(TEL_A_AFFICHE);
    await expect(blocContact(page).locator('[data-correction]')).toContainText(TEL_B_AFFICHE);

    // Page publique illisible : le suivi reste accessible et indique que la publication reste à confirmer.
    await page.evaluate(() => localStorage.setItem('ntanova-faux-ecole-panne', 'servie'));
    await revenirSurLEcran(page);
    await expect(blocContact(page)).toContainText('Acceptée, en attente de mise en ligne');
    await expect(blocContact(page)).toContainText(/ne se lit pas/i);
    await expect(blocContact(page).locator('[data-correction]')).toContainText(TEL_B_AFFICHE);
    await page.evaluate(() => localStorage.removeItem('ntanova-faux-ecole-panne'));

    // Après reconstruction : la page sert B et 2027-2028 ; NTanova constate la mise en ligne.
    await page.evaluate((c) => localStorage.removeItem(c), CLE_PAGE_SERVIE);
    await revenirSurLEcran(page);
    await expect(blocContact(page).getByRole('term')).toHaveText('Sur votre page');
    await expect(blocContact(page).getByRole('definition')).toContainText(TEL_B_AFFICHE);
    await expect(blocContact(page).getByRole('definition')).toContainText('2027-2028');

    await admin.getByRole('tab', { name: 'À mettre en ligne' }).click();
    await admin.evaluate(
      ([cle, site]) => {
        const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
          propositions: { rubrique?: string; revisionAcceptee: string }[];
        };
        const p = e.propositions.find((x) => x.rubrique === 'contact')!;
        localStorage.setItem(cle, JSON.stringify({ [site]: p.revisionAcceptee }));
      },
      [CLE_SERVIE_CONTACT, FLAMBOYANTS_LOANDJILI] as const,
    );
    await carte.getByRole('button', { name: 'Constater la mise en ligne' }).click();
    await expect(admin.getByText(/^La version acceptée est servie : en ligne\./)).toBeVisible();

    await revenirSurLEcran(page);
    await allerA(page, 'Suivi');
    await expect(
      suiviContact(page).getByText('Votre contact et vos inscriptions sont sur votre page.'),
    ).toBeVisible();
    await expect(
      suiviContact(page)
        .getByRole('list', { name: 'Où en est votre correction' })
        .getByRole('listitem'),
    ).toHaveText([/Envoyée.*fait/, /Relue par NTanova.*fait/, /Sur votre page.*fait/]);
    await sansDebordement(page);
    await page.setViewportSize({ width: 1280, height: 800 });
    await allerA(page, 'Ma page');
    await sansDebordement(page);
  });

  test('page non confirmée (pas de WhatsApp), retrait avec et sans repli enseigne, et isolement d’un mandat limité à un site', async ({
    page,
  }) => {
    // Plateau : page non confirmée, aucun numéro public, numéro d'enseigne en repli.
    await ouvrirEspace(page, /Bicala School/, /Plateau/);
    await expect(blocContact(page).getByRole('definition')).toContainText(
      `${ENSEIGNE_PLATEAU} (lu sur l’enseigne)`,
    );

    await blocContact(page)
      .getByRole('button', { name: 'Modifier : le contact et les inscriptions' })
      .click();
    await expect(page.locator('[data-page-non-confirmee]')).toContainText(
      'bouton WhatsApp n’apparaîtra qu’une fois la page confirmée',
    );
    await expect(page.locator('[data-numero-enseigne]')).toContainText(ENSEIGNE_PLATEAU);

    // Ajout d'un numéro public sur page non confirmée : Appeler oui, WhatsApp absent.
    await page.getByRole('button', { name: 'Ajouter un numéro public' }).click();
    await page.getByLabel('Numéro public de ce site').fill('06 600 77 88');
    await page.getByLabel(/Je peux publier ce numéro au nom de l’école/).check();
    await expect(apercuFamille(page)).toContainText('+242 06 600 77 88');
    await expect(apercuFamille(page)).toContainText('Appeler');
    await expect(apercuFamille(page).locator('[data-apercu-whatsapp]')).toHaveCount(0);
    await expect(apercuFamille(page)).toContainText(/n’est pas encore confirmée/);

    // Retrait AVEC numéro d'enseigne en repli (Plateau avec un numéro public existant).
    await page.evaluate((site) => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
        pages: Record<string, { telephonePublic: string | null; accordLe: string | null }>;
      };
      if (e.pages[site]) {
        e.pages[site].telephonePublic = '242066009900';
        e.pages[site].accordLe = '2026-11-15';
      }
      localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
    }, BICALA_PLATEAU);
    await page.reload();
    await allerA(page, 'Ma page');
    await blocContact(page)
      .getByRole('button', { name: 'Modifier : le contact et les inscriptions' })
      .click();
    await page.getByRole('button', { name: 'Retirer le numéro public' }).click();
    await expect(page.locator('[data-contact-retrait]')).toContainText(
      'utilisera en repli le numéro lu sur l’enseigne',
    );
    await expect(page.locator('[data-contact-retrait]')).toContainText(ENSEIGNE_PLATEAU);
    await expect(apercuFamille(page).locator('[data-apercu-appeler]')).toContainText('Appeler');
    await expect(apercuFamille(page)).toContainText(ENSEIGNE_PLATEAU);
    await expect(apercuFamille(page).locator('[data-apercu-whatsapp]')).toHaveCount(0);

    // Retrait SANS numéro d'enseigne (Loandjili) : aucun bouton Appeler ni WhatsApp.
    await choisirLeSite(page, /Loandjili/);
    await allerA(page, 'Ma page');
    await blocContact(page)
      .getByRole('button', { name: 'Modifier : le contact et les inscriptions' })
      .click();
    await page.getByRole('button', { name: 'Retirer le numéro public' }).click();
    await expect(page.locator('[data-contact-retrait]')).toContainText(
      'aucun bouton Appeler ni WhatsApp ne paraîtra',
    );
    await expect(apercuFamille(page).locator('[data-apercu-appeler]')).toHaveCount(0);
    await expect(apercuFamille(page).locator('[data-apercu-whatsapp]')).toHaveCount(0);

    // Mandat limité à Plateau : Moungali n'est pas accessible à ce compte.
    await page.evaluate((moungali) => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
        mandats: { siteId: string | null }[];
      };
      e.mandats = e.mandats.filter((m) => m.siteId !== moungali);
      localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
    }, BICALA_MOUNGALI);
    await page.reload();
    await expect(page.getByText(/Moungali/)).toHaveCount(0);
    await sansDebordement(page);
  });
});
