// « Copier ces questions » : pour les coller dans un message, ou les garder le temps d’un appel.
const bouton = document.querySelector('[data-copier]');
const source = bouton && document.getElementById(bouton.dataset.copier);
if (source && navigator.clipboard) {
    bouton.hidden = false;
    bouton.addEventListener('click', async () => {
        const message = bouton.parentElement.querySelector('[role=status]');
        try {
            await navigator.clipboard.writeText([...source.children].map((li) => '• ' + li.innerText).join('\n'));
            message.textContent = 'Questions copiées.';
        } catch {
            window.getSelection()?.selectAllChildren(source);
            message.textContent = 'Copiez le texte sélectionné.';
        }
    });
}
