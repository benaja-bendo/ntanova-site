# Migration Laravel · guide de travail local

**Branche `migration/laravel`**, partie de `origin/main` en `ab18633`. État constaté le 19 décembre 2026. Aucune fusion, poussée ou livraison sans consigne.

Le site en ligne reste celui d’Astro et de Supabase : la branche ne modifie ni `src/` ni `supabase/`. Elle ajoute :

- `apps/laravel` : un serveur Laravel 13 (PHP 8.5, PostgreSQL 17) avec **ses propres comptes et sa propre base** ; il n’utilise pas Supabase, hormis la commande de reprise qui lit une copie locale de sa base ;
- `apps/relais` : l’espace relais en application React autonome ([son guide](../apps/relais/README.md)).

## Ce que Laravel sert

Toutes les pages sont en HTML, en `noindex`.

- **Public** : la liste (`/` et `/ecoles/`, 24 par page, sans recherche), la fiche `/ecoles/<nom>-<numéro>/` (horaires, rubriques accordées, date de confirmation), le lien court `/ecoles/<numéro>/`, et `/up`. Les liens vers les fiches portent le `/` final ; aucun renvoi n’ajoute la barre à une adresse qui n’en a pas.
- **Comptes** : inscription (`/register`), connexion (`/login`), vérification de l’adresse, mot de passe oublié, Google (éteint par défaut, `GOOGLE_LOGIN_ENABLED`), double vérification et appareil de secours, « Mon compte » (invitations, départ, aide, représentation, signalements, candidature de relais).
- **École** (`/mon-ecole/mandats/…`) : horaires, accords et confirmation de fiche, invitations, équipe, fonctions, promoteur. Dossiers, famille, enseignement et archives sont des essais fictifs, ouverts seulement en local et en test avec `SCOLARITE_FICTIVE` et les `ESSAI_*`.
- **Relais** (`/relais`) : un formulaire HTML (nom sur l’enseigne, type, repère), sans photo, position ni hors ligne.
- **Administration** (`/admin`) : relecture des horaires, publication, accords, signalements, candidatures de relais, directions et promoteurs, représentation, fonctions NTanova, invitations, assistance.

## Ce qu’il ne sert pas encore

- **Aucune route `/api/*`** : le pilote `laravel` d’`apps/relais` ([contrat](../apps/relais/src/api/README.md)) n’a rien à qui parler. L’application utilise Supabase par défaut.
- Les pages publiques d’Astro : accueil, recherche, filtres et carte, villes et lieux, S’orienter, Pour les écoles, Contact, Contribuer, pages de texte, plan du site, `llms.txt`.
- L’administration du catalogue : saisie et correction d’une fiche, fusion, photos, messages reçus, paie.
- La session commune : un compte Laravel est distinct d’un compte Supabase.

## Lancer

À la racine (Node 24, pnpm 10) : `pnpm install`. Puis dans `apps/laravel` (PHP 8.5, Composer 2), avec un PostgreSQL 17 local :

```sh
composer install
[ -f .env ] || { cp .env.example .env && php artisan key:generate; }
# Régler DB_* dans .env : l'exemple est celui de Laravel.
php artisan migrate
php artisan db:seed --class=RoleSeeder
pnpm exec vite build
php artisan serve --port=8010
```

`php artisan role:attribuer <adresse> <fonction>` donne la première fonction à un compte.

Dans `pnpm dev:laravel` (racine), l’étape de construction ne fait rien : son filtre `@ntanova/laravel` ne trouve aucun paquet (`apps/laravel/package.json` n’a pas de nom). La commande passe à `composer dev` (`php artisan dev`, non essayé à cette date).

## Vérifier

| Commande | Ce qu’elle fait réellement |
| --- | --- |
| `pnpm test:laravel` (racine) ou `composer test` | Vide le cache de configuration puis lance toute la suite Pest (unitaires, fonctionnels, concurrence). **Ni Pint, ni PHPStan, ni TypeScript** : depuis la racine, « No projects matched the filters » s’affiche et la commande continue. |
| `vendor/bin/pint --test` (dans `apps/laravel`) | Style. |
| `vendor/bin/phpstan analyse` (dans `apps/laravel`) | Analyse statique **de niveau 5** (`phpstan.neon`) sur `app`, `routes` et `database`, pas sur `tests`. |
| `pnpm --dir apps/relais test` | Tests unitaires du relais. `pnpm --dir apps/relais verif` ajoute format, lint, types et construction. |

