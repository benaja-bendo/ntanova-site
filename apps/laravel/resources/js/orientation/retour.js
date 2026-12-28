// « Revenir à mes activités » recule dans l’historique quand on en vient : le navigateur rend alors la page telle
// quelle, réponses comprises. Le site n’envoie aucun référent : le lien suivi porte une marque, sans aucune réponse.
const MARQUE = 'depuis-mes-activites';

document.querySelector('[data-orientation]')?.addEventListener('click', (evenement) => {
    const piste = evenement.target.closest('a[href*="/orienter/domaines/"]');
    if (piste) piste.hash = MARQUE;
});

const lien = document.querySelector('[data-revenir]');
if (lien && location.hash === '#' + MARQUE && window.navigation?.canGoBack) {
    lien.addEventListener('click', (evenement) => {
        if (evenement.button || evenement.metaKey || evenement.ctrlKey || evenement.shiftKey) return;
        evenement.preventDefault();
        history.back();
    });
}
