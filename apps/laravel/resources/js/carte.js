import { apercu, ligneEcole, suivreLaListe } from './carte/liste.js';

// Les coordonnées du lecteur ne quittent jamais cette fonction. Aucune sauvegarde.
const bloc = document.querySelector('[data-exploration]');
if (bloc) explorer(bloc);

async function explorer(bloc) {
    const el = (nom) => bloc.querySelector('[data-' + nom + ']');
    const info = el('info');
    // Lu par `carte/absente.js` : la suite, réussie ou non, se dit ici.
    bloc.dataset.lancee = '';
    if (el('fond')) el('fond').parentElement.hidden = false;
    // Sans carte, la liste reprend toute la largeur.
    const cacherLaCarte = () => {
        if (el('fond')) el('fond').parentElement.hidden = true;
        if (el('fond')) bloc.dataset.sansCarte = '';
    };
    info.textContent = 'Chargement des positions…';
    let donnees;
    try {
        const reponse = await fetch(bloc.dataset.source);
        if (!reponse.ok) throw new Error();
        donnees = await reponse.json();
    } catch {
        cacherLaCarte();
        info.textContent = 'Positions indisponibles. Retrouvez les établissements dans la liste.';
        return;
    }
    const sites = donnees.features;
    const horsCarte = Array.isArray(donnees.horsCarte) ? donnees.horsCarte : [];
    // Le total de la liste et celui de la carte diffèrent quand une fiche n’a pas de point : le dire là où on compte.
    const bilan = sites.length + ' avec un point' + (horsCarte.length ? ' · ' + horsCarte.length + ' sans point, dans la liste seulement' : '');
    info.textContent = el('fond') ? bilan : '';

    if (horsCarte.length && el('hors-carte') && el('hors-carte-liste')) {
        el('hors-carte').hidden = false;
        el('hors-carte-titre').textContent = 'Sans point sur la carte (' + horsCarte.length + ')';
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
        cacherLaCarte();
        info.textContent = 'Aucun de ces lieux n’a encore de point sur la carte. Leurs fiches sont dans la liste.';
        return;
    }

    let rayon = Number(bloc.dataset.rayon) || 0;
    let dernierePosition = null;
    const liste = document.querySelector('[data-liste]');
    const pages = document.querySelectorAll('.pagination, .an-page, .an-haut');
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
        for (const element of pages) element.hidden = actif;
        el('oublier').hidden = !actif;
        if (blocRayons) blocRayons.hidden = !actif;
        proches.hidden = !actif;
        proches.replaceChildren();
        if (actif) for (const point of selection) proches.append(ligneEcole(point));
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
        const lignes = suivreLaListe({ survoler: (id) => carte?.survoler(id), situer: (id) => carte?.choisir(id) ?? false });
        carte = await dessiner(el, bloc.dataset.ecole, {
            ...apercu(el('apercu')), survoler: lignes.lier, choisir: lignes.choisir,
        }, selection);
        const pos = personnel && dernierePosition ? [dernierePosition.longitude, dernierePosition.latitude] : null;
        carte.actualiser(selection, personnel, pos);
    } catch {
        cacherLaCarte();
        info.textContent = 'La carte n’a pas pu s’ouvrir. La liste, plus bas, est complète.';
    }
}

function metres({ longitude, latitude }, [lon, lat]) {
    const rad = Math.PI / 180;
    const a = Math.sin((lat - latitude) * rad / 2) ** 2 + Math.cos(latitude * rad) * Math.cos(lat * rad) * Math.sin((lon - longitude) * rad / 2) ** 2;
    return 12742000 * Math.asin(Math.sqrt(Math.min(1, a)));
}
