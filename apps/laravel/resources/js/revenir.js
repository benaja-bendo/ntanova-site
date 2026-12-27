// De retour dans une liste, la ligne d'où l'on vient se reconnaît. Seule son adresse est gardée, le temps de l'onglet.
// Sans ce script, la liste se lit comme avant.
const MEMOIRE = 'ligne-quittee';
const RANGS = 'li, tr, article, .choix, .place';
/** Partie par le lien « retour » : la liste se rouvre à la hauteur de la ligne. Par le menu, elle se rouvre en haut. */
const PAR_LE_RETOUR = 'retour';

const lire = (memoire) => {
    try {
        return JSON.parse(memoire.getItem(MEMOIRE)) ?? {};
    } catch {
        return {};
    }
};
/** La même page, quel que soit son filtre ou sa page : la ligne y est, ou n'y est pas. */
const chemin = (adresse) => adresse.pathname.replace(/\/+$/, '');

export function marquerLeRetour(page, memoire, ici) {
    const quittees = lire(memoire);
    const vers = quittees[chemin(ici)];
    const garder = () => {
        try {
            memoire.setItem(MEMOIRE, JSON.stringify(quittees));
        } catch {
            // Mémoire fermée : rien n'est marqué, tout marche.
        }
    };
    const parLeRetour = quittees[PAR_LE_RETOUR] === chemin(ici);
    if (vers || quittees[PAR_LE_RETOUR]) {
        delete quittees[chemin(ici)];
        delete quittees[PAR_LE_RETOUR];
        garder();
    }
    if (vers) {
        const lien = [...page.querySelectorAll('main a[href]')].find((un) => un.closest(RANGS) && chemin(new URL(un.href)) === vers);
        const rang = lien?.closest(RANGS);
        rang?.setAttribute('data-quittee', '');
        if (parLeRetour && !ici.hash) rang?.scrollIntoView({ block: 'center' });
    }
    page.addEventListener('click', (evenement) => {
        const lien = evenement.target.closest?.('main a[href]');
        if (lien?.closest('.retour-a-traiter')) {
            quittees[PAR_LE_RETOUR] = chemin(new URL(lien.href));
            garder();
            return;
        }
        // « À traiter » marque déjà sa ligne, par son adresse.
        if (!lien?.closest(RANGS) || lien.closest('.ligne-demande')) return;
        const cible = new URL(lien.href);
        if (cible.origin !== ici.origin || chemin(cible) === chemin(ici)) return;
        quittees[chemin(ici)] = chemin(cible);
        garder();
    });
}

if (globalThis.document && globalThis.window) {
    let memoire = { getItem: () => null, setItem: () => {} };
    try {
        memoire = window.sessionStorage;
    } catch {
        // Même réponse que ci-dessus.
    }
    marquerLeRetour(document, memoire, window.location);
}
