// Une photo de téléphone pèse plusieurs mégaoctets ; le serveur n'en garde que 1 280 px. Elle est donc réduite avant de partir.
// Au moindre doute, la photo choisie part telle quelle : le serveur contrôle ce qu'il reçoit et reste seul juge.
export const COTE = 1600;
export const LEGERE = 400 * 1024;
// La limite du serveur : au-delà, ouvrir l'image demanderait trop de mémoire à un téléphone simple.
const PIXELS = 24_000_000;
const PATIENCE = 15_000;

/** La plus grande taille qui tient dans le côté demandé, sans jamais agrandir. */
export const taille = (largeur, hauteur, cote = COTE) => {
    const rapport = Math.min(1, cote / Math.max(largeur, hauteur));
    return [Math.max(1, Math.round(largeur * rapport)), Math.max(1, Math.round(hauteur * rapport))];
};

// Le navigateur redresse la photo en l'ouvrant. S'il ne sait pas le faire, on n'y touche pas : elle partirait couchée.
const redresse = () => globalThis.CSS?.supports?.('image-orientation', 'from-image') ?? false;

const redessiner = async (fichier) => {
    const url = URL.createObjectURL(fichier);
    const toile = document.createElement('canvas');
    try {
        const image = new Image();
        image.src = url;
        await image.decode();
        if (image.naturalWidth * image.naturalHeight > PIXELS) return null;
        [toile.width, toile.height] = taille(image.naturalWidth, image.naturalHeight);
        const dessin = toile.getContext('2d', { willReadFrequently: true });
        dessin.imageSmoothingQuality = 'high';
        dessin.drawImage(image, 0, 0, toile.width, toile.height);
        // Un PNG ou un WebP peut être transparent : le JPEG le noircirait.
        return await new Promise((suite) => { toile.toBlob(suite, fichier.type === 'image/jpeg' ? 'image/jpeg' : 'image/webp', 0.85); });
    } finally {
        // Safari ne rend la mémoire d'une toile qu'une fois vidée.
        toile.width = toile.height = 0;
        URL.revokeObjectURL(url);
    }
};

/** Le fichier à envoyer : réduit s'il y gagne vraiment, sinon celui qui a été choisi. Ne lève jamais d'erreur. */
export const reduire = async (fichier, { dessiner = redessiner, sait = redresse, patience = PATIENCE } = {}) => {
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(fichier.type) || fichier.size <= LEGERE || !sait()) return fichier;
    let attente;
    try {
        const image = await Promise.race([dessiner(fichier), new Promise((suite) => { attente = setTimeout(suite, patience); })]);
        const extension = { 'image/jpeg': 'jpg', 'image/webp': 'webp', 'image/png': 'png' }[image?.type];
        if (!extension || !image.size || image.size >= fichier.size * 0.9) return fichier;
        return new File([image], `${fichier.name.replace(/\.[^.]*$/, '')}.${extension}`, { type: image.type });
    } catch {
        return fichier;
    } finally {
        clearTimeout(attente);
    }
};
