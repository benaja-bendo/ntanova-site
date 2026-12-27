// De retour dans une liste, la ligne d'où l'on vient est marquée une fois, et elle seule.
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { test } from 'node:test';
import { marquerLeRetour } from '../../resources/js/revenir.js';

const { JSDOM } = createRequire(new URL('../../../relais/package.json', import.meta.url))('jsdom');

const LISTE = `<main><p><a id="aide" href="/admin/aide">Aide</a></p><ul>
    <li id="un"><a href="/admin/relais/1">Alix</a></li><li id="deux"><a href="/admin/relais/2?place=x">Rose</a></li>
    <li class="ligne-demande" id="demande"><a href="/admin/messages/9">Message</a></li></ul></main>`;

function onglet() {
    const garde = {};
    const memoire = { getItem: (cle) => garde[cle] ?? null, setItem: (cle, valeur) => { garde[cle] = valeur; } };
    const ouvrir = (adresse, html = LISTE) => {
        const { window } = new JSDOM(html, { url: 'https://exemple.test' + adresse });
        const vues = [];
        window.HTMLElement.prototype.scrollIntoView = function () { vues.push(this.id); };
        window.document.addEventListener('click', (e) => e.preventDefault());
        marquerLeRetour(window.document, memoire, window.location);
        return { vues, toucher: (id) => window.document.querySelector(`#${id} a, a#${id}`).click(), marquees: () => [...window.document.querySelectorAll('[data-quittee]')].map((l) => l.id) };
    };
    return { ouvrir, garde };
}

test('la ligne ouverte se retrouve au retour, même par un autre filtre, et ne reste pas marquée', () => {
    const { ouvrir } = onglet();
    const liste = ouvrir('/admin/relais');
    assert.deepEqual(liste.marquees(), []);
    liste.toucher('deux');
    ouvrir('/admin/relais/2', '<main><h1>Rose</h1></main>');
    assert.deepEqual(ouvrir('/admin/relais?filtre=actifs').marquees(), ['deux']);
    assert.deepEqual(ouvrir('/admin/relais').marquees(), []);
});

test('le lien de retour ramène à la hauteur de la ligne, pas le menu', () => {
    const FICHE = '<main><p class="retour-a-traiter"><a id="retour" href="/admin/relais">Relais</a></p></main><nav><a id="menu" href="/admin/relais">Relais</a></nav>';
    for (const [lien, attendu] of [['retour', ['deux']], ['menu', []]]) {
        const { ouvrir } = onglet();
        ouvrir('/admin/relais').toucher('deux');
        ouvrir('/admin/relais/2', FICHE).toucher(lien);
        const liste = ouvrir('/admin/relais');
        assert.deepEqual(liste.marquees(), ['deux']);
        assert.deepEqual(liste.vues, attendu);
    }
});

test('un lien hors de la liste, « À traiter » ou une ligne disparue ne marquent rien', () => {
    const { ouvrir } = onglet();
    ouvrir('/admin/relais').toucher('aide');
    ouvrir('/admin/relais').toucher('demande');
    assert.deepEqual(ouvrir('/admin/relais').marquees(), []);
    ouvrir('/admin/relais').toucher('un');
    assert.deepEqual(ouvrir('/admin/relais', '<main><ul><li><a href="/admin/relais/2">Rose</a></li></ul></main>').marquees(), []);
});
