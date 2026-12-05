// Lot C2-a (ticket 288) : le mot de la direction, commun à l'établissement, proposé depuis « Ma page » et relu dans
// « Corrections ». Sur le faux serveur (scénario `bicala-mot`), qui rejoue les règles de la base ; la base elle-même
// (portée d'établissement, une seule proposition ouverte, accord daté, constat refusé sur une page non confirmée, gestes
// simultanés) est éprouvée par `supabase/tests/lot_c2a_mot_*.test.sql` et `outils/recette/exercice-mot.mjs` (vraie API,
// constructions réelles servies par Wrangler).
//
// Protégé ici : avant l'envoi, l'écran dit où le mot paraîtra et où non ; un accès limité au site le lit sans bouton
// d'envoi ; le texte reste dans l'onglet ; une réponse perdue ne fait qu'une proposition ; Ma page distingue le mot servi,
// la correction proposée et la correction acceptée en attente (l'ancien texte reste servi jusqu'à la reconstruction) ;
// « Corrections » montre l'ancien et le nouveau texte côte à côte, et le constat se fait sur une page qui montre le mot.
import { expect, test, type Page } from '@playwright/test';
import { BICALA_PLATEAU } from '../../src/infra/faux/scenario-bicala';
import { CLE_PAGE_SERVIE } from '../../src/infra/faux/espace-ecole';
import { CLE_SERVIE_MOT } from '../../src/infra/faux/relecture-vitrine';
import { allerA, choisirLeSite } from './aides';

const ANCIEN = '[Exemple] Une école de quartier, attentive à chaque enfant.';
const NOUVEAU = '[Exemple] Une école de quartier ouverte à toutes les familles du Plateau.';

const revenirSurLEcran = (page: Page) =>
  page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
const sansDebordement = async (page: Page) =>
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
    page.viewportSize()!.width,
  );

/** La directrice fictive (accès à tout Bicala School, accès limité à Loandjili chez Les Flamboyants) ouvre Ma page. */
async function entrer(page: Page, site: RegExp) {
  await page.goto('/mon-compte/?scenario=bicala-mot');
  await page.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
  await page
    .getByRole('region', { name: 'Mes espaces' })
    .getByRole('button', { name: /Bicala School/ })
    .first()
    .click();
  await choisirLeSite(page, site);
  await allerA(page, 'Ma page');
}

const bloc = (page: Page) =>
  page.getByRole('main').getByRole('region', { name: 'Mot de la direction', exact: true });
const ouParait = (page: Page) => page.locator('[data-ou-parait-le-mot]').first();
const suivi = (page: Page) =>
  page.getByRole('region', { name: 'Votre dernière correction du mot de la direction' });

