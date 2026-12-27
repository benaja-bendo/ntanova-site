// Le script de la carte refusé : la page le dit, mais jamais avant d'en être sûre.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { guetterLaCarte } from '../../resources/js/carte/absente.js';

const page = (etat = 'loading') => {
    const cadre = { hidden: false };
    const info = { textContent: '' };
    const bloc = { dataset: {}, querySelector: (s) => (s === '[data-fond]' ? { parentElement: cadre } : info) };
    let charge;
    return { cadre, info, bloc, fenetre: { document: { readyState: etat }, addEventListener: (nom, f) => { assert.equal(nom, 'load'); charge = f; } }, charger: () => charge() };
};
const PHRASE = 'La carte n’a pas pu s’ouvrir. La liste, plus bas, est complète.';

test('tant que la page charge encore, rien ne se dit ; une fois chargée sans la carte, la phrase paraît', () => {
    const { cadre, info, bloc, fenetre, charger } = page();
    guetterLaCarte(bloc, fenetre);
    assert.deepEqual([cadre.hidden, info.textContent], [false, '']);
    charger();
    assert.deepEqual([cadre.hidden, info.textContent], [true, PHRASE]);
});

test('une carte lancée, même lente à venir, garde sa place et ses propres phrases', () => {
    const { cadre, info, bloc, fenetre, charger } = page();
    guetterLaCarte(bloc, fenetre);
    bloc.dataset.lancee = '';
    charger();
    assert.deepEqual([cadre.hidden, info.textContent], [false, '']);
});

test('une page déjà chargée se constate tout de suite ; une page sans carte ne dit rien', () => {
    const { info, bloc, fenetre } = page('complete');
    guetterLaCarte(bloc, fenetre);
    assert.equal(info.textContent, PHRASE);
    guetterLaCarte(null, fenetre);
    guetterLaCarte({ querySelector: () => null }, fenetre);
});
