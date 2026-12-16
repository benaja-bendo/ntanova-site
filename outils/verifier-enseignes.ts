/** Dernier contrôle des droits sur l'artefact, sans récupérer les originaux. */
import { join, relative, sep } from 'node:path';
import { readFile, readdir } from 'node:fs/promises';
import { z } from 'zod';

const couples = z.array(z.object({ campus_id: z.guid(), id: z.guid() }));
const cleCouple = (p: { campus_id: string; id: string }) => p.campus_id + '/' + p.id;

export async function verifierEnseignes(
  releve: unknown,
  fichiers: string[],
  url: string,
  cle: string,
  lire = fetch,
) {
  const attendus = couples.parse(releve);
  const variantes = new Set(
    attendus.flatMap(({ id }) => [
      id + '.webp',
      'vignettes/' + id + '-carree.webp',
      'vignettes/' + id + '-large.webp',
    ]),
  );
  if (
    variantes.size !== 3 * attendus.length ||
    fichiers.length !== variantes.size ||
    fichiers.some((f) => !variantes.delete(f))
  )
    throw Error('Relevé et fichiers des enseignes incohérents.');
  if (!attendus.length) return;
  if (!url || !cle) throw Error('Configuration publique manquante.');
  const manquants = new Set(attendus.map(cleCouple));
  // Ordre unique et pagination. Une réponse tronquée ne vaut jamais autorisation.
  const taille = 1000;
  for (let offset = 0; manquants.size; offset += taille) {
    const endpoint = new URL('/rest/v1/public_campus_photos', url);
    endpoint.search = new URLSearchParams({
      select: 'campus_id,id',
      order: 'campus_id,id',
      limit: String(taille),
      offset: String(offset),
    }).toString();
    const r = await lire(endpoint, {
      headers: { apikey: cle, Authorization: 'Bearer ' + cle },
      cache: 'no-store',
      redirect: 'error',
      signal: AbortSignal.timeout(15000),
    });
    if (!r.ok) throw Error('Autorisations des enseignes indisponibles.');
    const page = couples.parse(await r.json());
    for (const p of page) manquants.delete(cleCouple(p));
    if (page.length < taille) break;
  }
  if (manquants.size)
    throw Error('Enseigne retirée ou réaffectée. Reconstruire avec le catalogue courant.');
}

if (import.meta.main) {
  try {
    const releve: unknown = JSON.parse(await readFile('.astro/enseignes.json', 'utf8'));
    const photos = `${process.env['NTANOVA_DIST'] ?? 'dist'}/photos`;
    const entrees = await readdir(photos, { recursive: true, withFileTypes: true }).catch(
      (err: NodeJS.ErrnoException) => {
        if (err.code === 'ENOENT') return [];
        throw err;
      },
    );
    const fichiers = entrees
      .filter((e) => !e.isDirectory())
      .map((e) => relative(photos, join(e.parentPath, e.name)).split(sep).join('/'));
    await verifierEnseignes(
      releve,
      fichiers,
      process.env['PUBLIC_SUPABASE_URL'] ?? '',
      process.env['PUBLIC_SUPABASE_PUBLISHABLE_KEY'] ?? '',
    );
    console.log('Enseignes contrôlées avant envoi.');
  } catch {
    console.error(
      'Envoi bloqué. Vérifier le relevé, les fichiers et les autorisations des enseignes avant de reconstruire.',
    );
    process.exitCode = 1;
  }
}
