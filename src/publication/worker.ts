/**
 * Le Worker de la publication ciblée (ticket 311, essai, fermé par défaut). Pour une fiche (son lien court, ses photos), le
 * registre dit ce qui se sert : la page calculée à la publication, le fichier construit, « absente » ou « indisponible ». Aucune
 * visite ne calcule de fiche. Réglage `base` (défaut) : la base confirme aussi le droit de servir à chaque visite ; injoignable, la
 * réponse est 503, sans contenu. L'accueil, « Toutes les villes », la page « Les écoles », les lieux, les trois fichiers de la
 * recherche et de la carte, le plan du site et `llms.txt`, eux, se recalculent à chaque visite (ticket 316). Le reste du site reste
 * les fichiers construits.
 */
import { obtenirLecturesDeFiche } from '../infra/index';
import {
  aConfirmer,
  cheminNormalise,
  copieAJour,
  demandeDe,
  estRessourceDeFiche,
  ressourceFraiche,
  type DemandeImage,
  type DemandeIndex,
  type DemandeLieu,
  type DemandeRessource,
  type DemandeVue,
} from '../modele/publication';
import { cleDImage, empreinteDeGalerie, imageDuFichier } from '../modele/image-servie';
import { VIGNETTES_SUR_LA_FICHE } from '../modele/vitrine';
import { corpsDeLaVue } from '../modele/vues-derivees';
import { DELAI_DE_LA_VISITE_MS, ORIGINE_INTERNE, type EnvPublication } from './environnement';
import { sansImagesAbsentes } from './images';
import { corpsDeLIndex } from './index-public';
import { brancher, CHEMIN_MANIFESTE, lireManifeste, type Manifeste } from './manifeste';
import type { ReponseDeService } from './registre';
import { base, rendreLieu, rendreListe, rendrePage } from './rendu';

export { RegistrePublication } from './registre';

/** D'où vient la réponse : `calculee` (une fiche à sa publication ; l'accueil, « Toutes les villes », la liste, un lieu, une vue, le
 * plan du site ou `llms.txt` à la visite), `construite`, `absente`, `indisponible`. */
const ORIGINE = 'X-NTanova-Fiche';

type DemandeDePage = { genre: 'fiche' | 'lienCourt'; numero: number; canonique: string };

interface Contexte {
  waitUntil(promesse: Promise<unknown>): void;
}

export default {
  async fetch(request: Request, env: EnvPublication, contexte: Contexte): Promise<Response> {
    const url = new URL(request.url);
    brancher(env.ASSETS);
    // Le manifeste est pour le Worker seul, qui le lit par la liaison.
    if (cheminNormalise(url.pathname) === CHEMIN_MANIFESTE) return absente(env, request.method);
    if (url.pathname.startsWith('/_publication/')) return administration(request, env, url);
    const demande = demandeDe(url.pathname);
    if (demande.genre === 'passe' || (request.method !== 'GET' && request.method !== 'HEAD'))
      return env.ASSETS.fetch(request);
    try {
      if (demande.genre === 'liste')
        return url.pathname === demande.canonique
          ? await envoyerLeCalcul(request, env, demande.canonique, await rendreListe(env, contexte))
          : redirection(`${demande.canonique}${url.search}`);
      if (demande.genre === 'page')
        return url.pathname === demande.canonique
          ? await envoyerLeCalcul(
              request,
              env,
              demande.canonique,
              await rendrePage(env, contexte, demande.page),
            )
          : redirection(`${demande.canonique}${url.search}`);
      if (demande.genre === 'lieu') return await servirLieu(request, env, contexte, url, demande);
      if (demande.genre === 'vue') return await servirVue(request, env, url, demande);
      if (demande.genre === 'index') return await servirIndex(request, env, url, demande);
      if (demande.genre === 'image') return await servirImage(request, env, url, demande);
      if (estRessourceDeFiche(demande.genre))
        return await servirRessource(request, env, url, demande as DemandeRessource);
      if (demande.genre === 'photos')
        return await servirGalerie(request, env, url, demande.numero, demande.canonique);
      return await servir(request, env, contexte, url, demande as DemandeDePage);
    } catch (e) {
      console.error(`publication : ${e instanceof Error ? e.message : String(e)}`);
      return indisponible(
        env,
        request.method,
        demande.genre === 'page'
          ? PAGE_INDISPONIBLE
          : ['liste', 'lieu', 'index'].includes(demande.genre)
            ? LISTE_INDISPONIBLE
            : undefined,
      );
    }
  },
  /** La tâche planifiée ne fait que réveiller le registre : son alarme relève ensuite seule. */
  async scheduled(_: unknown, env: EnvPublication): Promise<void> {
    await registre(env, '/reveiller');
  },
};

