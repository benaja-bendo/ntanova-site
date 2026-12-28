// Le rayon choisi, écrit partout où la page le montre ou l’envoie : adresse, liens, panneau, pastille, nombre de filtres.
// Laravel les écrit à l’ouverture ; un changement sur place les met tous à jour d’un seul geste. Il n’y a pas d’autre copie.
// Seule cette distance se partage : la position du lecteur n’entre jamais ici.
const page = document.querySelector('[data-origine]');
const choix = document.querySelector('#rayon');

export const rayonChoisi = () => Number(new URL(page.dataset.origine).searchParams.get('rayon')) || 0;

export function choisirRayon(rayon) {
    const avecRayon = (adresse) => {
        const url = new URL(adresse, location.href);
        if (rayon) url.searchParams.set('rayon', rayon);
        else url.searchParams.delete('rayon');
        return url.href;
    };
    history.replaceState(history.state, '', avecRayon(location.href));
    page.dataset.origine = avecRayon(page.dataset.origine);
    for (const lien of page.querySelectorAll('a[href]:not([href^="#"], [data-sans-rayon])')) {
        if (lien.origin === location.origin && lien.pathname === new URL(page.dataset.origine).pathname) lien.href = avecRayon(lien.href);
    }

    choix.value = rayon || '';

    const pastille = page.querySelector('[data-pastille-rayon]');
    pastille.hidden = !rayon;
    pastille.querySelector('[data-distance-choisie]').textContent = 'À moins de ' + rayon / 1000 + ' km';
    const actifs = pastille.parentElement;
    actifs.hidden = !actifs.querySelector('a:not([hidden], .tout-effacer)');
    const nombre = page.querySelector('[data-autres-filtres]');
    const filtres = Number(nombre.dataset.autresFiltres) + (rayon ? 1 : 0);
    nombre.textContent = filtres ? '(' + filtres + ')' : '';
}
