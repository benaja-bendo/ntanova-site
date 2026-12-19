# @ntanova/relais

L'application des relais NTanova : une PWA React (Vite, TypeScript) qui relève les écoles sur le terrain, **même sans réseau**.
Issue de l’espace relais d’Astro, elle possède sa propre construction, son service worker et son adresse.
Dans le pilote Laravel, le compte personnel ouvre la collecte. Les missions et la paie restent hors de cet essai.

## Lancer

```bash
nvm use                      # Node 24
pnpm install                 # à la racine du dépôt (espace de travail pnpm)
cp apps/relais/.env.example apps/relais/.env
pnpm --filter @ntanova/relais dev:faux   # faux serveur : données fictives, aucun compte, http://localhost:5174
pnpm --filter @ntanova/relais dev        # le pilote choisi par VITE_API_DRIVER (Supabase par défaut)
```

Seules des valeurs **publiques** vont dans `.env` (la clé `publishable` de Supabase). Jamais la clé `secret`, jamais un mot de
passe de base.

## Vérifier

| Commande             | Ce qu'elle fait                                                                           |
| -------------------- | ----------------------------------------------------------------------------------------- |
| `pnpm verif`         | format, lint (frontières), types, tests unitaires, construction                           |
| `pnpm test`          | Vitest : règles du domaine, pilotes, garde-fous hors ligne                                |
| `pnpm test:parcours` | Playwright (Android 360 px) sur la construction avec le faux pilote, service worker actif |

## Architecture

```text
src/
  domain/      TypeScript pur : schémas, listes fermées, règles, types, erreurs. Ne dépend de rien.
  api/         Le patron « dépôt » : contrats.ts (les ports) + un pilote par serveur (supabase, laravel, faux).
  stores/      Zustand : session, synchronisation (file d'envoi). Parlent à l'API par le contrat seulement.
  services/    File d'envoi, photos (allègement), position, actions sur les fiches.
  db/          Dexie (IndexedDB `ntanova-relais`) : fiches, mémoire, journal d'erreurs. Versions sans trou.
  hooks/       useRequete (Dexie live), useEnLigne, useCycleDeSynchro, useSessionPartagee.
  features/    Un dossier par écran : missions, ajouter (3 étapes + bonus), fiches, paie, compte, aide, auth.
  components/  ui/ (shadcn), shared/ (formulaire, choix), relais/ (cadre, états, carte).
  pwa/         Mise à jour du service worker : une nouvelle version attend que le relais recharge.
  app/         router.tsx (routes à `#`) et Garde.tsx (connexion, ouverture, compte en attente).
```

Les frontières sont gardées par ESLint (`eslint.config.js`) : `domain/` ne dépend de rien ; seul `api/supabase/` connaît
`@supabase/*` ; l'interface n'importe jamais un pilote, seulement `@/api`.

### Utiliser Laravel en local

Depuis la racine du dépôt, construire avec `node outils/espaces/construire-relais.mjs`. Le serveur local des trois espaces sert ce paquet à la racine de l’hôte relais avec son [API Laravel](src/api/README.md). L’aide y est intégrée et les missions et paiements ne sont pas ouverts.

### Ce qui ne s'affaiblit jamais (comme sur le site Astro)

- Chaque envoi porte un identifiant créé sur le téléphone : « reçu » ou « déjà reçu » si le contenu est identique. Jamais d'`upsert`.
- Ordre d'une fiche : relevé, contact, photos. La file ne se bloque jamais ; une fiche refusée ne retient pas les suivantes.
- Photos lues en mémoire avant l'envoi, sous 200 Ko ; l'enseigne seule est obligatoire ; jamais d'enfant.
- Fiches et photos dans IndexedDB, **jamais** `localStorage` (`tests/unitaires/hors-ligne.test.ts` le garde).
- Chaque fiche porte le compte de son relais. « Se déconnecter » n'efface aucune fiche.
- Hors ligne : le service worker précharge toute l'application ; « trois fiches hors ligne, le réseau revient, tout est parti »
  est un parcours critique (`tests/parcours/relais.spec.ts`).

### Le faux serveur

`VITE_API_DRIVER=faux` : un serveur en mémoire gardé dans `localStorage` (clé `ntanova-faux-serveur`). Réglages d'essai dans
`localStorage` : `ntanova-faux-latence`, `-statut`, `-sans-secteur`, `-panne-lecture`, `-panne`, `-rejet` (`code|message`),
`-reseau-photo`, `-vignette`, `-mission`. Voir `src/api/faux/etat.ts`.

## Hors du périmètre

- Avec le pilote historique, le guide du relais (page statique de ntanova.com) n'est pas copié : l'écran « Aide » y renvoie (`VITE_GUIDE_URL`).
- Les en-têtes de sécurité (CSP) se posent à l'hébergement ; l'ancien `outils/csp.mjs` est propre au site Astro.
