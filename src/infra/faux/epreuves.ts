/**
 * Mettre un geste du faux serveur à l'épreuve, pour les parcours (ticket 292) : une lecture qui échoue, ou qui tarde,
 * seule parmi les autres. `ntanova-faux-panne-geste` nomme le geste qui échoue ; `ntanova-faux-geste-lent`, celui qui
 * ne répond pas avant une minute. Sans ces clés, rien ne change.
 */
export async function eprouverLeGeste(geste: string): Promise<void> {
  if (localStorage.getItem('ntanova-faux-panne-geste') === geste)
    throw new Error('503 : service indisponible');
  if (localStorage.getItem('ntanova-faux-geste-lent') === geste)
    await new Promise((fin) => setTimeout(fin, 60_000));
}
