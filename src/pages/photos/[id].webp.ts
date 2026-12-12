import type { APIRoute, GetStaticPaths } from 'astro';
import { obtenirSite } from '../../infra/index';
import { enseigne } from '../../partage/enseignes';
export const getStaticPaths = (async () => {
  const { ecoles } = await obtenirSite();
  return ecoles.flatMap((e) => (e.photo ? [{ params: { id: e.photo.id } }] : []));
}) satisfies GetStaticPaths;
export const GET: APIRoute = async ({ params }) =>
  new Response(new Uint8Array((await enseigne(params.id!)).fiche), {
    headers: { 'Content-Type': 'image/webp' },
  });
