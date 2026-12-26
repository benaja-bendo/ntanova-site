// L'écran d'un relevé : la photo en grand, et la carte du point relevé.
import { ouvrirEnGrand } from './commun/visionneuse.js';
import { suivreLeGain } from './commun/gain.js';

ouvrirEnGrand(document);
suivreLeGain(document);

const cible = document.querySelector('[data-carte-releve]');
if (cible) {
    const autour = cible.parentElement;
    const lire = (nom) => JSON.parse(cible.dataset[nom] || 'null');
    import('./carte/point.js')
        .then(({ situer }) => situer(cible, lire('point'), lire('voisine')))
        .then((cercle) => {
            autour.querySelector('[data-cercle]').hidden = !cercle;
            autour.querySelector('[data-legende]').hidden = false;
        })
        .catch(() => {
            cible.hidden = true;
            autour.querySelector('[data-panne]').hidden = false;
        });
}
