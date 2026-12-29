// La carte et la liste désignent la même école : l’aperçu d’un point, sa ligne, et le survol de l’une à l’autre.

const trace = (nom) => document.querySelector('[data-trace="' + nom + '"]')?.content.cloneNode(true) ?? '';
const ligneDe = (id) => document.getElementById('site-' + id);

function element(nom, contenu, classe) {
    const cree = document.createElement(nom);
    cree.append(...[contenu].flat().filter(Boolean));
    if (classe) cree.className = classe;
    return cree;
}

/** Le logo de l’établissement, entier. Il ne part du serveur qu’avec la ligne qui le montre. */
function logo(adresse) {
    const image = element('img');
    Object.assign(image, { loading: 'lazy', alt: '', width: 52, height: 52, src: adresse });
    const cadre = element('span', image, 'logo-ligne');
    cadre.ariaHidden = 'true';
    return cadre;
}

/** La ligne d’une école qui n’est pas forcément dans la page : mêmes mots que la liste. */
export function ligneEcole({ properties: p, distance }, gestes = []) {
    const nom = element('a', p.nom);
    nom.href = p.lien;
    const titre = element('div', element('h3', nom), 'nom-resultat');
    const corps = element('div', titre, 'ligne-corps');
    if (distance !== undefined) {
        const valeur = distance < 1000 ? Math.round(distance) + ' m' : (distance / 1000).toLocaleString('fr', { maximumFractionDigits: 1 }) + ' km';
        corps.append(element('strong', valeur + ' à vol d’oiseau'));
    }
    if (p.lieu) corps.append(element('p', p.lieu, 'ligne-lieu'));
    for (const texte of [[p.cours, p.groupe].filter(Boolean).join(' · ') || p.niveaux.join(' · '), p.repere]) {
        if (texte) corps.append(element('p', texte));
    }
    // La même pastille et le même emblème que dans la liste : leurs modèles viennent de la page.
    const modele = (motif) => document.querySelector('template' + motif)?.content.cloneNode(true);
    const pastille = modele('[data-pastille="' + p.niveau + '"]');
    if (pastille) titre.append(pastille);
    corps.append(element('span', 'nº ' + p.id, 'hors-ecran'));
    corps.append(element('p', p.preuveTexte, p.approximatif ? 'ligne-mentions a-preciser' : 'hors-ecran'));
    if (gestes.length) corps.append(element('div', gestes, 'actions'));
    const ligne = element('article', [p.logo ? logo(p.logo) : modele('[data-embleme="' + p.embleme + '"]'), corps], 'ligne-ecole');
    ligne.dataset.resultat = p.id;
    ligne.dataset.page = p.page;
    return ligne;
}

/** Une école sans point : son nom, son lieu, et de quoi la retrouver au retour de sa fiche. */
export function ligneSansPoint(p) {
    const nom = element('a', p.nom);
    nom.href = p.lien;
    const lieu = [p.lieu, p.repere].filter(Boolean).join(' · ');
    const ligne = element('li', [nom, lieu && ' — ' + lieu]);
    Object.assign(ligne.dataset, { resultat: p.id, page: p.page, sansPoint: '' });
    return ligne;
}

/** Mène à la ligne d’une école, dans cette page ou dans celle où elle se trouve. */
function versLaLigne({ properties: p }) {
    const lien = element('a', [trace('liste'), 'Voir dans la liste'], 'lien-icone');
    const url = new URL(document.querySelector('[data-vers-carte]').href);
    url.searchParams.set('ecole', p.id);
    if (p.page > 1) url.searchParams.set('page', p.page);
    else url.searchParams.delete('page');
    url.hash = 'site-' + p.id;
    lien.href = url;
    lien.addEventListener('click', (event) => {
        const ligne = ligneDe(p.id);
        if (!ligne) return;
        event.preventDefault();
        ligne.scrollIntoView({ block: 'center' });
        ligne.querySelector('h3 a').focus({ preventScroll: true });
    });
    return lien;
}

/** L’aperçu, sous la carte : jamais posé sur le point qu’il décrit. */
export function apercu(bloc) {
    return {
        montrer(points, fermer) {
            const bouton = element('button', [trace('fermer'), element('span', 'Fermer l’aperçu', 'hors-ecran')], 'apercu-fermer');
            bouton.type = 'button';
            bouton.addEventListener('click', fermer);
            bloc.replaceChildren(bouton, ...points.map((point) => {
                const fiche = element('a', ['Voir la fiche', trace('fleche')], 'lien-icone');
                fiche.href = point.properties.lien;
                return ligneEcole(point, [fiche, versLaLigne(point)]);
            }));
            bloc.hidden = false;
        },
        dire(texte) {
            bloc.replaceChildren(element('p', texte, 'note'));
            bloc.hidden = false;
        },
        vider() {
            bloc.hidden = true;
            bloc.replaceChildren();
        },
    };
}

/** Relie les lignes au plan : survol et focus montrent, « Situer » choisit. Rien ne déplace la carte au passage. */
export function suivreLaListe({ survoler, situer }) {
    const liste = document.querySelector('[data-liste]');
    for (const type of ['pointerover', 'pointerout', 'focusin', 'focusout']) {
        liste.addEventListener(type, (event) => {
            const ligne = event.target.closest('[data-resultat]');
            if (!ligne || ligne.contains(event.relatedTarget)) return;
            survoler(type === 'pointerover' || type === 'focusin' ? ligne.dataset.resultat : null);
        });
    }
    liste.addEventListener('click', (event) => {
        const lien = event.target.closest('[data-situer]');
        if (!lien || event.metaKey || event.ctrlKey || event.shiftKey) return;
        // Tant que la carte n’est pas prête, le lien ordinaire l’ouvre sur ce site.
        if (situer(lien.closest('[data-resultat]').dataset.resultat)) event.preventDefault();
    });
    const marquer = (classe) => (ids) => {
        for (const ligne of liste.querySelectorAll('.' + classe)) ligne.classList.remove(classe);
        for (const id of ids) ligneDe(id)?.classList.add(classe);
    };
    const marquerChoix = marquer('est-choisie');
    const versListe = document.querySelector('[data-vers-liste]');
    return {
        lier: marquer('est-liee'),
        choisir(points) {
            marquerChoix(points.map((point) => point.id));
            // « Liste » emporte la sélection, à la page où se trouve sa ligne.
            const url = new URL(versListe.href);
            const p = points[0]?.properties;
            url.hash = p ? 'site-' + p.id : '';
            for (const [cle, valeur] of [['ecole', p?.id], ['vue', p && 'liste'], ['page', p ? p.page > 1 && p.page : url.searchParams.get('page')]]) {
                if (valeur) url.searchParams.set(cle, valeur);
                else url.searchParams.delete(cle);
            }
            versListe.href = url;
        },
    };
}
