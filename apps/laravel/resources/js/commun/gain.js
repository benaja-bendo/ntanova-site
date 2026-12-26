// La phrase dit toujours ce qui sera compté, même quand la case ou le montant change. Le serveur relit tout.
const argent = (n) => String(n).replace(/\B(?=(\d{3})+$)/g, '\u00a0') + '\u00a0FCFA';

export function phraseDuGain(cible, compte, montant) {
    if (!compte) return 'Rien ne sera compté.';
    const chiffres = montant.replace(/\s/g, '');
    return /^[1-9]\d*$/.test(chiffres) ? `${argent(chiffres)} seront comptés ${cible}.` : 'Écris un montant en chiffres.';
}

export function suivreLeGain(page) {
    const bloc = page.querySelector('[data-gain]');
    if (!bloc) return;
    const phrase = bloc.querySelector('[data-gain-dit] strong');
    bloc.addEventListener('input', () => {
        phrase.textContent = phraseDuGain(bloc.dataset.gain, bloc.querySelector('[name=crediter_relais]').checked, bloc.querySelector('[name=montant_relais]').value);
    });
}
