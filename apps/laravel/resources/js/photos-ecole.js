// Plusieurs photos d'un coup : on les voit, on les range, on choisit la couverture, puis elles partent une par une.
// Une photo refusée reste à l'écran avec sa raison. Sans ce script, le formulaire d'une seule photo marche.
import { reduire } from './commun/reduire-photo.js';

export const deplacer = (photos, photo, pas) => {
    const rangees = photos.filter((p) => !p.couverture);
    const voisine = rangees[rangees.indexOf(photo) + pas];
    if (!voisine) return photos;
    return photos.map((p) => (p === photo ? voisine : p === voisine ? photo : p));
};

// Une seule couverture : un deuxième appui la remet dans la galerie.
export const couvrir = (photos, photo) => {
    const elue = !photo.couverture;
    photos.forEach((p) => { p.couverture = elue && p === photo; });
};

/** La couverture d'abord, puis la galerie dans l'ordre choisi. Une réponse claire par photo, et les autres continuent, sauf si plus rien ne peut partir. */
export const envoyerTout = async (photos, poster, progres = () => {}, ferme = () => '') => {
    const restent = [];
    const file = photos.toSorted((a, b) => b.couverture - a.couverture);
    for (const [rang, photo] of file.entries()) {
        if (ferme()) {
            photo.refus = ferme();
            restent.push(photo);
            continue;
        }
        progres(rang + 1, file.length);
        photo.refus = await poster(photo);
        if (photo.refus) restent.push(photo);
    }
    return photos.filter((p) => restent.includes(p));
};

/**
 * Un lot, et la note que relira la page si elle est rechargée avant la fin. « compte » : combien de photos le serveur a dit avoir.
 * Safari abandonne un envoi bien avant de quitter la page. Sans réponse, on ne sait donc pas si la photo est arrivée :
 * rien d'autre ne part, et la note reste. Le compte du serveur tranchera.
 */
export const envoyerLot = async (photos, poster, { compte, nom, noter, progres }) => {
    const suivies = new Map(photos.toSorted((a, b) => b.couverture - a.couverture).map((p) => [p, { nom: nom(p) }]));
    const garder = () => noter({ compte, photos: [...suivies.values()] });
    let arret = '';
    let coupe = false;
    garder();
    const restent = await envoyerTout(photos, async (photo) => {
        try {
            const { refus, arrivees, ferme } = await poster(photo);
            compte = arrivees ?? compte;
            arret = ferme ? refus : '';
            suivies.get(photo)[refus ? 'refusee' : 'partie'] = true;
            garder();
            return refus;
        } catch {
            coupe = true;
            arret = 'Pas encore envoyée : le site ne répondait plus.';
            return 'Le site ne répond pas. Cette photo n’est peut-être pas partie : réessayez dans un moment.';
        }
    }, progres, () => arret);
    if (!coupe) noter(undefined);
    return { restent, compte, coupe };
};

/** « Photo 2 (« La cour de récréation »)» : sa place, puis le début de sa légende ou le nom de son fichier. */
export const nommer = (place, legende, fichier) => `${place} (${legende ? `« ${legende.length > 35 ? `${legende.slice(0, 35).replace(/\s+\S*$/, '')}…` : legende} »` : fichier})`;

/**
 * La page rechargée pendant l'envoi : ce qui est parti, et lesquelles remettre. Les fichiers, eux, ne se gardent pas.
 * « sansReponse » : combien sont arrivées sans que leur réponse revienne, d'après le compte du serveur.
 */
