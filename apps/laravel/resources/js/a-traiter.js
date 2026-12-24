// Après une décision, l'adresse vise une ligne de la liste : le navigateur n'y pose pas le clavier.
// À l'ordinateur il va dans la demande ouverte ; au téléphone, où elle est cachée, sur sa ligne. Sans ce script, tout marche.
const liste = document.querySelector('.a-traiter[data-reprise]');
if (liste) {
    const viser = () => {
        const titre = liste.querySelector('.demande-ouverte > h2');
        (titre.offsetParent ? titre : liste.querySelector('.ligne-ouverte a'))?.focus({ preventScroll: true });
    };
    if (document.readyState === 'complete') viser();
    else window.addEventListener('load', () => requestAnimationFrame(viser), { once: true });
}
