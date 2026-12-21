// Les coordonnées du lecteur ne quittent jamais cette fonction. Aucune sauvegarde.
const bloc = document.querySelector('[data-exploration]');
if (bloc) explorer(bloc);

async function explorer(bloc) {
    const el = (nom) => bloc.querySelector('[data-' + nom + ']');
    const info = el('info');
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
    const bilan = sites.length + ' sur la carte · ' + donnees.horsCarte.length + ' uniquement dans la liste.';
    info.textContent = el('fond') ? bilan : '';
    if (!sites.length) {
        if (el('fond')) el('fond').parentElement.hidden = true;
        info.textContent = 'Aucun résultat avec position connue. Consultez la liste.';
        return;
    }
    const rayon = Number(bloc.dataset.rayon);
    const liste = document.querySelector('[data-liste]');
    const pagination = document.querySelector('.pagination');
    const attente = document.querySelector('[data-attente-gps]');
    const proches = el('proches');
    let carte;
    let selection = sites;
    let personnel = false;
    let requete = 0;
    function afficher(resultats, actif) {
        selection = resultats;
        personnel = actif;
        carte?.actualiser(selection, actif);
        if (el('fond')) info.textContent = actif ? selection.length + ' sur la carte · distances à vol d’oiseau.' : bilan;
        liste.hidden = actif;
        if (attente) attente.hidden = actif;
        if (pagination) pagination.hidden = actif;
        el('oublier').hidden = !actif;
        proches.hidden = !actif;
        proches.replaceChildren();
        if (actif) for (const point of selection) proches.append(resume(point));
    }
    if (navigator.geolocation) {
        el('localisation').hidden = false;
        el('gps').addEventListener('click', () => {
            const id = ++requete;
            el('distance').textContent = 'Recherche de votre position…';
            el('oublier').hidden = false;
            navigator.geolocation.getCurrentPosition(({coords}) => {
                if (id !== requete) return;
                const trouves = sites.map(p => ({...p, distance: metres(coords, p.geometry.coordinates)}))
                    .filter(p => !rayon || p.distance <= rayon).sort((a,b) => a.distance - b.distance);
                afficher(trouves, true);
                el('distance').textContent = (trouves.length ? trouves.length + ' site(s) classé(s) par distance' : 'Aucun site situé dans ce rayon')
                    + (rayon ? ' à moins de ' + rayon / 1000 + ' km' : '') + '. Précision de votre position estimée à '
                    + Math.round(coords.accuracy) + ' m. Les sites sans position sont exclus.';
            }, () => {
                if (id !== requete) return;
                afficher(sites, false);
                el('distance').textContent = 'Position refusée ou indisponible. Vous pouvez chercher par quartier.';
            }, {timeout: 10000, maximumAge: 0});
        });
        el('oublier').addEventListener('click', () => {
            ++requete;
            afficher(sites, false);
            el('distance').textContent = 'Position effacée.';
            el('gps').focus();
        });
    } else el('distance').textContent = 'La localisation est indisponible sur cet appareil.';
    if (!el('fond')) return;
    try {
        const { dessiner } = await import('./carte/fond.js');
        carte = await dessiner(el, bloc.dataset.ecole, resume);
        carte.actualiser(selection, personnel);
    } catch {
        el('fond').parentElement.hidden = true;
        info.textContent = 'Carte indisponible sur cet appareil. Consultez la liste ci-dessous.';
    }
}

function metres({longitude, latitude}, [lon,lat]) {
    const rad = Math.PI / 180;
    const a = Math.sin((lat-latitude)*rad/2)**2 + Math.cos(latitude*rad)*Math.cos(lat*rad)*Math.sin((lon-longitude)*rad/2)**2;
    return 12742000 * Math.asin(Math.sqrt(Math.min(1,a)));
}

function resume({properties:p, distance}) {
    const carte = document.createElement('article');
    carte.className = 'panneau resultat';
    carte.dataset.resultat = p.id;
    const lien = document.createElement('a');
    lien.href = p.lien;
    lien.textContent = p.nom + (p.cours ? ' · ' + p.cours : '');
    carte.append(lien);
    const detail = document.createElement('p');
    detail.textContent = [p.lieu, p.repere, p.groupe, p.preuveTexte].filter(Boolean).join(' · ');
    carte.append(detail);
    if (distance !== undefined) {
        const km = document.createElement('strong');
        km.textContent = distance < 1000 ? Math.round(distance) + ' m' : (distance/1000).toLocaleString('fr',{maximumFractionDigits:1}) + ' km';
        carte.prepend(km);
    }
    return carte;
}
