// Les dessins de « Par où commencer ? » bougent une fois à leur arrivée à l’écran, puis au survol et au focus clavier.
// Chaque dessin décrit ses pièces mobiles (data-geste, data-rebond, data-retard) et sa durée.
const liens = [...document.querySelectorAll('.pistes a')];
const mouvementReduit = matchMedia('(prefers-reduced-motion: reduce)');
const enCours = new WeakMap();
const VISIBLE = 0.35;

function arreter(lien) {
    enCours.get(lien)?.forEach((animation) => animation.cancel());
}

function jouer(lien, retard = 0) {
    if (mouvementReduit.matches) return;
    arreter(lien);
    const duration = Number(lien.querySelector('.dessin').dataset.duree);
    enCours.set(lien, [...lien.querySelectorAll('[data-geste]')].map((piece) => {
        const { geste, rebond, retard: decalage = 0 } = piece.dataset;
        const etapes = [['none', 0], [geste, 0.36], [rebond, 0.71], ['none', 1]];

        return piece.animate(etapes.map(([transform, offset]) => ({ transform, offset, easing: 'ease-in-out' })),
            { duration, delay: retard + Number(decalage) });
    }));
}

for (const lien of liens) {
    // Au doigt, le premier appui suit le lien : pas de survol à simuler.
    lien.addEventListener('pointerenter', (event) => event.pointerType !== 'touch' && jouer(lien));
    lien.addEventListener('focus', () => lien.matches(':focus-visible') && jouer(lien));
}
mouvementReduit.addEventListener('change', () => mouvementReduit.matches && liens.forEach(arreter));

if (liens.length && 'IntersectionObserver' in window) {
    const observateur = new IntersectionObserver(([entree]) => {
        if (entree.intersectionRatio < VISIBLE) return;
        observateur.disconnect();
        liens.forEach((lien, rang) => jouer(lien, rang * 285));
    }, { threshold: VISIBLE });
    observateur.observe(liens[0].parentElement);
}
