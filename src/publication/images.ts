/**
 * Une page calculée (fiche, galerie, liste, recherche, carte) ne montre que les images que la dernière construction a écrites
 * pour le bon rattachement et dans la version courante de la base (et du stockage lorsqu'elle est contrôlée) : une image posée,
 * remplacée ou transférée depuis attend la construction suivante, sans jamais laisser de lien cassé ni emprunter une autre image
 * (notamment l'enseigne en repli d'une couverture choisie indisponible). Pur hors contrôle réseau du stockage.
 */
import type {
  CheminsImage,
  EtatMediasDeFiches,
  InfoFichePubliee,
  SourceImage,
  VersionsImages,
} from '../infra/index';
import { cheminVignetteEnseigne } from '../modele/fiche-mince';
import {
  aUnePreuveDeSource,
  cleDImage,
  imageDuFichier,
  sourcesConcordent,
  type DossierDImages,
} from '../modele/image-servie';
import { cheminImagePartage } from '../modele/partage';
import { cheminPhotoPublique } from '../modele/photos-publiques';
import type { EcolePubliee } from '../modele/ports';
import { ressourceFraiche } from '../modele/publication';
import {
  rattacheALaNouvelle,
  rattacheALEtablissement,
  rattacheAuSite,
} from '../modele/rattachement-images';
import { cheminMedia, VIGNETTES_SUR_LA_FICHE } from '../modele/vitrine';
import type { ImageConstruite, Manifeste } from './manifeste';

export interface VerificationImages {
  fichiers: ReadonlySet<string>;
  images?: Readonly<Record<string, ImageConstruite>> | undefined;
  versions?: ReadonlyMap<string, { version: string; source?: Readonly<SourceImage> }> | undefined;
  /**
   * Clés `dossier/id` dont la preuve forte d'identité des octets du stockage a été vérifiée et confirmée pour cette visite
   * (par `HEAD` ou par une preuve fiable par lot). Échec fermé : toute image absente de cet ensemble est omise.
   */
  sourcesVerifiees?: ReadonlySet<string> | undefined;
}

/**
 * Une image construite est-elle servable sans erreur pour ce rattachement et ces variantes ?
 * Échoue fermé : un manifeste sans `images` ou sans preuve forte `source`, une source non vérifiée, un rattachement
 * différent, une variante manquante ou une version différente la retirent du rendu plutôt que d'écrire une adresse 404 ou 503.
 */
export function imageDisponible(o: {
  dossier: DossierDImages;
  id: string;
  attendu: string;
  chemins: readonly string[];
  verification: VerificationImages;
}): boolean {
  const { dossier, id, attendu, chemins, verification } = o;
  if (!chemins.every((c) => verification.fichiers.has(c))) return false;
  const cle = cleDImage({ dossier, id });
  if (!verification.sourcesVerifiees?.has(cle)) return false;
  const construite = verification.images?.[cle];
  if (!construite || construite.attendu !== attendu) return false;
  if (!aUnePreuveDeSource(construite.source)) return false;
  const courante = verification.versions?.get(`${cle}|${attendu}`);
  return courante !== undefined && courante.version === construite.version;
}

