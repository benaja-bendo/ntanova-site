/**
 * Les lectures d'une seule fiche à la demande (ticket 311) : le tampon qui dit si une copie est encore juste, la redirection
 * d'une fiche fusionnée, et les données d'une fiche, bornées à elle et à ce qu'elle montre. Clé publique, vues publiques,
 * jamais un brouillon.
 */
import { ecolesProches, RAYON_ECOLES_PROCHES_M } from '../../modele/fiche-mince';
import { construireArbre, ecolesSous, type PageDivision } from '../../modele/geo-divisions';
import { niveauxConnus } from '../../modele/listes';
import type { DivisionPublique, EcolePubliee } from '../../modele/ports';
import { creerCatalogue } from './catalogue';

export interface Base {
  url: string;
  cle: string;
}

const TAILLE_PAGE = 1000;
const PAR_PAQUET = 100;
const DUREE_DES_DIVISIONS_MS = 10 * 60_000;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

/** Les lignes d'une vue publique, page après page ; toute réponse autre que 200 est une erreur. */
async function lire<T>({ url, cle }: Base, chemin: string, signal?: AbortSignal): Promise<T[]> {
  const tout: T[] = [];
  for (let decalage = 0; ; decalage += TAILLE_PAGE) {
    const r = await fetch(`${url}/rest/v1/${chemin}&limit=${TAILLE_PAGE}&offset=${decalage}`, {
      headers: { apikey: cle, Authorization: `Bearer ${cle}` },
      cache: 'no-store',
      ...(signal ? { signal } : {}),
    });
    if (!r.ok) throw new Error(`Lecture à la demande refusée (${r.status}).`);
    const lignes = (await r.json()) as T[];
    tout.push(...lignes);
    if (lignes.length < TAILLE_PAGE) return tout;
  }
}

async function empreinteDe(valeur: unknown): Promise<string> {
  const octets = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(JSON.stringify(valeur)));
  return [...new Uint8Array(octets)].map((o) => o.toString(16).padStart(2, '0')).join('');
}

export interface Tampon {
  /** La ligne publique de la fiche demandée ; `null` si elle n'est pas (ou plus) publiée. */
  principale: { id: string; slug: string } | null;
  /** Change dès qu'une ligne publique de la fiche, ou d'une école qu'elle montre, change ou disparaît. */
  empreinte: string;
}

/**
 * Le tampon : les lignes publiques entières de la fiche demandée et des écoles qu'elle montre (`references`), en une
 * lecture. Ce que ces lignes ne portent pas (frais, formations, images, nouvelles) est borné par la durée d'une copie.
 */
export async function lireTampon(
  base: Base,
  numero: string,
  references: readonly string[],
  signal?: AbortSignal,
): Promise<Tampon> {
  const autres = references.filter((id) => UUID.test(id));
  const filtre = autres.length
    ? `or=(public_number.eq.${numero},id.in.(${autres.join(',')}))`
    : `public_number=eq.${numero}`;
  const lignes = await lire<{ id: string; slug: string; public_number: number }>(
    base,
    `public_campuses?select=*&${filtre}&order=id`,
    signal,
  );
  const principale = lignes.find((l) => String(l.public_number) === numero);
  return {
    principale: principale ? { id: principale.id, slug: principale.slug } : null,
    empreinte: await empreinteDe(lignes),
  };
}

/** La fiche publiée où mène une fiche fusionnée, ou rien. */
export async function lireRedirection(
  base: Base,
  numero: string,
  signal?: AbortSignal,
): Promise<{ slug: string; numero: string } | null> {
  const [r] = await lire<{ to_number: number }>(
    base,
    `public_campus_redirects?select=to_number&from_number=eq.${numero}&order=to_number`,
    signal,
  );
  if (!r) return null;
  const [cible] = await lire<{ slug: string }>(
    base,
    `public_campuses?select=slug&public_number=eq.${r.to_number}&order=id`,
    signal,
  );
  return cible ? { slug: cible.slug, numero: String(r.to_number) } : null;
}

let divisionsGardees: { divisions: DivisionPublique[]; lues: number } | null = null;

/** Les divisions, sans leurs contours ; gardées dix minutes dans l'instance du Worker (elles changent rarement). */
async function divisionsDe(base: Base, relire = false): Promise<DivisionPublique[]> {
  if (!relire && divisionsGardees && Date.now() - divisionsGardees.lues < DUREE_DES_DIVISIONS_MS)
    return divisionsGardees.divisions;
  const divisions = await creerCatalogue(base.url, base.cle, { sansContours: true }).divisions();
  divisionsGardees = { divisions, lues: Date.now() };
  return divisions;
}

interface LigneLegere {
  id: string;
  institution_id: string;
  institution_name: string;
  latitude: number | null;
  longitude: number | null;
  surveyed_at: string | null;
}

/** Les écoles publiées dans le carré qui contient le rayon des écoles proches. */
async function lireAutour(base: Base, ici: LigneLegere): Promise<LigneLegere[]> {
  if (ici.latitude === null || ici.longitude === null) return [];
  const dLat = RAYON_ECOLES_PROCHES_M / 111_000;
  const dLon = dLat / Math.max(0.1, Math.cos((ici.latitude * Math.PI) / 180));
  return lire<LigneLegere>(
    base,
    `public_campuses?select=id,institution_id,institution_name,latitude,longitude,surveyed_at&id=neq.${ici.id}` +
      `&latitude=gte.${ici.latitude - dLat}&latitude=lte.${ici.latitude + dLat}` +
      `&longitude=gte.${ici.longitude - dLon}&longitude=lte.${ici.longitude + dLon}&order=id`,
  );
}

