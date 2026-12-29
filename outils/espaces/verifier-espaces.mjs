// Une personne, un compte, trois hôtes : ce qu'elle voit, comment elle passe d'un espace à l'autre, et ce qui reste après la sortie.
import assert from 'node:assert/strict';
import { sql } from './verifier-catalogue.mjs';
import { bureau, dansChrome, ecole, entree, relais, remplirConnexion, site, sortir, tel } from './chrome.mjs';

const compte = site + '/mon-compte';
const pages = ['', '/messages', '/demandes', '/espaces', '/profil', '/aide', '/plus', '/fermer'];
const menu = (page, nom) => page.locator('.menu-local').getByRole('link', { name: nom, exact: true });
const depasse = (page) => page.evaluate(() => document.documentElement.scrollWidth - innerWidth);

async function largeurs(page) {
  for (const width of [320, 390, 768, 1512]) {
    await page.setViewportSize({ width, height: 844 });
    for (const chemin of pages) {
      const reponse = await page.goto(compte + chemin);
      assert.equal(reponse.status(), 200, chemin);
      assert.match(reponse.headers()['cache-control'], /no-store/, chemin);
      assert.ok((await depasse(page)) <= 0, width + ' px ' + chemin + ' déborde');
      assert.equal(await page.locator('h1').count(), 1, chemin);
      const visibles = await page.locator('.menu-local a:visible').count();
      assert.equal(visibles, width < 1024 ? 5 : 6, chemin);
    }
  }
  // Texte doublé : la moitié de la largeur, comme le zoom à 200 %.
  await page.setViewportSize({ width: 640, height: 400 });
  for (const chemin of ['', '/profil']) {
    await page.goto(compte + chemin);
    await page.addStyleTag({ content: 'html{font-size:200%}' });
    assert.ok((await depasse(page)) <= 0, 'texte à 200 % ' + chemin);
  }
  console.log('Mon compte · huit pages à 320, 390, 768 et 1512 px, texte à 200 %, jamais gardées en cache.');
}

async function clavier(page) {
  await page.setViewportSize(bureau);
  await page.goto(compte);
  await page.keyboard.press('Tab');
  assert.equal(await page.evaluate(() => document.activeElement.className), 'evitement');
  await page.keyboard.press('Enter');
  assert.equal(await page.evaluate(() => document.activeElement.id), 'contenu');
  await page.goto(compte + '/profil');
  await page.locator('#reglage-sessions summary').focus();
  await page.keyboard.press('Enter');
  await page.locator('#mot_de_passe_sessions').fill('mauvais');
  await page.getByRole('button', { name: 'Fermer mes autres sessions' }).click();
  await page.locator('[role=alert]').first().waitFor();
  assert.equal(new URL(page.url()).pathname, '/mon-compte/profil');
  await page.waitForFunction(() => {
    const boite = document.querySelector('[role=alert]').getBoundingClientRect();
    return boite.top >= 0 && boite.bottom <= innerHeight;
  });
  console.log('Clavier · lien d’évitement, puis contenu. Une erreur du profil ramène à l’écran, sur la même page.');
}

async function passages(profil, taille) {
  const contexte = await profil(taille);
  const page = await contexte.newPage();
  await entree(page, 'alex');
  await page.waitForURL(compte);
  const ecoles = page.locator('#espaces .choix');
  assert.ok((await ecoles.count()) >= 2);
  const [premiere, seconde] = await ecoles.locator('strong').allInnerTexts();
  await ecoles.first().click();
  await page.waitForURL(ecole + '/**');
  const espace = page.url();
  const dedans = await page.locator('body').innerText();
  assert.ok(dedans.includes(premiere));
  assert.ok(!dedans.includes(seconde), 'une autre école de la personne paraît dans cet espace');
  assert.equal(await page.locator('.haut .rond-personne').innerText(), 'A');
  await page.locator('.haut').getByRole('link', { name: 'Mon compte' }).click();
  await page.waitForURL(compte);
  await menu(page, 'Espaces').click();
  await page.waitForURL(compte + '/espaces');
  // Le relais garde son entrée, sans nouvelle saisie.
  await page.locator('main').getByRole('link', { name: /Espace relais/ }).click();
  await page.waitForURL(relais + '/**');
  // Retour du navigateur, puis sortie depuis l'école : les trois espaces se ferment ensemble.
  await page.goBack();
  await page.waitForURL(compte + '/espaces');
  await page.goto(espace);
  await sortir(page);
  await page.waitForURL((url) => !url.pathname.startsWith('/mon-ecole'));
  for (const adresse of [compte, espace, relais + '/']) {
    await page.goto(adresse);
    await page.waitForURL(site + '/login*');
    assert.doesNotMatch(await page.locator('body').innerText(), /Alex Atelier/);
  }
  await page.goBack();
  await page.waitForTimeout(400);
  assert.doesNotMatch(await page.locator('body').innerText(), /Alex Atelier/);
  // Une autre personne, dans le même navigateur, n'hérite de rien.
  await page.goto(espace);
  await remplirConnexion(page, 'visite');
  await page.waitForLoadState();
  assert.ok(!(await page.locator('body').innerText()).includes(premiere));
  await page.goto(compte);
  assert.equal(await page.locator('#espaces .choix').count(), 0);
  console.log(taille.width + ' px · compte, école, relais et retour sans nouvelle saisie · une sortie ferme les trois · la personne suivante n’hérite de rien.');
  await contexte.close();
}

