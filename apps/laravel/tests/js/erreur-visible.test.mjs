// Safari sur iPhone ignore « autofocus » : la page doit s'ouvrir elle-même sur le champ en cause.
import assert from 'node:assert/strict';
import { test } from 'node:test';

const { viser } = await import('../../resources/js/erreur-visible.js');
const message = (top, { cache = false, visable = true } = {}) => {
    const gestes = [];
    return {
        gestes,
        getClientRects: () => (cache ? [] : [1]),
        getBoundingClientRect: () => ({ top, bottom: top + 40 }),
        hasAttribute: () => visable,
        scrollIntoView: () => gestes.push('défile'),
        focus: () => gestes.push('curseur'),
    };
};
const page = (...messages) => ({ body: {}, activeElement: null, querySelectorAll: () => messages });

test('le premier message lisible vient à l’écran, même sous la barre du bas', () => {
    const [cache, bas] = [message(200, { cache: true }), message(790)];
    viser(page(cache, bas), 844);
    assert.deepEqual([cache.gestes, bas.gestes], [[], ['défile', 'curseur']]);
});

test('un message déjà visible ne fait pas bouger la page, et le champ fautif garde le curseur', () => {
    const lu = message(400);
    viser({ ...page(lu), activeElement: { name: 'numero' } }, 844);
    assert.deepEqual(lu.gestes, []);
    assert.doesNotThrow(() => viser(page(), 844));
});