/**
 * Les cinq ressources statiques numérotées (ticket 316) : jamais remplacées par le HTML d'une fiche, jamais traitées comme
 * une redirection vers une autre école, toujours jugées par le registre puis par la base (existence et fraîcheur) avant toute
 * lecture du serveur de fichiers.
 */
async function servirRessource(
  request: Request,
  env: EnvPublication,
  url: URL,
  demande: DemandeRessource,
): Promise<Response> {
  const manifeste = await lireManifeste();
  const reponse = (await registre(env, '/servir', {
    numero: demande.numero,
    genre: demande.genre,
    chemin: demande.canonique,
    construitLe: manifeste.construitLe,
    montre: [],
  })) as ReponseDeService;
  if (reponse.decision === 'retiree') return absente(env, request.method);

  const droitsParLaBase = (env.PUBLICATION_DROITS ?? 'base') !== 'registre';
  let majBase: string | null | undefined;
  if (droitsParLaBase) {
    let publiees: Map<number, string | null>;
    try {
      const b = base();
      if (!b) throw new Error('Base non réglée.');
      publiees = await (
        await obtenirLecturesDeFiche()
      ).lireVersionsPubliees(b, [demande.numero], AbortSignal.timeout(DELAI_DE_LA_VISITE_MS));
    } catch {
      // Le droit de servir est inconnu : aucun contenu.
      return indisponible(env, request.method);
    }
    // Absente du résultat : plus publiée (404). Une ligne sans version valide reste publiée, sa fraîcheur inconnue (503).
    if (!publiees.has(demande.numero)) return absente(env, request.method);
    majBase = publiees.get(demande.numero);
  }

  // Un fichier absent reste absent (ex. affiche d'une fiche non confirmée ou mauvais nom d'image).
  if (!(
    manifeste.ressources?.has(demande.canonique) ?? (await fichierPresent(env, demande.canonique))
  ))
    return absente(env, request.method);

  const fraiche = droitsParLaBase
    ? ressourceFraiche({ majConstruite: manifeste.versions?.[String(demande.numero)], majBase })
    : reponse.decision !== 'perimee';
  if (!fraiche) return indisponible(env, request.method);
  return envoyerLeFichier(request, env, url, demande.canonique);
}

/** Une fois le droit et la fraîcheur établis : le fichier construit ou, comme les fichiers, le renvoi à son adresse canonique. */
async function envoyerLeFichier(
  request: Request,
  env: EnvPublication,
  url: URL,
  canonique: string,
): Promise<Response> {
  if (url.pathname !== canonique) return redirection(`${canonique}${url.search}`);
  const fichier = await env.ASSETS.fetch(request);
  if (fichier.status === 404) return absente(env, request.method);
  const sortie = new Response(fichier.status === 304 ? null : fichier.body, fichier);
  sortie.headers.set(ORIGINE, 'construite');
  return sortie;
}

/** Le manifeste ne recense pas ce fichier (ancien ou partiel) : le serveur de fichiers répond, sans corps. */
async function fichierPresent(env: EnvPublication, canonique: string): Promise<boolean> {
  const fichier = await env.ASSETS.fetch(
    new Request(new URL(encodeURI(canonique), ORIGINE_INTERNE), {
      method: 'HEAD',
      redirect: 'manual',
    }),
  );
  return fichier.status !== 404;
}

