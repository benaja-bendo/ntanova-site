// Les réponses tirées de la page de l'école : un appui les pose dans la saisie, rien ne part seul.
document.addEventListener('click', (evenement) => {
    const bouton = evenement.target.closest?.('button[data-inserer]');
    if (!bouton) return;
    const champ = bouton.form.querySelector('textarea');
    const ajout = bouton.dataset.inserer;
    const texte = champ.value.trim() ? `${champ.value.trimEnd()}\n${ajout}` : ajout;
    if (texte.length > champ.maxLength) return;
    champ.value = texte;
    champ.dispatchEvent(new Event('input', { bubbles: true }));
    champ.focus();
});

// Quand plusieurs questions attendent, seules les réponses de la question choisie se montrent.
document.addEventListener('change', (evenement) => {
    const choix = evenement.target.closest?.('select[name="question"]');
    if (!choix) return;
    for (const groupe of choix.form.querySelectorAll('[data-pour]')) groupe.hidden = groupe.dataset.pour !== choix.value;
});
