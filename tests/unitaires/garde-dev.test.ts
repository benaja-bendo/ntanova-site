// Le serveur de développement ne vise jamais la base en ligne par défaut (lot 0, ticket 248) : essai et production la
// partagent, et une écriture d'essai y serait réelle.
import { afterEach, describe, expect, it, vi } from 'vitest';
import gardeDev, { cibleDuDev } from '../../outils/garde-dev.mjs';

const EN_LIGNE = 'https://rtwghmbupzuhptqywezr.supabase.co';

describe('cibleDuDev', () => {
  it('accepte le faux serveur, même avec une ancienne adresse en ligne dans le .env', () => {
    expect(cibleDuDev({ adaptateur: 'faux', url: EN_LIGNE }).ok).toBe(true);
  });

  it('accepte la pile locale', () => {
    expect(cibleDuDev({ adaptateur: 'supabase', url: 'http://127.0.0.1:54321' }).ok).toBe(true);
    expect(cibleDuDev({ adaptateur: 'supabase', url: 'http://localhost:54321' }).ok).toBe(true);
  });

  it('refuse la base en ligne, adaptateur dit ou par défaut', () => {
    expect(cibleDuDev({ adaptateur: 'supabase', url: EN_LIGNE }).ok).toBe(false);
    expect(cibleDuDev({ url: EN_LIGNE }).ok).toBe(false);
  });

  it('refuse une adresse absente, illisible ou qui ne fait que ressembler à la pile locale', () => {
    expect(cibleDuDev({ adaptateur: 'supabase' }).ok).toBe(false);
    expect(cibleDuDev({ adaptateur: 'supabase', url: 'pas une adresse' }).ok).toBe(false);
    expect(cibleDuDev({ adaptateur: 'supabase', url: 'https://127.0.0.1.exemple.com' }).ok).toBe(
      false,
    );
  });

  it('ne vise la base en ligne que sur demande écrite', () => {
    expect(cibleDuDev({ adaptateur: 'supabase', url: EN_LIGNE, enLigne: 'oui' }).ok).toBe(true);
    expect(cibleDuDev({ adaptateur: 'supabase', url: EN_LIGNE, enLigne: '1' }).ok).toBe(false);
  });
});

describe('la garde branchée dans astro.config', () => {
  afterEach(() => vi.unstubAllEnvs());
  // Le crochet lit l'environnement comme Astro (le `.env` du clone, puis l'environnement, qui l'emporte).
  const demarrer = (command: 'dev' | 'build') => {
    const crochet = gardeDev().hooks['astro:config:setup'] as (o: unknown) => void;
    crochet({ command, logger: { info: () => undefined } });
  };

  it('arrête `astro dev` sur la base en ligne, laisse passer la construction', () => {
    vi.stubEnv('PUBLIC_ADAPTATEUR', 'supabase');
    vi.stubEnv('PUBLIC_SUPABASE_URL', EN_LIGNE);
    vi.stubEnv('NTANOVA_DEV_EN_LIGNE', '');
    expect(() => demarrer('dev')).toThrow(/astro dev refusé/);
    expect(() => demarrer('build')).not.toThrow();
  });

  it('laisse démarrer `pnpm dev`, qui impose le faux serveur', () => {
    vi.stubEnv('PUBLIC_ADAPTATEUR', 'faux');
    vi.stubEnv('PUBLIC_SUPABASE_URL', EN_LIGNE);
    expect(() => demarrer('dev')).not.toThrow();
  });
});
