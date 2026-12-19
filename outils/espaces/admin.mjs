import assert from 'node:assert/strict';
import { join } from 'node:path';
import { setTimeout as attendre } from 'node:timers/promises';
import { executer, environnement, outils, laravel, lire } from './environnement.mjs';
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
  // Fortify refuse de réutiliser un code de 30 secondes déjà présenté.
  for (let essai = 0; essai < 2; essai++) {
    const valeur = code();
    await p.locator('#code').fill(valeur);
    await bouton(p, 'Valider').click();
    if (!(await p.locator('#code').count())) break;
    if (essai === 0) await attendre(30400 - (Date.now() % 30000));
  }
  await p.waitForURL(site + '/admin');
  await p.getByRole('heading', { name: 'Administration', exact: true }).waitFor();
  console.log(
    defi
      ? 'E · mot de passe seul et mauvais code refusés, défi réel accepté.'
      : 'Administration locale ouverte après le second facteur.',
  );
}
