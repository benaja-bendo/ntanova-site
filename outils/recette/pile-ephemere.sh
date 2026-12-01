#!/usr/bin/env bash
# Les piles Supabase ÉPHÉMÈRES de la recette (lot 0, ticket 248). Deux piles locales, jetées après usage, distinctes de la
# pile de développement (`ntanova-site`, ports 543xx) et de la base en ligne partagée par essai et production :
#   source  `ntanova-recette-source`, ports 564xx : on y fabrique les données fictives et la sauvegarde ;
#   cible   `ntanova-recette-cible`,  ports 565xx : un projet neuf, qui reçoit la restauration.
# Chacune a sa base, ses comptes, SES clés de signature (un jeton de l'une n'est jamais accepté par l'autre) et un marqueur
# d'identité tiré au hasard (`cible.identite`), vérifié avant toute remise à zéro et par `outils/restaurer-la-base.sh`.
#
# Une seule recette à la fois : un verrou (`/tmp/ntanova-recette.verrou`) porte le jeton de la recette et le processus qui
# la mène. Chaque commande exige ce jeton (`NTANOVA_RECETTE_JETON`) : une autre recette ne peut ni remettre à zéro, ni
# arrêter, ni écrire dans les piles de celle qui tourne. Un verrou dont le processus est mort est repris, piles effacées.
#
#   NTANOVA_RECETTE_JETON=<uuid> NTANOVA_RECETTE_PID=<pid> outils/recette/pile-ephemere.sh verrouiller
#   NTANOVA_RECETTE_JETON=…  outils/recette/pile-ephemere.sh demarrer <source|cible> [version]  avec les migrations jusqu’à cette version, si indiquée
#   NTANOVA_RECETTE_JETON=…  outils/recette/pile-ephemere.sh etat <source|cible>      adresses, clés locales, marqueur (JSON)
#   NTANOVA_RECETTE_JETON=…  outils/recette/pile-ephemere.sh vider <source|cible> [version]   projet neuf : base et comptes à
#                            zéro ; avec une version (AAAAMMJJHHMMSS), les migrations du dépôt jusqu'à elle seulement
#   NTANOVA_RECETTE_JETON=…  outils/recette/pile-ephemere.sh migrer <source|cible>    les migrations suivantes, sur les données
#                            en place (une migration éprouvée sur des données d'avant elle)
#   NTANOVA_RECETTE_JETON=…  outils/recette/pile-ephemere.sh psql <source|cible> [...]
#   NTANOVA_RECETTE_JETON=…  outils/recette/pile-ephemere.sh tests <source|cible> [fichiers]   pgTAP du dépôt sur cette pile
#   NTANOVA_RECETTE_JETON=…  outils/recette/pile-ephemere.sh arreter <source|cible>   arrêtée, volumes effacés, vérifié
#   NTANOVA_RECETTE_JETON=…  outils/recette/pile-ephemere.sh liberer                  les deux piles effacées, verrou rendu
#
# Seuls les services utiles tournent : base, Auth, API (PostgREST), passerelle et stockage. La connexion par adresse et mot
# de passe y est ouverte pour des comptes fictifs (`@recette.invalid`) ; le projet en ligne et la pile de développement
# gardent Google seul.
set -euo pipefail
umask 077

RACINE="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
BASE_TMP="/tmp"
VERROU="$BASE_TMP/ntanova-recette.verrou"
EXCLUS="studio,imgproxy,mailpit,logflare,vector,realtime,edge-runtime,supavisor,postgres-meta"

erreur() { echo "$*" >&2; exit 1; }

hote_docker="${DOCKER_HOST:-$(docker context inspect --format '{{.Endpoints.docker.Host}}')}"
case "$hote_docker" in unix://*) ;; *) erreur "Un Docker local est nécessaire pour la recette." ;; esac

role_de() {
  case "${1:-}" in
    source) PROJET="ntanova-recette-source"; PREFIXE="564"; INSPECTEUR="8093" ;;
    cible) PROJET="ntanova-recette-cible"; PREFIXE="565"; INSPECTEUR="8094" ;;
    *) erreur "Rôle attendu : source ou cible." ;;
  esac
  TRAVAIL="$BASE_TMP/$PROJET"
  CONTENEUR_BASE="supabase_db_${PROJET}"
  SUPABASE=(pnpm --dir "$RACINE" exec supabase --workdir "$TRAVAIL")
}

# Le verrou ---------------------------------------------------------------------------------------------------------------

