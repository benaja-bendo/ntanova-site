// La partie choisie se lit dans la barre.
const liens = document.querySelectorAll('.sections a');
function marquer() {
    for (const lien of liens) {
        if (lien.hash === location.hash) lien.setAttribute('aria-current', 'location');
        else lien.removeAttribute('aria-current');
    }
}
window.addEventListener('hashchange', marquer);
marquer();
