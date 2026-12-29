import { expect, test, type Page } from '@playwright/test';
import {
  ajouterUneEcole,
  attendreLaLecture,
  envoyerSansBonus,
  prendrePhotoEtPosition,
  seConnecter,
  toutEstEnvoye,
} from './aides';

// L'espace relais, construit avec le faux serveur (PUBLIC_ADAPTATEUR=faux) : le
// faux serveur vit dans le navigateur et refuse tout quand le téléphone est hors ligne.

const photo = new URL('./fichiers/enseigne.jpg', import.meta.url).pathname;

/** Ce que le téléphone garde encore : fiches, photos et contacts. */
function telephone(page: Page) {
  return page.evaluate(
    () =>
      new Promise<{ fiches: number; photos: number; contacts: number }>((resoudre, rejeter) => {
        const ouverture = indexedDB.open('ntanova-relais');
        ouverture.onerror = () => rejeter(ouverture.error);
        ouverture.onsuccess = () => {
          const lecture = ouverture.result.transaction('fiches').objectStore('fiches').getAll();
          lecture.onsuccess = () => {
            const fiches = lecture.result as {
              photos: { contenu: unknown }[];
              contact: unknown;
            }[];
            resoudre({
              fiches: fiches.length,
              // Les photos qui attendent encore d'être envoyées : le fichier part du téléphone dès qu'il est reçu.
              photos: fiches.flatMap((f) => f.photos.filter((p) => p.contenu)).length,
              contacts: fiches.filter((f) => f.contact).length,
            });
          };
        };
      }),
  );
}

function serveur(page: Page) {
  return page.evaluate(() => {
    const etat = JSON.parse(localStorage.getItem('ntanova-faux-serveur') ?? '{}') as Record<
      string,
      Record<string, unknown>
    >;
    return {
      releves: Object.keys(etat.releves ?? {}).length,
      photos: Object.keys(etat.photos ?? {}).length,
      contacts: Object.values(etat.contacts ?? {}) as { whatsapp: string | null }[],
    };
  });
}

