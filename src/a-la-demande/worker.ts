/**
 * Le Worker du rendu à la demande (ticket 311, essai, fermé par défaut). La liste, les lieux et le reste restent les fichiers
 * construits. Une fiche (et son lien court, ses photos) n'est servie que si elle est publiée au moment de la visite ; une
 * copie gardée ne sert que tant que le tampon de ses lignes publiques n'a pas changé. Base injoignable : une copie de moins
 * de cinq minutes, sinon « indisponible » (503), jamais un fichier d'avant. Rendu en échec : 503 aussi.
 */
import { handle } from '@astrojs/cloudflare/handler';
import { PUBLIC_SUPABASE_PUBLISHABLE_KEY, PUBLIC_SUPABASE_URL } from 'astro:env/client';
import { obtenirLecturesDeFiche, type Base, type Tampon } from '../infra/index';
import { brancher, CHEMIN_CONSTRUIT, construit, type Liaison } from './construit';
import { demandeDe, type Demande } from './routage';
import { avecLesStylesDe } from './styles';

const DUREE_D_UNE_COPIE_MS = 5 * 60_000;
const DELAI_DE_LA_BASE_MS = 3000;
const DELAI_DU_RENDU_MS = 10_000;

interface Environnement {
  ASSETS: Liaison;
}
interface Contexte {
  waitUntil(promesse: Promise<unknown>): void;
  passThroughOnException(): void;
}

/** L'en-tête qui dit d'où vient la réponse : `rendu`, `copie`, `secours` (base injoignable), `indisponible`, `absente`. */
const ORIGINE = 'X-NTanova-Fiche';
const EMPREINTE = 'X-NTanova-Empreinte';
const REFERENCES = 'X-NTanova-References';
const RENDUE_LE = 'X-NTanova-Rendue-Le';

const base = (): Base | null =>
  PUBLIC_SUPABASE_URL && PUBLIC_SUPABASE_PUBLISHABLE_KEY
    ? { url: PUBLIC_SUPABASE_URL, cle: PUBLIC_SUPABASE_PUBLISHABLE_KEY }
    : null;

const cacheDuBord = (): Cache => (caches as unknown as { default: Cache }).default;

export default {
  async fetch(request: Request, env: Environnement, contexte: Contexte): Promise<Response> {
    const url = new URL(request.url);
    // Le manifeste est pour le Worker seul (il le lit par la liaison) : le public n'a pas à le voir.
    if (url.pathname === CHEMIN_CONSTRUIT) {
      brancher(env.ASSETS);
      return absente(env, url);
    }
    const demande = demandeDe(url.pathname);
    const b = base();
    if (demande.genre === 'passe' || !b || (request.method !== 'GET' && request.method !== 'HEAD'))
      return env.ASSETS.fetch(request);
    brancher(env.ASSETS);
    if (demande.genre === 'fiche' && !demande.exacte)
      return renvoi(url, `/ecoles/${demande.slug}-${demande.numero}/`);
    return demande.genre === 'fiche'
      ? servirFiche(request, env, contexte, url, demande, b)
      : servirAutour(request, env, url, demande, b);
  },
};

function renvoi(url: URL, chemin: string): Response {
  return new Response(null, {
    status: 307,
    headers: { Location: `${chemin}${url.search}`, 'Cache-Control': 'no-store' },
  });
}

/** Les en-têtes que Cloudflare pose sur les fichiers, posés aussi sur une réponse calculée. */
async function avecEntetes(url: URL, reponse: Response, origine: string): Promise<Response> {
  const { entetes } = await construit(url.origin);
  const sortie = new Response(reponse.body, reponse);
  for (const [nom, valeur] of Object.entries(entetes)) sortie.headers.set(nom, valeur);
  sortie.headers.set(ORIGINE, origine);
  for (const interne of [EMPREINTE, REFERENCES, RENDUE_LE]) sortie.headers.delete(interne);
  return sortie;
}

async function absente(env: Environnement, url: URL): Promise<Response> {
  // Une adresse qui n'existe pas : la page 404 du site, avec son code.
  const page = await env.ASSETS.fetch(new URL('/__fiche-absente__', url.origin).href);
  const sortie = new Response(page.body, { status: 404, headers: page.headers });
  sortie.headers.set('Cache-Control', 'no-store');
  return avecEntetes(url, sortie, 'absente');
}

const INDISPONIBLE = `<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex"><title>Fiche momentanément indisponible · NTanova</title></head>
<body><h1>Fiche momentanément indisponible</h1><p>Réessayez dans un instant.</p><p><a href="/ecoles/">Toutes les écoles</a></p></body></html>`;

function indisponible(url: URL): Promise<Response> {
  return avecEntetes(
    url,
    new Response(INDISPONIBLE, {
      status: 503,
      headers: {
        'Content-Type': 'text/html; charset=utf-8',
        'Cache-Control': 'no-store',
        'Retry-After': '30',
      },
    }),
    'indisponible',
  );
}

/** La fiche fusionnée mène à celle qui la remplace ; sinon, la page 404. */
async function disparue(env: Environnement, url: URL, numero: string, b: Base): Promise<Response> {
  const cible = await (
    await obtenirLecturesDeFiche()
  ).lireRedirection(b, numero, AbortSignal.timeout(DELAI_DE_LA_BASE_MS));
  return cible ? renvoi(url, `/ecoles/${cible.slug}-${cible.numero}/`) : absente(env, url);
}

