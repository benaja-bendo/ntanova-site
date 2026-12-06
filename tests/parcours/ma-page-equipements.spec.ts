// Lot 3 SaaS : « Ma page » en vue d'ensemble (le site, la fiche publique et son lien, les rubriques et leur état), puis la
// rubrique « Équipements et services » : lire ce que dit la fiche (et qui le dit), préparer, prévisualiser, envoyer ; la
// relecture par NTanova (précision, acceptation, constat de mise en ligne). Sur le faux serveur, qui rejoue les règles de
// la base ; la base elle-même (mandat, version de départ, gestes simultanés) est éprouvée par
// `supabase/tests/lot_3_equipements_proposes.test.sql` et `lot_3_equipements_concurrence.test.sql`.
import { expect, test, type Page } from '@playwright/test';
import {
  JETONS_EXEMPLE,
  MANGUIERS_MPITA,
  PALMIERS_CENTRE,
} from '../../src/infra/faux/espace-ecole';
import { CLE_SERVIE_EQUIPEMENTS } from '../../src/infra/faux/relecture-vitrine';
import { allerA } from './aides';

test.beforeEach(async ({ context }) => {
  await context.addInitScript(() => {
    const w = window as unknown as { __violations: string[] };
    w.__violations = [];
    document.addEventListener('securitypolicyviolation', (e) =>
      w.__violations.push(`${e.effectiveDirective} ${e.blockedURI}`),
    );
  });
});

const violations = (page: Page) =>
  page.evaluate(() => (window as unknown as { __violations: string[] }).__violations);
const sansDebordement = async (page: Page) =>
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
    page.viewportSize()!.width,
  );
const revenirSurLEcran = (page: Page) =>
  page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));

/** La directrice des Palmiers (site Centre) ouvre son invitation, se connecte et l'accepte. */
async function accepter(page: Page) {
  await page.goto('/mon-ecole/');
  await page.evaluate(() =>
    localStorage.setItem('ntanova-faux-ecole-compte', 'directrice@exemple.test'),
  );
  await page.goto(`/mon-ecole/#invitation=${JETONS_EXEMPLE.palmiers}`);
  await page.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
  await page
    .getByRole('region', { name: 'Votre invitation' })
    .getByRole('button', { name: 'Accepter', exact: true })
    .click();
  // L'état attendu est l'accès ouvert (l'écran « Vos accès » ne dure que le temps de la relecture, ~200 ms).
  await expect(page.getByText('Invitation acceptée : votre accès est ouvert')).toBeVisible();
}

const lireEtat = (page: Page) =>
  page.evaluate(
    () =>
      JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
        propositions?: { statut: string; rubrique?: string; revisionAcceptee?: string }[];
      },
  );
const modifierEtat = (page: Page, code: string) =>
  page.evaluate((c) => {
    const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as Record<
      string,
      unknown
    >;
    new Function('e', c)(e);
    localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
  }, code);

const ficheDuSite = (page: Page) => page.getByRole('region', { name: 'Ma page en ligne' });
const carteRubrique = (page: Page) =>
  page.getByRole('region', { name: 'Équipements et services', exact: true });
const ouvrirEquipements = async (page: Page) => {
  await page.getByRole('button', { name: 'Modifier : les équipements et services' }).click();
  await expect(
    page.getByRole('heading', { level: 2, name: 'Équipements et services' }),
  ).toBeFocused();
};
const equipement = (page: Page, nom: string) => page.getByRole('group', { name: nom, exact: true });
// Les pastilles se touchent par leur libellé (le bouton radio lui-même est caché sous la pastille).
const choisir = async (
  page: Page,
  nom: string,
  etat: 'Il y en a' | 'Il n’y en a pas' | 'Non précisé',
) => {
  await equipement(page, nom).getByText(etat, { exact: true }).click();
  await expect(equipement(page, nom).getByRole('radio', { name: etat, exact: true })).toBeChecked();
};
const apercu = (page: Page) => page.getByRole('region', { name: 'Aperçu avant envoi' });
const envoyer = (page: Page) => page.getByRole('button', { name: 'Envoyer à NTanova' });
const suivi = (page: Page) =>
  page.getByRole('region', { name: 'Votre dernière correction des équipements' });

