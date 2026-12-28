// « Revenir à mes activités » ramène, en un appui, à l’entrée d’historique d’où la piste a été suivie : le navigateur
// rend alors la page telle quelle, réponses comprises, même après plusieurs villes, une liste ou une fiche.
// Le site n’envoie aucun référent : le lien suivi porte la clé de cette entrée, aucune réponse. Une clé absente de
// l’historique de l’onglet (accès direct, adresse partagée) ne prouve rien : le lien reste un lien ordinaire.
const MARQUE = '#depuis-mes-activites.';
const recue = location.hash.startsWith(MARQUE) ? location.hash.slice(MARQUE.length) : null;

document.addEventListener('click', (evenement) => {
    const piste = evenement.target.closest('a[href*="/orienter/domaines/"]');
    if (!piste) return;
    // Depuis les activités, la clé est celle de l’entrée courante ; d’un domaine à l’autre, celle déjà reçue.
    const cle = piste.closest('[data-orientation]') ? window.navigation?.currentEntry?.key : recue;
    if (cle) piste.hash = MARQUE + cle;
});

// Changer de ville remplace la page du domaine au lieu d’en empiler une : les activités restent juste derrière.
// Plus elles sont loin, plus tôt un téléphone à court de mémoire les jette.
document.querySelector('.or-ville')?.addEventListener('submit', (evenement) => {
    evenement.preventDefault();
    const adresse = new URL(window.location.href);
    adresse.search = new URLSearchParams(new FormData(evenement.target));
    window.location.replace(adresse);
});

const lien = document.querySelector('[data-revenir]');
if (lien && recue && window.navigation?.entries().some((entree) => entree.key === recue)) {
    lien.addEventListener('click', (evenement) => {
        if (evenement.button || evenement.metaKey || evenement.ctrlKey || evenement.shiftKey) return;
        evenement.preventDefault();
        window.navigation.traverseTo(recue).committed.catch(() => window.location.assign(lien.href));
    });
}
