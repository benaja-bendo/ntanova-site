// « Idée au hasard » : une envie tirée au sort, puis un lien vers les écoles de ce domaine.
const ouvrir = document.querySelector('[aria-controls="idee"]');
const idee = document.querySelector('#idee');
const pistes = [
    ['Réparer une machine', 'Mécanique et maintenance', 'mecanique-maintenance'],
    ['Soigner et accompagner', 'Santé', 'sante'],
    ['Imaginer et construire', 'Bâtiment et travaux publics', 'btp'],
    ['Travailler avec les langues', 'Lettres et langues', 'lettres-langues'],
    ['Organiser des comptes', 'Comptabilité et finance', 'comptabilite-finance'],
    ['Résoudre des problèmes sur ordinateur', 'Informatique', 'informatique'],
];
let derniere;
function proposer() {
    const autres = pistes.filter(piste => piste !== derniere);
    derniere = autres[Math.floor(Math.random() * autres.length)];
    const [question, titre, domaine] = derniere;
    idee.hidden = false;
    ouvrir.setAttribute('aria-expanded', 'true');
    idee.querySelector('strong').textContent = question + ' ?';
    idee.querySelector('a').href = '/ecoles/?domaine=' + encodeURIComponent(domaine);
    idee.querySelector('a span').textContent = 'Explorer · ' + titre;
}
function fermer() {
    idee.hidden = true;
    ouvrir.setAttribute('aria-expanded', 'false');
    ouvrir.focus();
}
ouvrir.hidden = false;
ouvrir.addEventListener('click', () => idee.hidden ? proposer() : fermer());
idee.querySelector('[data-idee=autre]').addEventListener('click', proposer);
idee.querySelector('[data-idee=fermer]').addEventListener('click', fermer);
idee.closest('section').addEventListener('keydown', event => {
    if (event.key === 'Escape' && !idee.hidden) fermer();
});