/**
 * Une image d'école, toutes ses tailles (ticket 316) : servie seulement si la base la dit encore publique, pour la fiche qui
 * l'attendait à la construction, dans la version même de ses octets (contrôles du lot 3a). Le retrait d'un site ne ferme pas le
 * logo qu'un autre site montre encore. La base muette, seul un retrait déjà connu du registre ferme en 404.
 */
async function servirImage(
  request: Request,
  env: EnvPublication,
  url: URL,
  { canonique }: DemandeImage,
): Promise<Response> {
  const manifeste = await lireManifeste();
  const image = imageDuFichier(canonique);
  const construite =
    image && manifeste.fichiers.has(canonique) ? manifeste.images?.[cleDImage(image)] : undefined;
  if (!image || !construite)
    return manifeste.fichiers.has(canonique) || (await fichierPresent(env, canonique))
      ? indisponible(env, request.method)
      : absente(env, request.method);
  const selonLeRegistre = async () =>
    (
      (await registre(env, '/images', {
        numeros: construite.numeros,
        construitLe: manifeste.construitLe,
      })) as Pick<ReponseDeService, 'decision'>
    ).decision;

  if (env.PUBLICATION_DROITS === 'registre') {
    const decision = await selonLeRegistre();
    if (decision === 'retiree') return absente(env, request.method);
    if (decision === 'perimee') return indisponible(env, request.method);
  } else {
    let version: string | null;
    try {
      const b = base();
      if (!b) throw new Error('Base non réglée.');
      version = await (
        await obtenirLecturesDeFiche()
      ).lireVersionImage(
        b,
        image.dossier,
        image.id,
        construite.attendu,
        AbortSignal.timeout(DELAI_DE_LA_VISITE_MS),
      );
    } catch {
      return (await selonLeRegistre()) === 'retiree'
        ? absente(env, request.method)
        : indisponible(env, request.method);
    }
    if (version === null) return absente(env, request.method);
    if (version !== construite.version) return indisponible(env, request.method);
  }
  return envoyerLeFichier(request, env, url, canonique);
}

/**
 * La recherche, les points ou les compteurs de la carte (ticket 316) : ce que la base publie en ce moment, par le calcul même
 * de la construction. Vérifier les écoles du fichier construit ne dirait rien d'un ajout ni d'une photo retirée, et une seule
 * différence le fermerait jusqu'à la construction suivante. Le fichier ne donne donc que ses en-têtes, et son ETag n'est jamais
 * reconnu : celui de la vue est l'empreinte de ses octets. Le réglage `registre` ne change rien ici : le registre ne sait pas
 * tout ce que ces vues montrent. Une lecture manquante, une seule, et rien ne sort (503). Comme la page « Les écoles », la recherche
 * n'annonce pas une image que la dernière construction n'a pas écrite : la carte redessinée au premier geste la montrerait cassée.
 */
async function servirVue(
  request: Request,
  env: EnvPublication,
  url: URL,
  { vue, canonique }: DemandeVue,
): Promise<Response> {
  if (url.pathname !== canonique) return redirection(`${canonique}${url.search}`);
  const b = base();
  if (!b) throw new Error('Base non réglée.');
  const donnees = await (
    await obtenirLecturesDeFiche()
  ).lireDonneesDeVue(b, vue, AbortSignal.timeout(DELAI_DE_LA_VISITE_MS));
  if (vue === 'recherche') {
    const { fichiers } = await lireManifeste();
    donnees.ecoles = donnees.ecoles.map((e) => sansImagesAbsentes(e, fichiers));
  }
  return envoyerLeCalcul(request, env, canonique, corpsDeLaVue(vue, donnees));
}

/**
 * Le plan du site ou `llms.txt` (ticket 316), comme une vue : ce que la base publie en ce moment, jamais le fichier construit, qui
 * nommerait une école retirée et tairait une école ajoutée.
 */
async function servirIndex(
  request: Request,
  env: EnvPublication,
  url: URL,
  { index, canonique }: DemandeIndex,
): Promise<Response> {
  if (url.pathname !== canonique) return redirection(`${canonique}${url.search}`);
  const b = base();
  if (!b) throw new Error('Base non réglée.');
  return envoyerLeCalcul(request, env, canonique, await corpsDeLIndex(b, index));
}

