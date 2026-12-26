// L'ordre, la couverture et l'envoi photo par photo : une photo refusée reste, les autres partent.
import assert from 'node:assert/strict';
import { test } from 'node:test';

globalThis.document = { querySelectorAll: () => [] };
const { deplacer, couvrir, direInterruption, envoyerTout, lireRefus, ranger } = await import('../../resources/js/photos-ecole.js');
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
    assert.match(await lireRefus({ ok: false, status: 419 }), /^Cette photo n’est pas partie/);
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

test('un envoi interrompu dit combien de photos sont parties, et combien remettre', () => {
    assert.match(direInterruption(3, 1), /1 photo sur 3 est partie\. Choisissez de nouveau les 2 autres\./);
    assert.match(direInterruption(3, 2), /2 photos sur 3 sont parties\. Choisissez de nouveau l’autre\./);
    assert.match(direInterruption(2, 0), /aucune photo n’est partie/);
    assert.match(direInterruption(1, 0), /votre photo n’est pas partie/);
    assert.equal(direInterruption(2, 2), 'Vos 2 photos sont bien parties.');
});
