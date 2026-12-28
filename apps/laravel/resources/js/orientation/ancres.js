// Une ancre vers un contenu replié l’ouvre, au chargement comme au clic, puis y amène la lecture.
function reveler() {
    const cible = location.hash && document.getElementById(location.hash.slice(1));
    if (!cible) return;
    let ouvert = false;
    for (let element = cible; element; element = element.parentElement) {
        if (element.tagName === 'DETAILS' && !element.open) {
            element.open = true;
            ouvert = true;
        }
    }
    if (!ouvert) return;
    cible.scrollIntoView();
    cible.querySelector(':scope > summary')?.focus({ preventScroll: true });
}

window.addEventListener('hashchange', reveler);
// Le même lien touché une seconde fois ne change pas l’adresse : le contenu refermé se rouvre quand même.
document.addEventListener('click', (evenement) => {
    if (evenement.target.closest('a[href^="#"]')) setTimeout(reveler);
});
reveler();
