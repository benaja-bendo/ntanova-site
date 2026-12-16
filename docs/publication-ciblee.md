# La publication ciblée des pages d'école

Ce que fait le Worker de `src/publication/` et comment la mise en ligne l'emploie. Ticket 316. Aucun secret ici : les noms seulement.

## Ce que c'est

Le site reste un site statique construit depuis la base. La publication **ciblée** ajoute un Worker (Cloudflare) et son **registre** (un
Durable Object) qui recalculent la page d'une école quand elle change, sans attendre la construction suivante : horaires, retrait,
rétablissement, nom changé. Un retrait est servi à l'adresse **tout de suite** : la base confirme le droit de servir à chaque visite
(`PUBLICATION_DROITS=base`). Le registre relève, toutes les 15 secondes, la file `prive.publication_intentions` de la base.

## Deux Workers, jamais le même

| Worker | Adresse | Quand |
| --- | --- | --- |
| `ntanova-site-publication-essai` | `publication-essai.ntanova.com`, fermé aux moteurs de recherche | mise en ligne à la main, cible `essai-cible` |
| `ntanova-site` (production) | `ntanova.com` | seulement si la variable GitHub `PUBLICATION_CIBLEE_PRODUCTION` vaut `oui` |

`essai.ntanova.com` reste le site statique d'avant : la cible `essai-cible` ne le touche pas, ni la production. Sans la variable
`PUBLICATION_CIBLEE_PRODUCTION`, la mise en ligne est celle d'avant le lot, à l'identique. **Une fois la production déployée ainsi, ne
plus retirer la variable** : tout déploiement suivant doit porter la classe du registre.

## Les réglages

- Variable GitHub `PUBLICATION_PERIMETRE` : `fiches` (par défaut) ou `aucun`. Avec `fiches`, le Worker calcule les pages d'école, leurs
  ressources, leurs images et leurs anciennes adresses ; les listes, l'affiche et le QR restent construits (une mise en ligne ordinaire
  les met à jour après un retrait, un rétablissement ou un ajout). Avec `aucun`, il ne sert que les fichiers construits.
- Deux secrets du Worker, déposés avec `pnpm exec wrangler secret put <NOM> --name <worker>` et jamais par GitHub :
  `PUBLICATION_SECRET` (lire l'état sur `/_publication/etat`) et `PUBLICATION_RELEVE_JETON` (relever et clore les intentions).
  Un seul jeton est valable à la base à la fois (`prive.regler_releve_publication`, qui n'en garde que l'empreinte) : **un seul
  consommateur** de la file, l'essai ciblé ou la production. Changer le jeton ferme l'ancien ; rien ne se perd, la file attend.
- Une alarme du registre fait au plus 45 appels sortants (`PUBLICATION_APPELS_ALARME`, sous les 50 du forfait gratuit) et recalcule
  une page à la fois ; ce qui reste attend l'alarme suivante.

## Revenir en arrière

Le retour normal est `PUBLICATION_PERIMETRE=aucun`, **puis une nouvelle construction** (une mise en ligne), jamais un « Rollback » de version
dans Cloudflare : un Worker qui a créé son registre ne revient pas à une version qui n'en a pas. Reconstruire **avant** de passer à
`aucun` : sans cela, une école retirée depuis la dernière construction redevient visible (prouvé par `outils/recette/exercice-passage.mjs`).
Pour revenir au ciblé, supprimer la variable (le périmètre redevient `fiches`) et mettre en ligne de nouveau.

## Anciennes adresses

Ciblée : le Worker renvoie en `307` avec `Cache-Control: no-store`. `aucun` : la construction écrit une page « Cette page a une nouvelle
adresse » (200, renvoi sans JavaScript par la balise `refresh`). Il en va de même pour le nom changé d'une école et pour un doublon
fusionné dans l'école gardée. Une école retirée répond 404 sous son nom d'aujourd'hui comme sous ses anciens noms (y compris une école
renommée puis retirée). Limite connue du périmètre `fiches` : la fiche d'une école voisine garde l'ancien lien d'une école renommée jusqu'à la
construction suivante ; ce lien renvoie vers la nouvelle adresse.

## Une école ajoutée

Une première publication n'écrit aucune demande dans la file : elle attend la construction, comme avant. Entre deux constructions, la
première visite de sa page répond 503 pendant que le registre la recalcule, les suivantes la servent (200) ; les listes, le QR, l'affiche
et les écoles voisines ne la montrent qu'à la construction suivante (mesuré par `outils/recette/exercice-passage.mjs`).

Une école **rétablie** alors que la construction ne la contient pas (retirée avant elle) revient par la file : sa page est servie, mais ses
liens directs (contact, QR, image de partage) n'existent qu'à la construction suivante. À l'inverse, les liens directs d'une école
retirée (contact, contribution, QR, image de partage, lien court) se ferment avec sa page, avant comme après le retour à `aucun`.

## Outils

- `outils/surveiller-publication.ts` : l'état du registre en une commande (lecture seule), pour la surveillance.
- `outils/recette-en-ligne.mjs` : la recette guidée, sur l'école de test seulement ; refuse toute autre adresse.
- `outils/recette/exercice-*.mjs`, `repetition-recette-en-ligne.mjs` : les répétitions locales, sur une pile Supabase éphémère et le vrai
  Worker servi par Wrangler (Docker nécessaire ; `outils/recette/pile-ephemere.sh`).
