const ouvrir = document.querySelector('[aria-controls="idee"]');
const idee = document.querySelector('#idee');
const pistes = [
    ['Réparer une machine', 'Mécanique et maintenance', 'mecanique-maintenance'],
    ['Soigner et accompagner', 'Santé', 'sante'],
    ['Imaginer et construire', 'Bâtiment et travaux publics', 'btp'],
    ['Travailler avec les langues', 'Lettres et langues', 'lettres-langues'],
    ['Organiser des comptes', 'Comptabilité et finance', 'comptabilite-finance'],
    ['Résoudre des problèmes sur ordinateur', 'Informatique', 'informatique'],
];
let derniere;
function proposer() {
    const autres = pistes.filter(piste => piste !== derniere);
    derniere = autres[Math.floor(Math.random() * autres.length)];
    const [question, titre, domaine] = derniere;
    idee.hidden = false;
    ouvrir.setAttribute('aria-expanded', 'true');
    idee.querySelector('strong').textContent = question + ' ?';
    const lien = idee.querySelector('a');
    lien.href = '/ecoles/?domaine=' + encodeURIComponent(domaine);
    lien.textContent = 'Explorer · ' + titre;
}
function fermer() {
    idee.hidden = true;
    ouvrir.setAttribute('aria-expanded', 'false');
    ouvrir.focus();
}
ouvrir.hidden = false;
ouvrir.addEventListener('click', () => idee.hidden ? proposer() : fermer());
idee.querySelector('button').addEventListener('click', proposer);
idee.querySelector('button:last-child').addEventListener('click', fermer);
idee.closest('section').addEventListener('keydown', event => {
    if (event.key === 'Escape' && !idee.hidden) fermer();
});

// Le formulaire GET et les listes natives restent utilisables si ce module ne démarre pas.
for (const champ of document.querySelectorAll('.ouverture input[type="search"]')) {
    const etiquette = champ.closest('label');
    const groupe = document.createElement('div');
    groupe.className = 'saisie';
    const liste = document.createElement('div');
    liste.id = 'suggestions-' + champ.id;
    liste.setAttribute('role', 'listbox');
    liste.setAttribute('aria-label', etiquette.textContent.trim());
    liste.hidden = true;
    const annonce = document.createElement('div');
    annonce.className = 'hors-ecran';
    annonce.setAttribute('role', 'status');
    etiquette.before(groupe);
    groupe.append(etiquette, liste, annonce);
    champ.removeAttribute('list');
    champ.setAttribute('role', 'combobox');
    champ.setAttribute('aria-autocomplete', 'list');
    champ.setAttribute('aria-controls', liste.id);
    champ.setAttribute('aria-expanded', 'false');
    champ.enterKeyHint = 'search';

    let attente, requete, index = -1;
    function masquer() {
        clearTimeout(attente);
        requete?.abort();
        liste.hidden = true;
        index = -1;
        champ.setAttribute('aria-expanded', 'false');
        champ.removeAttribute('aria-activedescendant');
        annonce.textContent = '';
        annonce.className = 'hors-ecran';
    }
    function choisir(option) {
        champ.value = option.dataset.valeur;
        champ.focus({ preventScroll: true });
        champ.scrollLeft = 0;
        masquer();
    }
    function parcourir(sens) {
        const options = [...liste.children];
        if (!options.length || liste.hidden) return;
        index = index < 0 && sens < 0 ? options.length - 1 : (index + sens + options.length) % options.length;
        options.forEach((element, i) => element.setAttribute('aria-selected', String(i === index)));
        champ.setAttribute('aria-activedescendant', options[index].id);
        options[index].scrollIntoView({ block: 'nearest' });
    }
    function afficher(choix, sens) {
        liste.replaceChildren();
        for (const { valeur, detail } of choix) {
            const option = document.createElement('div');
            option.id = liste.id + '-' + liste.childElementCount;
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', 'false');
            option.dataset.valeur = valeur;
            const titre = document.createElement('strong');
            titre.textContent = valeur;
            const nature = document.createElement('small');
            nature.textContent = detail;
            option.append(titre, nature);
            option.addEventListener('click', () => choisir(option));
            liste.append(option);
        }
        if (!choix.length) {
            if (champ.value.trim().length > 1) {
                annonce.className = 'aucune-suggestion';
                annonce.textContent = 'Aucune suggestion. Vous pouvez chercher avec vos mots.';
            }
            return;
        }
        liste.hidden = false;
        liste.scrollTop = 0;
        champ.setAttribute('aria-expanded', 'true');
        annonce.textContent = choix.length === 1 ? 'Une suggestion.' : choix.length + ' suggestions.';
        if (sens) parcourir(sens);
    }
    async function chercher(sens = 0) {
        masquer();
        const controle = new AbortController();
        requete = controle;
        try {
            const params = new URLSearchParams({ champ: champ.name, terme: champ.value.trim() });
            const reponse = await fetch('/suggestions.json?' + params, { signal: controle.signal, cache: 'no-store' });
            if (!reponse.ok) return;
            const propositions = await reponse.json();
            if (!controle.signal.aborted && document.activeElement === champ) afficher(propositions, sens);
        } catch { /* La saisie libre reste possible même hors connexion. */ }
    }
    champ.addEventListener('focus', () => chercher());
    champ.addEventListener('input', () => {
        masquer();
        attente = setTimeout(chercher, 170);
    });
    champ.addEventListener('keydown', event => {
        if (event.isComposing) return;
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const sens = event.key === 'ArrowDown' ? 1 : -1;
            if (liste.hidden) chercher(sens);
            else parcourir(sens);
        } else if (event.key === 'Enter' && index >= 0) {
            event.preventDefault();
            choisir(liste.children[index]);
        } else if (event.key === 'Escape' && (!liste.hidden || annonce.textContent)) {
            event.preventDefault();
            masquer();
        }
    });
    liste.addEventListener('mousedown', event => event.preventDefault());
    champ.addEventListener('blur', masquer);
    champ.form.addEventListener('submit', masquer);
    window.addEventListener('pagehide', masquer);
}