exiger_jeton() {
  [[ "${NTANOVA_RECETTE_JETON:-}" =~ ^[0-9a-f-]{36}$ ]] || erreur "Il manque NTANOVA_RECETTE_JETON (un uuid propre à cette recette)."
  [ -f "$VERROU/jeton" ] || erreur "Aucune recette verrouillée : « verrouiller » d'abord."
  [ "$(cat "$VERROU/jeton")" = "$NTANOVA_RECETTE_JETON" ] \
    || erreur "Une autre recette tient les piles (processus $(cat "$VERROU/pid" 2>/dev/null || echo '?')) : refusé, rien n'est touché."
}

verrouiller() {
  [[ "${NTANOVA_RECETTE_JETON:-}" =~ ^[0-9a-f-]{36}$ ]] || erreur "Il manque NTANOVA_RECETTE_JETON."
  local pid="${NTANOVA_RECETTE_PID:-$PPID}"
  if ! mkdir "$VERROU" 2>/dev/null; then
    local autre_pid autre_jeton
    autre_pid="$(cat "$VERROU/pid" 2>/dev/null || true)"
    autre_jeton="$(cat "$VERROU/jeton" 2>/dev/null || true)"
    [[ "$autre_pid" =~ ^[0-9]+$ && -n "$autre_jeton" ]] || erreur "Verrou incomplet : vérifier la recette avant de le reprendre."
    if [ "$autre_jeton" = "$NTANOVA_RECETTE_JETON" ]; then echo "Verrou déjà tenu par cette recette."; return; fi
    if ps -p "$autre_pid" >/dev/null 2>&1; then
      erreur "Une autre recette tourne (processus $autre_pid) : refusé."
    fi
    mkdir "$VERROU/reprise" 2>/dev/null || erreur "Une reprise du verrou est déjà en cours."
    [ "$(cat "$VERROU/jeton")" = "$autre_jeton" ] || erreur "Le verrou a changé pendant sa reprise."
    echo "Verrou abandonné (processus $autre_pid disparu) : ses piles sont effacées, puis le verrou est repris."
    for r in source cible; do effacer_pile "$r"; done
    verifier_effacees || erreur "Nettoyage des piles abandonnées incomplet : verrou non repris."
    rm -rf "$VERROU"
    mkdir "$VERROU"
  fi
  echo "$NTANOVA_RECETTE_JETON" >"$VERROU/jeton"
  echo "$pid" >"$VERROU/pid"
  echo "Recette verrouillée (processus $pid)."
}

# La pile -----------------------------------------------------------------------------------------------------------------

verifier_version() {
  [[ "$1" =~ ^[0-9]{14}$ ]] || erreur "Version attendue : AAAAMMJJHHMMSS."
  compgen -G "$RACINE/supabase/migrations/${1}_*.sql" >/dev/null || erreur "Aucune migration $1 dans le dépôt."
}

preparer() {
  local version="${1:-}" migration nom
  rm -rf "$TRAVAIL"
  mkdir -p "$TRAVAIL/supabase/.temp"
  # La configuration du dépôt, avec un autre nom de projet, d'autres ports, SES clés de signature, et la connexion par mot
  # de passe ouverte (section [auth.email] seulement).
  sed -E \
    -e "s/^project_id = .*/project_id = \"${PROJET}\"/" \
    -e "s/^(port|shadow_port) = 543([0-9]{2})$/\\1 = ${PREFIXE}\\2/" \
    -e "s/^inspector_port = 8083$/inspector_port = ${INSPECTEUR}/" \
    -e 's|^# signing_keys_path = .*|signing_keys_path = "./signing_keys.json"|' \
    "$RACINE/supabase/config.toml" \
    | awk '
        /^\[auth\.email\]$/ { dans = 1 }
        /^\[/ && !/^\[auth\.email\]$/ { dans = 0 }
        dans && /^enable_signup = false$/ { print "enable_signup = true"; next }
        { print }
      ' >"$TRAVAIL/supabase/config.toml"
  grep -q "^project_id = \"${PROJET}\"$" "$TRAVAIL/supabase/config.toml" || erreur "Configuration de recette illisible."
  grep -q '^signing_keys_path = "./signing_keys.json"$' "$TRAVAIL/supabase/config.toml" || erreur "Clés de signature non posées."
  if grep -Eq '^(port|shadow_port) = 543[0-9]{2}$' "$TRAVAIL/supabase/config.toml"; then
    erreur "Un port de la pile de développement est resté dans la configuration de recette."
  fi
  local jwk
  # Tirée hors du dossier de travail (qui attend déjà le fichier) : une clé neuve à chaque pile.
  jwk="$(pnpm --dir "$RACINE" exec supabase gen signing-key --algorithm ES256 2>/dev/null | grep '^{"kty"')" \
    || erreur "Clé de signature non générée."
  echo "[$jwk]" >"$TRAVAIL/supabase/signing_keys.json"
  if [ -n "$version" ]; then
    mkdir "$TRAVAIL/supabase/migrations"
    for migration in "$RACINE"/supabase/migrations/*.sql; do
      nom="${migration##*/}"
      if [[ "${nom%%_*}" > "$version" ]]; then continue; fi
      ln -s "$migration" "$TRAVAIL/supabase/migrations/$nom"
    done
  else
    ln -sfn "$RACINE/supabase/migrations" "$TRAVAIL/supabase/migrations"
  fi
  ln -sfn "$RACINE/supabase/functions" "$TRAVAIL/supabase/functions"
  ln -sfn "$RACINE/supabase/tests" "$TRAVAIL/supabase/tests"
  # Les mêmes versions de services que la pile de développement (celles du projet en ligne), sans jamais copier le lien
  # vers le projet distant : ce dossier ne connaît aucun projet en ligne.
  for f in postgres-version gotrue-version rest-version storage-version storage-migration; do
    if [ -f "$RACINE/supabase/.temp/$f" ]; then cp "$RACINE/supabase/.temp/$f" "$TRAVAIL/supabase/.temp/$f"; fi
  done
  for f in project-ref linked-project.json pooler-url; do
    [ ! -e "$TRAVAIL/supabase/.temp/$f" ] || erreur "Le dossier de recette est lié à un projet distant ($f) : refusé."
  done
}

