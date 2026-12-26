// À l'ordinateur, la liste défile à part : la ligne ouverte s'y montre, au milieu, sans bouger la page.
const file = document.querySelector('.a-traiter > .file');
const choisie = file?.querySelector('.ligne-ouverte');
const montrer = () => {
    if (file.scrollHeight > file.clientHeight) file.scrollTop += choisie.getBoundingClientRect().top - file.getBoundingClientRect().top - (file.clientHeight - choisie.offsetHeight) / 2;
};
if (choisie) {
    montrer();
    // L'adresse vise parfois une ligne : le navigateur y va après ce script.
    window.addEventListener('load', () => requestAnimationFrame(montrer), { once: true });
}

// Après une décision, l'adresse vise une ligne de la liste : le navigateur n'y pose pas le clavier.
// À l'ordinateur il va dans la demande ouverte ; au téléphone, où elle est cachée, sur sa ligne. Sans ce script, tout marche.
const liste = document.querySelector('.a-traiter[data-reprise]');
if (liste) {
    const viser = () => {
        const titre = liste.querySelector('.demande-ouverte > h2');
        // La ligne visée est dans une liste qui défile à part : la page, elle, reste en haut, où la réussite se lit.
        if (titre.offsetParent) window.scrollTo(0, 0);
        (titre.offsetParent ? titre : liste.querySelector('.ligne-ouverte a'))?.focus({ preventScroll: true });
    };
    if (document.readyState === 'complete') viser();
    else window.addEventListener('load', () => requestAnimationFrame(viser), { once: true });
}