/**
 * La page d'un lieu ou le renvoi d'un ancien lien (ticket 316), tels qu'une construction propre les écrirait en ce moment. Un lieu
 * construit qui n'a plus de page répond 404, jamais son fichier. Les autres adresses sans numéro sont celles d'avant d'une école,
 * ou n'existent pas : les fichiers répondent, comme aujourd'hui. Base muette, seule une telle page construite sort encore ; une
 * adresse inconnue est peut-être un lieu apparu depuis (503).
 */
async function servirLieu(
  request: Request,
  env: EnvPublication,
  contexte: Contexte,
  url: URL,
  { chemin, canonique }: DemandeLieu,
): Promise<Response> {
  const { lieux, entetes } = await lireManifeste();
  // `…/index/` s'écrit aussi pour le dossier d'avant : un lieu construit de ce nom ne doit pas sortir comme un fichier ordinaire.
  const autreQuUnLieu = lieux?.has(chemin) === false && !lieux.has(`${chemin}/index`);
  let html: string | null;
  try {
    html = await rendreLieu(env, contexte, chemin);
  } catch (e) {
    if (autreQuUnLieu && (await fichierPresent(env, canonique))) return env.ASSETS.fetch(request);
    throw e;
  }
  if (html === null)
    return autreQuUnLieu ? env.ASSETS.fetch(request) : absente(env, request.method);
  if (url.pathname !== canonique) return redirection(`${canonique}${url.search}`);
  return envoyer(
    request,
    new Headers({ ...entetes, 'Content-Type': 'text/html; charset=utf-8' }),
    html,
  );
}

/** Un corps calculé à cette visite. Le fichier construit ne donne que ses en-têtes. */
async function envoyerLeCalcul(
  request: Request,
  env: EnvPublication,
  canonique: string,
  corps: string,
): Promise<Response> {
  const fichier = await env.ASSETS.fetch(
    new Request(new URL(canonique, ORIGINE_INTERNE), { method: 'HEAD' }),
  );
  if (!fichier.ok) throw new Error(`Fichier construit absent : ${canonique}`);
  const entetes = new Headers(fichier.headers);
  entetes.delete('Content-Length');
  return envoyer(request, entetes, corps);
}

/** Avec l'empreinte de ses octets, `304` et `HEAD`. */
async function envoyer(request: Request, entetes: Headers, corps: string): Promise<Response> {
  const octets = new TextEncoder().encode(corps);
  entetes.set('Cache-Control', 'public, max-age=0, must-revalidate');
  const empreinte = new Uint8Array(await crypto.subtle.digest('SHA-256', octets)).subarray(0, 16);
  const etag = `"${[...empreinte].map((o) => o.toString(16).padStart(2, '0')).join('')}"`;
  entetes.set('ETag', etag);
  entetes.set(ORIGINE, 'calculee');
  if (copieAJour(request.headers.get('If-None-Match'), etag))
    return new Response(null, { status: 304, headers: entetes });
  return new Response(request.method === 'HEAD' ? null : octets, { headers: entetes });
}

/**
 * La page des photos d'une école (ticket 316) : servie seulement si la base montrerait exactement la même (nom, adresse, photos,
 * ordre, légendes, dates) et si chaque photo a la version construite. Sinon 503 jusqu'à la construction suivante ; 404 si l'école
 * n'est plus publiée ou n'a plus assez de photos pour cette page. Une autre modification de l'école ne la ferme pas.
 */
