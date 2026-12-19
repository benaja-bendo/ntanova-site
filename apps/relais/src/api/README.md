# `src/api/` : le patron « dépôt » (port et pilotes)

L'application n'appelle **que** `contrats.ts`. Un pilote implémente ce contrat pour un serveur ; `index.ts` choisit le pilote
selon `VITE_API_DRIVER`.

```text
contrats.ts       PortSession, PortRelais, Api (les opérations et la route REST de chacune)
index.ts          obtenirApi() : choisit et charge le pilote à la demande
commun/           ce que les pilotes partagent (stockage de la session dans IndexedDB)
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

## Le contrat REST du pilote Laravel (`/api/v1`)

Jeton porté par `Authorization: Bearer <jeton>`. Les lectures rendent du JSON de la forme des types de `src/domain/types.ts`
(camelCase) ; les erreurs rendent `{ "code"?: string, "message": string }`.

| Opération                    | Route                                  | Réponse                                                                                                                  |
| ---------------------------- | -------------------------------------- | ------------------------------------------------------------------------------------------------------------------------ |
| `connecterAvecGoogle`        | `POST /auth/google` `{ jeton, nonce }` | `{ jeton, utilisateur: { id, email } }` (sans jeton)                                                                     |
| `deconnecter`                | `POST /auth/deconnexion`               | 204 (le jeton est révoqué)                                                                                               |
| `etat`, `monProfil`          | `GET /moi`                             | `Profil` ; 401 si le jeton est mort                                                                                      |
| `devenirRelais`              | `POST /moi/candidature-relais`         | `{ statut }`                                                                                                             |
| `monLot`                     | `GET /moi/lot`                         | `Lot` ou `null`                                                                                                          |
| `lieuxConnus`                | `GET /moi/lieux-connus`                | `EcoleProche[]`                                                                                                          |
| `ecolesDuPays`               | `GET /moi/ecoles-du-pays`              | `EcoleDuPays[]`                                                                                                          |
| `zonesOuvertes`              | `GET /zones-ouvertes`                  | `string[]`                                                                                                               |
| `mesReleves`                 | `GET /moi/releves`                     | `ReleveRecu[]`                                                                                                           |
| `mesPhotos`                  | `GET /moi/releves/{id}/photos`         | `PhotoRecue[]`                                                                                                           |
| `adresseDeVignette`          | `GET /vignettes/{chemin}`              | `{ adresse: string \| null }`                                                                                            |
| `mesMissions`                | `GET /moi/missions`                    | `EcoleACompleter[]`                                                                                                      |
| `missionPasPu`               | `POST /moi/missions/{id}/pas-pu`       | `{ motif, note }` → 204                                                                                                  |
| `maPaie`                     | `GET /moi/paie`                        | `MaPaie`                                                                                                                 |
| `monNumeroDePaie`            | `GET /moi/numero-de-paie`              | `NumeroDePaie` ou `null`                                                                                                 |
| `enregistrerMonNumeroDePaie` | `PUT /moi/numero-de-paie`              | `{ operateur, numero, titulaire }` → 204                                                                                 |
| `envoyerReleve`              | `POST /releves`                        | 201 « reçu » ; **409** (ou `{reponse:"deja_recu"}`) rejeu                                                                |
| `envoyerPhoto`               | `PUT /photos/{releve}/{photo}`         | corps brut (octets), type = MIME ; en-têtes `X-Photo-Role`, `-Pris-Le`, `-Largeur`, `-Hauteur`, `-On-Y-Voit` ; 201 / 409 |
| `envoyerContact`             | `POST /contacts`                       | 201 / 409                                                                                                                |
| `signalerErreur`             | `POST /erreurs`                        | 201 / 409                                                                                                                |

Statuts d'erreur : **401** session perdue · **403 / 422** refus (rejouer ne sert à rien) · **409** déjà reçu · le reste, une
panne : la fiche reste en file.

Le serveur doit aussi autoriser l'origine de l'application (CORS) pour `Authorization` et `Content-Type`.
