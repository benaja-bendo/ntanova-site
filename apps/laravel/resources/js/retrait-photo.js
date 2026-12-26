// Juste au-dessus du bouton, la photo qui va partir : la même image et le même nom que la carte choisie.
export const redire = (formulaire) => {
    const rappel = formulaire.querySelector('[data-photo-choisie]');
    const montrer = () => {
        const carte = formulaire.querySelector('input[name=cible]:checked')?.closest('.choix-photo');
        rappel.hidden = !carte;
        if (!carte) return;
        const image = carte.querySelector('img');
        const nom = rappel.querySelector('strong');
        nom.textContent = carte.querySelector('.nom-photo').textContent.trim().replace(/\s*\n\s*/g, ' · ');
        rappel.querySelector('img')?.remove();
        if (image) rappel.prepend(image.cloneNode());
    };
    formulaire.addEventListener('change', montrer);
    montrer();
};
document.querySelectorAll('[data-retrait-photo]').forEach(redire);
