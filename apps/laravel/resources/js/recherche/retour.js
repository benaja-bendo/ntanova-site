// Le retour depuis une fiche : limité à l’onglet, à la fiche choisie et aux paramètres validés par Laravel.
document.querySelector('[data-origine]')?.addEventListener('click', (event) => {
    const ligne = event.target.closest('[data-resultat]');
    if (!ligne || !event.target.closest('a:not([data-situer])')) return;
    try {
        const url = new URL(event.currentTarget.dataset.origine);
        const numero = ligne.dataset.resultat;
        if (url.searchParams.get('vue') === 'carte' || (url.searchParams.has('ecole') && url.searchParams.get('vue') !== 'liste')) {
            url.searchParams.set('ecole', numero);
            // Une école touchée sur la carte peut être à une autre page de la liste.
            if (ligne.dataset.page > 1) url.searchParams.set('page', ligne.dataset.page);
            else if (ligne.dataset.page) url.searchParams.delete('page');
            url.hash = 'carte';
        } else {
            for (const cle of ['ecole', 'vue']) url.searchParams.delete(cle);
            url.hash = 'site-' + numero;
        }
        sessionStorage.setItem('nt-retour', JSON.stringify({ numero, url: url.href, date: Date.now() }));
    } catch { /* La navigation normale reste disponible. */ }
});
