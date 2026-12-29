// Un appel à moitié fait survit à un détour par une autre page. Seuls l'inscription et le choix sont gardés, dans cet onglet :
// jamais un nom, et rien au-delà du jour, du cours ou de la connexion.
const PREFIXE = 'appel:';
const lire = (cle) => {
    try { return JSON.parse(sessionStorage.getItem(cle)) ?? {}; } catch { return {}; }
};

/** Sur chaque page privée : les notes d'un autre jour ou d'une autre connexion s'effacent. Sans « ici », toutes. */
export const menage = (ici) => {
    try {
        const cles = Array.from({ length: sessionStorage.length }, (_, rang) => sessionStorage.key(rang)).filter((cle) => cle.startsWith(PREFIXE));
        for (const cle of cles) {
            const note = lire(cle);
            if (!ici || note.jour !== ici.jour || note.seance !== ici.seance) sessionStorage.removeItem(cle);
        }
    } catch { /* Mémoire refusée par le navigateur : l'appel marche sans elle. */ }
};
export const garder = (cours, { seance, jour }, choix) => {
    try {
        if (Object.keys(choix).length) sessionStorage.setItem(PREFIXE + cours, JSON.stringify({ seance, jour, choix }));
        else sessionStorage.removeItem(PREFIXE + cours);
    } catch { /* De même. */ }
};
export const rendre = (cours) => lire(PREFIXE + cours).choix ?? {};

export const direRestent = (nombre) => (nombre ? `${nombre} ${nombre > 1 ? 'élèves restent' : 'élève reste'} à pointer.` : 'Tous les choix sont faits. Enregistrez l’appel.');

const sortie = document.querySelector('.sortie-espace');
if (sortie) {
    const ici = { seance: sortie.dataset.seance, jour: sortie.dataset.jour };
    menage(ici);
    document.querySelectorAll('.sortie-espace').forEach((formulaire) => formulaire.addEventListener('submit', () => menage(null)));

    const formulaire = document.querySelector('[data-appel]');
    if (formulaire) {
        const cours = formulaire.dataset.appel;
        const restent = formulaire.querySelector('[data-restent]');
        const boutons = [...formulaire.elements].filter((champ) => champ.type === 'radio');
        const suivre = () => {
            const choisis = boutons.filter((bouton) => bouton.checked);
            // Un élève enregistré n'a plus de bouton : son choix sort de la note tout seul.
            garder(cours, ici, Object.fromEntries(choisis.map((bouton) => [bouton.name, bouton.value])));
            restent.textContent = direRestent(boutons.length / 2 - choisis.length + Number(restent.dataset.restent));
        };
        const gardes = rendre(cours);
        // Un choix rendu par le serveur après un refus passe avant la note.
        const rendus = new Set(boutons.filter((bouton) => bouton.checked).map((bouton) => bouton.name));
        for (const bouton of boutons) if (!rendus.has(bouton.name) && gardes[bouton.name] === bouton.value) bouton.checked = true;
        suivre();
        formulaire.ownerDocument.addEventListener('change', (evenement) => { if (evenement.target.form === formulaire) suivre(); });
    }
}
