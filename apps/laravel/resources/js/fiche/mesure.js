import { etape } from '../parcours/mesurer.js';

const fiche = document.querySelector('[data-fiche]');
const rubriques = new Set(['cours', 'frais', 'inscriptions', 'classes', 'photos', 'lieu', 'sites']);
const contacts = new Set(['telephone', 'whatsapp', 'question', 'itineraire', 'site_web', 'facebook']);

/** Un geste compté sans dire qui l’a fait. L’école qui relit son aperçu ne compte pas comme une famille. */
export function mesurer(evenement, cible) {
    if (!fiche || 'apercu' in fiche.dataset || !window.fetch) return;
    etape({ rubrique: 'rubrique', clic_contact: 'contact', partage_fiche: 'partage' }[evenement]);
    const corps = new URLSearchParams({ evenement, numero: fiche.dataset.fiche });
    if (cible) corps.set('cible', cible);
    fetch('/mesure', {
        method: 'POST', body: corps, keepalive: true, credentials: 'omit', referrerPolicy: 'no-referrer',
    }).catch(() => {});
}

for (const lien of document.querySelectorAll('[data-mesure-contact]')) {
    const cible = lien.dataset.mesureContact;
    if (contacts.has(cible)) lien.addEventListener('click', () => mesurer('clic_contact', cible));
}

// Seul un appui sur le sommaire exprime un choix, le défilement ne déclenche rien.
for (const lien of document.querySelectorAll('.sections a[href^="#"]')) {
    const cible = lien.hash.slice(1);
    if (rubriques.has(cible)) lien.addEventListener('click', () => mesurer('rubrique', cible));
}
