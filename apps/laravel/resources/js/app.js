// Une page privée peut revenir depuis la mémoire de navigation, même avec Cache-Control: no-store.
const preuve = document.querySelector('meta[name=csrf-token]')?.content;
if (preuve) {
    const racine = document.documentElement;
    let controle;
    const masquer = () => {
        controle?.abort();
        racine.style.visibility = 'hidden';
    };
    const reouvrir = () => location.replace(location.pathname + location.search);
    // Masquer le dossier sans le détruire : une saisie en cours survit à une coupure.
    let retablir;
    const suspendre = () => {
        if (retablir) return;
        const dossier = [...document.body.children].map((element) => [element, element.style.display]);
        dossier.forEach(([element]) => (element.style.display = 'none'));
        const message = document.createElement('p');
        message.textContent = 'Rétablissez la connexion pour vérifier votre accès.';
        const bouton = document.createElement('button');
        bouton.textContent = 'Réessayer';
        bouton.addEventListener('click', () => verifier());
        const zone = document.createElement('main');
        zone.append(message, bouton);
        document.body.append(zone);
        retablir = () => {
            zone.remove();
            dossier.forEach(([element, affichage]) => (element.style.display = affichage));
            retablir = undefined;
        };
    };
    const verifier = async () => {
        controle?.abort();
        const courant = new AbortController();
        controle = courant;
        try {
            const reponse = await fetch(location.href, {
                method: 'HEAD', cache: 'no-store', redirect: 'manual', signal: courant.signal,
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': preuve },
            });
            if (courant.signal.aborted || document.hidden) return;
            // Une panne du service ne dit rien des droits. Un refus ou une redirection recharge la page.
            if (reponse.status >= 500) suspendre();
            else if (!reponse.ok) return reouvrir();
            else retablir?.();
        } catch {
            if (courant.signal.aborted || document.hidden) return;
            suspendre();
        }
        racine.style.visibility = '';
    };
    window.addEventListener('pagehide', masquer);
    window.addEventListener('pageshow', (e) => {
        if (e.persisted) reouvrir();
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) masquer();
        else verifier();
    });
}
