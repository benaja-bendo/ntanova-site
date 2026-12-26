// Après un refus, la page s'ouvre sur le champ en cause. Safari sur iPhone ignore « autofocus » : le message restait sous l'écran.
export const viser = (page, hauteur) => {
    const erreur = [...page.querySelectorAll('main .erreur[role="alert"]')].find((e) => e.getClientRects().length > 0);
    if (!erreur) return;
    const { top, bottom } = erreur.getBoundingClientRect();
    // La barre du bas cache la fin de l'écran, et le champ se lit au-dessus de son message.
    if (top < 120 || bottom > hauteur - 100) erreur.scrollIntoView({ block: 'center' });
    if (erreur.hasAttribute('tabindex') && (!page.activeElement || page.activeElement === page.body)) erreur.focus({ preventScroll: true });
};
if (globalThis.window) window.addEventListener('load', () => setTimeout(() => viser(document, window.innerHeight)));
