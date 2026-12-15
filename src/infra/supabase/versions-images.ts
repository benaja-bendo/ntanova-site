/**
 * Lot 3a (ticket 314) : la version publique d'une image pour la fiche qui l'attend, l'empreinte de son rattachement et de ses
 * chemins de stockage (un remplacement change de chemin, un transfert de rattachement, donc de version) ; `null` si l'image
 * n'est pas ou plus publique, ou si la projection la rattache à une autre fiche que celle qui l'attend (arbitrage du 13/12).
 * Jamais le chemin lui-même. Lu à la construction, avant et après chaque préparation. Une panne lève une erreur.
 *
 * L'origine est connue dès la fiche : une image d'école se lit dans `public_campus_media`, celle d'une nouvelle dans
 * `public_campus_posts`, une photo d'enseigne dans `public_campus_photos`. `retenir` reçoit les chemins de chaque version lue :
 * l'adaptateur télécharge ensuite cette version sans redemander ses chemins.
 */
import {
  aUnePreuveDeSource,
  empreinteDeSource,
  validateurDeReponse,
  type SourceImage,
} from '../../modele/image-servie';
import { estDUneNouvelle, RATTACHEMENT } from '../../modele/rattachement-images';

type LireTout = <T>(chemin: string) => Promise<T[]>;
/** Les chemins de stockage d'une version : l'image entière et, s'il y en a une, la miniature posée par l'administration. */
export interface CheminsImage {
  plein: string;
  mini: string | null;
}
export type { SourceImage };
export type Retenir = (id: string, version: string, chemins: CheminsImage) => void;
type Lue = { rattachement: string; chemins: CheminsImage; genre?: string } | null;

const IDENTIFIANT = /^[a-f0-9-]{36}$/;

export interface LigneMedia {
  id: string;
  campus_id: string | null;
  institution_id: string | null;
  kind: string;
  storage_path: string;
  thumb_path: string | null;
}
export interface LigneNouvelle {
  id: string;
  campus_id: string;
  media_path: string | null;
  media_thumb_path: string | null;
}
export interface LignePhoto {
  id: string;
  campus_id: string;
  storage_path: string;
}

const lu = (
  rattachement: string | null,
  plein: string | null,
  mini: string | null,
  genre?: string,
): Lue =>
  rattachement && plein
    ? { rattachement, chemins: { plein, mini }, ...(genre ? { genre } : {}) }
    : null;
/** Comme le catalogue : un logo d'établissement appartient à l'établissement, toute autre image d'école à son site. */
const media = (m: LigneMedia) =>
  lu(
    m.kind === 'logo' && m.institution_id
      ? `etablissement:${m.institution_id}`
      : m.campus_id
        ? `site:${m.campus_id}`
        : null,
    m.storage_path,
    m.thumb_path,
    m.kind,
  );
const nouvelle = (n: LigneNouvelle) =>
  lu(`nouvelle:${n.campus_id}`, n.media_path, n.media_thumb_path);
const photo = (p: LignePhoto) => lu(`site:${p.campus_id}`, p.storage_path, null);

async function empreinte(morceaux: (string | null)[]) {
  const octets = new TextEncoder().encode(morceaux.map((c) => c ?? '').join('|'));
  const h = new Uint8Array(await crypto.subtle.digest('SHA-256', octets));
  return [...h.subarray(0, 12)].map((b) => b.toString(16).padStart(2, '0')).join('');
}

/** Parmi les lignes d'un identifiant, celle rattachée à la fiche qui l'attend, sinon aucune. */
const choisir = <L>(lignes: L[] | undefined, versionner: (l: L) => Lue, attendu: string) =>
  (lignes ?? []).map(versionner).find((l) => l?.rattachement === attendu) ?? null;

