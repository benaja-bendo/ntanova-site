// À l'ordinateur, l'adresse vise une ligne de la liste, qui défile à part : le navigateur descendait aussi la page, et la réussite sortait de l'écran.
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { test } from 'node:test';

const { JSDOM } = createRequire(new URL('../../../relais/package.json', import.meta.url))('jsdom');

for (const [ecran, ordinateur, attendu] of [['l’ordinateur', true, ['haut', 'demande']], ['le téléphone', false, ['ligne']]]) {
    test(`après une décision, ${ecran} montre la réussite et pose le clavier sur la suite`, async () => {
        const { window } = new JSDOM(`<main><p class="statut">C’est fait.</p><div class="a-traiter" data-reprise><div class="file"><ol><li class="ligne-ouverte"><a href="#">Suivante</a></li></ol></div>
            <div class="demande-ouverte"><h2 tabindex="-1">Suivante</h2></div></div></main>`);
        const gestes = [];
        const titre = window.document.querySelector('h2');
        Object.defineProperty(titre, 'offsetParent', { get: () => (ordinateur ? window.document.body : null) });
        titre.focus = () => gestes.push('demande');
        window.document.querySelector('.ligne-ouverte a').focus = () => gestes.push('ligne');
        window.scrollTo = (x, y) => gestes.push(y === 0 ? 'haut' : y);
        Object.defineProperty(window.document, 'readyState', { get: () => 'complete' });
        Object.assign(globalThis, { document: window.document, window, requestAnimationFrame: () => {} });
        await import(`../../resources/js/a-traiter.js?${ordinateur}`);
        assert.deepEqual(gestes, attendu);
    });
}
