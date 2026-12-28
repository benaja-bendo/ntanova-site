const fiche = document.querySelector('[data-fiche]');

/** Un geste compté sans dire qui l’a fait. L’école qui relit son aperçu ne compte pas comme une famille. */
export function mesurer(evenement) {
    if (!fiche || 'apercu' in fiche.dataset) return;
    const corps = new URLSearchParams({ evenement, numero: fiche.dataset.fiche });
    if (window.fetch) {
        fetch('/mesure', { method: 'POST', body: corps, keepalive: true, credentials: 'omit' }).catch(() => {});
    } else if (navigator.sendBeacon) {
        navigator.sendBeacon('/mesure', corps);
    }
}

for (const lien of document.querySelectorAll('[data-mesure-contact]')) {
    lien.addEventListener('click', () => mesurer('clic_contact'));
}
