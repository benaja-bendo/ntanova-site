// L'ordre, la couverture et l'envoi photo par photo : une photo refusée reste, les autres partent.
import assert from 'node:assert/strict';
import { test } from 'node:test';

globalThis.document = { querySelectorAll: () => [] };
const { deplacer, couvrir, direInterruption, envoyerTout, lireRefus, nommer, ranger } = await import('../../resources/js/photos-ecole.js');
const lot = () => ['a', 'b', 'c'].map((nom) => ({ nom, couverture: false }));
const noms = (photos) => photos.map((p) => p.nom).join('');

test('une photo change de place, sans jamais sortir de la liste ni compter la couverture', () => {
    const photos = lot();
    assert.equal(noms(deplacer(photos, photos[2], -1)), 'acb');
    assert.equal(noms(deplacer(photos, photos[0], -1)), 'abc');
    couvrir(photos, photos[1]);
    assert.equal(noms(deplacer(photos, photos[0], 1)), 'cba');
});

test('une seule couverture, et un deuxième appui la retire', () => {
    const photos = lot();
    couvrir(photos, photos[0]);
    couvrir(photos, photos[2]);
    assert.deepEqual(photos.map((p) => p.couverture), [false, false, true]);
    couvrir(photos, photos[2]);
    assert.ok(photos.every((p) => !p.couverture));
});

test('la couverture part d’abord, puis la galerie dans l’ordre ; un refus ou une panne ne retient que sa photo', async () => {
    const photos = lot();
    couvrir(photos, photos[2]);
    const parties = [];
    const reste = await envoyerTout(photos, async (p) => {
        parties.push(p.nom);
        if (p.nom === 'a') throw new Error('réseau');
        return '';
    });
    assert.deepEqual(parties, ['c', 'a', 'b']);
    assert.equal(noms(reste), 'a');
    assert.match(reste[0].refus, /^Le site ne répond pas/);
});

test('la raison du serveur se lit telle quelle', async () => {
    assert.equal(await lireRefus({ ok: true }), '');
    assert.equal(await lireRefus({ ok: false, status: 422, json: async () => ({ errors: { fichier: ['Trop petite.'] } }) }), 'Trop petite.');
    assert.match(await lireRefus({ ok: false, status: 500 }), /^Cette photo n’est pas partie/);
    // Un accès arrêté ne se répare pas en rechargeant ; une session expirée, si.
    const arrete = { ok: false, status: 404, json: async () => ({ acces: 'arrete', message: 'Votre accès à cette école a pris fin.' }) };
    assert.equal(await lireRefus(arrete), 'Votre accès à cette école a pris fin.');
    for (const status of [401, 419]) assert.match(await lireRefus({ ok: false, status }), /^Votre session a expiré/);
});

test('une carte déjà à sa place ne se replace pas : la légende garde son curseur', () => {
    let replacements = 0;
    const liste = { children: [], replaceChildren(...cartes) { this.children = cartes; replacements++; } };
    const [a, b, c] = [{}, {}, {}];
    ranger(liste, [a, b]);
    ranger(liste, [a, b]);
    assert.equal(replacements, 1);
    ranger(liste, [b, a]);
    ranger(liste, [b, a, c]);
    ranger(liste, [b, a]);
    assert.equal(replacements, 4);
});

test('quand plus rien ne peut partir, les photos suivantes gardent la même raison sans être envoyées', async () => {
    const parties = [];
    const reste = await envoyerTout(lot(), async (p) => { parties.push(p.nom); return p.nom === 'b' ? 'Accès fini.' : ''; }, () => {}, () => parties.includes('b'));
    assert.deepEqual(parties, ['a', 'b']);
    assert.deepEqual(reste.map((p) => [p.nom, p.refus]), [['b', 'Accès fini.'], ['c', 'Accès fini.']]);
});

test('un envoi interrompu dit lesquelles remettre, par leur place et leur nom', () => {
    const photos = (...parties) => ['facade.jpg', 'IMG_02.jpg', 'IMG_03.jpg'].map((fichier, i) => ({ nom: nommer(i ? `Photo ${i}` : 'Couverture', i === 2 ? 'La cour de récréation, un matin de rentrée' : '', fichier), partie: parties.includes(i) }));
    assert.match(direInterruption(photos(0), 1), /1 photo sur 3 est partie\. À remettre : Photo 1 \(IMG_02\.jpg\) et Photo 2 \(« La cour de récréation, un matin de… »\)\.$/);
    // Partie, mais la réponse n'était pas revenue : le compte du serveur fait foi.
    assert.match(direInterruption(photos(0), 2), /2 photos sur 3 sont parties\. À remettre : Photo 2/);
    // Une photo refusée avant la coupure n'est pas celle qui a pu partir.
    assert.match(direInterruption(photos().map((p, i) => ({ ...p, refusee: i === 0 })), 1), /À remettre : Couverture \(facade\.jpg\) et Photo 2/);
    assert.match(direInterruption(photos(), 0), /aucune photo n’est partie\. À remettre : Couverture \(facade\.jpg\), Photo 1/);
    assert.match(direInterruption(photos().slice(0, 1), 0), /votre photo n’est pas partie\. À remettre : Couverture/);
    assert.equal(direInterruption(photos(0, 1, 2), 3), 'Vos 3 photos sont bien parties.');
});
