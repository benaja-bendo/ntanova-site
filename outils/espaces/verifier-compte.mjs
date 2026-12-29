import { randomBytes } from 'node:crypto';
import assert from 'node:assert/strict';
import { bureau, dansChrome, site, ecole, remplirConnexion, largeur, sortir } from './chrome.mjs';
import { sql } from './verifier-catalogue.mjs';

export async function ouvrirCourrier(page, texte) {
  const courrierOuvert = page.context().waitForEvent('page');
  await page.getByRole('link', { name: /Ouvrir le courrier local/ }).click();
  const courrier = await courrierOuvert;
  await courrier.waitForLoadState();
  const lien = courrier.getByRole('link', { name: texte });
  await lien.waitFor();
  const adresse = new URL(await lien.getAttribute('href'));
  assert.equal(adresse.origin, site);
  assert.ok(!adresse.searchParams.has('email'));
  await lien.click();
  return courrier;
}

export async function inscription(page, second, email, secret) {
  await page.goto(ecole + '/');
  if (new URL(page.url()).origin === ecole)
    await page.getByRole('link', { name: 'Continuer avec NTanova' }).click();
  await page.getByRole('link', { name: 'Créer un compte', exact: true }).click();
  await page.locator('#name').fill('Personne témoin');
  await page.locator('#email').fill(email);
  await page.locator('#password').fill(secret);
  await page.locator('#password_confirmation').fill(secret);
  await largeur(page);
  await page.getByRole('button', { name: 'Créer mon compte' }).click();
  assert.equal(page.url(), site + '/email/verify');
  await second.goto(site + '/simulation/courrier');
  const courrierVoisin = await second.locator('main').innerText();
  assert.match(courrierVoisin, /Connecte-toi pour lire/);
  assert.ok(!courrierVoisin.includes(email));
  const retour = await ouvrirCourrier(page, 'Confirmer mon adresse');
  await retour.waitForURL(ecole + '/**');
  await largeur(retour);
  assert.equal(
    sql("select count(*) from users where email='" + email + "' and email_verified_at is not null"),
    '1',
  );
  assert.equal(
    sql(
      "select count(*) from users u left join model_has_roles m on u.id=m.model_id left join school_memberships s on u.id=s.user_id where u.email='" +
        email +
        "' and (s.id is not null or m.role_id is not null)",
    ),
    '0',
  );
  await page.goto(site + '/mon-compte');
  await page.getByText(email, { exact: false }).first().waitFor();
  await retour.close();
  console.log(
    'Inscription depuis École · courrier local dans un nouvel onglet · retour École · même compte sans rôle · autre profil isolé.',
  );
}

export async function verifierCompte() {
  await dansChrome(async (profil) => {
    const page = await (await profil()).newPage();
    const autre = await (await profil(bureau)).newPage();
    const email = 'inscription-' + randomBytes(6).toString('hex') + '@exemple.test';
    const secret = randomBytes(18).toString('hex') + 'Aa!';
    await inscription(page, autre, email, secret);
    await sortir(page);
    await page.waitForURL((url) => url.pathname !== '/mon-compte/plus');
    await page.goto(site + '/forgot-password');
    await page.locator('#email').fill(email);
    await page.getByRole('button', { name: 'Envoyer le lien' }).click();
    const courrier = await ouvrirCourrier(page, 'Choisir un nouveau mot de passe');
    assert.equal(await courrier.locator('#email').inputValue(), '');
    await courrier.locator('#email').fill(email);
    await courrier.locator('#password').fill(secret + 'X');
    await courrier.locator('#password_confirmation').fill(secret + 'X');
    await courrier.getByRole('button', { name: 'Changer le mot de passe' }).click();
    await remplirConnexion(courrier, email, secret);
    await courrier.locator('[role=alert]').first().waitFor();
    await remplirConnexion(courrier, email, secret + 'X');
    await courrier.waitForURL(site + '/mon-compte');
    await courrier.getByText(email, { exact: false }).first().waitFor();
    console.log('Récupération par SMTP · ancien mot de passe refusé · nouveau accepté.');
    await autre.goto(site + '/connexion/google/retour?code=simulation&state=absent');
    assert.equal(autre.url(), site + '/login');
    await autre.getByRole('link', { name: 'Simuler la connexion Google' }).click();
    await autre.waitForURL(site + '/mon-compte');
    await autre.getByText('google@exemple.test', { exact: false }).first().waitFor();
    assert.equal(sql("select count(*) from users where google_subject='simulation-001'"), '1');
    console.log(
      'Google simulé par Socialite · état invalide refusé · sujet fictif reconnu sans nouvel utilisateur.',
    );
    // Sur un écran bas, le menu de gauche suit la lecture mais s'arrête avant le pied de page.
    await autre.setViewportSize({ width: 1280, height: 540 });
    await autre.evaluate(() => scrollTo(0, document.body.scrollHeight));
    const bas = await autre.evaluate(() => ({
      menu: document.querySelector('.cote .dehors').getBoundingClientRect().bottom,
      pied: document.querySelector('.pied-accueil').getBoundingClientRect().top,
    }));
    assert.ok(bas.menu <= bas.pied, 'Le menu passe sur le pied de page : ' + JSON.stringify(bas));
    console.log('Menu de Mon compte · il s’arrête avant le pied de page.');
  });
}
if (import.meta.main) await verifierCompte();
