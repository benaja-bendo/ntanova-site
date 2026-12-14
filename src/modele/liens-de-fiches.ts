/**
 * Les numéros publics des fiches qu'une page désigne (liens, lien court, adresse de partage) : ce qu'elle montre d'autres
 * écoles, pour qu'un retrait les atteigne. Sans dépendance : la construction (`outils/publication.mjs`, sous Node) s'en sert
 * aussi. Ticket 311 (essai).
 */
export function fichesLiees(html: string): number[] {
  const vus = new Set<number>();
  // Suivi d'un autre segment que `photos`, le nom numéroté est celui d'un lieu, pas d'une fiche (ticket 316).
  for (const [, numero] of html.matchAll(
    /\/ecoles\/(?:[a-z0-9-]+-)?([1-9]\d{5})(?![0-9a-z-]|\/(?!photos\/)[a-z0-9])/g,
  ))
    vus.add(Number(numero));
  return [...vus].sort((a, b) => a - b);
}
