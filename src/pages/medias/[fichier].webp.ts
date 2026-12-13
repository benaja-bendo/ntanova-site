// v2 (13/11) : chaque image publique d'une école, réduite à la construction à la taille de son usage (`FORMATS_MEDIA`). Le site
// ne sert jamais l'original ni ses métadonnées, et aucune adresse du stockage n'apparaît dans une page.
// Lot 3a (ticket 314) : une image se lit une fois et donne d'un coup tous les formats dont le site a besoin.
import type { APIRoute, GetStaticPaths } from 'astro';
import { obtenirSite } from '../../infra/index';
import { media, oublierLesRetirees } from '../../partage/enseignes';
import type { FormatMedia, MediaPublic } from '../../modele/vitrine';

export const getStaticPaths = (async () => {
  const { ecoles } = await obtenirSite();
  const formats = new Map<string, Set<FormatMedia>>();
  const poser = (m: MediaPublic | null | undefined, format: FormatMedia) => {
    if (m) formats.set(m.id, (formats.get(m.id) ?? new Set()).add(format));
  };
  for (const e of ecoles) {
    poser(e.medias?.logo, 'logo');
    poser(e.medias?.couverture, 'couverture');
    poser(e.medias?.couverture, 'vignette');
    poser(e.medias?.couverture, 'carree');
    for (const m of e.medias?.galerie ?? []) {
      poser(m, 'vignette');
      poser(m, 'grande');
    }
    for (const n of e.nouvelles ?? []) poser(n.media, 'vignette');
  }
  await oublierLesRetirees('medias', formats.keys());
  return [...formats].flatMap(([id, deLImage]) => {
    const tous = [...deLImage].sort();
    return tous.map((format) => ({
      params: { fichier: `${id}-${format}` },
      props: { id, format, formats: tous },
    }));
  });
}) satisfies GetStaticPaths;

export const GET: APIRoute = async ({ props }) => {
  const { id, format, formats } = props as {
    id: string;
    format: FormatMedia;
    formats: FormatMedia[];
  };
  const image = (await media(id, formats)).fichiers[format];
  if (!image) throw new Error('Format d’image manquant.');
  return new Response(new Uint8Array(image), { headers: { 'Content-Type': 'image/webp' } });
};
