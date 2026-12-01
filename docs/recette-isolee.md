# La recette isolée (lot 0, ticket 248, 01/12/2026)

Essai (`essai.ntanova.com`) et production lisent **la même base**. Une écriture de recette n'y va jamais : elle vise le faux serveur, la pile locale de développement ou les piles éphémères, avec des données fictives. L'essai partagé ne sert qu'aux contrôles de lecture.

| Commande | Cible | Écrit ? | Garde |
| --- | --- | --- | --- |
| `pnpm dev` | faux serveur (`PUBLIC_ADAPTATEUR=faux`) | données fictives en mémoire | imposé par la commande, quel que soit le `.env` |
| `pnpm dev:locale` | pile locale de développement | données locales | adresse et clé lues dans `supabase status` |
| `astro dev` lancé autrement | ce que dit l'environnement | — | `outils/garde-dev.mjs` contrôle l’environnement résolu par Vite, y compris les modes personnalisés. L’exception se passe à la commande avec `NTANOVA_DEV_EN_LIGNE=oui` |
| `pnpm verif:ci`, `pnpm test:parcours` | faux serveur, dans le navigateur | données fictives en mémoire | l'adaptateur faux est imposé par la commande |
| `pnpm test:constructions` | faux catalogue, dossier temporaire | fichiers jetables | idem |
| `pnpm base:tests` | pile locale de développement (Docker, ports 543xx) | chaque test dans une transaction annulée | `supabase test db` ne vise que la pile locale |
| `pnpm test:api-locale` | pile locale de développement | messages fictifs, retirés à la fin | refus si l'API n'est pas `127.0.0.1` |
| `node outils/recette/exercice-restauration.mjs` | **piles éphémères** `ntanova-recette-source` (564xx) et `ntanova-recette-cible` (565xx), effacées à la fin | comptes `@recette.invalid`, données `[Exemple]` | verrou de recette, marqueur et port vérifiés avant toute remise à zéro, refus hors `127.0.0.1:564xx/565xx` |
| `node outils/recette/exercice-droits.mjs` | pile éphémère `ntanova-recette-source` (564xx), effacée à la fin | comptes `@recette.invalid`, données `[Exemple]`, une construction dans un dossier temporaire | mêmes verrou et gardes que l'exercice de reprise |
| `outils/restaurer-la-base.sh` | une base marquée par `preparer-la-cible.sql`, nommée par son jeton | remplace `public` et `prive` | refuse développement, base en ligne, base non marquée, peuplée ou déjà restaurée |
| `pnpm test:en-ligne` | `ntanova.com`, `essai.ntanova.com` | **lecture seule** | aucune écriture dans ces contrôles |

Le `.env` d'exemple vise désormais la pile locale. Un ancien `.env` qui vise encore la base en ligne ne change rien à `pnpm dev` (faux serveur), et `astro dev` refuse de démarrer dessus.

## Les piles éphémères

```bash
export NTANOVA_RECETTE_JETON=$(uuidgen | tr A-Z a-z) NTANOVA_RECETTE_PID=$$
outils/recette/pile-ephemere.sh verrouiller        # une recette à la fois
outils/recette/pile-ephemere.sh demarrer cible     # ou source ; toutes les migrations du dépôt, ses propres clés de signature
outils/recette/pile-ephemere.sh etat cible         # adresses, clés de démonstration locales, marqueur
outils/recette/pile-ephemere.sh vider cible        # un projet neuf, après vérification de son identité
outils/recette/pile-ephemere.sh tests source        # pgTAP du dépôt (supabase/tests) sur cette pile
outils/recette/pile-ephemere.sh liberer            # les deux piles effacées, nettoyage vérifié, verrou rendu
```

Chaque pile a sa base, ses comptes, ses clés de signature et un marqueur tiré au hasard (`cible.identite`). Ses versions de services sont celles de la pile de développement (donc du projet en ligne). Son dossier ne porte jamais de lien vers le projet distant.

- **Avant une remise à zéro**, le script vérifie le conteneur, le port qu'il publie et le marqueur de sa base.
- **Le verrou** porte le jeton de la recette et son processus. Une autre recette ne peut ni remettre à zéro, ni arrêter, ni écrire dans ces piles. Un verrou dont le processus a disparu est repris, ses piles effacées.
- **Un nettoyage incomplet** (conteneur ou volume restant) est signalé et fait échouer la commande. Le verrou est alors gardé.

La connexion par adresse et mot de passe sert aux comptes fictifs. Sur Docker Desktop, les ports publiés peuvent aussi répondre sur le réseau de la machine. Ces piles servent uniquement aux données fictives.

## L'exercice de reprise

`node outils/recette/exercice-restauration.mjs` se lance à la main, jamais en CI. Il demande Docker, `age` et les clients PostgreSQL 17 (`brew install age postgresql@17`). La procédure qu'il exerce : `supabase/schema.md`, « Les comptes et les droits ».

Ce que la recette locale prouve :

- **Verrou** : une seconde recette est refusée.
- **Sauvegarde** : la sauvegarde planifiée reste inchangée et sans identités. L'export des identités tient dans un seul instantané, sans jeton temporaire. La bonne clé ouvre l'archive, une autre non.
- **Refus avant toute écriture** : base de développement, base en ligne, pile source, mauvais jeton, archive sans identités. Une archive altérée est annulée avec un diagnostic sans donnée.
- **Restauration** :
  - mêmes identifiants de comptes ;
  - droits fermés jusqu'à preuve ;
  - anciens jetons refusés, avant et après réouverture ;
  - fiche sortie de la publication puis republiée sans l'information retirée ;
  - photo identique et protégée ;
  - formulaires fermés jusqu'à la remise en service.
- **Seconde restauration** : la première cible est refusée. La seconde a de nouvelles clés, écarte les accès absents de sa propre archive et refuse un jeton de la première cible même après réouverture.
- **Stockage** : une API de projet différent est refusée avant l'import. Un échec de copie garde les formulaires et les droits fermés.
- **Liens Google fictifs** : réouverture refusée quand le lien diverge, acceptée quand il correspond.

Ce qu'elle ne prouve pas, et qui reste à démontrer sur un projet Supabase **hébergé et isolé** :

- les permissions réelles de `postgres` en ligne ;
- l'instantané à travers le pooleur ;
- la connexion Google de bout en bout ;
- la durée sur la taille réelle de la base.

## Les droits par la vraie API (lot 0, volet 2)

`node outils/recette/exercice-droits.mjs` se lance à la main, jamais en CI. Sur une pile éphémère neuve (toutes les migrations du dépôt), il crée quatre comptes fictifs (administratrice, relais actif, relais suspendu, compte neuf), trois écoles `[Exemple]` et deux relevés, puis vérifie, rôle par rôle et service compris, les lectures et écritures permises et refusées : table `campuses`, projection `public_campuses`, tables filles, recherche, `contact_received`, gardes d'administration, colonnes que l'administration lit vraiment. Il construit ensuite le site contre la projection, dans un dossier temporaire : fiche au numéro autorisé, fiche au repli de l'enseigne, et aucun numéro brut, brouillon ou auteur de position dans aucun fichier produit. pgTAP couvre les mêmes droits dans la base (`supabase/tests/lot_0_droits.test.sql`), jouable sur la pile éphémère par `pile-ephemere.sh tests source`.

