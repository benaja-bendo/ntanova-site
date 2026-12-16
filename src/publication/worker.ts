/**
 * Le Worker de la publication ciblée (ticket 311, essai, fermé par défaut). Pour une fiche (son lien court, ses photos), le
 * registre dit ce qui se sert : la page calculée à la publication, le fichier construit, « absente » ou « indisponible ». Aucune
 * visite ne calcule de fiche. Réglage `base` (défaut) : la base confirme aussi le droit de servir à chaque visite et dit où mène une
 * adresse d'avant (ticket 316) ; injoignable, la réponse est 503, sans contenu. Le périmètre (`PUBLICATION_PERIMETRE`, ticket 316)
 * dit ce qui se recalcule en plus : `fiches` (défaut), seulement ce qui touche une école (sa page, son lien court, ses photos, ses cinq
 * ressources, ses images, ses anciennes adresses) ; `tout`, aussi l'accueil, « Toutes les villes », la page « Les écoles », les lieux,
 * les trois fichiers de la recherche et de la carte, le plan du site et `llms.txt`, à chaque visite ; `aucun`, rien : tous les
 * fichiers construits. Le reste du site reste les fichiers construits.
 */
import { obtenirLecturesDeFiche, type InfoFichePubliee, type VersionsImages } from '../infra/index';
import {
  cheminNormalise,
  copieAJour,
  demandeDe,
  estRessourceDeFiche,
  RESSOURCES_D_IDENTITE,
  contactPrerempliServi,
  ressourceDIdentiteFraiche,
  ressourceFraiche,
  type DemandeImage,
  type DemandeIndex,
  type DemandeLieu,
  type DemandeRessource,
  type DemandeVue,
} from '../modele/publication';
import { ecoleDeLAncienneAdresse, estPrefixeAncienneAdresse } from '../modele/adresses-ecoles';
import { empreinteDIdentite, preuveDeFiche } from '../modele/identite-ressources';
import {
  aUnePreuveDeSource,
  cheminsImagesDuHtml,
  cleDImage,
  empreinteDeGalerie,
  galerieLieeDuHtml,
  imageDuFichier,
  partageDuHtml,
} from '../modele/image-servie';
import { rattacheAuSite } from '../modele/rattachement-images';
import { cheminMedia, VIGNETTES_SUR_LA_FICHE } from '../modele/vitrine';
import { corpsDeLaVue } from '../modele/vues-derivees';
import {
  DELAI_DE_LA_VISITE_MS,
  ORIGINE_INTERNE,
  perimetreDe,
  type EnvPublication,
  type Perimetre,
} from './environnement';
import {
  clesDeLaPrincipale,
  ficheMediasAJour,
  imageDisponible,
  sansImagesAbsentes,
  sourcesStockageVerifiees,
  sourcesVerifieesParLot,
} from './images';
import { corpsDeLIndex } from './index-public';
import { brancher, CHEMIN_MANIFESTE, lireManifeste, type Manifeste } from './manifeste';
import type { ReponseDeService } from './registre';
import {
  base,
  rendreFicheALaVisite,
  rendreLieu,
  rendreListe,
  rendrePage,
  rendrePhotos,
} from './rendu';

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
    if (env.PUBLICATION_SANS_MOTEURS !== 'oui') return servirLaRequete(request, env, contexte);
    return sansMoteurs(request, await servirLaRequete(request, env, contexte));
  },
  /** La tâche planifiée ne fait que réveiller le registre : son alarme relève ensuite seule. */
  async scheduled(_: unknown, env: EnvPublication): Promise<void> {
    await registre(env, '/reveiller');
  },
};

/**
 * Le Worker d'essai de la publication ciblée (`PUBLICATION_SANS_MOTEURS=oui`, lot 3c) n'est pour aucun moteur de recherche : toute
 * réponse dit `noindex`, et `/robots.txt` interdit tout. Il ne change que la réponse, jamais ce qui est servi ni décidé : le périmètre,
 * les droits et les retraits sont ceux de la production.
 */
function sansMoteurs(requete: Request, reponse: Response): Response {
  const url = new URL(requete.url);
  if (cheminNormalise(url.pathname) === '/robots.txt' && ['GET', 'HEAD'].includes(requete.method))
    return new Response(requete.method === 'HEAD' ? null : 'User-agent: *\nDisallow: /\n', {
      headers: {
        'Content-Type': 'text/plain; charset=utf-8',
        'Cache-Control': 'no-store',
        'X-Robots-Tag': 'noindex, nofollow',
      },
    });
  // Une copie : les en-têtes d'une redirection ou d'un fichier construit ne se modifient pas en place.
  const sortie = new Response(reponse.body, reponse);
  sortie.headers.set('X-Robots-Tag', 'noindex, nofollow');
  return sortie;
}

