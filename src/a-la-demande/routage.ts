/** Ce qu'une adresse demande au Worker du rendu à la demande (ticket 311). Pur. */
export type Demande =
  /** La liste, les lieux et tout le reste : les fichiers construits, comme aujourd'hui. */
  | { genre: 'passe' }
  /** La fiche d'une école, `/ecoles/<slug>-<numero>/`. `exacte` : sous sa forme canonique (avec la barre finale). */
  | { genre: 'fiche'; slug: string; numero: string; exacte: boolean }
  | { genre: 'lienCourt'; numero: string }
  | { genre: 'photos'; slug: string; numero: string };

const ADRESSE = /^\/ecoles\/(?:([a-z0-9-]+)-)?([1-9]\d{5})(\/photos)?(\/index\.html|\/)?$/;

export function demandeDe(chemin: string): Demande {
  const m = ADRESSE.exec(chemin);
  if (!m) return { genre: 'passe' };
  const [, slug, numero, photos, fin] = m;
  if (photos) return slug ? { genre: 'photos', slug, numero: numero! } : { genre: 'passe' };
  if (!slug) return { genre: 'lienCourt', numero: numero! };
  return { genre: 'fiche', slug, numero: numero!, exacte: fin === '/' };
}
