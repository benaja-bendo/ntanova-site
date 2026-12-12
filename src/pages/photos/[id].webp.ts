import { writeFile } from 'node:fs/promises';
import type { APIRoute, GetStaticPaths } from 'astro';
import { obtenirSite } from '../../infra/index';
import { enseigne } from '../../partage/enseignes';
export const getStaticPaths = (async () => {
  const { ecoles } = await obtenirSite();
  // Uniquement pour la livraison. Le relevé accompagne dist sans être servi par le site.
  if (process.env['NTANOVA_RELEVE_ENSEIGNES'] === 'oui') {
    const couples = ecoles.flatMap((e) => (e.photo ? [{ campus_id: e.id, id: e.photo.id }] : []));
    await writeFile('.astro/enseignes.json', JSON.stringify(couples));
  }
  return ecoles.flatMap((e) => (e.photo ? [{ params: { id: e.photo.id } }] : []));
}) satisfies GetStaticPaths;
export const GET: APIRoute = async ({ params }) =>
  new Response(new Uint8Array((await enseigne(params.id!)).fiche), {
    headers: { 'Content-Type': 'image/webp' },
  });
