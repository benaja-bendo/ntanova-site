// Les six questions : toutes les pistes sont déjà dans la page. Ni stockage ni transmission des réponses.
function orienter(section) {
    const direct = section.querySelector('[data-direct]');
    const guider = section.querySelector('[data-guider]');
    const quiz = section.querySelector('[data-quiz]');
    const questions = quiz.querySelector('[data-questions]');
    const resultats = quiz.querySelector('[data-resultats]');
    const activites = [...quiz.querySelectorAll('[data-question]')];
    const pistes = [...quiz.querySelectorAll('[data-piste]')];
    const precedent = quiz.querySelector('[data-precedent]');
    const recommencer = quiz.querySelector('[data-recommencer]');
    const choix = [];
    let dernierGeste = -Infinity;

    const titre = () => (choix.length === activites.length ? resultats : activites[choix.length]).querySelector('h3');

    function afficher(avecFocus = true) {
        const rang = choix.length;
        const fin = rang === activites.length;
        questions.hidden = fin;
        resultats.hidden = !fin;
        precedent.hidden = rang === 0;
        recommencer.hidden = !fin;
        activites.forEach((activite, i) => { activite.hidden = i !== rang; });

        if (fin) {
            // Un domaine retenu par deux activités ne s’écrit qu’une fois.
            const vus = new Set();
            pistes.forEach((piste, i) => {
                piste.hidden = choix[i] !== 'oui';
                if (piste.hidden) return;
                piste.querySelectorAll('[data-domaine]').forEach((item) => {
                    item.hidden = vus.has(item.dataset.domaine);
                    vus.add(item.dataset.domaine);
                });
            });
            quiz.querySelector('[data-aucune]').hidden = vus.size !== 0;
        }

        if (avecFocus) titre().focus();
    }

    function montrer(questionnaire) {
        direct.hidden = questionnaire;
        quiz.hidden = !questionnaire;
        (questionnaire ? titre() : guider).focus();
    }

    // Un double appui ne répond pas à deux questions.
    quiz.addEventListener('keydown', (evenement) => {
        if (evenement.repeat && [' ', 'Enter'].includes(evenement.key)) evenement.preventDefault();
    });
    quiz.querySelectorAll('[data-choix]').forEach((bouton) => {
        bouton.addEventListener('click', () => {
            const instant = performance.now();
            if (instant - dernierGeste < 350 || choix.length === activites.length) return;
            dernierGeste = instant;
            choix.push(bouton.dataset.choix);
            afficher();
        });
    });
    precedent.addEventListener('click', () => {
        choix.pop();
        afficher();
    });
    recommencer.addEventListener('click', () => {
        choix.length = 0;
        afficher();
    });
    guider.addEventListener('click', () => montrer(true));
    quiz.querySelector('[data-fermer]').addEventListener('click', () => montrer(false));
    afficher(false);
    guider.hidden = false;
}

document.querySelectorAll('[data-orientation]').forEach(orienter);
