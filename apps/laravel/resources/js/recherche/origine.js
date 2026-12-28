// D’où vient le lecteur d’une fiche. L’annuaire le note au clic, la fiche le relit : dans cet onglet seulement.
const CLE = 'nt-retour';
const DUREE = 15 * 60 * 1000;

/** La liste de tout l’annuaire ou celle d’un lieu, jamais une fiche : son adresse finit par le numéro. */
const estUneListe = (chemin) => /^\/ecoles\/(?:[a-z0-9-]+\/)*$/.test(chemin) && !/-\d{6}\/$/.test(chemin);

/** Au clic, dans l’annuaire. Sans adresse, on oublie : cette fiche ne vient pas d’une recherche. */
export function noterOrigine(numero, url) {
    try {
        if (url) sessionStorage.setItem(CLE, JSON.stringify({ numero, url, date: Date.now() }));
        else sessionStorage.removeItem(CLE);
    } catch { /* Stockage refusé : le lien « Écoles » et le retour du navigateur restent. */ }
}

/**
 * Dans la fiche. Chaque visite garde sa propre origine dans son entrée d’historique : la même école, ouverte depuis
 * deux recherches, revient chaque fois à la bonne. Le stockage est réécrit pour la page suivante de la même fiche.
 */
export function lireOrigine(numero) {
    try {
        const visite = history.state?.[CLE];
        const choix = visite ?? JSON.parse(sessionStorage.getItem(CLE));
        if (choix?.numero !== numero || (!visite && Date.now() - choix.date > DUREE)) return null;
        const url = new URL(choix.url);
        if (url.origin !== location.origin || !estUneListe(url.pathname)) return null;
        history.replaceState({ ...history.state, [CLE]: choix }, '');
        noterOrigine(numero, choix.url);
        return url;
    } catch {
        return null;
    }
}
