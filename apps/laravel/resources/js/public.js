import './formulaires';
import './reponses-pretes';

const menu = document.querySelector('.menu');
if (menu) {
    document.addEventListener('keydown', (event) => {
        if (menu.open && event.key === 'Escape') {
            menu.open = false;
            menu.querySelector('summary').focus();
        }
    });
    for (const type of ['click', 'focusin']) {
        document.addEventListener(type, (event) => {
            if (menu.open && !menu.contains(event.target)) menu.open = false;
        });
    }
}
// Safari perd la place dans la page quand elle se relit au retour : on la garde le temps de la relire.
const PLACE = 'place-au-retour';
let hauteur = 0;
try {
    const place = JSON.parse(sessionStorage.getItem(PLACE));
    sessionStorage.removeItem(PLACE);
    if (place?.page === location.href) window.addEventListener('load', () => requestAnimationFrame(() => window.scrollTo(0, place.hauteur)), { once: true });
} catch {
    // Sans mémoire de session, la page se rouvre en haut.
}
window.addEventListener('pagehide', () => {
    hauteur = window.scrollY;
});
window.addEventListener('pageshow', (event) => {
    // Une page restaurée telle quelle peut contenir un contact retiré dans l’intervalle. « data-reprise » marque
    // celles qui n’en portent aucun : la relire effacerait les réponses d’orientation, qui ne sont gardées nulle part.
    if (!event.persisted || document.body.hasAttribute('data-reprise')) return;
    document.documentElement.dataset.quitter = '';
    // « manual » : la page s’ouvrira sur la ligne d’une école (recherche/retour.js), pas à cette hauteur.
    if (history.scrollRestoration === 'auto') try {
        sessionStorage.setItem(PLACE, JSON.stringify({ page: location.href, hauteur }));
    } catch {
        // Même réponse que ci-dessus.
    }
    window.location.reload();
});

import { accord, choisir, etape } from './parcours/mesurer.js';

const choixParcours = document.querySelector('[data-parcours], [data-retrait-parcours]');
if (choixParcours && window.fetch) {
    const page = choixParcours.dataset.parcours;
    const bouton = choixParcours.querySelector('[data-choix-parcours]');
    const message = choixParcours.querySelector('[data-message-parcours]');
    const actualiser = () => {
        const actif = accord();
        choixParcours.querySelector('[data-etat-parcours]').textContent = actif ? 'Activée' : 'Désactivée';
        bouton.hidden = !actif && !page;
        bouton.dataset.action = actif ? 'retirer' : 'autoriser';
        bouton.textContent = actif ? 'Arrêter et effacer mon choix' : 'Autoriser dans cet onglet';
    };
    choixParcours.hidden = false;
    if (page) etape(page);
    actualiser();
    choixParcours.addEventListener('toggle', actualiser);
    bouton.addEventListener('click', () => {
        // Si l’accord a expiré entre l’affichage et le clic, « Arrêter » doit toujours retirer le choix.
        const ok = choisir(bouton.dataset.action === 'autoriser' && !!page, page);
        actualiser();
        message.textContent = !ok ? 'Votre navigateur ne permet pas de garder ce choix.'
            : accord() ? 'La mesure des passages est activée dans cet onglet.' : 'La mesure des passages est arrêtée.';
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            if (page) etape(page);
            message.textContent = '';
            actualiser();
        }
    });
}
