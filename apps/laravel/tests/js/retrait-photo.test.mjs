// La photo redite au-dessus du bouton est toujours celle qui est cochée.
import assert from 'node:assert/strict';
import { test } from 'node:test';

globalThis.document = { querySelectorAll: () => [] };
const { redire } = await import('../../resources/js/retrait-photo.js');

const carte = (nom) => ({ querySelector: (s) => (s === 'img' ? { nom, cloneNode: () => ({ nom, remove() { this.parent.image = null; } }) } : { textContent: `  ${nom} ` }) });
const page = () => {
    const nom = { textContent: '' };
    const rappel = { hidden: true, image: null, querySelector(s) { return s === 'strong' ? nom : this.image; }, prepend(image) { image.parent = this; this.image = image; } };
    let choisie = null, changer;
    return { rappel, nom, choisir: (c) => { choisie = c; changer(); }, formulaire: {
        querySelector: (s) => (s.startsWith('[data') ? rappel : choisie && { closest: () => choisie }),
        addEventListener: (_, f) => { changer = f; },
    } };
};

test('rien n’est redit tant que rien n’est choisi, puis le rappel suit chaque choix', () => {
    const { rappel, nom, choisir, formulaire } = page();
    redire(formulaire);
    assert.equal(rappel.hidden, true);
    for (const attendu of ['Photo de galerie 1', 'Photo de galerie 2']) {
        choisir(carte(attendu));
        assert.deepEqual([rappel.hidden, nom.textContent, rappel.image.nom], [false, attendu, attendu]);
    }
});
