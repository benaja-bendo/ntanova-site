// Une seule copie par démarche et par fiche, limitée à l'onglet.
// Le formulaire et son reçu fonctionnent aussi si ce stockage est désactivé.
const prefixe = 'ntanova:demande:';
const duree = 24 * 60 * 60 * 1000;

function oublier(cle) {
    try { sessionStorage.removeItem(cle); } catch { /* Stockage désactivé. */ }
}

function lire(cle) {
    try {
        const copie = JSON.parse(sessionStorage.getItem(cle));
        if (copie?.fin > Date.now() && copie.fin <= Date.now() + duree && Array.isArray(copie.champs)) return copie;
    } catch { /* Ignorer un brouillon inutilisable. */ }
    oublier(cle);
    return null;
}

function purger() {
    try {
        Object.keys(sessionStorage).filter((cle) => cle.startsWith(prefixe)).forEach(lire);
    } catch { /* Stockage désactivé. */ }
}

function ajusterCoordonnee(formulaire) {
    const bloc = formulaire.querySelector('[data-coordonnee]');
    const champ = bloc.querySelector('input');
    const canal = formulaire.querySelector('[name="reponse"]:checked')?.value;
    const demander = canal === 'whatsapp' || canal === 'email';
    bloc.hidden = !demander;
    champ.required = demander;
    champ.disabled = !demander;
    if (!demander) champ.value = '';
    champ.type = canal === 'whatsapp' ? 'tel' : 'email';
    champ.autocomplete = champ.type;
    bloc.querySelector('label').textContent = canal === 'whatsapp' ? 'Votre numéro WhatsApp' : 'Votre adresse e-mail';
}

function preparer(formulaire) {
    const cle = formulaire.dataset.brouillon;
    const etat = formulaire.querySelector('[data-etat-brouillon]');
    const invitation = formulaire.querySelector('[data-reprendre]');
    const abandon = formulaire.querySelector('[data-abandonner]');
    const bouton = formulaire.querySelector('[type="submit"]');
    const champs = [...formulaire.elements].filter((champ) =>
        champ.name && champ.type !== 'hidden' && champ.name !== 'siteWeb');
    const { envoi, revision } = formulaire.elements;
    let dejaParti = false;
    let minuterie;

    function effacer() {
        clearTimeout(minuterie);
        oublier(cle);
        invitation.hidden = true;
        abandon.hidden = true;
        etat.textContent = '';
    }

    function memoriser() {
        const valeurs = champs.filter((champ) =>
            !champ.disabled && champ.value && (!['checkbox', 'radio'].includes(champ.type) || champ.checked)
        ).map((champ) => [champ.name, champ.value]);
        invitation.hidden = true;
        abandon.hidden = false;
        try {
            sessionStorage.setItem(cle, JSON.stringify({
                champs: valeurs, fin: Date.now() + duree,
                envoi: envoi.value, revision: revision.value, dejaParti,
            }));
            clearTimeout(minuterie);
            minuterie = setTimeout(effacer, duree);
            etat.textContent = 'Brouillon dans cet onglet pendant 24 h au plus. Effacez-le si vous partagez cet appareil.';
        } catch {
            oublier(cle);
            etat.textContent = 'Le brouillon ne peut pas être conservé sur cet appareil.';
        }
    }

    function remplir(valeurs) {
        champs.forEach((champ) => {
            if (champ.type === 'checkbox' || champ.type === 'radio') {
                champ.checked = valeurs.some(([nom, valeur]) => nom === champ.name && valeur === champ.value);
            } else {
                champ.value = valeurs.find(([nom]) => nom === champ.name)?.[1] ?? '';
            }
        });
        ajusterCoordonnee(formulaire);
    }

    ajusterCoordonnee(formulaire);
    if (!formulaire.querySelector('[data-erreurs]') && lire(cle)) invitation.hidden = false;
    formulaire.querySelector('[data-restaurer]').addEventListener('click', () => {
        const copie = lire(cle);
        invitation.hidden = true;
        if (!copie) {
            etat.textContent = 'Ce brouillon a expiré.';
            return;
        }
        remplir(copie.champs);
        envoi.value = copie.envoi;
        revision.value = copie.revision;
        dejaParti = copie.dejaParti;
        abandon.hidden = false;
        clearTimeout(minuterie);
        minuterie = setTimeout(effacer, copie.fin - Date.now());
        etat.textContent = 'Brouillon repris. Vérifiez le texte avant l’envoi.';
        champs[0].focus();
    });
    formulaire.querySelector('[data-effacer]').addEventListener('click', () => {
        effacer();
        champs[0].focus();
    });
    abandon.addEventListener('click', () => {
        remplir([]);
        effacer();
        champs[0].focus();
    });

    formulaire.addEventListener('input', (event) => {
        if (!champs.includes(event.target)) return;
        if (event.target.name === 'reponse') ajusterCoordonnee(formulaire);
        if (dejaParti) {
            revision.value = String(Number(revision.value) + 1);
            dejaParti = false;
        }
        memoriser();
    });
    formulaire.addEventListener('submit', (event) => {
        if (bouton.disabled) {
            event.preventDefault();
            return;
        }
        bouton.disabled = true;
        dejaParti = true;
        memoriser();
        etat.textContent = 'Envoi en cours…';
    });
    window.addEventListener('pageshow', () => {
        bouton.disabled = false;
        ajusterCoordonnee(formulaire);
        if (dejaParti) etat.textContent = 'Si vous avez déjà reçu une référence, votre demande a été enregistrée.';
    });
}

purger();
document.querySelectorAll('[data-formulaire-public]').forEach(preparer);
document.querySelectorAll('[data-recu]').forEach((recu) => oublier(recu.dataset.recu));
