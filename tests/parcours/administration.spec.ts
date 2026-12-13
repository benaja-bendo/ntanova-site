import {
  ouvrirContacts,
  ouvrirEcranAdmin,
  ouvrirMaFiche,
  ouvrirLesEcoles,
  fermerContacts,
  retourAuxEcoles,
  ouvrirFiche,
  verifierRetraitEnregistre,
} from './aides';
import { ouvrirGestion } from './aides';
import { expect, test, type Page } from '@playwright/test';
import {
  ouvrirLaFiche,
  publierLaZoneTieTie,
  seConnecter,
  textesPeuLisibles,
  uneFicheEnvoyee,
} from './aides';

// L'administration, construite avec le faux serveur : l'utilisateur du faux
// serveur est à la fois relais (lot Tié-Tié) et administrateur.

test.use({ permissions: ['geolocation'] });

test.describe('administration', () => {
  test(
    'une fiche acceptée devient prête, se publie, et le relais la voit « Acceptée »',
    { tag: '@critique' },
    async ({ page, context }) => {
      await uneFicheEnvoyee(page, context);
      await ouvrirLaFiche(page);
      await ouvrirContacts(page);

      // Le contact de la direction n'est lisible que par l'administration.
      await expect(page.getByText('+242 06 123 45 61')).toBeVisible();
      // Le pont : un message déjà écrit, honnête (ni prix, ni gratuité, ni audience), pour la personne qui a donné son accord.
      const ecrire = page.getByRole('link', { name: /Écrire à la direction sur WhatsApp/ });
      await expect(ecrire).toHaveAttribute('href', /^https:\/\/wa\.me\/242061234561\?text=/);
      const message =
        decodeURIComponent((await ecrire.getAttribute('href')) ?? '').split('?text=')[1] ?? '';
      expect(message).toContain('[École 1]');
      expect(message).not.toMatch(/gratuit|FCFA|prix|tarif|visiteurs|audience/i);
      await ouvrirContacts(page);
      await page.getByRole('button', { name: 'Confirmer sa fonction' }).click();
      await expect(page.getByText('Fonction confirmée', { exact: true })).toBeVisible();

      await fermerContacts(page);

      await page.getByRole('button', { name: 'Accepter', exact: true }).click();
      await expect(page.getByRole('status')).toHaveText(/l’école est prête/);
      await expect(page.getByText('Rien à valider pour le moment.')).toBeVisible();

      // Accepter ne publie pas : l'école attend le geste « Publier ».
      await ouvrirLesEcoles(page);
      const ligne = page.getByRole('row', { name: /\[École 1\]/ });
      await expect(ligne.getByRole('button', { name: 'Publier', exact: true })).toBeVisible();
      await ligne.getByRole('button', { name: 'Publier', exact: true }).click();
      // Elle paraît à la prochaine mise à jour du site : la nuit ne met à jour qu'essai, aucune heure n'est promise.
      await expect(page.getByRole('status')).toHaveText(
        /est publiée.*prochaine mise à jour du site/,
      );
      await expect(page.getByRole('status')).not.toHaveText(/cette nuit|2 h/);
      await expect(
        page
          .getByRole('row', { name: /\[École 1\]/ })
          .getByText('Publiée', { exact: true })
          .filter({ visible: true }),
      ).toBeVisible();

      await page.goto('/relais/#fiches');
      // v2 : la liste dit « En ligne » ; la fiche ouverte dit ses étapes, dont « Acceptée ».
      await expect(page.getByText('En ligne', { exact: true }).last()).toBeVisible({
        timeout: 15_000,
      });
      await ouvrirMaFiche(page, '[École 1]');
      await expect(page.getByRole('list', { name: 'Où en est la fiche' })).toContainText(
        'Acceptée',
      );
      await expect(page.getByText('Confirmé · promoteur')).toBeVisible();
    },
  );

  test(
    'une demande de correction arrive au relais avec son message',
    { tag: '@critique' },
    async ({ page, context }) => {
      await uneFicheEnvoyee(page, context);
      await ouvrirLaFiche(page);
      await ouvrirContacts(page);

      await fermerContacts(page);

      await page.getByRole('button', { name: 'Demander une correction' }).click();
      await page.getByLabel('Motif').selectOption('photo_floue');
      await page.getByLabel(/Message au relais/).fill('La photo est floue, reprenez-la de face.');
      await page.getByRole('button', { name: 'Envoyer la demande' }).click();
      await expect(page.getByRole('status')).toHaveText(/correction part au relais/);

      await page.goto('/relais/#fiches');
      await expect(page.getByText('La photo est floue, reprenez-la de face.')).toBeVisible({
        timeout: 15_000,
      });
      await ouvrirMaFiche(page, '[École 1]');
      await expect(page.getByRole('button', { name: 'Corriger la fiche' })).toBeVisible();

      // L'écran dit ce que le relais fait : il corrige une fiche, il n'ajoute pas une école.
      await page.getByRole('button', { name: 'Corriger la fiche' }).click();
      await expect(
        page.getByRole('banner').getByText('Corriger une fiche', { exact: true }),
      ).toBeVisible();
    },
  );

  test('une école publiée se retire avec un motif, puis se republie', async ({ page, context }) => {
    await uneFicheEnvoyee(page, context);
    await ouvrirLaFiche(page);
    await ouvrirContacts(page);
    await fermerContacts(page);
    await page.getByRole('button', { name: 'Accepter', exact: true }).click();
    await expect(page.getByRole('status')).toHaveText(/l’école est prête/);
    await ouvrirLesEcoles(page);
    await publierLaZoneTieTie(page);
    await expect(page.getByRole('status').first()).toContainText('[École 1] est publiée');

    const ligne = () => page.getByRole('row', { name: /\[École 1\]/ });
    // La liste se rafraîchit après « Publier » et remet la ligne à zéro : on attend qu'elle soit à
    // jour, sinon le formulaire ouvert par le clic suivant se referme sous les doigts.
    await expect(
      ligne().getByText('Publiée', { exact: true }).filter({ visible: true }),
    ).toBeVisible();
    await ouvrirGestion(ligne(), 'retirer');
    const fenetre = page.getByRole('alertdialog', { name: 'Retirer · [École 1]' });
    await fenetre.getByLabel('Motif').selectOption('demande_ecole');
    await fenetre.getByRole('button', { name: /Retirer \[École 1\] du site/ }).click();
    await verifierRetraitEnregistre(page, '[École 1]');
    await retourAuxEcoles(page);
    await expect(
      ligne().getByText('Retirée', { exact: true }).filter({ visible: true }),
    ).toBeVisible();
    await expect(ligne().getByText(/À la demande de l'école/)).toBeVisible();

    // « Republier » est dans la fiche.
    await ouvrirFiche(ligne());
    await page.getByRole('button', { name: 'Republier' }).filter({ visible: true }).click();
    await expect(page.getByRole('status').first()).toContainText('est publiée');
    await retourAuxEcoles(page);
    await expect(
      ligne().getByText('Publiée', { exact: true }).filter({ visible: true }),
    ).toBeVisible();
  });

  test('un retrait refusé par le serveur ne s’annonce pas comme enregistré', async ({
    page,
    context,
  }) => {
    await uneFicheEnvoyee(page, context);
    await ouvrirLaFiche(page);
    await ouvrirContacts(page);
    await fermerContacts(page);
    await page.getByRole('button', { name: 'Accepter', exact: true }).click();
    await expect(page.getByRole('status')).toHaveText(/l’école est prête/);
    await ouvrirLesEcoles(page);
    await publierLaZoneTieTie(page);
    const ligne = () => page.getByRole('row', { name: /\[École 1\]/ });
    await expect(
      ligne().getByText('Publiée', { exact: true }).filter({ visible: true }),
    ).toBeVisible();
    await ouvrirGestion(ligne(), 'retirer');
    const fenetre = page.getByRole('alertdialog', { name: 'Retirer · [École 1]' });
    await fenetre.getByLabel('Motif').selectOption('demande_ecole');

    // Entre-temps, le serveur n'a plus d'école à retirer (une autre session l'a déjà retirée) : la demande est refusée.
    await page.evaluate(() => {
      const etat = JSON.parse(localStorage.getItem('ntanova-faux-serveur') ?? '{}');
      for (const campus of Object.values<{ publication: string }>(etat.campus ?? {})) {
        campus.publication = 'retiree';
      }
      localStorage.setItem('ntanova-faux-serveur', JSON.stringify(etat));
    });
    await fenetre.getByRole('button', { name: /Retirer \[École 1\] du site/ }).click();

    await expect(fenetre.getByRole('alert')).toContainText(
      'Seul un campus prêt ou publié se retire.',
    );
    // Aucun faux succès : ni le texte du retrait enregistré, ni la mention « retirée du site », nulle part dans la page.
    await expect(page.getByText(/Retrait de \[École 1\] enregistré/)).toHaveCount(0);
    await expect(page.getByText(/est retirée du site/)).toHaveCount(0);
    await expect(fenetre).toBeVisible();
  });

  test('« Décidées » relit une décision sans la changer, et efface un contact', async ({
    page,
    context,
  }) => {
    await uneFicheEnvoyee(page, context);
    await ouvrirLaFiche(page);
    await ouvrirContacts(page);
    await fermerContacts(page);
    await page.getByRole('button', { name: 'Accepter', exact: true }).click();
    await expect(page.getByRole('status')).toHaveText(/l’école est prête/);
    await page.getByRole('button', { name: 'Décidées' }).click();
    await page.getByRole('link', { name: /\[École 1\]/ }).click();
    await expect(
      page.getByText('Acceptée', { exact: true }).locator('visible=true').first(),
    ).toBeVisible();
    await expect(page.getByRole('button', { name: 'Accepter', exact: true })).toHaveCount(0);
    await expect(page.getByText(/un refus est définitif/)).toBeVisible();

    await ouvrirContacts(page);
    await page.getByRole('button', { name: /Effacer le contact/ }).click();
    await page.getByRole('button', { name: /Confirmer : effacer le contact/ }).click();
    await expect(page.getByText('Le contact de la direction est effacé.')).toBeVisible();
    await expect(page.getByText('+242 06 123 45 61')).toHaveCount(0);
  });

  test('une décision qui arrive tard ne ramène pas sur « À valider »', async ({
    page,
    context,
  }) => {
    await uneFicheEnvoyee(page, context);
    await ouvrirLaFiche(page);
    await ouvrirContacts(page);
    // Une 3G qui traîne : la base répond après que l'on a changé d'onglet.
    await page.evaluate(() => localStorage.setItem('ntanova-faux-latence', '600'));
    await fermerContacts(page);
    await page.getByRole('button', { name: 'Accepter', exact: true }).click();
    await ouvrirLesEcoles(page);
    await expect(page.getByRole('heading', { name: 'Écoles', level: 1 })).toBeVisible();
    // Le temps que la réponse arrive : on reste sur « Écoles ».
    await page.waitForTimeout(1200);
    await expect(page.getByRole('heading', { name: 'Écoles', level: 1 })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'À valider' })).toHaveCount(0);
  });

  test('aucun texte de l’administration ne se lit mal (contraste d’au moins 4,5:1)', async ({
    page,
    context,
  }) => {
    await uneFicheEnvoyee(page, context);
    await ouvrirLaFiche(page);
    await ouvrirContacts(page);
    // La partie privée est un panneau sombre : ses liens et ses boutons doivent s'y lire. Le pont avec la direction
    // (le message, la fonction, l'accord) est dans une carte claire à côté.
    expect(await textesPeuLisibles(page, 'body'), 'À valider, une fiche').toEqual([]);
    await fermerContacts(page);
    await page.getByRole('button', { name: 'Accepter', exact: true }).click();
    await expect(page.getByRole('status')).toHaveText(/l’école est prête/);

    await page.getByRole('button', { name: 'Décidées' }).click();
    await page.getByRole('link', { name: /\[École 1\]/ }).click();
    await ouvrirContacts(page);
    await page.getByRole('button', { name: /Effacer le contact/ }).click();
    await expect(
      page.getByRole('button', { name: /Confirmer : effacer le contact/ }),
    ).toBeVisible();
    expect(await textesPeuLisibles(page, 'body'), 'Décidées, effacer le contact').toEqual([]);

    await ouvrirLesEcoles(page);
    await publierLaZoneTieTie(page);
    await expect(page.getByRole('status').first()).toContainText('[École 1] est publiée');
    const ligne = page.getByRole('row', { name: /\[École 1\]/ });
    await expect(
      ligne.getByText('Publiée', { exact: true }).filter({ visible: true }),
    ).toBeVisible();
    await ouvrirGestion(ligne, 'retirer');
    await expect(
      page.getByRole('alertdialog', { name: 'Retirer · [École 1]' }).getByLabel('Motif'),
    ).toBeVisible();
    expect(await textesPeuLisibles(page, 'body'), 'Écoles, retirer du site').toEqual([]);
  });

  // Le secteur d'un relais est un conseil, la zone ouverte la limite de NTanova, et ni l'un ni l'autre ne refuse une
  // fiche (ticket n° 67). Le faux serveur suit les vrais contours de Pointe-Noire : Lumumba est une division connue mais
  // fermée ; Brazzaville n'a aucun contour.
  test('une fiche relevée dans une division fermée s’affiche en information, jamais en alerte, et s’accepte comme les autres', async ({
    page,
    context,
  }) => {
    await uneFicheEnvoyee(page, context, { position: { latitude: -4.812, longitude: 11.873 } });
    await page.goto('/admin/#valider');
    const ligne = page.getByRole('link', { name: /\[École 1\]/ });
    await expect(ligne).toBeVisible();
    // Plus aucune trace de « hors du lot » : le lot n'est qu'un conseil.
    await expect(page.getByText(/Hors du lot/)).toHaveCount(0);
    // Planche : la liste ne dit que le lot d'essai, le doublon possible et l'absence de position ; la zone est dans la fiche.
    await expect(ligne.getByText('Hors zone ouverte')).toHaveCount(0);

    await ligne.click();
    await expect(page.getByRole('heading', { name: '[École 1]', level: 2 })).toBeVisible();
    const detail = page.getByRole('region', { name: 'Envoi sélectionné' });
    await expect(detail.getByText('Hors zone ouverte', { exact: true })).toBeVisible();
    await expect(page.getByText(/Hors du lot/)).toHaveCount(0);
    // La division est connue (celle de la position) : rien à choisir.
    await expect(page.getByLabel('Division de l’école')).toHaveCount(0);
    await fermerContacts(page);
    await page.getByRole('button', { name: 'Accepter', exact: true }).click();
    await expect(page.getByRole('status')).toHaveText(/l’école est prête/);
  });

  test('une fiche sans contour connu : l’administration choisit la division, sans quoi elle ne s’accepte pas', async ({
    page,
    context,
  }) => {
    await uneFicheEnvoyee(page, context, { position: { latitude: -4.26, longitude: 15.24 } });
    await page.goto('/admin/#valider');
    const ligne = page.getByRole('link', { name: /\[École 1\]/ });
    // La liste ne dit rien quand la zone est inconnue : ce n'est pas un défaut de la fiche.
    await expect(ligne.getByText(/Hors zone ouverte|Zone inconnue/)).toHaveCount(0);

    await ligne.click();
    const detail = page.getByRole('region', { name: 'Envoi sélectionné' });
    await expect(detail.getByText('Zone inconnue', { exact: true })).toBeVisible();
    // Avant : la fiche retombait sur la division du lot du relais, même à des milliers de kilomètres.
    const choix = page.getByLabel('Division de l’école');
    await expect(choix).toBeVisible();
    await expect(detail.getByText(/Choisis la division de l’école/)).toBeVisible();
    await expect(page.getByRole('button', { name: 'Accepter', exact: true })).toBeDisabled();

    await choix.selectOption({ label: 'Congo › Brazzaville › Moungali' });
    await expect(page.getByRole('button', { name: 'Accepter', exact: true })).toBeEnabled();
    await fermerContacts(page);
    await page.getByRole('button', { name: 'Accepter', exact: true }).click();
    await expect(page.getByRole('status')).toHaveText(/l’école est prête/);

    // L'école est rattachée à la division choisie, pas à celle du lot du relais (Tié-Tié).
    await ouvrirLesEcoles(page);
    const ecole = page.getByRole('row', { name: /\[École 1\]/ });
    await expect(ecole).toContainText('Moungali');
    await expect(ecole).not.toContainText('Tié-Tié');
  });

  test('une fiche relevée dans la zone ouverte le dit, sans alerte', async ({ page, context }) => {
    await uneFicheEnvoyee(page, context);
    await ouvrirLaFiche(page);
    await expect(
      page
        .getByRole('region', { name: 'Envoi sélectionné' })
        .getByText('En zone ouverte', { exact: true }),
    ).toBeVisible();
    await expect(page.getByText(/Hors zone ouverte|Zone inconnue|Hors du lot/)).toHaveCount(0);
  });

  test('« hors du lot » n’est plus un motif de correction ; la position à reprendre l’est', async ({
    page,
    context,
  }) => {
    await uneFicheEnvoyee(page, context);
    await ouvrirLaFiche(page);
    await ouvrirContacts(page);
    await fermerContacts(page);
    await page.getByRole('button', { name: 'Demander une correction' }).click();
    const motifs = await page.getByLabel('Motif').locator('option').allTextContents();
    expect(motifs).toContain("La position n'est pas celle de l'entrée.");
    expect(motifs.join(' ')).not.toMatch(/lot/i);
  });

  // Planche « Relais » : le compte à activer est un bandeau ; « Activer » l'active sans lot, le lot se choisit dans « ⋯ ».
  const bandeau = (page: Page) =>
    page.getByRole('region', { name: 'Compte à activer : [Relais en attente]' });
  const ligneDuRelais = async (page: Page) => {
    const ligne = page.getByRole('row', { name: /\[Relais en attente\]/ });
    if (!(await ligne.isVisible()))
      await page.getByText(/autres? relais, sans envoi cette semaine/).click();
    return ligne;
  };
  const lotDe = async (page: Page) => {
    const ligne = await ligneDuRelais(page);
    await ligne.locator('summary').click();
    await ligne.getByRole('button', { name: 'Changer de lot' }).click();
    return page.getByRole('alertdialog', { name: 'Le lot de [Relais en attente]' });
  };

  test('un relais en attente est proposé sans lot, jamais sur le lot d’essai', async ({ page }) => {
    await seConnecter(page, '/admin/#valider');
    await ouvrirEcranAdmin(page, 'Relais');
    await expect(bandeau(page)).toContainText('Un compte à activer');
    // « Activer » ne doit pas ranger le relais en essai (ses fiches ne se publieraient jamais).
    await bandeau(page).getByRole('button', { name: 'Activer', exact: true }).click();
    await expect(page.getByRole('status')).toHaveText(/est actif/);
    const fenetre = await lotDe(page);
    await expect(fenetre.getByLabel(/Lot de/)).toHaveValue('');
    // Le lot d'essai reste proposé dans le menu, pour qui voudrait un jour former un relais.
    await expect(fenetre.getByLabel(/Lot de/).locator('option')).toContainText([
      'Sans lot',
      'Essai',
    ]);
  });

  test('un relais en attente est activé sans lot : il relève où il se trouve', async ({ page }) => {
    await seConnecter(page, '/admin/#valider');
    await ouvrirEcranAdmin(page, 'Relais');
    await bandeau(page).locator('summary').click();
    await bandeau(page).getByRole('button', { name: 'Choisir son lot et l’activer' }).click();
    const fenetre = page.getByRole('alertdialog', { name: 'Le lot de [Relais en attente]' });
    await fenetre.getByLabel(/Lot de/).selectOption({ label: 'Sans lot' });
    await fenetre.getByRole('button', { name: 'Activer', exact: true }).click();
    await expect(page.getByRole('status')).toHaveText(/est actif/);
    await expect(await ligneDuRelais(page)).toContainText(/Actif|Jamais connecté/);
    await expect((await lotDe(page)).getByLabel(/Lot de/)).toHaveValue('');
  });

  test('un relais en attente est activé sur un lot', async ({ page }) => {
    await seConnecter(page, '/admin/#valider');
    await ouvrirEcranAdmin(page, 'Relais');
    await bandeau(page).locator('summary').click();
    await bandeau(page).getByRole('button', { name: 'Choisir son lot et l’activer' }).click();
    const fenetre = page.getByRole('alertdialog', { name: 'Le lot de [Relais en attente]' });
    await fenetre.getByLabel(/Lot de/).selectOption({ label: 'Ngoyo' });
    await fenetre.getByRole('button', { name: 'Activer', exact: true }).click();
    await expect(page.getByRole('status')).toHaveText(/est actif/);
    await expect(await ligneDuRelais(page)).toContainText(/Actif|Jamais connecté/);
    await expect((await lotDe(page)).getByLabel(/Lot de/)).not.toHaveValue('');
  });

  test('un lot se marque rendu, et se remet en cours', async ({ page }) => {
    await seConnecter(page, '/admin/#valider');
    await ouvrirEcranAdmin(page, 'Zones');
    // Planche : les lots sont dans un tiroir, ouvert par le lien sous la liste des zones.
    await page.getByRole('button', { name: /^Les lots \(secteurs conseillés\)/ }).click();
    const lots = page.getByRole('dialog', { name: 'Les lots' }).getByRole('table');
    const lot = lots.getByRole('row', { name: /^Tié-Tié/ });
    await expect(lot).toBeVisible();
    await expect(lot.getByRole('button', { name: 'Marquer rendu' })).toBeVisible();
    await lot.getByRole('button', { name: 'Marquer rendu' }).click();
    await expect(page.getByRole('status')).toHaveText(/« Tié-Tié » est marqué rendu/);
    await expect(lot.getByText(/Rendu le /)).toBeVisible();
    await lot.getByRole('button', { name: 'Remettre en cours' }).click();
    await expect(page.getByRole('status')).toHaveText(/« Tié-Tié » est remis en cours/);
    await expect(lot.getByRole('button', { name: 'Marquer rendu' })).toBeVisible();
    // Le lot d'entraînement ne se rend pas : il n'est pas mesuré.
    await expect(
      lots.getByRole('row', { name: /Essai/ }).getByRole('button', { name: 'Marquer rendu' }),
    ).toHaveCount(0);
  });

  test(
    'un compte qui n’est pas administrateur ne voit rien',
    { tag: '@critique' },
    async ({ page }) => {
      await page.goto('/admin/#valider');
      await page.evaluate(() =>
        localStorage.setItem('ntanova-faux-serveur', JSON.stringify({ admin: false })),
      );
      await page.reload();
      await page.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
      await expect(page.getByRole('heading', { name: 'Accès refusé' })).toBeVisible();
      await expect(page.getByRole('heading', { name: 'À valider' })).toHaveCount(0);
    },
  );

  test('tient dans 360 px sans défilement horizontal de la page', async ({ page, context }) => {
    await uneFicheEnvoyee(page, context);
    await ouvrirLaFiche(page);
    await ouvrirContacts(page);
    for (const ecran of ['#valider', '#relais']) {
      await page.goto(`/admin/${ecran}`);
      await page.waitForTimeout(300);
      const largeur = await page.evaluate(() => document.documentElement.scrollWidth);
      expect(largeur, ecran).toBeLessThanOrEqual(360);
    }
  });
});
