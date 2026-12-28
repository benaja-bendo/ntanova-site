// Le script des formulaires, joué sur un faux DOM : envoi unique, panne, validation, question avant de quitter.
import assert from 'node:assert/strict';
import { test } from 'node:test';

class Noeud {
    constructor(attributs = {}) {
        this.attributs = { ...attributs };
        this.childNodes = [];
        this.style = {};
        this.dataset = {};
        this.parent = null;
    }
    getAttribute(nom) { return this.attributs[nom] ?? null; }
    hasAttribute(nom) { return nom in this.attributs; }
    setAttribute(nom, valeur) { this.attributs[nom] = String(valeur); }
    removeAttribute(nom) { delete this.attributs[nom]; }
    prepend(noeud) { this.append(noeud); }
    append(...noeuds) {
        for (const noeud of noeuds) {
            if (typeof noeud !== 'string') noeud.parent = this;
            this.childNodes.push(noeud);
        }
    }
    replaceChildren(...noeuds) { this.childNodes = []; this.append(...noeuds); }
    remove() { if (this.parent) this.parent.childNodes = this.parent.childNodes.filter((n) => n !== this); }
    querySelector() { return null; }
    get textContent() { return this.childNodes.map((n) => (typeof n === 'string' ? n : n.textContent)).join(''); }
    set textContent(texte) { this.childNodes = [texte]; }
}

const ecouteurs = () => {
    const liste = {};
    return {
        addEventListener: (type, fonction) => (liste[type] ??= []).push(fonction),
        emettre: (type, evenement) => (liste[type] ?? []).forEach((f) => f(evenement)),
    };
};

const attendre = () => new Promise((suite) => setImmediate(suite));
let numero = 0;

async function monter({ attributs = { method: 'post' }, reseau = () => Promise.resolve({}) } = {}) {
    const surDocument = ecouteurs();
    const surFenetre = ecouteurs();
    const champ = { type: 'textarea', value: 'Ancien', defaultValue: 'Ancien', disabled: false };
    const bouton = new Noeud({ name: 'geste', value: 'approuver' });
    bouton.append('Envoyer');
    const formulaire = Object.assign(new Noeud(attributs), { elements: [champ], valide: true, envois: [] });
    champ.form = formulaire;
    formulaire.append(bouton);
    const envoyer = (submitter) => {
        let annule = false;
        const evenement = { target: formulaire, submitter, preventDefault: () => (annule = true), get defaultPrevented() { return annule; } };
        surDocument.emettre('submit', evenement);
        if (!annule) formulaire.envois.push(submitter.getAttribute('value'));
    };
    formulaire.requestSubmit = (submitter) => { if (formulaire.valide) envoyer(submitter); };
    const corps = new Noeud();

    globalThis.document = {
        ...surDocument, body: corps, documentElement: new Noeud(),
        createElement: () => new Noeud(),
        querySelectorAll: (choix) => (choix === 'form[data-attente]' && !('data-attente' in attributs) ? [] : [formulaire]),
    };
    globalThis.window = surFenetre;
    globalThis.fetch = reseau;
    await import(`../../resources/js/formulaires.js?essai=${++numero}`);

    return {
        formulaire, bouton, champ, corps,
        appuyer: () => envoyer(bouton),
        saisir: (valeur) => { champ.value = valeur; surDocument.emettre('input', { target: champ }); },
        revenir: () => surFenetre.emettre('pageshow', { persisted: true }),
        demandeAvantDeQuitter: () => {
            let demande = false;
            surFenetre.emettre('beforeunload', { preventDefault: () => (demande = true) });
            return demande;
        },
    };
}

test('un double appui n’envoie qu’une fois, avec la valeur du bouton', async () => {
    const page = await monter();
    page.saisir('Nouveau');
    page.appuyer();
    assert.equal(page.bouton.textContent, 'Envoi en cours…');
    assert.equal(page.bouton.getAttribute('aria-busy'), 'true');
    assert.equal(page.bouton.disabled, undefined);
    page.appuyer();
    await attendre();
    page.appuyer();
    await attendre();
    assert.deepEqual(page.formulaire.envois, ['approuver']);
});

test('sans texte à perdre, l’envoi part tout de suite, sans rien demander au site avant', async () => {
    let questions = 0;
    const reseau = () => { questions++; return Promise.resolve({}); };
    const page = await monter({ reseau });
    page.appuyer();
    page.appuyer();
    assert.deepEqual(page.formulaire.envois, ['approuver']);
    assert.equal(page.bouton.textContent, 'Envoi en cours…');

    const connexion = await monter({ attributs: { method: 'post', 'data-sans-garde': '' }, reseau });
    connexion.saisir('Nouveau');
    connexion.appuyer();
    assert.deepEqual(connexion.formulaire.envois, ['approuver']);
    assert.equal(questions, 0);
});

