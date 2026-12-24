import assert from 'node:assert/strict';
import { setTimeout as attendre } from 'node:timers/promises';
import { chromium } from '@playwright/test';
import { optionsChrome, lire } from './environnement.mjs';
import { site, ecole, relais } from './verifier-hotes.mjs';

export { site, ecole, relais };
export const tel = { width: 360, height: 800 };
export const bureau = { width: 1280, height: 856 };
export const ecran = process.argv.includes('--bureau') ? bureau : tel;
export const adresse = (alias) => (alias.includes('@') ? alias : alias + '@exemple.test');

export async function dansChrome(scenario) {
  const navigateur = await chromium.launch({
    channel: 'chrome',
    args: optionsChrome(),
    ignoreDefaultArgs: ['--disable-back-forward-cache'],
  });
  const incidents = new Set();
  try {
    async function profil(viewport = ecran, options = {}) {
      const contexte = await navigateur.newContext({ viewport, locale: 'fr-FR', ...options });
      contexte.setDefaultTimeout(7500);
      contexte.on('request', (req) => {
        const u = new URL(req.url());
        if (!['data:', 'blob:'].includes(u.protocol) && ![site, ecole, relais].includes(u.origin)) {
          incidents.add('Requête extérieure vers ' + u.host);
        }
        if (/@|%40|[?&](email|session|access_token|password|id_token)=/i.test(u.href)) {
          incidents.add('Donnée privée dans une adresse sur ' + u.host);
        }
      });
      contexte.on('page', (page) => {
        page.on('pageerror', (e) => incidents.add(e.name + ' dans ' + new URL(page.url()).origin));
      });
      return contexte;
    }
    await scenario(profil, navigateur);
    assert.deepEqual([...incidents], []);
  } finally {
    await navigateur.close();
  }
}

export async function remplirConnexion(page, alias, motDePasse = lire('acces'), reprise = true) {
  await page.locator('#email').fill(adresse(alias));
  await page.locator('#password').fill(motDePasse);
  const tentative = page.waitForResponse(
    (r) => r.url() === site + '/login' && r.request().method() === 'POST',
  );
  await page.getByRole('button', { name: 'Se connecter', exact: true }).click();
  const rep = await tentative;
  if (rep.status() === 429) {
    const delai = Number(rep.headers()['retry-after']);
    assert.ok(
      reprise && delai >= 0 && delai <= 60,
      'Limite de connexion atteinte ou délai incohérent',
    );
    console.log('Limite Fortify · attente de ' + delai + ' secondes demandée par le serveur.');
    await attendre(delai * 1000 + 700);
    await page.goto(site + '/login');
    await remplirConnexion(page, alias, motDePasse, false);
  }
}

export async function entree(page, alias, depart = site + '/mon-compte') {
  await page.goto(depart);
  await remplirConnexion(page, alias);
}

/** Au téléphone, la sortie est dans « Plus » ; sur ordinateur, elle reste sous les yeux. */
export async function sortir(page) {
  const bouton = page.getByRole('button', { name: 'Se déconnecter', exact: true });
  const plus = page.locator('.menu-local').getByRole('link', { name: 'Plus', exact: true });
  await bouton.or(plus).first().waitFor();
  if (!(await bouton.isVisible())) await plus.click();
  await bouton.click();
}

export async function largeur(page) {
  const [contenu, fenetre] = await page.evaluate(() => [
    document.documentElement.scrollWidth,
    window.innerWidth,
  ]);
  assert.ok(contenu <= fenetre + 1, 'Débordement sur ' + new URL(page.url()).pathname);
}

/** Appel effectué dans l’origine de la page, avec le profil et le certificat de Chrome. */
export async function appel(page, url, form = null) {
  assert.equal(new URL(url).origin, new URL(page.url()).origin);
  return page.evaluate(
    async ({ url, form }) => {
      const reponse = await fetch(
        url,
        form ? { method: 'POST', body: new URLSearchParams(form) } : {},
      );
      return {
        statut: reponse.status,
        cache: reponse.headers.get('cache-control'),
        texte: await reponse.text(),
      };
    },
    { url, form },
  );
}
