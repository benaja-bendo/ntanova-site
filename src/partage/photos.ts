/** Traitement à la construction : aucun original ou métadonnée n’est copié dans le site. */
import { FORMATS_ENSEIGNE } from '../modele/fiche-mince';
import sharp from 'sharp';
import { BUDGET_PHOTO_PUBLIQUE } from '../modele/photos-publiques';
export async function photoPourLeSite(source: Uint8Array): Promise<Uint8Array> {
  if (source.length > 2097152) throw new Error('Photo publique trop lourde à la source.');
  for (const largeur of [720, 480, 320, 200]) {
    for (const quality of [70, 50, 30]) {
      const image = await sharp(source, { limitInputPixels: 20000000 })
        .rotate()
        .resize({
          width: largeur,
          height: Math.round((largeur * 2) / 3),
          fit: 'inside',
          withoutEnlargement: true,
        })
        .webp({ quality })
        .toBuffer();
      if (image.length <= BUDGET_PHOTO_PUBLIQUE) return new Uint8Array(image);
    }
  }
  throw new Error('La photo ne tient pas dans le budget de la fiche.');
}

/**
 * v2 (13/11) : une image publique réduite à la taille de son usage (couverture, vignette, logo), sous son budget. On baisse la
 * qualité, puis la taille ; une image qui ne passerait jamais arrête la construction plutôt que d'alourdir la page.
 */
export async function mediaPourLeSite(
  source: Uint8Array,
  format: { largeur: number; hauteur: number; budget: number },
  carre = false,
): Promise<Uint8Array> {
  if (source.length > 4194304) throw new Error('Image publique trop lourde à la source.');
  for (const echelle of [1, 0.8, 0.6, 0.45]) {
    const largeur = Math.round(format.largeur * echelle);
    const hauteur = Math.round(format.hauteur * echelle);
    for (const quality of [72, 55, 40, 28]) {
      const image = await sharp(source, { limitInputPixels: 20000000 })
        .rotate()
        .resize({
          width: largeur,
          height: hauteur,
          fit: carre ? 'cover' : 'inside',
          withoutEnlargement: !carre,
        })
        .webp({ quality })
        .toBuffer();
      if (image.length <= format.budget) return new Uint8Array(image);
    }
  }
  throw new Error('L’image ne tient pas dans le budget de la fiche.');
}

/**
 * Lot 4 (16/11) : une photo prise en hauteur se montre entière sur le fond pierre de la couverture, au lieu d'être coupée en
 * bandeau. Lu à la construction, l'orientation de l'appareil comprise.
 */
export async function estEnHauteur(source: Uint8Array): Promise<boolean> {
  const { width, height, orientation } = await sharp(source, {
    limitInputPixels: 20000000,
  }).metadata();
  if (!width || !height) return false;
  const tournee = (orientation ?? 1) >= 5;
  return tournee ? width > height : height > width;
}

async function decliner(source: Uint8Array) {
  return {
    portrait: await estEnHauteur(source),
    fiche: await photoPourLeSite(source),
    carree: await mediaPourLeSite(source, FORMATS_ENSEIGNE.carree, true),
    large: await mediaPourLeSite(source, FORMATS_ENSEIGNE.large, true),
  };
}

// Une construction Astro traverse les fiches et les formats en plusieurs passes.
// Conserver les premières entrées évite de tout évincer à chaque passe.
// 512 × (32 + 6 + 12) Kio = 25 Mio de WebP au plus, hors traitements en cours.
// Au-delà, seule la dernière enseigne supplémentaire sert aux vignettes adjacentes.
export function preparerEnseignes(lire: (id: string) => Promise<Uint8Array>) {
  const cache = new Map<string, ReturnType<typeof decliner>>();
  let derniere: string | undefined;
  return (id: string) => {
    const connue = cache.get(id);
    if (connue) return connue;
    if (cache.size >= 511) {
      if (derniere !== undefined) cache.delete(derniere);
      derniere = id;
    }
    const formats = lire(id).then(decliner);
    cache.set(id, formats);
    return formats;
  };
}