async function servirGalerie(
  request: Request,
  env: EnvPublication,
  url: URL,
  numero: number,
  canonique: string,
): Promise<Response> {
  const manifeste = await lireManifeste();
  const selonLeRegistre = async () =>
    (
      (await registre(env, '/servir', {
        numero,
        genre: 'photos',
        chemin: canonique,
        construitLe: manifeste.construitLe,
        montre: [],
      })) as ReponseDeService
    ).decision;

  let fraiche: boolean;
  if (env.PUBLICATION_DROITS === 'registre') {
    const decision = await selonLeRegistre();
    if (decision === 'retiree') return absente(env, request.method);
    fraiche = decision !== 'perimee';
  } else {
    let galerie;
    try {
      const b = base();
      if (!b) throw new Error('Base non réglée.');
      galerie = await (
        await obtenirLecturesDeFiche()
      ).lireGalerie(b, numero, AbortSignal.timeout(DELAI_DE_LA_VISITE_MS));
    } catch {
      return (await selonLeRegistre()) === 'retiree'
        ? absente(env, request.method)
        : indisponible(env, request.method);
    }
    if (!galerie || galerie.photos.length <= VIGNETTES_SUR_LA_FICHE)
      return absente(env, request.method);
    const { versions } = galerie;
    fraiche =
      (await empreinteDeGalerie(galerie)) === manifeste.galeries?.[String(numero)] &&
      galerie.photos.every(({ id }) => {
        const construite = manifeste.images?.[cleDImage({ dossier: 'medias', id })]?.version;
        return construite !== undefined && versions.get(id) === construite;
      });
  }
  if (!manifeste.pages[canonique] && !(await fichierPresent(env, canonique)))
    return absente(env, request.method);
  if (!fraiche) return indisponible(env, request.method);
  return envoyerLeFichier(request, env, url, canonique);
}

async function servir(
  request: Request,
  env: EnvPublication,
  contexte: Contexte,
  url: URL,
  demande: DemandeDePage,
): Promise<Response> {
  const manifeste = await lireManifeste();
  const construite = manifeste.pages[demande.canonique];
  const reponse = (await registre(env, '/servir', {
    numero: demande.numero,
    genre: demande.genre,
    chemin: demande.canonique,
    construitLe: manifeste.construitLe,
    montre: construite?.montre ?? [],
  })) as ReponseDeService;
  if (reponse.decision === 'retiree') return absente(env, request.method);

  if ((env.PUBLICATION_DROITS ?? 'base') !== 'registre') {
    const renvoie = reponse.decision === 'construite' && (construite?.renvoi ?? false);
    const aVoir = aConfirmer(demande.numero, renvoie, reponse.montre);
    let publiees: Set<number>;
    try {
      const b = base();
      if (!b) throw new Error('Base non réglée.');
      publiees = await (
        await obtenirLecturesDeFiche()
      ).lirePubliees(b, aVoir, AbortSignal.timeout(DELAI_DE_LA_VISITE_MS));
    } catch {
      // Le droit de servir est inconnu : aucun contenu.
      return indisponible(env, request.method);
    }
    const manque = aVoir.filter((n) => !publiees.has(n));
    if (manque.length > 0) {
      if (renvoie || manque.includes(demande.numero)) return absente(env, request.method);
      // La page montre une fiche que la base ne publie plus : à recalculer avant de la servir.
      if (demande.genre === 'fiche')
        contexte.waitUntil(registre(env, '/reparer', { numero: demande.numero }));
      return indisponible(env, request.method);
    }
  }

  // Comme les fichiers : une autre écriture de l'adresse renvoie à la canonique.
  if (url.pathname !== demande.canonique) return redirection(`${demande.canonique}${url.search}`);
  if (reponse.decision === 'perimee') return indisponible(env, request.method);
  if (reponse.decision === 'deplacee') return redirection(`${reponse.chemin!}${url.search}`);
  if (reponse.decision === 'calculee') return calculee(request, manifeste, reponse);
  const fichier = await env.ASSETS.fetch(request);
  const sortie = new Response(fichier.status === 304 ? null : fichier.body, fichier);
  sortie.headers.set(ORIGINE, 'construite');
  return sortie;
}

/** Une page calculée, avec les en-têtes que Cloudflare pose sur les fichiers, `ETag`, `304` et `HEAD`. */
function calculee(request: Request, manifeste: Manifeste, r: ReponseDeService): Response {
  const entetes = new Headers(manifeste.entetes);
  entetes.set('Content-Type', 'text/html; charset=utf-8');
  entetes.set('Cache-Control', 'public, max-age=0, must-revalidate');
  entetes.set('ETag', r.etiquette!);
  entetes.set(ORIGINE, 'calculee');
  if (request.headers.get('If-None-Match') === r.etiquette)
    return new Response(null, { status: 304, headers: entetes });
  return new Response(request.method === 'HEAD' ? null : r.html!, { headers: entetes });
}

