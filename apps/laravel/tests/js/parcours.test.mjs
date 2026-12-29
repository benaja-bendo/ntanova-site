import test from 'node:test';
import assert from 'node:assert/strict';
import { choisir, etape, accord } from '../../resources/js/parcours/mesurer.js';

test('aucune paire avant accord, après retrait ou après trente minutes sans activité', () => {
    const memoire = new Map();
    globalThis.sessionStorage = { getItem: cle => memoire.get(cle), setItem: (cle, val) => memoire.set(cle, val), removeItem: cle => memoire.delete(cle) };
    const appels = [];
    globalThis.fetch = async (url, options) => appels.push([url, options.credentials, options.referrerPolicy, Object.fromEntries(options.body)]);
    etape('accueil');
    assert.equal(memoire.size, 0);
    choisir(true, 'recherche');
    assert.equal(accord(), true);
    assert.equal(appels.length, 0);
    etape('fiche');
    etape('fiche');
    assert.deepEqual(appels, [['/mesure', 'omit', 'no-referrer', { evenement: 'parcours', accord: 'oui', depuis: 'recherche', vers: 'fiche' }]]);
    choisir(false);
    etape('carte');
    assert.equal(memoire.size, 0);
    choisir(true, 'accueil');
    etape('recherche', Date.now() + 1800001);
    assert.equal(accord(), false);
    assert.equal(appels.length, 1);
    globalThis.sessionStorage = { getItem() { throw new Error('stockage bloqué'); } };
    assert.equal(choisir(true, 'accueil'), false);
});