/** La version d'une ligne pour la fiche qui l'attend ; `null` si elle est rattachée ailleurs ou sans image. */
async function versionDe(id: string, ligne: Lue, attendu: string, retenir: Retenir | undefined) {
  if (!ligne || ligne.rattachement !== attendu) return null;
  const version = await empreinte([
    ligne.rattachement,
    ligne.chemins.plein,
    ligne.chemins.mini,
    ...(ligne.genre ? [ligne.genre] : []),
  ]);
  retenir?.(id, version, ligne.chemins);
  return version;
}

/** Ticket 316 (essai) : la version d'une image déjà lue avec ses chemins, la même que `versionMedia` / `versionPhotoPublique`. */
export const versionDeLigne = (ligne: LigneMedia, attendu: string) =>
  versionDe(ligne.id, media(ligne), attendu, undefined);
export const versionPhotoDeLigne = (ligne: LignePhoto, attendu: string) =>
  versionDe(ligne.id, photo(ligne), attendu, undefined);
export const versionNouvelleDeLigne = (ligne: LigneNouvelle, attendu: string) =>
  versionDe(ligne.id, nouvelle(ligne), attendu, undefined);

/**
 * Vérifie par `HEAD` que les octets du stockage aux chemins autorisés portent toujours le même validateur qu'à la
 * construction (remplacement au même chemin de stockage). Un objet absent ou modifié rend `false`.
 * Seule la page d’école peut omettre une image en panne. Les autres usages gardent leur erreur de stockage.
 */
export async function verifierSourceStockage(
  base: { url: string; cle: string },
  chemins: CheminsImage,
  attendu: Readonly<SourceImage> | undefined,
  signal?: AbortSignal,
  usage: 'strict' | 'fiche' = 'strict',
): Promise<boolean> {
  if (!aUnePreuveDeSource(attendu)) return false;
  const cibles: [string, string | null][] = [];
  if (attendu.plein) cibles.push([attendu.plein, chemins.plein]);
  if (attendu.mini) cibles.push([attendu.mini, chemins.mini]);
  if (cibles.length === 0) return false;
  const resultats = await Promise.all(
    cibles.map(async ([empreinteAttendue, chemin]) => {
      if (!chemin) return false;
      let r: Response;
      try {
        r = await fetch(`${base.url}/storage/v1/object/releves/${chemin}`, {
          method: 'HEAD',
          headers: { apikey: base.cle, Authorization: `Bearer ${base.cle}` },
          cache: 'no-store',
          ...(signal ? { signal } : {}),
        });
      } catch (erreur) {
        // Limité au transport du HEAD. Les lectures de droits et le calcul des empreintes restent bloquants.
        if (
          usage === 'fiche' &&
          (signal?.aborted ||
            erreur instanceof TypeError ||
            (erreur instanceof Error && 'retryable' in erreur && erreur.retryable === true))
        )
          return false;
        throw erreur;
      }
      if (usage === 'fiche' && !r.ok) return false;
      if (r.status === 404 || r.status === 400) return false;
      if (!r.ok) throw new Error(`Stockage illisible (${r.status}).`);
      const validateur = validateurDeReponse(r.headers);
      if (!validateur) return false;
      return (await empreinteDeSource(validateur)) === empreinteAttendue;
    }),
  );
  return resultats.every(Boolean);
}

/** Un identifiant ou un rattachement douteux n'atteint jamais la base. */
function verifier(id: string, attendu: string, inconnu: string, site = false) {
  if (!IDENTIFIANT.test(id)) throw new Error(inconnu);
  if (
    typeof attendu !== 'string' ||
    !RATTACHEMENT.test(attendu) ||
    (site && !attendu.startsWith('site:'))
  )
    throw new Error('Rattachement attendu invalide.');
}

export async function versionPhotoPublique(
  lireTout: LireTout,
  id: string,
  attendu: string,
  retenir?: Retenir,
) {
  verifier(id, attendu, 'Photo publique inconnue.', true);
  const lignes = await lireTout<LignePhoto>(
    `public_campus_photos?select=id,campus_id,storage_path&id=eq.${id}`,
  );
  return versionDe(id, choisir(lignes, photo, attendu), attendu, retenir);
}

