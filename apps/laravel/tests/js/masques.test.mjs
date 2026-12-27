// Vu dans Safari sur iPhone : sans cette écoute, le premier appui après un tracé au doigt se perd.
import assert from 'node:assert/strict';
import { test } from 'node:test';

const ecoutes = {};
globalThis.document = { querySelectorAll: () => [], addEventListener: (nom, _, options) => { ecoutes[nom] = options; } };
await import('../../resources/js/masques.js');

test('la page écoute le toucher, sans jamais retenir le défilement', () => {
    assert.deepEqual(ecoutes.touchstart, { passive: true });
});