test.describe('Ma page : la vue d’ensemble et les équipements', () => {
  test('reconnaître son site, ouvrir et copier le lien de la fiche, voir les rubriques et leur état', async ({
    page,
    context,
  }) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await accepter(page);
    await page.getByRole('button', { name: 'Gérer ma page' }).click();
    await expect(page.getByRole('heading', { level: 1, name: 'Ma page' })).toBeFocused();
    // Reprise du 05/12 : la page commence comme la fiche, par le nom de l'école et le site.
    await expect(
      page.getByRole('heading', { level: 2, name: '[Exemple] École les Palmiers' }),
    ).toBeVisible();
    await expect(page.locator('[data-en-tete-page]').getByText(/^Site Centre/)).toBeVisible();

    // La fiche que lisent les familles, sur l'origine de production ; son lien se copie.
    await expect(ficheDuSite(page).getByRole('link', { name: /Voir ma page/ })).toHaveAttribute(
      'href',
      'https://ntanova.com/ecoles/482913/',
    );
    await ficheDuSite(page).getByRole('button', { name: 'Copier le lien de ma page' }).click();
    await expect(ficheDuSite(page).getByRole('status')).toHaveText('Lien copié.');
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(
      'https://ntanova.com/ecoles/482913/',
    );

    // Lot C1 : la page bloc par bloc, dans l'ordre des planches ; les deux rubriques à circuit à leur rang, avec ce qu'elles
    // disent aujourd'hui et leur état ; les autres, la version publiée et « Demander un changement à NTanova ».
    const titres = await page.getByRole('heading', { level: 3 }).allTextContents();
    expect(titres.indexOf('Horaires')).toBeGreaterThan(titres.indexOf('Frais'));
    expect(titres.indexOf('Équipements et services')).toBeGreaterThan(titres.indexOf('Horaires'));
    // Les commandes de modification couvrent les rubriques du lot 1 et les circuits déjà actifs.
    expect(await page.getByRole('button', { name: /^Modifier/ }).count()).toBeGreaterThanOrEqual(7);
    await expect(page.locator('[data-action="ouvrir-identite"]')).toBeVisible();
    await expect(page.locator('[data-action="ouvrir-localisation"]')).toBeVisible();
    await expect(page.locator('[data-action="ouvrir-images"]')).toBeVisible();
    await expect(
      carteRubrique(page).getByText('Il y en a : Clôture, Électricité. Il n’y en a pas : Cantine.'),
    ).toBeVisible();
    // Lu sur la page servie (reprise du 05/12).
    await expect(
      carteRubrique(page).getByText('Sur votre page', { exact: true }).first(),
    ).toBeVisible();
    const blocFrais = page.getByRole('region', { name: /^Frais/ });
    const demanderFrais = blocFrais.getByRole('link', {
      name: /^Demander un changement à NTanova/,
    });
    if (await demanderFrais.count()) {
      await expect(demanderFrais).toHaveAttribute(
        'href',
        '/contact/fiche/482913/?sujet=ecole&motif=frais&depuis=direct',
      );
    } else {
      await expect(blocFrais.getByRole('button', { name: /^Modifier/ })).toBeVisible();
      await expect(blocFrais).not.toContainText('Délégation P10 requise');
    }
    await sansDebordement(page);
    expect(await violations(page)).toEqual([]);
  });

  test('sans presse-papiers, le lien reste à sélectionner ; sans fiche publiée, rien à ouvrir', async ({
    page,
  }) => {
    await page.addInitScript(() =>
      Object.defineProperty(navigator, 'clipboard', { value: undefined, configurable: true }),
    );
    await accepter(page);
    await allerA(page, 'Ma page');
    await ficheDuSite(page).getByRole('button', { name: 'Copier le lien de ma page' }).click();
    await expect(ficheDuSite(page).getByRole('status')).toHaveText(
      'Copie impossible ici. Le lien : https://ntanova.com/ecoles/482913/',
    );
    await modifierEtat(page, `for (const s of e.sites) s.publie = false;`);
    await revenirSurLEcran(page);
    await expect(
      ficheDuSite(page).getByText('La page de ce site n’est pas encore visible des familles.'),
    ).toBeVisible();
    await expect(page.getByRole('link', { name: /Voir ma page/ })).toHaveCount(0);
  });

  test('lire qui dit quoi, préparer, prévisualiser, envoyer une seule fois, suivre', async ({
    page,
  }) => {
    await accepter(page);
    await allerA(page, 'Ma page');
    await ouvrirEquipements(page);

    // Ce que dit la fiche, et qui le dit : NTanova sur place, ou l'école.
    const catalogue = page.getByRole('list', { name: 'Équipements enregistrés au catalogue' });
    await expect(catalogue.getByRole('listitem')).toHaveText([
      /^CantineLes élèves apportent leur repasabsent, d’après l’école \(/,
      /^Clôturevu sur place par NTanova le /,
      /^Électricitédit par l’école le /,
    ]);
    await expect(
      equipement(page, 'Clôture').getByText(/^Aujourd’hui : il y en a, vu sur place/),
    ).toBeVisible();
    await expect(equipement(page, 'Eau').getByText('Aujourd’hui : rien n’est dit.')).toBeVisible();

    // Rien de changé : rien ne part.
    await envoyer(page).click();
    await expect(page.getByText('Changez au moins un équipement avant d’envoyer.')).toBeVisible();

    // Préparer : une cantine désormais, une bibliothèque absente, la clôture retirée, une infirmerie en plus.
    await choisir(page, 'Cantine', 'Il y en a');
    await equipement(page, 'Cantine')
      .getByLabel(/Précision/)
      .fill('Repas chauds à midi');
    await choisir(page, 'Bibliothèque', 'Il n’y en a pas');
    await choisir(page, 'Clôture', 'Non précisé');
    await page.getByLabel('Un autre équipement ou service').fill('Infirmerie');
    await page.getByRole('button', { name: 'Ajouter' }).click();
    await expect(
      equipement(page, 'Infirmerie').getByRole('radio', { name: 'Il y en a', exact: true }),
    ).toBeChecked();
    // Un retour exact à ce que dit la page n'est pas un changement ; « Garder ce que dit la page » l'efface aussi.
    await choisir(page, 'Électricité', 'Il n’y en a pas');
    await expect(apercu(page).getByText('Vos changements (5) :')).toBeVisible();
    await equipement(page, 'Électricité')
      .getByRole('button', { name: /^Garder ce que dit la page/ })
      .click();
    await expect(apercu(page).getByText('Vos changements (4) :')).toBeVisible();

    // L'aperçu : les changements, puis la rubrique telle qu'elle sera après relecture.
    await expect(
      apercu(page).getByRole('list', { name: 'Changements proposés' }).getByRole('listitem'),
    ).toHaveText([
      'Infirmerie : il y en a',
      'Bibliothèque : il n’y en a pas',
      'Cantine : il y en a — Repas chauds à midi',
      'Clôture : non précisé (retiré de votre page)',
    ]);
    await expect(
      apercu(page)
        .getByRole('list', { name: 'Aperçu de la rubrique après relecture' })
        .getByRole('listitem'),
    ).toHaveText([
      /^Infirmeriedit par l’école le /,
      /^Bibliothèqueabsent, d’après l’école/,
      /^CantineRepas chauds à mididit par l’école le /,
      /^Électricitédit par l’école le /,
    ]);

    // Un double appui, avec un réseau lent : une seule proposition ; la fiche ne change pas.
    await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '600'));
    await envoyer(page).dblclick();
    await expect(page.getByText(/^Envoyée à NTanova pour relecture\./)).toBeVisible();
    await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '50'));
    const etat = await lireEtat(page);
    expect(etat.propositions?.filter((p) => p.rubrique === 'equipements')).toHaveLength(1);
    await expect(catalogue.getByRole('listitem')).toHaveCount(3);
    await expect(envoyer(page)).toHaveCount(0);

    // La vue d'ensemble dit l'état ; le retour du navigateur ramène à la rubrique.
    await page.getByRole('button', { name: 'Toutes les rubriques' }).click();
    await expect(
      page.getByRole('heading', { level: 2, name: 'Votre page, rubrique par rubrique' }),
    ).toBeFocused();
    await expect(
      carteRubrique(page).getByText('Correction proposée', { exact: true }),
    ).toBeVisible();
    await expect(carteRubrique(page).getByText('Correction proposée, chez NTanova')).toBeVisible();
    await page.goBack();
    await expect(
      page.getByRole('heading', { level: 2, name: 'Équipements et services' }),
    ).toBeVisible();
    await expect(page.getByRole('region', { name: 'Correction en cours' })).toContainText(
      'Une seule correction des équipements à la fois',
    );
    // Toucher « Ma page » depuis une rubrique ramène à la vue d'ensemble ; le retour, à la rubrique.
    await allerA(page, 'Ma page');
    await expect(
      page.getByRole('heading', { level: 2, name: 'Votre page, rubrique par rubrique' }),
    ).toBeVisible();
    await page.goBack();
    await expect(page.getByRole('region', { name: 'Correction en cours' })).toBeVisible();

    // Suivi : les changements et les trois temps ; l'auteur peut retirer.
    await page.getByRole('button', { name: 'Suivre ma correction' }).click();
    await expect(page.getByRole('heading', { level: 1, name: 'Suivi' })).toBeFocused();
    await expect(suivi(page).getByText('Chez NTanova · rien à faire')).toBeVisible();
    await expect(suivi(page).getByRole('list', { name: 'Changements proposés' })).toContainText(
      'Clôture : non précisé (retiré de votre page)',
    );
    await expect(
      suivi(page).getByRole('list', { name: 'Où en est votre correction' }).getByRole('listitem'),
    ).toHaveText([/Envoyée.*fait/, /Relue par NTanova.*en cours/, /Sur votre page.*à venir/]);
    await suivi(page).getByRole('button', { name: 'Retirer ma proposition' }).click();
    await suivi(page).getByRole('button', { name: 'Oui, retirer' }).click();
    await expect(
      page
        .getByRole('region', { name: 'Corrections précédentes' })
        .getByText('Équipements et services : 4 changements'),
    ).toBeVisible();
    await sansDebordement(page);
    expect(await violations(page)).toEqual([]);
  });

  test('NTanova demande une précision, l’école répond, NTanova accepte ; « sur votre page » seulement quand la révision des équipements est servie', async ({
    page,
    context,
  }) => {
    test.setTimeout(90_000);
    await accepter(page);
    await allerA(page, 'Ma page');
    await ouvrirEquipements(page);
    await choisir(page, 'Cantine', 'Il y en a');
    await equipement(page, 'Cantine')
      .getByLabel(/Précision/)
      .fill('Repas chauds à midi');
    await envoyer(page).click();
    await expect(page.getByText(/^Envoyée à NTanova pour relecture\./)).toBeVisible();
    await allerA(page, 'Suivi');

    // L'administration : la carte dit chaque équipement avant → après, et ce que l'acceptation écrira.
    const admin = await context.newPage();
    await admin.goto('/admin/?scenario=admin#corrections');
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    const carteAdmin = admin.getByRole('article', { name: /Palmiers.*Équipements et services/ });
    await expect(
      carteAdmin.getByText(
        'Cantine : il n’y en a pas (« Les élèves apportent leur repas ») → il y en a (« Repas chauds à midi »)',
      ),
    ).toBeVisible();
    await expect(
      carteAdmin.getByText(/ces lignes deviennent des déclarations de l’école datées du /),
    ).toBeVisible();
    await carteAdmin.getByRole('button', { name: 'Demander une précision' }).click();
    await carteAdmin.getByLabel('La question pour l’école').fill('Tous les jours ?');
    await carteAdmin.getByRole('button', { name: 'Envoyer la question' }).click();
    await expect(admin.getByText(/À reprendre · NTanova a une question\.$/)).toBeVisible();

    // L'école : la question, l'Accueil et la vue d'ensemble disent qu'elle doit répondre.
    await revenirSurLEcran(page);
    await expect(suivi(page).getByText('À vous de répondre')).toBeVisible();
    await allerA(page, 'Accueil');
    await expect(
      page.getByRole('heading', { name: 'NTanova vous pose une question' }),
    ).toBeVisible();
    await allerA(page, 'Ma page');
    await expect(carteRubrique(page).getByText('À vous de répondre')).toBeVisible();
    // Lot C1 : les blocs gardent l'ordre de la page ; la commande du suivi, en haut, devient « Répondre à NTanova ».
    await expect(
      ficheDuSite(page).getByRole('button', { name: 'Répondre à NTanova' }),
    ).toBeVisible();
    await allerA(page, 'Suivi');
    await page.getByLabel('Votre réponse à NTanova').fill('Oui, du lundi au vendredi.');
    await page.getByRole('button', { name: 'Répondre à NTanova' }).click();
    await expect(
      suivi(page).getByText('Votre réponse est partie. NTanova relit votre correction.'),
    ).toBeVisible();

    // NTanova accepte : le catalogue change, la fiche pas encore.
    await admin.getByRole('tab', { name: 'À relire' }).click();
    await expect(carteAdmin.getByText('« Oui, du lundi au vendredi. »')).toBeVisible();
    await carteAdmin.getByRole('button', { name: 'Accepter' }).click();
    await expect(admin.getByText(/Acceptée · en attente de mise en ligne\.$/)).toBeVisible();
    await revenirSurLEcran(page);
    await expect(
      suivi(page).getByText(
        'Équipements acceptés. NTanova doit encore confirmer leur mise en ligne.',
      ),
    ).toBeVisible();
    await expect(suivi(page).getByText(/Acceptée le /)).toBeVisible();
    await expect(suivi(page).getByRole('link', { name: /^Voir ma page/ })).toHaveCount(0);
    // Reprise du 05/12 : acceptée, pas encore servie. Le catalogue porte déjà la correction ; Ma page montre ce que sert
    // encore la page en ligne, et dit que la correction attend sa mise en ligne.
    await allerA(page, 'Ma page');
    await expect(
      carteRubrique(page).getByText('Acceptée, en attente de mise en ligne', { exact: true }),
    ).toBeVisible();
    await expect(carteRubrique(page).getByRole('term')).toHaveText('Sur votre page');
    await expect(carteRubrique(page).getByRole('definition')).toHaveText(
      'Il y en a : Clôture, Électricité. Il n’y en a pas : Cantine.',
    );
    await expect(carteRubrique(page).locator('[data-correction]')).toHaveText(
      'Acceptée par NTanova, attend sa mise en ligneIl y en a : Cantine, Clôture, Électricité.',
    );
    await allerA(page, 'Suivi');

    // La page servie porte la révision des horaires, pas celle des équipements : rien ne passe « en ligne ».
    await admin.getByRole('tab', { name: 'À mettre en ligne' }).click();
    await admin.evaluate(() => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
        propositions: { siteId: string; revisionAcceptee: string }[];
      };
      const p = e.propositions[0]!;
      localStorage.setItem(
        'ntanova-faux-ecole-servie',
        JSON.stringify({ [p.siteId]: p.revisionAcceptee }),
      );
    });
    await carteAdmin.getByRole('button', { name: 'Constater la mise en ligne' }).click();
    await expect(
      admin.getByText('La page servie ne porte aucune version : pas encore en ligne.'),
    ).toBeVisible();
    await expect(carteAdmin).toBeVisible();

    // La production sert la révision acceptée des équipements : en ligne, et l'école le lit.
    await admin.evaluate(
      ([cle, site]) => {
        const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
          propositions: { revisionAcceptee: string }[];
        };
        localStorage.setItem(cle, JSON.stringify({ [site]: e.propositions[0]!.revisionAcceptee }));
      },
      [CLE_SERVIE_EQUIPEMENTS, PALMIERS_CENTRE] as const,
    );
    await carteAdmin.getByRole('button', { name: 'Constater la mise en ligne' }).click();
    await expect(admin.getByText(/^La version acceptée est servie : en ligne\./)).toBeVisible();
    await revenirSurLEcran(page);
    await expect(suivi(page).getByText('Vos équipements sont sur votre page.')).toBeVisible();
    await expect(
      suivi(page).getByRole('list', { name: 'Où en est votre correction' }).getByRole('listitem'),
    ).toHaveText([/Envoyée.*fait/, /Relue par NTanova.*fait/, /Sur votre page.*fait/]);
    await expect(suivi(page).getByText(/Acceptée le .*Constatée sur votre page le /)).toBeVisible();
    await expect(suivi(page).getByRole('link', { name: /^Voir ma page/ })).toHaveAttribute(
      'href',
      'https://ntanova.com/ecoles/482913/',
    );
    await allerA(page, 'Ma page');
    await expect(carteRubrique(page).getByRole('term')).toHaveText('Sur votre page');
    await expect(carteRubrique(page).getByRole('definition')).toHaveText(
      'Il y en a : Cantine, Clôture, Électricité.',
    );
    await expect(carteRubrique(page).locator('[data-correction]')).toHaveCount(0);
    expect(await violations(admin)).toEqual([]);
  });

  test('une fiche changée pendant la saisie : rien ne part sur une version dépassée, rien ne s’écrit par-dessus', async ({
    page,
    context,
  }) => {
    await accepter(page);
    await allerA(page, 'Ma page');
    await ouvrirEquipements(page);
    await choisir(page, 'Cantine', 'Il y en a');

    // NTanova note l'eau pendant que l'école prépare, et la page se relit au retour sur l'écran : l'écran le dit, le
    // changement de l'école reste.
    const catalogue = page.getByRole('list', { name: 'Équipements enregistrés au catalogue' });
    await modifierEtat(
      page,
      `const p = e.pages['${PALMIERS_CENTRE}']; p.equipements.push({ cle: 'eau', nom: null, etat: 'present', source: 'terrain', ditLe: '2026-12-01', precision: null }); p.revisionEquipements = '7e000000-0000-4000-8000-0000000000aa';`,
    );
    await revenirSurLEcran(page);
    await expect(page.getByText(/^La page a changé pendant votre saisie/)).toBeVisible();
    await expect(catalogue.getByText('Eau', { exact: true })).toBeVisible();
    const ecarts = page.getByRole('region', { name: 'Ce qui a changé sur la page' });
    await expect(ecarts.getByRole('listitem')).toHaveText([
      /^Eau : rien n’était dit → il y en a, vu sur place par NTanova le 1 déc\. 2026\.$/,
    ]);
    await expect(
      equipement(page, 'Cantine').getByRole('radio', { name: 'Il y en a', exact: true }),
    ).toBeChecked();
    // Pas d'envoi tant que la personne n'a pas confirmé avoir relu.
    await envoyer(page).click();
    await expect(
      page.getByText('Relisez ce qui a changé sur la page, puis confirmez vos changements.'),
    ).toBeVisible();
    expect((await lireEtat(page)).propositions ?? []).toHaveLength(0);
    await ecarts.getByRole('button', { name: 'J’ai relu : garder mes changements' }).click();

    // Changée encore, sans relecture : l'envoi sur la version dépassée est refusé, la page se relit, la saisie reste.
    await modifierEtat(
      page,
      `const p = e.pages['${PALMIERS_CENTRE}']; p.equipements = p.equipements.filter((l) => l.cle !== 'eau'); p.revisionEquipements = '7e000000-0000-4000-8000-0000000000ab';`,
    );
    await envoyer(page).click();
    await expect(
      page.getByText('La page a changé depuis votre lecture. Relisez-la avant d’envoyer.'),
    ).toBeVisible();
    await expect(catalogue.getByText('Eau', { exact: true })).toHaveCount(0);
    await expect(ecarts.getByRole('listitem')).toHaveText([
      /^Eau : il y en a, vu sur place par NTanova le 1 déc\. 2026 → plus rien n’est dit\.$/,
    ]);
    await expect(
      equipement(page, 'Cantine').getByRole('radio', { name: 'Il y en a', exact: true }),
    ).toBeChecked();
    expect((await lireEtat(page)).propositions ?? []).toHaveLength(0);
    // Relu et confirmé, l'envoi part sur la version relue.
    await ecarts.getByRole('button', { name: 'J’ai relu : garder mes changements' }).click();
    await envoyer(page).click();
    await expect(page.getByText(/^Envoyée à NTanova pour relecture\./)).toBeVisible();

    // Puis l'administration change la cantine avant la relecture : la carte le dit, « Accepter » est fermé.
    await modifierEtat(
      page,
      `const p = e.pages['${PALMIERS_CENTRE}']; p.equipements = p.equipements.map((l) => l.cle === 'cantine' ? { ...l, precision: 'Repas le mercredi', ditLe: '2026-12-02' } : l);`,
    );
    const admin = await context.newPage();
    await admin.goto('/admin/?scenario=admin#corrections');
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    const carteAdmin = admin.getByRole('article', { name: /Palmiers.*Équipements et services/ });
    await expect(
      carteAdmin.getByText('Les équipements de la fiche ont changé depuis l’envoi', {
        exact: false,
      }),
    ).toBeVisible();
    await expect(
      carteAdmin.getByText(/^Au catalogue aujourd’hui : il n’y en a pas \(« Repas le mercredi »\)/),
    ).toBeVisible();
    await expect(carteAdmin.getByRole('button', { name: 'Accepter' })).toBeDisabled();
  });

  test('un brouillon repris après un changement de la même ligne : rien ne s’écrit en silence, l’écran dit ce qui a changé', async ({
    page,
  }) => {
    await accepter(page);
    await allerA(page, 'Ma page');
    await ouvrirEquipements(page);
    await choisir(page, 'Cantine', 'Il y en a');
    await equipement(page, 'Cantine')
      .getByLabel(/Précision/)
      .fill('Repas chauds');
    // La personne passe à autre chose ; son brouillon reste.
    await page.getByRole('button', { name: 'Toutes les rubriques' }).click();

    // Pendant ce temps, NTanova redit la cantine autrement ; la page se relit au retour sur l'écran.
    await modifierEtat(
      page,
      `const p = e.pages['${PALMIERS_CENTRE}']; p.equipements = p.equipements.map((l) => l.cle === 'cantine' ? { ...l, precision: 'Repas le mercredi', ditLe: '2026-12-02' } : l); p.revisionEquipements = '7e000000-0000-4000-8000-0000000000ac';`,
    );
    await revenirSurLEcran(page);
    await page
      .getByRole('button', { name: 'Reprendre la saisie : les équipements et services' })
      .click();
    await expect(
      equipement(page, 'Cantine').getByRole('radio', { name: 'Il y en a', exact: true }),
    ).toBeChecked();

    // Toucher une autre ligne, puis envoyer : rien ne part sur la page relue sans que la personne l'ait vue.
    await choisir(page, 'Eau', 'Il y en a');
    await envoyer(page).click();
    const parti = page.getByText(/^Envoyée à NTanova pour relecture\./);
    const arrete = page.getByText(
      'Relisez ce qui a changé sur la page, puis confirmez vos changements.',
    );
    await expect(parti.or(arrete)).toBeVisible();
    await expect(parti).toHaveCount(0);
    expect((await lireEtat(page)).propositions ?? []).toHaveLength(0);

    // L'écran dit ce qui a changé, ligne par ligne, et ce que la personne y corrige.
    const ecarts = page.getByRole('region', { name: 'Ce qui a changé sur la page' });
    await expect(ecarts.getByRole('listitem')).toHaveText([
      /^Cantine : il n’y en a pas \(« Les élèves apportent leur repas »\), dit par l’école le .+ → il n’y en a pas \(« Repas le mercredi »\), dit par l’école le 2 déc\. 2026\.Vous la corrigez aussi : il y en a — Repas chauds\.$/,
    ]);
    await expect(arrete).toBeVisible();

    // Confirmer : la correction part, posée sur la page relue.
    await ecarts.getByRole('button', { name: 'J’ai relu : garder mes changements' }).click();
    await expect(ecarts).toHaveCount(0);
    await envoyer(page).click();
    await expect(page.getByText(/^Envoyée à NTanova pour relecture\./)).toBeVisible();
    const etat = (await lireEtat(page)) as {
      propositions?: { departEquipements?: { cle: string; precision: string | null }[] }[];
    };
    expect(
      etat.propositions?.[0]?.departEquipements?.find((l) => l.cle === 'cantine')?.precision,
    ).toBe('Repas le mercredi');
    await sansDebordement(page);
    expect(await violations(page)).toEqual([]);
  });

  test('un accès déplacé vers un autre site pendant la saisie n’envoie rien ; des entrées suspendues se disent', async ({
    page,
  }) => {
    await accepter(page);
    await allerA(page, 'Ma page');
    await ouvrirEquipements(page);
    await choisir(page, 'Toilettes', 'Il y en a');

    // NTanova suspend les nouvelles entrées : refus, la page relue le dit, la saisie reste gardée pour plus tard.
    await modifierEtat(page, `e.entreesOuvertes = false;`);
    await envoyer(page).click();
    await expect(
      page
        .getByText('NTanova a suspendu les nouvelles corrections pour le moment.', { exact: false })
        .first(),
    ).toBeVisible();
    await expect(envoyer(page)).toHaveCount(0);
    await modifierEtat(page, `e.entreesOuvertes = true;`);
    await revenirSurLEcran(page);
    await expect(
      equipement(page, 'Toilettes').getByRole('radio', { name: 'Il y en a', exact: true }),
    ).toBeChecked();

    // L'accès de la personne passe sur un autre site : la base refuse pour celui-ci, les accès se relisent.
    await modifierEtat(page, `for (const m of e.mandats) m.siteId = '${MANGUIERS_MPITA}';`);
    await envoyer(page).click();
    await expect(page.getByRole('heading', { name: 'Vos accès', exact: true })).toBeVisible();
    await expect(
      page.getByRole('status').filter({
        hasText: /Votre accès ne permet plus de proposer une correction pour ce site/,
      }),
    ).toBeVisible();
    expect((await lireEtat(page)).propositions ?? []).toHaveLength(0);
  });

  test('la vue d’ensemble et l’éditeur tiennent à 360, 768 et 1 280 px', async ({ page }) => {
    await accepter(page);
    await allerA(page, 'Ma page');
    for (const largeur of [360, 768, 1280]) {
      await page.setViewportSize({ width: largeur, height: largeur === 360 ? 640 : 900 });
      await expect(ficheDuSite(page)).toBeVisible();
      await sansDebordement(page);
    }
    await ouvrirEquipements(page);
    await page
      .getByLabel('Un autre équipement ou service')
      .fill('Salle de classe climatisée et bibliothèque numérique');
    await page.getByRole('button', { name: 'Ajouter' }).click();
    await choisir(page, 'Transport scolaire', 'Il n’y en a pas');
    for (const largeur of [360, 768, 1280]) {
      await page.setViewportSize({ width: largeur, height: largeur === 360 ? 640 : 900 });
      await expect(apercu(page)).toBeVisible();
      await sansDebordement(page);
    }
    expect(await violations(page)).toEqual([]);
  });
});
