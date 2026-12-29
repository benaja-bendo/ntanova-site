import { randomBytes } from 'node:crypto';
import assert from 'node:assert/strict';
import { bureau, ecran, tel, dansChrome, site, ecole, relais, largeur } from './chrome.mjs';
import { fichier } from './environnement.mjs';
import { inscription } from './verifier-compte.mjs';

const court = site + '/ecoles/458201/';
const long = site + '/ecoles/ecole-des-pirogues-458201/';
const lien = (p, name) => p.getByRole('link', { name, exact: true });
const bouton = (p, name) => p.getByRole('button', { name, exact: true });

async function mesurer(p, nom) {
  await p.waitForLoadState('load');
  const octets = await p.evaluate(async () => {
    await document.fonts.ready;
    const entrees = [
      ...performance.getEntriesByType('navigation'),
      ...performance.getEntriesByType('resource'),
    ];
    // Le budget porte sur ce qui est servi, compressé, comme dans verifier-annuaire.
    // Sans script, le navigateur charge aussi les images différées : elles comptent ici.
    return entrees.reduce((s, e) => s + e.encodedBodySize, 0);
  });
  assert.ok(octets > 0 && octets < 200000, 'Poids de la page publique ' + nom);
  await largeur(p);
  await p.screenshot({ path: fichier('p11-' + nom + '-' + p.viewportSize().width + '.png') });
  return octets;
}
async function visite(p) {
  await p.goto(site + '/');
  await mesurer(p, 'accueil');
  await p.getByText('Démonstration locale', { exact: false }).first().waitFor();
  await p.locator('#q').fill('ecole pirogues');
  await bouton(p, 'Chercher').click();
  const liste = await mesurer(p, 'liste');
  assert.equal(await p.locator('article').count(), 3);
  // Au téléphone, les filtres sont un panneau ; la ville est dans la suite des choix.
  if (await p.locator('.ouvrir-filtres').isVisible()) await p.locator('.ouvrir-filtres').click();
  await p.locator('.filtres details summary').click();
  await p.locator('#ville').selectOption({ label: 'Brazzaville' });
  await Promise.all([p.waitForURL(/ville=/), bouton(p, 'Appliquer').click()]);
  assert.equal(await p.locator('article').count(), 2);
  await largeur(p);
  // Trois homonymes : le numéro est écrit sur chaque carte, le lien porte le nom de l’école.
  await p
    .getByRole('article')
    .filter({ hasText: '458201' })
    .getByRole('link', { name: 'École des Pirogues', exact: true })
    .click();
  assert.equal(p.url(), long);
  const fiche = await mesurer(p, 'fiche');
  console.log(
    'A · ' +
      p.viewportSize().width +
      ' px · liste ' +
      liste +
      ' octets, fiche ' +
      fiche +
      ' octets servis.',
  );
  assert.equal(await p.locator('#lien-partage').inputValue(), court);
  await largeur(p);
  assert.doesNotMatch(
    await p.locator('body').innerHTML(),
    /@exemple|[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}|témoin privé/i,
  );
  assert.equal(await lien(p, 'Accéder à mon école').getAttribute('href'), ecole);
  for (const chemin of ['458201', 'ancienne-ecole-458201', 'congo/brazzaville/bacongo/pirogues']) {
    assert.equal((await p.goto(site + '/ecoles/' + chemin + '/')).status(), 200);
    assert.equal(p.url(), long);
  }
  for (const chemin of ['458205', '458207', 'congo/pirogues', 'faux-458201']) {
    assert.equal((await p.goto(site + '/ecoles/' + chemin + '/')).status(), 404);
  }
  await p.goto(court);
  await lien(p, 'Accéder à mon école').click();
  assert.equal(p.url().split('#')[0], site + '/login');
  await p.goto(site + '/mon-ecole/#invitation=temoin');
  assert.equal(new URL(p.url()).hash, '#accueil');
  console.log(
    'A · ' +
      p.viewportSize().width +
      ' px · homonymes, deux adresses, alias, retrait, ambiguïté et accès depuis la fiche.',
  );
}
async function demandes(p, autre) {
  const email = 'public-' + randomBytes(6).toString('hex') + '@exemple.test';
  await inscription(p, autre, email, randomBytes(18).toString('hex') + 'Aa!');
  await largeur(p);
  await p.goto(site + '/ecoles/458202/');
  await lien(p, 'Rejoindre cette école').click();
  assert.match(await p.locator('select[name=site] option:checked').innerText(), /Rive.*458202/);
  await p.locator('input[name=reference]').fill('ECOLE-TEST');
  await p.locator('input[name=annee]').fill('2026-2027');
  await p.locator('input[name=fictif]').check();
  await largeur(p);
  await bouton(p, 'Envoyer la demande').click();
  await p.getByText(/Demande enregistrée/).waitFor();
  await p.goto(court);
  await lien(p, 'Je représente cette école').click();
  assert.equal(await p.locator('input[name=numero]').inputValue(), '458201');
  await p.locator('#role').selectOption('directeur');
  await p.locator('#message').fill('Je dirige le site des Jardins pour cet essai fictif.');
  await largeur(p);
  await bouton(p, 'Demander la vérification').click();
  await p.getByText(/Aucun accès n’est encore ouvert/).waitFor();
  await p.goto(site + '/mon-compte/demandes');
  await p.locator('main a[href$="/mon-compte/candidature"]').click();
  await p.locator('input[name=accord]').check();
  await bouton(p, 'Présenter ma candidature').click();
  await p.getByText(/Candidature reçue/).waitFor();
  await p.goto(site + '/compte/');
  assert.equal(new URL(p.url()).pathname, '/mon-compte');
  await p.locator('main').getByRole('link', { name: 'Profil et sécurité' }).waitFor();
  assert.equal(await p.locator('#espaces .choix').count(), 0);
  await p.goto(site + '/mon-ecole/');
  assert.equal(new URL(p.url()).origin, ecole);
  assert.doesNotMatch(
    await p.locator('main').innerText(),
    /Inviter un collègue|Dossier de|Télécharger/,
  );
  await p.goto(site + '/relais/');
  assert.equal(new URL(p.url()).origin, relais);
  console.log(
    'B · rattachement à Rive, représentation des Jardins et candidature en attente · aucune fonction attribuée · anciennes entrées.',
  );
}

export async function verifierPublic() {
  await dansChrome(async (profil) => {
    const p = await (await profil(tel)).newPage();
    const autre = await (await profil(bureau, { javaScriptEnabled: false })).newPage();
    await visite(p);
    await visite(autre);
    await p.addInitScript(() => {
      // Sans partage natif, un appui sur « Partager » copie le lien court (le natif : verifier-fiche).
      Object.defineProperty(navigator, 'share', { value: undefined });
      Object.defineProperty(navigator, 'clipboard', {
        value: {
          writeText: async (texte) => {
            document.body.dataset.copie = texte;
          },
        },
      });
    });
    await p.goto(court);
    await p.getByLabel('Partager la page').click();
    await p.getByText('Lien copié.').waitFor();
    assert.equal(await p.locator('body').getAttribute('data-copie'), court);
    await p.setViewportSize(ecran);
    await demandes(p, autre);
  });
}
if (import.meta.main) await verifierPublic();
