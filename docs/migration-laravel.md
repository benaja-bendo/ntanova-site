# Migration Laravel · guide de travail local

**Branche `migration/laravel`**, partie de `origin/main` en `ab18633`. État constaté le 19 décembre 2026. Aucune fusion, poussée ou livraison sans consigne.

Le site en ligne reste celui d’Astro et de Supabase : la branche ne modifie ni `src/` ni `supabase/`. Elle ajoute :

- `apps/laravel` : un serveur Laravel 13 (PHP 8.5, PostgreSQL 17) avec **ses propres comptes et sa propre base** ; il n’utilise pas Supabase, hormis la commande de reprise qui lit une copie locale de sa base ;
- `apps/relais` : l’espace relais en application React autonome ([son guide](../apps/relais/README.md)).

## Pilote local à trois hôtes

Avec les trois hôtes configurés par le lanceur local, le site garde le compte personnel, les invitations et l’administration. Les écrans scolaires ont leur propre hôte. L’application relais utilise le [contrat HTTP de collecte](../apps/relais/src/api/README.md). Les anciens liens compatibles passent par le serveur. Les trois sessions ont une connexion commune dans le navigateur. L’installation à un seul hôte décrite plus bas reste utilisable séparément.

En local, les outils de `outils/espaces/` utilisent Node 24, PHP 8.5, PostgreSQL 17 et Google Chrome sur Mac. Le lanceur `demo` ouvre la démonstration préinstallée dans un profil distinct. `demo etat` vérifie les hôtes, `demo arreter` les coupe. `demo reinitialiser` remet uniquement le jeu fictif en place après avoir rangé la démonstration précédente. Ces commandes nécessitent une version et une sauvegarde locales contrôlées. La commande `NTANOVA_INSTANCE=demonstration outils/espaces/ntanova version` affiche la révision installée, qui peut différer de celle du clone. Le mode d’emploi, la recette finale et ses limites sont dans le dépôt de pilotage, `docs/pilotage/2026-12-19-espaces/`. Ni le fichier de configuration personnel du développeur ni les réglages réseau du Mac ne sont utilisés.

Dans l’atelier de développement, `node outils/espaces/construire-relais.mjs` produit le paquet Laravel dans `apps/relais/dist-laravel`. Les autres constructions React restent dans `dist`. `node outils/espaces/paquet.mjs HEAD` assemble séparément la version immuable du serveur et de la collecte. Les commandes de recette utilisent une instance nommée, une base sur socket local, un dossier privé et un courrier sans transfert. Un seul frontal peut servir les trois noms à la fois.

## Ce que Laravel sert

Les pages du pilote restent en `noindex`. Laravel rend les pages HTML et sert l’API de collecte sur l’hôte des relais.

- **Public** : la liste (`/` et `/ecoles/`, 24 par page, recherche par mots ou numéro et filtre de ville), la fiche `/ecoles/<nom>-<numéro>/` (horaires, rubriques accordées, date de confirmation), le lien court `/ecoles/<numéro>/`, et `/up`. Les liens vers les fiches portent le `/` final ; aucun renvoi n’ajoute la barre à une adresse qui n’en a pas.
- **Comptes** : inscription (`/register`), connexion (`/login`), vérification de l’adresse, mot de passe oublié, Google (éteint par défaut, `GOOGLE_LOGIN_ENABLED`), double vérification et appareil de secours, « Mon compte » (invitations, départ, aide, représentation, signalements, candidature de relais).
- **École** (`/mon-ecole/mandats/…`) : horaires, accords et confirmation de fiche, invitations, équipe, fonctions, promoteur. Dossiers, famille, enseignement et archives sont des essais fictifs, ouverts seulement en local et en test avec `SCOLARITE_FICTIVE` et les `ESSAI_*`.
- **Relais**. Application React sur son hôte, API Laravel, photo et position. Le formulaire HTML demeure pour l’installation à un seul hôte.
- **Administration** (`/admin`) : relecture des horaires, publication, accords, signalements, candidatures de relais, directions et promoteurs, représentation, fonctions NTanova, invitations, assistance.

## Ce qu’il ne sert pas encore

- Les pages publiques d’Astro : accueil complet, recherche de proximité, filtres avancés et carte, villes et lieux, S’orienter, Pour les écoles, Contact, Contribuer, pages de texte, plan du site, `llms.txt`.
- L’administration du catalogue : saisie et correction d’une fiche, fusion, photos, messages reçus, paie.
- Le rapprochement des comptes Astro avec les utilisateurs de Laravel. Les trois espaces du pilote utilisent déjà le même compte personnel Laravel.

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

`pnpm dev:laravel` (racine) construit les feuilles puis lance `composer dev`.

## Vérifier

