// Une page privée peut revenir depuis la mémoire de navigation, même avec Cache-Control: no-store.
const preuve = document.querySelector('meta[name=csrf-token]')?.content;
const modele = document.querySelector('template#coupure');
if (preuve && modele) {
    const racine = document.documentElement;
    // Passé trois secondes, une page masquée passe pour une page cassée.
    const patience = 2500;
    let controle, minuteur, coupure, champ;
    const masquer = () => {
        controle?.abort();
        clearTimeout(minuteur);
        if (racine.style.visibility !== 'hidden') champ = document.activeElement;
        racine.style.visibility = 'hidden';
    };
    const dire = (attente) => {
        const bouton = coupure.querySelector('button');
        bouton.disabled = attente;
        bouton.textContent = attente ? 'Vérification…' : 'Réessayer';
    };
    // Le message se pose sur le dossier masqué, sans le détruire : une saisie en cours survit à une coupure.
    const suspendre = () => {
        clearTimeout(minuteur);
        racine.style.visibility = 'hidden';
        if (!coupure) {
            coupure = modele.content.firstElementChild.cloneNode(true);
            coupure.querySelector('button').addEventListener('click', verifier);
            document.body.append(coupure);
        }
        dire(false);
        coupure.querySelector('button').focus({ preventScroll: true });
    };
    const retablir = () => {
        clearTimeout(minuteur);
        coupure?.remove();
        coupure = undefined;
        racine.style.visibility = '';
        champ?.focus({ preventScroll: true });
    };
    const patienter = () => {
        clearTimeout(minuteur);
        minuteur = setTimeout(suspendre, patience);
    };
    const reouvrir = () => {
        racine.dataset.quitter = '';
        location.replace(location.pathname + location.search);
    };
    const verifier = async () => {
        controle?.abort();
        const courant = new AbortController();
        controle = courant;
        if (coupure) dire(true);
        // La demande continue après le message : une réponse tardive ramène la page.
        patienter();
        let reponse;
        try {
            reponse = await fetch(location.href, {
                method: 'HEAD', cache: 'no-store', redirect: 'manual', signal: courant.signal,
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': preuve },
            });
        } catch {
            reponse = undefined;
        }
        if (courant.signal.aborted || document.hidden) return;
        if (reponse?.ok) retablir();
        // Une panne ou une affluence ne dit rien des droits. Un refus ou une redirection recharge la page :
        // elle peut tarder elle aussi, le délai court toujours.
        else if (!reponse || reponse.status >= 500 || reponse.status === 429) suspendre();
        else reouvrir();
    };
    window.addEventListener('pagehide', masquer);
    window.addEventListener('pageshow', (e) => {
        if (!e.persisted) return;
        patienter();
        // `public.js` recharge la page : elle est relue au serveur, puis rouverte là où on l'avait laissée.
    });
    window.addEventListener('online', () => {
        if (coupure) verifier();
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) masquer();
        else verifier();
    });
}
