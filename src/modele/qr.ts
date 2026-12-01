/**
 * Le QR d'une page (kit du rendez-vous, ticket 252) : un SVG d'un seul tracé, construit avec le site, jamais dans le
 * navigateur. Correction d'erreur M : l'affiche est souvent imprimée en noir et blanc au cybercafé et se froisse sur un mur ;
 * Q ou H grossiraient les modules sans nécessité pour une adresse de 35 caractères.
 */
import qrcode from 'qrcode-generator';

/** Quatre modules de marge blanche autour du code : le minimum de la norme pour qu'un téléphone le lise. */
export const MARGE_DU_QR = 4;

export interface OptionsDuQr {
  /** La couleur des modules (un jeton lu à la construction) ; `currentColor` par défaut, pour un SVG posé dans une page. */
  encre?: string;
  /** Le fond, pour un fichier téléchargé ; aucun par défaut. */
  fond?: string | null;
  /** Le nom lu par un lecteur d'écran. */
  titre?: string;
}

/** Les modules sombres, ligne par ligne (vrai = sombre), sans la marge. */
export function modulesDuQr(texte: string): boolean[][] {
  const qr = qrcode(0, 'M');
  qr.addData(texte, 'Byte');
  qr.make();
  const n = qr.getModuleCount();
  return Array.from({ length: n }, (_, l) => Array.from({ length: n }, (_, c) => qr.isDark(l, c)));
}

const echapper = (s: string) =>
  s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

/** Le SVG du QR : un carré de modules, les suites horizontales fusionnées en un seul rectangle (fichier de 2 à 3 Ko). */
export function svgDuQr(texte: string, options: OptionsDuQr = {}): string {
  const modules = modulesDuQr(texte);
  const n = modules.length;
  const cote = n + 2 * MARGE_DU_QR;
  let trace = '';
  modules.forEach((ligne, l) => {
    for (let c = 0; c < n;) {
      if (!ligne[c]) {
        c += 1;
        continue;
      }
      let fin = c;
      while (fin < n && ligne[fin]) fin += 1;
      trace += `M${c + MARGE_DU_QR} ${l + MARGE_DU_QR}h${fin - c}v1h-${fin - c}z`;
      c = fin;
    }
  });
  const encre = options.encre ?? 'currentColor';
  const titre = options.titre ? `<title>${echapper(options.titre)}</title>` : '';
  const fond = options.fond
    ? `<rect width="${cote}" height="${cote}" fill="${echapper(options.fond)}"/>`
    : '';
  return (
    `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${cote} ${cote}" shape-rendering="crispEdges" role="img">` +
    `${titre}${fond}<path fill="${echapper(encre)}" d="${trace}"/></svg>`
  );
}
