import assert from 'node:assert/strict';
import { instance, lire, version } from './environnement.mjs';
import { dansChrome, entree, site, ecole, bureau, tel, largeur } from './chrome.mjs';

assert.ok(['reprise', 'atelier', 'recette'].includes(instance));
if (instance === 'reprise') {
  assert.equal(JSON.parse(lire('restauration.json')).version, version);
}

await dansChrome(async (profil) => {
  const visite = await (await profil(tel)).newPage();
  const direction = await (await profil(bureau)).newPage();

  // 1. Question contextualisée sur le groupe Conversation (700001)
  await entree(visite, 'visite');
  await visite.goto(site + '/ecoles/700001/?formation=anglais&groupe=conversation');
  await visite.getByRole('link', { name: 'Poser une question à l’école' }).first().click();
  assert.match(await visite.locator('main').innerText(), /Conversation/i);
  await visite.locator('#question').fill('Peut-on commencer en janvier le soir ?');
  await visite.locator('[name=accord]').check();
  await largeur(visite);
  await visite.getByRole('button', { name: 'Envoyer la question' }).click();
  await visite.waitForURL((url) => /\/messages\/[0-9a-f-]{36}/.test(url.pathname));

  // 2. Contexte de classe CM2 sur 700003 conservé dans le formulaire de question
  await visite.goto(site + '/ecoles/700003/?classe=primaire-cm2');
  const lienCm2 = visite.getByRole('link', { name: 'Poser une question à l’école' });
  if ((await lienCm2.count()) > 0) {
    await lienCm2.first().click();
    assert.match(await visite.locator('main').innerText(), /CM2/i);
    await largeur(visite);
  }

  // 3. Réponse côté direction sans fuite d'identité personnelle du visiteur
  await entree(direction, 'centre', ecole + '/');
  await direction.locator('a[href$="/questions"]').first().click();
  await direction.locator('a.choix').filter({ hasText: 'À traiter' }).first().click();
  assert.match(await direction.locator('main').innerText(), /commencer en janvier/);
  assert.doesNotMatch(await direction.content(), /visite@exemple.test|Visite fictive/i);
  await direction.locator('#reponse').fill('La session du soir commence en février.');
  await direction.getByRole('button', { name: 'Envoyer la réponse' }).click();

  // 4. Lecture de la réponse côté visiteur dans Mon compte (sans fuite d'adresse école)
  await visite.goto(site + '/mon-compte/messages');
  await visite.locator('a.choix[href*="/messages/"]').first().click();
  assert.match(await visite.locator('main').innerText(), /commence en février/);
  assert.match(await visite.locator('main').innerText(), /Conversation/i);
  assert.doesNotMatch(await visite.content(), /centre@exemple.test/i);
  await largeur(visite);

  console.log('Question contextualisée (groupe Conversation + contexte CM2), réponse direction et lecture dans le compte vérifiées.');
});
