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
            if (!reponse.ok) return reouvrir();
            racine.style.visibility = '';
        } catch {
            if (courant.signal.aborted || document.hidden) return;
            const message = document.createElement('p');
            message.textContent = 'Rétablissez la connexion pour vérifier votre accès.';
            const bouton = document.createElement('button');
            bouton.textContent = 'Réessayer';
            bouton.addEventListener('click', reouvrir);
            const zone = document.createElement('main');
            zone.append(message, bouton);
            document.body.replaceChildren(zone);
            racine.style.visibility = '';
        }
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