test.describe('espace relais', () => {
  test.use({ permissions: ['geolocation'] });

  test(
    'trois fiches faites hors ligne partent quand le réseau revient, et le contact disparaît du téléphone',
    { tag: '@critique' },
    async ({ page, context }) => {
      test.setTimeout(90_000);
      await page.goto('/');
      await page.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
      await expect(page.getByRole('region', { name: 'Cette semaine' })).toBeVisible();
      // Le secteur et les écoles connues sont gardés dans le téléphone, pour servir hors ligne : on attend qu'ils y
      // soient avant de couper le réseau.
      await attendreLaLecture(page);

      // L'application est gardée dans le téléphone : elle s'ouvre sans réseau.
      await page.waitForFunction(() => navigator.serviceWorker.controller !== null);
      await context.setOffline(true);
      await page.reload();
      await expect(page.getByText('Hors ligne', { exact: true })).toBeVisible();

      for (const n of [1, 2, 3]) {
        // Une école tous les 200 m : aucune n'est un doublon de l'autre.
        await context.setGeolocation({ latitude: -4.8 + n * 0.0018, longitude: 11.9, accuracy: 8 });
        await ajouterUneEcole(page, n);
      }

      await expect(page.getByText('3 fiches attendent le réseau.')).toBeVisible();

      // En rouvrant l'application, « Tout est envoyé » ne doit jamais s'afficher,
      // même un instant, tant que des fiches attendent (le relais fermerait l'application).
      await page.addInitScript(() => {
        new MutationObserver(() => {
          if (document.body?.innerText.includes('Tout est envoyé')) {
            (window as unknown as { toutEnvoyeVu: boolean }).toutEnvoyeVu = true;
          }
        }).observe(document, { childList: true, subtree: true, characterData: true });
      });
      await page.reload();
      await expect(page.getByText('3 fiches attendent le réseau.')).toBeVisible();
      expect(
        await page.evaluate(() => (window as unknown as { toutEnvoyeVu?: boolean }).toutEnvoyeVu),
      ).toBeUndefined();
      expect(await telephone(page)).toEqual({ fiches: 3, photos: 3, contacts: 3 });
      expect((await serveur(page)).releves).toBe(0);

      await context.setOffline(false);
      await toutEstEnvoye(page, 20_000);

      const recu = await serveur(page);
      expect(recu.releves).toBe(3);
      expect(recu.photos).toBe(3);
      expect(recu.contacts.map((c) => c.whatsapp).sort()).toEqual([
        '242061234561',
        '242061234562',
        '242061234563',
      ]);
      expect(await telephone(page)).toEqual({ fiches: 3, photos: 0, contacts: 0 });

      await page.getByRole('link', { name: 'Mes fiches' }).click();
      await expect(
        page.locator('li[data-fiche]').getByText('En attente', { exact: true }),
      ).toHaveCount(3);
      await expect(page.getByText('06 123')).toHaveCount(0);
    },
  );

  // Le secteur est un conseil, jamais une barrière (ticket n° 67) : le téléphone ne dit rien de la distance au
  // secteur, et la fiche continue. Le secteur du faux serveur est un carré dont le bord est à 11,95° de longitude :
  // à cette latitude, 0,00027° font 30 m et 0,00072° font 80 m (l'ancien seuil de 50 m est tombé avec le message).
  for (const [distance, longitude] of [
    ['30 m', 11.95027],
    ['80 m', 11.95072],
    ['3 km', 11.98],
  ] as const) {
    test(`une école à ${distance} du bord du secteur se relève sans aucun message sur le secteur`, async ({
      page,
      context,
    }) => {
      await context.setGeolocation({ latitude: -4.79, longitude, accuracy: 8 });
      await seConnecter(page, '/');
      await attendreLaLecture(page);
      await prendrePhotoEtPosition(page);
      await expect(page.getByText(/hors de votre/)).toHaveCount(0);
      await expect(page.getByText(/dans votre/)).toHaveCount(0);
      // Et la fiche continue.
      await page.getByRole('button', { name: 'Suivant' }).click();
      await expect(page.getByLabel("Nom de l'établissement")).toBeVisible();
    });
  }

  test('un relais sans secteur voit ses missions, relève une école et reçoit l’alerte à 40 m sans réseau', async ({
    page,
    context,
  }) => {
    test.setTimeout(90_000);
    // L'école publiée du faux serveur est en (-4,79105 ; 11,925) : on se tient à une vingtaine de mètres.
    await context.setGeolocation({ latitude: -4.79123, longitude: 11.925, accuracy: 8 });
    await page.addInitScript(() => localStorage.setItem('ntanova-faux-sans-secteur', '1'));
    await seConnecter(page, '/');
    // Lot H (décision du fondateur du 13/11) : plus de « Mon secteur » ; l'accueil dit les missions, et on relève partout.
    await expect(page.getByRole('region', { name: 'Mon secteur' })).toHaveCount(0);
    await expect(page.getByRole('region', { name: 'Vos missions' })).toBeVisible();
    await page.waitForFunction(() => navigator.serviceWorker.controller !== null);
    await attendreLaLecture(page);

    await context.setOffline(true);
    await page.reload();
    await expect(page.getByText('Hors ligne', { exact: true })).toBeVisible();
    await expect(page.getByRole('region', { name: 'Vos missions' })).toBeVisible();

    await prendrePhotoEtPosition(page);
    const doublon = page.getByRole('region', { name: 'Doublon possible' });
    await expect(doublon).toContainText('[École exemple publiée]');
    await expect(doublon).toContainText('40');
  });

  test('la phrase d’ouverture ne nomme ni ville ni lot, et le titre dit « Ajouter une école »', async ({
    page,
  }) => {
    await seConnecter(page, '/');
    // Lot H : la phrase est dans l'aide, à un toucher de l'accueil (le « ? » de l'en-tête).
    await page.getByRole('link', { name: 'Aide', exact: true }).click();
    const phrase = page.getByRole('region', { name: 'À dire en entrant' });
    // Le lot du faux serveur s'appelle « Tié-Tié » : la phrase ne le reprend plus. Un lot fin portera un nom
    // de lot, et un relais sans lot ne doit pas se voir répondre « Pointe-Noire ».
    await expect(phrase).toContainText(
      'Bonjour. Nous relevons les écoles du quartier pour un annuaire en ligne destiné aux familles. ' +
        'Nous venons de relever votre école, avec ce qui se voit de la rue. ' +
        "Pour que sa fiche soit juste et que l'établissement puisse la corriger si besoin, " +
        'nous voulons la faire valider par la direction : à qui pouvons-nous nous adresser ?',
    );
    await expect(phrase).not.toContainText('Pointe-Noire');
    await expect(phrase).not.toContainText('Tié-Tié');
    // La liste « Jamais » ne change pas (v2 : une ligne par interdit).
    const jamais = page.getByRole('region', { name: 'Jamais' });
    for (const interdit of [
      'Se dire parent.',
      'Dire que le site est déjà connu.',
      'Promettre quelque chose.',
      'Photographier un enfant.',
    ])
      await expect(jamais).toContainText(interdit);

    await page.getByRole('button', { name: 'Retour' }).click();
    await page.getByRole('button', { name: 'Ajouter une école' }).click();
    await expect(
      page.getByRole('banner').getByText('Ajouter une école', { exact: true }),
    ).toBeVisible();
  });

  test('sans accord, le numéro ne peut pas être noté', { tag: '@critique' }, async ({ page }) => {
    await page.goto('/');
    await page.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    await page.goto('/#/ajouter/3');
    await page.getByRole('button', { name: 'Oui', exact: true }).click();
    await expect(page.getByLabel(/Son WhatsApp/)).toBeDisabled();
  });

  test('aux trois étapes, un champ corrigé perd son message sans nouvel envoi, et l’écran va au premier à corriger', async ({
    page,
    context,
  }) => {
    await context.setGeolocation({ latitude: -4.2634, longitude: 15.2429, accuracy: 8 });
    await seConnecter(page);
    const message = (texte: string) => page.getByRole('alert').filter({ hasText: texte });
    const suivant = page.getByRole('button', { name: 'Suivant' });

    await prendrePhotoEtPosition(page);
    await page.getByRole('button', { name: 'Je ne suis pas devant l’école' }).click();
    const position = page.getByLabel(/Position de l’école/);
    await position.fill('pas une position');
    await suivant.click();
    await expect(position).toBeFocused();
    await position.fill('-4.2634, 15.2429');
    await expect(position).not.toHaveAttribute('aria-invalid', 'true');
    await suivant.click();

    const nom = page.getByLabel("Nom de l'établissement");
    await page.getByLabel(/Numéro écrit sur l.enseigne/).fill('06 12');
    await suivant.click();
    await expect(nom).toBeFocused();
    await expect(message('Écrivez le nom')).toBeVisible();
    await nom.fill('[École]');
    await expect(message('Écrivez le nom')).toHaveCount(0);
    await expect(message('Ce numéro ne semble pas complet.')).toBeVisible();
    await page.getByLabel(/Numéro écrit sur l.enseigne/).fill('');
    await expect(page.getByRole('alert')).toHaveCount(0);
    await suivant.click();

    await page.getByRole('button', { name: 'Envoyer maintenant' }).click();
    await expect(message('Dites si vous avez vu la direction.')).toBeInViewport();
    await page.getByRole('button', { name: 'Oui', exact: true }).click();
    // La question a sa réponse. Rien d'autre n'est reproché avant le prochain envoi.
    await expect(page.getByRole('alert')).toHaveCount(0);
  });

  test('sur ordinateur, garde la largeur d’un téléphone', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await page.goto('/');
    await page.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    const navigation = page.getByRole('navigation', { name: 'Espace relais' });
    await expect(navigation).toBeVisible();
    expect((await navigation.boundingBox())?.width).toBeLessThanOrEqual(640);
  });

  test('la barre du bas tient sur une ligne à 360 px : quatre onglets de 44 px au moins, sans texte coupé', async ({
    page,
  }) => {
    await page.goto('/');
    await page.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    const navigation = page.getByRole('navigation', { name: 'Espace relais' });
    for (const [ecran, onglet] of [
      ['missions', 'Missions'],
      ['fiches', 'Mes fiches'],
      ['paie', 'Ma paie'],
      ['compte', 'Compte'],
    ] as const) {
      await page.goto(`/#/${ecran}`);
      await expect(navigation).toBeVisible();
      await expect(navigation.getByRole('link', { name: onglet })).toHaveAttribute(
        'aria-current',
        'page',
      );
      // « Mes fiches » peut remplacer sa barre de chargement entre deux lectures.
      // Mesurer toute la barre dans le même rendu et attendre la géométrie finale.
      await expect(async () => {
        const { barre, onglets } = await navigation.evaluate((nav) => {
          const mesurer = (element: Element) => {
            const { y, width, height } = element.getBoundingClientRect();
            return { y, width, height };
          };
          return {
            barre: mesurer(nav),
            onglets: [...nav.querySelectorAll('a')].map((lien) => ({
              ...mesurer(lien),
              contenu: lien.scrollWidth,
              visible: lien.clientWidth,
            })),
          };
        });
        expect(onglets, `${ecran} : quatre onglets`).toHaveLength(4);
        for (const onglet of onglets) {
          expect(onglet.y, `${ecran} : les onglets sont sur la même ligne`).toBe(onglets[0]?.y);
          expect(onglet.height, `${ecran} : un onglet est trop bas`).toBeGreaterThanOrEqual(44);
          expect(
            Math.abs(onglet.width - barre.width / 4),
            `${ecran} : un onglet n'a pas le quart de la barre`,
          ).toBeLessThanOrEqual(1);
          expect(onglet.contenu, `${ecran} : le texte d'un onglet est coupé`).toBeLessThanOrEqual(
            onglet.visible,
          );
        }
        expect(barre.height, `${ecran} : la barre est trop haute`).toBeLessThanOrEqual(72);
      }).toPass({ timeout: 5000 });
    }
  });

  test('tient dans 360 px sans défilement horizontal', async ({ page, context }) => {
    await context.setGeolocation({ latitude: -4.79, longitude: 11.93, accuracy: 12 });
    await page.goto('/');
    await page.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
    for (const ecran of ['missions', 'fiches', 'ajouter/1', 'ajouter/2', 'ajouter/3']) {
      await page.goto(`/#/${ecran}`);
      await page.waitForTimeout(300);
      const largeur = await page.evaluate(() => document.documentElement.scrollWidth);
      expect(largeur, ecran).toBeLessThanOrEqual(360);
    }
  });
});

