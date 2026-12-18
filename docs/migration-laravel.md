# Migration Laravel · guide de travail local

**Branche `migration/laravel`**, créée le 18 décembre 2026 à partir de `origin/main` en `ab18633`. Le serveur actuel continue de fonctionner indépendamment. Cette branche reste ouverte pendant la migration. On y conserve des commits courts et testés. Pour la sauvegarder, vérifier la branche avec `git status -sb`, puis utiliser `git push origin migration/laravel`. Ne pas déployer cette branche.

**Pour les comptes et les espaces privés, commencer par [PostgreSQL autonome](#comptes-laravel-et-postgresql-autonome--18-décembre-2026).**

## Démarrer

À la racine, Node 24 et pnpm 10 : `pnpm install` installe aussi Vite pour Laravel (paquet `@ntanova/laravel`, même verrou). Dans le sous-projet, PHP 8.5 et Composer 2. Sur un nouveau poste, après installation des dépendances du [site](../README.md#démarrer), initialiser uniquement le fichier local du sous-projet.

```sh
cd apps/laravel
composer install
if [ ! -f .env ]; then
  cp .env.example .env
  php artisan key:generate
fi
cd ../..
pnpm dev:laravel
```

- `pnpm dev:laravel` (ou `composer dev` dans `apps/laravel`) lance ensemble le serveur de Vite et Laravel sur le port 8010 : une retouche de CSS apparaît sans recharger, une retouche de Blade recharge la page. Ctrl+C arrête les deux. `php artisan dev`, la commande de Laravel 13, est bloquée : le verrou pnpm étant à la racine, elle lancerait npm et téléchargerait son outil sans verrou.
- [Liste locale](http://127.0.0.1:8010/ecoles/) et [fiche avec horaires](http://127.0.0.1:8010/ecoles/groupe-scolaire-exemple-158427/). Le [second campus](http://127.0.0.1:8010/ecoles/groupe-scolaire-exemple-904316/) n’a pas d’horaires connus. Les pages sont en HTML sans JavaScript.
- [API de lecture](http://127.0.0.1:8010/api/v1/ecoles/158427) et [état du serveur](http://127.0.0.1:8010/up) (204). Le lien court `/ecoles/158427/` rejoint la fiche par un renvoi 301. Le [contrat TypeScript](../contrats/http/fiche-publique.ts) vérifie la liste exacte des champs publics et le format des erreurs.
- Dans un autre terminal, `PUBLIC_ADAPTATEUR=faux pnpm dev` donne la référence Astro sur [localhost:4321](http://localhost:4321). Arrêter le processus PHP avec Ctrl+C suffit à quitter le pilote. Aucun changement de données à annuler.
- Les réglages viennent de `apps/laravel/.env` (modèle : `.env.example`). `NTANOVA_INDEXABLE=false` garde `noindex` sur toutes les pages. Par défaut, aucune base n’est lue (`NTANOVA_CATALOGUE=fictif`, `DB_DATABASE=:memory:`).

Le pilote rend uniquement le nom, le campus, la ville, l’arrondissement, les niveaux et les horaires. La liste est partielle. Les écrans connectés conservent leurs adaptateurs actuels. Aucune notification ni publication en ligne ne passe par PHP.

## Vérifier une modification

| Commande à la racine | Ce qu’elle vérifie |
| --- | --- |
| `pnpm test:laravel` | TypeScript strict du sous-projet (`vite.config.ts`, `resources/js/`), puis `composer test` : style (Pint), analyse statique (Larastan, niveau 9), tests Pest unitaires, de routes et d’architecture (frontières du métier, classes finales, conventions Laravel). |
| `pnpm test:laravel:parcours` | Reconstruit Astro en mode fictif sans les variables publiques de Supabase et Google, construit les feuilles de Laravel, puis lance Laravel sur le port des parcours. Compare le nom, le campus et les horaires à la référence générée. Vérifie le contrat JSON et le rendu mobile sans JS. Chromium requis. |
| `pnpm verif:ci` | Contrôles de l’existant avec le catalogue fictif, dont le poids. Fonctionne sans Composer. `pnpm couleurs` lit aussi `apps/laravel/resources`. |
| `pnpm test:critique` | Après la construction fictive, rejoue les parcours critiques existants sur le serveur local de référence. |

Le port des parcours est 4329 par défaut. Utiliser `PLAYWRIGHT_PORT=4330` si nécessaire. Pour comparer des constructions, garder les mêmes variables publiques, le même répertoire et la même version de Node. Pour reproduire la CI en présence d’un fichier `.env` local, lancer `PUBLIC_SUPABASE_URL='' PUBLIC_SUPABASE_PUBLISHABLE_KEY='' PUBLIC_GOOGLE_CLIENT_ID='' pnpm verif:ci`. Contrôler aussi le poids avec les variables de la livraison avant toute bascule.

## Adresses : la barre finale

Les adresses indexées de ntanova.com finissent par `/` (`/pour-les-ecoles/`, `/ecoles/nom-158427/`). Laravel retire d’ordinaire cette barre. Ici :

- `App\Routing\GenerateurAdresses` remplace le générateur de Laravel : `route()`, `url()` et `redirect()` donnent directement l’adresse avec `/` pour les pages du groupe `public`. Un fichier (`sitemap.xml`, une image), `/up`, l’API et les routes avec session n’en ont pas (`App\Routing\BarreFinale`).
- Pourquoi pas toutes les routes : Laravel relit un lien signé (vérification d’adresse, invitation) sans la barre finale. Avec la barre partout, ces liens répondaient 403 ; le test `garde valides les liens signés…` le vérifie.
- Le middleware `AjouterBarreFinale` renvoie `/ecoles` vers `/ecoles/` par un 301, paramètres gardés dans leur ordre. Une écriture (POST) n’est jamais renvoyée.
- Dans les tests, `Tests\TestCase::prepareUrlForRequest` demande l’adresse telle qu’écrite (le client de Laravel retirait aussi la barre).
- À relire à chaque montée de version majeure de Laravel : `AdressesServiceProvider` reconstruit le générateur comme le fait le framework. Les tests `tests/Feature/Web/AdressesTest.php` échouent si ce n’est plus le cas.

## Conventions pour les agents

- `apps/laravel/CLAUDE.md` (et `AGENTS.md`, lien vers lui) est produit par [Laravel Boost](https://laravel.com/docs/13.x/boost) : consignes NTanova de `apps/laravel/.ai/guidelines/ntanova/`, puis consignes Laravel, Pest et Pint adaptées aux versions installées. Modifier les fichiers de `.ai/guidelines/ntanova/`, puis lancer `php artisan boost:update` dans `apps/laravel`. `composer update` le relance de lui-même. Boost ne voit pas le verrou pnpm de la racine : ses consignes génériques disent `npm run build`, les consignes NTanova, placées avant, le remplacent par pnpm.
- Agents configurés dans `apps/laravel/boost.json` : Claude Code, Codex et Antigravity. Compétences : `laravel-best-practices`, `testing-best-practices`, `infer-conventions`. Rien sur Laravel Cloud (`config/boost.php`).
- Le serveur MCP de Boost (documentation par version, journaux, schéma) est déclaré dans `.mcp.json` à la racine et dans `apps/laravel`. Il ne lit que la base locale de Laravel, aujourd’hui vide.

## Organisation pendant la coexistence

- **Un serveur Laravel.** Les contrôleurs Web et API lisent le même [catalogue](../apps/laravel/app/Metier/Annuaire/CataloguePublic.php). Blade produit le HTML et une ressource JSON sélectionne les données publiques. Deux adaptateurs, choisis par `NTANOVA_CATALOGUE` : le [catalogue fictif](../apps/laravel/app/Infrastructure/Fictif/CatalogueFictif.php), par défaut, et le [catalogue PostgreSQL](../apps/laravel/app/Infrastructure/Postgres/CataloguePostgres.php), qui lit en lecture seule la pile éphémère locale (`postgres`, voir plus bas). Toute autre valeur, ou une base qui n’est pas sur la machine, arrête l’application. Les jetons (`src/ui/jetons.css`) et les polices (`public/polices/`) d’Astro restent la seule source : Vite les importe par les alias `@ui-astro` et `@polices` et les copie, empreintés, dans `apps/laravel/public/build`.
- **Le squelette de Laravel 13, sauf la base et les comptes.** Les réglages standards sont dans `config/` (dont `ntanova.php`), les commandes et tâches planifiées dans `routes/console.php`, le TypeScript du navigateur dans `resources/js/` (une entrée Vite par page qui en a besoin). `database/` reste vide et il n’y a ni modèle `User` ni table de comptes : la connexion est celle de Supabase Auth, appelée par le serveur (lot 10). Seuls `Campus` et `Etablissement` sont des modèles Eloquent, lus dans la projection `public_campuses` ; un accès à une base partagée attend sa décision, et l’identité reste chez Supabase Auth, avec les mandats d’école existants. Le kit de démarrage React (Inertia, Fortify, « Teams ») n’est pas repris.
- **Un historique SQL.** `supabase/migrations/` reste la référence. Laravel démarre sans données persistantes et sans migration automatique. Ne pas copier le fichier `.env` du site dans le dossier PHP. Les appels HTTP Laravel non simulés sont bloqués. Pour les prochains essais, suivre la [recette isolée](recette-isolee.md). Le site d’essai partage la base de production.
- **Une base locale jetable.** `node outils/recette/donnees-laravel.mjs` reconstruit PostgreSQL depuis zéro sur une pile éphémère (ports 564xx, jamais la pile de développement en 543xx), rejoue toutes les migrations, pose des données fictives (deux écoles, trois sites, une administratrice à deux facteurs, un relais, une personne aux deux fonctions, un responsable d’établissement, une personne limitée à un site, une personne sans mandat) et vérifie qu’une seconde reconstruction donne les mêmes. Docker, Node 24 et la CLI Supabase du verrou pnpm suffisent. `--garder` laisse la pile pour un essai, puis `pile-ephemere.sh liberer` l’efface. La pile porte aussi le rôle `ntanova_laravel_lecture`, propre à elle (aucune migration ne le crée) : il ne lit que quelques colonnes de `public_campuses`, `public_campus_cycles` et `public_campus_programs`, et n’écrit rien. Pour lire cette pile depuis Laravel, passer à la commande les réglages affichés, jamais dans un fichier : `NTANOVA_CATALOGUE=postgres NTANOVA_ANNUAIRE_MOT_DE_PASSE=… composer dev`. Les essais `tests/Feature/Infrastructure/CataloguePostgresTest.php` ne tournent qu’avec ce mot de passe (`php artisan test`), sinon ils sont sautés.
- **Les écritures, en local (lot 09, autorisation du fondateur du 18/12/2026 pour les lots 09 à 13).** Laravel écrit seulement par les fonctions `public` existantes de la base, appelées par la Data API avec le jeton d’accès Supabase de la personne ([`DataApi`](../apps/laravel/app/Infrastructure/Supabase/DataApi.php)). Une session PHP ne renseigne pas `auth.uid()` : le jeton le fait, et la base contrôle les mandats, l’administration et le second facteur, refuse le doublon actif (index `page_proposals_une_ouverte`) et journalise dans la même transaction. Laravel n’a aucun rôle SQL d’écriture ; les migrations restent faites par la CLI Supabase, et le schéma `prive` reste fermé à la Data API. Aucune migration n’a été nécessaire. Le client ne joint que la pile locale (`NTANOVA_DONNEES_URL`, `NTANOVA_DONNEES_CLE_PUBLIQUE`, affichés par `donnees-laravel.mjs --garder`). Essais contre la pile : `NTANOVA_RECETTE_JETON=<jeton affiché> php artisan test --filter=EcrituresParLaBase`.
- **La session (lot 10).** [`/connexion`](http://127.0.0.1:8010/connexion) connecte par adresse et mot de passe, auprès du Supabase Auth de la pile locale, côté serveur ; [`/compte`](http://127.0.0.1:8010/compte) est la première page privée. Les jetons restent dans la session Laravel (fichier chiffré, cookie HttpOnly, SameSite=Lax, CSRF), jamais dans le HTML, une adresse ou un journal. À chaque page privée, le jeton est renouvelé s’il expire dans la minute, puis Auth confirme la session (`/auth/v1/user`) : une déconnexion ailleurs ou un compte supprimé ferment la session Laravel à la requête suivante, un profil absent aussi. Le code à usage unique porte la session à `aal2` pour les pages qui l’exigent ; son activation reste dans l’espace Astro. Cinq essais par minute. Pas encore : la connexion Google, et la continuité avec la session d’Astro, gardée dans le navigateur (IndexedDB) et invisible du serveur ; aujourd’hui, il faut se connecter une fois de chaque côté. Essais contre la pile : `NTANOVA_RECETTE_JETON=<jeton affiché> php artisan test --filter=ConnexionParSupabase`.
- **L’authentification native (lot 10 bis).** Le garde `web` de Laravel (pilote `supabase`) donne la personne connectée à `Auth::check()`, `Auth::user()`, `$request->user()`, `Gate`, `@auth`, `@guest` et `@can`, sans table de comptes, mot de passe ni rôle côté Laravel. Une page privée simple coûte deux appels (Auth confirme la session, la Data API relit le profil), trois quand le jeton est renouvelé, quel que soit le nombre de vérifications dans la page. Les routes à session sont bloquantes : deux onglets ne renouvellent pas le même jeton ensemble. Une panne d’Auth rend une page 503 sans fermer la session. Un compte à deux appareils (tous les jours et secours) choisit le sien pour le code, comme dans Astro. [`/compte/acces`](http://127.0.0.1:8010/compte/acces) montre ce que la base dit des accès de la personne (administration, relais, mandats), en lecture. Recette à la main : `node outils/recette/donnees-laravel.mjs --garder`, puis `node outils/recette/recette-laravel.mjs` (comptes, mots de passe et code d’Ada pour cette pile seulement), `… serveur`, `… arreter`.
- **Des interfaces réutilisables.** Garder pour l’instant `src/app/{admin,relais,ecole}`, `src/modele`, `src/infra` et `src/ui`. Introduire les appels Laravel derrière les ports existants. Extraire une entrée vers `apps/` lorsqu’elle peut se construire et revenir à la version précédente indépendamment. Extraire `packages/ui` et `packages/client-api` quand plusieurs applications les consomment. Maintenir un seul verrou pnpm.

## Comptes Laravel et PostgreSQL autonome · 18 décembre 2026

**À reprendre avant le lot 11.** Le garde web `ntanova` utilise désormais Laravel par défaut. Les descriptions des lots 09 à 10 bis ci-dessus concernent le chemin historique, encore disponible via la commande `serveur`. Le nouveau serveur utilise les sessions de PostgreSQL, le catalogue Eloquent en lecture seule et les UUID existants. Un changement de fournisseur exige une reconnexion. La session opaque ne part jamais vers la Data API.

### Reprendre une copie déjà préparée

Depuis la racine du site, avec Docker en marche. Si le conteneur `ntanova-postgres-autonome` est déjà lancé, passer directement aux tests. Si seul l’export privé existe, commencer par la restauration. Ces trois commandes fonctionnent sans Supabase.

```sh
outils/recette/postgres-laravel.sh restaurer
node outils/recette/recette-laravel.mjs tester-portable
node outils/recette/recette-laravel.mjs portable
```

Ouvrir [Connexion](http://127.0.0.1:8010/connexion). Dans un second terminal, `node outils/recette/recette-laravel.mjs codes-portables` affiche les identifiants fictifs. Pour le second appareil, utiliser `node outils/recette/recette-laravel.mjs code-portable secours`. Garder ces sorties hors du dépôt.

Le mode portable démarre aussi Mailpit. Ouvrir [la boîte locale](http://127.0.0.1:56626) après une demande dans « Mot de passe oublié ». Seules les adresses fictives en `@recette.invalid` avec mot de passe actif sont admissibles. La liste des identifiants affiche toujours les valeurs initiales. Une modification manuelle persiste dans le conteneur. Préférer les tests transactionnels pour préserver le jeu commun.

Pour répéter une restauration complète depuis cet export sans remplacer la base en cours, lancer `outils/recette/postgres-laravel.sh verifier`. Le conteneur de contrôle fonctionne sans réseau et disparaît à la fin.

Ctrl-C arrête PHP, Vite et la boîte de recette. La commande `outils/recette/postgres-laravel.sh arreter` détruit le conteneur de recette et ses modifications, en gardant l’export initial. Après l’arrêt, `outils/recette/postgres-laravel.sh effacer` enlève aussi cet export. Le dossier privé `/tmp/ntanova-laravel-autonome` peut disparaître au redémarrage du Mac. Il contient des identifiants et des secrets TOTP fictifs en clair. Ne jamais utiliser ces scripts pour des comptes réels.

### Refaire l’export depuis la référence historique

À faire seulement si l’export manque ou doit être régénéré. Ne pas interrompre la recette d’une autre session. Après une reconstruction réussie, passer à la restauration ci-dessus.

```sh
node outils/recette/donnees-laravel.mjs --garder
NTANOVA_RECETTE_JETON="$(node -p "require('/tmp/ntanova-recette-source/identifiants-recette.json').jeton")" outils/recette/cloner-comptes-laravel.sh
node outils/recette/recette-laravel.mjs arreter
```

[L’export](../outils/recette/cloner-comptes-laravel.sh) accepte six comptes fictifs sur la pile réservée. Le dump du cœur et les copies des identités et facteurs utilisent le même instantané PostgreSQL. La restauration vérifie les empreintes des fichiers. Les sessions du fournisseur, jetons et codes de récupération sont exclus. Un compte ambigu, bloqué ou non vérifié ou un facteur incompatible interrompt la restauration.

### Périmètre vérifié

- [La restauration](../outils/recette/postgres-laravel.sh) part de `template0` sur un nouveau cluster PostgreSQL 17 avec PostGIS, accessible sur la boucle locale au port 56622. Image AMD64 figée, émulée sur Mac Apple Silicon. Le propriétaire du schéma métier ne peut pas se connecter. Le rôle web et le lecteur de l’annuaire sont distincts.
- [L’adaptation](../outils/recette/adapter-postgres-laravel.sql) renomme les deux rôles sans connexion des 54 politiques, rattache les fonctions de maintenance et d’identité aux comptes locaux et conserve les UUID. Le niveau d’assurance et la personne proviennent de la session vivante. Ni schéma Auth, ni rôle Supabase, ni JWT dans le chemin autonome.
- [La preuve SQL](../outils/recette/verifier-comptes-laravel.sql) exerce une correction autorisée, deux refus hors mandat, la désactivation d’un compte et la réinitialisation des deux facteurs. Elle annule ses écritures et retire la fonction temporaire de correction. Les commandes HTTP métier du lot 09 restent à porter individuellement.
- Les tests HTTP vérifient les profils, les mandats, le relais, la déconnexion, la révocation, la double vérification et le refus du rejeu. [Socialite](https://laravel.com/docs/13.x/socialite) utilise une réponse simulée et un lien Google fictif pour Rose. Pour un futur essai autorisé, configurer `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` et le retour `http://127.0.0.1:8010/connexion/google/retour`. Conserver le sujet Google déjà associé et le contrôle de l’adresse vérifiée. Aucune fusion automatique par adresse.
- [La sécurité du compte](../outils/recette/securite-comptes.sql) conserve une empreinte du code à usage unique pendant sa validité de 15 minutes. Un changement de mot de passe ferme toutes les sessions et conserve les appareils. Aucun mot de passe créé par ce parcours pour un compte Google seul.
- Sur `/compte/appareils`, après une preuve de moins de cinq minutes, saisir la clé dans une application TOTP puis confirmer un code. Jusqu’à trois appareils, deux au minimum pour l’administration et un après activation pour les autres comptes. Pour remplacer un appareil perdu, entrer avec un autre appareil. Toute modification ferme les sessions. Si tous les appareils sont perdus, aucun déblocage par simple courrier. La procédure assistée reste à définir.
- Ajouter le middleware `CompteVerifie` après `auth` sur chaque nouvelle route privée, hors défi et déconnexion. [Fortify](https://laravel.com/docs/13.x/fortify#authentication-guard) demande un StatefulGuard et [son enrôlement](https://github.com/laravel/fortify/blob/1.x/src/Actions/EnableTwoFactorAuthentication.php) repose sur un secret par utilisateur. Conserver le garde existant, Laravel Mail et Google2FA pour le besoin multi-appareils.
- [Les invitations nominatives](../outils/recette/invitations-laravel.sql) se décident depuis « Mon compte » sur `/compte/invitations`, en POST seulement. Le rôle web n’appelle que deux fonctions du schéma `identite`, qui ouvrent la session vivante puis reprennent `my_school_invitations`, `accept_my_school_invitation` et `decline_my_school_invitation`, avec leurs verrous et leur journal. Aucune table, aucune fonction `public` ou `prive` en plus pour lui ; rien pour le lecteur. Le navigateur ne fournit que l’identifiant et le choix. À la restauration, Nina reçoit par ce circuit deux invitations fictives en attente, Palmiers (tient la page, numéro public) et Manguiers (responsable), créées par une session d’Ada effacée ensuite.
- Ces fonctions n’existent que sur une restauration faite avec ce SQL. Les tests autonomes et le parcours privé passent donc par une copie jetable sur 56632, effacée à la fin, sans toucher la base en cours : `postgres-laravel.sh essai-parcours CMD…` pour le serveur et Playwright (la copie avec une question de NTanova en attente), `postgres-laravel.sh essai-http` pour les tests HTTP :

  ```sh
  outils/recette/postgres-laravel.sh verifier            # preuves SQL, courses des invitations, des horaires, du retrait et des réponses
  node outils/recette/recette-laravel.mjs tester-portable # Pest : comptes, catalogue, invitations, horaires, retrait, précisions
  node outils/recette/recette-laravel.mjs parcours-portable # Playwright : 360 px sans JS, invitation, horaires, retrait, refus, réponse à NTanova
  node outils/recette/recette-laravel.mjs portable-essai    # serveur 8010 sur une copie jetable, question en attente comprise
  ```

- [La preuve SQL des invitations](../outils/recette/verifier-invitations-laravel.sql) couvre les droits, le tiers, l’absente, l’expirée, l’annulée, la refusée, la consommée, le site retiré, la session révoquée, le second facteur manquant, le mandat préexistant, le mandat suspendu, le double clic et le retrait puis nouvel essai. [Les courses](../outils/recette/courses-invitations.sh) opposent acceptation et refus, refus et acceptation, annulation et acceptation : la seconde décision attend le verrou et ne produit rien.
- [Les horaires d’un site](../outils/recette/horaires-laravel.sql) sont la première écriture métier sur PostgreSQL autonome. Depuis Mes accès, « Proposer un changement d’horaires » mène à `/compte/horaires`. La page liste les sites du mandat : le site d’un mandat de site, ou les sites non retirés pour un mandat d’établissement. Chaque site a sa page `/compte/horaires/{site}` avec les horaires en vigueur (« Non renseignés » si vides). On y trouve ensuite la proposition ouverte ou le formulaire, en POST seulement.
  - Le rôle web n’appelle que `identite.sites_horaires`, `identite.horaires_du_site` et `identite.proposer_horaires`, limitées à la rubrique horaires. Elles reprennent `my_proposable_sites`, `my_campus_page`, `my_page_proposals` et `submit_page_proposal`, avec leurs verrous et leur journal.
  - Le mandat vivant est relu avant l’envoi et après un rejeu, car la fonction historique reconnaît un envoi déjà reçu avant de relire le mandat.
  - La base lue au chargement et l’identifiant d’envoi sont chiffrés avec la clé de l’application dans le formulaire, liés au compte et au site, et jamais relus à neuf au POST.
  - Les horaires publiés ne bougent pas : la proposition attend la relecture de NTanova. Les fonctions vivent dans `horaires-laravel.sql`, les données fictives dans `jeu-fictif-laravel.sql`.
- Retirer sa proposition. Sur la page du site, l’autrice ou l’auteur encore mandaté voit « Retirer ma proposition » tant que la proposition ordinaire d’horaires est `envoyee` ou `precision_demandee` (la règle `peutRetirer` d’Astro). Un collègue garde la lecture, sans auteur ni retrait.
  - La confirmation est une page GET, `/compte/horaires/{site}/retrait/{proposition}`, qui n’écrit rien. Elle montre le site, les horaires en vigueur et le changement concerné. « Garder ma proposition » annule ; « Oui, retirer » envoie le POST.
  - Après le retrait, l’historique dit « Retirée », les horaires en vigueur restent et le formulaire revient pour un nouvel envoi, avec un nouvel identifiant.
  - Le rôle web appelle seulement `identite.retirer_horaires`. Elle restreint le retrait à la proposition ordinaire d’horaires de la personne connectée, sur ce site, puis reprend `withdraw_page_proposal` : verrous dans l’ordre de la décision (site, puis proposition), version, mandat relu même au rejeu, retrait déjà fait rendu sans nouvel événement, journal.
  - Le jeton de la confirmation porte l’identifiant exact de la proposition et la version affichée. Il est lié à l’action retrait, au compte et au site, et distinct du jeton d’envoi.
  - Un ancien envoi rejoué après le retrait répond `envoi_clos` : rien n’est rouvert.
  - [Les courses](../outils/recette/courses-horaires.sh) opposent retrait et refus dans les deux ordres, puis deux retraits de la même proposition : un seul geste produit ses effets.
- Répondre à la question de NTanova. Quand NTanova demande une précision (`precision_demandee`), la page du site sépare trois blocs : les horaires en vigueur, le changement proposé et « Échanges avec NTanova ». Les échanges montrent la question entière, les réponses et leur date dans l’ordre, avec « NTanova » ou « Votre école », jamais un nom. Le texte est échappé et garde ses retours à la ligne. Un refus montre son motif une fois dans les propositions précédentes, avec les échanges d’avant repliés.
  - Toute personne au mandat actif pour proposer sur le site répond au nom de l’école, collègue compris (`peutRepondre` d’Astro). Retirer reste réservé à l’auteur : répondre ne passe pas par `mienne`.
  - Le formulaire n’existe qu’à l’état `precision_demandee` : POST `/compte/horaires/{site}/reponse/{proposition}`, de 3 à 1 000 caractères après nettoyage. Une saisie refusée revient dans son champ. Après la réponse, la même proposition repasse à `envoyee`, le formulaire disparaît, les échanges restent et rien n’est publié.
  - Le jeton du formulaire est lié à l’action réponse, au compte, au site, à la proposition, à la version affichée et à un identifiant de réponse tiré au chargement. Le même envoi rejoué ne s’écrit qu’une fois. Un autre texte sous le même formulaire est refusé. Un ancien formulaire ne répond pas à une nouvelle question. Une réponse rejouée après une nouvelle question le dit, sans la dire résolue.
  - Le rôle web appelle seulement `identite.repondre_horaires`. Elle restreint la réponse aux propositions ordinaires d’horaires du site, puis reprend `answer_page_proposal` : mandat relu même au rejeu, texte, version, état, message et journal dans la même transaction. `horaires_du_site` sert les échanges de `prive.dialogue_de` sans identifiant de message ni de personne, et le motif seulement pour un refus.
  - [Les courses](../outils/recette/courses-precisions-horaires.sh) opposent deux réponses, la même réponse sur deux onglets, puis la réponse d’un collègue et le retrait de l’auteur dans les deux ordres : une seule transition est retenue. L’auteur retire ensuite à la nouvelle version.
  - Les tests HTTP des propositions partagent leur préparation dans `tests/Support/CopieDesPropositions.php`.
- Pour voir le parcours à la main, lancer `node outils/recette/recette-laravel.mjs portable-essai`, ouvrir [Connexion](http://127.0.0.1:8010/connexion) et entrer avec Nina (`codes-portables` affiche les identifiants fictifs). Accepter l’invitation des Palmiers, puis passer par Mes accès pour proposer, retirer et proposer de nouveau. Avec Paul, le site Centre montre une question de NTanova sur la proposition de Théo, à laquelle il peut répondre sans pouvoir la retirer ; elle est préparée à la restauration par le circuit SQL existant ([question-horaires-laravel.sql](../outils/recette/question-horaires-laravel.sql)), hors des preuves et des tests HTTP. La copie jetable sur 56632 disparaît à l’arrêt du serveur (Ctrl-C), avec la proposition. La base en cours (56622) n’a ni ces fonctions ni ces invitations.
- Le mode `essai-http` lance une commande fixe, `php artisan test` sur les suites de la copie, dans `apps/laravel`. Il n’admet que `--log-junit <fichier>` et `--filter=<motif>`. Lui seul reçoit le mot de passe du superutilisateur de la copie, tiré au hasard, dans `NTANOVA_ESSAI_SUPER_MDP`.
  - Les tests HTTP des horaires y ouvrent leur transaction annulée. L’application y parle sous le rôle web (`set local role ntanova_comptes`), et l’administration fictive y suspend un mandat ou change une fiche entre deux requêtes.
  - Sur la copie, ces tests échouent sans ce mot de passe au lieu de se sauter.
  - Les modes `essai` et `essai-parcours` retirent la variable de l’environnement, même si elle est héritée. Le serveur manuel, Vite et Playwright ne la reçoivent donc jamais : `recette-laravel.mjs` et la configuration Playwright refusent de démarrer s’ils la voient.
  - Laravel ne lit jamais cette variable. Elle n’existe ni pour la base en cours, ni hors de la copie.
- Suite du lot 19 : autres écritures métier, brouillons et vérification du retour arrière. Le stockage des médias et les envois réels restent séparés de cette preuve. L’envoi du courrier d’invitation et sa création depuis l’administration Laravel ne sont pas portés.

## Avant la passation

L’ordre ci-dessous est proposé pour la suite. Chaque case exige une comparaison locale avec l’existant. Au début de chaque étape, examiner les nouveaux commits de `origin/main` et intégrer les corrections utiles dans la branche. Rejouer les parcours touchés avant de continuer.

- [ ] **Public.** Prochaine preuve proposée, lire uniquement la projection publique `public_campuses` sur une pile locale jetable. Vérifier deux campus, une fiche retirée, un numéro inconnu et une panne. Puis couvrir les fiches complètes, anciennes adresses, médias autorisés, liste, recherche, carte, lieux, index, pages d’information et formulaires. Contrôler les retraits sur chaque accès, les liens, le poids et le référencement.
- [ ] **Compte et administration.** Préserver la session commune, les droits et la double vérification. Vérifier les doublons, les corrections, les photos, les messages, la paie et les accès. Distinguer accepter, publier et constater ce que voit la famille. Un refus ne publie rien.
- [ ] **Relais.** Tester d’abord l’application déjà installée, avec des brouillons hors ligne. Garder la même origine et `/relais/`, la portée du service worker, les données IndexedDB et leur propriétaire. Vérifier reprise après coupure, identifiants stables, envoi relevé puis contact puis photos, rejet d’un doublon, changement de compte, mise à jour et retour arrière sur un vrai téléphone.
- [ ] **École.** Conserver les liens, les invitations et les mandats existants pendant que les autres parcours changent. La réécriture de cet espace peut attendre. Avant la passation, vérifier sa continuité ou décider explicitement de son devenir.
- [ ] **Répétition complète.** Une collecte fictive arrive dans la file de l’administration. Une décision humaine permet sa publication. Une famille retrouve la fiche puis constate son retrait. Rejouer avec un client ancien, une interruption réseau et un retour de version. Garder un seul chemin d’écriture par opération et vérifier la reprise des données.

Le passage à un environnement partagé, la fusion et la livraison feront l’objet d’une décision distincte.
