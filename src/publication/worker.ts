/**
 * Le Worker de la publication ciblée (ticket 311, essai, fermé par défaut). La liste, les lieux et le reste restent les
 * fichiers construits. Pour une fiche (son lien court, ses photos), le registre dit ce qui se sert : la page calculée à la
 * publication, le fichier construit, « absente » ou « indisponible ». Aucune visite ne calcule de page. Réglage `base`
 * (défaut) : la base confirme aussi le droit de servir à chaque visite ; injoignable, la réponse est 503, sans contenu.
 */
import { obtenirLecturesDeFiche } from '../infra/index';
import { aConfirmer, cheminNormalise, demandeDe, type Demande } from '../modele/publication';
import { ORIGINE_INTERNE, type EnvPublication } from './environnement';
import { brancher, CHEMIN_MANIFESTE, lireManifeste, type Manifeste } from './manifeste';
import type { ReponseDeService } from './registre';
import { base } from './rendu';

export { RegistrePublication } from './registre';

const DELAI_DE_LA_BASE_MS = 3000;
/** D'où vient la réponse : `calculee`, `construite`, `absente`, `indisponible`. */
const ORIGINE = 'X-NTanova-Fiche';

interface Contexte {
  waitUntil(promesse: Promise<unknown>): void;
}

export default {
  async fetch(request: Request, env: EnvPublication, contexte: Contexte): Promise<Response> {
    const url = new URL(request.url);
    brancher(env.ASSETS);
    // Le manifeste est pour le Worker seul, qui le lit par la liaison.
    if (cheminNormalise(url.pathname) === CHEMIN_MANIFESTE) return absente(env);
    if (url.pathname.startsWith('/_publication/')) return administration(request, env, url);
    const demande = demandeDe(url.pathname);
    if (demande.genre === 'passe' || (request.method !== 'GET' && request.method !== 'HEAD'))
      return env.ASSETS.fetch(request);
    try {
      return await servir(request, env, contexte, url, demande);
    } catch (e) {
      console.error(`publication : ${e instanceof Error ? e.message : String(e)}`);
      return indisponible(env);
    }
  },
};

async function servir(
  request: Request,
  env: EnvPublication,
  contexte: Contexte,
  url: URL,
  demande: Exclude<Demande, { genre: 'passe' }>,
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
  if (reponse.decision === 'retiree') return absente(env);

  if ((env.PUBLICATION_DROITS ?? 'base') !== 'registre') {
    const renvoie = reponse.decision === 'construite' && (construite?.renvoi ?? false);
    const aVoir = aConfirmer(demande.numero, renvoie, reponse.montre);
    let publiees: Set<number>;
    try {
      const b = base();
      if (!b) throw new Error('Base non réglée.');
      publiees = await (
        await obtenirLecturesDeFiche()
      ).lirePubliees(b, aVoir, AbortSignal.timeout(DELAI_DE_LA_BASE_MS));
    } catch {
      // Le droit de servir est inconnu : aucun contenu.
      return indisponible(env);
    }
    const manque = aVoir.filter((n) => !publiees.has(n));
    if (manque.length > 0) {
      if (renvoie || manque.includes(demande.numero)) return absente(env);
      // La page montre une fiche que la base ne publie plus : à recalculer avant de la servir.
      if (demande.genre === 'fiche')
        contexte.waitUntil(registre(env, '/reparer', { numero: demande.numero }));
      return indisponible(env);
    }
  }

  // Comme les fichiers : une autre écriture de l'adresse renvoie à la canonique.
  if (url.pathname !== demande.canonique) return redirection(`${demande.canonique}${url.search}`);
  if (reponse.decision === 'perimee') return indisponible(env);
  if (reponse.decision === 'deplacee') return redirection(`${reponse.chemin!}${url.search}`);
  if (reponse.decision === 'calculee') return calculee(request, manifeste, reponse);
  const fichier = await env.ASSETS.fetch(request);
  const sortie = new Response(fichier.body, fichier);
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

async function absente(env: EnvPublication): Promise<Response> {
  // Une adresse qui n'existe pas : la page 404 du site, avec son code.
  const page = await env.ASSETS.fetch(new URL('/__fiche-absente__', ORIGINE_INTERNE).href);
  const sortie = new Response(page.body, { status: 404, headers: page.headers });
  for (const [nom, valeur] of await enTetesDuSite()) sortie.headers.set(nom, valeur);
  sortie.headers.set('Cache-Control', 'no-store');
  sortie.headers.set(ORIGINE, 'absente');
  return sortie;
}

const INDISPONIBLE = `<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex"><title>Fiche momentanément indisponible · NTanova</title></head>
<body><h1>Fiche momentanément indisponible</h1><p>Réessayez dans un instant.</p><p><a href="/ecoles/">Toutes les écoles</a></p></body></html>`;

async function indisponible(env: EnvPublication): Promise<Response> {
  brancher(env.ASSETS);
  const entetes = await enTetesDuSite();
  entetes.set('Content-Type', 'text/html; charset=utf-8');
  entetes.set('Cache-Control', 'no-store');
  entetes.set('Retry-After', '30');
  entetes.set(ORIGINE, 'indisponible');
  return new Response(INDISPONIBLE, { status: 503, headers: entetes });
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

/** Les événements de publication et l'état du registre : avec le secret seulement. */
async function administration(request: Request, env: EnvPublication, url: URL): Promise<Response> {
  if (!env.PUBLICATION_SECRET) return absente(env);
  const jeton = request.headers.get('Authorization') ?? '';
  if (!(await memeSecret(jeton, `Bearer ${env.PUBLICATION_SECRET}`)))
    return new Response(null, { status: 401, headers: { 'Cache-Control': 'no-store' } });
  const corps = async () => (await request.json().catch(() => null)) as Record<string, unknown>;
  if (url.pathname === '/_publication/etat' && request.method === 'GET')
    return Response.json(await registre(env, '/etat'));
  if (url.pathname === '/_publication/evenements' && request.method === 'POST') {
    const c = await corps();
    const numero = c?.numero;
    if (
      !['publication', 'retrait', 'retablissement'].includes(String(c?.type)) ||
      typeof numero !== 'number' ||
      !Number.isInteger(numero) ||
      numero < 100_000 ||
      numero > 999_999
    )
      return new Response(null, { status: 400 });
    return Response.json(await registre(env, '/evenement', { type: c.type, numero }), {
      status: 202,
    });
  }
  if (
    url.pathname === '/_publication/essai' &&
    env.PUBLICATION_ESSAI === 'oui' &&
    request.method === 'POST'
  )
    return Response.json(await registre(env, '/essai', await corps()));
  return absente(env);
}