| Commande | Ce qu’elle fait réellement |
| --- | --- |
| `pnpm test:laravel` (racine) ou `composer test` | Vide le cache de configuration, puis enchaîne Pint (contrôle seul), PHPStan et toute la suite Pest (unitaires, fonctionnels, concurrence). |
| `vendor/bin/pint --test` (dans `apps/laravel`) | Style. |
| `vendor/bin/phpstan analyse` (dans `apps/laravel`) | Analyse statique **de niveau 5** (`phpstan.neon`) sur `app`, `routes` et `database`, pas sur `tests`. |
| `pnpm --dir apps/relais test` | Tests unitaires du relais. `pnpm --dir apps/relais verif` ajoute format, lint, types et construction. |

La CI (`verif.yml`) ne lance ni Pest, ni PHPStan, ni Pint, ni les tests d’`apps/relais`.

Pour Pest :

- un PostgreSQL avec trois bases : `ntanova_test`, `ntanova_concurrence` et `ntanova_source_test` ;
- migrer d’abord la deuxième : `DB_DATABASE=ntanova_concurrence php artisan migrate --force` ;
- la suite dépasse 128 Mo de mémoire PHP, et `php artisan test` lance un sous-processus : relever la limite par `PHP_INI_SCAN_DIR=<conf.d du système>:<dossier contenant memory_limit=2G>` ;
- l’hôte et les identifiants viennent du `.env`. Pour viser une base jetable, exporter `DB_HOST`, `DB_PORT`, `DB_USERNAME`, `DB_PASSWORD`, `DB_URL=` et `REPRISE_SOURCE_URL=`.

**Restes de l’ancien serveur, à ne pas suivre** : `pnpm test:laravel:parcours` (les specs `*.laravel.ts` attendent l’ancien contrat et des pages abandonnées : 9 échecs sur 9, rejouées sans reconstruire Astro), les specs `*.compte-laravel.ts` avec `playwright.laravel-compte.config.ts` (adresses `/connexion` et `/compte`, non rejouées) et les scripts `outils/recette/*laravel*` (non rejoués).

## Hébergement

**PostgreSQL doit garder `lc_messages` en anglais** (par exemple `en_US.UTF-8`). Après un interblocage, Laravel ne rejoue la transaction que s’il lit « deadlock detected » dans le message : le code PostgreSQL `40P01` seul n’est pas reconnu. Avec des messages en français, les gestes prévus pour trois essais (invitations, scolarité) échouent au premier.

## Consignes pour les agents

`apps/laravel/CLAUDE.md` (et `AGENTS.md`) est produit par [Laravel Boost](https://laravel.com/docs/13.x/boost) (`php artisan boost:update`) : consignes de Laravel, Pest et Pint. Les règles NTanova sont dans le [`CLAUDE.md` de la racine](../CLAUDE.md).

## Avant la passation

Chaque case exige une comparaison locale avec l’existant. Au début de chaque étape, examiner les nouveaux commits de `origin/main`. Aucune n’est cochée.

- [ ] **Public.** La liste, la recherche simple et les fiches sont testées sur le catalogue fictif. Il reste à reprendre les rubriques publiques, la recherche avancée, la carte, les médias et l’indexation et à contrôler chaque lien et chaque retrait.
- [ ] **Comptes et administration.** Fait : comptes, double vérification, rôles et les écrans cités plus haut. Manquent : l’administration du catalogue, les messages, la paie et le rapprochement des comptes historiques.
- [ ] **Relais.** Essai physique et récupération distincte des anciennes données des téléphones. Le pilote isolé ne touche pas à l’ancienne origine.
- [ ] **École.** Fait : les écrans cités plus haut. Manquent : la continuité des liens d’invitation d’Astro (`/mon-ecole/#invitation=…`, redirection sans reprise du jeton) et le renvoi des invitations en attente.
- [ ] **Données.** Fait : `php artisan reprise:supabase` (essai à blanc par défaut ; `--help` dit ce qui est repris), éprouvée par des tests sur une source fictive. Elle ne reprend ni le catalogue complet, ni les invitations, ni les seconds facteurs. Manquent : le reste du catalogue et une répétition sur une copie restaurée.
- [ ] **Exploitation.** Manquent : l’hébergement (contrainte ci-dessus), l’envoi des courriels (`MAIL_MAILER=log` dans l’exemple), le planificateur sur le serveur hébergé (`php artisan schedule:run` chaque minute ; `routes/console.php` dit quoi et quand, dont `pages:constater`, qui relit toutes les cinq minutes les pages publiées à l’adresse https d’`APP_URL`), des photos de 12 Mo acceptées par PHP et par le serveur web (`upload_max_filesize=12M`, `post_max_size=16M` ; sinon l’écran annonce la limite réelle), la sauvegarde hors machine et le retour de version sur une infrastructure hébergée. La restauration locale porte sur des données fictives.
- [ ] **Répétition complète.** Une collecte fictive arrive à l’administration, une décision humaine la publie, une famille retrouve la fiche puis constate son retrait ; avec un client ancien, une coupure réseau et un retour de version. Un seul chemin d’écriture par opération.

Le passage à un environnement partagé, la fusion et la livraison font l’objet d’une décision distincte.