psql_pile() { docker exec -i "$CONTENEUR_BASE" psql -U postgres -d postgres -X -q -v ON_ERROR_STOP=1 "$@"; }

# Un marqueur neuf, tiré au hasard à chaque naissance de la base : c'est lui que la restauration doit nommer.
marquer() {
  local marqueur
  marqueur="$(uuidgen | tr 'A-Z' 'a-z')"
  psql_pile -v jeton="$marqueur" -v nom="$PROJET" <"$RACINE/outils/restauration/preparer-la-cible.sql" >/dev/null
  echo "$marqueur" >"$TRAVAIL/marqueur"
}

# L'identité EFFECTIVE de la pile, avant de la toucher : son conteneur, le port qu'il publie, et le marqueur de sa base.
verifier_identite() {
  docker inspect "$CONTENEUR_BASE" >/dev/null 2>&1 || erreur "Pile $PROJET absente."
  local port_base port_api
  port_base="$(docker port "$CONTENEUR_BASE" 5432/tcp 2>/dev/null | sed 's/.*://' | sort -u)"
  port_api="$(docker port "supabase_kong_${PROJET}" 8000/tcp 2>/dev/null | sed 's/.*://' | sort -u)"
  [ "$port_base" = "${PREFIXE}22" ] && [ "$port_api" = "${PREFIXE}21" ] \
    || erreur "Les ports Docker de la base ou de l'API ne désignent pas $PROJET."
  [ -f "$TRAVAIL/marqueur" ] || erreur "Marqueur de $PROJET inconnu : refusé."
  local lu
  # La commande psql qui suit peut recevoir un script sur stdin. Le contrôle doit lui laisser son entrée.
  lu="$(psql_pile -Atc "select nom || ' ' || jeton from cible.identite" </dev/null 2>/dev/null || true)"
  [ "$lu" = "$PROJET $(cat "$TRAVAIL/marqueur")" ] || erreur "La base de $CONTENEUR_BASE ne porte pas le marqueur attendu : refusé."
}

attendre_api() {
  local adresse essais=0
  adresse="http://127.0.0.1:${PREFIXE}21"
  until curl -fsS -o /dev/null "$adresse/auth/v1/health" && curl -fsS -o /dev/null "$adresse/rest/v1/"; do
    essais=$((essais + 1))
    [ "$essais" -lt 60 ] || erreur "La pile $PROJET ne répond pas."
    sleep 1
  done
}

demarrer() {
  local version="${2:-}"
  if [ -n "$version" ]; then verifier_version "$version"; fi
  # Des restes d'une pile de ce nom (recette interrompue) : effacés d'abord, jamais réutilisés.
  if docker ps -a --format '{{.Names}}' | grep -q "_${PROJET}\$"; then
    echo "Restes de $PROJET trouvés : effacés avant de démarrer."
    effacer_pile "$1"
  fi
  preparer "$version"
  "${SUPABASE[@]}" start -x "$EXCLUS" >/dev/null 2>"$TRAVAIL/demarrage.log" \
    || { tail -5 "$TRAVAIL/demarrage.log" >&2; erreur "La pile $PROJET n'a pas démarré."; }
  marquer
  verifier_identite
  echo "Pile $PROJET prête : http://127.0.0.1:${PREFIXE}21"
}

