// La recherche publique, un module par geste. Sans eux, les formulaires, la pagination et les liens suffisent.
// « reprise » passe en premier : l’accueil lit ensuite les champs déjà remplis.
import './recherche/reprise';
import './recherche/suggestions';
import './recherche/barre';
import './recherche/filtres';
import './recherche/retour';
import { guetterLaCarte } from './carte/absente';

guetterLaCarte(document.querySelector('[data-exploration]'));
