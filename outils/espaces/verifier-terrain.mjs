import assert from 'node:assert/strict';
import { expect } from '@playwright/test';
import { requete } from './verifier-hotes.mjs';
import { administrer } from './admin.mjs';
import { dansChrome, relais, site, ecole, tel, bureau, appel } from './chrome.mjs';
import { fichier } from './environnement.mjs';
import { sql } from './verifier-catalogue.mjs';
import {
  collecter,
  entrer,
  exemplePhoto,
  ecoleTemoin,
  saisir,
  lireReleve,
  voirSuivi,
  voirEnAdministration,
  verifierPhoto,
  aliasUnique,
} from './terrain.mjs';

const bilan = () =>
  sql(
    "select (select count(*) from institutions), count(*), count(*) filter (where publication='publiee') from campuses",
  );

export async function verifierTerrain() {
  await dansChrome(async (profil) => {
    const gestion = await (await profil(bureau)).newPage();
    const avant = bilan();
    for (const taille of [tel, bureau]) {
      const aDistance = taille === bureau;
      const c = aDistance
        ? await profil(taille, { permissions: [] })
        : await collecter(profil, taille);
      const p = await c.newPage();
      const incidents = [],
        ecritures = [];
      p.on('console', (m) => {
        if (m.type() === 'error') incidents.push(m.text().split('?')[0].slice(0, 100));
      });
      p.on('response', (r) => {
        if (r.request().method() !== 'GET' && r.url().startsWith(relais + '/api/v1/'))
          ecritures.push([
            r.request().method(),
            new URL(r.url()).pathname.split('/')[3],
            r.status(),
          ]);
      });
      const temoin = {
        ...ecoleTemoin('École des Cerfs-volants · ' + aliasUnique(), 1),
        ...(aDistance ? { aDistance, latitude: -4.79105, longitude: 11.925 } : {}),
      };
      const photo = await exemplePhoto(c, temoin.nom);
      await entrer(p);
      await p.screenshot({ path: fichier('p08-accueil-' + taille.width + '.png') });
      await saisir(p, temoin, photo, { capture: 'p08-prise-' + taille.width });
      await expect.poll(() => ecritures.length, { timeout: 10000 }).toBe(3);
      assert.deepEqual(ecritures, [
        ['POST', 'releves', 201],
        ['POST', 'contacts', 201],
        ['PUT', 'photos', 201],
      ]);
      const fiche = await lireReleve(p, temoin);
      assert.equal(fiche.auteur, 'relais');
      const src = await voirSuivi(p, fiche, 'p08-suivi-' + taille.width);
      await verifierPhoto(p, src, fiche.sha256);
      assert.deepEqual(incidents, []);
      const sec = await (await collecter(profil)).newPage();
      await entrer(sec, 'alex');
      assert.equal((await appel(sec, src)).statut, 404);
      assert.ok(!(await appel(sec, relais + '/api/v1/moi/releves')).texte.includes(temoin.nom));
      assert.equal(
        await sec.evaluate(
          async () =>
            (
              await fetch('/api/v1/releves', {
                method: 'POST',
                headers: { Accept: 'application/json' },
              })
            ).status,
        ),
        419,
      );
      await sec.context().close();
      if (taille === tel) await administrer(gestion);
      await gestion.setViewportSize(taille);
      await voirEnAdministration(gestion, fiche, 'p08-admin-' + taille.width);
      const anonyme = await (await profil(taille)).newPage();
      await anonyme.goto(site + '/ecoles/');
      assert.ok(!(await anonyme.content()).includes(temoin.nom));
      for (const origine of [site, ecole]) {
        for (const chemin of ['/api/v1/moi', '/sw.js', '/index.html', '/manifest.webmanifest']) {
          const rep = await requete(new URL(origine).hostname, chemin);
          assert.equal(rep.statusCode, 404, origine + chemin);
        }
      }
      await anonyme.context().close();
      await c.close();
      assert.equal(bilan(), avant);
      console.log(
        'F · ' +
          taille.width +
          ' px · position ' +
          (aDistance ? 'fictive saisie sans géolocalisation' : 'mesurée par le GPS simulé') +
          ', contact sous double vérification, photo identique en suivi et administration. Autre relais refusé. Catalogue inchangé.',
      );
    }
  });
}
if (import.meta.main) await verifierTerrain();
