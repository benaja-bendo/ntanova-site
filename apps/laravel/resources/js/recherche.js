// La recherche publique, un module par geste. Sans eux, les formulaires, la pagination et les liens suffisent.
// « reprise » passe en premier : l’accueil lit ensuite les champs déjà remplis.
import './recherche/reprise';
import './recherche/suggestions';
import './recherche/barre';
import './recherche/filtres';
import './recherche/retour';
import { guetterLaCarte } from './carte/absente';

guetterLaCarte(document.querySelector('[data-exploration]'));

// Le contenu général du panneau reste disponible sans script. À l’ouverture depuis
// une ligne, préciser le site concerné. La carte recrée ses lignes à la demande.
document.addEventListener('click', (event) => {
    const bouton = event.target.closest('button[popovertarget]');
    const detail = bouton?.popoverTargetElement?.querySelector('[data-detail-site]');
    if (!detail) return;
    const ligne = bouton.closest('.ligne-corps');
    const nom = ligne?.querySelector('h3')?.textContent.trim();
    const lieu = ligne?.querySelector('.ligne-lieu')?.textContent.trim();
    detail.hidden = !nom;
    detail.textContent = [nom, lieu, bouton.dataset.precision].filter(Boolean).join(' · ');
});