/** Une image d'école, ou celle d'une nouvelle sous l'identifiant de la nouvelle : l'attente dit laquelle (une requête). */
export async function versionMedia(
  lireTout: LireTout,
  id: string,
  attendu: string,
  retenir?: Retenir,
) {
  verifier(id, attendu, 'Image publique inconnue.');
  if (estDUneNouvelle(attendu)) {
    const lignes = await lireTout<LigneNouvelle>(
      `public_campus_posts?select=id,campus_id,media_path,media_thumb_path&id=eq.${id}`,
    );
    return versionDe(id, choisir(lignes, nouvelle, attendu), attendu, retenir);
  }
  const lignes = await lireTout<LigneMedia>(
    `public_campus_media?select=id,campus_id,institution_id,kind,storage_path,thumb_path&id=eq.${id}`,
  );
  return versionDe(id, choisir(lignes, media, attendu), attendu, retenir);
}

/** Une consultation par lot de 100 identifiants : l'adresse reste courte (moins de 4 Ko). */
const LOT = 100;

async function parLots<L extends { id: string }>(
  attendus: ReadonlyMap<string, string>,
  lire: (lot: string[]) => Promise<L[]>,
  versionner: (l: L) => Lue,
  versions: Map<string, string | null>,
  retenir: Retenir | undefined,
) {
  const ids = [...attendus.keys()];
  for (let i = 0; i < ids.length; i += LOT) {
    const lot = ids.slice(i, i + LOT);
    const lignes = new Map<string, L[]>();
    for (const l of await lire(lot)) lignes.set(l.id, [...(lignes.get(l.id) ?? []), l]);
    for (const id of lot) {
      // Une image absente de la réponse compte comme retirée ; comme image par image, la ligne de la fiche attendue.
      const attendu = attendus.get(id)!;
      versions.set(id, await versionDe(id, choisir(lignes.get(id), versionner, attendu), attendu, retenir));
    }
  }
}

/** Les versions de plusieurs photos d'enseigne, les mêmes que `versionPhotoPublique`, en une lecture par lot (contrôle final). */
export async function versionsPhotosPubliques(
  lireTout: LireTout,
  attendus: ReadonlyMap<string, string>,
  retenir?: Retenir,
) {
  for (const [id, attendu] of attendus) verifier(id, attendu, 'Photo publique inconnue.', true);
  const versions = new Map<string, string | null>();
  await parLots(
    attendus,
    (lot) =>
      lireTout<LignePhoto>(
        `public_campus_photos?select=id,campus_id,storage_path&id=in.(${lot.join(',')})&order=id`,
      ),
    photo,
    versions,
    retenir,
  );
  return versions;
}

/** Les versions de plusieurs images, les mêmes que `versionMedia` : les images d'école d'un côté, les nouvelles de l'autre. */
export async function versionsMedia(
  lireTout: LireTout,
  attendus: ReadonlyMap<string, string>,
  retenir?: Retenir,
) {
  for (const [id, attendu] of attendus) verifier(id, attendu, 'Image publique inconnue.');
  const versions = new Map<string, string | null>();
  const deGenre = (nouvelles: boolean) =>
    new Map([...attendus].filter(([, a]) => estDUneNouvelle(a) === nouvelles));
  await parLots(
    deGenre(false),
    (lot) =>
      lireTout<LigneMedia>(
        `public_campus_media?select=id,campus_id,institution_id,kind,storage_path,thumb_path&id=in.(${lot.join(',')})&order=id`,
      ),
    media,
    versions,
    retenir,
  );
  await parLots(
    deGenre(true),
    (lot) =>
      lireTout<LigneNouvelle>(
        `public_campus_posts?select=id,campus_id,media_path,media_thumb_path&id=in.(${lot.join(',')})&order=id`,
      ),
    nouvelle,
    versions,
    retenir,
  );
  return versions;
}
