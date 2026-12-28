import { noterOrigine } from './origine';

// Une école ouverte depuis le volet « sans point », refermé au retour : la page s’ouvre sur sa ligne, pas à l’ancienne hauteur.
if (history.scrollRestoration === 'manual') document.getElementById(location.hash.slice(1))?.scrollIntoView();

// Le retour depuis une fiche : les paramètres validés par Laravel, la vue, la page et l’école choisie.
document.addEventListener('click', (event) => {
    const lien = event.target.closest('[data-resultat] a[href]');
    // Un nouvel onglet n’est pas un aller-retour.
    if (!lien || event.metaKey || event.ctrlKey || event.shiftKey) return;
    const ligne = lien.closest('[data-resultat]');
    const numero = ligne.dataset.resultat;
    const origine = ligne.closest('[data-origine]')?.dataset.origine;
    if (!origine) return noterOrigine(numero, null);
    const url = new URL(origine);
    // « Situer » et « Voir dans la liste » restent dans l’annuaire.
    if (lien.pathname === url.pathname) return;
    // Une école de la carte, du volet ou du classement par distance peut être à une autre page de la liste.
    if (ligne.dataset.page > 1) url.searchParams.set('page', ligne.dataset.page);
    else if (ligne.dataset.page) url.searchParams.delete('page');
    const enCarte = url.searchParams.get('vue') === 'carte' || (url.searchParams.has('ecole') && url.searchParams.get('vue') !== 'liste');
    // Sans point, l’école se retrouve sur sa ligne : la carte n’a rien à montrer d’elle.
    url.hash = enCarte && !('sansPoint' in ligne.dataset) ? 'carte' : 'site-' + numero;
    if (enCarte) {
        url.searchParams.set('vue', 'carte');
        url.searchParams.set('ecole', numero);
        // « Précédent » mène au même endroit que le lien de la fiche.
        history.replaceState(history.state, '', url);
        history.scrollRestoration = ligne.closest('[data-hors-carte]') ? 'manual' : 'auto';
    } else {
        for (const cle of ['ecole', 'vue']) url.searchParams.delete(cle);
    }
    noterOrigine(numero, url.href);
});