test.describe('Ma page : le mot de la direction (lot C2-a)', () => {
  test('dire où il paraîtra, écrire, garder le texte dans l’onglet, envoyer une seule fois, relire côte à côte, accepter : l’ancien texte reste servi jusqu’à la reconstruction', async ({
    page,
    context,
  }) => {
    test.setTimeout(90_000);
    await entrer(page, /Plateau/);

    // Servi : la page confirmée de Plateau montre le mot ; il est commun aux deux sites.
    await expect(bloc(page).getByRole('term')).toHaveText('Sur votre page');
    await expect(bloc(page).getByRole('definition')).toHaveText(ANCIEN);
    await expect(bloc(page)).toContainText(
      'Commun à tout l’établissement (2 sites) : il paraît sur 1 page sur 2.',
    );

    // Avant l'envoi : commun à tout l'établissement, paraîtra sur Plateau, pas sur Moungali (non confirmée).
    await bloc(page).getByRole('button', { name: 'Modifier : le mot de la direction' }).click();
    await expect(
      page.getByRole('heading', { level: 2, name: 'Mot de la direction' }),
    ).toBeFocused();
    await expect(ouParait(page)).toContainText('Commun à tout l’établissement (2 sites)');
    await expect(ouParait(page)).toContainText('Paraîtra sur : Plateau.');
    await expect(ouParait(page)).toContainText('Pas sur : Moungali (page non confirmée).');
    const champ = page.getByLabel('Votre mot');
    await champ.evaluate((c: HTMLTextAreaElement) => {
      c.focus();
      c.setSelectionRange(c.value.length, c.value.length);
    });
    await champ.pressSequentially(' Ici aussi.');
    await expect(champ).toHaveValue(`${ANCIEN} Ici aussi.`);
    await champ.fill(NOUVEAU);
    await expect(page.getByText(`${[...NOUVEAU].length} / 400 signes`)).toBeVisible();
    const apercu = page.getByRole('region', { name: 'Aperçu avant envoi' });
    await expect(apercu).toContainText(`« ${ANCIEN} »`);
    await expect(apercu).toContainText(`« ${NOUVEAU} »`);

    // Le texte reste dans l'onglet : revenir à la vue d'ensemble puis reprendre.
    await page.getByRole('button', { name: /Toutes les rubriques/ }).click();
    await expect(bloc(page)).toContainText('Correction commencée, pas envoyée');
    await bloc(page)
      .getByRole('button', { name: 'Reprendre la saisie : le mot de la direction' })
      .click();
    await expect(page.getByLabel('Votre mot')).toHaveValue(NOUVEAU);
    expect(
      await page.evaluate(
        (t) =>
          Object.values(localStorage).some((v) => v.includes(t)) ||
          Object.values(sessionStorage).some((v) => v.includes(t)),
        NOUVEAU,
      ),
    ).toBe(false);

    // Une réponse perdue : l'envoi rejoué ne fait qu'une proposition.
    await page.evaluate(() => localStorage.setItem('ntanova-faux-ecole-perte', '1'));
    await page.getByRole('button', { name: 'Envoyer à NTanova' }).click();
    await expect(
      page.getByText(/La réponse n’est pas arrivée : votre mot est peut-être déjà parti/),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Réessayer l’envoi' }).click();
    await expect(
      page.getByText('NTanova avait déjà reçu ce mot : il n’est parti qu’une fois.'),
    ).toBeVisible();
    const nombre = await page.evaluate(
      () =>
        (
          JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
            propositions?: { rubrique?: string }[];
          }
        ).propositions?.filter((p) => p.rubrique === 'mot').length,
    );
    expect(nombre).toBe(1);

    // Proposé : les familles lisent toujours l'ancien mot.
    await page.getByRole('button', { name: /Toutes les rubriques/ }).click();
    await expect(bloc(page)).toContainText('Correction proposée');
    await expect(bloc(page).getByRole('definition')).toHaveText(ANCIEN);
    await expect(bloc(page).locator('[data-correction]')).toContainText(NOUVEAU);

    // Corrections : ancien et nouveau texte côte à côte, où il paraîtra, ce que l'acceptation écrit.
    const admin = await context.newPage();
    await admin.goto('/admin/?scenario=admin#corrections');
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    const carte = admin.getByRole('article', { name: /Bicala School.*Mot de la direction/ });
    await expect(carte.getByRole('region', { name: 'Texte actuel' })).toContainText(
      `« ${ANCIEN} »`,
    );
    await expect(carte.getByRole('region', { name: 'Texte proposé' })).toContainText(
      `« ${NOUVEAU} »`,
    );
    await expect(carte).toContainText(
      'Paraîtra sur : Plateau. Pas sur : Moungali (non confirmée).',
    );
    await expect(carte).toContainText(/ce mot devient une parole de l’école datée du /);
    await carte.getByRole('button', { name: 'Accepter' }).click();
    await expect(admin.getByText(/Acceptée · en attente de mise en ligne\.$/)).toBeVisible();

    // Accepté, pas reconstruit : l'ancien texte reste servi, la correction attend sa mise en ligne.
    await revenirSurLEcran(page);
    await expect(bloc(page)).toContainText('Acceptée, en attente de mise en ligne');
    await expect(bloc(page).getByRole('definition')).toHaveText(ANCIEN);
    await expect(bloc(page).locator('[data-correction]')).toContainText(NOUVEAU);

    // Reconstruite : la page sert le nouveau texte ; NTanova constate sur la page qui le montre.
    // (Retirer la page figée vaut une nouvelle construction ; Ma page la relit au retour sur l'écran.)
    await page.evaluate((c) => localStorage.removeItem(c), CLE_PAGE_SERVIE);
    await revenirSurLEcran(page);
    await expect(bloc(page).getByRole('term')).toHaveText('Sur votre page');
    await expect(bloc(page).getByRole('definition')).toHaveText(NOUVEAU);
    await admin.getByRole('tab', { name: 'À mettre en ligne' }).click();
    await admin.evaluate(
      ([cle, site]) => {
        const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
          propositions: { rubrique?: string; revisionAcceptee: string }[];
        };
        const p = e.propositions.find((x) => x.rubrique === 'mot')!;
        localStorage.setItem(cle, JSON.stringify({ [site]: p.revisionAcceptee }));
      },
      [CLE_SERVIE_MOT, BICALA_PLATEAU] as const,
    );
    await carte.getByRole('button', { name: 'Constater la mise en ligne' }).click();
    await expect(admin.getByText(/^La version acceptée est servie : en ligne\./)).toBeVisible();
    await revenirSurLEcran(page);
    await allerA(page, 'Suivi');
    await expect(suivi(page).getByText('Votre mot est sur votre page.')).toBeVisible();
    await expect(
      suivi(page).getByRole('list', { name: 'Où en est votre correction' }).getByRole('listitem'),
    ).toHaveText([/Envoyée.*fait/, /Relue par NTanova.*fait/, /Sur votre page.*fait/]);
  });

  test('un accès limité au site lit le mot sans bouton d’envoi ; sans page confirmée, le retrait accepté permet encore de proposer un mot', async ({
    page,
    context,
  }) => {
    // Loandjili : accès limité au site, chez Les Flamboyants.
    await page.goto('/mon-compte/?scenario=bicala-mot');
    await page.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    await page
      .getByRole('region', { name: 'Mes espaces' })
      .getByRole('button', { name: /Flamboyants/ })
      .click();
    await allerA(page, 'Ma page');
    await bloc(page).getByRole('button', { name: 'Lire : le mot de la direction' }).click();
    await expect(page.locator('[data-mot-lecture-seule]')).toContainText(
      'Votre accès est limité au site Loandjili',
    );
    await expect(page.getByLabel('Votre mot')).toHaveCount(0);
    await expect(page.getByRole('button', { name: /Envoyer à NTanova/ })).toHaveCount(0);

    // Bicala sans page confirmée : accepté, il ne paraîtra nulle part.
    await page.evaluate(() => {
      const e = JSON.parse(localStorage.getItem('ntanova-faux-ecole') ?? '{}') as {
        sites: { site: string; confirme?: boolean }[];
      };
      for (const s of e.sites) if (s.site === 'Plateau') s.confirme = false;
      localStorage.setItem('ntanova-faux-ecole', JSON.stringify(e));
    });
    await choisirLeSite(page, /Plateau/);
    await allerA(page, 'Ma page');
    await bloc(page).getByRole('button', { name: 'Modifier : le mot de la direction' }).click();
    await expect(ouParait(page)).toContainText(
      'Accepté, il n’apparaîtra sur aucune page tant qu’aucune n’est confirmée par la direction.',
    );
    await expect(ouParait(page)).toContainText(
      'Pas sur : Moungali (page non confirmée), Plateau (page non confirmée).',
    );
    await page.getByRole('button', { name: 'Proposer de retirer le mot' }).click();
    await expect(page.getByRole('region', { name: 'Aperçu avant envoi' })).toContainText(
      'Retirer le mot de la direction.',
    );
    await page.getByRole('button', { name: 'Proposer le retrait à NTanova' }).click();
    await expect(page.getByText(/^Envoyé à NTanova pour relecture\./)).toBeVisible();
    const admin = await context.newPage();
    await admin.goto('/admin/?scenario=admin#corrections');
    await admin.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    await admin
      .getByRole('article', { name: /Bicala School.*Mot de la direction/ })
      .getByRole('button', { name: 'Accepter' })
      .click();
    await expect(admin.getByText(/Acceptée · en attente de mise en ligne\.$/)).toBeVisible();

    await revenirSurLEcran(page);
    await page.getByRole('button', { name: /Toutes les rubriques/ }).click();
    await expect(bloc(page)).toContainText('Accepté, attend une page confirmée');
    await bloc(page).getByRole('button', { name: 'Modifier : le mot de la direction' }).click();
    await expect(page.getByLabel('Votre mot')).toBeVisible();
    await page.getByLabel('Votre mot').fill(NOUVEAU);
    await page.getByRole('button', { name: 'Envoyer à NTanova' }).click();
    await expect(page.getByText(/^Envoyé à NTanova pour relecture\./)).toBeVisible();
    await sansDebordement(page);
  });
});
