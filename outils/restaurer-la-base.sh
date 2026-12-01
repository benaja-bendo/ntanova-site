#!/usr/bin/env bash
# Restaurer une sauvegarde chiffrée (lot 0, ticket 248), identités comprises, sans rouvrir aucun droit.
#
#   outils/restaurer-la-base.sh <sauvegarde-AAAA-MM-JJ.tar.gz.age>
#
# Variables (jamais écrites dans le dépôt) :
#   RESTAURATION_DB_URL      la base CIBLE, en propriétaire (`postgres`) ; ses migrations doivent être exactement celles
#                            de la sauvegarde (`migrations.txt`) : sinon, refus.
#   RESTAURATION_CLE_PRIVEE  le fichier de la clé privée `age` du fondateur.
#   RESTAURATION_CIBLE       `locale` pour une base sur 127.0.0.1 (recette) ; sinon, la référence exacte du projet visé,
#                            qui doit se lire dans l'adresse : on ne restaure jamais sur une base qu'on n'a pas nommée.
# Facultative : PSQL (le psql à utiliser, version 17 de préférence).
#
# En une transaction : les schémas `public` et `prive` sont remplacés par ceux de la sauvegarde ; les règles du stockage
# qui en dépendent sont refaites à l'identique ; les comptes Auth et leurs liens Google reviennent si la cible n'en a
# aucun (projet neuf) — sinon, ceux de la cible, plus récents, sont gardés ; puis CHAQUE droit privilégié est fermé et mis
# de côté (`outils/restauration/fermer-les-droits.sql`), et toutes les sessions sont fermées. Rien ne se rouvre sans
# `outils/restauration/rouvrir-un-acces.sql`, compte par compte. Les photos (`photos/`) se replacent à part.
set -euo pipefail

archive="${1:?Usage : restaurer-la-base.sh <sauvegarde.tar.gz.age>}"
: "${RESTAURATION_DB_URL:?Il manque RESTAURATION_DB_URL}"
: "${RESTAURATION_CLE_PRIVEE:?Il manque RESTAURATION_CLE_PRIVEE}"
: "${RESTAURATION_CIBLE:?Il manque RESTAURATION_CIBLE (locale, ou la référence du projet visé)}"
psql_bin="${PSQL:-psql}"
ici="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
debut="$(date +%s)"

# 0. La cible : nommée, jamais devinée.
hote="$(node -e 'console.log(new URL(process.argv[1]).hostname)' "$RESTAURATION_DB_URL")"
if [ "$RESTAURATION_CIBLE" = "locale" ]; then
  [ "$hote" = "127.0.0.1" ] || { echo "Cible « locale » refusée : la base est sur $hote." >&2; exit 1; }
else
  case "$RESTAURATION_DB_URL" in
    *"$RESTAURATION_CIBLE"*) ;;
    *) echo "La référence $RESTAURATION_CIBLE ne se lit pas dans l'adresse de la base : refusé." >&2; exit 1 ;;
  esac
fi
cible() { "$psql_bin" "$RESTAURATION_DB_URL" -X -q -v ON_ERROR_STOP=1 "$@"; }

# 1. Déchiffrer dans un dossier temporaire, effacé à la sortie : rien en clair ailleurs.
travail="$(mktemp -d)"
trap 'rm -rf "$travail"' EXIT
age -d -i "$RESTAURATION_CLE_PRIVEE" "$archive" | tar -C "$travail" -xz
for f in base.sql identites.sql migrations.txt; do
  [ -s "$travail/$f" ] || { echo "L'archive n'a pas $f : elle date d'avant la sauvegarde des identités. Restauration refusée." >&2; exit 1; }
done

# 2. Le même schéma des deux côtés : la cible a reçu exactement les migrations de la sauvegarde.
cible -At -c "select version from supabase_migrations.schema_migrations order by version" >"$travail/migrations-cible.txt"
if ! diff -q "$travail/migrations.txt" "$travail/migrations-cible.txt" >/dev/null; then
  echo "Les migrations de la cible diffèrent de celles de la sauvegarde :" >&2
  diff "$travail/migrations.txt" "$travail/migrations-cible.txt" >&2 || true
  echo "Appliquer d'abord, sur la cible, les migrations de la sauvegarde (et elles seules)." >&2
  exit 1
