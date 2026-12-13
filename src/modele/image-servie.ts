/**
 * Ce que la publication ciblée (ticket 316, essai) retient d'une image et d'une galerie construites pour les juger à la visite.
 * Sans dépendance : la construction (`outils/publication.mjs`, sous Node) s'en sert aussi.
 */
const IMAGE =
  /^\/(photos|medias)\/(?:(?<=^\/photos\/)vignettes\/)?([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})(?:-[a-z]+)?\.webp$/;

export type DossierDImages = 'photos' | 'medias';

/** L'image dont ce fichier est une variante : la même clé pour toutes ses tailles, ou `null` si ce n'en est pas une. */
export function imageDuFichier(chemin: string): { dossier: DossierDImages; id: string } | null {
  const m = IMAGE.exec(chemin);
  return m ? { dossier: m[1] as DossierDImages, id: m[2]! } : null;
}
export const cleDImage = (i: { dossier: DossierDImages; id: string }) => `${i.dossier}/${i.id}`;

/** Tout ce que la page des photos d'une école écrit et qui vient de la base (`ui/fiche/PhotosEcole.astro`), dans l'ordre. */
export interface GalerieMontree {
  slug: string;
  nom: string;
  photos: readonly {
    id: string;
    legende: string | null;
    sujet: string;
    prisLe: string | null;
  }[];
}

/** La même empreinte à la construction et à la visite si, et seulement si, la page montrerait la même chose. */
export async function empreinteDeGalerie(g: GalerieMontree): Promise<string> {
  const texte = JSON.stringify([
    g.slug,
    g.nom,
    g.photos.map((p) => [p.id, p.legende, p.sujet, p.prisLe]),
  ]);
  const h = new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(texte)));
  return [...h.subarray(0, 12)].map((b) => b.toString(16).padStart(2, '0')).join('');
}