const PHOTO_ENSEIGNE = new URL('./fichiers/enseigne.jpg', import.meta.url).pathname;

test.describe('« Suivant » pendant que le téléphone cherche la position', () => {
  test.use({ permissions: ['geolocation'] });

  const avancer = async (page: Page) => {
    await page.getByRole('button', { name: 'Ajouter une école' }).click();
    await page.locator('input[type=file]').first().setInputFiles(photo);
    await expect(page.getByAltText("La photo de l'enseigne")).toBeVisible();
    await page.getByLabel('Comment la trouver ?').fill('Face au marché');
  };

  test('garde la meilleure mesure reçue', async ({ page, context }) => {
    await context.setGeolocation({ latitude: -4.7982, longitude: 11.9, accuracy: 40 });
    await seConnecter(page);
    await avancer(page);
    await expect(page.getByText(/précision 40.m/)).toBeVisible();
    await page.getByRole('button', { name: 'Suivant' }).click();
    await page.getByLabel("Nom de l'établissement").fill('[École pressée]');
    await page.getByRole('button', { name: "Retour à l'étape 1" }).click();
    await expect(page.getByText('Position prise')).toBeVisible();
    await expect(page.getByText(/à 40.m près/)).toBeVisible();
  });

  test('avant la première mesure, prévient une fois sans bloquer', async ({ page }) => {
    await page.addInitScript(() => {
      navigator.geolocation.watchPosition = () => 1;
    });
    await seConnecter(page);
    await avancer(page);
    await page.getByRole('button', { name: 'Suivant' }).click();
    await expect(page.getByText('La position n’est pas encore prise.')).toBeVisible();
    await page.getByRole('button', { name: 'Suivant' }).click();
    await expect(page.getByLabel("Nom de l'établissement")).toBeVisible();
  });
});

