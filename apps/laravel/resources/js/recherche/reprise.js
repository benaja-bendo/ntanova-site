// Au retour, deux règles selon la page.
// L’accueil ne montre aucun résultat : relu, il vide ses deux champs. La recherche envoyée se note donc dans l’entrée
// d’historique de cette page : ni adresse, ni cookie, ni stockage du site. Un nouvel onglet ou une autre page n’en voient rien.
// Une page de résultats montre une recherche précise : ses champs et ses filtres restent ceux que Laravel y écrit. Y remettre
// la recherche suivante la cacherait derrière le résumé, et le prochain filtre l’enverrait.
const CLE = 'recherche';

for (const form of document.querySelectorAll('form[data-recherche]')) {
    if (form.dataset.recherche !== 'resultats') garderLaSaisie(form);
    // Une adresse facile à transmettre : rien de vide, et les choix cochés d’un même filtre réunis.
    form.addEventListener('formdata', ({ formData }) => {
        for (const cle of new Set(formData.keys())) {
            const valeurs = formData.getAll(cle).filter((valeur) => typeof valeur === 'string' && valeur.trim());
            formData.delete(cle);
            if (valeurs.length) formData.set(cle, valeurs.join(','));
        }
    });
}

function garderLaSaisie(form) {
    const champs = [...form.querySelectorAll('input[type=search]')];
    const notee = window.history.state?.[CLE];
    if (notee) {
        for (const champ of champs) {
            if (!champ.value && typeof notee[champ.name] === 'string') champ.value = notee[champ.name];
        }
    }
    form.addEventListener('submit', () => {
        const valeurs = Object.fromEntries(champs.map((champ) => [champ.name, champ.value.trim()]));
        window.history.replaceState({ ...window.history.state, [CLE]: valeurs }, '');
    });
}
