// Les coordonnées du lecteur ne quittent jamais cette fonction. Aucune sauvegarde.
const bloc = document.querySelector('[data-exploration]');
if (bloc) explorer(bloc);

async function explorer(bloc) {
    const el = (nom) => bloc.querySelector('[data-' + nom + ']');
    const info = el('info');
    // Lu par `carte/absente.js` : la suite, réussie ou non, se dit ici.
    bloc.dataset.lancee = '';
    if (el('fond')) el('fond').parentElement.hidden = false;
    info.textContent = 'Chargement des positions…';
    let donnees;
    try {
        const reponse = await fetch(bloc.dataset.source);
        if (!reponse.ok) throw new Error();
        donnees = await reponse.json();
    } catch {
        if (el('fond')) el('fond').parentElement.hidden = true;
        info.textContent = 'Positions indisponibles. Retrouvez les établissements dans la liste.';
        return;
    }
    const sites = donnees.features;
    const horsCarte = Array.isArray(donnees.horsCarte) ? donnees.horsCarte : [];
    const bilan = sites.length + ' sur la carte · ' + horsCarte.length + ' uniquement dans la liste.';
    info.textContent = el('fond') ? bilan : '';

    if (horsCarte.length && el('hors-carte') && el('hors-carte-liste')) {
        el('hors-carte').hidden = false;
        el('hors-carte-titre').textContent = 'Sites sans position sur la carte (' + horsCarte.length + ')';
        const items = horsCarte.map((p) => {
            const li = document.createElement('li');
            const a = document.createElement('a');
            a.href = p.lien;
            a.textContent = p.nom;
            li.append(a);
            const detail = [p.lieu, p.repere].filter(Boolean).join(' · ');
            if (detail) li.append(' — ' + detail);
            return li;
        });
        el('hors-carte-liste').replaceChildren(...items);
    }

    if (!sites.length) {
        if (el('fond')) el('fond').parentElement.hidden = true;
        info.textContent = 'Aucun résultat avec position connue. Consultez la liste.';
        return;
    }

    let rayon = Number(bloc.dataset.rayon) || 0;
    let dernierePosition = null;
    const liste = document.querySelector('[data-liste]');
    const pagination = document.querySelector('.pagination');
    const attente = document.querySelector('[data-attente-gps]');
    const proches = el('proches');
    const blocRayons = el('rayons');
    let carte;
    let selection = sites;
    let personnel = false;
    let requete = 0;

    function afficher(resultats, actif) {
        selection = resultats;
        personnel = actif;
        const pos = actif && dernierePosition ? [dernierePosition.longitude, dernierePosition.latitude] : null;
        carte?.actualiser(selection, actif, pos);
        if (el('fond')) info.textContent = actif ? selection.length + ' sur la carte · distances à vol d’oiseau.' : bilan;
        liste.hidden = actif;
        if (attente) attente.hidden = actif;
        if (pagination) pagination.hidden = actif;
        el('oublier').hidden = !actif;
        if (blocRayons) blocRayons.hidden = !actif;
        proches.hidden = !actif;
        proches.replaceChildren();
        if (actif) for (const point of selection) proches.append(resume(point));
    }

    function appliquerPosition(coords) {
        const trouves = sites.map((p) => ({ ...p, distance: metres(coords, p.geometry.coordinates) }))
            .filter((p) => !rayon || p.distance <= rayon)
            .sort((a, b) => a.distance - b.distance);
        afficher(trouves, true);
        el('distance').textContent = (trouves.length ? trouves.length + (trouves.length > 1 ? ' sites classés' : ' site classé') + ' par distance' : 'Aucun site situé dans ce rayon')
            + (rayon ? ' à moins de ' + rayon / 1000 + ' km' : '') + '. Précision de votre position estimée à '
            + Math.round(coords.accuracy) + ' m. Les sites sans position sont exclus.';
        if (blocRayons) {
            for (const btn of blocRayons.querySelectorAll('[data-choix-rayon]')) {
                btn.setAttribute('aria-pressed', Number(btn.dataset.choixRayon) === rayon ? 'true' : 'false');
            }
        }
    }

    if (blocRayons) {
        for (const btn of blocRayons.querySelectorAll('[data-choix-rayon]')) {
            btn.addEventListener('click', () => {
                rayon = Number(btn.dataset.choixRayon) || 0;
                if (dernierePosition) appliquerPosition(dernierePosition);
            });
        }
    }

    if (navigator.geolocation) {
        el('localisation').hidden = false;
        el('gps').addEventListener('click', () => {
            const id = ++requete;
            el('distance').textContent = 'Recherche de votre position…';
            el('oublier').hidden = false;
            navigator.geolocation.getCurrentPosition(({ coords }) => {
                if (id !== requete) return;
                dernierePosition = coords;
                appliquerPosition(coords);
            }, () => {
                if (id !== requete) return;
                dernierePosition = null;
                afficher(sites, false);
                el('distance').textContent = 'Position refusée ou indisponible. Vous pouvez chercher par quartier.';
            }, { timeout: 10000, maximumAge: 0 });
        });
        el('oublier').addEventListener('click', () => {
            ++requete;
            dernierePosition = null;
            afficher(sites, false);
            el('distance').textContent = 'Position effacée.';
            el('gps').focus();
        });
    } else el('distance').textContent = 'La localisation est indisponible sur cet appareil.';

    if (!el('fond')) return;
    try {
        const { dessiner } = await import('./carte/fond.js');
        carte = await dessiner(el, bloc.dataset.ecole, resume, selection);
        const pos = personnel && dernierePosition ? [dernierePosition.longitude, dernierePosition.latitude] : null;
        carte.actualiser(selection, personnel, pos);
    } catch {
        el('fond').parentElement.hidden = true;
        info.textContent = 'La carte n’a pas pu s’ouvrir. La liste, plus bas, est complète.';
    }
}

function metres({ longitude, latitude }, [lon, lat]) {
    const rad = Math.PI / 180;
    const a = Math.sin((lat - latitude) * rad / 2) ** 2 + Math.cos(latitude * rad) * Math.cos(lat * rad) * Math.sin((lon - longitude) * rad / 2) ** 2;
    return 12742000 * Math.asin(Math.sqrt(Math.min(1, a)));
}

function resume({ properties: p, distance }) {
    const carte = document.createElement('article');
    carte.className = 'panneau resultat';
    carte.dataset.resultat = p.id;
    const lien = document.createElement('a');
    lien.href = p.lien;
    lien.textContent = p.nom + (p.cours ? ' · ' + p.cours : '');
    carte.append(lien);
    // La même pastille que dans la liste : son modèle vient de la page.
    const pastille = document.querySelector('[data-pastille="' + p.niveau + '"]');
    if (pastille) carte.append(pastille.content.cloneNode(true));
    const detail = document.createElement('p');
    detail.textContent = [p.lieu, p.repere, p.groupe, p.preuveTexte].filter(Boolean).join(' · ');
    carte.append(detail);
    if (p.approximatif) {
        const alerte = document.createElement('p');
        alerte.className = 'note';
        alerte.textContent = 'Entrée à confirmer avant de vous déplacer.';
        carte.append(alerte);
    }
    if (distance !== undefined) {
        const km = document.createElement('strong');
        const valeur = distance < 1000 ? Math.round(distance) + ' m' : (distance / 1000).toLocaleString('fr', { maximumFractionDigits: 1 }) + ' km';
        km.textContent = valeur + ' à vol d’oiseau';
        carte.prepend(km);
    }
    return carte;
}
