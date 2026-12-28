// Lire son mot de passe avant de l'envoyer : utile au doigt, sur un petit clavier. Sans ce script, le champ reste ordinaire.
for (const champ of document.querySelectorAll('.acces input[type=password]')) {
    const cadre = document.createElement('span');
    const bouton = document.createElement('button');
    const cible = champ.name === 'password_confirmation' ? 'la confirmation du mot de passe' : 'le mot de passe';
    if (champ.id) bouton.setAttribute('aria-controls', champ.id);
    const montrer = (visible) => {
        champ.type = visible ? 'text' : 'password';
        bouton.textContent = visible ? 'Cacher' : 'Afficher';
        bouton.setAttribute('aria-label', bouton.textContent + ' ' + cible);
    };
    cadre.className = 'acces-secret';
    bouton.type = 'button';
    champ.before(cadre);
    cadre.append(champ, bouton);
    if (champ.autofocus) champ.focus();
    montrer(false);
    bouton.addEventListener('click', () => montrer(champ.type === 'password'));
    // Le navigateur n'enregistre qu'un champ resté « mot de passe ».
    window.addEventListener('pagehide', () => montrer(false));
    champ.form?.addEventListener('submit', () => montrer(false));
}
