/**
 * Une photo en grand, puis la page là où on l'avait laissée. Le bouton retour du téléphone ferme la photo, sans quitter la page.
 */
export const ouvrirEnGrand = (page, histoire = globalThis.history, fenetre = globalThis.window) => {
    const dialogue = page.querySelector('.visionneuse');
    if (!dialogue?.showModal) return;
    let empilee = false;
    for (const lien of page.querySelectorAll('[data-photo]')) {
        lien.addEventListener('click', (evenement) => {
            if (evenement.ctrlKey || evenement.metaKey || evenement.shiftKey) return;
            evenement.preventDefault();
            const image = dialogue.querySelector('img');
            image.src = lien.href;
            image.alt = lien.querySelector('img')?.alt || lien.textContent.trim();
            dialogue.showModal();
            histoire.pushState({ photo: true }, '');
            empilee = true;
        });
    }
    // Fermée au bouton ou au clavier : l'étape ajoutée s'enlève, le retour suivant quitte bien la page.
    dialogue.addEventListener('close', () => {
        if (!empilee) return;
        empilee = false;
        histoire.back();
    });
    fenetre.addEventListener('popstate', () => {
        if (!empilee) return;
        empilee = false;
        dialogue.close();
    });
};
