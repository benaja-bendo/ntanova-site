// Lot C2-b : Contact et inscriptions de bout en bout, proposé depuis « Ma page » et relu dans « Corrections ».
// Sur le faux serveur (scénario `bicala-deux-ecoles`), qui rejoue les règles de la base ; la base elle-même (mandat limité
// au site, accord daté, repli enseigne, dates par année scolaire, révision servie, constat avant/après reconstruction,
// deux dates valides et expiration de la première avant reconstruction) est éprouvée par
// `supabase/tests/lot_c2b_contact_propose.test.sql` et `outils/recette/exercice-contact.mjs` (vraie API et constructions
// réelles servies par Wrangler).
import { expect, test, type Locator, type Page } from '@playwright/test';
import {
  BICALA_MOUNGALI,
  BICALA_PLATEAU,
  FLAMBOYANTS_LOANDJILI,
} from '../../src/infra/faux/scenario-bicala';
import { CLE_HTML_SERVIE, CLE_PAGE_SERVIE } from '../../src/infra/faux/espace-ecole';
import { CLE_SERVIE_CONTACT } from '../../src/infra/faux/relecture-vitrine';
import {
  ATTRIBUT_CONTACT_SERVI,
  ATTRIBUT_EQUIPEMENTS_SERVIS,
  ATTRIBUT_HORAIRES_SERVIS,
  encoderContactServi,
} from '../../src/modele/page-servie';
import { allerA, choisirLeSite } from './aides';

const TEL_A_AFFICHE = '+242 05 000 00 02';
const TEL_INTERMEDIAIRE = '06 600 33 44';
const TEL_INTERMEDIAIRE_FORMAT = '+242 066003344';
const TEL_B_SAISI = '06 600 44 55';
const TEL_B_AFFICHE = '+242 06 600 44 55';
const ENSEIGNE_PLATEAU = '+242 06 000 00 01';

const revenirSurLEcran = (page: Page) =>
  page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
const sansDebordement = async (page: Page) =>
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
    page.viewportSize()!.width,
  );