export function sansImagesAbsentes(
  e: EcolePubliee,
  verification: VerificationImages,
): EcolePubliee {
  const site = rattacheAuSite(e.id);
  const etablissement = rattacheALEtablissement(e.institutionId);
  const nouvelle = rattacheALaNouvelle(e.id);
  const medias = e.medias;

  const couverture =
    medias?.couverture &&
    imageDisponible({
      dossier: 'medias',
      id: medias.couverture.id,
      attendu: site,
      chemins: [
        cheminMedia(medias.couverture, 'couverture'),
        cheminMedia(medias.couverture, 'vignette'),
        cheminMedia(medias.couverture, 'carree'),
      ],
      verification,
    })
      ? medias.couverture
      : null;

  // Une école qui a une couverture choisie en base dont les octets autorisés ne sont pas disponibles ne doit jamais emprunter
  // sa photo d'enseigne à la place (ni en bandeau de fiche, ni en vignette de carte).
  const couvertureIndisponible = Boolean(medias?.couverture && !couverture);

  const photo =
    !couvertureIndisponible &&
    e.photo &&
    imageDisponible({
      dossier: 'photos',
      id: e.photo.id,
      attendu: site,
      chemins: [
        cheminPhotoPublique(e.photo),
        cheminVignetteEnseigne(e.photo, 'carree'),
        cheminVignetteEnseigne(e.photo, 'large'),
      ],
      verification,
    })
      ? e.photo
      : null;

  return {
    ...e,
    photo,
    ...(medias
      ? {
          medias: {
            logo:
              medias.logo &&
              imageDisponible({
                dossier: 'medias',
                id: medias.logo.id,
                attendu: etablissement,
                chemins: [cheminMedia(medias.logo, 'logo')],
                verification,
              })
                ? medias.logo
                : null,
            couverture,
            galerie: medias.galerie.filter((m) =>
              imageDisponible({
                dossier: 'medias',
                id: m.id,
                attendu: site,
                chemins: [cheminMedia(m, 'vignette'), cheminMedia(m, 'grande')],
                verification,
              }),
            ),
          },
        }
      : {}),
    ...(e.nouvelles
      ? {
          nouvelles: e.nouvelles.map((n) =>
            n.media &&
            !imageDisponible({
              dossier: 'medias',
              id: n.media.id,
              attendu: nouvelle,
              chemins: [cheminMedia(n.media, 'vignette')],
              verification,
            })
              ? { ...n, media: null }
              : n,
          ),
        }
      : {}),
  };
}

/**
 * Preuve fiable par lot sans appel de stockage par école : ne retient que les images dont la lecture de lot porte une preuve
 * forte d'identité des octets concordant avec la construction. Tant que le contrat SQL/stockage ne fournit pas de validateur
 * fort par lot, rend un ensemble vide (les références invérifiables sont omises dans `/ecoles/`, `/recherche.json` et
 * `/carte/ecoles.geojson` : zéro lien 503, zéro `HEAD` par école).
 */
export function sourcesVerifieesParLot(
  versions: ReadonlyMap<string, { version: string; source?: Readonly<SourceImage> }> | undefined,
  images: Readonly<Record<string, ImageConstruite>> | undefined,
): Set<string> {
  const verifiees = new Set<string>();
  if (!versions || !images) return verifiees;
  for (const [cleEtAttendu, courante] of versions) {
    const sep = cleEtAttendu.indexOf('|');
    if (sep <= 0) continue;
    const cle = cleEtAttendu.slice(0, sep);
    const attendu = cleEtAttendu.slice(sep + 1);
    const construite = images[cle];
    if (!construite || construite.attendu !== attendu || courante.version !== construite.version)
      continue;
    if (sourcesConcordent(courante.source, construite.source)) verifiees.add(cle);
  }
  return verifiees;
}

/** La fiche principale peut retrouver un média rétabli. Pour les voisines, seule la vignette affichée compte. */
export function clesDeLaPrincipale(
  e: Pick<InfoFichePubliee, 'id' | 'institutionId'>,
  versions: VersionsImages,
): string[] {
  const rattachements = new Set([
    rattacheAuSite(e.id),
    rattacheALEtablissement(e.institutionId),
    rattacheALaNouvelle(e.id),
  ]);
  const cles: string[] = [];
  for (const entree of versions.keys()) {
    const [cle, attendu] = entree.split('|');
    if (cle && attendu && rattachements.has(attendu)) cles.push(cle);
  }
  return cles;
}

/**
 * Contrôle par `HEAD` (en parallèle) les images de cette page dont la construction porte une preuve forte de stockage et dont
 * la version SQL concorde encore. Rend les clés `dossier/id` confirmées ; `memo`, si fourni, évite un second `HEAD` sur la
 * même `(clé, version)` lors d'un recalcul dans la même visite. Une panne du stockage lève.
 */
