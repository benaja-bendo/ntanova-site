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

/** Une consultation par lot de 100 identifiants : l'adresse reste courte (moins de 4 Ko). */
const LOT = 100;

async function parLots(
  ids: readonly string[],
  inconnu: string,
  lireLot: (lot: string[], versions: Map<string, string | null>) => Promise<void>,
) {
  for (const id of ids) if (!IDENTIFIANT.test(id)) throw new Error(inconnu);
  const versions = new Map<string, string | null>();
  for (let i = 0; i < ids.length; i += LOT) {
    const lot = [...new Set(ids.slice(i, i + LOT))];
    await lireLot(lot, versions);
    for (const id of lot) if (!versions.has(id)) versions.set(id, null);
  }
  return versions;
}

/** Les versions de plusieurs photos d'enseigne, les mêmes que `versionPhotoPublique`, en une lecture par lot (contrôle final). */
export function versionsPhotosPubliques(lireTout: LireTout, ids: readonly string[]) {
  return parLots(ids, 'Photo publique inconnue.', async (lot, versions) => {
    const lignes = await lireTout<{ id: string; storage_path: string }>(
      `public_campus_photos?select=id,storage_path&id=in.(${lot.join(',')})&order=id`,
    );
    for (const p of lignes)
      if (!versions.has(p.id)) versions.set(p.id, await empreinte([p.storage_path]));
  });
}

/** Les versions de plusieurs images, les mêmes que `versionMedia` : les images d'école, puis les nouvelles pour le reste. */
export function versionsMedia(lireTout: LireTout, ids: readonly string[]) {
  return parLots(ids, 'Image publique inconnue.', async (lot, versions) => {
    const medias = await lireTout<{ id: string; storage_path: string; thumb_path: string | null }>(
      `public_campus_media?select=id,storage_path,thumb_path&id=in.(${lot.join(',')})&order=id`,
    );
    for (const m of medias)
      if (!versions.has(m.id)) versions.set(m.id, await empreinte([m.storage_path, m.thumb_path]));
    const reste = lot.filter((id) => !versions.has(id));
    if (!reste.length) return;
    const nouvelles = await lireTout<{
      id: string;
      media_path: string | null;
      media_thumb_path: string | null;
    }>(
      `public_campus_posts?select=id,media_path,media_thumb_path&id=in.(${reste.join(',')})&order=id`,
    );
    for (const n of nouvelles)
      if (n.media_path && !versions.has(n.id))
        versions.set(n.id, await empreinte([n.media_path, n.media_thumb_path]));
  });
}
