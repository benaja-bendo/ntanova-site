/**
 * Lot 3a (ticket 314) : la version publique d'une image, l'empreinte de ses chemins de stockage (un remplacement change de
 * chemin, donc de version) ; `null` si l'image n'est pas ou plus publique. Jamais le chemin lui-même. Lu à la construction,
 * juste avant de rendre des variantes. Une panne lève une erreur.
 */
type LireTout = <T>(chemin: string) => Promise<T[]>;
const IDENTIFIANT = /^[a-f0-9-]{36}$/;

async function empreinte(chemins: (string | null)[]) {
  const octets = new TextEncoder().encode(chemins.map((c) => c ?? '').join('|'));
  const h = new Uint8Array(await crypto.subtle.digest('SHA-256', octets));
  return [...h.subarray(0, 12)].map((b) => b.toString(16).padStart(2, '0')).join('');
}

export async function versionPhotoPublique(lireTout: LireTout, id: string) {
  if (!IDENTIFIANT.test(id)) throw new Error('Photo publique inconnue.');
  const [p] = await lireTout<{ storage_path: string }>(
    `public_campus_photos?select=storage_path&id=eq.${id}`,
  );
  return p ? empreinte([p.storage_path]) : null;
}

/** Les mêmes projections que `lireMedia` : une image d'école, sinon celle d'une nouvelle, sous l'identifiant de la nouvelle. */
export async function versionMedia(lireTout: LireTout, id: string) {
  if (!IDENTIFIANT.test(id)) throw new Error('Image publique inconnue.');
  const [m] = await lireTout<{ storage_path: string; thumb_path: string | null }>(
    `public_campus_media?select=storage_path,thumb_path&id=eq.${id}`,
  );
  if (m) return empreinte([m.storage_path, m.thumb_path]);
  const [n] = await lireTout<{ media_path: string | null; media_thumb_path: string | null }>(
    `public_campus_posts?select=media_path,media_thumb_path&id=eq.${id}`,
  );
  return n?.media_path ? empreinte([n.media_path, n.media_thumb_path]) : null;
}
