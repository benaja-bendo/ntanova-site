// Ticket 316, lot 3b : l'accueil, « Toutes les villes », la page « Les écoles », les pages des lieux, le plan du site et `llms.txt` de la
// publication ciblée, rendus par le vrai Worker dans Wrangler, face à une construction statique propre de l'état courant. Deux constructions : à la main, avec
// `pnpm test:constructions`. Les données, les pannes et les ETag de chaque lecture sont dans
// `tests/unitaires/publication-vues.test.ts` ; ici, les réponses entières.
import { spawn, type ChildProcess } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync } from 'node:fs';
import { createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import { join } from 'node:path';
import { afterAll, beforeAll, expect, it } from 'vitest';

const uuid = (n: number) => `20000000-0000-4000-8000-${String(n).padStart(12, '0')}`;
// La dernière colonne : le relevé est ouvert. Fermée, une zone n'a de page qu'avec une école.
const ZONES = [
  ['cg', null, 0, 'country', 'Congo', 'congo', false],
  ['pn', 'cg', 1, 'department', 'Pointe-Noire', 'pointe-noire', false],
  ['pnv', 'pn', 2, 'city', 'Pointe-Noire', 'pointe-noire', true],
  ['tt', 'pnv', 3, 'arrondissement', 'Tié-Tié', 'tie-tie', true],
  ['ng', 'pnv', 3, 'arrondissement', 'Ngoyo', 'ngoyo', true],
  ['mv', 'pnv', 3, 'arrondissement', 'Mvou-Mvou', 'mvou-mvou', false],
  ['qx', 'tt', 4, 'quarter', 'Quartier Exemple', 'quartier-exemple', false],
  // Un nom qui finit par six chiffres, comme l'adresse d'une fiche, et un mot réservé aux fiches.
  ['sx', 'pnv', 3, 'arrondissement', 'Secteur 123456', 'secteur-123456', false],
  ['sp', 'sx', 4, 'quarter', 'Photos', 'photos', false],
  ['bl', 'pnv', 3, 'arrondissement', 'Bloc 654321', 'bloc-654321', false],
  ['bz', 'cg', 1, 'department', 'Brazzaville', 'brazzaville', false],
  ['bzv', 'bz', 2, 'city', 'Brazzaville', 'brazzaville', true],
  ['ni', 'cg', 1, 'department', 'Niari', 'niari', false],
  ['do', 'ni', 2, 'city', 'Dolisie', 'dolisie', false],
  ['ko', 'cg', 1, 'department', 'Kouilou', 'kouilou', false],
  ['hi', 'ko', 2, 'city', 'Hinda', 'hinda', false],
] as const;
type Zone = readonly [string, string | null, number, string, string, string, boolean];
/** Les zones créées pendant un test. */
let creees: Zone[] = [];
const zones = (): Zone[] => [...ZONES, ...creees];
const chemin = (id: string): Zone[] => {
  const z = zones().find((x) => x[0] === id)!;
  return [...(z[1] ? chemin(z[1]) : []), z];
};
const noms = (zone: string) => ({
  division_slugs: chemin(zone).map((z) => z[5]),
  division_names: chemin(zone).map((z) => z[4]),
});
const fiche = (i: number, zone: string) => ({
  id: uuid(i + 1),
  institution_id: uuid(1001 + i),
  institution_name: `[Exemple] École numéro ${i + 1}`,
  kind: 'privee',
  slug: `exemple-ecole-numero-${i + 1}`,
  public_number: 300001 + i,
  division_id: zone,
  ...noms(zone),
  neighbourhood: 'Quartier exemple',
  landmark: 'Repère exemple',
  latitude: -4.79,
  longitude: 11.87,
  verification_state: 'relevee',
  verified_on: null as string | null,
  surveyed_at: new Date(Date.UTC(2026, 10, 2, 22 - i)).toISOString(),
  updated_at: '2026-11-02T10:00:00+00:00',
  origin: 'field',
  facts: [],
  statement_revision: null,
  contact_revision: null,
  contact_deadlines: [],
});
/**
 * 22 écoles fictives, une par heure : la 1re est la plus récente ; la 22e est la seule de Brazzaville. Puis, plus anciennes, la
 * 23e, seule de Dolisie, et la 24e, dans un quartier de Tié-Tié. La 25e et la 26e ne sont pas publiées au départ. Les lieux
 * numérotés : la 27e et la 28e au Secteur 123456, la 29e, pas publiée au départ, au Bloc 654321.
 */
const TOUTES = Array.from({ length: 29 }, (_, i) => ({
  ...fiche(
    i,
    { 21: 'bzv', 22: 'do', 23: 'qx', 24: 'ng', 25: 'mv', 26: 'sp', 27: 'sx', 28: 'bl' }[i] ?? 'tt',
  ),
  ...(i === 26 ? { slug: 'exemple-ecole-222222' } : {}),
}));
const ECOLES = TOUTES.filter((_, i) => ![24, 25, 28].includes(i));
/**
 * Plus tard : la 20e et les dernières écoles de Brazzaville (relevé ouvert) et de Dolisie (fermé) sont parties ; Ngoyo, vide, et
 * Mvou-Mvou, sans page, reçoivent leur première, comme le Bloc 654321 ; la 28e quitte le Secteur 123456 ; la 3e a changé de nom, la 4e de ville, la 5e est confirmée par sa direction, la 6e a changé de date.
 */
const APRES = TOUTES.filter((_, i) => ![19, 21, 22, 27].includes(i)).map((e, i) => ({
  ...e,
  ...(i === 2 ? { institution_name: '[Exemple] École rebaptisée', slug: 'rebaptisee' } : {}),
  ...(i === 3 ? { division_id: 'hi', ...noms('hi') } : {}),
  ...(i === 4 ? { verification_state: 'verifiee', verified_on: '2026-11-20' } : {}),
  ...(i === 5 ? { updated_at: '2026-12-13T09:00:00+00:00' } : {}),
}));
/** Irrégulier, et sans état public : le fichier des zones de la carte ne le donne pas. */
const CONTOUR = {
  type: 'MultiPolygon',
  coordinates: [
    [
      [
        [11.81234, -4.83456],
        [11.93219, -4.78123],
        [11.88777, -4.71987],
        [11.81234, -4.83456],
      ],
    ],
  ],
};
/** Le nom dans l'adresse d'une zone renommée pendant le test. */
let renommees: Record<string, string> = {};
const tables: Record<string, () => unknown[]> = {
  geo_divisions: () =>
    zones().map(([id, parent_id, level, kind, name, slug, open_for_fieldwork]) => ({
      ...{ id, parent_id, level, kind, name, slug: renommees[id] ?? slug },
      ...{ ordinal: level === 3 ? 3 : null, aliases: [], verified_on: null, open_for_fieldwork },
      ...{ public_status: null, position: null, boundary: id === 'tt' ? CONTOUR : null },
    })),
  public_campuses: () =>
    publiees.map((e) => ({
      ...e,
      division_slugs: chemin(e.division_id).map((z) => renommees[z[0]] ?? z[5]),
      // L'accueil lit les niveaux et les rythmes dans la ligne de l'école.
      public_campus_cycles: cyclesDe(e),
      public_campus_programs: formationsDe(e),
    })),
  public_campus_cycles: () => publiees.flatMap(cyclesDe),
  public_campus_programs: () => publiees.flatMap(formationsDe),
  public_campus_address_resolutions: () => {
    const parChemin = new Map<
      string,
      {
        address_path: string;
        kind: 'geographique';
        lookup_slug: string;
        target_number: number;
        target_slug: string;
      } | null
    >();
    const poser = (address_path: string, lookup_slug: string, e: (typeof publiees)[number]) => {
      const deja = parChemin.get(address_path);
      if (deja === undefined)
        parChemin.set(address_path, {
          address_path,
          kind: 'geographique',
          lookup_slug,
          target_number: e.public_number,
          target_slug: e.slug,
        });
      else if (deja && deja.target_number !== e.public_number) parChemin.set(address_path, null);
    };
    for (const e of publiees) {
      const segs = chemin(e.division_id)
        .map((z) => renommees[z[0]] ?? z[5])
        .filter((s, i, a) => i === 0 || s !== a[i - 1]);
      poser([...segs, e.slug].join('/'), e.slug, e);
      if (
        segs[0] === 'congo' &&
        segs[1] === 'pointe-noire' &&
        (segs[2] === 'tie-tie' || segs[2] === 'ngoyo')
      )
        poser(`${segs[2]}/${e.slug}`, e.slug, e);
    }
    return [...parChemin.values()].filter((x) => x !== null);
  },
};
// La 20e école est la seule du supérieur, le soir : avec elle partent un niveau et deux situations de l'accueil.
const cyclesDe = (e: { id: string }) =>
  ['primaire', ...(e.id === uuid(20) ? ['superieur'] : [])].map((cycle) => ({
    campus_id: e.id,
    cycle,
  }));
const formationsDe = (e: { id: string }) =>
  e.id === uuid(20)
    ? [
        {
          ...{ campus_id: e.id, cycle: 'superieur', title: 'Gestion', program_id: uuid(5001) },
          ...{ domain_slug: null, domain_name: null, bac_track: null, diploma: null },
          rhythms: ['soir'],
        },
      ]
    : [];
let publiees: typeof ECOLES = ECOLES;
let coupee = false;
const base = createServer((q, r) => {
  const u = new URL(q.url ?? '/', 'http://x');
  const table = u.pathname.split('/').at(-1)!;
  let lignes = (tables[table]?.() ?? []) as Record<string, unknown>[];
  if (table === 'public_campus_address_resolutions') {
    for (const [k, v] of u.searchParams) {
      if (v.startsWith('eq.')) lignes = lignes.filter((l) => String(l[k]) === v.slice(3));
    }
  }
  r.writeHead(coupee ? 503 : 200, { 'Content-Type': 'application/json' });
  r.end(coupee ? '{}' : JSON.stringify(lignes));
});

// Dans le dépôt, sous un dossier qu'il ignore : Wrangler y retrouve ses paquets. `dist/` n'est jamais touchée.
mkdirSync('.publication', { recursive: true });
const dossier = mkdtempSync(join(process.cwd(), '.publication/ecoles-'));
const PORT = 4497;
const SITE = `http://127.0.0.1:${PORT}`;
let serveur: ChildProcess;
/** Les deux constructions propres : l'état de départ, que le Worker sert, et l'état d'après. */
let c0: string;
let c1: string;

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
  return publication ? join(sortie, 'client') : sortie;
}
const page = (racine: string, adresse = '/ecoles/') =>
  readFileSync(join(racine, adresse, 'index.html'), 'utf8');
