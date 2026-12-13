// v2 (13/11) : chaque image publique d'une école, réduite à la construction à la taille de son usage (`FORMATS_MEDIA`). Le site
// ne sert jamais l'original ni ses métadonnées, et aucune adresse du stockage n'apparaît dans une page.
// Lot 3a (ticket 314) : une image se lit une fois et donne d'un coup tous les formats dont le site a besoin, pour la fiche qui
// l'attend : le logo pour son établissement, l'image d'une nouvelle pour la nouvelle de son site, les autres pour leur site.
import type { APIRoute, GetStaticPaths } from 'astro';
import { obtenirSite } from '../../infra/index';
import { media, oublierLesRetirees } from '../../partage/enseignes';
import {
  attendre,
  rattacheALaNouvelle,
  rattacheALEtablissement,
  rattacheAuSite,
} from '../../modele/rattachement-images';
import type { FormatMedia, MediaPublic } from '../../modele/vitrine';

export const getStaticPaths = (async () => {
  const { ecoles } = await obtenirSite();
  const formats = new Map<string, Set<FormatMedia>>();
  const attendus = new Map<string, string>();
  const poser = (m: MediaPublic | null | undefined, format: FormatMedia, attendu: string) => {
    if (!m) return;
    attendre(attendus, m.id, attendu);
    formats.set(m.id, (formats.get(m.id) ?? new Set()).add(format));
  };
  for (const e of ecoles) {
    const site = rattacheAuSite(e.id);
    poser(e.medias?.logo, 'logo', rattacheALEtablissement(e.institutionId));
    poser(e.medias?.couverture, 'couverture', site);
    poser(e.medias?.couverture, 'vignette', site);
    poser(e.medias?.couverture, 'carree', site);
    for (const m of e.medias?.galerie ?? []) {
      poser(m, 'vignette', site);
      poser(m, 'grande', site);
    }
    for (const n of e.nouvelles ?? []) poser(n.media, 'vignette', rattacheALaNouvelle(e.id));
  }
  await oublierLesRetirees('medias', formats.keys());
  return [...formats].flatMap(([id, deLImage]) => {
    const tous = [...deLImage].sort();
    return tous.map((format) => ({
      params: { fichier: `${id}-${format}` },
      props: { id, format, formats: tous, attendu: attendus.get(id)! },
    }));
  });
}) satisfies GetStaticPaths;

export const GET: APIRoute = async ({ props }) => {
  const { id, format, formats, attendu } = props as {
    id: string;
    format: FormatMedia;
    formats: FormatMedia[];
    attendu: string;
  };
  const image = (await media(id, formats, attendu)).fichiers[format];
  if (!image) throw new Error('Format d’image manquant.');
  return new Response(new Uint8Array(image), { headers: { 'Content-Type': 'image/webp' } });
};
