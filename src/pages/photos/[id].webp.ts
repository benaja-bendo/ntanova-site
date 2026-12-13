import { writeFile } from 'node:fs/promises';
import type { APIRoute, GetStaticPaths } from 'astro';
import { obtenirSite } from '../../infra/index';
import { attendre, rattacheAuSite } from '../../modele/rattachement-images';
import { enseigne, oublierLesRetirees } from '../../partage/enseignes';
export const getStaticPaths = (async () => {
  const { ecoles } = await obtenirSite();
  // Uniquement pour la livraison. Le relevé accompagne dist sans être servi par le site.
  if (process.env['NTANOVA_RELEVE_ENSEIGNES'] === 'oui') {
    const couples = ecoles.flatMap((e) => (e.photo ? [{ campus_id: e.id, id: e.photo.id }] : []));
    await writeFile('.astro/enseignes.json', JSON.stringify(couples));
  }
  // Lot 3a (ticket 314) : l'enseigne appartient au site de sa fiche ; une même photo sur deux fiches arrête la construction.
  const attendus = new Map<string, string>();
  for (const e of ecoles) if (e.photo) attendre(attendus, e.photo.id, rattacheAuSite(e.id));
  await oublierLesRetirees('enseignes', attendus.keys());
  return [...attendus].map(([id, attendu]) => ({ params: { id }, props: { attendu } }));
}) satisfies GetStaticPaths;
export const GET: APIRoute = async ({ params, props }) =>
  new Response(
    new Uint8Array((await enseigne(params.id!, (props as { attendu: string }).attendu)).fiche),
    { headers: { 'Content-Type': 'image/webp' } },
  );
