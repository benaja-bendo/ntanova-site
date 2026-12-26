# `src/api/` : le patron « dépôt » (port et pilotes)

L'application n'appelle **que** `contrats.ts`. Un pilote implémente ce contrat pour un serveur ; `index.ts` choisit le pilote
selon `VITE_API_DRIVER`.

```text
contrats.ts       PortSession, PortRelais, Api (les opérations et la route REST de chacune)
index.ts          obtenirApi() : choisit et charge le pilote à la demande
commun/           stockage commun aux pilotes historiques uniquement
supabase/         pilote Supabase (RPC, stockage de fichiers)
laravel/          pilote HTTP pour l'API Laravel
faux/             serveur fictif en mémoire, pour travailler et tester
```

## Ajouter un pilote

1. Un dossier `src/api/<nom>/` dont `index.ts` rend une `Api` (`session` + `relais`).
2. Une ligne dans `PILOTES` (`index.ts`) et la valeur dans `config/env.ts`.
3. Traduire les échecs du serveur en trois erreurs de `@/domain/erreurs` (la file d'envoi n'en connaît pas d'autres) :
   - `ErreurReseau` : pas de réponse (la fiche reste en file) ;
   - `ErreurSession` : la session est perdue (le relais se reconnecte) ;
   - `ErreurRejet(code, message)` : le serveur refuse, rejouer ne sert à rien (la fiche sort de la file avec ce message) ;
   - toute autre `Error` : une panne dont on ne sait rien (la fiche reste en file, les essais sont comptés).
4. Un envoi rejoué répond « déjà reçu » : `Reponse = 'recu' | 'deja_recu'`.

## Le contrat du pilote Laravel

La construction par `node outils/espaces/construire-relais.mjs` à la racine lie directement `@/api` au pilote Laravel. Sa sortie `dist-laravel` reste distincte du dossier `dist` utilisé par les tests sur faux serveur. Aucun fichier de configuration utilisateur ni autre pilote ne participe à cette construction. L’API répond sous `/api/v1` sur l’origine de la collecte. La connexion passe par le compte personnel du site. La session du navigateur utilise un cookie propre à l’hôte, inaccessible à JavaScript. Le client conserve en mémoire la preuve CSRF. Les écritures de collecte précisent l’auteur attendu dans `X-Relais-Auteur`.

| Opération                                          | Réponse utile                                                                                                      |
| -------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------ |
| `GET /moi`                                         | Identifiant, nom affiché, statut actif, liens, preuve CSRF et référence non authentifiante de la connexion.        |
| `GET /auth/etat`, `POST /auth/deconnexion`         | Vérification puis fermeture de la connexion indiquée. Une fermeture en attente vise exclusivement cette référence. |
| `GET /moi/lieux-connus`, `GET /moi/ecoles-du-pays` | Positions et index des écoles publiées, limités aux champs nécessaires.                                            |
| `GET /moi/ecoles-a-completer`                      | Pages en ligne sans photo, repère ou position, sans compte ni désaccord. Rien de plus que la page publique.        |
| `GET /moi/releves`                                 | Suivi de l’auteur, avec confirmation d’arrivée du contact. Le numéro de direction reste privé.                     |
| `GET /moi/releves/{id}/photos`                     | Adresses sur le même hôte. La lecture de chaque fichier revérifie le droit de l’auteur.                            |
| `POST /releves`, `POST /contacts`                  | Données JSON, un identifiant par envoi.                                                                            |
| `PUT /photos/{releve}/{photo}`                     | Octets en corps brut. Type MIME, rôle, prise de vue, dimensions et sujets en en-têtes.                             |
| `POST /erreurs`                                    | Identifiant, code et version uniquement.                                                                           |

201 et `recu` confirment la création. 200 et `deja_recu` confirment un rejeu identique. Un conflit 409, une validation 422 ou un objet inaccessible gardent une explication sur la fiche. Une réponse ambiguë laisse la fiche en attente. L’expiration de la session, le changement de compte et la suspension arrêtent l’envoi.

La liaison locale ne porte que l’auteur et la référence de la connexion, ou une fermeture à confirmer. Les fiches restent dans IndexedDB avec leur auteur. Le service worker garde les ressources publiques nécessaires à l’application. Les écritures sont déclenchées par l’application ouverte, jamais par un traitement anonyme. Missions, paie et candidature depuis le relais sont hors du pilote. La candidature se fait dans « Mon compte ».

Après une première connexion, l’accueil avertit tant que le service worker ne contrôle pas encore la page. Pour essayer une coupure, attendre aussi la fin de la première synchronisation.

Si ce navigateur a ouvert la collecte, la déconnexion en ligne depuis le site ou École passe brièvement par l’origine Relais. Un avis valable deux minutes permet de verrouiller la liaison correspondante et de prévenir les onglets ouverts. Il ne donne aucun droit de lecture. Une autre connexion sur le même appareil garde sa liaison. Si le navigateur est fermé avant ce passage ou si l’appareil est isolé du réseau, vérifier le verrouillage dans Relais avant de prêter l’appareil. Au retour, le serveur contrôle de nouveau les droits avant tout envoi.