/** Les pages construites sous `/ecoles/` qui ne sont ni une fiche, ni son lien court, ni ses photos : les lieux, leurs anciens liens et ceux des écoles. */
function sansNumero(racine: string, adresse = '/ecoles/'): string[] {
  return readdirSync(join(racine, adresse), { withFileTypes: true })
    .filter((e) => e.isDirectory() && !(adresse === '/ecoles/' && /(^|-)\d{6}$/.test(e.name)))
    .flatMap((e) => {
      const ici = `${adresse}${e.name}/`;
      return [
        ...(existsSync(join(racine, ici, 'index.html')) ? [ici] : []),
        ...sansNumero(racine, ici),
      ];
    });
}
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

const INDEX = ['/sitemap.xml', '/llms.txt'];
/** Ce que l'accueil et « Toutes les villes » comptent. */
const COMPTEURS = ['/', '/villes/'];
/** Le plan du site et `llms.txt`, octet pour octet ceux de cette construction ; jamais le 304 d'une autre. Rend les ETag. */
async function indexComme(racine: string, anciens: (string | null)[] = []) {
  return Promise.all(
    INDEX.map(async (a, i) => {
      const r = await demander(a, { headers: { 'If-None-Match': anciens[i] ?? '""' } });
      const type = i === 0 ? 'application/xml' : 'text/plain; charset=utf-8';
      expect([r.status, r.headers.get('Content-Type')], a).toEqual([200, type]);
      expect(await r.text(), a).toBe(readFileSync(join(racine, a), 'utf8'));
      return r.headers.get('ETag');
    }),
  );
}

