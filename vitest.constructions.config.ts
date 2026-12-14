import { defineConfig } from 'vitest/config';

// Des constructions entières, à la main (`pnpm test:constructions`) : voir les deux fichiers de `tests/constructions/`. L'un après
// l'autre : deux constructions ensemble se disputeraient le dossier de travail d'Astro.
export default defineConfig({
  test: {
    include: ['tests/constructions/**/*.test.ts'],
    fileParallelism: false,
    testTimeout: 60_000,
    hookTimeout: 300_000,
  },
});
