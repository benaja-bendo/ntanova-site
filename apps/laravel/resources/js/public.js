import './formulaires';

const menu = document.querySelector('.menu');
if (menu) {
    document.addEventListener('keydown', (event) => {
        if (menu.open && event.key === 'Escape') {
            menu.open = false;
            menu.querySelector('summary').focus();
        }
    });
    for (const type of ['click', 'focusin']) {
        document.addEventListener(type, (event) => {
            if (menu.open && !menu.contains(event.target)) menu.open = false;
        });
    }
}
window.addEventListener('pageshow', (event) => {
    // Une page restaurée telle quelle peut contenir un contact retiré dans l’intervalle.
    if (!event.persisted) return;
    document.documentElement.dataset.quitter = '';
    window.location.reload();
});
