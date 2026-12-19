import js from '@eslint/js';
import globals from 'globals';
import reactHooks from 'eslint-plugin-react-hooks';
import tseslint from 'typescript-eslint';

/** Interdit à `dossier` d'importer ce que `interdits` désigne (frontières d'architecture). */
const frontiere = (dossier, interdits) => ({
  files: [`src/${dossier}/**`],
  rules: { 'no-restricted-imports': ['error', { patterns: interdits }] },
});

const SUPABASE = { group: ['@supabase/*'], message: 'Seul src/api/supabase/ connaît Supabase.' };
const API_CONCRETE = {
  group: ['@/api/supabase/*', '@/api/faux/*', '@/api/laravel/*'],
  message: 'Passer par `@/api` (le contrat) : le pilote se choisit dans src/api/index.ts.',
};
const REACT = {
  group: ['react', 'react-dom', 'react-router', 'zustand'],
  message: 'Le domaine reste du TypeScript pur.',
};

export default tseslint.config(
  {
    ignores: [
      'dist/',
      'dist-laravel/',
      'dev-dist/',
      'node_modules/',
      'playwright-report/',
      'test-results/',
    ],
  },
  js.configs.recommended,
  tseslint.configs.recommended,
  {
    files: ['**/*.{ts,tsx}'],
    languageOptions: { globals: globals.browser },
    plugins: { 'react-hooks': reactHooks },
    rules: {
      ...reactHooks.configs.recommended.rules,
      '@typescript-eslint/consistent-type-imports': 'error',
      '@typescript-eslint/no-unused-vars': ['error', { argsIgnorePattern: '^_' }],
    },
  },
  // Frontières : le domaine ne dépend de rien ; seuls les pilotes de src/api/ parlent à Supabase ; l'interface ne
  // touche que le contrat de l'API.
  frontiere('domain', [
    SUPABASE,
    REACT,
    {
      group: ['@/api/*', '@/features/*', '@/components/*', '@/stores/*'],
      message: 'Le domaine ne dépend de rien.',
    },
  ]),
  frontiere('features', [SUPABASE, API_CONCRETE]),
  frontiere('components', [SUPABASE, API_CONCRETE]),
  frontiere('stores', [SUPABASE, API_CONCRETE]),
  frontiere('services', [SUPABASE, API_CONCRETE]),
  frontiere('hooks', [SUPABASE, API_CONCRETE]),
  frontiere('db', [SUPABASE, API_CONCRETE]),
  {
    files: ['tests/**', '*.config.ts', '*.config.js'],
    languageOptions: { globals: { ...globals.node, ...globals.browser } },
  },
);
