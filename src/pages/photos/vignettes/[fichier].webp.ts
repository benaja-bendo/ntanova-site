// Lot 4 (16/11/2026) : les vignettes de la photo d'enseigne pour la carte d'une école, réduites à la construction (WebP) :
// `<id>-carree.webp` (carte en ligne, téléphone) et `<id>-large.webp` (carte en colonne). Ni original ni métadonnée.
import type { APIRoute, GetStaticPaths } from 'astro';
import { obtenirSite } from '../../../infra/index';
import { FORMATS_ENSEIGNE, type FormeVignette } from '../../../modele/fiche-mince';
import { rattacheAuSite } from '../../../modele/rattachement-images';
import { enseigne } from '../../../partage/enseignes';

export const getStaticPaths = (async () => {
  const { ecoles } = await obtenirSite();
  return ecoles.flatMap((e) =>
    e.photo
      ? (Object.keys(FORMATS_ENSEIGNE) as FormeVignette[]).map((forme) => ({
          params: { fichier: `${e.photo!.id}-${forme}` },
          // Lot 3a (ticket 314) : l'enseigne du site de cette fiche.
          props: { id: e.photo!.id, forme, attendu: rattacheAuSite(e.id) },
        }))
      : [],
  );
}) satisfies GetStaticPaths;

export const GET: APIRoute = async ({ props }) => {
  const { id, forme, attendu } = props as { id: string; forme: FormeVignette; attendu: string };
  const image = (await enseigne(id, attendu))[forme];
  return new Response(new Uint8Array(image), { headers: { 'Content-Type': 'image/webp' } });
};
