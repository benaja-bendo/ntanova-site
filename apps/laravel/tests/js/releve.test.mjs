// L'écran d'un relevé : la photo agrandie et le cercle de la précision.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { cadre, cercle, cercleVisible } from '../../resources/js/carte/cercle.js';
import { phraseDuGain } from '../../resources/js/commun/gain.js';
import { ouvrirEnGrand } from '../../resources/js/commun/visionneuse.js';

const scene = () => {
    const ecoutes = {}, suivi = { retours: 0, etapes: 0 };
    const image = {};
    const dialogue = {
        ouverte: false, querySelector: () => image, addEventListener: (nom, f) => { ecoutes[nom] = f; },
        showModal() { this.ouverte = true; }, close() { if (this.ouverte) { this.ouverte = false; ecoutes.close(); } },
    };
    const lien = { href: '/photo-1', addEventListener: (nom, f) => { ecoutes[nom] = f; }, querySelector: () => ({ alt: 'Enseigne' }), textContent: '' };
    const page = { querySelector: () => dialogue, querySelectorAll: () => [lien] };
    ouvrirEnGrand(page, { pushState: () => { suivi.etapes++; }, back: () => { suivi.retours++; ecoutes.popstate(); } }, { addEventListener: (nom, f) => { ecoutes[nom] = f; } });
    return { ecoutes, dialogue, image, suivi };
};

test('la photo s’agrandit, et le bouton retour du téléphone la ferme sans quitter la page', () => {
    const { ecoutes, dialogue, image, suivi } = scene();
    ecoutes.click({ preventDefault() {} });
    assert.equal(dialogue.ouverte, true);
    assert.deepEqual([image.src, image.alt, suivi.etapes], ['/photo-1', 'Enseigne', 1]);
    ecoutes.popstate();
    assert.deepEqual([dialogue.ouverte, suivi.retours], [false, 0], 'le retour a déjà servi');
});

test('fermée au bouton, l’étape ajoutée s’enlève : le retour suivant quitte bien la page', () => {
    const { ecoutes, dialogue, suivi } = scene();
    ecoutes.click({ preventDefault() {} });
    dialogue.close();
    assert.equal(suivi.retours, 1);
    ecoutes.popstate();
    assert.equal(suivi.retours, 1, 'un autre retour ne concerne plus la photo');
});

test('le cercle a la précision en mètres, et la voisine entre dans le cadre si elle est proche', () => {
    const point = { longitude: 11.8954, latitude: -4.8169, precision: 80 };
    const contour = cercle(point, 80);
    assert.deepEqual(contour[0], contour.at(-1));
    assert.ok(Math.abs((contour[12][1] - point.latitude) * 111320 - 80) < 0.5);
    const voisine = { longitude: 11.8954, latitude: -4.8259, metres: 1000 };
    assert.equal(cadre(point, voisine)[0][1], voisine.latitude);
    assert.ok(cadre(point, { ...voisine, metres: 9000 })[0][1] > voisine.latitude);
    assert.ok(cadre({ ...point, precision: null }, null)[0][0] < point.longitude);
});

test('le cercle ne s’annonce que s’il dépasse le point à ce cadrage', () => {
    const point = { longitude: 11.8954, latitude: -4.8169 };
    assert.equal(cercleVisible({ ...point, precision: 6 }, 16.5), false);
    assert.equal(cercleVisible({ ...point, precision: 45 }, 16.5), true);
    assert.equal(cercleVisible({ ...point, precision: 45 }, 13), false, 'la voisine élargit le cadre');
    assert.equal(cercleVisible({ ...point, precision: null }, 16.5), false);
});

test('la phrase du gain suit la case et le montant', () => {
    assert.equal(phraseDuGain('à Lou', true, '500'), '500\u00a0FCFA seront comptés à Lou.');
    assert.equal(phraseDuGain('à Lou', true, '1 500'), '1\u00a0500\u00a0FCFA seront comptés à Lou.');
    assert.equal(phraseDuGain('à Lou', false, '500'), 'Rien ne sera compté.');
    assert.equal(phraseDuGain('à Lou', true, '5,5'), 'Écris un montant en chiffres.');
});
