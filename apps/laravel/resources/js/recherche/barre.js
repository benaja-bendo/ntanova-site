// Au téléphone, la recherche tient en une ligne : « Modifier » ouvre les champs et y place le curseur.
const recherche = document.querySelector('.an-recherche');
if (recherche) {
    const resume = recherche.querySelector('.an-resume');
    for (const lien of document.querySelectorAll('a[href="#q"]')) {
        lien.addEventListener('click', (event) => {
            event.preventDefault();
            recherche.classList.add('est-ouverte');
            const champ = recherche.querySelector('#q');
            champ.focus();
            champ.select();
        });
    }
    recherche.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || event.defaultPrevented || !recherche.classList.contains('est-ouverte')) return;
        // Sans cela, Échap viderait aussi le champ.
        event.preventDefault();
        recherche.classList.remove('est-ouverte');
        if (resume.offsetParent) resume.focus();
    });
}

const tri = document.querySelector('.tri');
if (tri) {
    tri.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || !tri.open) return;
        tri.open = false;
        tri.querySelector('summary').focus();
    });
    for (const type of ['click', 'focusin']) {
        document.addEventListener(type, (event) => {
            if (tri.open && !tri.contains(event.target)) tri.open = false;
        });
    }
}
