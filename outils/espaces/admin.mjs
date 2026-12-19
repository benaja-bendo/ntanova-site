import assert from 'node:assert/strict';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { setTimeout as attendre } from 'node:timers/promises';
import { executer, environnement, outils, laravel, lire, fichier } from './environnement.mjs';
import { entree, site, largeur } from './chrome.mjs';
import { sql } from './verifier-catalogue.mjs';

export const code = () =>
  executer('php', [join(outils, 'code.php')], {
    cwd: laravel,
    env: { ...environnement(), NTANOVA_JEU: 'fictif' },
  }).trim();
const bouton = (p, name) => p.getByRole('button', { name, exact: true });

async function activer(p) {
  await entree(p, 'admin', site + '/admin');
  assert.equal(p.url(), site + '/mon-compte');
  await p.getByText(/administration exige la double/).waitFor();
  if (!(await p.locator('#code').count())) {
    await bouton(p, 'Activer la double vérification').click();
    if (await p.locator('#password').count()) {
      await p.locator('#password').fill(lire('acces'));
      await bouton(p, 'Confirmer').click();
      await bouton(p, 'Activer la double vérification').click();
    }
  }
  await p.locator('#code').waitFor();
  await p.locator('#code').fill(code());
  await bouton(p, 'Activer la double vérification').click();
  await p.getByRole('status').filter({ hasText: 'La double vérification est active.' }).waitFor();
  await p.goto(site + '/admin');
  assert.equal(p.url(), site + '/admin');
  console.log(
    'E · administration fermée avant configuration · activation Fortify et confirmation locale.',
  );
}
export async function administrer(p, { defi = false } = {}) {
  const configure =
    sql(
      "select two_factor_confirmed_at is not null from users where email='admin@exemple.test'",
    ) === 't';
  if (!configure) {
    await activer(p);
    if (!defi) return;
    await p.goto(site + '/mon-compte');
    await bouton(p, 'Se déconnecter').click();
  }
  await entree(p, 'admin', site + '/admin');
  await p.locator('#code').waitFor();
  await largeur(p);
  if (defi) {
    const autre = await p.context().newPage();
    await autre.goto(site + '/admin');
    assert.equal(autre.url(), site + '/login');
    await autre.close();
    await p.locator('#code').fill(code() === '000000' ? '999999' : '000000');
    await bouton(p, 'Valider').click();
    await p.locator('[role=alert]').first().waitFor();
  }
  // Les scénarios successifs respectent la fenêtre Fortify sans conserver de code.
  const instant = fichier('dernier-defi');
  for (let essai = 0; essai < 3; essai++) {
    if (
      existsSync(instant) &&
      Number(readFileSync(instant, 'utf8')) === Math.floor(Date.now() / 30000)
    ) {
      await attendre(30500 - (Date.now() % 30000));
    }
    const formulaire = p.url();
    writeFileSync(instant, String(Math.floor(Date.now() / 30000)));
    await p.locator('#code').fill(code());
    const reponse = p.waitForResponse(
      (r) => r.request().method() === 'POST' && r.url() === formulaire,
    );
    await bouton(p, 'Valider').click();
    const rep = await reponse;
    if (rep.status() === 429) {
      const secondes = Number(rep.headers()['retry-after']);
      assert.ok(secondes > 0 && secondes <= 60, 'Délai Fortify manquant');
      await attendre(secondes * 1000 + 500);
      await p.goto(formulaire);
      continue;
    }
    if (!(await p.locator('#code').count())) break;
  }
  await p.waitForURL(site + '/admin');
  await p.getByRole('heading', { name: 'Administration', exact: true }).waitFor();
  console.log(
    defi
      ? 'E · mot de passe seul et mauvais code refusés, défi réel accepté.'
      : 'Administration locale ouverte après le second facteur.',
  );
}