export const direInterruption = (photos, sansReponse) => {
    const total = photos.length;
    const restent = photos.filter((p) => !p.partie && (p.refusee || sansReponse-- <= 0));
    if (!restent.length) return total > 1 ? `Vos ${total} photos sont bien parties.` : 'Votre photo est bien partie.';
    const parties = total - restent.length;
    const noms = restent.map((p) => p.nom);
    const suite = `À remettre : ${[noms.slice(0, -1).join(', '), noms.at(-1)].filter(Boolean).join(' et ')}.`;
    if (!parties) return `L’envoi s’est arrêté en route : ${total > 1 ? 'aucune photo n’est partie' : 'votre photo n’est pas partie'}. ${suite}`;
    return `L’envoi s’est arrêté en route : ${parties > 1 ? `${parties} photos sur ${total} sont parties` : `1 photo sur ${total} est partie`}. ${suite}`;
};

/** Les cartes ne bougent que si l'ordre change : replacer un champ lui enlève le curseur, et ferme le clavier du téléphone. */
export const ranger = (liste, cartes) => {
    if (liste.children.length !== cartes.length || cartes.some((carte, rang) => liste.children[rang] !== carte)) liste.replaceChildren(...cartes);
};

export const lireRefus = async (reponse) => {
    if (reponse.ok) return '';
    if (reponse.status === 422) return Object.values((await reponse.json()).errors ?? {})[0]?.[0] ?? 'Cette photo est refusée. Choisissez-en une autre.';
    if (reponse.status === 413) return 'Cette photo est trop lourde. Choisissez-en une plus légère.';
    if (reponse.status === 429) return 'Trop d’envois à la suite. Attendez une minute, puis réessayez.';
    if (reponse.status === 401 || reponse.status === 419) return 'Vous n’êtes plus connecté : cette photo n’est pas partie. Rechargez la page, reconnectez-vous, puis choisissez-la de nouveau.';
    if (reponse.status === 404) {
        const { acces, message } = await reponse.json().catch(() => ({}));
        if (acces) return message;
    }
    return 'Cette photo n’est pas partie. Rechargez la page, puis réessayez.';
};

