import { ouvrirEnGrand } from '../commun/visionneuse';

// La visionneuse commune ouvre, ferme et suit le bouton retour. Ici : les photos du campus l’une après l’autre.
const dialogue = document.querySelector('.visionneuse');
if (dialogue?.showModal) {
    ouvrirEnGrand(document);
    const trouver = (motif) => dialogue.querySelector(motif);
    const image = trouver('img');
    const absente = trouver('[role=status]');
    const campus = [...document.querySelectorAll('.photo-couverture [data-photo], .galerie [data-photo]')];
    let suite = [];
    let rang = 0;
    let depart;

    const vignettes = campus.map((photo, i) => {
        const bouton = document.createElement('button');
        bouton.type = 'button';
        bouton.ariaLabel = 'Photo ' + (i + 1);
        bouton.addEventListener('click', () => montrer(i));
        return bouton;
    });
    trouver('[data-vignettes]').append(...vignettes);

    function montrer(i) {
        rang = (i + suite.length) % suite.length;
        const photo = suite[rang];
        const plusieurs = suite.length > 1;
        absente.hidden = true;
        image.hidden = false;
        if (image.getAttribute('src') !== photo.href) image.src = photo.href;
        image.alt = photo.querySelector('img')?.alt || photo.textContent.trim();
        trouver('[data-legende]').textContent = photo.dataset.legende || photo.textContent.trim();
        trouver('[data-rang]').textContent = plusieurs ? rang + 1 + ' / ' + suite.length : '';
        trouver('.pages').hidden = !plusieurs;
        if (!plusieurs) return;
        vignettes.forEach((bouton, n) => {
            // Les petites images ne partent qu’à la première ouverture.
            if (!bouton.firstChild) bouton.append(Object.assign(new Image(72, 48), { src: campus[n].dataset.vignette, alt: '' }));
            bouton.toggleAttribute('aria-current', false);
            if (n === rang) bouton.setAttribute('aria-current', 'true');
        });
        vignettes[rang].scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }

    document.addEventListener('click', (event) => {
        const photo = event.target.closest('[data-photo]');
        if (!photo || !dialogue.open) return;
        depart = photo;
        suite = campus.includes(photo) ? campus : [photo];
        montrer(suite.indexOf(photo));
        trouver('form button').focus();
    });
    for (const bouton of dialogue.querySelectorAll('[data-pas]')) bouton.addEventListener('click', () => montrer(rang + Number(bouton.dataset.pas)));
    dialogue.addEventListener('keydown', (event) => {
        const pas = { ArrowLeft: -1, ArrowRight: 1 }[event.key];
        if (pas && suite.length > 1) montrer(rang + pas);
    });
    // Un glissement franc et horizontal change de photo ; pincer pour agrandir reste au navigateur.
    let toucher;
    trouver('.scene').addEventListener('touchstart', (event) => { toucher = event.touches.length === 1 ? event.touches[0] : null; }, { passive: true });
    trouver('.scene').addEventListener('touchend', (event) => {
        const fin = event.changedTouches[0];
        if (!toucher || suite.length < 2 || window.visualViewport?.scale > 1) return;
        const x = fin.clientX - toucher.clientX;
        if (Math.abs(x) > 45 && Math.abs(x) > 2 * Math.abs(fin.clientY - toucher.clientY)) montrer(rang + (x < 0 ? 1 : -1));
    }, { passive: true });
    // Retirée depuis l’ouverture de la page : on le dit, sans image cassée.
    image.addEventListener('error', () => { image.hidden = true; absente.hidden = false; });
    dialogue.addEventListener('click', (event) => { if (event.target === dialogue) dialogue.close(); });
    dialogue.addEventListener('close', () => depart?.focus({ preventScroll: true }));
}
