// Un envoi arrêté par un champ obligatoire se dit près du bouton, et mène au champ. Safari sur iPhone n'affiche rien quand ce champ est hors de l'écran.
// Sans ce script, le navigateur garde sa propre bulle et le serveur refuse avec sa phrase.
const texte = (noeud) => noeud?.textContent.replace(/\s+/g, ' ').trim() ?? '';
/** L'étiquette entoure souvent son champ : ni les options d'une liste, ni un texte déjà écrit n'en font partie. */
const etiquette = (champ) => {
    const copie = champ.labels?.[0]?.cloneNode(true);
    copie?.querySelectorAll('select, textarea').forEach((contenu) => contenu.remove());
    return texte(copie);
};
/** Le nom du champ tel qu'il se lit à l'écran : son étiquette, ou la question d'un groupe de choix. */
const nom = (champ) => (champ.type === 'radio' && texte(champ.closest('fieldset')?.querySelector('legend')))
    || etiquette(champ) || champ.getAttribute('aria-label') || 'ce champ';
const VERBES = { choisir: ['Choisissez', 'Choisis'], cocher: ['Cochez', 'Coche'], remplir: ['Remplissez', 'Remplis'], corriger: ['Corrigez', 'Corrige'] };
const geste = (champ) => {
    if (champ.type === 'radio' || champ.options) return 'choisir';
    if (champ.type === 'checkbox') return 'cocher';
    return champ.validity.valueMissing ? 'remplir' : 'corriger';
};
/** L'administration tutoie, et sa page le dit ; partout ailleurs, on vouvoie. */
const verbe = (champ) => VERBES[geste(champ)][champ.ownerDocument.body.hasAttribute('data-tutoie') ? 1 : 0];
const mener = (champ) => {
    for (let bloc = champ.closest('details'); bloc; bloc = bloc.parentElement?.closest('details')) bloc.open = true;
    champ.scrollIntoView({ block: 'center' });
    champ.focus({ preventScroll: true });
};

export function direLesManques(page) {
    const messages = new WeakMap();
    let bouton, arretes = [];

    const ecrire = (formulaire, champs) => {
        const ancien = messages.get(formulaire);
        if (!champs.length) {
            ancien?.bloc.remove();
            messages.delete(formulaire);
            return;
        }
        const bloc = ancien?.bloc ?? page.createElement('div');
        bloc.className = 'manques';
        bloc.setAttribute('role', 'alert');
        const titre = page.createElement('p');
        titre.textContent = champs.length > 1 ? 'Il manque encore :' : 'Il manque encore une chose :';
        const liste = page.createElement('ul');
        for (const champ of champs) {
            const ligne = page.createElement('li');
            const lien = page.createElement('button');
            lien.type = 'button';
            lien.textContent = `${verbe(champ)} «\u00a0${nom(champ)}\u00a0»`;
            lien.addEventListener('click', () => mener(champ));
            ligne.append(lien);
            liste.append(ligne);
        }
        bloc.replaceChildren(titre, liste);
        messages.set(formulaire, { bloc, champs });
        return bloc;
    };

    // Le bouton touché : c'est là que l'œil se trouve. Safari ne lui donne pas le focus.
    page.addEventListener('click', (evenement) => {
        bouton = evenement.target.closest?.('button, input[type=submit]') ?? undefined;
    }, true);

    page.addEventListener('invalid', (evenement) => {
        const champ = evenement.target;
        if (!champ.form) return;
        evenement.preventDefault();
        // Le navigateur prévient champ par champ : on attend le dernier. Une microtâche partirait dès le premier.
        if (!arretes.length) setTimeout(montrer);
        // Un groupe de choix ne se dit qu'une fois.
        if (!arretes.some((autre) => autre === champ || (champ.type === 'radio' && autre.type === 'radio' && autre.name === champ.name && autre.form === champ.form))) arretes.push(champ);
    }, true);

    const montrer = () => {
        const champs = arretes;
        arretes = [];
        const formulaire = champs[0].form;
        const bloc = ecrire(formulaire, champs);
        const repere = bouton?.form === formulaire ? bouton : formulaire.querySelector('button:not([type=button])');
        (repere ?? formulaire.lastElementChild).before(bloc);
        bloc.scrollIntoView({ block: 'nearest' });
    };

    const relire = (evenement) => {
        const formulaire = evenement.target.form;
        const ancien = formulaire && messages.get(formulaire);
        if (!ancien) return;
        const reste = ancien.champs.filter((champ) => champ.isConnected && champ.willValidate && !champ.validity.valid);
        if (reste.length !== ancien.champs.length) ecrire(formulaire, reste);
    };
    page.addEventListener('input', relire);
    page.addEventListener('change', relire);
}

if (globalThis.document && globalThis.window) direLesManques(document);