fi
comptes_cible="$(cible -At -c 'select count(*) from auth.users')"

# Les droits par défaut du rôle de la plateforme (`supabase_admin`) : `postgres` ne peut pas les poser, ni en ligne ni dans la
# pile locale. Ils ne concernent que les objets que la plateforme créerait elle-même dans ces schémas ; ceux de `postgres`
# (qui crée les objets de NTanova) sont restaurés.
plateforme="$(grep -c '^ALTER DEFAULT PRIVILEGES FOR ROLE "supabase_admin"' "$travail/base.sql" || true)"
grep -v '^ALTER DEFAULT PRIVILEGES FOR ROLE "supabase_admin"' "$travail/base.sql" >"$travail/base-cible.sql"

# 3. Une seule transaction : en cas d'erreur, la cible reste telle qu'elle était.
{
  echo '\set ON_ERROR_STOP on'
  echo "select set_config('reprise.archive', '$(basename "$archive" | tr -cd 'A-Za-z0-9._-')', false);"
  # Les règles du stockage qui lisent `public` (`est_admin()`…) tombent avec le schéma : on les note pour les refaire.
  cat <<'SQL'
set search_path = '';
create temp table regles_du_stockage on commit drop as
select format('create policy %I on %I.%I as %s for %s to %s%s%s', p.policyname, p.schemaname, p.tablename, p.permissive,
              p.cmd, (select string_agg(case when r = 'public' then 'public' else quote_ident(r) end, ', ') from unnest(p.roles) r),
              coalesce(' using (' || p.qual || ')', ''), coalesce(' with check (' || p.with_check || ')', '')) as ddl
from pg_policies p
where p.schemaname = 'storage'
  and (coalesce(p.qual, '') ~ '\m(public|prive)\.' or coalesce(p.with_check, '') ~ '\m(public|prive)\.');
drop schema public, prive cascade;
SQL
  echo "\\i $travail/base-cible.sql"
  cat <<'SQL'
set search_path = '';
do $$ declare r record; begin
  for r in select ddl from pg_temp.regles_du_stockage loop execute r.ddl; end loop;
end $$;
SQL
  if [ "$comptes_cible" = "0" ]; then
    # Projet neuf : les comptes reviennent avec leurs identifiants. Le déclencheur d'inscription ne joue pas : les relais
    # sont déjà dans le dump, tels qu'ils étaient.
    echo 'set session_replication_role = replica;'
    echo "\\i $travail/identites.sql"
    echo 'set session_replication_role = origin;'
  fi
  echo "\\i $ici/restauration/fermer-les-droits.sql"
} >"$travail/restaurer.sql"
cible --single-transaction -f "$travail/restaurer.sql" >/dev/null 2>"$travail/journal.txt" \
  || { grep -v '^\(DÉTAIL\|DETAIL\|drop cascades\|and [0-9]* other\)' "$travail/journal.txt" | grep -v 'NOTICE' >&2; exit 1; }
echo "$plateforme lignes de droits par défaut de supabase_admin écartées (réservées à la plateforme)."

# 4. Ce qui est revenu, et ce qui attend.
fin="$(date +%s)"
if [ "$comptes_cible" = "0" ]; then identites="restaurées"; else identites="gardées (la cible en avait $comptes_cible)"; fi
cible -At -F ' ' -c "select
  (select count(*) from auth.users) || ' comptes (' || '$identites' || '), '
  || (select count(*) from public.relais) || ' relais, '
  || (select count(*) from public.campuses) || ' sites ; droits en attente de rapprochement : '
  || coalesce((select string_agg(right_kind || ' ' || n, ', ') from (select right_kind, count(*) n from reprise.droits_en_attente group by 1) x), 'aucun')
  || ' ; sessions ouvertes : ' || (select count(*) from auth.sessions)"
echo "Restauration faite en $((fin - debut)) s. Rouvrir chaque droit après rapprochement : outils/restauration/rouvrir-un-acces.sql"
