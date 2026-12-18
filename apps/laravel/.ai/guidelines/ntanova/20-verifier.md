# NTanova · vérifier

- À la racine du dépôt : `pnpm test:laravel` (TypeScript strict, puis `composer test` : Pint, Larastan niveau 9, Pest avec les tests d'architecture). Dans `apps/laravel`, `composer format` corrige le style.
- À la racine du dépôt : `pnpm test:laravel:parcours` compare les pages Laravel à la construction Astro (Playwright, sans JavaScript, 360 px de large).
- Tests Pest : `tests/Unit` pour une règle, `tests/Feature/Web` et `tests/Feature/Api` pour une route. Chercher la couverture existante avant d'ajouter un test ; un bug corrigé arrive avec un test qui échoue sans le correctif.
- Dans un test, l'adresse écrite est celle qui est demandée (`Tests\TestCase::prepareUrlForRequest`) : demander `/ecoles/`, pas `/ecoles`.
- Aucun appel réseau réel en test (`Http::preventStrayRequests`). Ne jamais affaiblir Larastan ni les tests d'architecture (`@phpstan-ignore`, base de référence, `ignoring`) sans l'accord du fondateur.
- Les fichiers CSS et JS se construisent avec pnpm, jamais npm : le verrou est à la racine du dépôt, que Boost ne voit pas. Là où ses consignes génériques disent `npm run build`, lancer `pnpm --filter @ntanova/laravel build`. `composer dev` (ou `pnpm dev:laravel` à la racine) lance Vite et le serveur sur le port 8010 ; `php artisan dev` est bloqué, il lancerait npm.
