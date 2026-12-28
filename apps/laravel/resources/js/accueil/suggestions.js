// Le formulaire GET et les listes natives restent utilisables si ce module ne démarre pas.
const pictos = new Map([...document.querySelectorAll('template[data-picto]')].map((modele) => [modele.dataset.picto, modele.content]));

// Refermer une liste peut faire remonter la page. Pendant un appui, la fermeture attend le clic, sinon la cible
// glisse sous le doigt ou la souris et le geste est perdu.
let appui = false;
window.addEventListener('pointerdown', () => (appui = true), true);
for (const fin of ['click', 'keydown', 'pointercancel']) window.addEventListener(fin, () => (appui = false), true);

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
        // La liste des villes suit la valeur choisie, sans rouvrir les suggestions.
        champ.dispatchEvent(new Event('change', { bubbles: true }));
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
            const texte = document.createElement('span');
            texte.append(titre, nature);
            option.append(pictos.get(detail).cloneNode(true), texte, pictos.get('suite').cloneNode(true));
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
    // Refermée par Échap, la liste se rouvre d’un appui dans le champ.
    champ.addEventListener('click', () => liste.hidden && chercher());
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
    champ.addEventListener('blur', () => {
        if (!appui) return masquer();
        clearTimeout(attente);
        requete?.abort();
        window.addEventListener('click', () => setTimeout(() => document.activeElement !== champ && masquer()), { capture: true, once: true });
    });
    champ.form.addEventListener('submit', masquer);
    window.addEventListener('pagehide', masquer);
}
