// Cacher une zone d'une photo avant publication : des rectangles pleins, à la souris, au doigt ou au clavier.
// L'écran ne fait que noter leurs places ; le serveur grave l'image.
const PAS = 0.01;
const MINIMUM = 0.03;
const MAXIMUM = 6;
const TOUCHES = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] };

const borner = (valeur, min, max) => Math.min(max, Math.max(min, valeur));
const arrondir = (valeur) => Math.round(valeur * 10000) / 10000;
const pour = (part) => `${Math.round(part * 100)} %`;
const decrire = ([x, y, l, h]) => `à ${pour(x)} de la gauche et ${pour(y)} du haut, ${pour(l)} de large et ${pour(h)} de haut`;
// Une zone reste dans l'image et assez grande pour cacher.
const tenir = ([x, y, l, h]) => {
    const largeur = borner(l, MINIMUM, 1);
    const hauteur = borner(h, MINIMUM, 1);
    return [borner(x, 0, 1 - largeur), borner(y, 0, 1 - hauteur), largeur, hauteur].map(arrondir);
};

// Safari sur iPhone prend « Retirer », né sous le doigt qui trace, pour un effet de survol : il avale l'appui suivant, où qu'il soit.
// Une page qui écoute le toucher n'a pas ce défaut ; il n'y a rien d'autre à faire ici.
document.addEventListener('touchstart', () => {}, { passive: true });

