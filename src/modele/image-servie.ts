/**
 * Ce que la publication ciblée (ticket 316, essai) retient d'une image et d'une galerie construites pour les juger à la visite.
 * Sans dépendance : la construction (`outils/publication.mjs`, sous Node) s'en sert aussi.
 */
const IMAGE =
  /^\/(photos|medias)\/(?:(?<=^\/photos\/)vignettes\/)?([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})(?:-[a-z]+)?\.webp$/;
const IMAGE_DANS_HTML =
  /\/(?:photos\/(?:vignettes\/)?|medias\/)[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}(?:-[a-z]+)?\.webp/g;
const IMAGE_PARTAGE_OG =
  /<meta\s+property="og:image"\s+content="[^"]*(\/partage\/ecoles\/[a-z0-9-]+-[1-9]\d{5}\.png)"/i;
const LIEN_GALERIE = /href="(\/ecoles\/[a-z0-9-]+-[1-9]\d{5}\/photos\/)"/i;

export type DossierDImages = 'photos' | 'medias';

/** L'image dont ce fichier est une variante : la même clé pour toutes ses tailles, ou `null` si ce n'en est pas une. */
export function imageDuFichier(chemin: string): { dossier: DossierDImages; id: string } | null {
  const m = IMAGE.exec(chemin);
  return m ? { dossier: m[1] as DossierDImages, id: m[2]! } : null;
}
export const cleDImage = (i: { dossier: DossierDImages; id: string }) => `${i.dossier}/${i.id}`;

/** Tous les chemins d'images (`/photos/…`, `/medias/…`) cités dans un HTML, triés et sans doublon. */
export function cheminsImagesDuHtml(html: string): string[] {
  const vus = new Set<string>();
  for (const m of html.matchAll(IMAGE_DANS_HTML)) {
    if (imageDuFichier(m[0])) vus.add(m[0]);
  }
  return [...vus].sort();
}

/** L'image de partage propre à la fiche citée dans `og:image`, ou `null`. */
export function partageDuHtml(html: string): string | null {
  return IMAGE_PARTAGE_OG.exec(html)?.[1] ?? null;
}

/** Le lien vers la page de galerie cité dans une fiche, ou `null`. */
export function galerieLieeDuHtml(html: string): string | null {
  return LIEN_GALERIE.exec(html)?.[1] ?? null;
}

/**
 * Empreintes des validateurs HTTP forts du stockage pour une image construite (`plein` et/ou `mini`), jamais un chemin
 * privé ni une valeur d'en-tête brute.
 */
export interface SourceImage {
  plein?: string;
  mini?: string;
}

const ETAG_FORT = /^"[!#-~\u0080-\u00ff]+"$/;
const EMPREINTE_SOURCE = /^[a-f0-9]{24}$/;

/**
 * Validateur HTTP fort d'un objet lu dans le stockage (RFC 9110 §8.8.3 : ETag fort uniquement, `"..."` non vide et non
 * préfixé `W/`). Un ETag faible, une date `Last-Modified` (même avec `Content-Length`) ou leur absence ne prouvent pas
 * l'identité des octets et rendent `null`.
 */
export function validateurDeReponse(entetes: Headers): string | null {
  const etag = entetes.get('ETag')?.trim();
  if (!etag || !ETAG_FORT.test(etag)) return null;
  return `etag:${etag}`;
}

/** Empreinte courte (24 hex) d'un validateur de stockage, jamais la valeur brute ni le chemin privé. */
export async function empreinteDeSource(validateur: string): Promise<string> {
  const h = new Uint8Array(
    await crypto.subtle.digest('SHA-256', new TextEncoder().encode(validateur)),
  );
  return [...h.subarray(0, 12)].map((b) => b.toString(16).padStart(2, '0')).join('');
}

/**
 * La source porte-t-elle au moins une empreinte valide d'un validateur fort de stockage (`plein` et/ou `mini`) ?
 * Toute absence, objet vide ou format inattendu est refusé (échec fermé).
 */
export function aUnePreuveDeSource(
  source: Readonly<SourceImage> | undefined,
): source is Readonly<SourceImage> {
  if (!source) return false;
  const avecPlein = source.plein !== undefined;
  const avecMini = source.mini !== undefined;
  if (!avecPlein && !avecMini) return false;
  if (avecPlein && !EMPREINTE_SOURCE.test(source.plein!)) return false;
  if (avecMini && !EMPREINTE_SOURCE.test(source.mini!)) return false;
  return true;
}

/**
 * Une preuve de stockage connue en lot concorde-t-elle avec chaque cible (`plein` et/ou `mini`) attendue par la construction ?
 * Échec fermé si une preuve manque ou diffère.
 */
export function sourcesConcordent(
  courante: Readonly<SourceImage> | undefined,
  construite: Readonly<SourceImage> | undefined,
): boolean {
  if (!aUnePreuveDeSource(construite) || !aUnePreuveDeSource(courante)) return false;
  if (construite.plein && courante.plein !== construite.plein) return false;
  if (construite.mini && courante.mini !== construite.mini) return false;
  return true;
}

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