// Une session qui finit pendant la rédaction, ou un accès suspendu page ouverte.
async function accesPerdu(profil) {
  const visite = await (await profil(tel)).newPage();
  await entree(visite, 'visite');
  await visite.waitForURL(compte);
  await visite.goto(site + '/ecoles/700001/?formation=anglais&groupe=conversation');
  await visite.getByRole('link', { name: 'Poser une question à l’école' }).first().click();
  const question = visite.url();
  const texte = 'Un texte à ne pas perdre';
  await visite.locator('#question').fill(texte);
  await visite.locator('[name=accord]').check();
  const avant = sql('select count(*) from school_enquiries');
  const envois = [];
  visite.on('request', (r) => r.method() === 'POST' && envois.push(r.url()));
  await visite.context().clearCookies();
  await visite.getByRole('button', { name: 'Envoyer la question' }).click();
  await visite.getByText('Votre connexion a pris fin').waitFor();
  assert.equal(await visite.locator('#question').inputValue(), texte);
  assert.equal(visite.url(), question);
  assert.deepEqual(envois, []);
  visite.on('dialog', (d) => d.accept());
  await visite.getByRole('link', { name: 'Se reconnecter' }).click();
  await visite.waitForURL(site + '/login*');
  await remplirConnexion(visite, 'visite');
  await visite.waitForURL((url) => url.pathname === new URL(question).pathname);
  assert.match(await visite.locator('main').innerText(), /Conversation/);
  assert.equal(await visite.locator('#question').inputValue(), '');
  assert.equal(await visite.evaluate(() => localStorage.length + sessionStorage.length), 0);
  assert.equal(sql('select count(*) from school_enquiries'), avant);

  const direction = await (await profil(bureau)).newPage();
  await entree(direction, 'alex');
  await direction.waitForURL(compte);
  const nom = await direction.locator('#espaces .choix strong').first().innerText();
  await direction.locator('#espaces .choix').first().click();
  await direction.waitForURL(ecole + '/**');
  const alex = "user_id=(select id from users where email='alex@exemple.test')";
  const ouverts = sql(`select id from school_memberships where status='actif' and ${alex}`).split('\n');
  const liste = ouverts.map((id) => `'${id}'`).join(',');
  assert.ok(ouverts.length);
  try {
    sql(`update school_memberships set status='suspendu' where id in (${liste})`);
    await direction.reload();
    assert.ok(!(await direction.locator('main').innerText()).includes(nom));
    await direction.goto(compte);
    // Reste son espace relais, qui n'est pas suspendu ; la pause est dite.
    assert.deepEqual(await direction.locator('#espaces .choix strong').allInnerTexts(), ['Espace relais']);
    await direction.getByText(/accès sont en pause/).waitFor();
  } finally {
    sql(`update school_memberships set status='actif' where id in (${liste})`);
  }
  console.log('Session finie en écrivant · texte gardé à l’écran, rien d’envoyé ni de stocké, retour au même groupe. Accès suspendu · l’école disparaît au rechargement et de Mon compte.');
}

await dansChrome(async (profil) => {
  const page = await (await profil(tel)).newPage();
  await entree(page, 'visite');
  await page.waitForURL(compte);
  await largeurs(page);
  await clavier(page);
  await accesPerdu(profil);
  await passages(profil, tel);
  await passages(profil, bureau);
});
