/**
 * Lot 3a (ticket 314), arbitrage du 13/12 : la fiche à laquelle une image publique est rattachée. Le logo appartient à
 * l'établissement (chacun de ses sites le montre), la couverture, la galerie et la photo d'enseigne au site, l'image d'une
 * nouvelle à la nouvelle du site. La fiche dit ce qu'elle attend ; chaque lecture de version le vérifie dans la projection
 * publique : une image passée à une autre fiche, même à chemin inchangé et avant tout rendu, n'est jamais rendue pour celle
 * qui l'attendait.
 */
export const RATTACHEMENT =
  /^(site|etablissement|nouvelle):[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

export const rattacheAuSite = (siteId: string) => `site:${siteId}`;
export const rattacheALEtablissement = (etablissementId: string) =>
  `etablissement:${etablissementId}`;
export const rattacheALaNouvelle = (siteId: string) => `nouvelle:${siteId}`;
/** L'image d'une nouvelle se lit dans les nouvelles seules : son origine est connue dès la fiche. */
export const estDUneNouvelle = (attendu: string) => attendu.startsWith('nouvelle:');

/**
 * Retient ce qu'une fiche attend d'une image. Le logo partagé par les sites d'un établissement attend la même chose sur chaque
 * fiche ; deux attentes différentes pour une même image arrêtent la construction.
 */
export function attendre(attendus: Map<string, string>, id: string, attendu: string) {
  const deja = attendus.get(id);
  if (deja !== undefined && deja !== attendu)
    throw new Error('Une même image attendue par deux fiches différentes : construction arrêtée.');
  attendus.set(id, attendu);
}
