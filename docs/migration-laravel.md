# Migration Laravel · guide de travail local

**Branche `codex/migration-laravel`**, créée le 18 décembre 2026 à partir de `origin/main` en `ab18633`. Le serveur actuel continue de fonctionner indépendamment. Cette branche reste ouverte pendant la migration. On y conserve des commits courts et testés. Pour la sauvegarder, vérifier la branche avec `git status -sb`, puis utiliser `git push origin codex/migration-laravel`. Ne pas déployer cette branche.

## Démarrer

À la racine, Node 24 et pnpm 10 pour les commandes du site. Dans le sous-projet, PHP 8.5 et Composer 2. Sur un nouveau poste, après installation des dépendances du [site](../README.md#démarrer), initialiser uniquement le fichier local du sous-projet.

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

- [Liste locale](http://127.0.0.1:8010/ecoles/) et [fiche avec horaires](http://127.0.0.1:8010/ecoles/groupe-scolaire-exemple-158427/). Le [second campus](http://127.0.0.1:8010/ecoles/groupe-scolaire-exemple-904316/) n’a pas d’horaires connus. Les pages sont en HTML sans JavaScript.
- [API de lecture](http://127.0.0.1:8010/api/v1/ecoles/158427) et [état du serveur](http://127.0.0.1:8010/up) (204). Le lien court `/ecoles/158427/` rejoint la fiche. Le [contrat TypeScript](../contrats/http/fiche-publique.ts) vérifie la liste exacte des champs publics et le format des erreurs.
- Dans un autre terminal, `PUBLIC_ADAPTATEUR=faux pnpm dev` donne la référence Astro sur [localhost:4321](http://localhost:4321). Arrêter le processus PHP avec Ctrl+C suffit à quitter le pilote. Aucun changement de données à annuler.

Le pilote rend uniquement le nom, le campus, la ville, l’arrondissement, les niveaux et les horaires. La liste est partielle. Les écrans connectés conservent leurs adaptateurs actuels. Aucune authentification, notification, écriture ou publication ne passe par PHP.

## Vérifier une modification

| Commande à la racine | Ce qu’elle vérifie |
| --- | --- |
| `pnpm test:laravel` | Style PHP, environnement local, réponses anonymes, liens courts, erreurs et panne de lecture. |
| `pnpm test:laravel:parcours` | Reconstruit Astro en mode fictif sans les variables publiques de Supabase et Google, puis lance Laravel sur le port des parcours. Compare le nom, le campus et les horaires à la référence générée. Vérifie le contrat JSON et le rendu mobile sans JS. Chromium requis. |
| `pnpm verif:ci` | Contrôles de l’existant avec le catalogue fictif, dont le poids. Fonctionne sans Composer. |
| `pnpm test:critique` | Après la construction fictive, rejoue les parcours critiques existants sur le serveur local de référence. |

Le port des parcours est 4329 par défaut. Utiliser `PLAYWRIGHT_PORT=4330` si nécessaire. Pour comparer des constructions, garder les mêmes variables publiques, le même répertoire et la même version de Node. Pour reproduire la CI en présence d’un fichier `.env` local, lancer `PUBLIC_SUPABASE_URL='' PUBLIC_SUPABASE_PUBLISHABLE_KEY='' PUBLIC_GOOGLE_CLIENT_ID='' pnpm verif:ci`. Contrôler aussi le poids avec les variables de la livraison avant toute bascule.

## Organisation pendant la coexistence

- **Un serveur Laravel.** Deux contrôleurs lisent le même [catalogue](../apps/laravel/app/Metier/Annuaire/CataloguePublic.php). Blade produit le HTML et une ressource JSON sélectionne les données publiques. Le [catalogue fictif](../apps/laravel/app/Infrastructure/CatalogueFictif.php) est le seul adaptateur actif. Les polices, la marque et les couleurs proviennent des fichiers existants par liens relatifs.
- **Un historique SQL.** `supabase/migrations/` reste la référence. Laravel démarre sans données persistantes et sans migration automatique. Ne pas copier le fichier `.env` du site dans le dossier PHP. Les appels HTTP Laravel non simulés sont bloqués. Pour les prochains essais, suivre la [recette isolée](recette-isolee.md). Le site d’essai partage la base de production.
- **Des interfaces réutilisables.** Garder pour l’instant `src/app/{admin,relais,ecole}`, `src/modele`, `src/infra` et `src/ui`. Introduire les appels Laravel derrière les ports existants. Extraire une entrée vers `apps/` lorsqu’elle peut se construire et revenir à la version précédente indépendamment. Extraire `packages/ui` et `packages/client-api` quand plusieurs applications les consomment. Maintenir un seul verrou pnpm.

## Avant la passation

L’ordre ci-dessous est proposé pour la suite. Chaque case exige une comparaison locale avec l’existant. Au début de chaque étape, examiner les nouveaux commits de `origin/main` et intégrer les corrections utiles dans la branche. Rejouer les parcours touchés avant de continuer.

- [ ] **Public.** Prochaine preuve proposée, lire uniquement la projection publique `public_campuses` sur une pile locale jetable. Vérifier deux campus, une fiche retirée, un numéro inconnu et une panne. Puis couvrir les fiches complètes, anciennes adresses, médias autorisés, liste, recherche, carte, lieux, index, pages d’information et formulaires. Contrôler les retraits sur chaque accès, les liens, le poids et le référencement.
- [ ] **Compte et administration.** Préserver la session commune, les droits et la double vérification. Vérifier les doublons, les corrections, les photos, les messages, la paie et les accès. Distinguer accepter, publier et constater ce que voit la famille. Un refus ne publie rien.
- [ ] **Relais.** Tester d’abord l’application déjà installée, avec des brouillons hors ligne. Garder la même origine et `/relais/`, la portée du service worker, les données IndexedDB et leur propriétaire. Vérifier reprise après coupure, identifiants stables, envoi relevé puis contact puis photos, rejet d’un doublon, changement de compte, mise à jour et retour arrière sur un vrai téléphone.
- [ ] **École.** Conserver les liens, les invitations et les mandats existants pendant que les autres parcours changent. La réécriture de cet espace peut attendre. Avant la passation, vérifier sa continuité ou décider explicitement de son devenir.
- [ ] **Répétition complète.** Une collecte fictive arrive dans la file de l’administration. Une décision humaine permet sa publication. Une famille retrouve la fiche puis constate son retrait. Rejouer avec un client ancien, une interruption réseau et un retour de version. Garder un seul chemin d’écriture par opération et vérifier la reprise des données.

Le passage à un environnement partagé, la fusion et la livraison feront l’objet d’une décision distincte.