/** Vérifie qu'un contrôle mobile tient strictement entre la barre du haut et la barre du bas (toucher et focus). */
async function horsDesBarresMobiles(page: Page, cible: Locator) {
  await cible.scrollIntoViewIfNeeded();
  const box = (await cible.boundingBox())!;
  const barres = await page.evaluate(() => {
    const h = document.querySelector('.ecole-haut')?.getBoundingClientRect();
    const b = document.querySelector('.ecole-bas')?.getBoundingClientRect();
    return { hautBas: h ? h.bottom : 0, basHaut: b ? b.top : window.innerHeight };
  });
  expect(box.y).toBeGreaterThanOrEqual(barres.hautBas - 1);
  expect(box.y + box.height).toBeLessThanOrEqual(barres.basHaut + 1);
  const intercepte = await page.evaluate(
    ({ x, y }) => {
      const el = document.elementFromPoint(x, y);
      return !!el?.closest('.ecole-haut, .ecole-bas');
    },
    { x: box.x + box.width / 2, y: box.y + box.height / 2 },
  );
  expect(intercepte).toBe(false);
}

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
  test('accord daté (format conservé, nouveau numéro réinitialisé), deux dates valides distinguées, rejeu après coupure, A servi avant reconstruction, page illisible, puis B constaté en ligne ; 360, 375 et 1 280 px', async ({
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

    // Point 1 (mobile 360 px) : « Retirer le numéro public » reste accessible hors des barres fixes.
    const boutonRetirer = page.getByRole('button', { name: 'Retirer le numéro public' });
    await horsDesBarresMobiles(page, boutonRetirer);

    // Point 2 (accord daté) : A saisi et coché -> format/espaces seul garde l'accord -> B saisi réinitialise l'accord
    // et bloque l'envoi jusqu'à reconfirmation (clics réels à 360 px, sans force).
    await page.getByRole('button', { name: 'Corriger le numéro' }).click();
    const champTel = page.getByLabel('Nouveau numéro public de ce site');
    const caseAccord = page.getByLabel(/Je peux publier ce numéro au nom de l’école/);
    const boutonEnvoyer = page.getByRole('button', { name: 'Envoyer à NTanova' });

    await champTel.fill(TEL_INTERMEDIAIRE);
    await horsDesBarresMobiles(page, caseAccord);
    await caseAccord.click();
    await expect(caseAccord).toBeChecked();

    // Simple changement d'espaces / indicatif sur le même numéro normalisé : l'accord reste coché.
    await champTel.fill(TEL_INTERMEDIAIRE_FORMAT);
    await expect(caseAccord).toBeChecked();

    // Nouveau numéro normalisé (B) : la case se décoche et l'envoi réel est bloqué jusqu'à reconfirmation.
    await champTel.fill(TEL_B_SAISI);
    await expect(caseAccord).not.toBeChecked();
    await horsDesBarresMobiles(page, boutonEnvoyer);
    await boutonEnvoyer.click();
    await expect(
      page.getByText(/Confirmez que vous pouvez publier ce numéro au nom de l’école/),
    ).toBeVisible();

    // Focus et toucher sur la case d'accord à 360 px : jamais masquée par les barres fixes.
    await caseAccord.focus();
    await horsDesBarresMobiles(page, caseAccord);
    await caseAccord.click();
    await expect(caseAccord).toBeChecked();

    // Point 3 (dates d'inscription) : date passée refusée, puis deux dates valides ajoutées -> la fiche famille
    // n'affiche que la première (2026-2027), Ma page distingue la visible et l'autre enregistrée (2027-2028).
    await page.getByRole('button', { name: 'Ajouter une date limite' }).click();
    await page.getByLabel('Année scolaire concernée').fill('2026-2027');
    await page.getByLabel('Date limite annoncée').fill('2025-01-10');
    await page.getByRole('button', { name: 'Appliquer cette date' }).click();
    await expect(page.getByText('La date limite ne peut pas être déjà passée.')).toBeVisible();

    await page.getByLabel('Date limite annoncée').fill('2026-12-30');
    await page.getByRole('button', { name: 'Appliquer cette date' }).click();

    await page.getByRole('button', { name: 'Ajouter une date limite' }).click();
    await page.getByLabel('Année scolaire concernée').fill('2027-2028');
    await page.getByLabel('Date limite annoncée').fill('2027-09-30');
    await page.getByRole('button', { name: 'Appliquer cette date' }).click();

    const listeDates = page.getByRole('list', { name: 'Dates limites d’inscription du site' });
    await expect(listeDates).toContainText('Année 2026-2027');
    await expect(listeDates).toContainText('30 décembre 2026');
    await expect(listeDates).toContainText('Année 2027-2028');
    await expect(listeDates).toContainText('30 septembre 2027');

    // Aperçu famille (page confirmée) : Appeler + WhatsApp avec B, échéance visible = 2026-2027, autre = 2027-2028.
    await expect(apercuFamille(page)).toContainText(TEL_B_AFFICHE);
    await expect(apercuFamille(page).locator('[data-apercu-appeler]')).toBeVisible();
    await expect(apercuFamille(page).locator('[data-apercu-whatsapp]')).toBeVisible();
    await expect(apercuFamille(page).locator('[data-apercu-date-visible]')).toContainText(
      '30 décembre 2026',
    );
    await expect(apercuFamille(page).locator('[data-apercu-date-visible]')).toContainText(
      '2026-2027',
    );
    await expect(apercuFamille(page).locator('[data-apercu-autres-dates]')).toContainText(
      '2027-2028',
    );
    await expect(apercuFamille(page).locator('[data-apercu-autres-dates]')).toContainText(
      '30 septembre 2027',
    );

    // Vérifier aussi le dégagement des barres fixes à 375 px avant l'envoi.
    await page.setViewportSize({ width: 375, height: 667 });
    await horsDesBarresMobiles(page, caseAccord);
    await horsDesBarresMobiles(page, boutonEnvoyer);
    await sansDebordement(page);
    await page.setViewportSize({ width: 360, height: 640 });

    // Le brouillon reste dans l'onglet (jamais dans localStorage / sessionStorage).
    await page.getByRole('button', { name: /Toutes les rubriques/ }).click();
    await expect(blocContact(page)).toContainText('Correction commencée, pas envoyée');
    await blocContact(page)
      .getByRole('button', { name: 'Reprendre la saisie : le contact et les inscriptions' })
      .click();
    await expect(champTel).toHaveValue(TEL_B_SAISI);
    await expect(caseAccord).toBeChecked();
    expect(
      await page.evaluate(
        (t) =>
          Object.values(localStorage).some((v) => v.includes(t)) ||
          Object.values(sessionStorage).some((v) => v.includes(t)),
        TEL_B_SAISI,
      ),
    ).toBe(false);

    // Nouvelle tentative après coupure : un seul enregistrement côté serveur (clic réel à 360 px).
    await page.evaluate(() => localStorage.setItem('ntanova-faux-ecole-perte', '1'));
    await boutonEnvoyer.click();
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

    // Proposé : A reste ce qui est sur la page, B et les deux dates distinguées attendent la relecture.
    await page.getByRole('button', { name: /Toutes les rubriques/ }).click();
    await expect(blocContact(page)).toContainText('Correction proposée');
    await expect(blocContact(page).getByRole('definition')).toContainText(TEL_A_AFFICHE);
    await expect(blocContact(page).locator('[data-correction]')).toContainText(TEL_B_AFFICHE);
    await expect(blocContact(page).locator('[data-correction]')).toContainText(
      'Affichée : inscriptions 2026-2027',
    );
    await expect(blocContact(page).locator('[data-correction]')).toContainText(
      'Autre date enregistrée (non affichée) : 2027-2028',
    );

    // Corrections (admin) : relecture puis acceptation, avec distinction échéance affichée / autres dates.
    const admin = await context.newPage();
    await admin.goto('/admin/?scenario=admin#corrections');
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    const carte = admin.getByRole('article', {
      name: /Les Flamboyants.*Contact et inscriptions/,
    });
    await expect(carte).toContainText(TEL_A_AFFICHE);
    await expect(carte).toContainText(TEL_B_AFFICHE);
    await expect(carte.locator('[data-contact-inscriptions-apres]')).toContainText(
      'Échéance affichée sur la fiche famille : 2026-2027',
    );
    await expect(carte.locator('[data-contact-inscriptions-apres]')).toContainText(
      'Autres dates enregistrées (non affichées tant que la précédente n’est pas passée) : 2027-2028',
    );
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

    // Après reconstruction : la page sert B et les deux dates (distinguées) ; NTanova constate la mise en ligne.
    await page.evaluate((c) => localStorage.removeItem(c), CLE_PAGE_SERVIE);
    await revenirSurLEcran(page);
    await expect(blocContact(page).getByRole('term')).toHaveText('Sur votre page');
    await expect(blocContact(page).getByRole('definition')).toContainText(TEL_B_AFFICHE);
    await expect(blocContact(page).getByRole('definition')).toContainText(
      'Affichée : inscriptions 2026-2027',
    );
    await expect(blocContact(page).getByRole('definition')).toContainText(
      'Autre date enregistrée (non affichée) : 2027-2028',
    );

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
    const bandeauConstat = admin.getByText(/^La version acceptée est servie : en ligne\./);
    await expect(bandeauConstat).toBeVisible();
    await expect(bandeauConstat).toContainText('Échéance affichée sur la fiche : 2026-2027');
    await expect(bandeauConstat).toContainText(
      'Autres dates enregistrées (non affichées tant que la précédente n’est pas passée) : 2027-2028',
    );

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

    // 1 280 px : rendu deux colonnes sans débordement.
    await page.setViewportSize({ width: 1280, height: 800 });
    await allerA(page, 'Ma page');
    await sansDebordement(page);
  });

  test('page non confirmée (pas de WhatsApp), retrait réel avec et sans repli enseigne à 360 et 375 px, et isolement d’un mandat limité à un site', async ({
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
    await page.getByLabel(/Je peux publier ce numéro au nom de l’école/).click();
    await expect(apercuFamille(page)).toContainText('+242 06 600 77 88');
    await expect(apercuFamille(page)).toContainText('Appeler');
    await expect(apercuFamille(page).locator('[data-apercu-whatsapp]')).toHaveCount(0);
    await expect(apercuFamille(page)).toContainText(/n’est pas encore confirmée/);

    // Retrait AVEC numéro d'enseigne en repli (Plateau avec un numéro public existant) à 375 px.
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
    await page.setViewportSize({ width: 375, height: 667 });
    await page.reload();
    await allerA(page, 'Ma page');
    await blocContact(page)
      .getByRole('button', { name: 'Modifier : le contact et les inscriptions' })
      .click();
    const btnRetirerPlateau = page.getByRole('button', { name: 'Retirer le numéro public' });
    await horsDesBarresMobiles(page, btnRetirerPlateau);
    await btnRetirerPlateau.click();
    await expect(page.locator('[data-contact-retrait]')).toContainText(
      'utilisera en repli le numéro lu sur l’enseigne',
    );
    await expect(page.locator('[data-contact-retrait]')).toContainText(ENSEIGNE_PLATEAU);
    await expect(apercuFamille(page).locator('[data-apercu-appeler]')).toContainText('Appeler');
    await expect(apercuFamille(page)).toContainText(ENSEIGNE_PLATEAU);
    await expect(apercuFamille(page).locator('[data-apercu-whatsapp]')).toHaveCount(0);

    // Retrait SANS numéro d'enseigne (Loandjili) à 360 px : clic réel sur « Retirer le numéro public ».
    await page.setViewportSize({ width: 360, height: 640 });
    await choisirLeSite(page, /Loandjili/);
    await allerA(page, 'Ma page');
    await blocContact(page)
      .getByRole('button', { name: 'Modifier : le contact et les inscriptions' })
      .click();
    const btnRetirerLoandjili = page.getByRole('button', { name: 'Retirer le numéro public' });
    await horsDesBarresMobiles(page, btnRetirerLoandjili);
    await btnRetirerLoandjili.click();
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

  test('horloge avancée du 29 au 31 décembre avec exactement le même HTML : « Sur votre page » et le constat admin gardent le 30 décembre jusqu’à la reconstruction, et signalent une ancienne fiche sans échéance', async ({
    page,
    context,
  }) => {
    test.setTimeout(90_000);
    await page.clock.install({ time: new Date('2026-12-29T10:00:00Z') });
    const deuxDates = [
      { anneeScolaire: '2026-2027', limite: '2026-12-30' },
      { anneeScolaire: '2027-2028', limite: '2027-09-30' },
    ];
    const rev = '11111111-1111-4111-8111-111111111111';
    const vide = `${ATTRIBUT_HORAIRES_SERVIS}="" ${ATTRIBUT_EQUIPEMENTS_SERVIS}=""`;
    const html29Dec = `<article data-revision-contact="${rev}" data-construite-le="2026-12-29T09:00:00.000Z" ${vide} ${ATTRIBUT_CONTACT_SERVI}="${encoderContactServi(
      {
        telephonePublic: '242050000002',
        numeroEnseigne: null,
        confirme: true,
        inscriptions: deuxDates,
        inscriptionAffichee: { anneeScolaire: '2026-2027', limite: '2026-12-30' },
      },
    )}"></article>`;
    const html31Dec = `<article data-revision-contact="${rev}" data-construite-le="2026-12-31T08:00:00.000Z" ${vide} ${ATTRIBUT_CONTACT_SERVI}="${encoderContactServi(
      {
        telephonePublic: '242050000002',
        numeroEnseigne: null,
        confirme: true,
        inscriptions: deuxDates,
        inscriptionAffichee: { anneeScolaire: '2027-2028', limite: '2027-09-30' },
      },
    )}"></article>`;
    const htmlAncienne = `<article data-revision-contact="${rev}" data-construite-le="2026-12-20T08:00:00.000Z" ${vide} ${ATTRIBUT_CONTACT_SERVI}="${encoderContactServi(
      {
        telephonePublic: '242050000002',
        numeroEnseigne: null,
        confirme: true,
        inscriptions: deuxDates,
      },
    )}"></article>`;

    await ouvrirEspace(page, /Flamboyants/);
    await expect(blocContact(page).getByRole('definition')).toContainText(TEL_A_AFFICHE);

    // Poser les deux dates au catalogue + une proposition acceptée à constater + le HTML exact du 29 décembre.
    await page.evaluate(
      ({ site, cleHtml, html, revision }) => {
        const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
          pages: Record<
            string,
            {
              telephonePublic?: string | null;
              inscriptions?: { anneeScolaire: string; limite: string; declareeLe: string }[];
              revisionContact?: string | null;
            }
          >;
          propositions?: Record<string, unknown>[];
          sites: { id: string; etablissementId: string }[];
          mandats: { compteId: string }[];
        };
        const s = e.sites.find((x) => x.id === site)!;
        const auteur = e.mandats[0]!.compteId;
        e.pages[site]!.inscriptions = [
          { anneeScolaire: '2026-2027', limite: '2026-12-30', declareeLe: '2026-11-10' },
          { anneeScolaire: '2027-2028', limite: '2027-09-30', declareeLe: '2026-12-29' },
        ];
        e.pages[site]!.revisionContact = revision;
        e.propositions = [
          {
            id: '22222222-2222-4222-8222-222222222222',
            rubrique: 'contact',
            siteId: site,
            etablissementId: s.etablissementId,
            auteur,
            base: '{}',
            depart: [],
            propose: [],
            departContact: {
              telephonePublic: '242050000002',
              accordLe: '2026-11-10',
              inscriptions: [
                { anneeScolaire: '2026-2027', limite: '2026-12-30', declareeLe: '2026-11-10' },
              ],
            },
            proposeContact: {
              telephone: null,
              inscriptions: [{ anneeScolaire: '2027-2028', limite: '2027-09-30' }],
            },
            statut: 'en_ligne',
            envoyeeLe: '2026-12-29T08:00:00.000Z',
            changeeLe: '2026-12-29T08:30:00.000Z',
            accepteeLe: '2026-12-29T08:30:00.000Z',
            enLigneLe: '2026-12-29T09:05:00.000Z',
            revisionAcceptee: revision,
            message: null,
            version: 3,
            dialogue: [],
          },
        ];
        localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
        localStorage.setItem(cleHtml, JSON.stringify({ [site]: html }));
      },
      { site: FLAMBOYANTS_LOANDJILI, cleHtml: CLE_HTML_SERVIE, html: html29Dec, revision: rev },
    );

    // 1. Le 29 décembre : Ma page (vue d'ensemble + éditeur Contact) voit le 30 décembre.
    await page.reload();
    await allerA(page, 'Ma page');
    await expect(blocContact(page).getByRole('term')).toHaveText('Sur votre page');
    await expect(blocContact(page).getByRole('definition').first()).toContainText(
      'Affichée : inscriptions 2026-2027 jusqu’au 30 décembre 2026',
    );
    await blocContact(page)
      .getByRole('button', { name: 'Modifier : le contact et les inscriptions' })
      .click();
    await expect(page.locator('[data-inscription-servie]')).toContainText('30 décembre 2026');
    await expect(apercuFamille(page).locator('[data-apercu-date-visible]')).toContainText(
      '30 décembre 2026',
    );
    await page.getByRole('button', { name: /Toutes les rubriques/ }).click();

    // 2. Avancer l'horloge au 31 décembre SANS toucher au HTML servi (ni dans l'école, ni côté admin).
    await page.clock.setFixedTime(new Date('2026-12-31T10:00:00Z'));
    await page.reload();
    await allerA(page, 'Ma page');
    // « Sur votre page » garde le 30 décembre ; l'aperçu de la prochaine construction annonce le 30 septembre.
    await expect(blocContact(page)).toContainText('Mise à jour du site à venir');
    await expect(blocContact(page).getByRole('definition').first()).toContainText(
      'Affichée : inscriptions 2026-2027 jusqu’au 30 décembre 2026',
    );
    await expect(blocContact(page).locator('[data-enregistre]')).toContainText('30 septembre 2027');

    // Dans l'éditeur Contact : distingue l'échéance sur la page en ligne (30 déc), les dates enregistrées et l'aperçu d'une future construction (30 sept).
    await blocContact(page)
      .getByRole('button', { name: 'Modifier : le contact et les inscriptions' })
      .click();
    await expect(page.locator('[data-inscription-servie]')).toContainText('30 décembre 2026');
    await expect(page.locator('[data-inscription-servie]')).toContainText(
      'Prochaine construction : 2027-2028 jusqu’au 30 septembre 2027',
    );
    await expect(page.locator('[data-inscriptions-catalogue]')).toContainText(
      'passée (retirée à la prochaine construction)',
    );
    await expect(page.locator('[data-inscriptions-catalogue]')).toContainText(
      'retenue à la prochaine construction',
    );
    await expect(apercuFamille(page).locator('[data-apercu-date-visible]')).toContainText(
      '30 septembre 2027',
    );
    await page.getByRole('button', { name: /Toutes les rubriques/ }).click();

    // Constat admin le 31 décembre sur EXACTEMENT le même HTML du 29 décembre : garde le 30 décembre !
    await page.evaluate(() => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
        propositions: { statut: string }[];
      };
      e.propositions[0]!.statut = 'acceptee';
      localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
    });
    const admin = await context.newPage();
    await admin.clock.install({ time: new Date('2026-12-31T10:00:00Z') });
    await admin.goto('/admin/?scenario=admin#corrections');
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    await admin.getByRole('tab', { name: 'À mettre en ligne' }).click();
    const carteAdmin = admin.getByRole('article', {
      name: /Les Flamboyants.*Contact et inscriptions/,
    });
    await carteAdmin.getByRole('button', { name: 'Constater la mise en ligne' }).click();
    const bandeauAvant = admin.getByText(/^La version acceptée est servie : en ligne\./);
    await expect(bandeauAvant).toContainText(
      'Échéance affichée sur la fiche : 2026-2027 jusqu’au 30 décembre 2026.',
    );
    await expect(bandeauAvant).toContainText(
      'Prochaine construction : 2027-2028 jusqu’au 30 septembre 2027.',
    );

    // 3. Reconstruction le 31 décembre (nouveau HTML portant `v=2027-2028:2027-09-30`) : les deux écrans basculent.
    await page.evaluate(
      ({ site, cleHtml, html }) => {
        localStorage.setItem(cleHtml, JSON.stringify({ [site]: html }));
      },
      { site: FLAMBOYANTS_LOANDJILI, cleHtml: CLE_HTML_SERVIE, html: html31Dec },
    );
    await revenirSurLEcran(page);
    await expect(blocContact(page).getByRole('term')).toHaveText('Sur votre page');
    await expect(blocContact(page).getByRole('definition')).toContainText(
      'Inscriptions 2027-2028 : jusqu’au 30 septembre 2027',
    );
    await expect(blocContact(page).getByRole('definition')).not.toContainText('30 décembre 2026');
    await blocContact(page)
      .getByRole('button', { name: 'Modifier : le contact et les inscriptions' })
      .click();
    await expect(page.locator('[data-inscription-servie]')).toContainText('30 septembre 2027');
    await expect(page.locator('[data-inscription-servie]')).not.toContainText('30 décembre 2026');
    await page.getByRole('button', { name: /Toutes les rubriques/ }).click();

    await page.evaluate(() => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
        propositions: { statut: string }[];
      };
      e.propositions[0]!.statut = 'acceptee';
      localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
    });
    await admin.reload();
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    await admin.getByRole('tab', { name: 'À mettre en ligne' }).click();
    await carteAdmin.getByRole('button', { name: 'Constater la mise en ligne' }).click();
    const bandeauApres = admin.getByText(/^La version acceptée est servie : en ligne\./);
    await expect(bandeauApres).toContainText(
      'Échéance affichée sur la fiche : 2027-2028 jusqu’au 30 septembre 2027.',
    );
    await expect(bandeauApres).not.toContainText('30 décembre 2026');

    // 4. Ancienne fiche sans `v=` : les deux écrans signalent que l'échéance affichée n'a pas pu être vérifiée.
    await page.evaluate(
      ({ site, cleHtml, html }) => {
        localStorage.setItem(cleHtml, JSON.stringify({ [site]: html }));
      },
      { site: FLAMBOYANTS_LOANDJILI, cleHtml: CLE_HTML_SERVIE, html: htmlAncienne },
    );
    await revenirSurLEcran(page);
    await expect(blocContact(page).locator('[data-avertissement-page]')).toContainText(
      'l’échéance affichée n’a pas pu être vérifiée',
    );
    await expect(blocContact(page).getByRole('definition').first()).not.toContainText(
      '30 septembre 2027',
    );
    await blocContact(page)
      .getByRole('button', { name: 'Modifier : le contact et les inscriptions' })
      .click();
    await expect(page.locator('[data-inscription-servie]')).toContainText(
      'l’échéance affichée n’a pas pu être vérifiée',
    );

    await page.evaluate(() => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
        propositions: { statut: string }[];
      };
      e.propositions[0]!.statut = 'acceptee';
      localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
    });
    await admin.reload();
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    await admin.getByRole('tab', { name: 'À mettre en ligne' }).click();
    await carteAdmin.getByRole('button', { name: 'Constater la mise en ligne' }).click();
    await expect(admin.getByText(/l’échéance affichée n’a pas pu être vérifiée/)).toBeVisible();
  });

  test('supérieur : dépôt des dossiers (Admission) et date limite d’inscription (Contact) restent visibles et en accord avec « Ma page » à 375 et 1 280 px', async ({
    page,
  }) => {
    // 1. Sur la fiche publique construite : les libellés distincts paraissent sur téléphone (375 px) et sur ordinateur (1 280 px).
    await page.setViewportSize({ width: 375, height: 812 });
    await page.goto('/ecoles/institut-superieur-exemple-527064/');
    await expect(page.getByRole('region', { name: 'Dossiers ouverts' })).toContainText(
      'Dépôt des dossiers jusqu’au',
    );
    await expect(page.locator('.carte-contact .contact-alerte')).toBeHidden();
    await page.setViewportSize({ width: 1280, height: 800 });
    await expect(page.locator('.carte-contact a.contact-alerte[href="#admission"]')).toBeVisible();
    await expect(page.locator('.carte-contact a.contact-alerte[href="#admission"]')).toContainText(
      'Dépôt des dossiers jusqu’au',
    );

    await page.setViewportSize({ width: 375, height: 812 });
    await page.goto('/ecoles/groupe-scolaire-exemple-158427/');
    const dataContact = await page
      .locator('article[data-contact-servi]')
      .getAttribute('data-contact-servi');
    expect(dataContact).toContain('v=2030-2031:2030-12-15');
    await expect(page.getByRole('region', { name: 'Inscriptions' })).toBeVisible();
    await expect(page.getByRole('region', { name: 'Inscriptions' })).toContainText(
      'Inscriptions jusqu’au 15 décembre 2030',
    );
    await page.setViewportSize({ width: 1280, height: 800 });
    const alerteInscription = page.locator('.carte-contact p.contact-alerte');
    await expect(alerteInscription).toBeVisible();
    await expect(alerteInscription).toContainText('Inscriptions jusqu’au 15 décembre 2030');
    await expect(alerteInscription).toContainText('Année 2030-2031');

    // 2. Dans « Ma page » sur Loandjili (supérieur avec dossiers ouverts) : dépôt des dossiers dans Admission et échéance
    //    d'inscription dans Contact et inscriptions restent tous deux visibles à 375 px et 1 280 px.
    await page.setViewportSize({ width: 375, height: 812 });
    await ouvrirEspace(page, /Flamboyants/);
    await expect(blocContact(page).getByRole('definition')).toContainText(TEL_A_AFFICHE);

    const htmlSup = `<article data-revision-contact="rev-sup" data-construite-le="2026-12-06T08:00:00Z" data-horaires-servis="" data-equipements-servis="" data-contact-servi="p=242050000002 c=1 d=2030-2031:2030-12-20 v=2030-2031:2030-12-20"></article>`;
    await page.evaluate(
      ({ site, cleHtml, html }) => {
        const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
          pages: Record<
            string,
            {
              inscriptions?: {
                id: string;
                anneeScolaire: string;
                limite: string;
                declareeLe: string;
              }[];
            }
          >;
        };
        e.pages[site]!.inscriptions = [
          {
            id: 'd-sup-1',
            anneeScolaire: '2030-2031',
            limite: '2030-12-20',
            declareeLe: '2026-12-06',
          },
        ];
        localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
        localStorage.setItem(cleHtml, JSON.stringify({ [site]: html }));
      },
      { site: FLAMBOYANTS_LOANDJILI, cleHtml: CLE_HTML_SERVIE, html: htmlSup },
    );
    await revenirSurLEcran(page);

    for (const largeur of [375, 1280]) {
      await page.setViewportSize({ width: largeur, height: 812 });
      const blocAdmission = page
        .getByRole('main')
        .getByRole('region', { name: 'Admission', exact: true });
      await expect(blocAdmission).toContainText('Dépôt des dossiers');
      await expect(blocAdmission).toContainText('jusqu’au');
      await expect(blocContact(page)).toContainText(
        'Inscriptions 2030-2031 : jusqu’au 20 décembre 2030',
      );
      await sansDebordement(page);
    }
  });

  test('délégation explicite du numéro public : responsable et délégué autorisés ; autre mandat sur le site limité aux dates limites d’inscription (relues par NTanova)', async ({
    page,
    context,
  }) => {
    // 1. Bicala — Moungali : mandat « Tient la page » SANS délégation explicite.
    await ouvrirEspace(page, /Bicala School/, /Moungali/);
    await blocContact(page)
      .getByRole('button', { name: 'Modifier : le contact et les inscriptions' })
      .click();
    await expect(page.locator('[data-telephone-delegation-requise]')).toBeVisible();
    await expect(page.locator('[data-telephone-delegation-requise]')).toContainText(
      'dates limites d’inscription',
    );
    await expect(page.getByRole('button', { name: 'Ajouter un numéro public' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Corriger le numéro' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Retirer le numéro public' })).toHaveCount(0);

    // Peut toujours proposer une date limite d'inscription seule, relue par NTanova (D3).
    await page.getByRole('button', { name: 'Ajouter une date limite' }).click();
    const zoneDate = page.locator('[data-formulaire-date]');
    await zoneDate.getByLabel('Année scolaire').fill('2027-2028');
    await zoneDate.getByLabel('Date limite').fill('2027-09-25');
    await zoneDate.getByRole('button', { name: 'Appliquer cette date' }).click();
    await page.getByRole('button', { name: 'Envoyer à NTanova' }).click();
    await expect(page.getByRole('status')).toContainText('Envoyée à NTanova pour relecture');

    // Relecture NTanova dans « Corrections » : la date seule arrive bien en file D3.
    const admin = await context.newPage();
    await admin.goto('/admin/?scenario=admin#corrections');
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    const carteMoungali = admin.getByRole('article', {
      name: /Bicala School.*Moungali.*Contact et inscriptions/,
    });
    await expect(carteMoungali).toContainText('2027-2028');
    await expect(carteMoungali).toContainText('25 septembre 2027');
    await carteMoungali.getByRole('button', { name: 'Accepter', exact: true }).click();
    await expect(admin.getByText(/Acceptée/)).toBeVisible();
    await admin.close();

    // 2. Bicala — Plateau : mandat « Responsable » autorisé sur le numéro public.
    await choisirLeSite(page, /Plateau/);
    await allerA(page, 'Ma page');
    await blocContact(page)
      .getByRole('button', { name: 'Modifier : le contact et les inscriptions' })
      .click();
    await expect(page.locator('[data-telephone-delegation-requise]')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Ajouter un numéro public' })).toBeVisible();

    // 3. Les Flamboyants — Loandjili : mandat « Tient la page » AVEC délégation explicite autorisé sur le numéro public.
    await choisirLeSite(page, /Loandjili/);
    await allerA(page, 'Ma page');
    await blocContact(page)
      .getByRole('button', { name: 'Modifier : le contact et les inscriptions' })
      .click();
    await expect(page.locator('[data-telephone-delegation-requise]')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Corriger le numéro' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Retirer le numéro public' })).toBeVisible();

    // Retrait de la délégation sur Loandjili pendant que l'écran est ouvert : serveur refuse le numéro et l'écran bascule.
    await page.getByRole('button', { name: 'Retirer le numéro public' }).click();
    await page.evaluate((site) => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
        mandats: { siteId: string | null; delegationContact?: boolean }[];
      };
      for (const m of e.mandats) if (m.siteId === site) m.delegationContact = false;
      localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
    }, FLAMBOYANTS_LOANDJILI);
    await page.getByRole('button', { name: 'Envoyer à NTanova' }).click();
    await expect(page.getByRole('alert')).toContainText('délégation explicite');
    await expect(page.locator('[data-telephone-delegation-requise]')).toBeVisible();
  });
});
