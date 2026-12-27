// Au moindre doute, la photo choisie part telle quelle.
import assert from 'node:assert/strict';
import { test } from 'node:test';

const { LEGERE, reduire, taille } = await import('../../resources/js/commun/reduire-photo.js');
const photo = (type = 'image/jpeg', octets = 5_000_000, nom = 'IMG 2041.HEIC.jpeg') => new File([new Uint8Array(octets)], nom, { type });
const image = (type, octets) => async () => new Blob([new Uint8Array(octets)], { type });
const sait = () => true;

test('la photo réduite garde ses proportions et n’est jamais agrandie', () => {
    assert.deepEqual(taille(4000, 3000), [1600, 1200]);
    assert.deepEqual(taille(3000, 4000), [1200, 1600]);
    assert.deepEqual(taille(900, 600), [900, 600]);
});

test('une photo lourde part réduite, sous son nom', async () => {
    const reduite = await reduire(photo(), { sait, dessiner: image('image/jpeg', 300_000) });
    assert.deepEqual([reduite.size, reduite.type, reduite.name], [300_000, 'image/jpeg', 'IMG 2041.HEIC.jpg']);
});

test('sans gain, sans moyen de redresser, abîmée, trop lente ou d’un autre type, la photo choisie part', async () => {
    const jamais = () => assert.fail('rien à redessiner');
    for (const [fichier, options] of [
        [photo('image/jpeg', LEGERE), { sait, dessiner: jamais }],
        [photo('application/pdf'), { sait, dessiner: jamais }],
        [photo(''), { sait, dessiner: jamais }],
        [photo(), { sait: () => false, dessiner: jamais }],
        [photo(), { sait, dessiner: async () => { throw new Error('image illisible'); } }],
        [photo(), { sait, dessiner: async () => null }],
        [photo(), { sait, dessiner: image('image/jpeg', 0) }],
        [photo(), { sait, dessiner: image('image/bmp', 1000) }],
        [photo('image/png'), { sait, dessiner: image('image/png', 6_000_000) }],
        [photo(), { sait, patience: 5, dessiner: () => new Promise(() => {}) }],
    ]) assert.equal(await reduire(fichier, options), fichier);
});