La CI (`verif.yml`) ne lance ni Pest, ni PHPStan, ni Pint, ni les tests d’`apps/relais`.

Pour Pest :

- un PostgreSQL avec trois bases : `ntanova_test`, `ntanova_concurrence` et `ntanova_source_test` ;
- migrer d’abord la deuxième : `DB_DATABASE=ntanova_concurrence php artisan migrate --force` ;
- la suite dépasse 128 Mo de mémoire PHP, et `php artisan test` lance un sous-processus : relever la limite par `PHP_INI_SCAN_DIR=<conf.d du système>:<dossier contenant memory_limit=2G>` ;
- l’hôte et les identifiants viennent du `.env`. Pour viser une base jetable, exporter `DB_HOST`, `DB_PORT`, `DB_USERNAME`, `DB_PASSWORD`, `DB_URL=` et `REPRISE_SOURCE_URL=`.

**Restes de l’ancien serveur, à ne pas suivre** : `pnpm test:laravel:parcours` (les specs `*.laravel.ts` attendent `/api/v1` et des pages qui n’existent plus : 9 échecs sur 9, rejouées sans reconstruire Astro), les specs `*.compte-laravel.ts` avec `playwright.laravel-compte.config.ts` (adresses `/connexion` et `/compte`, non rejouées) et les scripts `outils/recette/*laravel*` (non rejoués).

## Hébergement

**PostgreSQL doit garder `lc_messages` en anglais** (par exemple `en_US.UTF-8`). Après un interblocage, Laravel ne rejoue la transaction que s’il lit « deadlock detected » dans le message : le code PostgreSQL `40P01` seul n’est pas reconnu. Avec des messages en français, les gestes prévus pour trois essais (invitations, scolarité) échouent au premier.

## Consignes pour les agents

`apps/laravel/CLAUDE.md` (et `AGENTS.md`) est produit par [Laravel Boost](https://laravel.com/docs/13.x/boost) (`php artisan boost:update`) : consignes de Laravel, Pest et Pint. Les règles NTanova sont dans le [`CLAUDE.md` de la racine](../CLAUDE.md).

## Avant la passation

Chaque case exige une comparaison locale avec l’existant. Au début de chaque étape, examiner les nouveaux commits de `origin/main`. Aucune n’est cochée.

- [ ] **Public.** Fait : liste et fiche minimales. Manquent : toutes les autres pages et la recherche, les médias, l’indexation, puis le contrôle des retraits sur chaque accès, des liens et du poids.
- [ ] **Comptes et administration.** Fait : comptes, double vérification, rôles et les écrans cités plus haut. Manquent : l’administration du catalogue, les messages et la paie, et une décision sur la session commune.
- [ ] **Relais.** Fait : `apps/relais`, avec ses tests unitaires et un faux serveur. Manquent : l’API Laravel ; la reprise de l’application installée sur les téléphones (même origine, adresse et portée `/relais/`, données IndexedDB), alors que Laravel occupe `/relais` avec son formulaire ; l’essai sur un vrai téléphone.
- [ ] **École.** Fait : les écrans cités plus haut. Manquent : la continuité des liens d’invitation d’Astro (`/mon-ecole/#invitation=…`, sans page dans Laravel) et le renvoi des invitations en attente.
- [ ] **Données.** Fait : `php artisan reprise:supabase` (essai à blanc par défaut ; `--help` dit ce qui est repris), éprouvée par des tests sur une source fictive. Elle ne reprend ni le catalogue complet, ni les invitations, ni les seconds facteurs. Manquent : le reste du catalogue et une répétition sur une copie restaurée.
- [ ] **Exploitation.** Manquent : l’hébergement (contrainte ci-dessus), l’envoi des courriels (`MAIL_MAILER=log` dans l’exemple), les tâches planifiées (seul `invitations:expirer` l’est ; `pages:constater` se lance à la main), la sauvegarde et le retour arrière.
- [ ] **Répétition complète.** Une collecte fictive arrive à l’administration, une décision humaine la publie, une famille retrouve la fiche puis constate son retrait ; avec un client ancien, une coupure réseau et un retour de version. Un seul chemin d’écriture par opération.

Le passage à un environnement partagé, la fusion et la livraison font l’objet d’une décision distincte.
