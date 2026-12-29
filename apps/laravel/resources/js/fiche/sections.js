// Sommaire fluide de la fiche : soulignement glissant, suivi de lecture, colonne Adresse intelligente et éclairage d’arrivée.
const barre = document.querySelector('.sections');
const piste = barre?.querySelector('.cadre');
const liens = [...(barre?.querySelectorAll('a[href^="#"]') ?? [])];
const corps = document.querySelector('.fiche-corps');

if (barre && piste && liens.length > 0) {
    const preferenceReduite = window.matchMedia('(prefers-reduced-motion: reduce)');
    const cibles = liens
        .map((lien) => {
            const id = lien.hash.slice(1);
            const section = id ? document.getElementById(id) : null;
            return section ? { id, lien, section, dansAside: Boolean(section.closest('aside')) } : null;
        })
        .filter(Boolean);

    const parId = new Map(cibles.map((item) => [item.id, item]));
    let verrouScroll = false;
    let minuteurVerrou = 0;
    let positionVerrouAside = null;
    let frameScroll = 0;

    const estDeuxColonnes = () => {
        if (!corps) return false;
        return getComputedStyle(corps).gridTemplateColumns.trim().split(/\s+/).length > 1;
    };

    const centrerOngletHorizontalement = (lien) => {
        if (piste.scrollWidth <= piste.clientWidth + 1) return;
        const rPiste = piste.getBoundingClientRect();
        const rLien = lien.getBoundingClientRect();
        const marge = 40;
        let cibleScroll = null;
        if (rLien.left < rPiste.left + marge) {
            cibleScroll = piste.scrollLeft - (rPiste.left + marge - rLien.left);
        } else if (rLien.right > rPiste.right - marge) {
            cibleScroll = piste.scrollLeft + (rLien.right - (rPiste.right - marge));
        }
        if (cibleScroll !== null) {
            piste.scrollTo({
                left: Math.max(0, cibleScroll),
                behavior: preferenceReduite.matches ? 'auto' : 'smooth',
            });
        }
    };

    const activer = (lienActif) => {
        if (!lienActif || lienActif.getAttribute('aria-current') === 'location') return;
        for (const { lien } of cibles) {
            if (lien === lienActif) lien.setAttribute('aria-current', 'location');
            else lien.removeAttribute('aria-current');
        }
        centrerOngletHorizontalement(lienActif);
    };

    const illuminer = (section) => {
        section.removeAttribute('data-visee');
        void section.offsetWidth;
        section.setAttribute('data-visee', '');
        const nettoyer = () => section.removeAttribute('data-visee');
        if (preferenceReduite.matches) {
            window.setTimeout(nettoyer, 900);
        } else {
            section.addEventListener('animationend', nettoyer, { once: true });
        }
    };

    const libererVerrou = () => {
        verrouScroll = false;
        window.clearTimeout(minuteurVerrou);
    };

    const allerA = (id, { animer = true, mettreUrl = true } = {}) => {
        const entree = parId.get(id);
        if (!entree) return;

        const { lien, section, dansAside } = entree;
        activer(lien);

        const basBarre = barre.getBoundingClientRect().bottom;
        const rect = section.getBoundingClientRect();
        const dejaSousLesYeux = estDeuxColonnes()
            && dansAside
            && rect.top >= basBarre + 6
            && rect.bottom <= window.innerHeight - 8;

        if (dejaSousLesYeux) {
            // Sur ordinateur, la carte Adresse/Sites est déjà sous les yeux : on l’éclaire sans brusquer le défilement.
            positionVerrouAside = window.scrollY;
            illuminer(section);
        } else {
            positionVerrouAside = null;
            verrouScroll = true;
            window.clearTimeout(minuteurVerrou);
            minuteurVerrou = window.setTimeout(libererVerrou, 850);
            section.scrollIntoView({
                behavior: animer && !preferenceReduite.matches ? 'smooth' : 'auto',
                block: 'start',
            });
            illuminer(section);
        }

        if (mettreUrl) {
            const url = `${window.location.pathname}${window.location.search}#${id}`;
            if (window.location.hash !== `#${id}`) {
                history.replaceState(null, '', url);
            }
        }
    };

    const suivreLecture = () => {
        frameScroll = 0;
        barre.classList.toggle('est-collee', barre.getBoundingClientRect().top <= 1);

        if (verrouScroll) return;
        if (positionVerrouAside !== null) {
            if (Math.abs(window.scrollY - positionVerrouAside) < 36) return;
            positionVerrouAside = null;
        }

        const deuxColonnes = estDeuxColonnes();
        const eligibles = deuxColonnes ? cibles.filter((c) => !c.dansAside) : cibles;
        if (eligibles.length === 0) return;

        const repere = barre.getBoundingClientRect().bottom + 36;
        let choisie = eligibles[0];

        if (window.scrollY + window.innerHeight >= document.documentElement.scrollHeight - 24) {
            choisie = eligibles[eligibles.length - 1];
        } else {
            for (const item of eligibles) {
                if (item.section.getBoundingClientRect().top <= repere) {
                    choisie = item;
                }
            }
        }

        activer(choisie.lien);
    };

    const planifierSuivi = () => {
        if (!frameScroll) frameScroll = window.requestAnimationFrame(suivreLecture);
    };

    for (const { id, lien } of cibles) {
        lien.addEventListener('click', (event) => {
            if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            allerA(id, { animer: true, mettreUrl: true });
        });
    }

    // Les liens internes de la fiche (#frais, #cours, #lieu…) profitent de la même fluidité.
    document.querySelector('article.fiche')?.addEventListener('click', (event) => {
        const lien = event.target.closest('a[href^="#"]');
        if (!lien || barre.contains(lien)) return;
        const id = lien.hash.slice(1);
        if (!parId.has(id)) return;
        event.preventDefault();
        allerA(id, { animer: true, mettreUrl: true });
    });

    window.addEventListener('scroll', planifierSuivi, { passive: true });
    window.addEventListener('resize', planifierSuivi, { passive: true });
    window.addEventListener('scrollend', () => {
        if (verrouScroll) {
            libererVerrou();
            suivreLecture();
        }
    });
    window.addEventListener('hashchange', () => {
        const id = window.location.hash.slice(1);
        if (parId.has(id)) activer(parId.get(id).lien);
    });

    const initial = window.location.hash.slice(1);
    if (initial && parId.has(initial)) {
        activer(parId.get(initial).lien);
        illuminer(parId.get(initial).section);
    } else {
        suivreLecture();
    }
}
