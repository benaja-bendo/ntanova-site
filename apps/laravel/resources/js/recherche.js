import { guetterLaCarte } from './carte/absente';

guetterLaCarte(document.querySelector('[data-exploration]'));

for (const form of document.querySelectorAll('form[data-recherche]')) {
    // Une URL facile à transmettre, même si le formulaire contient une douzaine de filtres.
    form.addEventListener('formdata', ({ formData }) => {
        for (const [cle, valeur] of [...formData]) {
            if (typeof valeur === 'string' && !valeur.trim()) formData.delete(cle);
        }
    });
    const filtres = form.querySelector('details');
    filtres?.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && filtres.open) {
            filtres.open = false;
            filtres.querySelector('summary')?.focus();
        }
    });
}

// Un retour limité à l'onglet, à la fiche choisie et aux paramètres validés par Laravel.
document.querySelector('[data-origine]')?.addEventListener('click', event => {
    const article = event.target.closest('[data-resultat]');
    if (!article || !event.target.closest('a')) return;
    try {
        const url = new URL(event.currentTarget.dataset.origine);
        const numero = article.dataset.resultat;
        if (url.searchParams.get('vue') === 'carte' || url.searchParams.has('ecole')) url.searchParams.set('ecole', numero);
        else url.hash = 'site-' + numero;
        sessionStorage.setItem('nt-retour', JSON.stringify({numero, url:url.href, date:Date.now()}));
    } catch { /* La navigation normale reste disponible. */ }
});
