// La politique de sécurité du contenu (lot 0, volet 3, ticket 248) : ce que `outils/csp.mjs` écrit dans `_headers`.
// L'en-tête réellement reçu et l'absence de violation se vérifient dans le navigateur (`tests/parcours/csp.spec.ts`,
// `outils/recette/exercice-mfa.mjs`).
import { mkdtempSync, readFileSync, rmSync, writeFileSync, mkdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createHash } from 'node:crypto';
import { afterAll, afterEach, describe, expect, it } from 'vitest';
import { createRequire } from 'node:module';
import { pathToFileURL } from 'node:url';
import {
  MARQUE_CSP,
  pluginAdresseResolue,
  empreintesDesScripts,
  origineDeLaBase,
  poserCsp,
  politiqueCsp,
} from '../../outils/csp.mjs';

const dossier = mkdtempSync(join(tmpdir(), 'ntanova-csp-'));
afterAll(() => rmSync(dossier, { recursive: true, force: true }));
const empreinte = (s: string) => createHash('sha256').update(s, 'utf8').digest('base64');

describe('la politique', () => {
  it('ferme les scripts en ligne non listés, l’évaluation, les objets et les cadres autour du site', () => {
    const p = politiqueCsp({ base: 'https://projet.supabase.co', empreintes: ['abc='] });
    const script = /script-src ([^;]*)/.exec(p)?.[1] ?? '';
    expect(script.split(' ')).toEqual([
      "'self'",
      "'sha256-abc='",
      'https://accounts.google.com/gsi/client',
    ]);
    expect(p).not.toContain('unsafe-eval');
    expect(p).toContain("object-src 'none'");
    expect(p).toContain("frame-ancestors 'none'");
    expect(p).toContain("connect-src 'self' https://projet.supabase.co");
    expect(p).toContain('upgrade-insecure-requests');
  });
  it('une base locale de recette en http : listée, sans mise à niveau forcée ; une base distante en http : refusée', () => {
    const p = politiqueCsp({ base: origineDeLaBase('http://127.0.0.1:56421'), empreintes: [] });
    expect(p).toContain("connect-src 'self' http://127.0.0.1:56421");
    expect(p).not.toContain('upgrade-insecure-requests');
    expect(() => origineDeLaBase('http://base.exemple')).toThrow(/https/);
    expect(origineDeLaBase('')).toBeNull();
  });
});

describe('les scripts en ligne et `_headers`', () => {
  it('liste l’empreinte de chaque script exécutable écrit dans une page, pas les données ni les fichiers', () => {
    mkdirSync(join(dossier, 'a'), { recursive: true });
    writeFileSync(
      join(dossier, 'a', 'index.html'),
      '<script>un()</script><script type="module">deux()</script><script type="application/ld+json">{}</script><script src="/x.js"></script>',
    );
    writeFileSync(join(dossier, 'index.html'), '<script>un()</script>');
    expect(empreintesDesScripts(dossier)).toEqual([empreinte('deux()'), empreinte('un()')].sort());
  });
  it('remplace la marque de `public/_headers`, et refuse de construire sans elle', () => {
    const publics = readFileSync(join(process.cwd(), 'public', '_headers'), 'utf8');
    expect(publics).toContain(MARQUE_CSP);
    writeFileSync(join(dossier, '_headers'), publics);
    const p = poserCsp(dossier, 'https://projet.supabase.co');
    const posee = readFileSync(join(dossier, '_headers'), 'utf8');
    expect(posee).not.toContain(MARQUE_CSP);
    expect(posee).toContain(`/*\n  X-Content-Type-Options`);
    expect(posee).toContain(`  Content-Security-Policy: ${p}`);
    expect(() => poserCsp(dossier, null)).toThrow(/marque/);
  });
});

describe('l’adresse de la base, telle que Vite la résout pour la construction', () => {
  const projet = mkdtempSync(join(tmpdir(), 'ntanova-csp-env-'));
  afterAll(() => rmSync(projet, { recursive: true, force: true }));
  afterEach(() => delete process.env.PUBLIC_SUPABASE_URL);
  writeFileSync(join(projet, '.env'), 'PUBLIC_SUPABASE_URL=https://commune.supabase.co\n');
  writeFileSync(
    join(projet, '.env.production'),
    'PUBLIC_SUPABASE_URL=https://production.supabase.co\n',
  );
  writeFileSync(join(projet, '.env.recette'), 'PUBLIC_SUPABASE_URL=http://127.0.0.1:56421\n');
  // Le Vite d'Astro lui-même (pas une dépendance directe du site), réglé comme Astro : `envPrefix` PUBLIC_, le mode de la
  // commande, la racine du projet.
  const viteDAstro = createRequire(
    createRequire(import.meta.url).resolve('astro/package.json'),
  ).resolve('vite');
  // Astro passe toujours un mode à Vite : `production` pour `astro build`, sinon celui de `--mode`.
  type Resolu = { mode: string; adresse: string | null };
  type ResoudreConfig = (config: Record<string, unknown>, commande: 'build') => Promise<unknown>;
  const resoudre = async (mode = 'production'): Promise<Resolu | null> => {
    const { resolveConfig } = (await import(pathToFileURL(viteDAstro).href)) as {
      resolveConfig: ResoudreConfig;
    };
    const recu: { valeur: Resolu | null } = { valeur: null };
    await resolveConfig(
      {
        root: projet,
        configFile: false,
        envPrefix: 'PUBLIC_',
        logLevel: 'silent',
        mode,
        plugins: [pluginAdresseResolue((r: Resolu) => (recu.valeur = r))],
      },
      'build',
    );
    return recu.valeur;
  };

  it('mode standard (production) : `.env.production` passe avant `.env`', async () => {
    expect(await resoudre()).toEqual({
      mode: 'production',
      adresse: 'https://production.supabase.co',
    });
  });
  it('mode personnalisé (`--mode recette`) : `.env.recette`, que l’ancienne lecture à la main ignorait', async () => {
    expect(await resoudre('recette')).toEqual({
      mode: 'recette',
      adresse: 'http://127.0.0.1:56421',
    });
  });
  it('l’environnement de la commande passe avant les fichiers, dans tous les modes', async () => {
    process.env.PUBLIC_SUPABASE_URL = 'https://ci.supabase.co';
    expect((await resoudre('recette'))?.adresse).toBe('https://ci.supabase.co');
  });
});
