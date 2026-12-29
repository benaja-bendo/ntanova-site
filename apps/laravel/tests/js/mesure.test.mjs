import test from 'node:test';
import assert from 'node:assert/strict';

test('la fiche envoie seulement la cible du clic, sans identifiant, adresse de provenance ou aperçu', async () => {
    const fiche = { dataset: { fiche: '700001' } };
    const contact = new EventTarget();
    contact.dataset = { mesureContact: 'telephone' };
    const frais = new EventTarget();
    frais.hash = '#frais';
    const imprévu = new EventTarget();
    imprévu.hash = '#texte-libre';
    const appels = [];
    globalThis.document = {
        querySelector: () => fiche,
        querySelectorAll: (choix) => choix.includes('data-mesure-contact') ? [contact] : [frais, imprévu],
    };
    globalThis.window = globalThis;
    globalThis.fetch = async (url, options) => appels.push([url, options.credentials, options.referrerPolicy, Object.fromEntries(options.body)]);
    await import('../../resources/js/fiche/mesure.js');
    for (const element of [contact, frais, imprévu]) element.dispatchEvent(new Event('click'));
    fiche.dataset.apercu = '';
    frais.dispatchEvent(new Event('click'));
    assert.deepEqual(appels, [
        ['/mesure', 'omit', 'no-referrer', { evenement: 'clic_contact', numero: '700001', cible: 'telephone' }],
        ['/mesure', 'omit', 'no-referrer', { evenement: 'rubrique', numero: '700001', cible: 'frais' }],
    ]);
});
