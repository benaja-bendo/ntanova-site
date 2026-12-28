import test from 'node:test';
import assert from 'node:assert/strict';
import { lireOrigine, noterOrigine } from '../../resources/js/recherche/origine.js';

const memoire = new Map();
globalThis.sessionStorage = { getItem: (c) => memoire.get(c) ?? null, setItem: (c, v) => memoire.set(c, v), removeItem: (c) => memoire.delete(c) };
globalThis.location = { origin: 'https://essai.test' };
const lire = (url) => {
    memoire.clear();
    globalThis.history = { state: null, replaceState() {} };
    noterOrigine('700001', url);

    return lireOrigine('700001')?.pathname ?? null;
};

test('la fiche revient à la liste ou au lieu d’où l’on vient, et à rien d’autre', () => {
    for (const chemin of ['/ecoles/', '/ecoles/brazzaville/', '/ecoles/pointe-noire/tie-tie/']) assert.equal(lire('https://essai.test' + chemin), chemin);
    for (const url of ['https://essai.test/ecoles/une-ecole-700002/', 'https://essai.test/pour-les-ecoles/', 'https://ailleurs.test/ecoles/', 'https://essai.test/ecoles/brazzaville']) assert.equal(lire(url), null, url);
});
