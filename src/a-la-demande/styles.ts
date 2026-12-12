/**
 * Les feuilles de style d'une fiche construite, mises à la place de celles du rendu à la demande (ticket 311). Le rendu à la
 * demande les réunit en un fichier à lui, dans un autre ordre : mêmes règles, cascade différente, et rien de partagé avec
 * le reste du site. Pur.
 */
const STYLE = /<style>[\s\S]*?<\/style>|<link rel="stylesheet" href="[^"]*">/g;

export function avecLesStylesDe(html: string, teteDeReference: string | undefined): string {
  const styles = teteDeReference?.match(STYLE)?.join('') ?? '';
  const fin = html.indexOf('</head>');
  if (!styles || fin < 0) return html;
  let posees = false;
  const tete = html.slice(0, fin).replace(STYLE, () => {
    if (posees) return '';
    posees = true;
    return styles;
  });
  return tete + (posees ? '' : styles) + html.slice(fin);
}
