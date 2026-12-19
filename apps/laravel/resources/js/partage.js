const bouton = document.querySelector('[data-copier]');
const champ = document.querySelector('#lien-partage');
if (bouton && champ && navigator.clipboard) {
    bouton.hidden = false;
    bouton.addEventListener('click', async () => {
        const message = bouton.parentElement.querySelector('[role=status]');
        try {
            await navigator.clipboard.writeText(champ.value);
            message.textContent = 'Lien copié.';
        } catch {
            champ.select();
            message.textContent = 'Copiez le lien sélectionné.';
        }
    });
}