test.describe('position saisie à distance', () => {
  test.use({ permissions: ['geolocation'] });

  test('le mode à distance persiste après rechargement sans relancer le GPS, guide sur un lien court, envoie sans précision GPS', async ({
    page,
    context,
  }) => {
    // La position GPS actuelle du relais (chez lui, loin de l'école) : elle ne doit jamais partir quand il choisit à distance.
    await context.setGeolocation({ latitude: -4.2634, longitude: 15.2429, accuracy: 9 });
    await seConnecter(page, '/');
    await attendreLaLecture(page);

    await page.getByRole('button', { name: 'Ajouter une école' }).click();
    await expect(page.getByRole('heading', { name: 'Photo et lieu' })).toBeVisible();
    await expect(page.getByText('Position prise')).toBeVisible();

    await page.getByRole('button', { name: 'Je ne suis pas devant l’école' }).click();
    await expect(page.getByText('Pas devant l’école', { exact: true })).toBeVisible();
    // Le choix « à distance » est persisté dans le brouillon (IndexedDB) avant que le relais quitte l'onglet.
    await expect
      .poll(() =>
        page.evaluate(
          () =>
            new Promise<string | undefined>((resoudre) => {
              const q = indexedDB.open('ntanova-relais');
              q.onsuccess = () => {
                const l = q.result.transaction('fiches').objectStore('fiches').getAll();
                l.onsuccess = () => {
                  const f = (l.result as { etat: string; modePosition?: string }[]).find(
                    (x) => x.etat === 'brouillon',
                  );
                  resoudre(f?.modePosition);
                };
              };
            }),
        ),
      )
      .toBe('a_distance');

    // L'onglet se recharge quand le relais revient de Google Maps : le mode à distance reste actif et le GPS ne repart pas.
    await page.reload();
    await expect(page.getByRole('heading', { name: 'Photo et lieu' })).toBeVisible();
    await expect(page.getByText('Pas devant l’école', { exact: true })).toBeVisible();
    await expect(page.getByText('Position prise')).toHaveCount(0);

    // La photo d'enseigne reste obligatoire (ici choisie dans la galerie).
    await page.locator('input[type=file]').first().setInputFiles(PHOTO_ENSEIGNE);
    await expect(page.getByAltText("La photo de l'enseigne")).toBeVisible();

    const champ = page.getByLabel(/Position de l’école/);
    // Un lien court Google Maps affiche l'aide dédiée et empêche de passer silencieusement à l'étape 2.
    await champ.fill('https://maps.app.goo.gl/abc123');
    await expect(page.getByText(/lien court Google Maps/i)).toBeVisible();
    await page.getByRole('button', { name: 'Suivant' }).click();
    await expect(page.getByRole('heading', { name: 'Photo et lieu' })).toBeVisible();

    // Des coordonnées copiées sur Google Maps sont lues immédiatement et gardées dans le brouillon.
    await champ.fill('-4.79812, 11.91234');
    await expect(page.getByText('Position saisie à distance')).toBeVisible();
    await expect(page.getByText('-4.79812, 11.91234', { exact: true })).toBeVisible();

    await page.getByLabel('Comment la trouver ?').fill('Derrière la pharmacie');
    await page.getByRole('button', { name: 'Suivant' }).click();

    await page.getByLabel("Nom de l'établissement").fill('[École à distance]');
    await page.getByRole('button', { name: 'Primaire' }).click();
    await page.getByRole('button', { name: 'Suivant' }).click();

    await page.getByRole('button', { name: 'Personne' }).click();
    await envoyerSansBonus(page);
    await toutEstEnvoye(page, 20_000);

    const releveEnvoye = await page.evaluate(() => {
      const etat = JSON.parse(localStorage.getItem('ntanova-faux-serveur') ?? '{}') as {
        releves?: Record<
          string,
          {
            nomEnseigne: string;
            position: { latitude: number; longitude: number } | null;
            precisionM: number | null;
          }
        >;
      };
      return Object.values(etat.releves ?? {}).find((r) => r.nomEnseigne === '[École à distance]');
    });
    expect(releveEnvoye?.position).toEqual({ latitude: -4.79812, longitude: 11.91234 });
    expect(releveEnvoye?.precisionM).toBeNull();
  });

  test('le relais peut repasser en mode GPS s’il a choisi à distance par erreur', async ({
    page,
    context,
  }) => {
    await context.setGeolocation({ latitude: -4.7982, longitude: 11.9, accuracy: 8 });
    await seConnecter(page, '/');
    await attendreLaLecture(page);

    await page.getByRole('button', { name: 'Ajouter une école' }).click();
    await expect(page.getByText('Position prise')).toBeVisible();

    await page.getByRole('button', { name: 'Je ne suis pas devant l’école' }).click();
    await expect(page.getByText('Pas devant l’école', { exact: true })).toBeVisible();

    await page.getByRole('button', { name: 'Je suis sur place (GPS)' }).click();
    await expect(page.getByText('Position prise')).toBeVisible();
    await expect(page.getByText('à 8 m près')).toBeVisible();
  });
});