export async function sourcesStockageVerifiees(o: {
  cles: Iterable<string>;
  images: Readonly<Record<string, ImageConstruite>> | undefined;
  versions: VersionsImages;
  verifier: (chemins: CheminsImage, attendu: Readonly<SourceImage>) => Promise<boolean>;
  memo?: Map<string, boolean> | undefined;
}): Promise<Set<string>> {
  const verifiees = new Set<string>();
  if (!o.images) return verifiees;
  const uniques = [...new Set(o.cles)];
  await Promise.all(
    uniques.map(async (cle) => {
      const construite = o.images![cle];
      if (!construite || !aUnePreuveDeSource(construite.source)) return;
      const courante = o.versions.get(`${cle}|${construite.attendu}`);
      if (!courante || courante.version !== construite.version) return;
      const cleMemo = `${cle}|${courante.version}`;
      let ok = o.memo?.get(cleMemo);
      if (ok === undefined) {
        ok = await o.verifier(courante.chemins, construite.source);
        o.memo?.set(cleMemo, ok);
      }
      if (ok) verifiees.add(cle);
    }),
  );
  return verifiees;
}

/**
 * Une fiche déjà construite ou gardée au registre est-elle encore cohérente avec l'état courant des médias, de sa galerie et
 * de son image de partage ? Dès qu'une image est retirée, remplacée, sans preuve forte, transférée, ajoutée avec priorité
 * (couverture sur enseigne), ou que l'image de partage / le lien de galerie ne concorde plus, la fiche doit être recalculée.
 */
