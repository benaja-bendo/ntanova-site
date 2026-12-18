# NTanova · cadre du serveur Laravel

- NTanova est l'annuaire public des écoles de la République du Congo (Congo-Brazzaville). Ce serveur remplace peu à peu le site Astro du dépôt (`src/`), qui reste en service pendant la migration et ne dépend pas de PHP.
- Tout en français : classes métier, méthodes, variables, vues, tests, commits. Les pièces de Laravel gardent leur suffixe anglais : `EcoleController`, `FicheResource`, `ProposerHorairesRequest`, `FichePolicy`, `AdressesServiceProvider`.
- Rangement :
  - `app/Metier/<Domaine>/` : règles, objets lus (`final readonly`), enums avec `libelle()`, interfaces des sources. Aucune dépendance à Laravel, à HTTP ou à un fournisseur (test d'architecture).
  - `app/Infrastructure/<Source>/` : ce qui implémente les interfaces du métier (`Fictif/`, plus tard `Supabase/`). Liaison dans `AppServiceProvider`.
  - `app/Http/Controllers/Web/` (Blade) et `app/Http/Controllers/Api/V1/` (JSON) : contrôleurs minces, actions standard (`index`, `show`…) ou `__invoke` pour une action seule.
  - `app/Http/Resources/` : champs JSON choisis un à un ; le contrat est dans `contrats/http/` à la racine du dépôt.
  - `app/Routing/` : la forme des adresses.
  - `routes/console.php` : commandes Artisan et tâches planifiées.
  - `resources/js/` : le TypeScript du navigateur (`tsconfig.json` strict), une entrée Vite par page qui en a besoin.
- Classes `final`, sauf une base à étendre ; `declare(strict_types=1)` est posé par Pint.
- Un fichier, une responsabilité : découper dès qu'une classe ou une vue mélange deux sujets. Pas d'abstraction sans deuxième usage.
- Laravel ne possède pas le schéma : `supabase/migrations/` reste la seule histoire de la base. Aucune migration Laravel, aucun `migrate:fresh`, aucune écriture vers une base distante. Un nouvel accès aux données se décide avec le fondateur avant d'être codé.
- Les comptes restent chez Supabase Auth pendant la coexistence, et l'accès d'une personne à une école passe par les mandats existants (`school_memberships`, invitations nominatives vérifiées par NTanova). Ni modèle `User`, ni Fortify, ni « Teams » de kit de démarrage, ni table de comptes Laravel sans décision du fondateur.
