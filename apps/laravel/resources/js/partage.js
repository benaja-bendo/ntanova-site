const champ = document.querySelector('#lien-partage');
const nom = document.querySelector('h1').textContent.trim();
const numeroFiche = document.querySelector('[data-fiche]')?.dataset.fiche;

function mesurer(evenement) {
    // L'école qui relit son aperçu ne compte pas comme une famille.
    if (!numeroFiche || document.querySelector('[data-apercu]')) return;
    const corps = new URLSearchParams({ evenement, numero: numeroFiche });
    if (window.fetch) {
        fetch('/mesure', { method: 'POST', body: corps, keepalive: true, credentials: 'omit' }).catch(() => {});
    } else if (navigator.sendBeacon) {
        navigator.sendBeacon('/mesure', corps);
    }
}

for (const lien of document.querySelectorAll('[data-mesure-contact]')) {
    lien.addEventListener('click', () => mesurer('clic_contact'));
}

for (const bouton of document.querySelectorAll('[data-copier]')) {
    const source = document.getElementById(bouton.dataset.copier);
    if (!source || !navigator.clipboard) continue;
    bouton.hidden = false;
    bouton.addEventListener('click', async () => {
        const message = bouton.closest('section, details').querySelector('[role=status]');
        try {
            const texte = source.value || [...source.children].map((li) => '• ' + li.innerText).join('\n');
            await navigator.clipboard.writeText(texte);
            message.textContent = source === champ ? 'Lien copié.' : 'Questions copiées.';
            if (source === champ) mesurer('partage_fiche');
        } catch {
            if (source.select) source.select();
            else window.getSelection()?.selectAllChildren(source);
            message.textContent = 'Copiez le texte sélectionné.';
        }
    });
}
const partager = document.querySelector('[data-partager]');
if (partager && navigator.share) {
    partager.hidden = false;
    partager.addEventListener('click', async () => {
        const selection = document.querySelector('.choix-recu h2')?.textContent;
        const date = new Intl.DateTimeFormat('fr-CG', { dateStyle: 'long', timeZone: 'Africa/Brazzaville' }).format(new Date());
        try {
            await navigator.share({
                title: nom,
                text: [nom, selection, 'Consulté le ' + date].filter(Boolean).join(' · '),
                url: champ.value,
            });
            mesurer('partage_fiche');
        } catch (error) {
            if (error.name !== 'AbortError') {
                champ.select();
                partager.closest('details').querySelector('[role=status]').textContent = 'Copiez le lien sélectionné.';
            }
        }
    });
}
const filtre = document.querySelector('.filtre-cours');
if (filtre) {
    const saisie = filtre.querySelector('input');
    const effacer = filtre.querySelector('button');
    const normaliser = (texte) => texte.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase().trim();
    const lignes = Array.from(document.querySelectorAll('[data-formation]'), (ligne) => ({
        ligne,
        texte: normaliser((ligne.parentElement.querySelector('.domaine')?.textContent || '') + ' ' + ligne.firstElementChild.textContent),
    }));
    function filtrer() {
        const mots = normaliser(saisie.value).split(/\s+/);
        let total = 0;
        for (const { ligne, texte } of lignes) {
            ligne.hidden = !mots.every((mot) => texte.includes(mot));
            if (!ligne.hidden) total++;
        }
        for (const groupe of document.querySelectorAll('.groupe-cours')) {
            groupe.hidden = !groupe.querySelector('[data-formation]:not([hidden])');
        }
        filtre.querySelector('[role=status]').textContent = total === 0 ? 'Aucune formation trouvée. ' : total + (total > 1 ? ' formations. ' : ' formation. ');
        effacer.hidden = !saisie.value;
    }
    filtre.hidden = false;
    saisie.addEventListener('input', filtrer);
    effacer.addEventListener('click', () => { saisie.value = ''; filtrer(); saisie.focus(); });
}

const dialogue = document.querySelector('.visionneuse');
if (dialogue?.showModal) {
    for (const lien of document.querySelectorAll('[data-photo]')) {
        lien.addEventListener('click', (event) => {
            if (event.ctrlKey || event.metaKey || event.shiftKey) return;
            event.preventDefault();
            const image = dialogue.querySelector('img');
            image.src = lien.href;
            image.alt = lien.querySelector('img')?.alt || lien.textContent.trim();
            dialogue.showModal();
        });
    }
}
const rubriques = document.querySelectorAll('.sections a');
function selectionner() {
    for (const lien of rubriques) lien.toggleAttribute('aria-current', lien.hash === location.hash);
}
window.addEventListener('hashchange', selectionner);
selectionner();

try {
    const choix = JSON.parse(sessionStorage.getItem('nt-retour'));
    if (choix?.numero === document.querySelector('[data-fiche]').dataset.fiche && Date.now()-choix.date < 900000) {
        const url = new URL(choix.url);
        if (url.origin === location.origin && url.pathname === '/ecoles/') {
            const retour = document.querySelector('[data-retour]');
            retour.href = url.href;
            retour.textContent = url.searchParams.has('ecole') ? 'Retour à la carte' : 'Retour aux résultats';
        }
    } else sessionStorage.removeItem('nt-retour');
} catch { /* La navigation normale reste disponible. */ }
