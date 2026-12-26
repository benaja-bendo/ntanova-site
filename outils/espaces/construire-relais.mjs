import { join } from 'node:path';
import { readFileSync, readdirSync } from 'node:fs';
import { executer, racine, relaisPublic, systeme, instance } from './environnement.mjs';

const cwd = join(racine, 'apps/relais');
if (instance !== 'atelier' || relaisPublic !== join(cwd, 'dist-laravel'))
  throw new Error('Construction réservée à l’atelier local.');
const version = executer('git', ['rev-parse', '--short', 'HEAD'], { cwd: racine }).trim();
executer('pnpm', ['build', '--outDir', 'dist-laravel'], {
  cwd,
  env: {
    ...systeme,
    VITE_API_DRIVER: 'laravel',
    // Les écoles de l'atelier sont inventées : l'application le dit.
    VITE_DEMONSTRATION: '1',
    VITE_GUIDE_URL: '/#/aide',
    VITE_BASE: '/',
    GITHUB_SHA: version,
  },
  stdio: 'inherit',
});
const fichiers = readdirSync(join(relaisPublic, 'assets'));
if (
  fichiers.some((n) => /^(?:faux|supabase)[.-]/.test(n)) ||
  fichiers
    .filter((n) => n.endsWith('.js'))
    .some((n) =>
      /supabase\.co|auth\/v1\/token|signInWithIdToken|[\w-]+\.supabase\.in|api\.exemple\.test/.test(
        readFileSync(join(relaisPublic, 'assets', n), 'utf8'),
      ),
    )
) {
  throw new Error('Un autre pilote ou un service distant a été trouvé dans le paquet relais.');
}
console.log('Relais ' + version + ' prêt sur son propre hôte.');
