import { expect, type Locator, type Page } from '@playwright/test';

// Les gestes répétés des parcours, sur l'application construite avec le faux pilote.

const photo = new URL('./fichiers/enseigne.jpg', import.meta.url).pathname;

export async function seConnecter(page: Page, adresse = '/'): Promise<void> {
  await page.goto(adresse);
  await page.getByRole('button', { name: 'Continuer avec mon compte Google' }).click();
}

/** Ouvre Ajouter 1/3 depuis l'accueil, prend la photo, et attend que la position soit prise. */
export async function prendrePhotoEtPosition(page: Page, repere: string | null = 'Face au marché') {
  await page.getByRole('button', { name: 'Ajouter une école' }).click();
  await expect(page.getByRole('heading', { name: 'Photo et lieu' })).toBeVisible();
  await page.locator('input[type=file]').first().setInputFiles(photo);
  await expect(page.getByAltText("La photo de l'enseigne")).toBeVisible();
  await expect(page.getByText('Position prise')).toBeVisible();
  if (repere !== null) await page.getByLabel('Comment la trouver ?').fill(repere);
}

/** Attend que le téléphone ait fini sa première lecture (les écoles connues gardées en mémoire). */
export async function attendreLaLecture(page: Page) {
  await expect
    .poll(
      () =>
        page.evaluate(
          () =>
            new Promise<boolean>((resoudre) => {
              const q = indexedDB.open('ntanova-relais');
              q.onerror = () => resoudre(false);
              q.onsuccess = () => {
                const db = q.result;
                if (!db.objectStoreNames.contains('memoire')) return resoudre(false);
                const l = db.transaction('memoire').objectStore('memoire').get('ecoles');
                l.onsuccess = () => resoudre(l.result !== undefined);
                l.onerror = () => resoudre(false);
              };
            }),
        ),
      { timeout: 15_000 },
    )
    .toBe(true);
}

/** Depuis l'étape 3, « Envoyer maintenant » puis « Envoyer sans bonus » (la fenêtre de confirmation). */
export async function envoyerSansBonus(page: Page) {
  await page.getByRole('button', { name: 'Envoyer maintenant' }).click();
  await page
    .getByRole('alertdialog', { name: 'Envoyer sans le bonus ?' })
    .getByRole('button', { name: 'Envoyer sans bonus' })
    .click();
}

/** Remplit Ajouter 1/3 à 3/3 depuis l'accueil, puis revient sur « Missions ». */
export async function ajouterUneEcole(
  page: Page,
  n: number,
  options: { programme?: string; numeroEnseigne?: string; repere?: string } = {},
) {
  await prendrePhotoEtPosition(page, options.repere ?? 'Face au marché');
  await page.getByRole('button', { name: 'Suivant' }).click();

  await page.getByLabel("Nom de l'établissement").fill(`[École ${n}]`);
  await page.getByRole('button', { name: 'Primaire' }).click();
  if (options.programme) {
    await page.getByLabel(/Programme, langues ou autre mention écrite/).fill(options.programme);
  }
  if (options.numeroEnseigne) {
    await page.getByLabel(/Numéro écrit sur l.enseigne/).fill(options.numeroEnseigne);
  }
  await page.getByRole('button', { name: 'Suivant' }).click();

  await page.getByRole('button', { name: 'Oui', exact: true }).click();
  await page
    .getByRole('group', { name: 'Qui ?' })
    .getByRole('button', { name: 'Promoteur', exact: true })
    .click();
  await page.getByLabel('La personne accepte que NTanova lui écrive sur WhatsApp').check();
  await page.getByLabel(/Son WhatsApp/).fill(`06 123 45 6${n}`);
  await envoyerSansBonus(page);
  await expect(page.getByRole('heading', { name: 'Mes fiches' })).toBeVisible();
  await page.getByRole('link', { name: 'Missions' }).click();
}

export const ligneDeFiche = (page: Page, nom: string) => page.locator(`li[data-fiche="${nom}"]`);

/** Ouvre la fiche depuis « Mes fiches » et rend l'écran de la fiche. */
export async function ouvrirMaFiche(page: Page, nom: string): Promise<Locator> {
  if (!(await page.getByRole('heading', { level: 1, name: nom }).isVisible())) {
    if (!(await ligneDeFiche(page, nom).isVisible())) await page.goto('/#/fiches');
    await ligneDeFiche(page, nom).getByRole('link').click();
  }
  await expect(page.getByRole('heading', { level: 1, name: nom })).toBeVisible();
  return page.getByRole('main');
}

/** Attend que tout soit parti : « Tout est envoyé » se lit sur l'accueil. */
export async function toutEstEnvoye(page: Page, timeout = 15_000) {
  const avant = await page.evaluate(() => location.hash);
  const surLAccueil = ['', '#', '#/', '#/missions'].includes(avant);
  const barre = page.getByRole('navigation', { name: 'Espace relais' });
  if (!surLAccueil) await barre.getByRole('link', { name: 'Missions' }).click();
  await expect(page.getByText('Tout est envoyé')).toBeVisible({ timeout });
  if (surLAccueil) return;
  if (avant.startsWith('#/fiches')) await barre.getByRole('link', { name: 'Mes fiches' }).click();
  else await page.evaluate((h) => (location.hash = h), avant);
}

/** Réglage du faux pilote dans `localStorage`. */
export function regler(page: Page, cle: string, valeur: string | null) {
  return page.evaluate(
    ({ cle, valeur }) => {
      if (valeur === null) localStorage.removeItem(cle);
      else localStorage.setItem(cle, valeur);
    },
    { cle, valeur },
  );
}

/** Ce que le faux serveur a reçu. */
export function serveur(page: Page) {
  return page.evaluate(() => {
    const etat = JSON.parse(localStorage.getItem('ntanova-faux-serveur') ?? '{}') as {
      releves?: Record<string, { nomEnseigne: string }>;
      photos?: Record<string, unknown>;
      contacts?: Record<string, unknown>;
    };
    return {
      noms: Object.values(etat.releves ?? {}).map((r) => r.nomEnseigne),
      photos: Object.keys(etat.photos ?? {}).length,
      contacts: Object.keys(etat.contacts ?? {}).length,
      refus: Number(localStorage.getItem('ntanova-faux-refus') ?? 0),
    };
  });
}

/** Le nombre de fiches gardées dans le téléphone (IndexedDB). */
export function fichesDuTelephone(page: Page) {
  return page.evaluate(
    () =>
      new Promise<number>((resoudre, rejeter) => {
        const ouverture = indexedDB.open('ntanova-relais');
        ouverture.onerror = () => rejeter(ouverture.error);
        ouverture.onsuccess = () => {
          const lecture = ouverture.result.transaction('fiches').objectStore('fiches').count();
          lecture.onsuccess = () => resoudre(lecture.result);
        };
      }),
  );
}
