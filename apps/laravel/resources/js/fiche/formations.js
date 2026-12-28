// Chercher et filtrer dans les formations déjà présentes dans la page : aucune requête, rien dans l’adresse.
const recherche = document.querySelector('.filtre-cours');
if (recherche) {
    const saisie = recherche.querySelector('input');
    const boutons = [...document.querySelectorAll('.filtre-diplomes button')];
    const suite = document.querySelector('.formations-suite');
    const bilan = document.querySelector('.filtre-bilan');
    const normaliser = (texte) => texte.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase().trim();
    const lignes = Array.from(document.querySelectorAll('[data-formation]'), (ligne) => ({ ligne, texte: normaliser(ligne.textContent) }));
    let depliee = suite.open;

    function filtrer() {
        const mots = normaliser(saisie.value).split(/\s+/).filter(Boolean);
        const diplome = boutons.find((bouton) => bouton.ariaPressed === 'true')?.dataset.diplome;
        const actif = mots.length > 0 || Boolean(diplome);
        let total = 0;
        for (const { ligne, texte } of lignes) {
            ligne.hidden = (diplome && ligne.dataset.diplome !== diplome) || !mots.every((mot) => texte.includes(mot));
            if (!ligne.hidden) total++;
        }
        // Le temps d’un filtre, toute la liste répond ; ensuite elle reprend l’état choisi.
        if (actif && !suite.classList.contains('est-filtree')) depliee = suite.open;
        suite.classList.toggle('est-filtree', actif);
        suite.open = actif || depliee;
        bilan.textContent = !actif ? '' : total === 0 ? 'Aucune formation trouvée ici. Changez de mot ou choisissez « Toutes ».' : total + (total > 1 ? ' formations' : ' formation');
    }
    recherche.hidden = false;
    saisie.addEventListener('input', filtrer);
    for (const bouton of boutons) {
        bouton.parentElement.hidden = false;
        bouton.addEventListener('click', () => {
            for (const autre of boutons) autre.ariaPressed = String(autre === bouton);
            filtrer();
        });
    }
}