for (const bloc of document.querySelectorAll('[data-masques]')) {
    const element = (nom) => bloc.querySelector(`[data-${nom}]`);
    const [ouvrir, atelier, cadre, annonce, ajouter, fermer, attente] = ['ouvrir', 'atelier', 'cadre', 'annonce', 'ajouter', 'fermer', 'attente'].map(element);
    const image = cadre.querySelector('img');
    const formulaire = bloc.querySelector('form');
    const champ = formulaire.querySelector('[name="zones"]');
    const acquises = Number(bloc.dataset.acquises);
    const initiales = champ.value;
    const zones = [];
    let geste = null;

    // Les places servent à qui n'a pas l'image sous les yeux ; un refus se montre à tout le monde.
    const dire = (texte, montrer = false) => {
        annonce.classList.toggle('sr-only', !montrer);
        annonce.textContent = texte;
    };
    const noter = (valeur = JSON.stringify(zones.map((zone) => zone.place))) => {
        champ.value = valeur;
        const change = champ.value !== initiales;
        // Des zones pas encore enregistrées : une question avant de quitter, et rien ne s'approuve ni ne se publie.
        formulaire.toggleAttribute('data-non-envoye', change);
        attente.hidden = !change;
        for (const autre of bloc.closest('article')?.querySelectorAll('form button[type="submit"]') ?? []) {
            if (!formulaire.contains(autre)) autre.disabled = change;
        }
    };
    const poser = (zone, place) => {
        zone.place = tenir(place);
        const [x, y, l, h] = zone.place;
        Object.assign(zone.boite.style, { left: pour4(x), top: pour4(y), width: pour4(l), height: pour4(h) });
        zone.boite.setAttribute('aria-label', `Zone ${zones.indexOf(zone) + 1}${zone.fixe ? ', confirmée par l’école' : ''}, ${decrire(zone.place)}`);
        noter();
    };
    const pour4 = (part) => `${part * 100}%`;
    const retirer = (zone) => {
        zones.splice(zones.indexOf(zone), 1);
        zone.boite.remove();
        zones.forEach((autre) => poser(autre, autre.place));
        noter();
        dire('Zone retirée.');
        ajouter.focus();
    };
    const creer = (place, fixe = false) => {
        const boite = document.createElement('div');
        boite.className = 'masque';
        boite.tabIndex = 0;
        boite.setAttribute('role', 'group');
        const zone = { boite, fixe, place };
        if (!fixe) {
            const enlever = document.createElement('button');
            enlever.type = 'button';
            enlever.className = 'masque-retirer';
            enlever.textContent = 'Retirer';
            enlever.addEventListener('click', () => retirer(zone));
            const poignee = document.createElement('span');
            poignee.className = 'masque-poignee';
            poignee.setAttribute('aria-hidden', 'true');
            boite.append(enlever, poignee);
            boite.addEventListener('keydown', (evenement) => {
                if (evenement.target !== boite) return;
                if (evenement.key === 'Delete' || evenement.key === 'Backspace') {
                    evenement.preventDefault();
                    retirer(zone);
                    return;
                }
                const sens = TOUCHES[evenement.key];
                if (!sens) return;
                evenement.preventDefault();
                const [x, y, l, h] = zone.place;
                const [dx, dy] = [sens[0] * PAS, sens[1] * PAS];
                poser(zone, evenement.shiftKey ? [x, y, Math.min(l + dx, 1 - x), Math.min(h + dy, 1 - y)] : [x + dx, y + dy, l, h]);
                dire(`Zone ${zones.indexOf(zone) + 1} ${decrire(zone.place)}.`);
            });
        }
        zones.push(zone);
        cadre.append(boite);
        poser(zone, place);
        return zone;
    };

    const point = (evenement) => {
        const bord = image.getBoundingClientRect();
        return [borner((evenement.clientX - bord.left) / bord.width, 0, 1), borner((evenement.clientY - bord.top) / bord.height, 0, 1)];
    };
    cadre.addEventListener('pointerdown', (evenement) => {
        if (evenement.button > 0 || evenement.target.closest('button')) return;
        const boite = evenement.target.closest('.masque');
        const zone = zones.find((autre) => autre.boite === boite);
        if (zone?.fixe) return;
        if (!zone && zones.length >= MAXIMUM) {
            dire(`${MAXIMUM} zones au plus.`, true);
            return;
        }
        evenement.preventDefault();
        cadre.setPointerCapture(evenement.pointerId);
        const depart = point(evenement);
        const action = !zone ? 'tracer' : evenement.target.closest('.masque-poignee') ? 'tailler' : 'deplacer';
        geste = { zone, action, depart, place: zone?.place };
        zone?.boite.focus({ preventScroll: true });
    });
    cadre.addEventListener('pointermove', (evenement) => {
        if (!geste) return;
        const [x, y] = point(evenement);
        const [dx, dy] = [x - geste.depart[0], y - geste.depart[1]];
        if (geste.action === 'tracer') {
            // Un simple appui ne pose rien : le rectangle naît quand le doigt a bougé.
            if (!geste.zone && Math.hypot(dx, dy) < 0.02) return;
            const place = [Math.min(x, geste.depart[0]), Math.min(y, geste.depart[1]), Math.abs(dx), Math.abs(dy)];
            if (geste.zone) poser(geste.zone, place);
            else geste.zone = creer(place);
            return;
        }
        const [gauche, haut, l, h] = geste.place;
        poser(geste.zone, geste.action === 'tailler'
            ? [gauche, haut, Math.min(l + dx, 1 - gauche), Math.min(h + dy, 1 - haut)]
            : [gauche + dx, haut + dy, l, h]);
    });
    for (const fin of ['pointerup', 'pointercancel']) {
        cadre.addEventListener(fin, () => {
            if (geste?.zone) dire(`Zone ${zones.indexOf(geste.zone) + 1} ${decrire(geste.zone.place)}.`);
            geste = null;
        });
    }

    ajouter.addEventListener('click', () => {
        if (zones.length >= MAXIMUM) {
            dire(`${MAXIMUM} zones au plus.`, true);
            return;
        }
        const zone = creer([0.35, 0.44, 0.3, 0.12]);
        zone.boite.focus();
        dire(`Zone ${zones.length} posée ${decrire(zone.place)}.`);
    });
    ouvrir.hidden = false;
    ouvrir.addEventListener('click', () => {
        image.src = image.dataset.src;
        atelier.hidden = false;
        ouvrir.hidden = true;
        JSON.parse(initiales).forEach((place, rang) => creer(place, rang < acquises));
        ajouter.focus();
    });
    // Changer d'avis : la photo reste comme elle est enregistrée.
    fermer.addEventListener('click', () => {
        zones.splice(0).forEach((zone) => zone.boite.remove());
        noter(initiales);
        dire('');
        atelier.hidden = true;
        ouvrir.hidden = false;
        ouvrir.focus();
    });
}
