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
| `node outils/recette/exercice-mfa.mjs` | pile éphémère `ntanova-recette-source`, puis le site construit contre elle, servi par Wrangler (port 4471), dans Chromium | comptes `@recette.invalid`, facteurs TOTP fictifs, un message `[Exemple]` | mêmes verrou et gardes ; dossier de construction temporaire |
| `node outils/recette/exercice-comptes.mjs` | pile éphémère `ntanova-recette-source`, arrêtée à la migration d’avant le lot 1, puis migrée ; effacée à la fin | comptes `@recette.invalid`, relevés `[Exemple]` | mêmes verrou et gardes |
| `node outils/recette/exercice-mandats.mjs` | pile éphémère `ntanova-recette-source`, arrêtée à la migration d’avant les mandats, puis migrée ; effacée à la fin | comptes `@recette.invalid`, établissements `[Exemple]` | mêmes verrou et gardes |
| `node outils/recette/exercice-session-ecole.mjs` | pile éphémère `ntanova-recette-source`, puis le site construit contre elle, servi par Wrangler (port 4472), dans Chromium | comptes `@recette.invalid`, établissements `[Exemple]`, une fiche relais en brouillon | mêmes verrou et gardes ; dossier de construction temporaire |
| `node outils/recette/exercice-mon-compte.mjs` | pile éphémère `ntanova-recette-source`, puis le site construit contre elle, servi par Wrangler (port 4474), dans Chromium à 360 × 640 ; effacée à la fin | comptes `@recette.invalid` (un relais inscrit d’office avant l’exigence, un compte neuf après) | mêmes verrou et gardes ; dossier de construction temporaire |
| `node outils/recette/exercice-refus-depart.mjs` | pile éphémère `ntanova-recette-source`, puis le site construit contre elle, servi par Wrangler (port 4475), dans Chromium à 360 × 640 ; effacée à la fin | comptes `@recette.invalid`, établissements `[Exemple]` (lot B des retours du 03/12 : refuser, quitter, dernier responsable) | mêmes verrou et gardes ; dossier de construction temporaire |
| `node outils/recette/exercice-utilisateurs.mjs` | pile éphémère `ntanova-recette-source`, arrêtée à `20261204100000` puis migrée ; effacée à la fin | comptes `@recette.invalid`, établissements `[Exemple]`, un facteur TOTP fictif (lot C des retours du 03/12 : « Utilisateurs », refus, origine d'un relais, activation) | mêmes verrou et gardes ; aucun navigateur |
| `node outils/recette/exercice-propositions.mjs` | pile éphémère `ntanova-recette-source`, arrêtée à la migration d’avant les propositions, puis migrée ; effacée à la fin | comptes `@recette.invalid`, établissements `[Exemple]` | mêmes verrou et gardes |
| `node outils/recette/exercice-relecture.mjs` | pile éphémère `ntanova-recette-source` avec toutes les migrations du dépôt ; le site construit contre elle (dont une construction volontairement échouée), servi par Wrangler (port 4473) ; effacée à la fin | comptes `@recette.invalid`, établissements `[Exemple]`, constructions dans un dossier temporaire | mêmes verrou et gardes ; l’origine publique de la pile réglée en SQL sur `http://127.0.0.1:4473` |
| `node outils/recette/exercice-relecture.mjs --lot-2` | pile éphémère `ntanova-recette-source`, arrêtée à la migration d’avant la relecture, puis migrée ; la projection publique lue par l’API à la place d’une construction ; retour arrière puis migration rejouée ; effacée à la fin | comptes `@recette.invalid`, établissements `[Exemple]` | mêmes verrou et gardes ; ni construction ni Wrangler |
| `node outils/recette/exercice-suivi-correction.mjs` | pile éphémère `ntanova-recette-source` avec toutes les migrations du dépôt ; deux sites construits contre elle, servis par Wrangler : « production » (port 4481, l’origine publique) et « essai » (port 4482) ; Chromium à 360 × 640, l’espace école ouvert sur l’essai ; `https://ntanova.com` aiguillé vers le serveur « production » dans le navigateur, rien ne part en ligne ; effacée à la fin | comptes `@recette.invalid`, établissements `[Exemple]`, constructions dans un dossier temporaire | mêmes verrou et gardes ; captures facultatives (`NTANOVA_RECETTE_CAPTURES`) |
| `node outils/recette/exercice-suivi-correction.mjs --lot-d` | pile éphémère `ntanova-recette-source`, arrêtée à la migration d’avant le lot D, puis migrée ; la projection publique lue par l’API à la place de chaque construction, gardée pour « production » et pour « essai » ; l’école agit par l’API ; effacée à la fin | comptes `@recette.invalid`, établissements `[Exemple]` | mêmes verrou et gardes ; ni construction, ni Wrangler, ni navigateur |
| `node outils/recette/exercice-page-publiee.mjs` | pile éphémère `ntanova-recette-source` avec toutes les migrations du dépôt ; les adaptateurs (`src/infra/supabase/catalogue.ts`, `src/infra/supabase/espace-ecole.ts`) chargés par jiti, avec la clé publishable et de vraies sessions de la pile ; effacée à la fin | établissements `[Exemple]`, quatre comptes `@recette.invalid` (administration, directrice, autre école, sans mandat) | mêmes verrou et gardes ; ni construction, ni Wrangler, ni navigateur : une lecture de la projection tient lieu de page construite |
| `node outils/recette/exercice-mot.mjs` | pile éphémère `ntanova-recette-source` avec toutes les migrations du dépôt ; trois constructions contre elle, servies par Wrangler (port 4483, l’origine publique réglée en SQL) ; rien ne part en ligne ; effacée à la fin | trois comptes `@recette.invalid` (administration, responsable d’établissement, mandat de site), deux établissements `[Exemple]`, constructions dans un dossier temporaire | mêmes verrou et gardes ; pas d’écran école (l’éditeur est éprouvé sur le faux serveur, `tests/parcours/ma-page-mot.spec.ts`) ; `--captures <dossier>` photographie la fiche servie de Plateau avec le Chromium de Playwright |
| `node outils/recette/exercice-publication.mjs` | pile éphémère `ntanova-recette-source` avec toutes les migrations du dépôt ; des constructions contre elle (fichiers seuls, puis avec la publication ciblée), servies par Wrangler (port 4491, inspecteur 9491, l’origine publique réglée en SQL) ; la base n’est lue qu’à travers un relais local (port 4492) qui la compte, la ralentit, la retient ou la coupe, et peut perdre un accusé ; aucun appel de publication : les décisions écrivent leurs intentions, relevées toutes les 15 s (environ 15 minutes) ; effacée à la fin | comptes `@recette.invalid` (administration, directrice), cinq établissements `[Exemple]`, constructions dans un dossier temporaire et dans `.publication/` | mêmes verrou et gardes ; ni `dist/` ni la base en ligne ne sont touchés ; `--mesures <fichier>` garde les chiffres, `NTANOVA_JOURNAL=<fichier>` le journal de Wrangler |
| `node outils/recette/donnees-laravel.mjs` | pile éphémère `ntanova-recette-source` avec toutes les migrations du dépôt, reconstruite deux fois depuis zéro ; effacée à la fin, sauf `--garder` | comptes `@recette.invalid` (Ada administratrice, Rémi relais actif, Rose directrice responsable aux Palmiers et secrétaire qui tient la page de Mpita aux Manguiers), deux établissements `[Exemple]` dont un à deux sites, l’établissement du catalogue fictif de Laravel (deux campus publiés, un brouillon), le rôle de lecture `ntanova_laravel_lecture` | mêmes verrou et gardes ; refus si la base n’est pas vide ; aucun projet distant, serveur étranger ni extension réseau ; même empreinte des données d’une reconstruction à l’autre ; `--tests` joue aussi pgTAP |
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
outils/recette/pile-ephemere.sh vider source 20261201200000   # le même, arrêté à cette migration
outils/recette/pile-ephemere.sh migrer source       # les migrations suivantes, sur les données en place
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

## La double vérification et la CSP (lot 0, volet 3)

`node outils/recette/exercice-mfa.mjs` se lance à la main, jamais en CI. Sur une pile éphémère neuve, où TOTP est ouvert (`supabase/config.toml`), il calcule lui-même les codes (RFC 6238) et prouve par l'API et Storage : exigence éteinte sans effet ; activation refusée sans deux facteurs, puis accordée par la maintenance ; administrateur en `aal1` refusé, en `aal2` servi, aussi par son appareil de secours ; compte ordinaire en `aal2` refusé ; rôle retiré pendant une session ; service refusé ; maintenance ouverte ; perte des facteurs, récupération, jeton encore valide et renouvellement refusés, nouvel enrôlement. Puis il construit le site contre la pile, le sert par Wrangler avec sa CSP et vérifie dans Chromium l'en-tête reçu, Google (script et cadre ; Google refuse ensuite l'origine de la recette, non déclarée), l'administration (vérification, appareil de secours, photo signée), le relais (photo, position), la carte et un message envoyé à la base, sans aucune violation. Il rejoue enfin le retour arrière SQL : refusé avec l'exigence active, sans la ligne du réglage, sans sa table ; accordé une fois l'exigence éteinte ; puis, sur cette base d'avant la migration, une administratrice déjà enrôlée saisit son code dans le navigateur et atteint le tableau de bord.

L'exercice de reprise (`exercice-restauration.mjs`) sauvegarde une source où l'exigence `aal2` est active : la cible récupère l'exigence, pas les facteurs ; l'administratrice rouverte est refusée en `aal1` jusqu'à son réenrôlement sur la cible.

Ce que le faux serveur vérifie en plus, à chaque CI : `tests/parcours/csp.spec.ts` (en-tête et aucune violation sur les pages qui exécutent du code) et `tests/parcours/double-verification.spec.ts` (les écrans). La connexion Google de bout en bout ne se vérifie que sur essai, la seule origine déclarée.

## Les comptes (lot 1 SaaS, ticket 254)

`node outils/recette/exercice-comptes.mjs` se lance à la main, jamais en CI. Il borne les migrations disponibles à `20261201220000` pour garder l’exercice rejouable après les lots suivants. Il remet ensuite la pile éphémère à la migration d’avant le lot (`20261201200000`), y inscrit des relais par l’ancien déclencheur (administratrice, actif avec un relevé envoyé par l’API, suspendue, en attente), puis applique la migration sur ces données. Il prouve par la vraie API :

- **Rien ne bouge pour un relais existant** : statut, secteur, dates, prénom, identifiant Google, adresse gardée et relevés ; chacun reçoit son profil. Le relais actif relit et envoie ; la suspendue reste suspendue et n’envoie rien.
- **Livrée éteinte** : un compte neuf est encore inscrit relais en attente, ce que le client d’avant attend.
- **Le profil** : chacun lit le sien et change son nom ; refus de lire ou changer celui d’un autre, d’en créer, d’en effacer, de réécrire l’identifiant ; un visiteur n’a rien ; la bascule n’existe pas pour l’API.
- **Candidature exigée** (maintenance) : un compte neuf n’a que son profil et aucun droit relais (relevé, secteur, photo) ; sa demande, deux fois puis deux appels simultanés, donne une seule ligne en attente ; l’administration l’active.
- **Levée**, puis **retour arrière SQL** : refusé tant que la candidature est exigée ; appliqué, il garde relais et relevés ; la migration se rejoue ensuite sur ces données.

La connexion Google n’y est pas exercée : l’identifiant Google lu chez Auth (`auth.identities`) est éprouvé par pgTAP (`lot_1_comptes.supabase.test.sql`).

## Les mandats d’école (lot 1 SaaS, ticket 254)

`node outils/recette/exercice-mandats.mjs` se lance à la main, jamais en CI. Il borne les migrations à `20261201230000`, remet la pile éphémère à la migration d’avant (`20261201220000`), y pose trois établissements fictifs (les Palmiers, un site ; les Manguiers, plusieurs sites ; le Fleuve) et des comptes ouverts par Auth, puis applique la migration sur ces données. Il prouve par la vraie API :

- **Rien ne bouge** à la migration : sites, établissements, profils et relais identiques ; aucun mandat.
- **L’invitation** : un visiteur et un compte ordinaire n’invitent personne ; le jeton est rendu une fois, son empreinte seule est gardée ; un lien transféré est refusé et attend toujours la bonne personne ; cinq acceptations simultanées ouvrent un seul mandat ; une invitation échue ou annulée est refusée (HTTP 410).
- **Les périmètres** : un site, un établissement, rien chez une autre école, jamais les frais ; par la table, chacun ne lit que ses mandats ; un responsable d’établissement ne rattache pas un site et n’écrit pas sa fiche.
- **La session ouverte** : suspendre, rétablir, retirer valent dès l’appel suivant, avec le même jeton ; les autres mandats demeurent ; un relais qui est aussi responsable garde deux droits indépendants.
- **Le périmètre suit le site, en concurrence** : une acceptation lancée pendant un rattachement tenu ouvert attend, puis voit l’invitation tombée ; un rattachement lancé pendant une acceptation tenue ouverte attend, puis retire le mandat qui vient de s’ouvrir. Le seul site des Palmiers rattaché, l’établissement disparaît et son historique reste lisible à son nom. L’écriture directe de l’administration sur `campuses` suit la même règle.
- **Le retour arrière SQL** : refusé tant que l’historique n’est pas gardé hors de la base et dit ; appliqué, il laisse sites et établissements tels quels ; la migration se rejoue.

La restauration est rejouée pour les mandats par `exercice-restauration.mjs` : chaque mandat de la copie est retiré, l’actif devient candidat, les invitations en attente sont annulées ; un mandat retiré après la sauvegarde ne revient pas ; un mandat prouvé se rouvre en un mandat neuf (`rouvrir-un-acces.sql`, `-v droit=mandat -v mandat=<id>`) ; un ancien lien d’invitation ne rouvre rien. Les gestes simultanés dans la base : `supabase/tests/lot_1_mandats_concurrence.test.sql` (vraies connexions, données retirées à la fin).

## La session école (lot 1 SaaS, ticket 254)

`node outils/recette/exercice-session-ecole.mjs` se lance à la main, jamais en CI. Sur une pile éphémère neuve, il pose deux établissements fictifs (les Palmiers, un site ; les Manguiers, deux sites), une administratrice, une directrice, un secrétaire et un relais actif ; l’administratrice invite par l’API. Il construit le site contre la pile, le sert par Wrangler et prouve dans Chromium, sur `/mon-ecole/` :

- **Les en-têtes** : `Cache-Control: no-store`, `Referrer-Policy: no-referrer`, `noindex`, la CSP qui nomme la base.
- **Le jeton d’invitation** : retiré de l’adresse dès l’arrivée ; dans aucune adresse ni aucun référent de requête, seulement dans le corps de `accept_school_invitation` ; ni lui, ni la session de l’école, ni l’adresse de la personne dans un stockage du navigateur (IndexedDB, `localStorage`, `sessionStorage`).
- **L’invitation** : un lien transféré refusé, toujours en attente pour la bonne personne ; « Changer de compte » puis l’acceptation ; ce que l’accès permet, relu par la base ; un nouveau lien ouvert dans l’onglet déjà connecté.
- **La session ouverte** : suspendre, rétablir, retirer par l’API ; l’écran le voit au retour et avant un geste, avec le même jeton.
- **Le téléphone partagé** : un relais connecté avec une fiche en brouillon ; la directrice puis le secrétaire sur le même navigateur, chacun ses accès ; après « Se déconnecter », la session est close chez Supabase Auth (renouvellement refusé) ; un autre onglet ne reprend pas la session et se ferme avec une déconnexion ; le retour arrière demande une nouvelle connexion ; la coupure de réseau bloque les gestes ; la session et la fiche du relais restent identiques.

Google n’y est pas joué : son script est remplacé par un bouton d’essai et la réponse de Supabase Auth à `grant_type=id_token` par celle, réelle, d’une connexion par mot de passe de l’identité d’essai. Le client, ses jetons, PostgREST et la base sont les vrais. La connexion Google de bout en bout et le vrai téléphone restent à vérifier sur essai ; D5 (le mode de connexion) reste ouvert. Le faux serveur rejoue les mêmes parcours à chaque CI (`tests/parcours/mon-ecole.spec.ts`), avec en plus l’expiration de la session.

## Les propositions de page (lot 2 SaaS, ticket 258)

`node outils/recette/exercice-propositions.mjs` se lance à la main, jamais en CI. Il borne les migrations à `20261202100000`, remet la pile éphémère à la migration d’avant (`20261201230000`), y pose trois établissements fictifs dont les sites ont horaires et langues sous une seule provenance, puis applique la migration sur ces données. Il prouve par la vraie API :

- **La reprise** : horaires, langues, ancienne paire et date de mise à jour des sites identiques ; la provenance reprise rubrique par rubrique, pour une rubrique remplie seulement ; livrée ouverte, sans proposition. Par l’API, `set_campus_profile` qui change les langues seules ne redate pas les horaires ; un mandat ne l’appelle pas.
- **Les droits** : un visiteur (401), un compte sans mandat, une autre école, un autre site (403) ne lisent ni ne proposent ; le responsable d’établissement propose sur ses trois sites ; la table n’est pas exposée.
- **L’envoi** : cinq envois simultanés du même identifiant font une proposition ; un autre identifiant pour la même rubrique est refusé (409, `23505`) ; une fiche changée entre la lecture et l’envoi aussi (409, `PT409`) ; rien qui change (400). La fiche ne bouge pas.
- **Retirer, suspendre, retirer le mandat** : un autre compte ne retire pas (404) ; les entrées suspendues par l’administration seule (423), un envoi déjà reçu se rejouant encore ; le mandat retiré vaut avec le même jeton, la proposition reçue reste à traiter.
- **Le périmètre, en concurrence** : un envoi lancé pendant un rattachement tenu ouvert attend, puis voit le site parti, et la proposition déjà envoyée passe « à revérifier » ; un rattachement lancé pendant un envoi tenu ouvert attend, puis renvoie la nouvelle proposition en vérification.
- **Le retour arrière SQL** : refusé tant que l’historique n’est pas gardé et dit ; appliqué, il laisse horaires, langues et ancienne paire ; `set_campus_profile` d’avant sert l’administration ; la migration se rejoue.

Le faux serveur rejoue l’écran à chaque CI (`tests/parcours/mon-ecole.spec.ts`, « Ma page ») : double appui, réponse perdue rejouée, fiche changée, entrées suspendues, plusieurs sites, accès retiré pendant la saisie. La relecture NTanova, la révision constatée à l’adresse publique et l’échec de construction relèvent de la deuxième PR du lot.

L’exercice de restauration recrée également une cible contenant le réglage de vitrine livré par la migration. Après import, une proposition envoyée et une proposition déjà acceptée sans publication reviennent en vérification. La remise en service du catalogue et le traitement des propositions restent deux gestes distincts.

### De la relecture à la fiche servie

L’exercice a deux scénarios, parce que le code construit exige le schéma de son temps : depuis `20261206100000`, il refuse un catalogue sans les équipements servis.

- `node outils/recette/exercice-relecture.mjs`, le site actuel : la pile porte toutes les migrations du dépôt. L’exercice construit et sert la fiche avec Wrangler. Une construction échouée garde l’ancienne révision et la proposition en attente. Après transfert, une nouvelle construction reprend les horaires antérieurs aux corrections à revérifier.
- `node outils/recette/exercice-relecture.mjs --lot-2`, la recette historique du lot 2 : la migration s’applique sur des établissements fictifs existants, le même parcours lit la projection publique que la construction lit (`public_campuses`, clé publiable). Le retour SQL garde les horaires encore publiables et leur provenance, puis la migration se rejoue. Une pile à jour ne peut plus défaire le lot 2 : les migrations suivantes en dépendent.

Le scénario de restauration vérifie aussi la projection après republication de la fiche.

La mise en ligne réelle réutilise le workflow existant. Si le périmètre d’un site change pendant une livraison, écarter la construction commencée avant ce geste et repartir du catalogue relu. Vérifier la révision servie à l’adresse canonique avant d’avertir l’école. Sur la base partagée, l’origine du constat est celle du site public de production.

### Le suivi d’une correction jusqu’à la fiche publique (lot D des retours du 03/12)

L’exercice a deux scénarios, pour la même raison que celui de la relecture : depuis `20261206100000`, le code construit refuse un catalogue sans les équipements servis, donc une pile arrêtée au lot D ne se construit plus.

- `node outils/recette/exercice-suivi-correction.mjs`, le site actuel : la pile porte toutes les migrations du dépôt. Deux sites construits contre elle tiennent lieu de production et d’essai. Dans Chromium, l’école envoie sa correction depuis « Ma page », ouverte sur l’essai, et la suit dans « Suivi ». Une construction échouée et une révision servie sur l’essai seulement laissent la correction en attente. La production sert ensuite la révision acceptée : la correction passe « en ligne » avec le moment de construction lu dans la page, et « Voir la page publique » mène à l’origine de production. La fiche retirée, la correction remplacée et le site jamais publié sont aussi joués. Lot C1 (reprise du 05/12) : sur un troisième site, A est servie, NTanova enregistre C au catalogue sans reconstruire, l’école propose B (horaires depuis « Ma page », équipements par l’appel de la rubrique) et NTanova l’accepte. « Ma page » lit la fiche servie (`data-horaires-servis`, `data-equipements-servis`) : A pour les familles et B en attente, jamais C donnée pour la page ; une fiche illisible se dit et le suivi reste ; après reconstruction, B est dans la page servie, constatée, et « Ma page » le lit.
- `node outils/recette/exercice-suivi-correction.mjs --lot-d`, la recette historique du lot D : la migration s’applique sur une correction déjà constatée par l’appel d’avant, sans moment de construction inventé. À la place de chaque construction, l’exercice lit la projection publique, comme la construction (`public_campuses`, clé publiable). Le moment de cette lecture sert de moment de construction. Sans site construit, il n’y a pas d’écran : l’école agit par les appels de « Ma page », et ce qu’elle lit n’est prouvé que dans le scénario du site actuel. La migration ne change rien à ce que rend `my_page_proposals`.

### La version publiée lue par « Ma page » (lot C1 de Mon école)

`node outils/recette/exercice-page-publiee.mjs` se lance à la main, jamais en CI. « Ma page » montre à la direction la version publiée de son site : `PortVitrineEcole.pagePubliee`, branché sur `creerCatalogue(...).ecoleDuSite(site)`, la correspondance de la construction bornée à un site, avec les droits d’un visiteur. Sur une pile éphémère neuve, l’exercice pose deux écoles `[Exemple]` : l’une a un site publié (fiche confirmée, frais confirmés, mot de la direction, logo de l’établissement) et un site en brouillon, l’autre un site publié. Il appelle l’adaptateur lui-même et prouve : le site publié est rendu avec son nom de site, son mot de la direction, ses frais et le logo de son établissement, rien de l’autre école ; le brouillon, un site inconnu et un identifiant qui n’est pas un uuid ne rendent rien ; aucun numéro du brouillon dans aucune réponse.

Il rejoue ensuite le circuit d’une correction, horaires puis équipements et services, par la vraie API. L’école propose par l’adaptateur de Mon école lui-même, avec une vraie session de la pile (seule la connexion Google est remplacée par `setSession`) ; ce qu’elle lit passe par `blocsDesCircuits` (`src/modele/apercu-page.ts`), la fonction de l’écran, sans page servie (aucune construction ici). L’exercice prouve : après l’envoi, « Correction proposée » ; après `decide_page_proposal`, la projection porte B avec une révision nouvelle, le constat d’une lecture d’avant (révision de A) laisse la correction « acceptée » et l’école lit B « Acceptée, en attente de mise en ligne », sans qu’aucune valeur soit donnée pour la page ; une nouvelle lecture de la projection donne la révision acceptée, son constat met la correction en ligne. Les refus : un compte d’une autre école et un compte sans mandat ne lisent ni la page ni le suivi du site, n’envoient rien (par l’API et par l’adaptateur), et ni eux ni la directrice ne décident ; rien ne change au catalogue. Ce que montre « Ma page » face à une page réellement construite et servie (A servie, C au catalogue, B acceptée) est prouvé par `exercice-suivi-correction.mjs`.

### Le mot de la direction proposé par l’école (lot C2-a, ticket 288)

`node outils/recette/exercice-mot.mjs` se lance à la main, jamais en CI. Sur une pile éphémère neuve qui porte toutes les migrations, il passe d’abord pgTAP du mot, de sa concurrence et des droits. Il pose deux établissements `[Exemple]` : l’un a deux sites, Plateau (publiée et confirmée par la direction) et Mpita (publiée, non confirmée), et un mot recueilli par NTanova ; l’autre a un seul site, publié et non confirmé, sans mot. De vraies constructions, servies par Wrangler, tiennent lieu de page publique. L’exercice prouve : seule la fiche confirmée sert le mot, sa révision (`data-revision-mot`) et le texte affiché (`data-mot-servi`) ; un mandat de site lit le mot sans pouvoir le proposer (42501) ; un mandat d’établissement propose depuis le site non confirmé, un second envoi depuis l’autre site est refusé (23505), l’envoi rejoué ne fait qu’une proposition ; la file de l’administration montre le mot du catalogue et les pages ; l’acceptation écrit l’accord privé daté du jour d’envoi à Brazzaville, au canal « espace école », avec le rôle et la fonction du mandat ; avant reconstruction, la fiche sert l’ancien texte et le constat laisse la proposition « acceptée » ; un constat sur la fiche non confirmée est refusé (PT409) ; après reconstruction, le nouveau texte et la révision acceptée sont servis, la proposition passe « en ligne » ; l’établissement sans page confirmée voit sa proposition acceptée sans que rien paraisse, et elle ne passe jamais « en ligne ». Avec `--captures <dossier>`, il photographie la fiche servie de Plateau à 375 et 1 280 px à la première construction, après l’acceptation (ancien texte) et après la reconstruction (nouveau texte).
