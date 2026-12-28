// « Idée au hasard » : une envie tirée au sort, puis la page de ce domaine. Les idées viennent de l’orientation.
const ouvrir = document.querySelector('[aria-controls="idee"]');
const idee = document.querySelector('#idee');
const pistes = JSON.parse(idee.dataset.idees);
let derniere;
function proposer() {
    const autres = pistes.filter(piste => piste !== derniere);
    derniere = autres[Math.floor(Math.random() * autres.length)];
    const { envie, titre, lien } = derniere;
    idee.hidden = false;
    ouvrir.setAttribute('aria-expanded', 'true');
    idee.querySelector('strong').textContent = envie + ' ?';
    idee.querySelector('a').href = lien;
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
