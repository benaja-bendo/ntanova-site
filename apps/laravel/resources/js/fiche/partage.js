import { mesurer } from './mesure';

// Un appui ouvre le partage du téléphone ; sans lui, le lien est copié ; sinon il reste affiché et sélectionné.
// Le lien vient de Laravel : le bon campus et le bon choix, jamais la recherche d’où l’on arrive.
const bloc = document.querySelector('.partage');
const champ = bloc?.querySelector('input');
const message = bloc?.querySelector('[role=status]');
let enCours = false;

function aCopier(texte) {
    bloc.open = true;
    champ.focus({ preventScroll: true });
    champ.select();
    message.textContent = texte;
}

async function copier() {
    bloc.open = true;
    try {
        await navigator.clipboard.writeText(champ.value);
        message.textContent = 'Lien copié.';
        mesurer('partage_fiche');
    } catch {
        aCopier('Copiez le lien sélectionné.');
    }
}

async function partager() {
    const nom = document.querySelector('h1').textContent.trim();
    const selection = document.querySelector('.choix-recu h2')?.textContent;
    const date = new Intl.DateTimeFormat('fr-CG', { dateStyle: 'long', timeZone: 'Africa/Brazzaville' }).format(new Date());
    try {
        await navigator.share({ title: nom, text: [nom, selection, 'Consulté le ' + date].filter(Boolean).join(' · '), url: champ.value });
        mesurer('partage_fiche');
    } catch (erreur) {
        // Annuler n’est pas une panne : rien ne s’affiche.
        if (erreur.name !== 'AbortError') await copier();
    }
}

bloc?.querySelector('summary').addEventListener('click', async (event) => {
    // Un double appui n’ouvre pas deux feuilles, et ne referme pas le lien à peine montré.
    if (enCours || !bloc.open) event.preventDefault();
    if (enCours || bloc.open) return;
    enCours = true;
    await (navigator.share ? partager() : copier());
    setTimeout(() => { enCours = false; }, 400);
});
// Sur le document : Safari ne donne pas le focus au bouton touché.
if (bloc) document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape' || !bloc.open) return;
    bloc.open = false;
    bloc.querySelector('summary').focus();
});
