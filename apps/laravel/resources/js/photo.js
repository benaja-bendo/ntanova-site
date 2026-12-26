// Un fichier refusé se dit dès qu'il est choisi, avant l'envoi : rien de ce qui est écrit ne se perd.
const champ = document.querySelector('input[data-octets]');
if (champ) {
    const refus = document.getElementById(champ.getAttribute('aria-describedby'));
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
        const apercu = document.querySelector('[data-apercu-fichier]');
        if (!apercu) return;
        apercu.hidden = !photo || !!message;
        if (photo && !message) apercu.querySelector('img').src = URL.createObjectURL(photo);
    });
}