etat() {
  verifier_identite
  local json
  json="$("${SUPABASE[@]}" status -o json 2>/dev/null)"
  node -e '
    const [json, prefixe, marqueur, projet] = process.argv.slice(1);
    const e = JSON.parse(json);
    for (const a of [e.API_URL, e.DB_URL]) {
      const u = new URL(a);
      if (u.hostname !== "127.0.0.1" || !u.port.startsWith(prefixe)) {
        console.error(`Pile refusée : ${u.host} n’est pas la pile éphémère ${projet}.`); process.exit(1);
      }
    }
    console.log(JSON.stringify({ ...e, PROJET: projet, MARQUEUR: marqueur }));
  ' "$json" "$PREFIXE" "$(cat "$TRAVAIL/marqueur")" "$PROJET"
}

vider() {
  verifier_identite
  local version="${2:-}" jusqua=()
  if [ -n "$version" ]; then
    verifier_version "$version"
    jusqua=(--version "$version")
  fi
  "${SUPABASE[@]}" db reset --local --no-seed ${jusqua[@]+"${jusqua[@]}"} >/dev/null 2>&1 || erreur "Remise à zéro de $PROJET échouée."
  attendre_api
  marquer
  verifier_identite
  echo "Base de $PROJET remise à zéro : $(psql_pile -Atc 'select count(*) from auth.users') compte(s), dernière migration $(psql_pile -Atc 'select max(version) from supabase_migrations.schema_migrations')."
}

# Les migrations du dépôt qui manquent à cette pile, appliquées sur ses données (rien n'est remis à zéro), puis l'API relit
# le schéma.
migrer() {
  verifier_identite
  "${SUPABASE[@]}" migration up --local >"$TRAVAIL/migration.log" 2>&1 \
    || { tail -5 "$TRAVAIL/migration.log" >&2; erreur "Migrations de $PROJET échouées."; }
  psql_pile -c "notify pgrst, 'reload schema'" >/dev/null
  attendre_api
  verifier_identite
  echo "Base de $PROJET migrée : dernière migration $(psql_pile -Atc 'select max(version) from supabase_migrations.schema_migrations')."
}

effacer_pile() {
  role_de "$1"
  if [ -d "$TRAVAIL/supabase" ]; then
    "${SUPABASE[@]}" stop --no-backup >/dev/null 2>&1 || true
  fi
  # Ce qui resterait malgré tout (dossier de travail perdu, arrêt interrompu) : par le nom, qui ne désigne que la recette.
  local restes
  restes="$(docker ps -aq --filter "name=_${PROJET}\$")"
  if [ -n "$restes" ]; then docker rm -f $restes >/dev/null 2>&1 || true; fi
  restes="$(docker volume ls -q --filter "name=_${PROJET}\$")"
  if [ -n "$restes" ]; then docker volume rm -f $restes >/dev/null 2>&1 || true; fi
  rm -rf "$TRAVAIL"
}

verifier_effacees() {
  local ressources restes
  ressources="$(docker ps -a --format '{{.Names}}' && docker volume ls --format '{{.Name}}')" \
    || { echo "Impossible de vérifier le nettoyage avec Docker." >&2; return 1; }
  restes="$(echo "$ressources" | grep -E '_ntanova-recette-(source|cible)$' || true)"
  if [ -n "$restes" ]; then
    echo "NETTOYAGE INCOMPLET, restent :" >&2
    echo "$restes" >&2
    return 1
  fi
}

arreter() {
  effacer_pile "$1"
  local ressources
  ressources="$(docker ps -a --format '{{.Names}}' && docker volume ls --format '{{.Name}}')" \
    || { echo "Impossible de vérifier le nettoyage avec Docker." >&2; return 1; }
  if echo "$ressources" | grep -q "_${PROJET}\$"; then
    echo "NETTOYAGE INCOMPLET de $PROJET : conteneurs ou volumes restants." >&2
    return 1
  fi
  echo "Pile $PROJET arrêtée et effacée."
}

liberer() {
  local code=0
  for r in source cible; do arreter "$r" || code=1; done
  verifier_effacees || code=1
  if [ "$code" -ne 0 ]; then erreur "Verrou gardé : nettoyage incomplet, à finir à la main."; fi
  rm -rf "$VERROU"
  echo "Recette libérée : piles effacées, verrou rendu."
}

commande="${1:-}"
case "$commande" in
  verrouiller) verrouiller ;;
  etat | arreter | migrer) exiger_jeton; role_de "${2:-}"; "$commande" "$2" ;;
  demarrer | vider) exiger_jeton; role_de "${2:-}"; "$commande" "$2" "${3:-}" ;;
  psql) exiger_jeton; role_de "${2:-}"; verifier_identite; shift 2; psql_pile "$@" ;;
  tests) exiger_jeton; role_de "${2:-}"; verifier_identite; shift 2; "${SUPABASE[@]}" test db "$@" ;;
  liberer) exiger_jeton; liberer ;;
  *) sed -n '2,25p' "${BASH_SOURCE[0]}"; exit 2 ;;
esac
