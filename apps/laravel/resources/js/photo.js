import { reduire } from './commun/reduire-photo.js';

// Un fichier refusé se dit dès qu'il est choisi, avant l'envoi : rien de ce qui est écrit ne se perd.
const champ = document.querySelector('input[data-octets]');
if (champ) {
    const refus = document.getElementById(champ.getAttribute('aria-describedby'));
    // Le formulaire part avec ce que contient le champ : réduit si c'est prêt, sinon la photo choisie.
    const alleger = async (photo) => {
        const reduite = await reduire(photo);
        if (reduite === photo || champ.files[0] !== photo) return;
        try {
            const choix = new DataTransfer();
            choix.items.add(reduite);
            champ.files = choix.files;
        } catch { /* Un ancien navigateur ne sait pas remplacer le fichier : la photo choisie part. */ }
    };
    champ.addEventListener('change', () => {
        const [photo] = champ.files;
        const { format, poids, octets } = champ.dataset;
        let message = '';
        // Un type que le navigateur ne reconnaît pas se vérifie au serveur.
        if (photo?.type && !champ.accept.split(',').includes(photo.type)) message = format;
        else if (photo?.size > Number(octets)) message = poids;
        champ.setCustomValidity(message);
        refus.textContent = message;
        refus.hidden = !message;
        if (photo && !message) alleger(photo);
        const apercu = document.querySelector('[data-apercu-fichier]');
        if (!apercu) return;
        apercu.hidden = !photo || !!message;
        if (photo && !message) apercu.querySelector('img').src = URL.createObjectURL(photo);
    });
}
