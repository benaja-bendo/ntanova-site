// « Filtres » ouvre le même bloc en panneau : le navigateur garde le focus dedans et rend la page inerte.
// Fermer sans appliquer remet les choix d’avant et rend le focus au bouton.
const bloc = document.querySelector('[data-filtres]');
const ouvrir = document.querySelector('.ouvrir-filtres');

if (bloc && ouvrir && window.HTMLDialogElement?.prototype.showModal) {
    const place = document.createComment('filtres');
    bloc.before(place);
    const panneau = document.createElement('dialog');
    panneau.className = 'filtres-dialogue';
    panneau.setAttribute('aria-labelledby', 'titre-filtres');
    place.after(panneau);
    const champs = [...bloc.querySelectorAll('input, select')];
    const lire = () => champs.map((champ) => (champ.type === 'checkbox' ? champ.checked : champ.value));
    let avant = [];

    ouvrir.setAttribute('role', 'button');
    ouvrir.setAttribute('aria-haspopup', 'dialog');
    const montrer = (event) => {
        event.preventDefault();
        avant = lire();
        panneau.append(bloc);
        panneau.showModal();
        bloc.querySelector('.filtres-fermer').focus();
    };
    ouvrir.addEventListener('click', montrer);
    ouvrir.addEventListener('keydown', (event) => event.key === ' ' && montrer(event));
    bloc.querySelector('[data-annuler]').addEventListener('click', (event) => {
        if (!panneau.open) return;
        event.preventDefault();
        panneau.close();
    });
    // Le voile autour du panneau : un appui commencé et fini dehors l’annule.
    panneau.addEventListener('pointerdown', (event) => event.target === panneau && panneau.close());
    panneau.addEventListener('close', () => {
        champs.forEach((champ, rang) => { champ[champ.type === 'checkbox' ? 'checked' : 'value'] = avant[rang]; });
        place.after(bloc);
        ouvrir.focus();
    });
}