async function lireCycles(base: Base, ids: readonly string[]): Promise<Map<string, string[]>> {
  const paquets = Array.from({ length: Math.ceil(ids.length / PAR_PAQUET) }, (_, i) =>
    ids.slice(i * PAR_PAQUET, (i + 1) * PAR_PAQUET),
  );
  const lignes = await Promise.all(
    paquets.map((p) =>
      lire<{ campus_id: string; cycle: string }>(
        base,
        `public_campus_cycles?select=campus_id,cycle&campus_id=in.(${p.join(',')})&order=campus_id,cycle`,
      ),
    ),
  );
  const cyclesDe = new Map<string, string[]>();
  for (const c of lignes.flat()) cyclesDe.set(c.campus_id, [...(cyclesDe.get(c.campus_id) ?? []), c.cycle]);
  return cyclesDe;
}

/** Les identifiants d'une zone et de tout ce qu'elle contient. */
function divisionsSous(divisions: readonly DivisionPublique[], racines: readonly string[]): string[] {
  const vues = new Set(racines);
  // La liste est triée par niveau : un parent précède toujours ses enfants.
  for (const d of divisions) if (d.parentId && vues.has(d.parentId)) vues.add(d.id);
  return [...vues];
}

export interface DonneesDeFiche {
  e: EcolePubliee;
  zone: PageDivision;
  /** Les autres sites de la même école. */
  autres: EcolePubliee[];
  proches: { ecole: EcolePubliee; distanceM: number }[];
  /** La zone de la fiche compte une autre école publiée (le lien « les écoles de … » sous les écoles proches). */
  autreEcoleDansLaZone: boolean;
  /** Les écoles que la page montre, pour le tampon de la copie. */
  references: string[];
  /** Lu avant les données : une copie n'est jamais étiquetée plus neuve que ce qu'elle montre. */
  empreinte: string;
}

/**
 * Tout ce que la page d'une fiche montre, sans lire le catalogue entier : la fiche, les sites de la même école, les écoles
 * proches (même calcul que la construction, sur les seules écoles autour) et la zone. `null` si la fiche n'est pas publiée.
 */
export async function lireFicheCiblee(base: Base, numero: string): Promise<DonneesDeFiche | null> {
  const [principale] = await lire<LigneLegere>(
    base,
    `public_campuses?select=id,institution_id,institution_name,latitude,longitude,surveyed_at&public_number=eq.${numero}&order=id`,
  );
  if (!principale) return null;
  const [freres, autour] = await Promise.all([
    lire<{ id: string }>(
      base,
      `public_campuses?select=id&institution_id=eq.${principale.institution_id}&id=neq.${principale.id}&order=id`,
    ),
    lireAutour(base, principale),
  ]);
  const cyclesDe = await lireCycles(base, [principale.id, ...autour.map((c) => c.id)]);
  const enBref = (c: LigneLegere) => ({
    id: c.id,
    institutionId: c.institution_id,
    nom: c.institution_name,
    niveaux: niveauxConnus(cyclesDe.get(c.id) ?? []),
    latitude: c.latitude,
    longitude: c.longitude,
    releveeLe: c.surveyed_at,
  });
  const proches = ecolesProches(enBref(principale), autour.map(enBref));
  const references = [...freres.map((f) => f.id), ...proches.map((p) => p.ecole.id)];
  const { empreinte } = await lireTampon(base, numero, references);

  const catalogue = creerCatalogue(base.url, base.cle, { sansContours: true });
  const [ecoles, divisionsLues] = await Promise.all([
    catalogue.ecolesDesSites([principale.id, ...references]),
    divisionsDe(base),
  ]);
  const e = ecoles.find((x) => x.id === principale.id);
  if (!e) return null;
  let divisions = divisionsLues;
  let zone = construireArbre(divisions, ecoles).parId.get(e.divisionId);
  if (!zone) {
    // Une zone créée depuis la dernière lecture des divisions.
    divisions = await divisionsDe(base, true);
    zone = construireArbre(divisions, ecoles).parId.get(e.divisionId);
    if (!zone) throw new Error('Zone de la fiche introuvable.');
  }
  const autres = ecoles.filter((x) => x.institutionId === e.institutionId && x.id !== e.id);
  const trouvees = proches.flatMap((p) => {
    const ecole = ecoles.find((x) => x.id === p.ecole.id);
    return ecole ? [{ ecole, distanceM: p.distanceM }] : [];
  });
  let autreEcoleDansLaZone = ecolesSous(zone).length > 1;
  if (!autreEcoleDansLaZone && trouvees.length > 0) {
    const sous = divisionsSous(divisions, [zone.division.id, ...zone.fusionnees.map((d) => d.id)]);
    autreEcoleDansLaZone =
      (
        await lire<{ id: string }>(
          base,
          `public_campuses?select=id&id=neq.${e.id}&division_id=in.(${sous.join(',')})&order=id`,
        )
      ).length > 0;
  }
  return { e, zone, autres, proches: trouvees, autreEcoleDansLaZone, references, empreinte };
}