export function ficheMediasAJour(o: {
  page: {
    images?: readonly string[];
    partage?: string | null;
    galerie?: string | null;
  };
  manifeste: Pick<Manifeste, 'fichiers' | 'ressources' | 'images' | 'versions'>;
  principale: InfoFichePubliee;
  etat: EtatMediasDeFiches;
  sourcesVerifiees: ReadonlySet<string>;
}): boolean {
  const { page, manifeste, principale, etat, sourcesVerifiees } = o;
  if (!manifeste.images) return false;
  const verification: VerificationImages = {
    fichiers: manifeste.fichiers,
    images: manifeste.images,
    versions: etat.versions,
    sourcesVerifiees,
  };

  // 1. L'image de partage `og:image` : jamais une adresse `/partage/ecoles/…png` qui répondrait 503 ou 404.
  const cheminPartage = cheminImagePartage({
    slug: principale.slug,
    numero: String(principale.numero),
  });
  const partageAttendu =
    (manifeste.ressources?.has(cheminPartage) || manifeste.fichiers.has(cheminPartage)) &&
    ressourceFraiche({
      majConstruite: manifeste.versions?.[String(principale.numero)],
      majBase: principale.misAJourLe,
    })
      ? cheminPartage
      : null;
  if ((page.partage ?? null) !== partageAttendu) return false;

  // 2. Galerie : le lien « Voir les N » et les photos disponibles doivent concorder avec la base.
  const cheminsPage = new Set(page.images ?? []);
  const sitePrincipal = rattacheAuSite(principale.id);
  const disponiblesGalerie = etat.galeriePrincipale.filter((id) =>
    imageDisponible({
      dossier: 'medias',
      id,
      attendu: sitePrincipal,
      chemins: [cheminMedia({ id }, 'vignette'), cheminMedia({ id }, 'grande')],
      verification,
    }),
  );

  // 3. Chaque image citée dans la page doit encore exister, avec la bonne version, le bon rattachement et une preuve vérifiée.
  const couverturePrincipaleMontree = [...cheminsPage].some((c) => {
    if (!c.endsWith('-couverture.webp')) return false;
    const i = imageDuFichier(c);
    return i !== null && manifeste.images![cleDImage(i)]?.attendu === sitePrincipal;
  });
  for (const chemin of cheminsPage) {
    if (!manifeste.fichiers.has(chemin)) return false;
    const img = imageDuFichier(chemin);
    if (!img) return false;
    const cle = cleDImage(img);
    if (!sourcesVerifiees.has(cle)) return false;
    const construite = manifeste.images[cle];
    if (!construite || !aUnePreuveDeSource(construite.source)) return false;
    const courante = etat.versions.get(`${cle}|${construite.attendu}`);
    if (!courante || courante.version !== construite.version) return false;
    // Une école qui a une couverture choisie ne doit jamais emprunter son enseigne en bandeau ni en vignette de carte ;
    // seul le bloc « Photos » (`photoSeule`, sans galerie) montre légitimement `/photos/<id>.webp` à côté d'une couverture.
    if (img.dossier === 'photos' && construite.attendu.startsWith('site:')) {
      const siteId = construite.attendu.slice('site:'.length);
      if (etat.couvertures.has(siteId)) {
        const estPhotoSeule =
          siteId === principale.id &&
          !chemin.startsWith('/photos/vignettes/') &&
          couverturePrincipaleMontree &&
          disponiblesGalerie.length === 0;
        if (!estPhotoSeule) return false;
      }
    }
  }

  const galerieAttendue =
    disponiblesGalerie.length > VIGNETTES_SUR_LA_FICHE
      ? `/ecoles/${principale.slug}-${principale.numero}/photos/`
      : null;
  if ((page.galerie ?? null) !== galerieAttendue) return false;
  for (const id of disponiblesGalerie) {
    if (!cheminsPage.has(cheminMedia({ id }, 'grande'))) return false;
  }

  // 4. Médias rétablis ou devenus prioritaires sur la fiche principale (ex. couverture retirée -> enseigne disponible).
  const etablissementPrincipal = rattacheALEtablissement(principale.institutionId);
  const nouvellePrincipale = rattacheALaNouvelle(principale.id);
  for (const cleEtRattachement of etat.versions.keys()) {
    const [cle, attendu] = cleEtRattachement.split('|');
    if (!cle || !attendu) continue;
    if (
      attendu !== sitePrincipal &&
      attendu !== etablissementPrincipal &&
      attendu !== nouvellePrincipale
    )
      continue;
    const [dossier, id] = cle.split('/') as [DossierDImages, string];
    if (dossier === 'photos' && attendu === sitePrincipal) {
      if (
        !etat.couvertures.has(principale.id) &&
        imageDisponible({
          dossier: 'photos',
          id,
          attendu: sitePrincipal,
          chemins: [
            cheminPhotoPublique({ id, prisLe: null }),
            cheminVignetteEnseigne({ id }, 'carree'),
            cheminVignetteEnseigne({ id }, 'large'),
          ],
          verification,
        }) &&
        !cheminsPage.has(cheminPhotoPublique({ id, prisLe: null }))
      )
        return false;
    } else if (dossier === 'medias' && attendu === etablissementPrincipal) {
      const pLogo = cheminMedia({ id }, 'logo');
      if (
        imageDisponible({
          dossier: 'medias',
          id,
          attendu: etablissementPrincipal,
          chemins: [pLogo],
          verification,
        }) &&
        !cheminsPage.has(pLogo)
      )
        return false;
    } else if (
      dossier === 'medias' &&
      attendu === sitePrincipal &&
      !etat.galeriePrincipale.includes(id)
    ) {
      const pCouv = cheminMedia({ id }, 'couverture');
      if (
        imageDisponible({
          dossier: 'medias',
          id,
          attendu: sitePrincipal,
          chemins: [pCouv, cheminMedia({ id }, 'vignette'), cheminMedia({ id }, 'carree')],
          verification,
        }) &&
        !cheminsPage.has(pCouv)
      )
        return false;
    }
  }

  return true;
}
