# Annuaire Laravel · recette locale du 21 décembre 2026

Le paquet testé correspond à `276db46`. Les scripts de validation ajoutés ensuite s’exécutent depuis le dépôt. La démonstration utilise uniquement des données fictives, un courrier local et trois hôtes sur la boucle locale. Ne pas importer de copie réelle. Laisser `ANNUAIRE_INDEXABLE` désactivé.

## Essayer

Dans Chrome sur ce Mac, ouvrir [l’accueil](http://ntanova.localhost:18081/). Pour les espaces connectés, utiliser le profil Chrome ouvert par la commande `ouvrir`. Le serveur local gère les noms en .test dans ce profil.

1. Rechercher « CM2 ». Ouvrir la classe, vérifier le prix et revenir aux résultats. Essayer aussi « anglais après 18h ». Le groupe Conversation commence à 18 h 30. Le groupe Débutants du soir n’a pas d’horaire précis.
2. Partager le lien du groupe. Le relire sans compte. Vérifier la provenance du téléphone. Comparer les fiches courtes et longues en ouvrant `/ecoles/700002/` et `/ecoles/700005/`.
3. Ouvrir la carte depuis la liste. La proximité dépend de la permission de localisation et de la politique du profil. La démonstration restreint cette permission. Le test GPS simulé se fait sur reprise. Sans fichier privé `annuaire/congo.pmtiles`, les contours sont indicatifs.
4. Sur la fiche `/ecoles/700001/`, écrire avec `visite@exemple.test`. Sur un second profil ou après déconnexion, répondre depuis l’espace école avec `centre@exemple.test`. Relire la réponse dans le compte visiteur. La commande `acces` affiche le secret local. Ne jamais le joindre à un rapport.

## Reconstruire dans un espace temporaire neuf

Depuis la racine du dépôt avec les dépendances verrouillées déjà installées, les paquets de construction disponibles hors ligne, Chrome, PostgreSQL 17, PHP 8.5, Composer, Node 24 et pnpm dans le PATH. Arrêter au préalable la démonstration qui utilise ces ports. Garder le même terminal, sans changer le HOME habituel du Mac en dehors de ce sous-shell. Ne pas réutiliser un dossier préexistant.

```bash
bash
set -eu
umask 077
export PATH="/opt/homebrew/opt/postgresql@17/bin:/opt/homebrew/bin:$PATH"
export HOME="$(mktemp -d /private/tmp/nt-XXXXXX)"
echo "$HOME"
export NTANOVA_INSTANCE=recette
node outils/espaces/commande.mjs initialiser
node outils/espaces/annuaire-fictif.mjs
node outils/espaces/paquet.mjs HEAD
node outils/espaces/commande.mjs arreter
node outils/espaces/commande.mjs version "$(git rev-parse HEAD)"
node outils/espaces/copie.mjs sauvegarder > "$HOME/sauvegarde.log"
id=$(node -p 'JSON.parse(require("fs").readFileSync(process.env.HOME+"/sauvegarde.log")).id')
node -e 'require("fs").writeFileSync(process.env.HOME+"/.local/share/ntanova-espaces/demo.json",JSON.stringify({id:process.argv[1]}),{flag:"wx",mode:0o600})' "$id"
export NTANOVA_INSTANCE=demonstration
node outils/espaces/copie.mjs restaurer "$id"
node outils/espaces/commande.mjs demarrer
node outils/espaces/commande.mjs etat
```

Utiliser le même HOME privé et la même instance pour les sous-commandes `ouvrir`, `acces`, `arreter`, `demarrer` et `reinitialiser` de `commande.mjs`. La dernière range l’ancienne démonstration et restaure le jeu de départ. Le dossier temporaire peut être purgé par le système. Les clés et les sauvegardes y restent privées.

## Recette destructive sur copie fictive indépendante

Dans le même terminal, lancer une première fois sur un dossier reprise absent. Le scénario d’édition retire le centre de la publication. Les lectures passent par le frontal HTTP local. Les écritures sont faites par les actions métier sous les rôles fictifs. Lancer les contrôles de lecture avant le retrait.

```bash
node outils/espaces/commande.mjs arreter
export NTANOVA_INSTANCE=reprise
node outils/espaces/copie.mjs restaurer "$id"
node outils/espaces/commande.mjs demarrer
node outils/espaces/verifier-annuaire.mjs
node outils/espaces/verifier-annuaire.mjs --mesurer
node outils/espaces/verifier-orientation.mjs
node outils/espaces/verifier-dialogue.mjs
node outils/espaces/verifier-edition.mjs
node outils/espaces/commande.mjs arreter
node outils/espaces/copie.mjs ranger
node outils/espaces/copie.mjs restaurer "$id"
node outils/espaces/commande.mjs demarrer
node outils/espaces/verifier-annuaire.mjs
node outils/espaces/verifier-ecoles.mjs
node outils/espaces/commande.mjs arreter
export NTANOVA_INSTANCE=demonstration
node outils/espaces/commande.mjs demarrer
```

Les captures et `mesures-annuaire.json` sont dans le dossier de l’instance au moment de la mesure. La commande `ranger` déplace ce dossier. Le retour sur sauvegarde abandonne volontairement les seules écritures fictives de cet essai. Pour des écritures réelles, suspendre les mutations et rapprocher les changements avant tout retour. Cette recette ne valide aucune bascule de production.
