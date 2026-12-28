import { lireOrigine } from './recherche/origine';

// Le retour vers la recherche a son propre lien, à une place gardée d’avance : le fil d’Ariane, lui, ne change jamais de
// destination. Seul dans son fichier, il n’attend ni le partage ni les photos.
const lien = document.querySelector('[data-retour]');
const origine = lien && lireOrigine(document.querySelector('[data-fiche]').dataset.fiche);
if (origine) {
    lien.href = origine;
    lien.querySelector('[data-retour-vers]').textContent = origine.searchParams.get('vue') === 'carte' ? 'à la carte' : 'aux résultats';
    lien.hidden = false;
}