const brancher = (formulaire) => {
    const trouver = (nom) => formulaire.querySelector(`[data-${nom}]`);
    const [fichiers, cartes, modele, suite, apercu, etat, envoyer, controle] = ['fichiers', 'cartes', 'modele', 'suite', 'apercu', 'etat', 'envoyer', 'controle'].map(trouver);
    const { format, poids, octets, places, pleine } = formulaire.dataset;
    const simple = document.querySelector('[data-envoi-simple]');
    let photos = [];
    let envoyees = 0;
    let occupe = false;
    let quitte = false;
    let compte = Number(formulaire.dataset.parties);

    const image = (photo) => Object.assign(document.createElement('img'), { src: photo.url, alt: '' });
    // Écrire ne redessine rien : seule la légende de l'aperçu suit.
    const legender = (photo) => {
        if (photo.legende) photo.legende.textContent = photo.carte.querySelector('[name=caption]').value.trim();
    };
    const montrer = () => {
        const galerie = photos.filter((p) => !p.couverture);
        const elue = photos.find((p) => p.couverture);
        ranger(cartes, [elue, ...galerie].filter(Boolean).map((p) => p.carte));
        photos.forEach((p) => {
            const rang = galerie.indexOf(p);
            const dans = (nom) => p.carte.querySelector(`[data-${nom}]`);
            const nom = p.couverture ? 'Couverture' : galerie.length > 1 ? `Photo ${rang + 1}` : 'Photo';
            dans('nom').textContent = nom;
            dans('couvrir').textContent = p.couverture ? 'Ne plus mettre en couverture' : 'Mettre en couverture';
            dans('avant').hidden = dans('apres').hidden = p.couverture || galerie.length < 2;
            dans('avant').disabled = rang === 0;
            dans('apres').disabled = rang === galerie.length - 1;
            for (const geste of ['couvrir', 'avant', 'apres', 'enlever']) dans(geste).setAttribute('aria-describedby', dans('nom').id);
            dans('refus').textContent = p.refus;
            dans('refus').hidden = !p.refus;
        });
        suite.hidden = !photos.length;
        envoyer.textContent = photos.length > 1 ? `Envoyer ces ${photos.length} photos` : 'Envoyer cette photo';
        apercu.querySelector('[data-couverture]').hidden = !elue;
        apercu.querySelector('[data-sans-couverture]').hidden = !!elue;
        apercu.querySelectorAll('[data-couverture] [data-image]').forEach((place) => place.replaceChildren(...(elue ? [image(elue)] : [])));
        apercu.querySelector('[data-galerie]').hidden = !galerie.length;
        apercu.querySelector('[data-galerie] [data-image]').replaceChildren(...galerie.map((p) => {
            const figure = document.createElement('figure');
            p.legende = document.createElement('figcaption');
            figure.append(image(p), p.legende);
            return figure;
        }));
        photos.forEach(legender);
        // Le rappel « pas encore envoyée » avant de quitter la page se fie à cette marque.
        formulaire.toggleAttribute('data-non-envoye', photos.length > 0);
    };

    const ajouter = (fichier) => {
        const carte = modele.content.firstElementChild.cloneNode(true);
        const photo = { fichier, carte, couverture: false, refus: '', url: URL.createObjectURL(fichier) };
        const cle = crypto.randomUUID();
        carte.querySelector('[data-nom]').id = `nom-${cle}`;
        carte.querySelectorAll('[data-pour]').forEach((libelle) => {
            const champ = carte.querySelector(`[name=${libelle.dataset.pour}]`);
            champ.id = libelle.htmlFor = `${libelle.dataset.pour}-${cle}`;
        });
        const vue = carte.querySelector('img');
        vue.src = photo.url;
        vue.addEventListener('error', () => { photo.refus = 'Cette photo ne s’ouvre pas. Choisissez-en une autre.'; montrer(); });
        carte.addEventListener('click', (evenement) => {
            const bouton = evenement.target.closest('button');
            if (!bouton || occupe) return;
            const hauteur = bouton.getBoundingClientRect().top;
            const pas = 'avant' in bouton.dataset ? -1 : 'apres' in bouton.dataset ? 1 : 0;
            if (pas) photos = deplacer(photos, photo, pas);
            else if ('couvrir' in bouton.dataset) couvrir(photos, photo);
            else if ('enlever' in bouton.dataset) {
                photos = photos.filter((p) => p !== photo);
                URL.revokeObjectURL(photo.url);
            }
            montrer();
            const nom = carte.querySelector('[data-nom]').textContent;
            etat.textContent = pas ? `${nom} : c’est sa nouvelle place.` : '';
            // Le doigt et le clavier gardent leur place, même quand le bouton touché ne sert plus ; la photo touchée reste sous les yeux.
            const reste = photos.includes(photo);
            (!reste ? trouver('ajouter') : bouton.disabled ? carte.querySelector(pas < 0 ? '[data-apres]' : '[data-avant]') : bouton).focus({ preventScroll: reste });
            if (reste) window.scrollBy({ top: bouton.getBoundingClientRect().top - hauteur, behavior: 'instant' });
        });
        carte.addEventListener('input', () => legender(photo));
        photos.push(photo);
    };

    trouver('ajouter').addEventListener('click', () => fichiers.click());
    fichiers.addEventListener('change', () => {
        const refus = [];
        for (const fichier of fichiers.files) {
            if (photos.length + envoyees >= Number(places) + 1) refus.push(pleine);
            else if (fichier.type && !fichiers.accept.split(',').includes(fichier.type)) refus.push(`${fichier.name} : ${format}`);
            else if (fichier.size > Number(octets)) refus.push(`${fichier.name} : ${poids}`);
            else ajouter(fichier);
        }
        fichiers.value = '';
        // La confirmation vaut pour les photos qu'on avait sous les yeux.
        controle.checked = false;
        etat.textContent = [...new Set(refus)].join(' ');
        etat.classList.remove('attention');
        montrer();
    });

    const poster = async (photo) => {
        const champs = new FormData();
        const lire = (nom) => photo.carte.querySelector(`[name=${nom}]`).value;
        champs.set('_token', formulaire.querySelector('[name=_token]').value);
        champs.set('kind', photo.couverture ? 'cover' : 'gallery');
        champs.set('subject', lire('subject') || 'autre');
        for (const nom of ['caption', 'alt_text', 'source']) champs.set(nom, lire(nom));
        champs.set('controle_personnes', '1');
        champs.set('avant', formulaire.dataset.parties);
        // Une seule à la fois, au moment de partir ; gardée si la photo doit être renvoyée.
        photo.reduite ??= await reduire(photo.fichier);
        champs.set('fichier', photo.reduite);
        const reponse = await fetch(formulaire.action, { method: 'POST', body: champs, headers: { Accept: 'application/json' }, redirect: 'error' });
        const refus = await lireRefus(reponse);
        if (!refus) envoyees++;
        // Accès arrêté ou session expirée : les photos suivantes seraient refusées aussi.
        return { refus, arrivees: refus ? undefined : (await reponse.json()).arrivees, ferme: [401, 404, 419].includes(reponse.status) };
    };
    formulaire.addEventListener('submit', async (evenement) => {
        evenement.preventDefault();
        if (occupe || !photos.length) return;
        occupe = true;
        const place = (p) => p.carte.querySelector('[data-nom]').textContent;
        const texte = envoyer.textContent;
        envoyer.setAttribute('aria-disabled', 'true');
        cartes.inert = true;
        const suite = await envoyerLot(photos, poster, {
            compte,
            nom: (p) => nommer(place(p), p.carte.querySelector('[name=caption]').value.trim(), p.fichier.name),
            noter,
            progres: (rang, total) => {
                envoyer.textContent = etat.textContent = total > 1 ? `Envoi de la photo ${rang} sur ${total}…` : 'Envoi en cours…';
            },
        });
        if (quitte) return;
        photos = suite.restent;
        compte = suite.compte;
        occupe = false;
        cartes.inert = false;
        envoyer.removeAttribute('aria-disabled');
        envoyer.textContent = texte;
        montrer();
        if (!photos.length) {
            location.assign(formulaire.dataset.retour);
            return;
        }
        etat.textContent = `${envoyees ? `${envoyees > 1 ? `${envoyees} photos sont envoyées` : 'Une photo est envoyée'}. ` : ''}${photos.length > 1 ? `${photos.length} photos restent ici : lisez leur raison.` : 'Une photo reste ici : lisez sa raison.'}`;
        photos[0].carte.scrollIntoView({ block: 'center' });
    });

    // Page quittée ou rechargée pendant l'envoi : la note reste, et le compte vient du serveur.
    window.addEventListener('pagehide', () => { quitte = true; });
    // Rendue telle quelle par le bouton retour, la page aurait un envoi figé : elle se relit.
    window.addEventListener('pageshow', (evenement) => { if (evenement.persisted && occupe) location.reload(); });
    const memoire = `photos:${formulaire.action}`;
    const noter = (note) => {
        // Une page déjà quittée n'efface pas la note que la suivante va lire.
        if (quitte) return;
        try {
            if (note) sessionStorage.setItem(memoire, JSON.stringify(note));
            else sessionStorage.removeItem(memoire);
        } catch { /* Navigation privée : l'envoi marche sans la note. */ }
    };
    const relire = () => {
        try { return JSON.parse(sessionStorage.getItem(memoire)); } catch { return null; }
    };
    if (!simple.hasAttribute('data-non-envoye')) {
        simple.hidden = true;
        formulaire.hidden = false;
        const interrompu = relire();
        if (interrompu?.photos) {
            noter();
            etat.textContent = direInterruption(interrompu.photos, compte - interrompu.compte);
            etat.classList.add('attention');
            // Après la remise en place du défilement par le navigateur.
            window.addEventListener('load', () => setTimeout(() => etat.scrollIntoView({ block: 'center' })));
        }
    }
};
document.querySelectorAll('[data-envoi-photos]').forEach(brancher);
