// Un envoi se voit et ne part qu'une fois ; un texte changé ne se perd pas sans question.
// Sans ce script, les formulaires marchent comme avant. Rien n'est gardé dans le navigateur.
const ENVOI = 'Envoi en cours…';
const PANNE = 'Le site ne répond pas. Rien n’est parti, votre texte est toujours là. Réessayez dans un moment.';
const FERMEE = 'Votre connexion a pris fin. Rien n’est parti. Copiez votre texte, puis reconnectez-vous.';
const NON_ENVOYE = 'Modification pas encore envoyée.';
const TROP_TOT = 'Seul ton premier appui a compté. Relis, puis attends que le bouton prenne sa couleur pour appuyer.';
const PATIENCE = 20_000;
// Après ce délai sans nouvelle page (arrêt du chargement), le bouton revient.
const ABANDON = 120_000;
const SANS_SAISIE = ['hidden', 'submit', 'button', 'reset', 'image', 'password', 'search'];

const enCours = new Map();
const autorises = new WeakSet();
const touches = new WeakSet();
const mentions = new WeakMap();
const pannes = new WeakMap();
const rappels = new WeakMap();
let annonce;

// Seuls les envois qui écrivent : une recherche ou un nouvel onglet ne se figent pas.
const concerne = (formulaire, bouton) => (bouton?.getAttribute('formmethod') ?? formulaire.getAttribute('method') ?? 'get').toLowerCase() === 'post'
    && (bouton?.getAttribute('formtarget') ?? formulaire.getAttribute('target')) !== '_blank';

const annoncer = (texte) => {
    if (!annonce) {
        annonce = document.createElement('p');
        annonce.setAttribute('role', 'status');
        Object.assign(annonce.style, { position: 'absolute', width: '1px', height: '1px', overflow: 'hidden', clipPath: 'inset(50%)' });
        document.body.append(annonce);
    }
    annonce.textContent = texte;
};

const liberer = (formulaire) => {
    const envoi = enCours.get(formulaire);
    if (!envoi) return;
    enCours.delete(formulaire);
    clearTimeout(envoi.abandon);
    annoncer('');
    if (!envoi.bouton) return;
    envoi.bouton.replaceChildren(...envoi.contenu);
    envoi.bouton.removeAttribute('aria-busy');
    envoi.bouton.removeAttribute('aria-disabled');
    envoi.bouton.style.minWidth = '';
};

// Le bouton n'est jamais désactivé : son nom et sa valeur doivent partir avec le formulaire.
const occuper = (formulaire, bouton) => {
    const envoi = { bouton, contenu: bouton ? [...bouton.childNodes] : [] };
    if (bouton) {
        if (bouton.offsetWidth) bouton.style.minWidth = `${bouton.offsetWidth}px`;
        bouton.setAttribute('aria-busy', 'true');
        bouton.setAttribute('aria-disabled', 'true');
        // « Voir le résumé » n'envoie rien : le bouton ne dit pas le contraire.
        bouton.replaceChildren(bouton.dataset.patience ?? ENVOI);
    }
    pannes.get(formulaire)?.remove();
    annoncer(bouton?.dataset.patience ?? ENVOI);
    enCours.set(formulaire, envoi);
    return envoi;
};

const surveiller = (formulaire, envoi) => {
    envoi.abandon = setTimeout(() => liberer(formulaire), ABANDON);
    envoi.abandon.unref?.();
};

const direLaPanne = (formulaire, fermee) => {
    const message = document.createElement('p');
    message.setAttribute('role', 'alert');
    message.className = 'erreur alerte';
    message.textContent = fermee ? FERMEE : PANNE;
    if (fermee) {
        // La même adresse mène à la connexion, puis revient à ce formulaire, vide.
        const lien = document.createElement('a');
        lien.href = location.href;
        lien.textContent = 'Se reconnecter';
        message.append(' ', lien);
    }
    formulaire.append(message);
    pannes.set(formulaire, message);
};

// Une question minuscule avant l'envoi d'un texte : un site coupé, ou une session finie, laisserait une autre page à sa place.
// `data-connecte` : le formulaire d'une personne connectée. Répond « vrai » quand sa session ne vaut plus.
const joindre = async (formulaire) => {
    const arret = new AbortController();
    const delai = setTimeout(() => arret.abort(), PATIENCE);
    try {
        if (!formulaire.hasAttribute('data-connecte')) {
            await fetch('/favicon.ico', { method: 'HEAD', cache: 'no-store', signal: arret.signal });
            return false;
        }
        const jeton = formulaire.elements._token?.value ?? '';
        const reponse = await fetch(location.href, {
            method: 'HEAD', cache: 'no-store', redirect: 'manual', signal: arret.signal,
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': jeton },
        });
        return reponse.type === 'opaqueredirect' || reponse.status === 401 || reponse.status === 419;
    } finally {
        clearTimeout(delai);
    }
};

