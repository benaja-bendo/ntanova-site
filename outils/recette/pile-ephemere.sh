#!/usr/bin/env bash
# Une pile Supabase ÉPHÉMÈRE pour la recette (lot 0, ticket 248) : une seconde pile locale, distincte de celle du
# développement (`ntanova-site`, ports 543xx), jetée après usage. Elle porte son propre nom de projet, ses ports
# (564xx), sa base, ses comptes et ses clés : une écriture de recette ne peut toucher ni la pile de développement ni la
# base en ligne, partagée par essai et production.
#
#   outils/recette/pile-ephemere.sh demarrer   crée le dossier de travail, démarre la pile et rejoue toutes les migrations
#   outils/recette/pile-ephemere.sh etat       les adresses et clés LOCALES de la pile, en JSON (refusé si la pile n'est pas locale)
#   outils/recette/pile-ephemere.sh vider      remet la base à zéro (comptes compris), puis rejoue les migrations : un projet neuf
#   outils/recette/pile-ephemere.sh psql [...] un psql propriétaire sur la base de la pile
#   outils/recette/pile-ephemere.sh arreter    arrête la pile et efface ses volumes
#
# Seuls les services utiles à la recette tournent : base, Auth, API (PostgREST), passerelle et stockage.
# La connexion par adresse et mot de passe y est ouverte, pour des comptes fictifs (`@recette.invalid`) ; le projet en
# ligne et la pile de développement gardent Google seul.
set -euo pipefail

RACINE="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
PROJET="ntanova-recette"
TRAVAIL="${NTANOVA_RECETTE_DIR:-${TMPDIR:-/tmp}/ntanova-recette}"
CONTENEUR_BASE="supabase_db_${PROJET}"
SUPABASE=(pnpm --dir "$RACINE" exec supabase --workdir "$TRAVAIL")

preparer() {
  mkdir -p "$TRAVAIL/supabase"
  # La configuration du dépôt, avec un autre nom de projet, d'autres ports, et la connexion par mot de passe ouverte.
  sed -E \
    -e "s/^project_id = .*/project_id = \"${PROJET}\"/" \
    -e 's/^(port|shadow_port) = 543([0-9]{2})$/\1 = 564\2/' \
    -e 's/^inspector_port = 8083$/inspector_port = 8093/' \
    "$RACINE/supabase/config.toml" >"$TRAVAIL/supabase/config.toml"
  # Le seul `enable_signup` de la section [auth.email] (le premier, celui de [auth], reste tel quel).
  awk '
    /^\[auth\.email\]$/ { dans = 1 }
    /^\[/ && !/^\[auth\.email\]$/ { dans = 0 }
    dans && /^enable_signup = false$/ { print "enable_signup = true"; next }
    { print }
  ' "$TRAVAIL/supabase/config.toml" >"$TRAVAIL/supabase/config.recette" && mv "$TRAVAIL/supabase/config.recette" "$TRAVAIL/supabase/config.toml"
  grep -q "project_id = \"${PROJET}\"" "$TRAVAIL/supabase/config.toml" || { echo "Configuration de recette illisible." >&2; exit 1; }
  if grep -Eq '^(port|shadow_port) = 543[0-9]{2}$' "$TRAVAIL/supabase/config.toml"; then
    echo "Un port de la pile de développement est resté dans la configuration de recette." >&2; exit 1
  fi
  ln -sfn "$RACINE/supabase/migrations" "$TRAVAIL/supabase/migrations"
  ln -sfn "$RACINE/supabase/functions" "$TRAVAIL/supabase/functions"
  # Les mêmes versions de services que la pile de développement (celles du projet en ligne, notées par `supabase link`),
  # sans jamais copier le lien lui-même : ce dossier ne connaît aucun projet distant.
  mkdir -p "$TRAVAIL/supabase/.temp"
  for f in postgres-version gotrue-version rest-version storage-version storage-migration; do
    if [ -f "$RACINE/supabase/.temp/$f" ]; then cp "$RACINE/supabase/.temp/$f" "$TRAVAIL/supabase/.temp/$f"; fi
  done
  for f in project-ref linked-project.json pooler-url; do
    if [ -e "$TRAVAIL/supabase/.temp/$f" ]; then echo "Le dossier de recette est lié à un projet distant ($f) : refusé." >&2; exit 1; fi
  done
}

demarrer() {
  preparer
  "${SUPABASE[@]}" start -x studio,imgproxy,mailpit,logflare,vector,realtime,edge-runtime,supavisor,postgres-meta >/dev/null
  etat >/dev/null
  echo "Pile de recette prête : $(etat | node -e 'process.stdin.on("data", d => console.log(JSON.parse(d).API_URL))')"
}

# Les valeurs de `supabase status` : des clés de démonstration propres à cette pile locale, jamais celles du projet en ligne.
etat() {
  local json
  json="$("${SUPABASE[@]}" status -o json 2>/dev/null)"
  node -e '
    const e = JSON.parse(process.argv[1]);
    const h = new URL(e.API_URL);
    if (h.hostname !== "127.0.0.1" || !h.port.startsWith("564")) {
      console.error(`Pile de recette refusée : ${e.API_URL} n’est pas la pile éphémère locale.`); process.exit(1);
    }
    console.log(JSON.stringify(e));
  ' "$json"
}

vider() {
  "${SUPABASE[@]}" db reset --local --no-seed >/dev/null 2>&1
  # La remise à zéro redémarre Auth et l'API : attendre qu'elles répondent de nouveau.
  local adresse essais=0
  adresse="$(etat | node -e 'process.stdin.on("data", d => console.log(JSON.parse(d).API_URL))')"
  until curl -fsS -o /dev/null "$adresse/auth/v1/health" && curl -fsS -o /dev/null "$adresse/rest/v1/"; do
    essais=$((essais + 1)); [ "$essais" -lt 60 ] || { echo "La pile de recette ne répond plus." >&2; exit 1; }
    sleep 1
  done
  echo "Base de recette remise à zéro : $(psql_recette -Atc 'select count(*) from auth.users') compte(s), dernière migration $(psql_recette -Atc 'select max(version) from supabase_migrations.schema_migrations')."
}

psql_recette() { docker exec -i "$CONTENEUR_BASE" psql -U postgres -d postgres -X -q -v ON_ERROR_STOP=1 "$@"; }

arreter() { "${SUPABASE[@]}" stop --no-backup >/dev/null 2>&1 || true; echo "Pile de recette arrêtée et effacée."; }

case "${1:-}" in
  demarrer) demarrer ;;
  etat) etat ;;
  vider) vider ;;
  psql) shift; psql_recette "$@" ;;
  arreter) arreter ;;
  *) sed -n '2,15p' "${BASH_SOURCE[0]}"; exit 2 ;;
esac
