// Un onglet ne conserve que la dernière étape acceptée, jamais l’adresse ni un identifiant.
const cle = 'ntanova-parcours-v1';
const duree = 30 * 60 * 1000;
const etapes = new Set(['accueil', 'annuaire', 'recherche', 'carte', 'fiche', 'lieu', 'rubrique', 'contact', 'partage']);

function precedente(maintenant) {
    try {
        const valeur = sessionStorage.getItem(cle);
        if (!valeur) return null;
        const { etape, fin } = JSON.parse(valeur);
        if (fin > maintenant && fin <= maintenant + duree && etapes.has(etape)) return etape;
        sessionStorage.removeItem(cle);
    } catch { /* La navigation reste disponible sans stockage. */ }
    return null;
}

export function accord() {
    return precedente(Date.now()) !== null;
}

export function choisir(autoriser, courante, maintenant = Date.now()) {
    try {
        if (!autoriser) sessionStorage.removeItem(cle);
        else if (etapes.has(courante)) sessionStorage.setItem(cle, JSON.stringify({ etape: courante, fin: maintenant + duree }));
        else return false;
        return true;
    } catch {
        return false;
    }
}

export function etape(vers, maintenant = Date.now()) {
    const depuis = precedente(maintenant);
    if (!depuis || !choisir(true, vers, maintenant) || depuis === vers || !globalThis.fetch) return;
    fetch('/mesure', {
        method: 'POST', credentials: 'omit', referrerPolicy: 'no-referrer', keepalive: true,
        body: new URLSearchParams({ evenement: 'parcours', accord: 'oui', depuis, vers }),
    }).catch(() => {});
}
