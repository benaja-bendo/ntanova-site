/**
 * Quand le script de la carte n'arrive pas, la page le dit au lieu d'attendre toujours.
 * `load` attend les scripts de la page, arrivés ou refusés : une connexion lente ne déclenche donc rien trop tôt.
 */
export function guetterLaCarte(bloc, page = window) {
    const cadre = bloc?.querySelector('[data-fond]')?.parentElement;
    if (!cadre) return;
    const constater = () => {
        if ('lancee' in bloc.dataset) return;
        cadre.hidden = true;
        bloc.dataset.sansCarte = '';
        bloc.querySelector('[data-info]').textContent = 'La carte n’a pas pu s’ouvrir. La liste, plus bas, est complète.';
    };
    if (page.document.readyState === 'complete') constater();
    else page.addEventListener('load', constater, { once: true });
}
