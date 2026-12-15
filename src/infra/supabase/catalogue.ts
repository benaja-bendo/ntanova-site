import type { EcoleOrientee } from '../../modele/accueil';
import type { AgrementPublic } from '../../modele/agrement';
import type { EcoleSituee } from '../../modele/carte-accueil';
import type { Equipement } from '../../modele/equipements-ecole';
import { ligneServie, versEquipement, type EquipementServi } from './equipements';
import type { FraisEcole } from '../../modele/frais-ecole';
import { versFrais, type LigneFrais } from './frais';
import type { MultiPolygone } from '../../modele/geo';
import { sansRepetition } from '../../modele/geo-divisions';
import type { DateInscription } from '../../modele/inscriptions';
import {
  aUnePreuveDeSource,
  cleDImage,
  empreinteDeSource,
  validateurDeReponse,
  type SourceImage,
} from '../../modele/image-servie';
import { identiteDeLigne } from '../../modele/identite-ressources';
import { listes } from '../../modele/listes';
import type { EcoleListee } from '../../modele/plan-du-site';
import type { VueDerivee } from '../../modele/publication';
import {
  rattacheALaNouvelle,
  rattacheALEtablissement,
  rattacheAuSite,
} from '../../modele/rattachement-images';
import type { AdmissionPublique, MediaPublic, MediasEcole, NouvellePublique } from '../../modele/vitrine';
import { niveauxConnus, typeConnu, type Valeur } from '../../modele/listes';
import type { CheminsImage } from './versions-images';
import type {
  DivisionPublique,
  DomainePublic,
  EcolePubliee,
  FormationPublique,
  PortCatalogue,
  AncienneAdresse,
  Redirection,
  ResolutionAdresse,
} from '../../modele/ports';

const TAILLE_PAGE = 1000;

/**
 * `lieux` : la page d'une ville, d'un arrondissement ou d'un quartier, qui ne montre ni image, ni formation, ni frais. `index` : ce
 * qui lit ses écoles par ses seules colonnes (`ecolesListees`, `ecolesSituees`, `ecolesDeLAccueil`).
 */
export type VueLue = VueDerivee | 'lieux' | 'index';

interface LigneSituee {
  public_number: number;
  division_id: string;
  latitude: number | null;
  longitude: number | null;
}
const enSituee = (e: LigneSituee): EcoleSituee => ({
  divisionId: e.division_id,
  latitude: e.latitude,
  longitude: e.longitude,
});

/** L'ordre du catalogue. */
const parNomPuisSlug = (a: Pick<EcolePubliee, 'nom' | 'slug'>, b: Pick<EcolePubliee, 'nom' | 'slug'>): number =>
  a.nom.localeCompare(b.nom, 'fr') || a.slug.localeCompare(b.slug);

/**
 * Lot 3a (ticket 314), arbitrage du 13/12 : les chemins de chaque version d'image lue pendant la construction, par base, genre,
 * image et version. Une version vient d'être autorisée pour sa fiche ; la télécharger ne redemande pas ses chemins. Ce n'est pas
 * une autorisation : chaque rendu relit la version, avant et après la préparation. Jamais écrit, jamais servi.
 */
const cheminsLus = new Map<string, { plein: string; mini: string | null }>();
/** Preuves fortes relevées sur les derniers téléchargements du stockage (`null` si le serveur n'a renvoyé aucun ETag fort). */
const sourcesLues = new Map<string, SourceImage | null>();
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

interface LigneAgrementPublic {
  campus_id: string;
  program_id: string | null;
  kind: AgrementPublic['genre'];
  custom_kind: string | null;
  reference: string;
  issued_on: string;
  source_label: string;
  source_url: string | null;
  evidence?: 'photo' | 'document_vu' | 'dit_ecole' | null;
}

/**
 * Le numéro de l'enseigne tel que la fiche l'emploie (lot 0, volet 2, ticket 248) : le repli de la projection quand l'école
 * n'a pas donné le sien ; sinon le contact autorisé quand il est aussi sur l'enseigne (la note « Également lu sur
 * l'enseigne »), et rien d'autre. Une base pas encore à jour donne encore `sign_phone`.
 */
function numeroEnseigne(e: {
  signboard_phone?: string | null;
  public_phone_on_signboard?: boolean | null;
  sign_phone?: string | null;
  public_phone: string | null;
}): string | null {
  if (e.signboard_phone === undefined && e.public_phone_on_signboard === undefined) return e.sign_phone ?? null;
  return e.signboard_phone ?? (e.public_phone_on_signboard ? e.public_phone : null);
}

/**
 * Le catalogue lu à la construction, par l'API publique de la base (clé `publishable`, droits d'un visiteur :
 * seulement ce qui est publié). Une erreur arrête la construction : mieux vaut garder l'ancien site qu'en
 * publier un vide.
 *
 * Les noms de la base sont en anglais (`geo_divisions`, `public_campuses`…) : ce fichier est, avec ses voisins,
 * le seul à les connaître.
 */
type ReleveSources = {
  sources?: Map<string, SourceImage>;
  sourcesInvalides?: Set<string>;
};
const releveSources = (): ReleveSources | undefined =>
  (globalThis as Record<symbol, ReleveSources | undefined>)[
    Symbol.for('ntanova.publication-images')
  ];

/** Pour une construction de publication ciblée : note l'empreinte du validateur HTTP fort du stockage, jamais le chemin privé. */
async function noterSource(
  dossier: 'photos' | 'medias',
  id: string,
  champ: 'plein' | 'mini',
  entetes: Headers,
): Promise<SourceImage | null> {
  const releve = releveSources();
  const cle = cleDImage({ dossier, id });
  const validateur = validateurDeReponse(entetes);
  if (!validateur) {
    releve?.sources?.delete(cle);
    releve?.sourcesInvalides?.add(cle);
    return null;
  }
  const empreinte = await empreinteDeSource(validateur);
  if (releve?.sources && !releve.sourcesInvalides?.has(cle)) {
    releve.sources.set(cle, {
      ...(releve.sources.get(cle) ?? {}),
      [champ]: empreinte,
    });
  }
  return { [champ]: empreinte };
}

