# La recette isolée (lot 0, ticket 248, 01/12/2026)

Essai (`essai.ntanova.com`) et production lisent **la même base**. Une écriture de recette n'y va jamais : elle vise le faux serveur, la pile locale ou la pile éphémère, avec des données fictives. L'essai partagé ne sert qu'aux contrôles de lecture.

| Commande | Cible | Écrit ? | Garde |
| --- | --- | --- | --- |
| `pnpm verif:ci`, `pnpm test:parcours` | faux serveur (`PUBLIC_ADAPTATEUR=faux`), dans le navigateur | données fictives en mémoire | l'adaptateur faux est imposé par la commande |
| `pnpm test:constructions` | faux catalogue, dossier temporaire | fichiers jetables | idem |
| `pnpm base:tests` | pile locale de développement (Docker, ports 543xx) | chaque test dans une transaction annulée | `supabase test db` ne vise que la pile locale |
| `pnpm test:api-locale` | pile locale de développement | messages fictifs, retirés à la fin | refus si l'API n'est pas `127.0.0.1` |
| `node outils/recette/exercice-restauration.mjs` | **pile éphémère** `ntanova-recette` (ports 564xx), effacée à la fin | comptes `@recette.invalid`, données `[Exemple]` | refus si l'API ou la base ne sont pas `127.0.0.1:564xx` ; dossier de travail sans lien vers un projet distant |
| `outils/restaurer-la-base.sh` | la base nommée par `RESTAURATION_CIBLE` | remplace `public` et `prive` | `locale` exige `127.0.0.1` ; sinon la référence du projet doit se lire dans l'adresse |
| `pnpm test:en-ligne` | `ntanova.com`, `essai.ntanova.com` | **lecture seule** | aucune écriture dans ces contrôles |

**`pnpm dev` n'est pas une recette** : avec le `.env` d'exemple, il lit et écrit dans la base en ligne, sous le compte connecté. Pour essayer une écriture (administration, relais), utiliser le serveur local du fondateur (faux serveur) ou la pile éphémère.

## La pile éphémère

```bash
outils/recette/pile-ephemere.sh demarrer   # une seconde pile Supabase, ports 564xx, toutes les migrations du dépôt
outils/recette/pile-ephemere.sh etat       # ses adresses et ses clés de démonstration, locales
outils/recette/pile-ephemere.sh vider      # un projet neuf : base et comptes remis à zéro, migrations rejouées
outils/recette/pile-ephemere.sh arreter    # arrêtée et effacée
```

Elle a ses comptes, ses clés et sa base, aux versions de services de la pile de développement (celles du projet en ligne), sans jamais copier le lien vers le projet distant. La connexion par adresse et mot de passe n'y est ouverte que pour les comptes fictifs ; la pile de développement et le projet en ligne gardent Google seul.

## L'exercice de restauration

`node outils/recette/exercice-restauration.mjs` (à la main, jamais en CI ; `--garder` laisse la pile tourner) : cinq comptes fictifs, la vraie sauvegarde nocturne chiffrée pour une clé jetable, deux accès retirés après elle et notés hors de la base, un projet neuf, `outils/restaurer-la-base.sh`, le rapprochement compte par compte, puis les contrôles par la vraie API. La procédure : `supabase/schema.md`, « Les comptes et les droits ». Il demande Docker, `age` et les clients PostgreSQL 17 (`brew install age postgresql@17`).
