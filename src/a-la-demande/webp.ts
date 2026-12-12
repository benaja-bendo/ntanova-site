/** La largeur et la hauteur d'une image WebP, lues dans son en-tête ; `null` si ce n'en est pas une. Pur, sans Sharp. */
export function dimensionsWebp(octets: Uint8Array): { largeur: number; hauteur: number } | null {
  const texte = (debut: number, fin: number) => String.fromCharCode(...octets.subarray(debut, fin));
  if (octets.length < 30 || texte(0, 4) !== 'RIFF' || texte(8, 12) !== 'WEBP') return null;
  const vue = new DataView(octets.buffer, octets.byteOffset, octets.byteLength);
  const sur24 = (position: number) => vue.getUint16(position, true) | (octets[position + 2]! << 16);
  switch (texte(12, 16)) {
    case 'VP8 ':
      return {
        largeur: vue.getUint16(26, true) & 0x3fff,
        hauteur: vue.getUint16(28, true) & 0x3fff,
      };
    case 'VP8L': {
      const bits = vue.getUint32(21, true);
      return { largeur: (bits & 0x3fff) + 1, hauteur: ((bits >>> 14) & 0x3fff) + 1 };
    }
    case 'VP8X':
      return { largeur: sur24(24) + 1, hauteur: sur24(27) + 1 };
    default:
      return null;
  }
}
