// Les choix d'un appel non enregistré : gardés pour ce cours, ce jour et cette connexion, jamais au-delà.
import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';

const memoire = new Map();
globalThis.sessionStorage = {
    get length() { return memoire.size; }, key: (i) => [...memoire.keys()][i] ?? null,
    getItem: (cle) => memoire.get(cle) ?? null, setItem: (cle, valeur) => memoire.set(cle, valeur), removeItem: (cle) => memoire.delete(cle),
};
globalThis.document = { querySelector: () => null };
const { direRestent, garder, menage, rendre } = await import('../../resources/js/appel.js');

const ici = { seance: 's1', jour: '2026-12-26' };
beforeEach(() => memoire.clear());

test('les choix reviennent pour le même cours, et le reste de la mémoire ne bouge pas', () => {
    memoire.set('nt-retour', 'x');
    garder('cours-a', ici, { eleve1: '1', eleve2: '0' });
    menage(ici);
    assert.deepEqual(rendre('cours-a'), { eleve1: '1', eleve2: '0' });
    assert.deepEqual(rendre('cours-b'), {});
    garder('cours-a', ici, {});
    assert.deepEqual([...memoire.keys()], ['nt-retour'], 'plus aucun choix : plus de note');
});

test('rien ne survit au jour, à une autre connexion, ni à la déconnexion', () => {
    for (const apres of [{ ...ici, jour: '2026-12-27' }, { ...ici, seance: 's2' }, null]) {
        garder('cours-a', ici, { eleve1: '1' });
        menage(apres);
        assert.equal(memoire.size, 0);
    }
    memoire.set('appel:abîmé', '{');
    menage(ici);
    assert.equal(memoire.size, 0);
});

test('le nombre d’élèves oubliés se lit avant d’enregistrer', () => {
    assert.equal(direRestent(29), '29 élèves restent à pointer.');
    assert.equal(direRestent(1), '1 élève reste à pointer.');
    assert.equal(direRestent(0), 'Tous les choix sont faits. Enregistrez l’appel.');
});
