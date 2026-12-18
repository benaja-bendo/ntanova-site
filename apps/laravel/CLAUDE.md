# apps/laravel · le serveur Laravel de NTanova

Lire aussi le `CLAUDE.md` de la racine du dépôt (règles du site, Git, budget) et `docs/migration-laravel.md` (commandes, ordre de la migration).

Les consignes ci-dessous sont produites par Laravel Boost à partir de `.ai/guidelines/` et des versions installées. Modifier `.ai/guidelines/ntanova/`, puis lancer `php artisan boost:update` ; ne jamais retoucher le bloc généré à la main.

===

<laravel-boost-guidelines>
=== .ai/ntanova/00-cadre rules ===

# NTanova · cadre du serveur Laravel

- NTanova est l'annuaire public des écoles de la République du Congo (Congo-Brazzaville). Ce serveur remplace peu à peu le site Astro du dépôt (`src/`), qui reste en service pendant la migration et ne dépend pas de PHP.
- Tout en français : classes métier, méthodes, variables, vues, tests, commits. Les pièces de Laravel gardent leur suffixe anglais : `EcoleController`, `FicheResource`, `ProposerHorairesRequest`, `FichePolicy`, `AdressesServiceProvider`.
- Une seule application Laravel, découpée par domaine : `Annuaire` (fiches publiées, lieux, recherche), `Collecte` (relevés des relais, propositions des écoles), `Acces` (personnes, mandats, invitations), `Publication` (relecture, publication, retrait). Le dossier d'un domaine naît avec sa première classe : jamais de dossier vide ni de couche générique préparée d'avance.
- Rangement :
  - `app/Metier/<Domaine>/` : règles, objets lus (`final readonly`), enums avec `libelle()`, interfaces des sources. Aucune dépendance à Laravel (classes, façades ou fonctions comme `config()`, `now()`, `abort()`), à HTTP, à l'infrastructure ou à un fournisseur (Supabase, PDO, Guzzle) : le test d'architecture le vérifie.
  - `app/Infrastructure/<Source>/` : ce qui implémente les interfaces du métier (`Fictif/`, `Postgres/` avec ses modèles Eloquent en lecture seule, `Supabase/` pour les fonctions de la base appelées au nom de la personne). Seul endroit où vivent les requêtes (Eloquent, `DB::table`, client HTTP vers une source). Liaison dans `AppServiceProvider`.
  - `app/Actions/<Domaine>/` : une opération qui écrit, nommée par un verbe (`ProposerHoraires`), avec une méthode `handle()`. Elle ouvre la transaction (`DB::transaction`) et enchaîne les interfaces du métier, sans requête écrite à la main. Quand l'écriture passe par une fonction de la base (voir plus bas), cette fonction est la transaction : l'Action en appelle une seule par opération, sans `DB::transaction` autour. Une lecture simple n'en a pas besoin : le contrôleur appelle l'interface.
  - `app/Http/Controllers/Web/` (Blade) et `app/Http/Controllers/Api/V1/` (JSON) : contrôleurs minces qui délèguent, actions standard (`index`, `show`…) ou `__invoke` pour une action seule. Aucune requête, aucune transaction.
  - `app/Http/Requests/` : la validation d'une écriture (`ProposerHorairesRequest`, `rules()`), jamais dans le contrôleur.
  - `app/Policies/` : l'autorisation (`FichePolicy`), qui s'appuie sur les mandats lus par une interface du métier. Le contrôleur l'appelle (`Gate`, `can`), il ne teste pas lui-même un droit.
  - `app/Services/` : seulement une capacité partagée par plusieurs domaines (préparer une image, par exemple), jamais l'enveloppe d'une seule Action ou d'une seule interface.
  - `app/Http/Resources/` : champs JSON choisis un à un ; le contrat est dans `contrats/http/` à la racine du dépôt.
  - `app/Routing/` : la forme des adresses.
  - `routes/console.php` : commandes Artisan et tâches planifiées.
  - `resources/js/` : le TypeScript du navigateur (`tsconfig.json` strict), une entrée Vite par page qui en a besoin.
