// Icône œil / œil barré sur les champs mot de passe. Sans ce script, le champ reste ordinaire.
const SVG_NS = 'http://www.w3.org/2000/svg';

const creerIcone = (visible) => {
    const svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('width', '20');
    svg.setAttribute('height', '20');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.8');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    svg.setAttribute('focusable', 'false');

    const chemins = visible
        ? [
            'M10.73 5.08A10.43 10.43 0 0 1 12 5c6.4 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68',
            'M6.61 6.61A13.53 13.53 0 0 0 2 12s3.6 7 10 7a9.74 9.74 0 0 0 5.39-1.61',
            'M9.88 9.88a3 3 0 1 0 4.24 4.24',
            'M2 2l20 20',
        ]
        : ['M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z'];

    for (const d of chemins) {
        const path = document.createElementNS(SVG_NS, 'path');
        path.setAttribute('d', d);
        svg.append(path);
    }

    if (!visible) {
        const circle = document.createElementNS(SVG_NS, 'circle');
        circle.setAttribute('cx', '12');
        circle.setAttribute('cy', '12');
        circle.setAttribute('r', '3');
        svg.append(circle);
    }

    return svg;
};

for (const champ of document.querySelectorAll('.acces input[type=password]')) {
    const cadre = document.createElement('span');
    const bouton = document.createElement('button');
    const cible = champ.name === 'password_confirmation' ? 'la confirmation du mot de passe' : 'le mot de passe';
    if (champ.id) bouton.setAttribute('aria-controls', champ.id);

    const montrer = (visible) => {
        champ.type = visible ? 'text' : 'password';
        const libelle = (visible ? 'Masquer ' : 'Afficher ') + cible;
        bouton.setAttribute('aria-label', libelle);
        bouton.setAttribute('aria-pressed', visible ? 'true' : 'false');
        bouton.title = visible ? 'Masquer' : 'Afficher';
        bouton.replaceChildren(creerIcone(visible));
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