function redirection(vers: string): Response {
  return new Response(null, {
    status: 307,
    headers: { Location: vers, 'Cache-Control': 'no-store' },
  });
}

async function enTetesDuSite(): Promise<Headers> {
  return new Headers((await lireManifeste().catch(() => null))?.entetes);
}

async function absente(env: EnvPublication, methode = 'GET'): Promise<Response> {
  // Une adresse qui n'existe pas : la page 404 du site, avec son code.
  const page = await env.ASSETS.fetch(
    new Request(new URL('/__fiche-absente__', ORIGINE_INTERNE), { method: methode }),
  );
  const sortie = new Response(methode === 'HEAD' ? null : page.body, {
    status: 404,
    headers: page.headers,
  });
  for (const [nom, valeur] of await enTetesDuSite()) sortie.headers.set(nom, valeur);
  sortie.headers.delete('ETag');
  sortie.headers.set('Cache-Control', 'no-store');
  sortie.headers.set(ORIGINE, 'absente');
  return sortie;
}

const pageIndisponible = (titre: string, lien: string) => `<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex"><title>${titre} · NTanova</title></head>
<body><h1>${titre}</h1><p>Réessayez dans un instant.</p><p>${lien}</p></body></html>`;
const INDISPONIBLE = pageIndisponible(
  'Fiche momentanément indisponible',
  '<a href="/ecoles/">Toutes les écoles</a>',
);
// Un lien vide redemande la même adresse, choix compris.
const REESSAYER = '<a href="">Réessayer</a>';
const LISTE_INDISPONIBLE = pageIndisponible('Liste momentanément indisponible', REESSAYER);
const PAGE_INDISPONIBLE = pageIndisponible('Page momentanément indisponible', REESSAYER);

async function indisponible(
  env: EnvPublication,
  methode = 'GET',
  page = INDISPONIBLE,
): Promise<Response> {
  brancher(env.ASSETS);
  const entetes = await enTetesDuSite();
  entetes.set('Content-Type', 'text/html; charset=utf-8');
  entetes.set('Cache-Control', 'no-store');
  entetes.set('Retry-After', '30');
  entetes.set(ORIGINE, 'indisponible');
  return new Response(methode === 'HEAD' ? null : page, { status: 503, headers: entetes });
}

// L'administration ------------------------------------------------------------------------------------------------------

async function registre(env: EnvPublication, chemin: string, corps?: unknown): Promise<unknown> {
  const objet = env.REGISTRE.get(env.REGISTRE.idFromName('publication'));
  const r = await objet.fetch(
    `https://registre${chemin}`,
    corps === undefined ? undefined : { method: 'POST', body: JSON.stringify(corps) },
  );
  if (!r.ok) throw new Error(`registre ${chemin} : ${r.status}`);
  return r.json();
}

async function memeSecret(a: string, b: string): Promise<boolean> {
  const [x, y] = await Promise.all(
    [a, b].map(
      async (s) =>
        new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(s))),
    ),
  );
  return x!.reduce((difference, o, i) => difference | (o ^ y![i]!), 0) === 0;
}

/** L'état du registre, avec le secret seulement. Aucune adresse ne publie ni ne retire : cela vient de la base. */
async function administration(request: Request, env: EnvPublication, url: URL): Promise<Response> {
  if (!env.PUBLICATION_SECRET) return absente(env, request.method);
  const jeton = request.headers.get('Authorization') ?? '';
  if (!(await memeSecret(jeton, `Bearer ${env.PUBLICATION_SECRET}`)))
    return new Response(null, { status: 401, headers: { 'Cache-Control': 'no-store' } });
  if (url.pathname === '/_publication/etat' && request.method === 'GET')
    return Response.json(await registre(env, '/etat'));
  if (
    url.pathname === '/_publication/essai' &&
    env.PUBLICATION_ESSAI === 'oui' &&
    request.method === 'POST'
  )
    return Response.json(await registre(env, '/essai', await request.json().catch(() => null)));
  return absente(env, request.method);
}