- Classes `final`, sauf une base à étendre ; `declare(strict_types=1)` est posé par Pint.
- Un fichier, une responsabilité : découper dès qu'une classe ou une vue mélange deux sujets. Pas d'abstraction sans deuxième usage.
- Laravel ne possède pas le schéma : `supabase/migrations/` reste la seule histoire de la base. Aucune migration Laravel, aucun `migrate:fresh`, aucune écriture vers une base distante. Une migration nécessaire s'écrit dans `supabase/migrations/`, par le circuit du dépôt.
- Accès aux données (autorisation du fondateur du 18/12/2026 pour les lots 09 à 13, **en local seulement**, sur la pile éphémère et ses données fictives) : Laravel peut lire et écrire cette base pour ces lots. Hors de la pile locale, rien ne change : aucune base partagée, aucun compte réel.
- **Décision du 18/12/2026 après le lot 10 bis.** Laravel authentifie les comptes, Google via Socialite, codes TOTP via Google2FA. Le pilote autonome se restaure dans PostgreSQL avec PostGIS sur 127.0.0.1:56622, sans service Supabase. Lire `docs/migration-laravel.md` à la racine du site. Les scripts SQL de recette dans `outils/recette/` adaptent uniquement la copie fictive. Aucune base distante ou identité réelle.
- Le parcours historique (Astro et comparaison des lots 09 et 10) garde Supabase Auth et la Data API avec son propre jeton. Pour Laravel, garder le garde `web`, pilote `ntanova`, fournisseur `ComptesLaravel`. La session opaque reste côté serveur dans la session Laravel chiffrée derrière un cookie HttpOnly. Ne jamais la transmettre à la Data API. La base retrouve l’UUID et le niveau du second facteur depuis la session vivante. Ne jamais poser un UUID, un rôle ni un niveau depuis le navigateur ou un contrôleur. Toute écriture métier doit réutiliser les contrôles de la fonction SQL et le journal dans la même transaction.
- Protéger une page par le middleware `auth`, jamais par un middleware maison ; un contrôleur demande `Identite` ou `$request->user()`. Le garde vérifie que la session vit encore une seule fois par requête (une vérification locale du jeton ne voit ni déconnexion ni compte supprimé), et ne garde rien d'une requête à l'autre. Les routes à session sont bloquantes (`->block()`) : un renouvellement à la fois par session. Une panne d'Auth rend une page 503 sans fermer la session. `ExigerDeuxFacteurs` protège une page qui demande `aal2`. Aucun rôle ne se déduit du jeton ni de `user_metadata` ; une Policy reçoit `PersonneConnectee` et lit les droits par une interface du métier, jamais par HTTP.
- Conserver les UUID des comptes et les mandats par école et site (`school_memberships`, invitations nominatives). Une adresse commune ne suffit jamais à fusionner deux comptes. Un changement de fournisseur impose une reconnexion. Sur PostgreSQL autonome, réserver la récupération à Mailpit et aux comptes fictifs. Appliquer CompteVerifie après auth aux écrans et opérations privés, hors défi et déconnexion. Une session peut encore attendre le second facteur. Ne pas installer de nouveau package ni de second système de comptes sans décision.

=== .ai/ntanova/10-pages-publiques rules ===

# NTanova · pages publiques en Blade

- Porter une page Astro, ne pas la réinventer. Un composant `src/ui/Xxx.astro` devient `resources/views/components/xxx.blade.php` (même nom en kebab-case, même sous-dossier) ; une feuille `src/ui/xxx.css` devient `resources/css/xxx.css`, importée dans `resources/css/app.css`. Garder textes, classes CSS et ordre des blocs ; signaler tout écart.
- Une page : `resources/views/<rubrique>/<action>.blade.php`, dans le gabarit `<x-layouts.public>`.
- Routes dans `routes/public.php` (groupe `public` : ni session ni cookie, pour qu'une page puisse être mise en cache). Chaque route a un nom. Un formulaire ira dans `routes/web.php`.
- Adresses : toujours `route()`, liens internes relatifs (`route('ecoles.show', [...], false)`). Les pages du groupe `public` finissent par `/` (`App\Routing\BarreFinale`) ; ne jamais écrire une adresse à la main. Les routes avec session, l'API et les fichiers gardent l'adresse de Laravel, sans barre : un lien signé (vérification d'adresse, invitation) vise une route de `routes/web.php`.
- Aucune lecture de données, aucun appel à une source et aucune règle métier dans une vue : le contrôleur prépare, l'enum donne le libellé, la vue assemble.
- Aucun script écrit dans la page. Un script s'écrit en TypeScript dans `resources/js/`, devient une entrée de `vite.config.ts` et ne se charge (`@vite`) que sur la page qui en a besoin. Pas de Tailwind sur les pages publiques : les feuilles du site et les jetons (`@ui-astro/jetons.css`), aucune couleur en dur.
- Le poids des pages compte (réseau mobile au Congo) : aucune dépendance JS ou CSS de plus sans accord.
- Jamais de donnée personnelle dans une page : seulement ce que la projection publique expose.

=== .ai/ntanova/20-verifier rules ===

# NTanova · vérifier

- À la racine du dépôt : `pnpm test:laravel` (TypeScript strict, puis `composer test` : Pint, Larastan niveau 9, Pest avec les tests d'architecture). Dans `apps/laravel`, `composer format` corrige le style.
- À la racine du dépôt : `pnpm test:laravel:parcours` compare les pages Laravel à la construction Astro (Playwright, sans JavaScript, 360 px de large).
- Tests Pest : `tests/Unit` pour une règle, `tests/Feature/Web` et `tests/Feature/Api` pour une route. Chercher la couverture existante avant d'ajouter un test ; un bug corrigé arrive avec un test qui échoue sans le correctif.
- Dans un test, l'adresse écrite est celle qui est demandée (`Tests\TestCase::prepareUrlForRequest`) : demander `/ecoles/`, pas `/ecoles`.
- Aucun appel réseau réel en test (`Http::preventStrayRequests`). Ne jamais affaiblir Larastan ni les tests d'architecture (`@phpstan-ignore`, base de référence, `ignoring`) sans l'accord du fondateur.
- Les fichiers CSS et JS se construisent avec pnpm, jamais npm : le verrou est à la racine du dépôt, que Boost ne voit pas. Là où ses consignes génériques disent `npm run build`, lancer `pnpm --filter @ntanova/laravel build`. `composer dev` (ou `pnpm dev:laravel` à la racine) lance Vite et le serveur sur le port 8010 ; `php artisan dev` est bloqué, il lancerait npm.

=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.5. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php artisan make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>
