// Ce qui manque se dit près du bouton touché, mène au champ, et s'efface quand c'est fait.
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { test } from 'node:test';
import { direLesManques } from '../../resources/js/manque.js';

// jsdom est déjà là pour l'application du relais : aucune dépendance de plus.
const { JSDOM } = createRequire(new URL('../../../relais/package.json', import.meta.url))('jsdom');

const attendre = () => new Promise((suite) => setTimeout(suite, 5));

function monter(html, corps = '<body data-tutoie>') {
    const { window } = new JSDOM(`${corps}<main>${html}</main>`);
    const page = window.document;
    const vues = [];
    window.HTMLElement.prototype.scrollIntoView = function () { vues.push(this.id || this.className); };
    page.addEventListener('submit', (e) => { e.preventDefault(); vues.push('envoyé'); });
    direLesManques(page);
    return { page, vues, window, lignes: () => [...page.querySelectorAll('.manques li')].map((l) => l.textContent.replaceAll('\u00a0', ' ')) };
}

test('une case obligatoire hors de l’écran se dit au-dessus du bouton, et y mène', async () => {
    const { page, vues, window, lignes } = monter(`<form>
        <label><input type="checkbox" id="compare" required> J’ai vérifié que cette école n’est pas déjà sur NTanova.</label>
        <button id="creer">Créer l’école en brouillon</button></form>`);
    page.querySelector('#creer').click();
    await attendre();
    assert.deepEqual(lignes(), ['Coche « J’ai vérifié que cette école n’est pas déjà sur NTanova. »']);
    // Sur un téléphone, le guillemet ne passe jamais seul à la ligne.
    assert.match(page.querySelector('.manques li').textContent, /«\u00a0J’ai.*NTanova\.\u00a0»$/);
    assert.equal(page.querySelector('#creer').previousElementSibling.className, 'manques');
    assert.equal(page.querySelector('.manques').getAttribute('role'), 'alert');

    page.querySelector('.manques button').click();
    assert.equal(vues.at(-1), 'compare');
    assert.equal(page.activeElement.id, 'compare');

    page.querySelector('#compare').checked = true;
    page.querySelector('#compare').dispatchEvent(new window.Event('change', { bubbles: true }));
    assert.equal(page.querySelector('.manques'), null);
    page.querySelector('#creer').click();
    assert.equal(vues.at(-1), 'envoyé');
});

test('un champ dans un volet fermé s’ouvre, un groupe de choix ne se dit qu’une fois, un second appui ne répète rien', async () => {
    const { page, lignes } = monter(`<form>
        <fieldset><legend>Est-ce une de ces écoles ?</legend><label><input type="radio" name="reponse" value="a" required> Oui</label><label><input type="radio" name="reponse" value="b" required> Non</label></fieldset>
        <details><summary>Message</summary><label for="m">Message envoyé</label><textarea id="m" required></textarea></details>
        <label for="e">Adresse</label><input id="e" type="email" value="pas-une-adresse">
        <button id="un" name="geste" value="un">Un</button><button id="deux" name="geste" value="deux">Deux</button></form>`);
    page.querySelector('#deux').click();
    await attendre();
    page.querySelector('#deux').click();
    await attendre();
    assert.equal(page.querySelectorAll('.manques').length, 1);
    assert.equal(page.querySelector('.manques').nextElementSibling.id, 'deux');
    assert.deepEqual(lignes(), ['Choisis « Est-ce une de ces écoles ? »', 'Remplis « Message envoyé »', 'Corrige « Adresse »']);
    page.querySelectorAll('.manques button')[1].click();
    assert.equal(page.querySelector('details').open, true);
});

test('un autre formulaire de la page ne dit rien', async () => {
    const { page, vues } = monter('<form><label>Nom <input required></label><button>Créer</button></form><form><button id="autre">Accepter</button></form>');
    page.querySelector('#autre').click();
    await attendre();
    assert.equal(page.querySelector('.manques'), null);
    assert.deepEqual(vues, ['envoyé']);
});

test('une liste de choix se nomme par son étiquette, sans ses options ; un texte déjà écrit non plus', async () => {
    const { page, lignes } = monter(`<form>
        <label>Nouvelle classe <select name="vers" required><option value="">Choisir</option><option value="c">Licence de lettres · Groupe C</option></select></label>
        <label>Motif <textarea required minlength="20"></textarea></label><button id="envoyer">Changer de classe</button></form>`, '<body>');
    page.querySelector('#envoyer').click();
    await attendre();
    assert.deepEqual(lignes(), ['Choisissez « Nouvelle classe »', 'Remplissez « Motif »']);
});

test('hors de l’administration, on vouvoie', async () => {
    const { page, lignes } = monter(`<form>
        <fieldset><legend>Sujet</legend><label><input type="radio" name="sujet" value="a" required> Frais</label></fieldset>
        <label><input type="checkbox" required> Je confirme</label><label for="m">Motif</label><textarea id="m" required></textarea>
        <label for="e">Adresse</label><input id="e" type="email" value="pas-une-adresse"><button id="envoyer">Envoyer</button></form>`, '<body>');
    page.querySelector('#envoyer').click();
    await attendre();
    assert.deepEqual(lignes(), ['Choisissez « Sujet »', 'Cochez « Je confirme »', 'Remplissez « Motif »', 'Corrigez « Adresse »']);
});
