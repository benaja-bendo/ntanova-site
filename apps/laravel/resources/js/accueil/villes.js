// « Explorer par ville » : la liste et le dessin désignent le même lieu, et leurs nombres suivent les mots cherchés.
const section = document.querySelector('.explorer');

if (section) {
    // Un survol ou un focus marque la ville aux deux endroits.
    const lieux = [...section.querySelectorAll('[data-lieu]')];
    for (const type of ['pointerover', 'pointerout', 'focusin', 'focusout']) {
        section.addEventListener(type, (event) => {
            const lien = event.target.closest('[data-lieu]');
            if (!lien || lien.contains(event.relatedTarget)) return;
            const actif = type === 'pointerover' || type === 'focusin';
            for (const autre of lieux) {
                if (autre.dataset.lieu === lien.dataset.lieu) autre.classList.toggle('est-lie', actif);
            }
        });
    }

    // Les points du dessin battent une fois, quand on arrive dessus.
    const dessin = section.querySelector('.dessin-congo');
    if (dessin && 'IntersectionObserver' in window) {
        const observateur = new IntersectionObserver(([entree]) => {
            if (!entree.isIntersecting) return;
            observateur.disconnect();
            dessin.classList.add('visible');
        });
        observateur.observe(dessin);
    }

    const champ = document.querySelector('#q');
    const filtre = section.querySelector('.filtre-villes');
    const carte = section.querySelector('[data-carte]');
    const initial = lieux.map((lien) => ({
        lien,
        cache: lien.hasAttribute('hidden'),
        adresse: lien.getAttribute('href'),
        nombre: lien.querySelector('[data-nombre]')?.textContent,
        nom: lien.getAttribute('aria-label'),
    }));
    const adresseCarte = carte.getAttribute('href');
    let attente, requete;
    let applique = ''; // les mots auxquels les nombres affichés répondent

    function retablir() {
        applique = '';
        filtre.hidden = true;
        section.classList.remove('sans-ville');
        carte.setAttribute('href', adresseCarte);
        for (const { lien, cache, adresse, nombre, nom } of initial) {
            lien.toggleAttribute('hidden', cache);
            lien.setAttribute('href', adresse);
            if (nombre) lien.querySelector('[data-nombre]').textContent = nombre;
            else lien.setAttribute('aria-label', nom);
        }
    }

    function filtrer(mots, villes) {
        applique = mots;
        for (const { lien } of initial) {
            const total = villes[lien.dataset.cle] ?? 0;
            const libelle = total + (total > 1 ? ' résultats' : ' résultat');
            lien.toggleAttribute('hidden', !total);
            const cleFiltre = lien.dataset.critere || 'ville';
            lien.setAttribute('href', '/ecoles/?' + new URLSearchParams({ q: mots, [cleFiltre]: lien.dataset.ville }));
            const nombre = lien.querySelector('[data-nombre]');
            if (nombre) nombre.textContent = libelle;
            else lien.setAttribute('aria-label', lien.dataset.ville + ' · ' + libelle);
        }
        carte.setAttribute('href', '/ecoles/?' + new URLSearchParams({ q: mots, vue: 'carte' }));
        const vide = !Object.keys(villes).length;
        section.classList.toggle('sans-ville', vide);
        filtre.querySelector('span').textContent = (vide ? 'Aucun résultat' : 'Résultats') + ' pour « ' + mots + ' »';
        filtre.hidden = false;
    }

    async function suivre() {
        clearTimeout(attente);
        requete?.abort();
        const mots = champ.value.trim();
        if (!mots) return retablir();
        // Le champ quitté redit les mêmes mots : rien ne doit bouger sous l’appui en cours.
        if (mots === applique) return;
        const controle = new AbortController();
        requete = controle;
        try {
            const reponse = await fetch('/villes.json?' + new URLSearchParams({ q: mots }), { signal: controle.signal, cache: 'no-store' });
            if (!reponse.ok) return retablir();
            const { villes } = await reponse.json();
            if (!controle.signal.aborted) filtrer(mots, villes);
        } catch {
            // Sans réseau, les nombres de toutes les fiches reviennent plutôt que de rester périmés.
            if (!controle.signal.aborted) retablir();
        }
    }

    champ.addEventListener('input', () => {
        clearTimeout(attente);
        attente = setTimeout(suivre, 300);
    });
    champ.addEventListener('change', suivre);
    filtre.querySelector('button').addEventListener('click', () => {
        champ.value = '';
        suivre();
        section.querySelector('h2').focus({ preventScroll: true });
    });
    // Au retour sur la page, le navigateur peut avoir gardé les mots tapés.
    if (champ.value) suivre();
}
