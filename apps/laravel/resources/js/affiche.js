// La politique de sécurité interdit les scripts dans la page : le bouton vit ici, caché tant qu'il n'agit pas.
const bouton = document.querySelector('[data-imprimer]');
if (bouton) {
    bouton.hidden = false;
    bouton.addEventListener('click', () => window.print());
}
