// Les codes TOTP de la recette (lot 0, volet 3, ticket 248), calculés comme le ferait l'application du téléphone
// (RFC 6238 : SHA-1, 30 s, six chiffres), pour des facteurs fictifs enrôlés sur les piles éphémères seulement.
import { createHmac } from 'node:crypto';

function base32(texte) {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const c of texte.replace(/=+$/, '').toUpperCase())
    bits += alphabet.indexOf(c).toString(2).padStart(5, '0');
  const octets = [];
  for (let i = 0; i + 8 <= bits.length; i += 8) octets.push(parseInt(bits.slice(i, i + 8), 2));
  return Buffer.from(octets);
}

export function totp(secret, decalage = 0) {
  const compteur = Math.floor(Date.now() / 1000 / 30) + decalage;
  const message = Buffer.alloc(8);
  message.writeBigUInt64BE(BigInt(compteur));
  const h = createHmac('sha1', base32(secret)).update(message).digest();
  const o = h[h.length - 1] & 0xf;
  return String((h.readUInt32BE(o) & 0x7fffffff) % 1_000_000).padStart(6, '0');
}

// Un même code ne se présente pas deux fois : on attend la fenêtre suivante si besoin.
const derniereFenetre = new Map();
export async function codeNeuf(secret) {
  const fenetre = Math.floor(Date.now() / 30000);
  if (derniereFenetre.get(secret) === fenetre)
    await new Promise((r) => setTimeout(r, 30000 - (Date.now() % 30000) + 500));
  derniereFenetre.set(secret, Math.floor(Date.now() / 30000));
  return totp(secret);
}