async function servirLaRequete(
  request: Request,
  env: EnvPublication,
  contexte: Contexte,
): Promise<Response> {
  const url = new URL(request.url);
  brancher(env.ASSETS);
  // Le manifeste est pour le Worker seul, qui le lit par la liaison.
  if (cheminNormalise(url.pathname) === CHEMIN_MANIFESTE) return absente(env, request.method);
  if (url.pathname.startsWith('/_publication/')) return administration(request, env, url);
  const demande = demandeDe(url.pathname);
  if (demande.genre === 'passe' || (request.method !== 'GET' && request.method !== 'HEAD'))
    return env.ASSETS.fetch(request);
  const perimetre = perimetreDe(env);
  // Retour arrière : le Worker ne juge plus rien, tous les fichiers construits répondent.
  if (perimetre === 'aucun') return fichierConstruit(request, env);
  try {
    // Hors du périmètre des écoles : ces vues se lisent dans la dernière construction, sans lire la base ni le registre. Une école
    // retirée peut y rester citée jusqu'à la construction suivante ; sa page, ses ressources et ses images, elles, se ferment.
    if (
      perimetre === 'fiches' &&
      (demande.genre === 'liste' ||
        demande.genre === 'page' ||
        demande.genre === 'vue' ||
        demande.genre === 'index')
    )
      return await envoyerLeFichier(request, env, url, demande.canonique);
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
    if (demande.genre === 'lieu')
      return await servirLieu(request, env, contexte, url, demande, perimetre);
    if (demande.genre === 'vue') return await servirVue(request, env, url, demande);
    if (demande.genre === 'index') return await servirIndex(request, env, url, demande);
    if (demande.genre === 'image') return await servirImage(request, env, url, demande);
    if (estRessourceDeFiche(demande.genre))
      return await servirRessource(request, env, url, demande as DemandeRessource);
    if (demande.genre === 'photos')
      return await servirGalerie(request, env, contexte, url, demande.numero, demande.canonique);
    return await servir(request, env, contexte, url, demande as DemandeDePage);
  } catch (e) {
    console.error(`publication : ${e instanceof Error ? e.message : String(e)}`);
    return indisponible(
      env,
      request.method,
      demande.genre === 'image'
        ? null
        : demande.genre === 'page'
          ? PAGE_INDISPONIBLE
          : ['liste', 'lieu', 'index'].includes(demande.genre)
            ? LISTE_INDISPONIBLE
            : undefined,
    );
  }
}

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

  const majConstruite = manifeste.versions?.[String(demande.numero)];
  let fraiche = droitsParLaBase
    ? ressourceFraiche({ majConstruite, majBase })
    : reponse.decision !== 'perimee';
  // Contact, contribution et QR ne disent que l'identité de l'école : `updated_at` a pu avancer pour une autre raison (horaires,
  // numéro public de contact, équipements, logo) sans que leur contenu change. Seule cette différence-là est rouverte, et une
  // seule fois lue : la même ligne publique, les seules colonnes de l'identité. Lecture en échec ou identité changée : 503.
  const identiteConstruite = manifeste.identites?.[String(demande.numero)];
  if (
    !fraiche &&
    droitsParLaBase &&
    RESSOURCES_D_IDENTITE.has(demande.genre) &&
    identiteConstruite
  ) {
    try {
      const b = base();
      if (!b) throw new Error('Base non réglée.');
      const lues = await (
        await obtenirLecturesDeFiche()
      ).lireIdentitesPubliees(b, [demande.numero], AbortSignal.timeout(DELAI_DE_LA_VISITE_MS));
      const lue = lues.get(demande.numero);
      fraiche = ressourceDIdentiteFraiche({
        majConstruite,
        majBase,
        identiteConstruite,
        identiteBase: lue === undefined ? null : await empreinteDIdentite(lue),
      });
    } catch {
      return indisponible(env, request.method);
    }
  }
  if (!fraiche) return indisponible(env, request.method);
  // L'affiche A4 peut montrer le logo de l'établissement, modifiable sans que `campuses.updated_at` bouge.
  if (droitsParLaBase && demande.genre === 'affiche') {
    const logoCle = manifeste.affichesLogo?.[String(demande.numero)];
    if (logoCle === undefined) return indisponible(env, request.method);
    if (logoCle !== null) {
      const construite = manifeste.images?.[logoCle];
      const logoId = logoCle.startsWith('medias/') ? logoCle.slice('medias/'.length) : null;
      if (!construite || !logoId || !manifeste.fichiers.has(`/medias/${logoId}-logo.webp`))
        return indisponible(env, request.method);
      try {
        const b = base();
        if (!b) throw new Error('Base non réglée.');
        const lectures = await obtenirLecturesDeFiche();
        const delai = AbortSignal.timeout(DELAI_DE_LA_VISITE_MS);
        const etat = await lectures.lireEtatImage(b, 'medias', logoId, construite.attendu, delai);
        if (!etat || etat.version !== construite.version) return indisponible(env, request.method);
        if (
          !aUnePreuveDeSource(construite.source) ||
          !(await lectures.verifierSourceStockage(b, etat.chemins, construite.source, delai))
        )
          return indisponible(env, request.method);
      } catch {
        return indisponible(env, request.method);
      }
    }
  }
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
      ? indisponible(env, request.method, null)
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
    if (decision === 'perimee') return indisponible(env, request.method, null);
  } else {
    let etat: Awaited<
      ReturnType<Awaited<ReturnType<typeof obtenirLecturesDeFiche>>['lireEtatImage']>
    >;
    let sourceOk = false;
    try {
      const b = base();
      if (!b) throw new Error('Base non réglée.');
      const lectures = await obtenirLecturesDeFiche();
      const delai = AbortSignal.timeout(DELAI_DE_LA_VISITE_MS);
      etat = await lectures.lireEtatImage(b, image.dossier, image.id, construite.attendu, delai);
      if (etat && etat.version === construite.version && aUnePreuveDeSource(construite.source)) {
        sourceOk = await lectures.verifierSourceStockage(b, etat.chemins, construite.source, delai);
      }
    } catch {
      return (await selonLeRegistre()) === 'retiree'
        ? absente(env, request.method)
        : indisponible(env, request.method, null);
    }
    if (etat === null) return absente(env, request.method);
    if (etat.version !== construite.version || !sourceOk)
      return indisponible(env, request.method, null);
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
  if (vue === 'recherche' || vue === 'points') {
    const { fichiers, images } = await lireManifeste();
    const verification = {
      fichiers,
      images,
      versions: donnees.versionsImages,
      sourcesVerifiees: sourcesVerifieesParLot(donnees.versionsImages, images),
    };
    donnees.ecoles = donnees.ecoles.map((e) => sansImagesAbsentes(e, verification));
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
 * adresse inconnue est peut-être un lieu apparu depuis (503). Au périmètre `fiches`, aucun lieu ne se calcule : celui que la
 * construction a écrit rend son fichier, sans lire la base, et seule l'adresse d'avant d'une école passe par elle.
 */
async function servirLieu(
  request: Request,
  env: EnvPublication,
  contexte: Contexte,
  url: URL,
  { chemin, canonique }: DemandeLieu,
  perimetre: Perimetre,
): Promise<Response> {
  const { lieux, entetes, anciennes } = await lireManifeste();
  // `…/index/` s'écrit aussi pour le dossier d'avant : un lieu construit de ce nom ne doit pas sortir comme un fichier ordinaire.
  const autreQuUnLieu = lieux?.has(chemin) === false && !lieux.has(`${chemin}/index`);
  // L'adresse d'avant d'une école (ticket 316) : jamais son renvoi construit, qui nommerait une école peut-être retirée.
  // Dès que le manifeste porte `anciennes`, toute adresse sous les préfixes historiques est aussi jugée par la base.
  const titulaires = anciennes?.[chemin];
  const gererAncienne =
    anciennes !== undefined && (titulaires !== undefined || estPrefixeAncienneAdresse(chemin));
  if (perimetre === 'fiches') {
    // Sans la liste des lieux construits, rien ne dit ce qui est un lieu : comme à la visite complète, aucun contenu.
    if (!lieux) return indisponible(env, request.method);
    // Un lieu construit, ou l'ancien lien d'un lieu : son fichier, sans lire la base.
    if (!autreQuUnLieu) return envoyerLeFichier(request, env, url, canonique);
    // L'adresse d'avant d'une école : toujours la base, sans calculer le lieu.
    if (gererAncienne) return servirAncienneAdresse(request, env, url, chemin, titulaires);
    // Ni l'un ni l'autre : le fichier, ou la page 404 du site.
    return env.ASSETS.fetch(request);
  }
  let html: string | null;
  try {
    html = await rendreLieu(env, contexte, chemin);
  } catch (e) {
    if (gererAncienne) return indisponible(env, request.method);
    if (autreQuUnLieu && (await fichierPresent(env, canonique))) return env.ASSETS.fetch(request);
    throw e;
  }
  // Un lieu créé depuis sous ce nom l'emporte, comme à la construction.
  if (html === null && gererAncienne)
    return servirAncienneAdresse(request, env, url, chemin, titulaires);
  if (html === null)
    return autreQuUnLieu ? env.ASSETS.fetch(request) : absente(env, request.method);
  if (url.pathname !== canonique) return redirection(`${canonique}${url.search}`);
  return envoyer(
    request,
    new Headers({ ...entetes, 'Content-Type': 'text/html; charset=utf-8' }),
    html,
  );
}

/**
 * L'adresse sans numéro d'une école (ticket 316) : en un saut vers la fiche d'aujourd'hui de l'école qui la revendiquait à la
 * construction, ou vers l'école gardée de sa fusion directe, si aucune autre école ne la revendique ni ne la revendiquait ; sinon
 * 404, sans contenu. La base en décide à chaque visite, dans les deux réglages, comme pour un lieu.
 */
async function servirAncienneAdresse(
  request: Request,
  env: EnvPublication,
  url: URL,
  chemin: string,
  titulairesConstruits: unknown,
): Promise<Response> {
  const slug = chemin.split('/').at(-1)!;
  let cible: { numero: number; slug: string } | null;
  try {
    const b = base();
    if (!b) throw new Error('Base non réglée.');
    const lectures = await obtenirLecturesDeFiche();
    const delai = AbortSignal.timeout(DELAI_DE_LA_VISITE_MS);
    if (typeof lectures.resoudreAdresse === 'function') {
      cible = await lectures.resoudreAdresse(b, chemin, 'geographique', slug, delai);
    } else {
      const titulaires = Array.isArray(titulairesConstruits)
        ? titulairesConstruits.filter((n): n is number => Number.isSafeInteger(n))
        : [];
      if (titulaires.length === 0) return absente(env, request.method);
      const revendications = await lectures.lireRevendications(b, titulaires, slug, delai);
      cible = ecoleDeLAncienneAdresse({ chemin, titulaires, ...revendications });
    }
  } catch {
    return indisponible(env, request.method);
  }
  return cible
    ? redirection(`/ecoles/${cible.slug}-${cible.numero}/${url.search}`)
    : absente(env, request.method);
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
 * La page des photos d'une école (ticket 316) : servie construite tant que la base montrerait exactement la même ; sinon
 * recalculée sur les seules photos encore publiques dont les octets construits sont à jour (sans lien cassé), ou 503 s'il n'y
 * a pas assez de photos servables alors que la base en compte plus que la fiche ; 404 si l'école n'est plus publiée, porte un
 * autre nom d'adresse ou n'a plus assez de photos pour cette page.
 */
async function servirGalerie(
  request: Request,
  env: EnvPublication,
  contexte: Contexte,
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

  if (env.PUBLICATION_DROITS === 'registre') {
    const decision = await selonLeRegistre();
    if (decision === 'retiree') return absente(env, request.method);
    if (!manifeste.pages[canonique] && !(await fichierPresent(env, canonique)))
      return absente(env, request.method);
    if (decision === 'perimee') return indisponible(env, request.method);
    return envoyerLeFichier(request, env, url, canonique);
  }

  let galerie: Awaited<
    ReturnType<Awaited<ReturnType<typeof obtenirLecturesDeFiche>>['lireGalerie']>
  >;
  let sourcesVerifiees = new Set<string>();
  try {
    const b = base();
    if (!b) throw new Error('Base non réglée.');
    const lectures = await obtenirLecturesDeFiche();
    const delai = () => AbortSignal.timeout(DELAI_DE_LA_VISITE_MS);
    galerie = await lectures.lireGalerie(b, numero, delai());
    if (galerie && galerie.photos.length > VIGNETTES_SUR_LA_FICHE && manifeste.images) {
      const attendu = rattacheAuSite(galerie.campusId);
      const versions: VersionsImages = new Map();
      for (const p of galerie.photos) {
        const v = galerie.versions.get(p.id);
        const c = galerie.chemins.get(p.id);
        if (v && c)
          versions.set(`${cleDImage({ dossier: 'medias', id: p.id })}|${attendu}`, {
            version: v,
            chemins: c,
          });
      }
      sourcesVerifiees = await sourcesStockageVerifiees({
        cles: galerie.photos.map((p) => cleDImage({ dossier: 'medias', id: p.id })),
        images: manifeste.images,
        versions,
        verifier: (chemins, source) =>
          lectures.verifierSourceStockage(b, chemins, source, delai(), 'fiche'),
      });
    }
  } catch {
    return (await selonLeRegistre()) === 'retiree'
      ? absente(env, request.method)
      : indisponible(env, request.method);
  }

  if (!galerie || galerie.photos.length <= VIGNETTES_SUR_LA_FICHE)
    return absente(env, request.method);

  const slugDemande = canonique.slice('/ecoles/'.length, -`-${numero}/photos/`.length);
  if (galerie.slug !== slugDemande) return absente(env, request.method);

  const attendu = rattacheAuSite(galerie.campusId);
  const versionsMap = new Map<string, { version: string }>();
  for (const [id, v] of galerie.versions)
    if (v) versionsMap.set(`${cleDImage({ dossier: 'medias', id })}|${attendu}`, { version: v });
  const verification = {
    fichiers: manifeste.fichiers,
    images: manifeste.images,
    versions: versionsMap,
    sourcesVerifiees,
  };
  const disponibles = galerie.photos.filter((p) =>
    imageDisponible({
      dossier: 'medias',
      id: p.id,
      attendu,
      chemins: [cheminMedia(p, 'vignette'), cheminMedia(p, 'grande')],
      verification,
    }),
  );

  const fraiche =
    disponibles.length === galerie.photos.length &&
    (await empreinteDeGalerie(galerie)) === manifeste.galeries?.[String(numero)] &&
    Boolean(manifeste.pages[canonique]);
  if (fraiche) return envoyerLeFichier(request, env, url, canonique);

  if (disponibles.length <= VIGNETTES_SUR_LA_FICHE) return indisponible(env, request.method);
  if (url.pathname !== canonique) return redirection(`${canonique}${url.search}`);
  try {
    const html = await rendrePhotos(env, contexte, {
      numero,
      slug: galerie.slug,
      nom: galerie.nom,
      photos: disponibles,
    });
    return envoyer(
      request,
      new Headers({ ...manifeste.entetes, 'Content-Type': 'text/html; charset=utf-8' }),
      html,
    );
  } catch {
    return indisponible(env, request.method);
  }
}

async function servir(
  request: Request,
  env: EnvPublication,
  contexte: Contexte,
  url: URL,
  demande: DemandeDePage,
  apresReparation = false,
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
  if ((env.PUBLICATION_DROITS ?? 'base') === 'registre') {
    if (reponse.decision === 'retiree') return absente(env, request.method);
    // Comme les fichiers : une autre écriture de l'adresse renvoie à la canonique.
    if (url.pathname !== demande.canonique) return redirection(`${demande.canonique}${url.search}`);
    if (reponse.decision === 'perimee') return indisponible(env, request.method);
    if (reponse.decision === 'deplacee') return redirection(`${reponse.chemin!}${url.search}`);
    if (reponse.decision === 'calculee') return calculee(request, manifeste, reponse);
    return fichierConstruit(request, env);
  }

  // Réglage `base` : la base dit si la fiche est publiée et sous quel nom (ticket 316). Aucune adresse ne se juge sur le HTML.
  const retiree = reponse.decision === 'retiree';
  const b = base();
  const lectures = await obtenirLecturesDeFiche();
  const delai = () => AbortSignal.timeout(DELAI_DE_LA_VISITE_MS);
  let slug: string | undefined;
  let publiees = new Map<number, string>();
  let infos: Map<number, InfoFichePubliee> | null = null;
  const controlerMedias =
    manifeste.images !== undefined && typeof lectures.lireInfosPubliees === 'function';
  if (!retiree) {
    try {
      if (!b) throw new Error('Base non réglée.');
      const demandes = [...new Set([demande.numero, ...reponse.montre])];
      if (controlerMedias) {
        infos = await lectures.lireInfosPubliees(b, demandes, delai());
        publiees = new Map([...infos].map(([n, info]) => [n, info.slug]));
      } else {
        publiees = await lectures.lireAdressesPubliees(b, demandes, delai());
      }
    } catch {
      // Le droit de servir est inconnu : aucun contenu.
      return indisponible(env, request.method);
    }
    slug = publiees.get(demande.numero);
  }
  const nom =
    demande.genre === 'fiche'
      ? demande.canonique.slice('/ecoles/'.length, -`-${demande.numero}/`.length)
      : null;

  // Plus publiée : seule une fusion explicite, vers une école encore publiée, mène ailleurs ; jamais un numéro lu dans une page.
  if (slug === undefined) {
    if (nom !== null && typeof lectures.resoudreAdresse === 'function') {
      let resolue: { numero: number; slug: string } | null;
      try {
        if (!b) throw new Error('Base non réglée.');
        resolue = await lectures.resoudreAdresse(
          b,
          `${nom}-${demande.numero}`,
          'numerotee',
          nom,
          delai(),
        );
      } catch {
        return retiree ? absente(env, request.method) : indisponible(env, request.method);
      }
      return resolue
        ? redirection(`/ecoles/${resolue.slug}-${resolue.numero}/${url.search}`)
        : absente(env, request.method);
    }
    let fusion: Awaited<ReturnType<typeof lectures.lireFusion>>;
    try {
      if (!b) throw new Error('Base non réglée.');
      fusion = await lectures.lireFusion(b, demande.numero, delai());
    } catch {
      return retiree ? absente(env, request.method) : indisponible(env, request.method);
    }
    // Un nom d'adresse qui n'a jamais été celui du doublon n'est pas une adresse d'avant.
    if (!fusion || (nom !== null && nom !== fusion.deSlug && !construite))
      return absente(env, request.method);
    return redirection(`/ecoles/${fusion.versSlug}-${fusion.vers}/${url.search}`);
  }
  const aujourdhui = `/ecoles/${slug}-${demande.numero}/`;

  // Le lien court sert sa page construite tant qu'elle mène à l'adresse d'aujourd'hui (l'aperçu des messageries) ; sinon il y renvoie.
  if (demande.genre === 'lienCourt') {
    // Comme les fichiers : une autre écriture du lien court renvoie au lien court.
    if (url.pathname !== demande.canonique) return redirection(`${demande.canonique}${url.search}`);
    const partageFrais =
      !manifeste.versions ||
      !infos ||
      !construite?.partage ||
      ressourceFraiche({
        majConstruite: manifeste.versions[String(demande.numero)],
        majBase: infos.get(demande.numero)?.misAJourLe,
      });
    const aJour =
      reponse.decision === 'construite' &&
      construite !== undefined &&
      ficheConstruite(manifeste, demande.numero) === aujourdhui &&
      reponse.montre.every((n) => publiees.has(n)) &&
      partageFrais;
    return aJour ? fichierConstruit(request, env) : redirection(`${aujourdhui}${url.search}`);
  }

  // Un autre nom : celui d'une page construite pour cette fiche ou d'une de ses adresses d'avant, en un saut ; sinon aucun.
  if (nom !== slug) {
    let connu = construite !== undefined;
    if (!connu)
      try {
        if (typeof lectures.resoudreAdresse === 'function') {
          const resolue = await lectures.resoudreAdresse(
            b!,
            `${nom}-${demande.numero}`,
            'numerotee',
            nom!,
            delai(),
          );
          connu = resolue?.numero === demande.numero;
        } else {
          connu = await lectures.aEuCeNom(b!, demande.numero, nom!, delai());
        }
      } catch {
        return indisponible(env, request.method);
      }
    return connu ? redirection(`${aujourdhui}${url.search}`) : absente(env, request.method);
  }
  // Comme les fichiers : une autre écriture de l'adresse renvoie à la canonique.
  if (url.pathname !== demande.canonique) return redirection(`${demande.canonique}${url.search}`);
  // À recalculer avant de servir : une page qui montre une fiche que la base ne publie plus, une page gardée sous un autre nom,
  // ou aucune page de ce nom dans la construction (renommée depuis) ; jamais l'ancien fichier, jamais un renvoi vers soi.
  if (
    reponse.montre.some((n) => !publiees.has(n)) ||
    reponse.decision === 'deplacee' ||
    (reponse.decision === 'construite' && (!construite || construite.renvoi))
  ) {
    contexte.waitUntil(registre(env, '/reparer', { numero: demande.numero }));
    return indisponible(env, request.method);
  }
  if (reponse.decision === 'perimee') return indisponible(env, request.method);

  // Sans preuve de la ligne publique, une ancienne page du registre ne peut valider aucun ETag.
  if (reponse.decision === 'calculee' && !infos) return indisponible(env, request.method);
  // Même ETag pour le rendu immédiat et sa copie une fois la réparation terminée.
  const servirHtml = (html: string) =>
    envoyer(
      request,
      new Headers({ ...manifeste.entetes, 'Content-Type': 'text/html; charset=utf-8' }),
      html,
    );
  if (controlerMedias && infos) {
    const principale = infos.get(demande.numero)!;
    const pageMeta =
      reponse.decision === 'calculee'
        ? {
            images: cheminsImagesDuHtml(reponse.html!),
            partage: partageDuHtml(reponse.html!),
            galerie: galerieLieeDuHtml(reponse.html!),
          }
        : construite!;
    let aJour: boolean;
    const memoControles = new Map<string, boolean>();
    let copiePerimee = false;
    try {
      if (reponse.decision === 'calculee') {
        const numero = String(demande.numero);
        const contact = contactPrerempliServi({
          numero,
          ressources: manifeste.ressources,
          majConstruite: manifeste.versions?.[numero],
          majBase: principale.misAJourLe,
          identiteConstruite: manifeste.identites?.[numero],
          identiteBase: await empreinteDIdentite(principale.identite),
        });
        const preuve = await preuveDeFiche(principale.identite, principale.misAJourLe, contact);
        if (!reponse.html!.includes(`data-preuve-fiche="${preuve}"`)) {
          // Un seul essai. Relire la décision et la ligne publique après le calcul, avant
          // les médias et l'ETag. Une modification concurrente passe au rendu à la visite.
          if (!apresReparation) {
            await registre(env, '/reparer', { numero: demande.numero, attendre: true });
            return servir(request, env, contexte, url, demande, true);
          }
          copiePerimee = true;
        }
      }
      const etat = await lectures.lireMediasDeFiches(
        b!,
        [...infos.values()],
        principale.id,
        delai(),
      );
      const cles = [
        ...(pageMeta.images ?? []).flatMap((c) => {
          const i = imageDuFichier(c);
          return i ? [cleDImage(i)] : [];
        }),
        ...clesDeLaPrincipale(principale, etat.versions),
      ];
      const sourcesVerifiees = await sourcesStockageVerifiees({
        cles,
        images: manifeste.images,
        versions: etat.versions,
        verifier: (chemins, source) =>
          lectures.verifierSourceStockage(b!, chemins, source, delai(), 'fiche'),
        memo: memoControles,
      });
      aJour = ficheMediasAJour({
        page: pageMeta,
        manifeste,
        principale,
        etat,
        sourcesVerifiees,
      });
    } catch {
      return indisponible(env, request.method);
    }
    if (copiePerimee || !aJour) {
      try {
        const html = await rendreFicheALaVisite(env, contexte, slug, demande.numero, memoControles);
        if (html === null) return absente(env, request.method);
        return servirHtml(html);
      } catch {
        return indisponible(env, request.method);
      }
    }
  }

  if (reponse.decision === 'calculee') return servirHtml(reponse.html!);
  return fichierConstruit(request, env);
}

async function fichierConstruit(request: Request, env: EnvPublication): Promise<Response> {
  const fichier = await env.ASSETS.fetch(request);
  const sortie = new Response(fichier.status === 304 ? null : fichier.body, fichier);
  sortie.headers.set(ORIGINE, 'construite');
  return sortie;
}

/** La page construite de chaque fiche, par numéro : ce que montre son lien court. */
const fichesConstruites = new WeakMap<Manifeste, Map<number, string>>();
function ficheConstruite(manifeste: Manifeste, numero: number): string | undefined {
  let index = fichesConstruites.get(manifeste);
  if (!index) {
    index = new Map();
    for (const [chemin, p] of Object.entries(manifeste.pages))
      if (p.genre === 'fiche' && !p.renvoi) index.set(p.numero, chemin);
    fichesConstruites.set(manifeste, index);
  }
  return index.get(numero);
}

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
  page: string | null = INDISPONIBLE,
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