beforeAll(async () => {
  await new Promise<void>((r) => base.listen(0, '127.0.0.1', r));
  publiees = APRES;
  c1 = await construire('c1', false);
  publiees = ECOLES;
  c0 = await construire('c0', true);
  serveur = spawn(
    'node_modules/.bin/wrangler',
    [
      ...['dev', '-c', join(c0, '../server/wrangler.json'), '--ip', '127.0.0.1'],
      // Ces essais vérifient les vues calculées à la visite : le périmètre `tout`, fixé ici. Par défaut (`fiches`), l'accueil,
      // les listes et les lieux sont des fichiers construits ; `publication-vues.test.ts` en garde les cas.
      ...['--var', 'PUBLICATION_PERIMETRE:tout'],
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

  publiees = APRES;
  const attendue = normale(page(c1));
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

it('l’accueil, « Toutes les villes » et chaque lieu répondent comme une construction propre de cet instant : rempli, vidé, créé, disparu, renvoyé', async () => {
  const adresses = [
    ...new Set([
      ...COMPTEURS,
      ...sansNumero(c0),
      ...sansNumero(c1),
      // Ni un lieu, ni un renvoi : un département, une zone sans école, un nom d'école sans son numéro, un ancien coin.
      ...['congo/kouilou', 'pointe-noire/mvou-mvou', 'inconnu', 'pointe-noire/tie-tie/ngoyo'].map(
        (a) => `/ecoles/${a}/`,
      ),
    ]),
  ].filter((a) => !/\/exemple-|\/rebaptisee/.test(a));
  // L'adresse d'avant d'une école n'est pas un lieu : jamais son renvoi construit, mais un saut vers la fiche d'aujourd'hui, que la
  // base confirme à chaque visite ; en panne, rien d'ancien (ticket 316, anciennes adresses).
  const anciennesEcoles = sansNumero(c0).filter((a) => /-(numero-1|222222)\/$/.test(a));
  expect(anciennesEcoles).toEqual(
    expect.arrayContaining([
      '/ecoles/congo/pointe-noire/secteur-123456/photos/exemple-ecole-222222/',
      '/ecoles/congo/pointe-noire/tie-tie/exemple-ecole-numero-1/',
      '/ecoles/tie-tie/exemple-ecole-numero-1/',
    ]),
  );
  const renvoiConstruit = async (enPanne = false) => {
    for (const a of anciennesEcoles) {
      const vers = /http-equiv="refresh" content="0; url=([^"]*)"/.exec(page(c0, a))![1];
      const r = await demander(`${a}?depuis=qr`);
      const lu = [r.status, r.headers.get('Location'), r.headers.get('Cache-Control')];
      expect(lu, a).toEqual(
        enPanne ? [503, null, 'no-store'] : [307, `${vers}?depuis=qr`, 'no-store'],
      );
      expect(await r.text(), a).not.toMatch(/\[Exemple\]|exemple-ecole/);
    }
  };
  for (const a of [
    ...['dolisie', 'hinda', 'brazzaville', 'pointe-noire/tie-tie/quartier-exemple'],
    ...['pointe-noire/secteur-123456', 'pointe-noire/secteur-123456/photos'],
    ...['congo/pointe-noire/secteur-123456', 'pointe-noire/bloc-654321'],
  ])
    expect(adresses, a).toContain(`/ecoles/${a}/`);
  for (const propre of ['?niveau=S', '?rythme=soir', 'brazzaville/'])
    expect([c0, c1].map((c) => page(c, '/').includes(`"/ecoles/${propre}"`))).toEqual([
      true,
      false,
    ]);
  const etags = new Map<string, string>();
  let anciens: (string | null)[] = [];
  for (const [etat, ecoles, racine] of [
    ['départ', ECOLES, c0],
    ['après', APRES, c1],
    ['rétabli', ECOLES, c0],
  ] as const) {
    publiees = [...ecoles];
    const ecarts: string[] = [];
    for (const a of adresses) {
      const construite = existsSync(join(racine, a, 'index.html'));
      const r = await demander(a);
      const html = await r.text();
      if (r.status !== (construite ? 200 : 404)) ecarts.push(`${a} : ${r.status}`);
      else if (construite && normale(html) !== normale(page(racine, a)))
        ecarts.push(`${a} : corps`);
      // Les autres écritures et l'ancienne copie disent la même chose, dès le premier saut.
      const alias = await demander(`${a.slice(0, -1) || '/index'}?v=2`);
      const vers = construite ? [307, `${a}?v=2`] : [404, null];
      if (JSON.stringify([alias.status, alias.headers.get('Location')]) !== JSON.stringify(vers))
        ecarts.push(`${a} sans barre : ${alias.status} ${alias.headers.get('Location')}`);
      const ancien = etags.get(a);
      if (etat === 'après' && ancien && construite) {
        const c = await demander(a, { headers: { 'If-None-Match': ancien } });
        const meme = existsSync(join(c0, a, 'index.html')) && page(c0, a) === page(c1, a);
        if (c.status !== (meme ? 304 : 200)) ecarts.push(`${a} : ancienne copie ${c.status}`);
      }
      if (etat === 'départ' && r.headers.get('ETag')) etags.set(a, r.headers.get('ETag')!);
    }
    expect(ecarts, etat).toEqual([]);
    await renvoiConstruit();
    anciens = await indexComme(racine, anciens);
  }

  coupee = true;
  INDEX.forEach((a, i) => etags.set(a, anciens[i]!));
  for (const a of [
    ...[...adresses, '/ecoles/pointe-noire/tie-tie', '/ecoles/pointe-noire.html'],
    ...INDEX,
  ])
    for (const init of [
      {},
      { method: 'HEAD' },
      { headers: { 'If-None-Match': etags.get(a) ?? '""' } },
    ]) {
      const r = await demander(a, init);
      const lu = [r.status, r.headers.get('Cache-Control'), r.headers.get('ETag')];
      expect(lu, a).toEqual([503, 'no-store', null]);
      expect(await r.text(), a).not.toMatch(/\[Exemple\]/);
    }
  await renvoiConstruit(true);
  coupee = false;
});

it('une ville prend pour nom le numéro d’une école : ni la visite, ni une construction propre n’y mènent ; le lien court reste à l’école', async () => {
  // La 22e école est à Brazzaville ; c'est Pointe-Noire qui prend son numéro.
  renommees = { pnv: '300022' };
  publiees = ECOLES;
  const c2 = await construire('c2', true);
  const fichiers = readdirSync(c2, { recursive: true, encoding: 'utf8' });
  // Dans le lien lui-même : ce que la ville contient garde son adresse, `/ecoles/300022/tie-tie/`.
  const ambigu =
    /(?:href="|url=|<loc>https:\/\/ntanova\.com|\]\(https:\/\/ntanova\.com)\/ecoles\/300022\/["<?#)]/;
  const citent = fichiers.filter(
    (f) => /\.(?:html|xml|txt)$/.test(f) && ambigu.test(readFileSync(join(c2, f), 'utf8')),
  );
  // Seule la fiche de l'école montre son propre lien court.
  expect(citent).toEqual(['ecoles/exemple-ecole-numero-22-300022/index.html']);
  expect(page(c2, '/ecoles/300022/')).toContain('url=/ecoles/exemple-ecole-numero-22-300022/"');
  expect(page(c2, '/ecoles/300022/tie-tie/')).toContain('École numéro 1<');

  // La visite, sur la construction d'avant : les mêmes pages, octet pour octet aux scripts près.
  const lieux = sansNumero(c2).filter((a) => !/\/exemple-/.test(a));
  expect(lieux).toContain('/ecoles/congo/pointe-noire/300022/');
  const suivis = new Map<string, string>();
  for (const a of ['/ecoles/', ...COMPTEURS, '/ecoles/300022/tie-tie/', ...lieux]) {
    const r = await demander(a);
    const html = await r.text();
    expect([r.status, normale(html)], a).toEqual([200, normale(page(c2, a))]);
    for (const [, lien] of html.matchAll(/(?:href="|url=)(\/ecoles\/[^"?#]*)/g))
      suivis.set(lien!, a);
  }
  await indexComme(c2);
  for (const [lien, depuis] of suivis) {
    expect(lien, depuis).not.toBe('/ecoles/300022/');
    if (!/-\d{6}\/$/.test(lien))
      expect((await demander(lien)).status, `${depuis} : ${lien}`).toBe(200);
  }
  // L'ancienne page de la ville ne sort plus ; le lien imprimé de l'école mène à l'école.
  expect((await demander('/ecoles/pointe-noire/')).status).toBe(404);
  expect(await (await demander('/ecoles/300022/')).text()).toContain(
    '/ecoles/exemple-ecole-numero-22-300022/',
  );

  renommees = {};
  expect(normale(await (await demander('/ecoles/pointe-noire/')).text())).toBe(
    normale(page(c0, '/ecoles/pointe-noire/')),
  );
});

it('une ville homonyme créée depuis la construction : leur adresse n’est plus à aucune, quelles que soient les écoles publiées', async () => {
  const DOLISIE = '/ecoles/dolisie/';
  const AU_NIARI = '/ecoles/congo/niari/dolisie/';
  const etag = (await demander(DOLISIE)).headers.get('ETag')!;
  expect((await demander(DOLISIE, { headers: { 'If-None-Match': etag } })).status).toBe(304);
  creees = [['d2', 'ko', 2, 'city', 'Dolisie', 'dolisie', false]];
  // La 23e école, seule de Dolisie au Niari, est encore la seule publiée des deux.
  const c3 = await construire('c3', true);
  expect(existsSync(join(c3, DOLISIE))).toBe(false);
  expect(page(c3, AU_NIARI)).toContain('url=/ecoles/"');
  const citent = readdirSync(c3, { recursive: true, encoding: 'utf8' }).filter(
    (f) => /\.(?:html|xml|txt)$/.test(f) && readFileSync(join(c3, f), 'utf8').includes(DOLISIE),
  );
  expect(citent.filter((f) => !f.startsWith('ecoles/congo/'))).toEqual([]);
  for (const a of [
    ...['/ecoles/', ...COMPTEURS],
    ...sansNumero(c3).filter((x) => !/\/exemple-/.test(x)),
  ]) {
    const r = await demander(a);
    expect([r.status, normale(await r.text())], a).toEqual([200, normale(page(c3, a))]);
  }
  await indexComme(c3);
  const neutre = async (etat: string) => {
    for (const method of ['GET', 'HEAD'])
      for (const headers of [{}, { 'If-None-Match': etag }] as Record<string, string>[]) {
        const r = await demander(DOLISIE, { method, headers });
        expect([r.status, /École numéro/.test(await r.text())], etat).toEqual([404, false]);
      }
    expect(await (await demander()).text(), etat).not.toContain(`"${DOLISIE}"`);
  };
  await neutre('la première seule');
  const ailleurs = { ...TOUTES[24]!, division_id: 'd2', ...noms('d2') };
  publiees = [...ECOLES, ailleurs];
  await neutre('les deux');
  publiees = [...ECOLES.filter((e) => e.division_id !== 'do'), ailleurs];
  await neutre('la seconde seule');
  expect((await demander(AU_NIARI)).status).toBe(404);
  expect(await (await demander('/ecoles/congo/kouilou/dolisie/')).text()).toContain(
    'url=/ecoles/"',
  );
  coupee = true;
  expect((await demander(DOLISIE, { headers: { 'If-None-Match': etag } })).status).toBe(503);
  coupee = false;
  publiees = ECOLES;
  await neutre('retour');
  creees = [];
  expect((await demander(DOLISIE, { headers: { 'If-None-Match': etag } })).status).toBe(304);
});
