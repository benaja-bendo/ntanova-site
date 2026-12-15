/** Traitement à la construction : aucun original ou métadonnée n’est copié dans le site. */
import { FORMATS_ENSEIGNE } from '../modele/fiche-mince';
import sharp from 'sharp';
import { BUDGET_PHOTO_PUBLIQUE } from '../modele/photos-publiques';
import { FORMATS_MEDIA, type FormatMedia } from '../modele/vitrine';
import { preparerVariantes, type OptionsVariantes, type Variantes } from './variantes';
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

/** Les trois WebP d'une enseigne et son orientation, en une lecture (ticket 309). */
export async function declinerEnseigne(source: Uint8Array): Promise<Variantes> {
  return {
    portrait: await estEnHauteur(source),
    fichiers: {
      fiche: await photoPourLeSite(source),
      carree: await mediaPourLeSite(source, FORMATS_ENSEIGNE.carree, true),
      large: await mediaPourLeSite(source, FORMATS_ENSEIGNE.large, true),
    },
  };
}
const FORMES_ENSEIGNE = ['fiche', 'carree', 'large'] as const;
interface FormesEnseigne {
  portrait: boolean;
  fiche: Uint8Array;
  carree: Uint8Array;
  large: Uint8Array;
}

/** Lot 3a (ticket 314) : toutes les variantes demandées d'une image publique, depuis une seule lecture de sa source. */
export async function declinerMedia(
  source: Uint8Array,
  formats: readonly string[],
): Promise<Variantes> {
  const fichiers: Record<string, Uint8Array> = {};
  for (const f of formats) {
    const format = f as FormatMedia;
    if (!(format in FORMATS_MEDIA)) throw new Error('Format d’image inconnu.');
    fichiers[format] = await mediaPourLeSite(
      source,
      FORMATS_MEDIA[format],
      format === 'logo' || format === 'carree',
    );
  }
  return { fichiers, portrait: false };
}

/** La miniature posée par l'administration suffit quand aucun grand format n'est demandé ; sinon l'original sert à tous. */
export const miniatureSuffit = (formats: readonly string[]) =>
  formats.every((f) => f === 'vignette' || f === 'logo' || f === 'carree');

// Une préparation par enseigne et par construction (ticket 309) ; avec un dépôt, une par version autorisée (ticket 314). Avec la
// lecture de version, chaque rendu relit le droit pour la fiche qui attend l'enseigne (`attendu`, son site).
export function preparerEnseignes(
  lire: (id: string, version?: string) => Promise<Uint8Array>,
  options: Pick<
    OptionsVariantes,
    'depot' | 'version' | 'versions' | 'suivi' | 'verifierSource' | 'sourceLue'
  > = { depot: null },
) {
  const obtenir = preparerVariantes({
    genre: 'enseignes',
    ...options,
    lire: (id, _formats, version) => lire(id, version),
    decliner: (source) => declinerEnseigne(source),
  });
  // La même promesse pour la même enseigne, tant qu'elle reste en mémoire (sans lecture de version).
  const formes = new WeakMap<Promise<Variantes>, Promise<FormesEnseigne>>();
  const enseigne = (id: string, attendu: string): Promise<FormesEnseigne> => {
    const variantes = obtenir(id, FORMES_ENSEIGNE, attendu);
    let connue = formes.get(variantes);
    if (!connue) {
      connue = variantes.then(({ portrait, fichiers }) => ({
        portrait,
        fiche: fichiers['fiche']!,
        carree: fichiers['carree']!,
        large: fichiers['large']!,
      }));
      formes.set(variantes, connue);
    }
    return connue;
  };
  return Object.assign(enseigne, { preparateur: obtenir });
}