/** Reporte dans le relevé de construction une preuve forte reconfirmée par `HEAD` sur un succès du dépôt `NTANOVA_VARIANTES`. */
function noterSourceVerifiee(
  dossier: 'photos' | 'medias',
  id: string,
  source: Readonly<SourceImage>,
): void {
  const releve = releveSources();
  const cle = cleDImage({ dossier, id });
  if (!releve?.sources || releve.sourcesInvalides?.has(cle) || !aUnePreuveDeSource(source)) return;
  releve.sources.set(cle, {
    ...(releve.sources.get(cle) ?? {}),
    ...source,
  });
}

export function creerCatalogue(
  url: string,
  cle: string,
  options: {
    sansContours?: boolean;
    /** Ticket 316 : seulement ce que cette vue montre ; le reste de chaque école est vide. Rien n'est servi d'un cache. */
    vue?: VueLue;
    signal?: AbortSignal;
    /** Ticket 316 : reçoit les versions et chemins des images lues, sans lecture de plus (jamais exposé dans le HTML/JSON). */
    versionsImages?: Map<string, { version: string; chemins: CheminsImage; source?: Readonly<SourceImage> }>;
  } = {},
): PortCatalogue & {
  ecoleDuSite(siteId: string): Promise<EcolePubliee | null>;
  /** Ces sites seulement, avec les règles de lecture de la construction : la publication ciblée (ticket 311). */
  ecolesDesSites(siteIds: readonly string[]): Promise<EcolePubliee[]>;
  /** Toutes les écoles publiées, par les seules colonnes que montrent le plan du site et `llms.txt` (ticket 316). */
  ecolesListees(): Promise<EcoleListee[]>;
  /** Le lieu et la position de toutes les écoles publiées, et rien d'autre d'elles : « Toutes les villes » (ticket 316). */
  ecolesSituees(): Promise<EcoleSituee[]>;
  /** Les mêmes, avec leurs niveaux et leurs rythmes du soir et du week-end : l'accueil (ticket 316). */
  ecolesDeLAccueil(): Promise<(EcoleSituee & EcoleOrientee)[]>;
} {
  /** Le chemin trie sur une clé unique. `null` : les lignes ont bougé entre deux pages (vues seulement). */
  const lirePages = async <T>(chemin: string): Promise<T[] | null> => {
    const tout: T[] = [];
    // Une vue relit, en tête de chaque page, la dernière ligne de la précédente. La même : aucune ligne restée en place n'est
    // perdue ni lue deux fois. Une autre, ou aucune : un ajout ou un retrait a décalé les pages (ticket 316).
    const recouvrement = options.vue ? 1 : 0;
    for (let decalage = 0; ; decalage += TAILLE_PAGE - recouvrement) {
      const reponse = await fetch(
        `${url}/rest/v1/${chemin}${chemin.includes('?') ? '&' : '?'}limit=${TAILLE_PAGE}&offset=${decalage}`,
        {
          headers: { apikey: cle, Authorization: `Bearer ${cle}` },
          ...(options.vue ? { cache: 'no-store' } : {}),
          ...(options.signal ? { signal: options.signal } : {}),
        },
      );
      if (!reponse.ok) throw new Error(`Catalogue illisible (${reponse.status}) : ${chemin}`);
      const lignes = (await reponse.json()) as T[];
      const derniere = lignes.length < TAILLE_PAGE;
      if (recouvrement && decalage > 0) {
        if (JSON.stringify(lignes.shift()) !== JSON.stringify(tout.at(-1))) return null;
      }
      tout.push(...lignes);
      if (derniere) return tout;
    }
  };
  /**
   * Toutes les lignes d'une lecture, page après page (l'API plafonne chaque réponse). Décalée en route, elle reprend du début,
   * une seule fois et dans le même délai ; décalée encore, elle échoue plutôt que de rendre une liste qui n'a jamais existé.
   */
  const lireTout = async <T>(chemin: string): Promise<T[]> => {
    const lignes = (await lirePages<T>(chemin)) ?? (await lirePages<T>(chemin));
    if (!lignes) throw new Error(`Catalogue modifié pendant la lecture : ${chemin}`);
    return lignes;
  };

  // Les divisions sont lues une fois : les campus s'y rattachent, et les redirections y retrouvent leurs adresses.
  let divisions: Promise<DivisionPublique[]> | null = null;
  const lireDivisions = (): Promise<DivisionPublique[]> =>
    (divisions ??= (async () => {
      const lignes = await lireTout<{
        id: string;
        parent_id: string | null;
        level: number;
        kind: Valeur<'geo_kind'>;
        name: string;
        slug: string;
        ordinal: number | null;
        aliases: string[];
        verified_on: string | null;
        open_for_fieldwork: boolean;
        public_status: 'actif' | 'programme' | null;
        position: { type: 'Point'; coordinates: [number, number] } | null;
        boundary: { type: 'MultiPolygon'; coordinates: MultiPolygone } | null;
      }>(
        // Les contours pèsent lourd et la fiche ne les montre pas : le calcul d'une seule fiche ne les lit pas. Les colonnes sont
        // écrites en entier : le contrat avec la base les relit (`contrat-schema.test.ts`).
        options.sansContours
          ? 'geo_divisions?select=id,parent_id,level,kind,name,slug,ordinal,aliases,verified_on,open_for_fieldwork,public_status,position&order=id'
          : 'geo_divisions?select=id,parent_id,level,kind,name,slug,ordinal,aliases,verified_on,open_for_fieldwork,public_status,position,boundary&order=id',
      );
      const parId = new Map(lignes.map((l) => [l.id, l]));
      const adresse = (l: (typeof lignes)[number]): string[] => {
        const parent = l.parent_id ? parId.get(l.parent_id) : undefined;
        return [...(parent ? adresse(parent) : []), l.slug];
      };
      return lignes
        .map((l) => ({
          id: l.id,
          parentId: l.parent_id,
          niveau: l.level,
          genre: l.kind,
          nom: l.name,
          slug: l.slug,
          adresse: adresse(l),
          ordinal: l.ordinal,
          alias: l.aliases,
          verifieeLe: l.verified_on,
          ouverte: l.open_for_fieldwork,
          deploiement: l.public_status ?? null,
          position: l.position
            ? { longitude: l.position.coordinates[0], latitude: l.position.coordinates[1] }
            : null,
          contour: l.boundary?.type === 'MultiPolygon' ? l.boundary.coordinates : null,
        }))
        .sort((a, b) => a.niveau - b.niveau || a.nom.localeCompare(b.nom, 'fr'));
    })());

  // Le chemin ltree (`congo.pointe_noire.pointe_noire.tie_tie`) n'est pas l'adresse (`pointe-noire`) : on repart de l'arbre.
  const adresseDesChemins = async () => {
    const parChemin = new Map<string, string[]>();
    for (const d of await lireDivisions()) {
      parChemin.set(d.adresse.map((a) => a.replaceAll('-', '_')).join('.'), sansRepetition(d.adresse));
    }
    return (chemin: string) => parChemin.get(chemin) ?? [];
  };

  // Lot 3a (ticket 314) : les chemins d'une version lue, retenus pour la télécharger ensuite.
  const retenir =
    (genre: 'photo' | 'media') =>
    (id: string, version: string, chemins: { plein: string; mini: string | null }) =>
      cheminsLus.set(`${url}|${genre}|${id}|${version}`, chemins);
  const cheminsDe = (genre: 'photo' | 'media', id: string, version: string | undefined) =>
    version ? cheminsLus.get(`${url}|${genre}|${id}|${version}`) : undefined;
  const retenirSource = (
    genre: 'photo' | 'media',
    id: string,
    version: string | undefined,
    source: SourceImage | null,
  ) => {
    if (!version) return;
    const cle = `${url}|${genre}|${id}|${version}`;
    sourcesLues.set(cle, source);
  };
  const verifierSource = async (
    genre: 'photo' | 'media',
    id: string,
    version: string,
    attendu: Readonly<SourceImage>,
  ): Promise<boolean> => {
    const connus = cheminsDe(genre, id, version);
    if (!connus || !aUnePreuveDeSource(attendu)) return false;
    const { verifierSourceStockage } = await import('./versions-images');
    const ok = await verifierSourceStockage({ url, cle }, connus, attendu, options.signal);
    if (ok) noterSourceVerifiee(genre === 'photo' ? 'photos' : 'medias', id, attendu);
    return ok;
  };

  return {
    // Lot 3a (ticket 314) : chargé à l'appel, à la construction seulement ; les pages publiques n'emportent pas ce calcul.
    async versionPhotoPublique(id, attendu) {
      return (await import('./versions-images')).versionPhotoPublique(
        lireTout,
        id,
        attendu,
        retenir('photo'),
      );
    },
    async versionMedia(id, attendu) {
      return (await import('./versions-images')).versionMedia(
        lireTout,
        id,
        attendu,
        retenir('media'),
      );
    },
    async versionsPhotosPubliques(attendus) {
      return (await import('./versions-images')).versionsPhotosPubliques(
        lireTout,
        attendus,
        retenir('photo'),
      );
    },
    async versionsMedia(attendus) {
      return (await import('./versions-images')).versionsMedia(lireTout, attendus, retenir('media'));
    },
    sourcePhotoPublique(id, version) {
      return sourcesLues.get(`${url}|photo|${id}|${version}`) ?? null;
    },
    sourceMedia(id, version) {
      return sourcesLues.get(`${url}|media|${id}|${version}`) ?? null;
    },
    verifierSourcePhotoPublique(id, version, attendu) {
      return verifierSource('photo', id, version, attendu);
    },
    verifierSourceMedia(id, version, attendu) {
      return verifierSource('media', id, version, attendu);
    },
    async lirePhotoPublique(id, version) {
      if(!/^[a-f0-9-]{36}$/.test(id)) throw new Error('Photo publique inconnue.');
      // Lot 3a : les chemins de la version qui vient d'être lue ; sinon, la projection, comme avant.
      const connus = cheminsDe('photo', id, version);
      const [p] = connus
        ? [{ storage_path: connus.plein }]
        : await lireTout<{ storage_path: string }>(`public_campus_photos?select=storage_path&id=eq.${id}`);
      if(!p) throw new Error('Photo non publiée.');
      const r = await fetch(`${url}/storage/v1/object/releves/${p.storage_path}`, {
        headers: { apikey: cle, Authorization: `Bearer ${cle}` },
        cache: 'no-store',
      });
      if(!r.ok) throw new Error(`Photo publique illisible (${r.status}).`);
      retenirSource('photo', id, version, await noterSource('photos', id, 'plein', r.headers));
      return new Uint8Array(await r.arrayBuffer());
    },
    async lireMedia(id, miniature, version) {
      if (!/^[a-f0-9-]{36}$/.test(id)) throw new Error('Image publique inconnue.');
      const connus = cheminsDe('media', id, version);
      if (connus) {
        const utiliseMini = Boolean(miniature && connus.mini);
        const r = await fetch(
          `${url}/storage/v1/object/releves/${utiliseMini ? connus.mini! : connus.plein}`,
          { headers: { apikey: cle, Authorization: `Bearer ${cle}` }, cache: 'no-store' },
        );
        if (!r.ok) throw new Error(`Image publique illisible (${r.status}).`);
        retenirSource(
          'media',
          id,
          version,
          await noterSource('medias', id, utiliseMini ? 'mini' : 'plein', r.headers),
        );
        return new Uint8Array(await r.arrayBuffer());
      }
      // Une image de la galerie, du logo ou de la couverture ; sinon celle d'une nouvelle, servie sous l'identifiant de la nouvelle.
      const [m] = await lireTout<{ storage_path: string; thumb_path: string | null }>(
        `public_campus_media?select=storage_path,thumb_path&id=eq.${id}`,
      );
      const [n] = m
        ? []
        : await lireTout<{ media_path: string | null; media_thumb_path: string | null }>(
            `public_campus_posts?select=media_path,media_thumb_path&id=eq.${id}`,
          );
      const source = m
        ? { plein: m.storage_path, mini: m.thumb_path }
        : n?.media_path
          ? { plein: n.media_path, mini: n.media_thumb_path }
          : null;
      if (!source) throw new Error('Image non publiée.');
      const utiliseMini = Boolean(miniature && source.mini);
      const chemin = utiliseMini ? source.mini! : source.plein;
      const r = await fetch(`${url}/storage/v1/object/releves/${chemin}`, {
        headers: { apikey: cle, Authorization: `Bearer ${cle}` },
        cache: 'no-store',
      });
      if (!r.ok) throw new Error(`Image publique illisible (${r.status}).`);
      retenirSource(
        'media',
        id,
        version,
        await noterSource('medias', id, utiliseMini ? 'mini' : 'plein', r.headers),
      );
      return new Uint8Array(await r.arrayBuffer());
    },
    divisions: lireDivisions,

    async domaines(): Promise<DomainePublic[]> {
      const lignes = await lireTout<{ slug: string; name: string; sort_order: number }>(
        'education_domains?select=slug,name,sort_order&order=sort_order,id',
      );
      return lignes.map((l) => ({ slug: l.slug, nom: l.name, ordre: l.sort_order }));
    },

    async redirections(): Promise<Redirection[]> {
      const lignes = await lireTout<{
        from_division_path: string;
        from_slug: string;
        from_number: number;
        to_number: number;
      }>('public_campus_redirects?select=from_division_path,from_slug,from_number,to_number&order=from_number');
      const adresse = await adresseDesChemins();
      return lignes.map((r) => ({
        de: { chemin: adresse(r.from_division_path), slug: r.from_slug, numero: String(r.from_number) },
        versNumero: String(r.to_number),
      }));
    },

    async anciennesAdresses(): Promise<AncienneAdresse[]> {
      const lignes = await lireTout<{
        former_slug: string;
        former_division_path: string;
        public_number: number;
      }>(
        'public_campus_former_addresses?select=former_slug,former_division_path,public_number&order=public_number,former_slug,former_division_path',
      );
      const adresse = await adresseDesChemins();
      return lignes.map((r) => ({
        chemin: adresse(r.former_division_path),
        slug: r.former_slug,
        numero: String(r.public_number),
      }));
    },

    async resolutionsAdresses(): Promise<ResolutionAdresse[]> {
      const lignes = await lireTout<{
        address_path: string;
        kind: 'geographique' | 'numerotee';
        target_number: number;
        target_slug: string;
      }>(
        'public_campus_address_resolutions?select=address_path,kind,target_number,target_slug&order=address_path',
      );
      return lignes.map((r) => ({
        chemin: r.address_path,
        genre: r.kind,
        versNumero: String(r.target_number),
        versSlug: r.target_slug,
      }));
    },

    ecoles: () => lireLesEcoles(null),
    ecoleDuSite: async (siteId: string) => {
      if (!UUID.test(siteId)) return null;
      return (await lireLesEcoles([siteId]))[0] ?? null;
    },
    ecolesDesSites: async (siteIds: readonly string[]) => {
      const valides = siteIds.filter((id) => UUID.test(id));
      return valides.length === 0 ? [] : lireLesEcoles(valides);
    },
    ecolesListees: async () => {
      const lignes = await lireTout<{
        public_number: number;
        slug: string;
        institution_name: string;
        label: string | null;
        division_id: string;
        division_names: string[];
        updated_at: string;
      }>(
        'public_campuses?select=public_number,slug,institution_name,label,division_id,division_names,updated_at&order=id',
      );
      return lignes
        .map((e) => ({
          numero: String(e.public_number),
          slug: e.slug,
          nom: e.institution_name,
          etiquette: e.label,
          divisionId: e.division_id,
          divisionNoms: sansRepetition(e.division_names),
          misAJourLe: e.updated_at,
        }))
        .sort(parNomPuisSlug);
    },
    ecolesSituees: async () =>
      (
        await lireTout<LigneSituee>(
          'public_campuses?select=public_number,division_id,latitude,longitude&order=public_number',
        )
      ).map(enSituee),
    // Les niveaux et les rythmes viennent dans la ligne de leur école : pas une lecture de plus, et un seul instant. Triés, pour que
    // la ligne relue d'une page à l'autre soit la même. Le jour n'est pas lu : aucune situation de l'accueil n'en dépend.
    ecolesDeLAccueil: async () =>
      (
        await lireTout<
          LigneSituee & {
            public_campus_cycles: { cycle: string }[];
            public_campus_programs: { rhythms: FormationPublique['rythmes'] }[];
          }
        >(
          'public_campuses?select=public_number,division_id,latitude,longitude,public_campus_cycles(cycle),public_campus_programs(rhythms)&public_campus_programs.rhythms=ov.{soir,weekend}&public_campus_cycles.order=cycle&public_campus_programs.order=program_id&order=public_number',
        )
      ).map((e) => ({
        ...enSituee(e),
        niveaux: niveauxConnus(e.public_campus_cycles.map((c) => c.cycle)),
        formations: e.public_campus_programs.map((f) => ({ rythmes: f.rhythms })),
      })),
  };

  /**
   * Les écoles publiées, ou seulement celles de ces sites (lot C1 : l'aperçu de « Ma page » lit la même projection que la
   * construction, avec les mêmes règles de lecture ; ticket 311 : une fiche calculée seule aussi). Les sites se lisent
   * d'abord : leur établissement donne le logo.
   */
  async function lireLesEcoles(siteIds: readonly string[] | null): Promise<EcolePubliee[]> {
      // `eq.<id>` pour un seul, `in.(…)` pour plusieurs.
      const filtre = (ids: readonly string[]) => (ids.length === 1 ? `eq.${ids[0]}` : `in.(${ids.join(',')})`);
      const campusDesSites = siteIds
        ? await lireTout<{ id: string; institution_id: string }>(
            `public_campuses?select=id,institution_id&id=${filtre(siteIds)}&order=id`,
          )
        : null;
      if (campusDesSites && campusDesSites.length === 0) return [];
      // `&campus_id=…` : chaque lecture se borne aux sites ; le logo appartient à l'établissement.
      const du = (champ = 'campus_id') => (siteIds ? `&${champ}=${filtre(siteIds)}` : '');
      const mediasDuSite = campusDesSites
        ? `&or=(campus_id.${filtre(siteIds!)},institution_id.${filtre([...new Set(campusDesSites.map((c) => c.institution_id))])})`
        : '';
      // Pour une seule vue dérivée, une lecture dont elle ne montre rien n'est pas faite.
      const { vue } = options;
      const lirePour = <T>(vues: readonly VueLue[], chemin: string): Promise<T[]> =>
        !vue || vues.includes(vue) ? lireTout<T>(chemin) : Promise.resolve([]);
      const [
        campus,
        cycles,
        formations,
        frais,
        photos,
        agrements,
        medias,
        nouvelles,
        admissions,
        placesPubliques,
        effectifsPublics,
      ] = await Promise.all([
        lireTout<{
          id: string;
          institution_id: string;
          institution_name: string;
          label: string | null;
          // Tel que la base le dit : une valeur ajoutée depuis la dernière mise en ligne du site est possible,
          // et ne casse ni la construction ni la page.
          kind: string;
          slug: string;
          division_id: string;
          division_slugs: string[];
          division_names: string[];
          neighbourhood: string | null;
          landmark: string | null;
          // Lot G : l'école voisine au même lieu, si elle est publiée (absente d'une base pas encore à jour).
          same_place_name?: string | null;
          same_place_number?: number | null;
          // Lot 0, volet 2 (ticket 248) : le numéro de l'enseigne n'est publié qu'en repli, sans contact autorisé
          // (`signboard_phone`), et `public_phone_on_signboard` dit si le contact autorisé est aussi sur l'enseigne.
          // `sign_phone` est celui d'une base pas encore à jour : lu tel quel, comme avant.
          signboard_phone?: string | null;
          public_phone_on_signboard?: boolean | null;
          sign_phone?: string | null;
          public_phone: string | null;
          public_phone_agreed_on: string | null;
          latitude: number | null;
          longitude: number | null;
          verification_state: EcolePubliee['etat'];
          verified_on: string | null;
          curriculum_note: string | null;
          surveyed_at: string | null;
          located_at: string | null;
          // `20261214120000` : d'où vient la position, dite sur la fiche. Absente d'une base pas encore à jour.
          position_source?: 'relais' | 'ecole' | 'carte_en_ligne' | null;
          updated_at: string;
          origin: string;
          school_declared_on: string | null;
          public_number: number;
          institution_acronym?: string | null;
          founded_year?: number | null;
          website_url?: string | null;
          shifts?: string[] | null;
          teaching_languages?: string[] | null;
          // Lot 2 SaaS : absente d'une base pas encore à jour.
          shifts_revision?: string | null;
          // Lot 3 SaaS (`20261206100000`) : la révision des équipements servis et son contenu, dans la même ligne (un seul
          // instant : jamais le contenu d'une lecture avec la révision d'une autre). Absents d'une base pas encore à jour.
          facts_revision?: string | null;
          facts?: EquipementServi[] | null;
          // Lot C2-a (`20261207100000`) : le mot de la direction de l'établissement et sa révision, dans la même ligne,
          // nuls hors d'une fiche confirmée. Absents d'une base pas encore à jour.
          statement_revision?: string | null;
          statement_body?: string | null;
          statement_stated_on?: string | null;
          // Lot C2-b (`20261209100000`) : la révision du contact et ses dates limites, dans la même ligne que
          // `public_phone` (un seul instant). Absents d'une base pas encore à jour.
          contact_revision?: string | null;
          contact_deadlines?: { id: string; school_year: string; deadline: string; declared_on: string }[] | null;
          // Lot 1 éditeur complet (`20261210100000`) : page Facebook autorisée et révisions unifiées des rubriques.
          facebook_url?: string | null;
          vitrine_revisions?: Record<string, string> | null;
        }>(
          vue
            ? 'public_campuses?select=id,institution_id,institution_name,institution_acronym,label,kind,slug,division_id,division_slugs,division_names,neighbourhood,landmark,latitude,longitude,verification_state,verified_on,surveyed_at,located_at,updated_at,origin,school_declared_on,public_number&order=id'
            : `public_campuses?select=*&order=id${du('id')}`,
        ),
        lirePour<{ campus_id: string; cycle: string }>(
          ['recherche', 'points', 'lieux'],
          `public_campus_cycles?select=campus_id,cycle&order=campus_id,cycle${du()}`,
        ),
        lirePour<{
          campus_id: string;
          cycle: Valeur<'niveau'>;
          title: string;
          domain_slug: string | null;
          domain_name: string | null;
          bac_track: Valeur<'bac_track'> | null;
          diploma: Valeur<'diploma_kind'> | null;
          rhythms: Valeur<'study_rhythm'>[];
          program_id: string;
          duration_years?: number | string | null;
          admission_level?: string | null;
          selection?: string | null;
          application_fee_xaf?: number | null;
          diploma_issuer?: string | null;
          details_declared_on?: string | null;
        }>(['recherche'], `public_campus_programs?select=*&order=campus_id,cycle,title${du()}`),
        lirePour<LigneFrais>(['recherche'], `campus_fees?select=*&order=campus_id,created_at,id${du()}`),
        lirePour<{campus_id:string;id:string;taken_at:string|null;storage_path?:string|null}>(['recherche', 'points'], `public_campus_photos?select=campus_id,id,taken_at,storage_path&order=campus_id${du()}`),
        lirePour<LigneAgrementPublic>([], `public_campus_accreditations?select=*&order=campus_id${du()}`),
        lirePour<{
          id: string;
          campus_id: string | null;
          institution_id: string | null;
          kind: string;
          subject: string;
          caption: string | null;
          sort_order: number;
          taken_at: string | null;
          alt_text?: string | null;
          source?: string | null;
          storage_path?: string | null;
          thumb_path?: string | null;
        }>(['recherche'], `public_campus_media?select=id,campus_id,institution_id,kind,subject,caption,sort_order,taken_at,alt_text,source,storage_path,thumb_path&order=${vue ? 'id&kind=in.(logo,cover)' : 'sort_order,id'}${mediasDuSite}`),
        lirePour<{
          id: string;
          campus_id: string;
          kind: string;
          title: string;
          body: string;
          published_on: string;
          provided_by_school: boolean;
          media_path: string | null;
          media_thumb_path?: string | null;
          media_caption: string | null;
        }>([], `public_campus_posts?select=id,campus_id,kind,title,body,published_on,provided_by_school,media_path,media_thumb_path,media_caption&order=published_on.desc,id${du()}`),
        lirePour<{
          campus_id: string;
          school_year: string;
          documents: string[];
          where_to_apply: string | null;
          on_site_only: boolean;
          declared_on: string;
          steps: { step: string; starts_on: string; ends_on: string | null; label?: string | null }[];
        }>([], `public_campus_admissions?select=*&order=campus_id,school_year${du()}`),
        lirePour<{
          id: string;
          campus_id: string;
          cycle: string;
          level_label: string | null;
          state: string;
          detail: string | null;
          said_on: string;
          expires_on: string;
        }>([], `public_campus_openings?select=*&order=campus_id,cycle,level_label${du()}`).catch(() => []),
        lirePour<{
          id: string;
          campus_id: string;
          cycle: string;
          level_label: string | null;
          band: string;
          detail: string | null;
          said_on: string;
        }>([], `public_campus_class_sizes?select=*&order=campus_id,cycle,level_label${du()}`).catch(() => []),
      ]);

      if (options.versionsImages) {
        const dest = options.versionsImages;
        const { versionDeLigne, versionNouvelleDeLigne, versionPhotoDeLigne } = await import(
          './versions-images'
        );
        await Promise.all([
          ...photos.map(async (p) => {
            if (!p.storage_path) return;
            const attendu = rattacheAuSite(p.campus_id);
            const version = await versionPhotoDeLigne(
              { id: p.id, campus_id: p.campus_id, storage_path: p.storage_path },
              attendu,
            );
            if (version)
              dest.set(`${cleDImage({ dossier: 'photos', id: p.id })}|${attendu}`, {
                version,
                chemins: { plein: p.storage_path, mini: null },
              });
          }),
          ...medias.map(async (m) => {
            if (!m.storage_path) return;
            const attendu =
              m.kind === 'logo' && m.institution_id
                ? rattacheALEtablissement(m.institution_id)
                : m.campus_id
                  ? rattacheAuSite(m.campus_id)
                  : null;
            if (!attendu) return;
            const version = await versionDeLigne(
              {
                id: m.id,
                campus_id: m.campus_id,
                institution_id: m.institution_id,
                kind: m.kind,
                storage_path: m.storage_path,
                thumb_path: m.thumb_path ?? null,
              },
              attendu,
            );
            if (version)
              dest.set(`${cleDImage({ dossier: 'medias', id: m.id })}|${attendu}`, {
                version,
                chemins: { plein: m.storage_path, mini: m.thumb_path ?? null },
              });
          }),
          ...nouvelles.map(async (n) => {
            if (!n.media_path) return;
            const attendu = rattacheALaNouvelle(n.campus_id);
            const version = await versionNouvelleDeLigne(
              {
                id: n.id,
                campus_id: n.campus_id,
                media_path: n.media_path,
                media_thumb_path: n.media_thumb_path ?? null,
              },
              attendu,
            );
            if (version)
              dest.set(`${cleDImage({ dossier: 'medias', id: n.id })}|${attendu}`, {
                version,
                chemins: { plein: n.media_path, mini: n.media_thumb_path ?? null },
              });
          }),
        ]);
      }

      // v2 (13/11) : les images publiques. Une valeur inconnue (ajoutée à la base après la dernière mise en ligne) se lit
      // « autre », jamais une erreur ; le logo appartient à l'école, la couverture et la galerie au site.
      const sujet = (v: string): MediaPublic['sujet'] =>
        (listes.media_subject as readonly string[]).includes(v) ? (v as MediaPublic['sujet']) : 'autre';
      const versMedia = (m: (typeof medias)[number]): MediaPublic => {
        const src =
          m.source && (listes.media_source as readonly string[]).includes(m.source)
            ? (m.source as NonNullable<MediaPublic['source']>)
            : null;
        return {
          id: m.id,
          sujet: sujet(m.subject),
          legende: m.caption,
          prisLe: m.taken_at,
          altText: m.alt_text ?? null,
          ...(src ? { source: src } : {}),
        };
      };
      const logoDe = new Map<string, MediaPublic>();
      const mediasDe = new Map<string, MediasEcole>();
      for (const m of medias) {
        if (m.kind === 'logo' && m.institution_id) {
          logoDe.set(m.institution_id, versMedia(m));
          continue;
        }
        if (!m.campus_id) continue;
        const d = mediasDe.get(m.campus_id) ?? { logo: null, couverture: null, galerie: [] };
        if (m.kind === 'cover') d.couverture = versMedia(m);
        else if (m.kind === 'gallery') d.galerie.push(versMedia(m));
        mediasDe.set(m.campus_id, d);
      }
      const nouvellesDe = new Map<string, NouvellePublique[]>();
      const genreNouvelle = (v: string): NouvellePublique['genre'] =>
        (listes.post_kind as readonly string[]).includes(v) ? (v as NouvellePublique['genre']) : 'autre';
      for (const n of nouvelles)
        nouvellesDe.set(n.campus_id, [
          ...(nouvellesDe.get(n.campus_id) ?? []),
          {
            id: n.id,
            genre: genreNouvelle(n.kind),
            titre: n.title,
            texte: n.body,
            publieeLe: n.published_on,
            fournieParLEcole: n.provided_by_school,
            // L'image d'une nouvelle se sert sous l'identifiant de la nouvelle (la vue ne donne pas celui de l'image).
            media: n.media_path
              ? { id: n.id, sujet: 'activite', legende: n.media_caption, prisLe: null }
              : null,
          },
        ]);
      // L'admission la plus récente du site (une par année scolaire) ; ses étapes inconnues se laissent de côté.
      const admissionDe = new Map<string, AdmissionPublique>();
      for (const a of admissions) {
        const etapes = (a.steps ?? [])
          .filter((x) => (listes.admission_step as readonly string[]).includes(x.step))
          .map((x) => ({
            etape: x.step as AdmissionPublique['etapes'][number]['etape'],
            debut: x.starts_on,
            fin: x.ends_on,
            libelle: x.label ?? null,
          }));
        const deja = admissionDe.get(a.campus_id);
        if (deja && deja.anneeScolaire.localeCompare(a.school_year) > 0) continue;
        admissionDe.set(a.campus_id, {
          anneeScolaire: a.school_year,
          pieces: a.documents ?? [],
          ouDeposer: a.where_to_apply,
          surPlaceSeulement: a.on_site_only,
          declareeLe: a.declared_on,
          etapes,
        });
      }
      const parmi = <K extends 'study_shift' | 'teaching_language'>(cle: K, valeurs: string[] | null | undefined) =>
        (valeurs ?? []).filter((v): v is (typeof listes)[K][number] => (listes[cle] as readonly string[]).includes(v));
      const selection = (v: string | null | undefined) =>
        v && (listes.selection_kind as readonly string[]).includes(v)
          ? (v as (typeof listes.selection_kind)[number])
          : null;

      const versAgrement = (a: LigneAgrementPublic): AgrementPublic => ({
        genre: a.kind,
        precision: a.custom_kind,
        reference: a.reference,
        delivreLe: a.issued_on,
        sourceTexte: a.source_label,
        sourceLien: a.source_url,
        preuve: a.evidence ?? null,
      });
      const agrementDeLEcole = new Map(
        agrements.filter((a) => a.program_id === null).map((a) => [a.campus_id, versAgrement(a)]),
      );
      const agrementDeLaFiliere = new Map(
        agrements.filter((a) => a.program_id !== null).map((a) => [a.program_id, versAgrement(a)]),
      );
      // Lot C2-a : le mot vient avec sa révision, dans la ligne du site (jamais le texte d'une lecture avec la révision
      // d'une autre) ; la vue ne le donne que sur une fiche confirmée par la direction.
      const motDe = new Map<string, { texte: string; ditLe: string }>();
      for (const e of campus) {
        if (!vue && e.statement_revision === undefined)
          throw new Error('Catalogue sans le mot servi : appliquer la migration 20261207100000 avant ce code.');
        if (e.statement_body && e.statement_stated_on)
          motDe.set(e.id, { texte: e.statement_body, ditLe: e.statement_stated_on });
      }
      // Lot C2-b : les dates limites d'inscription viennent avec la révision du contact dans la ligne du site (un seul
      // instant avec `public_phone`).
      const inscriptionsDe = new Map<string, DateInscription[]>();
      for (const e of campus) {
        if (!vue && (e.contact_revision === undefined || e.contact_deadlines === undefined))
          throw new Error('Catalogue sans le contact servi : appliquer la migration 20261209100000 avant ce code.');
        inscriptionsDe.set(
          e.id,
          (e.contact_deadlines ?? []).map((d) => ({
            id: d.id,
            anneeScolaire: d.school_year,
            limite: d.deadline,
            declareeLe: d.declared_on,
          })),
        );
      }
      const photosDe=new Map(photos.map(p=>[p.campus_id,{id:p.id,prisLe:p.taken_at}]));
      const cyclesDe = new Map<string, string[]>();
      for (const c of cycles) cyclesDe.set(c.campus_id, [...(cyclesDe.get(c.campus_id) ?? []), c.cycle]);
      // Lot 3 SaaS : les équipements de la révision annoncée, lus dans la ligne du site. Une base sans eux (migration
      // `20261206100000` pas encore appliquée) arrête la construction : publier des fiches vidées de leurs équipements
      // serait faux.
      const equipementsDe=new Map<string,Equipement[]>();
      for (const e of campus) {
        if (!vue && e.facts === undefined)
          throw new Error('Catalogue sans les équipements servis : appliquer la migration 20261206100000 avant ce code.');
        equipementsDe.set(e.id, (e.facts ?? []).map((f) => versEquipement(ligneServie(e.id, f))));
      }
      const fraisDe = new Map<string, FraisEcole[]>();
      for (const f of frais) fraisDe.set(f.campus_id, [...(fraisDe.get(f.campus_id) ?? []), versFrais(f)]);
      const placesDe = new Map<string, NonNullable<EcolePubliee['placesPubliques']>>();
      for (const o of placesPubliques) {
        if (
          !(listes.niveau as readonly string[]).includes(o.cycle) ||
          !(listes.opening_state as readonly string[]).includes(o.state)
        )
          continue;
        placesDe.set(o.campus_id, [
          ...(placesDe.get(o.campus_id) ?? []),
          {
            id: o.id,
            cycle: o.cycle as Valeur<'niveau'>,
            classe: o.level_label,
            etat: o.state as Valeur<'opening_state'>,
            precision: o.detail,
            ditLe: o.said_on,
            expireLe: o.expires_on,
          },
        ]);
      }
      const effectifsDe = new Map<string, NonNullable<EcolePubliee['effectifsPublics']>>();
      for (const s of effectifsPublics) {
        if (
          !(listes.niveau as readonly string[]).includes(s.cycle) ||
          !(listes.class_size_band as readonly string[]).includes(s.band)
        )
          continue;
        effectifsDe.set(s.campus_id, [
          ...(effectifsDe.get(s.campus_id) ?? []),
          {
            id: s.id,
            cycle: s.cycle as Valeur<'niveau'>,
            classe: s.level_label,
            tranche: s.band as Valeur<'class_size_band'>,
            precision: s.detail,
            ditLe: s.said_on,
          },
        ]);
      }
      const formationsDe = new Map<string, FormationPublique[]>();
      for (const f of formations) {
        formationsDe.set(f.campus_id, [
          ...(formationsDe.get(f.campus_id) ?? []),
          {
            cycle: f.cycle,
            titre: f.title,
            domaine: f.domain_slug && f.domain_name ? { slug: f.domain_slug, nom: f.domain_name } : null,
            serie: f.bac_track,
            diplome: f.diploma,
            rythmes: f.rhythms,
            agrement: agrementDeLaFiliere.get(f.program_id) ?? null,
            id: f.program_id,
            dureeAnnees: f.duration_years == null ? null : Number(f.duration_years),
            niveauDemande: f.admission_level ?? null,
            selection: selection(f.selection),
            fraisDossier: f.application_fee_xaf ?? null,
            delivrePar: f.diploma_issuer ?? null,
            detailsDitsLe: f.details_declared_on ?? null,
          },
        ]);
      }

      return campus
        .map((e): EcolePubliee => {
          const adresse = sansRepetition(e.division_slugs);
          return {
            id: e.id,
            photo: photosDe.get(e.id)??null,
            agrement: agrementDeLEcole.get(e.id) ?? null,
            motDirection: motDe.get(e.id) ?? null,
            inscriptions: inscriptionsDe.get(e.id) ?? [],
            institutionId: e.institution_id,
            divisionId: e.division_id,
            slug: e.slug,
            numero: String(e.public_number),
            nom: e.institution_name,
            etiquette: e.label,
            // L'arrondissement s'il y en a un (niveau 3 : quatrième adresse), sinon la division la plus fine.
            arrondissement: e.division_slugs[3] ?? adresse[adresse.length - 1] ?? '',
            adresse,
            divisionNoms: sansRepetition(e.division_names),
            quartier: e.neighbourhood,
            typeEcole: typeConnu(e.kind),
            niveaux: niveauxConnus(cyclesDe.get(e.id) ?? []),
            programme: e.curriculum_note,
            formations: formationsDe.get(e.id) ?? [],
            repere: e.landmark,
            memeLieu:
              e.same_place_name && e.same_place_number != null
                ? { nom: e.same_place_name, numero: String(e.same_place_number) }
                : null,
            numeroEnseigne: numeroEnseigne(e),
            frais: fraisDe.get(e.id) ?? [],
            equipements: equipementsDe.get(e.id) ?? [],
            contactPublic: e.public_phone && e.public_phone_agreed_on ? { numero: e.public_phone, accordLe: e.public_phone_agreed_on } : null,
            latitude: e.latitude,
            longitude: e.longitude,
            etat: e.verification_state,
            verifieeLe: e.verified_on,
            releveeLe: e.surveyed_at,
            situeeLe: e.located_at,
            sourcePosition: e.position_source ?? null,
            misAJourLe: e.updated_at,
            // Ticket 316 : ce que Contact, Contribution et le QR écrivent de l'école. Les lectures d'une vue, à la visite, n'en font rien.
            ...(vue ? {} : { identite: identiteDeLigne(e) }),
            origine: e.origin,
            declareeLe: e.school_declared_on,
            sigle: e.institution_acronym ?? null,
            fondeeEn: e.founded_year ?? null,
            siteWeb: e.website_url ?? null,
            facebookUrl: e.facebook_url ?? null,
            horaires: parmi('study_shift', e.shifts),
            revisionHoraires: e.shifts_revision ?? null,
            revisionEquipements: e.facts_revision ?? null,
            revisionMot: e.statement_revision ?? null,
            revisionContact: e.contact_revision ?? null,
            ...(e.vitrine_revisions
              ? { revisionsVitrine: e.vitrine_revisions as NonNullable<EcolePubliee['revisionsVitrine']> }
              : {}),
            ...(placesDe.get(e.id)?.length ? { placesPubliques: placesDe.get(e.id)! } : {}),
            ...(effectifsDe.get(e.id)?.length ? { effectifsPublics: effectifsDe.get(e.id)! } : {}),
            langues: parmi('teaching_language', e.teaching_languages),
            medias: {
              ...(mediasDe.get(e.id) ?? { couverture: null, galerie: [] }),
              logo: logoDe.get(e.institution_id) ?? null,
            },
            nouvelles: nouvellesDe.get(e.id) ?? [],
            admission: admissionDe.get(e.id) ?? null,
          };
        })
        .sort(parNomPuisSlug);
  }
}
