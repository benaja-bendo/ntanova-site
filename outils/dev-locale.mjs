// `pnpm dev:locale` : le site en développement sur la pile Supabase LOCALE (`pnpm base:demarrer`), quoi que dise le `.env`
// (lot 0, ticket 248). L'adresse et la clé publiable viennent de `supabase status`, jamais de la base en ligne.
import { execFileSync, spawn } from 'node:child_process';

const etat = JSON.parse(
  execFileSync('pnpm', ['exec', 'supabase', 'status', '-o', 'json'], {
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'ignore'],
  }),
);
if (new URL(etat.API_URL).hostname !== '127.0.0.1') throw new Error('Pile locale seulement.');
const enfant = spawn('pnpm', ['exec', 'astro', 'dev', ...process.argv.slice(2)], {
  stdio: 'inherit',
  env: {
    ...process.env,
    PUBLIC_ADAPTATEUR: 'supabase',
    PUBLIC_SUPABASE_URL: etat.API_URL,
    PUBLIC_SUPABASE_PUBLISHABLE_KEY: etat.PUBLISHABLE_KEY,
    NTANOVA_DEV_EN_LIGNE: '',
  },
});
enfant.on('exit', (code) => process.exit(code ?? 1));
