// Ticket 316, lot 3b : la page « Les écoles » de la publication ciblée, rendue par le vrai Worker dans Wrangler, face à une
// construction statique propre de l'état courant. Deux ou trois constructions : à la main, avec `pnpm test:constructions`. Les
// données, les pannes et les ETag de chaque lecture sont dans `tests/unitaires/publication-vues.test.ts` ; ici, le HTML entier.
import { spawn, type ChildProcess } from 'node:child_process';
import { mkdirSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import { join } from 'node:path';
import { afterAll, beforeAll, expect, it } from 'vitest';

const uuid = (n: number) => `20000000-0000-4000-8000-${String(n).padStart(12, '0')}`;
const ZONES = [
  ['cg', null, 0, 'country', 'Congo', 'congo'],
  ['pn', 'cg', 1, 'department', 'Pointe-Noire', 'pointe-noire'],
  ['pnv', 'pn', 2, 'city', 'Pointe-Noire', 'pointe-noire'],
  ['tt', 'pnv', 3, 'arrondissement', 'Tié-Tié', 'tie-tie'],
  ['bz', 'cg', 1, 'department', 'Brazzaville', 'brazzaville'],
  ['bzv', 'bz', 2, 'city', 'Brazzaville', 'brazzaville'],
] as const;
const chemin = (id: string): (typeof ZONES)[number][] => {
  const z = ZONES.find((x) => x[0] === id)!;
  return [...(z[1] ? chemin(z[1]) : []), z];
};
/** 22 écoles fictives, une par heure : la 1re est la plus récente ; la 22e est la seule de Brazzaville. */
const ECOLES = Array.from({ length: 22 }, (_, i) => {
  const zone = i === 21 ? 'bzv' : 'tt';
  return {
    id: uuid(i + 1),
    institution_id: uuid(1001 + i),
    institution_name: `[Exemple] École numéro ${i + 1}`,
    kind: 'privee',
    slug: `exemple-ecole-numero-${i + 1}`,
    public_number: 300001 + i,
    division_id: zone,
    division_slugs: chemin(zone).map((z) => z[5]),
    division_names: chemin(zone).map((z) => z[4]),
    neighbourhood: 'Quartier exemple',
    landmark: 'Repère exemple',
    latitude: -4.79,
    longitude: 11.87,
    verification_state: 'relevee',
    surveyed_at: new Date(Date.UTC(2026, 10, 2, 22 - i)).toISOString(),
    updated_at: '2026-11-02T10:00:00+00:00',
    origin: 'field',
    facts: [],
    statement_revision: null,
    contact_revision: null,
    contact_deadlines: [],
  };
});
const tables: Record<string, () => unknown[]> = {
  geo_divisions: () =>
    ZONES.map(([id, parent_id, level, kind, name, slug]) => ({
      ...{ id, parent_id, level, kind, name, slug },
      ...{ ordinal: null, aliases: [], verified_on: null, open_for_fieldwork: true },
      ...{ public_status: null, position: null, boundary: null },
    })),
  public_campuses: () => publiees,
  public_campus_cycles: () => publiees.map((e) => ({ campus_id: e.id, cycle: 'primaire' })),
};
let publiees = ECOLES;
let coupee = false;
const base = createServer((q, r) => {
  const table = new URL(q.url ?? '/', 'http://x').pathname.split('/').at(-1)!;
  r.writeHead(coupee ? 503 : 200, { 'Content-Type': 'application/json' });
  r.end(coupee ? '{}' : JSON.stringify(tables[table]?.() ?? []));
});

// Dans le dépôt, sous un dossier qu'il ignore : Wrangler y retrouve ses paquets. `dist/` n'est jamais touchée.
mkdirSync('.publication', { recursive: true });
const dossier = mkdtempSync(join(process.cwd(), '.publication/liste-'));
const PORT = 4497;
const SITE = `http://127.0.0.1:${PORT}`;
let serveur: ChildProcess;

const pause = (ms: number) => new Promise((r) => setTimeout(r, ms));
/** La base d'essai répond dans ce processus : la construction ne doit pas le bloquer. */
async function construire(nom: string, publication: boolean): Promise<string> {
  const sortie = join(dossier, nom);
  const enfant = spawn('pnpm', ['exec', 'astro', 'build', '--outDir', sortie], {
    env: {
      ...process.env,
      PUBLIC_ADAPTATEUR: 'supabase',
      PUBLIC_WHATSAPP: '242000000000',
      PUBLIC_SUPABASE_URL: `http://127.0.0.1:${(base.address() as AddressInfo).port}`,
      PUBLIC_SUPABASE_PUBLISHABLE_KEY: 'cle-essai',
      FICHES_GENEREES: publication ? 'oui' : '',
    },
    stdio: ['ignore', 'ignore', 'inherit'],
  });
  const code = await new Promise((r) => enfant.on('close', r));
  // L'adaptateur fait pointer `wrangler deploy` sur sa construction : jamais ici.
  rmSync('.wrangler/deploy', { recursive: true, force: true });
  if (code !== 0) throw new Error(`Construction ${nom} : ${String(code)}`);
  return sortie;
}
const page = (racine: string) => readFileSync(join(racine, 'ecoles/index.html'), 'utf8');
/** Le repère du script, son bouton caché et les noms de fichiers des scripts : tout ce qui distingue la page de la visite. */
const normale = (html: string) =>
  html
    .replace(' data-a-la-visite', '')
    .replace(/<button[^>]* data-reessayer hidden[^>]*>\s*Réessayer\s*<\/button>/, '')
    .replace(/(_astro\/[\w.-]+?)\.[\w-]{8}\.js/g, '$1.js')
    .replace(/ data-construite-le="[^"]*"/g, '')
    .replace(/>\s+</g, '><');
const demander = (adresse = '/ecoles/', init: RequestInit = {}) =>
  fetch(`${SITE}${adresse}`, { redirect: 'manual', ...init });

beforeAll(async () => {
  await new Promise<void>((r) => base.listen(0, '127.0.0.1', r));
  const c0 = await construire('c0', true);
  serveur = spawn(
    'node_modules/.bin/wrangler',
    [
      ...['dev', '-c', join(c0, 'server/wrangler.json'), '--ip', '127.0.0.1'],
      ...[
        '--port',
        String(PORT),
        '--inspector-port',
        '9497',
        '--persist-to',
        join(dossier, 'etat'),
      ],
    ],
    { env: { ...process.env, WRANGLER_SEND_METRICS: 'false' }, stdio: 'ignore', detached: true },
  );
  for (let i = 0; i < 120; i += 1) {
    if ((await fetch(`${SITE}/robots.txt`).catch(() => null))?.ok) return;
    await pause(500);
  }
  throw new Error('Wrangler ne répond pas.');
});
afterAll(async () => {
  if (serveur?.pid) process.kill(-serveur.pid);
  base.close();
  await pause(1000);
  rmSync(dossier, { recursive: true, force: true });
});

it('la première réponse est la page d’une construction propre de cet instant, sans geste ni script ; en panne, rien d’ancien', async () => {
  const initiale = await demander();
  const etag = initiale.headers.get('ETag')!;
  const html0 = await initiale.text();
  expect(html0).toContain('École numéro 20<');
  expect(html0).not.toContain('École numéro 21<');
  expect(html0).toContain('href="/ecoles/brazzaville/"');
  expect((await demander('/ecoles/', { headers: { 'If-None-Match': etag } })).status).toBe(304);

  // La 20e et la dernière école de Brazzaville partent, sans reconstruction.
  publiees = ECOLES.filter((_, i) => i !== 19 && i !== 21);
  const attendue = normale(page(await construire('attendue', false)));
  expect(attendue).toContain('École numéro 21<');
  expect(attendue).not.toContain('href="/ecoles/brazzaville/"');
  for (const adresse of ['/ecoles/', '/ecoles/?vue=carte', '/ecoles/?ou=Brazzaville']) {
    const r = await demander(adresse, { headers: { 'If-None-Match': etag } });
    expect(r.status, adresse).toBe(200);
    expect(normale(await r.text()), adresse).toBe(attendue);
  }
  const alias = await demander('/ecoles/index.html?ou=Brazzaville');
  expect([alias.status, alias.headers.get('Location')]).toEqual([307, '/ecoles/?ou=Brazzaville']);

  coupee = true;
  for (const init of [{}, { method: 'HEAD' }, { headers: { 'If-None-Match': etag } }]) {
    const r = await demander('/ecoles/', init);
    expect([r.status, r.headers.get('Cache-Control'), r.headers.get('ETag')]).toEqual([
      503,
      'no-store',
      null,
    ]);
    expect(await r.text()).not.toMatch(/\[Exemple\]/);
  }
  coupee = false;
  expect(normale(await (await demander()).text())).toBe(attendue);
});