/** Le lien court et la page des photos : les fichiers construits, seulement tant que la fiche est publiée. */
async function servirAutour(
  request: Request,
  env: Environnement,
  url: URL,
  demande: Extract<Demande, { genre: 'lienCourt' | 'photos' }>,
  b: Base,
): Promise<Response> {
  try {
    const { principale } = await (
      await obtenirLecturesDeFiche()
    ).lireTampon(b, demande.numero, [], AbortSignal.timeout(DELAI_DE_LA_BASE_MS));
    if (!principale) return await disparue(env, url, demande.numero, b);
    const statique = await env.ASSETS.fetch(request);
    // Une fiche publiée depuis la construction n'a pas encore son lien court : il mène à la fiche.
    if (statique.status === 404 && demande.genre === 'lienCourt')
      return renvoi(url, `/ecoles/${principale.slug}-${demande.numero}/`);
    return statique;
  } catch {
    return indisponible(url);
  }
}

async function servirFiche(
  request: Request,
  env: Environnement,
  contexte: Contexte,
  url: URL,
  demande: Extract<Demande, { genre: 'fiche' }>,
  b: Base,
): Promise<Response> {
  const cle = new Request(new URL(url.pathname, url.origin).href);
  const copie = await cacheDuBord().match(cle);
  const agee = copie ? Date.now() - Number(copie.headers.get(RENDUE_LE)) : Infinity;
  const gardee = copie && agee < DUREE_D_UNE_COPIE_MS ? copie : undefined;

  let tampon: Tampon;
  try {
    const references = gardee?.headers.get(REFERENCES)?.split(',').filter(Boolean) ?? [];
    tampon = await (
      await obtenirLecturesDeFiche()
    ).lireTampon(b, demande.numero, references, AbortSignal.timeout(DELAI_DE_LA_BASE_MS));
  } catch {
    // Base injoignable : la seule raison de servir une copie sans la vérifier.
    return gardee ? repondre(request, url, gardee, 'secours') : indisponible(url);
  }
  if (!tampon.principale) {
    contexte.waitUntil(cacheDuBord().delete(cle));
    // Retirée : jamais de copie, même si la suite échoue.
    return disparue(env, url, demande.numero, b).catch(() => indisponible(url));
  }
  // L'ancienne adresse d'une fiche renommée : vers son adresse d'aujourd'hui.
  if (tampon.principale.slug !== demande.slug)
    return renvoi(url, `/ecoles/${tampon.principale.slug}-${demande.numero}/`);
  if (gardee && gardee.headers.get(EMPREINTE) === tampon.empreinte)
    return repondre(request, url, gardee, 'copie');

  // Le tampon a changé : une ancienne copie pourrait montrer ce qui vient d'être retiré, elle ne sert donc jamais ici.
  // Le corps est lu en entier dans le délai : une page commencée puis figée ne part jamais à moitié.
  const rendu = await dansLeDelai(
    handle(
      new Request(cle) as unknown as Parameters<typeof handle>[0],
      env as unknown as Parameters<typeof handle>[1],
      contexte as unknown as Parameters<typeof handle>[2],
    )
      .then(async (r) => new Response(await r.arrayBuffer(), r as unknown as ResponseInit))
      .catch(() => null),
  );
  if (rendu?.status === 404) return absente(env, url);
  if (rendu?.status !== 200) return indisponible(url);

  const corps = avecLesStylesDe(await rendu.text(), (await construit(url.origin)).teteDeFiche);
  const entetes = new Headers({
    'Content-Type': 'text/html; charset=utf-8',
    'Cache-Control': `s-maxage=${DUREE_D_UNE_COPIE_MS / 1000}`,
    [EMPREINTE]: rendu.headers.get(EMPREINTE) ?? '',
    [REFERENCES]: rendu.headers.get(REFERENCES) ?? '',
    [RENDUE_LE]: String(Date.now()),
  });
  const aGarder = new Response(corps, { headers: entetes });
  contexte.waitUntil(cacheDuBord().put(cle, aGarder.clone()));
  return repondre(request, url, aGarder, 'rendu');
}

/** Une base muette pendant le rendu donne « indisponible », pas une attente sans fin. */
function dansLeDelai<T>(promesse: Promise<T>): Promise<T | null> {
  let minuterie: ReturnType<typeof setTimeout> | undefined;
  const echeance = new Promise<null>((resoudre) => {
    minuterie = setTimeout(() => resoudre(null), DELAI_DU_RENDU_MS);
  });
  return Promise.race([promesse, echeance]).finally(() => clearTimeout(minuterie));
}

/** La réponse au navigateur : comme un fichier du site (revalidée à chaque visite), avec `ETag` et `304`. */
async function repondre(
  request: Request,
  url: URL,
  copie: Response,
  origine: string,
): Promise<Response> {
  const etag = `W/"${copie.headers.get(EMPREINTE)?.slice(0, 32)}-${copie.headers.get(RENDUE_LE)}"`;
  const sortie = await avecEntetes(url, copie, origine);
  sortie.headers.set('Cache-Control', 'public, max-age=0, must-revalidate');
  sortie.headers.set('ETag', etag);
  if (request.headers.get('If-None-Match') === etag)
    return new Response(null, { status: 304, headers: sortie.headers });
  return request.method === 'HEAD' ? new Response(null, sortie) : sortie;
}