test('sans réponse du site, rien ne part, le bouton revient et la panne se dit', async () => {
    let coupe = true;
    const page = await monter({ reseau: () => (coupe ? Promise.reject(new Error('coupé')) : Promise.resolve({})) });
    page.saisir('Nouveau');
    page.appuyer();
    await attendre();
    assert.deepEqual(page.formulaire.envois, []);
    assert.equal(page.bouton.textContent, 'Envoyer');
    assert.equal(page.bouton.getAttribute('aria-busy'), null);
    assert.match(page.formulaire.textContent, /Le site ne répond pas/);

    coupe = false;
    page.appuyer();
    await attendre();
    assert.deepEqual(page.formulaire.envois, ['approuver']);
    assert.doesNotMatch(page.formulaire.textContent, /Le site ne répond pas/);
});

test('une session finie retient le texte et propose de se reconnecter, sans rien envoyer', async () => {
    globalThis.location = { href: 'https://ntanova.test/ecoles/1/poser-une-question' };
    for (const [reponse, retenu] of [[{ status: 401 }, true], [{ status: 419 }, true], [{ type: 'opaqueredirect', status: 0 }, true], [{ status: 200 }, false], [{ status: 405 }, false]]) {
        const demandes = [];
        const page = await monter({ attributs: { method: 'post', 'data-connecte': '' }, reseau: (...demande) => { demandes.push(demande); return Promise.resolve(reponse); } });
        page.formulaire.elements._token = { value: 'jeton' };
        page.saisir('Ma question');
        page.appuyer();
        await attendre();
        await attendre();
        assert.deepEqual(page.formulaire.envois, retenu ? [] : ['approuver']);
        assert.equal(page.champ.value, 'Ma question');
        assert.equal(/Votre connexion a pris fin/.test(page.formulaire.textContent), retenu);
        // Ni texte ni compte dans la demande : seulement l'adresse de la page et son jeton.
        assert.equal(demandes[0][0], location.href);
        assert.doesNotMatch(JSON.stringify(demandes), /Ma question/);
    }
});

test('arrêté par la validation ou retrouvé par « Précédent », le bouton redevient utilisable', async () => {
    const page = await monter();
    page.saisir('Nouveau');
    page.formulaire.valide = false;
    page.appuyer();
    await attendre();
    assert.equal(page.bouton.textContent, 'Envoyer');

    page.formulaire.valide = true;
    page.appuyer();
    await attendre();
    page.revenir();
    assert.equal(page.bouton.textContent, 'Envoyer');
    assert.equal(page.bouton.getAttribute('aria-disabled'), null);
});

test('une recherche et un formulaire qui ouvre un onglet ne se figent pas', async () => {
    for (const attributs of [{ method: 'get' }, {}, { method: 'post', target: '_blank' }]) {
        const page = await monter({ attributs });
        page.appuyer();
        page.saisir('Nouveau');
        assert.equal(page.bouton.textContent, 'Envoyer');
        assert.deepEqual(page.formulaire.envois, ['approuver']);
    }
});

test('quitter ne pose une question que pour un texte vraiment changé et pas envoyé', async () => {
    const page = await monter();
    assert.equal(page.demandeAvantDeQuitter(), false);
    page.saisir('Nouveau');
    assert.equal(page.demandeAvantDeQuitter(), true);
    assert.match(page.formulaire.textContent, /Modification pas encore envoyée/);
    page.saisir('Ancien');
    assert.equal(page.demandeAvantDeQuitter(), false);
    assert.doesNotMatch(page.formulaire.textContent, /Modification pas encore envoyée/);
    page.saisir('Nouveau');
    page.appuyer();
    assert.equal(page.demandeAvantDeQuitter(), false);

    const connexion = await monter({ attributs: { method: 'post', 'data-sans-garde': '' } });
    connexion.saisir('Nouveau');
    assert.equal(connexion.demandeAvantDeQuitter(), false);

    const refuse = await monter({ attributs: { method: 'post', 'data-non-envoye': '' } });
    assert.equal(refuse.demandeAvantDeQuitter(), true);
});

test('un bouton qui vient d’arriver sous le doigt attend, le dit jusqu’à ce qu’il soit prêt, et chaque appui trop tôt relance l’attente', async (t) => {
    let heure = 1000;
    t.mock.method(performance, 'now', () => heure);
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const page = await monter({ attributs: { method: 'post', 'data-attente': '3000' } });
    for (let appui = 0; appui < 5; appui++) {
        heure += 1000;
        page.appuyer();
    }
    assert.deepEqual(page.formulaire.envois, []);
    assert.equal(page.formulaire.textContent.match(/Seul ton premier appui a compté/g).length, 1);
    assert.match(page.formulaire.textContent, /attends que le bouton prenne sa couleur/);
    assert.equal(page.bouton.textContent, 'Envoyer');

    // Le rappel compte depuis le dernier appui : il part avec l'attente, pas avant.
    const rappel = page.formulaire.childNodes.find((noeud) => noeud.getAttribute('role') === 'status');
    t.mock.timers.tick(2999);
    assert.equal(rappel.hasAttribute('data-parti'), false);
    t.mock.timers.tick(1);
    assert.equal(rappel.hasAttribute('data-parti'), true);

    heure += 3000;
    page.appuyer();
    assert.deepEqual(page.formulaire.envois, ['approuver']);
});