// Le bouton qui publie arrive parfois sous le doigt qui vient d'approuver. Il attend, et chaque appui trop tôt relance l'attente.
// Le serveur tient la même règle ; ici, elle part du moment où la page se voit vraiment.
const reveils = new Map();
const endormir = (formulaire) => {
    const attente = Number(formulaire.getAttribute('data-attente'));
    if (attente) reveils.set(formulaire, performance.now() + attente);
};
document.querySelectorAll('form[data-attente]').forEach(endormir);
// Le rappel part quand le bouton répond. Sa place reste, pour que le bouton ne bouge pas sous le doigt.
const rappeler = (formulaire, attente) => {
    const rappel = rappels.get(formulaire) ?? { ligne: document.createElement('p') };
    clearTimeout(rappel.fin);
    if (!rappels.has(formulaire)) {
        rappel.ligne.setAttribute('role', 'status');
        rappel.ligne.textContent = TROP_TOT;
        formulaire.prepend(rappel.ligne);
        rappels.set(formulaire, rappel);
    }
    rappel.ligne.removeAttribute('data-parti');
    rappel.fin = setTimeout(() => rappel.ligne.setAttribute('data-parti', ''), attente);
    rappel.fin.unref?.();
};
const tropTot = (formulaire) => {
    if (performance.now() >= (reveils.get(formulaire) ?? 0)) return false;
    const attente = formulaire.getAttribute('data-attente');
    // Retiré puis remis : la couleur du bouton repart avec l'attente.
    formulaire.removeAttribute('data-attente');
    void formulaire.offsetWidth;
    formulaire.setAttribute('data-attente', attente);
    endormir(formulaire);
    rappeler(formulaire, Number(attente));
    return true;
};

document.addEventListener('submit', (evenement) => {
    const formulaire = evenement.target;
    const bouton = evenement.submitter;
    if (evenement.defaultPrevented || !concerne(formulaire, bouton)) return;
    if (tropTot(formulaire)) {
        evenement.preventDefault();
        return;
    }
    // Second passage, après la vérification : le navigateur envoie comme d'habitude.
    if (autorises.delete(formulaire)) return;
    if (enCours.has(formulaire)) {
        evenement.preventDefault();
        return;
    }
    const aGarder = garde(formulaire) && (refuse(formulaire) || change(formulaire));
    const envoi = occuper(formulaire, bouton);
    // Aucun texte à perdre : l'envoi part tout de suite.
    if (!aGarder) {
        surveiller(formulaire, envoi);
        return;
    }
    evenement.preventDefault();
    joindre(formulaire).then((fermee) => {
        if (enCours.get(formulaire) !== envoi) return;
        if (fermee) {
            liberer(formulaire);
            direLaPanne(formulaire, true);
            return;
        }
        autorises.add(formulaire);
        formulaire.requestSubmit(bouton ?? undefined);
        // Aucun second passage : la validation du navigateur a arrêté l'envoi.
        if (autorises.delete(formulaire)) liberer(formulaire);
        else surveiller(formulaire, envoi);
    }, () => {
        if (enCours.get(formulaire) !== envoi) return;
        liberer(formulaire);
        direLaPanne(formulaire);
    });
});

const modifie = (champ) => {
    if (champ.disabled || SANS_SAISIE.includes(champ.type)) return false;
    if (champ.type === 'checkbox' || champ.type === 'radio') return champ.checked !== champ.defaultChecked;
    if (champ.type === 'file') return champ.value !== '';
    if (champ.options) {
        const options = [...champ.options];
        const initiale = options.findLast((option) => option.defaultSelected) ?? options[0];
        return options.some((option) => option.selected !== (champ.multiple ? option.defaultSelected : option === initiale));
    }
    return champ.value !== champ.defaultValue;
};

const garde = (formulaire) => concerne(formulaire) && !formulaire.hasAttribute('data-sans-garde');
const change = (formulaire) => [...formulaire.elements].some(modifie);
// Un envoi refusé revient avec la saisie pour valeur de départ : elle n'est pas enregistrée pour autant.
const refuse = (formulaire) => formulaire.hasAttribute('data-non-envoye') || formulaire.querySelector('[aria-invalid="true"]') !== null;
const aPerdre = (formulaire) => garde(formulaire) && !enCours.has(formulaire)
    && (refuse(formulaire) || (touches.has(formulaire) && change(formulaire)));

const suivre = (evenement) => {
    const formulaire = evenement.target.form;
    if (!formulaire || !garde(formulaire)) return;
    touches.add(formulaire);
    // Une messagerie ne le dit pas : la saisie reste gardée si l'on quitte la page.
    if (formulaire.hasAttribute('data-sans-mention')) return;
    const mention = mentions.get(formulaire);
    if (!change(formulaire)) {
        mention?.remove();
        mentions.delete(formulaire);
    } else if (!mention) {
        const nouvelle = document.createElement('p');
        nouvelle.textContent = NON_ENVOYE;
        nouvelle.style.fontSize = '.9rem';
        formulaire.append(nouvelle);
        mentions.set(formulaire, nouvelle);
    }
};
document.addEventListener('input', suivre);
document.addEventListener('change', suivre);

window.addEventListener('beforeunload', (evenement) => {
    // Une page privée qui se recharge parce que l'accès a changé ne demande rien.
    if (document.documentElement.dataset.quitter !== undefined) return;
    if (![...document.querySelectorAll('form')].some(aPerdre)) return;
    evenement.preventDefault();
    evenement.returnValue = '';
    // La personne peut rester : un envoi resté en attente doit alors se relancer.
    if (enCours.size) setTimeout(() => [...enCours.keys()].forEach(liberer), 0);
});

window.addEventListener('pageshow', (evenement) => {
    if (evenement.persisted) [...enCours.keys()].forEach(liberer);
});
