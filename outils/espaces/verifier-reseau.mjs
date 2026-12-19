import assert from 'node:assert/strict';
import { expect } from '@playwright/test';
import { administrer } from './admin.mjs';
import { dansChrome, relais, site, bureau, tel } from './chrome.mjs';
import {
  collecter,
  entrer,
  exemplePhoto,
  ecoleTemoin,
  saisir,
  lireReleve,
  voirEnAdministration,
  aliasUnique,
  bouton,
  pret,
  lien,
} from './terrain.mjs';
import {
  verrou,
  liste,
  accueil,
  fermer,
  rouvrir,
  surTelephone,
  injecterArchives,
  nombreRecu,
  verifierCache,
  perdreLesAccuses,
  capture,
} from './telephone.mjs';

export async function verifierReseau(taille = tel) {
  await dansChrome(async (profil) => {
    const c = await collecter(profil, taille);
    const p = await c.newPage();
    const ecritures = [];
    p.on('response', (r) => {
      const u = new URL(r.url());
      if (
        r.request().method() !== 'GET' &&
        /^\/api\/v1\/(contacts|releves|photos)/.test(u.pathname)
      ) {
        ecritures.push([u.pathname.split('/')[3], r.status()]);
      }
    });
    const lot = aliasUnique();
    const ecoles = ['École des Pagaies', 'Institut du Manguier', 'École du Tisserin'].map(
      (nom, i) => ecoleTemoin(nom + ' · ' + lot, i + 1),
    );
    const images = [];
    for (const temoin of ecoles) images.push(await exemplePhoto(c, temoin.nom));
    await entrer(p);
    const autre = await c.newPage();
    await autre.goto(relais + '/');
    await pret(autre);
    await c.setOffline(true);
    await p.reload();
    await pret(p);
    assert.equal(await p.evaluate(() => navigator.onLine), false);
    for (const [i, temoin] of ecoles.entries()) {
      if (i > 0) await accueil(p);
      await saisir(p, temoin, images[i], {
        capture: i === 2 ? 'p09-saisie-' + taille.width : null,
      });
    }
    await p.getByText(/3 fiches attendent le réseau/).waitFor();
    await capture(p, 'p09-attente-' + taille.width);
    const file = await surTelephone(p);
    assert.equal(file.length, 3);
    assert.equal(new Set(file.map((f) => f.sha256)).size, 3);
    assert.ok(file.every((f) => f.auteur && f.etat === 'a_envoyer' && f.contact && f.photos === 1));
    assert.equal(nombreRecu(file.map((f) => f.id)), 0);
    assert.deepEqual(ecritures, []);
    const { orpheline, invalide } = await injecterArchives(p);
    await fermer(p);
    await verrou(autre).waitFor();
    await autre.close();
    await p.reload();
    await verrou(p).waitFor();
    await capture(p, 'p09-verrou-' + taille.width);
    assert.doesNotMatch(
      await p.locator('body').innerText(),
      /Pagaies|Manguier|Lou Terrain|sans auteur/,
    );
    const fin = p.waitForResponse((r) => r.url() === relais + '/api/v1/auth/deconnexion');
    await c.setOffline(false);
    assert.equal((await fin).status(), 204);
    const compte = await c.newPage();
    await compte.goto(site + '/mon-compte');
    assert.equal(compte.url(), site + '/login');
    await compte.close();
    console.log(
      'F · ' +
        taille.width +
        ' px · 3 saisies après rechargement hors réseau, 2 onglets verrouillés, déconnexion confirmée au retour.',
    );

    await rouvrir(p, 'alex');
    await liste(p);
    await p.getByRole('heading', { name: 'Mes fiches' }).waitFor();
    assert.doesNotMatch(
      await p.locator('body').innerText(),
      /Pagaies|Manguier|Lou Terrain|latitude impossible|sans auteur/,
    );
    assert.deepEqual(ecritures, []);
    assert.equal(nombreRecu(file.map((f) => f.id)), 0);
    await fermer(p);
    await lien(p, 'Se connecter').waitFor();
    await p.waitForURL(/#\/missions/);
    const constaterPertes = await perdreLesAccuses(p);
    await rouvrir(p, 'relais');
    await constaterPertes();
    const lire = async () =>
      (await surTelephone(p)).filter((f) => file.some((initial) => initial.id === f.id));
    await expect
      .poll(async () => (await lire()).map((f) => f.etape).sort(), { timeout: 10000 })
      .toEqual(['contact', 'photo', 'releve']);
    await expect
      .poll(async () => (await surTelephone(p)).find((f) => f.id === invalide)?.etat)
      .toBe('refusee');
    assert.equal(nombreRecu(file.map((f) => f.id)), 3);
    await liste(p);
    await capture(p, 'p09-perte-' + taille.width);
    await bouton(p, 'Envoyer maintenant').click();
    await expect
      .poll(async () => (await lire()).filter((f) => f.etat === 'envoyee').length, {
        timeout: 15000,
      })
      .toBe(3);
    const bilan = await surTelephone(p);
    assert.ok((await lire()).every((f) => !f.contact && !f.photos));
    assert.equal(bilan.find((f) => f.id === orpheline)?.etat, 'a_envoyer');
    assert.equal(bilan.find((f) => f.id === orpheline)?.auteur, null);
    assert.equal(nombreRecu([orpheline, invalide]), 0);
    assert.match(bilan.find((f) => f.id === invalide)?.raison ?? '', /latitude/i);
    await expect(p.getByText(/latitude impossible/).first()).toBeVisible();
    assert.equal(await p.getByText('Ancienne sans auteur').count(), 0);
    for (const operation of ['releves', 'contacts', 'photos']) {
      assert.ok(
        ecritures.some(([route, statut]) => route === operation && statut === 200),
        'Rejeu attendu pour ' + operation,
      );
    }
    assert.ok(ecritures.some(([, statut]) => statut === 422));
    const fiches = [];
    for (const ecole of ecoles) {
      const fiche = await lireReleve(p, ecole);
      assert.equal(fiche.auteur, 'relais');
      const initial = file.find((f) => f.id === fiche.requete);
      assert.equal(fiche.sha256, initial.sha256);
      fiches.push(fiche);
    }
    await verifierCache(p);
    await p.reload();
    await p.getByRole('heading', { name: 'Mes fiches', exact: true }).waitFor();
    await p
      .getByText(/La latitude est hors limites/)
      .first()
      .waitFor();
    await p.locator('li[data-fiche="École de la latitude impossible"]').getByRole('link').click();
    await p
      .getByRole('alert')
      .getByText(/Reprenez la position/)
      .waitFor();
    await bouton(p, 'Modifier').waitFor();
    assert.equal(await bouton(p, 'Réessayer l’envoi').count(), 0);
    await capture(p, 'p09-refus-' + taille.width);
    await liste(p);
    await capture(p, 'p09-recu-' + taille.width);
    await c.close();
    const admin = await (await profil(bureau)).newPage();
    await administrer(admin);
    for (const fiche of fiches) await voirEnAdministration(admin, fiche);
    console.log(
      'F · 3 accusés perdus après le 201 (relevé, contact, photo) puis 3 rejeux 200, 3 ensembles complets sans doublon avec les bonnes empreintes. Autre compte isolé, refus durable et orpheline intacte.',
    );
  });
}

if (import.meta.main) await verifierReseau(process.argv.includes('--bureau') ? bureau : tel);
