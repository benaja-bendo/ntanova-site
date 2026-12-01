#!/usr/bin/env bash
# Restaurer une sauvegarde chiffrée AVEC identités (lot 0, ticket 248) dans une cible NEUVE, ISOLÉE et HORS SERVICE, sans
# rouvrir aucun droit, aucune fiche publique ni aucun formulaire.
#
#   outils/restaurer-la-base.sh <sauvegarde-AAAA-MM-JJ.tar.gz.age>
#
# Variables (jamais écrites dans le dépôt) :
#   RESTAURATION_DB_URL      la base CIBLE, en propriétaire (`postgres`).
#   RESTAURATION_JETON       le jeton du marqueur posé sur cette cible (`outils/restauration/preparer-la-cible.sql`).
#   RESTAURATION_CLE_PRIVEE  le fichier de la clé privée `age` qui ouvre l'archive.
# Facultatives : RESTAURATION_SUPABASE_URL et RESTAURATION_SUPABASE_SECRET_KEY (l'API de la cible, pour y replacer les
# photos), PSQL (le psql à utiliser, version 17 de préférence).
#
# Refus, avant toute écriture : la base de développement (127.0.0.1:54322) ; la base en ligne (essai et production) ; une
# base sans le marqueur et le jeton donnés ; une archive que la clé n'ouvre pas, ou sans identités (la sauvegarde planifiée
# n'en porte pas tant que l'export n'est pas activé : procédure manuelle de `supabase/schema.md`) ; une cible dont les
# migrations diffèrent de celles de l'archive ; une cible déjà peuplée ou déjà remise en service. Seule exception : une
# cible qui ne contient qu'une restauration EN COURS (pas encore remise en service), que la nouvelle remplace.
#
# En une transaction : `public` et `prive` remplacés, règles du stockage qui en dépendent refaites, comptes et liens de
# connexion chargés (champs durables seulement), puis `outils/restauration/fermer-apres-restauration.sql`. En cas
# d'erreur, la cible reste telle qu'elle était et le diagnostic ne cite que des codes, jamais une donnée de l'archive.
set -euo pipefail

archive="${1:?Usage : restaurer-la-base.sh <sauvegarde.tar.gz.age>}"
: "${RESTAURATION_DB_URL:?Il manque RESTAURATION_DB_URL}"
: "${RESTAURATION_JETON:?Il manque RESTAURATION_JETON (le jeton du marqueur de la cible)}"
: "${RESTAURATION_CLE_PRIVEE:?Il manque RESTAURATION_CLE_PRIVEE}"
psql_bin="${PSQL:-psql}"
ici="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# Le projet en ligne, lu par essai et production : jamais une cible.
PROJET_EN_LIGNE="rtwghmbupzuhptqywezr"
debut="$(date +%s)"

refus() { echo "Restauration refusée : $*" >&2; exit 1; }

# 0. Ce que l'adresse suffit à refuser.
[[ "$RESTAURATION_JETON" =~ ^[0-9a-f-]{36}$ ]] || refus "jeton illisible."
for adresse in "$RESTAURATION_DB_URL" "${RESTAURATION_SUPABASE_URL:-}"; do
  case "$adresse" in *"$PROJET_EN_LIGNE"*) refus "c'est la base en ligne, partagée par essai et production." ;; esac
done
hote_port="$(node -e 'const u = new URL(process.argv[1]); console.log(`${u.hostname}:${u.port || 5432}`)' "$RESTAURATION_DB_URL")"
case "$hote_port" in
  127.0.0.1:54322 | localhost:54322 | 127.0.0.1:54329 | localhost:54329) refus "c'est la base de développement." ;;
esac
case "${RESTAURATION_SUPABASE_URL:-}" in
  http://127.0.0.1:54321* | http://localhost:54321*) refus "c'est l'API de développement." ;;
esac

# 1. Ouvrir l'archive, dans un dossier temporaire effacé à la sortie. Une autre clé que la bonne : rien n'est touché.
travail="$(mktemp -d)"
trap 'rm -rf "$travail"' EXIT
if ! age -d -i "$RESTAURATION_CLE_PRIVEE" -o "$travail/archive.tar.gz" "$archive" 2>/dev/null; then
  refus "la clé privée donnée n'ouvre pas cette archive."
fi
tar -C "$travail" -xzf "$travail/archive.tar.gz"
rm -f "$travail/archive.tar.gz"
for f in base.sql identites/users.csv identites/identities.csv migrations.txt instantane.txt photos.txt; do
  [ -f "$travail/$f" ] || refus "l'archive n'a pas $f (sauvegarde sans identités : procédure manuelle de supabase/schema.md)."
done
empreinte="$(shasum -a 256 "$archive" | cut -d' ' -f1)"
instantane="$(tr -d '\n' <"$travail/instantane.txt")"
[[ "$instantane" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9:.]+Z$ ]] || refus "heure d'instantané illisible."

# Les colonnes des comptes : les champs durables, rien d'autre (aucun jeton, aucune date d'envoi).
durables_users=" instance_id id aud role email encrypted_password email_confirmed_at invited_at last_sign_in_at raw_app_meta_data raw_user_meta_data is_super_admin created_at updated_at phone phone_confirmed_at banned_until is_sso_user deleted_at is_anonymous "
durables_identities=" id provider_id user_id identity_data provider last_sign_in_at created_at updated_at "
colonnes() { head -1 "$1" | tr -d '\r'; }
for c in $(colonnes "$travail/identites/users.csv" | tr ',' ' '); do
  [[ "$durables_users" == *" $c "* ]] || refus "colonne de compte inattendue dans l'archive ($c)."
done
for c in $(colonnes "$travail/identites/identities.csv" | tr ',' ' '); do
  [[ "$durables_identities" == *" $c "* ]] || refus "colonne de lien inattendue dans l'archive ($c)."
done

# 2. La cible : marquée avec CE jeton, au même schéma, neuve ou en reprise non remise en service.
cible() { "$psql_bin" "$RESTAURATION_DB_URL" -X -q -v ON_ERROR_STOP=1 -v VERBOSITY=terse "$@"; }
marqueur="$(cible -At -c "select count(*) filter (where jeton = '$RESTAURATION_JETON') || ' ' || count(*) from cible.identite" 2>/dev/null || true)"
[ "$marqueur" = "1 1" ] || refus "la base ne porte pas le marqueur de cible attendu (preparer-la-cible.sql, avec ce jeton)."
cible -At -c "select version from supabase_migrations.schema_migrations order by version" >"$travail/migrations-cible.txt"
if ! diff -q "$travail/migrations.txt" "$travail/migrations-cible.txt" >/dev/null; then
  refus "les migrations de la cible diffèrent de celles de l'archive ; appliquer d'abord sur la cible exactement celles de migrations.txt."
fi
etat="$(cible -At -F ' ' -c "
  select
    coalesce((select statut from reprise.restaurations order by restauree_le desc limit 1), 'aucune'),
    (select count(*) from auth.users) + (select count(*) from public.relais) + (select count(*) from prive.admins)
      + (select count(*) from public.campuses) + (select count(*) from public.field_submissions)
      + (select count(*) from storage.objects) + (select count(*) from prive.public_request_secrets)" 2>/dev/null \
  || cible -At -F ' ' -c "
  select 'aucune',
    (select count(*) from auth.users) + (select count(*) from public.relais) + (select count(*) from prive.admins)
      + (select count(*) from public.campuses) + (select count(*) from public.field_submissions)
      + (select count(*) from storage.objects) + (select count(*) from prive.public_request_secrets)")"
read -r reprise lignes <<<"$etat"
case "$reprise" in
  en_service) refus "cette cible a déjà été remise en service." ;;
  en_cours) echo "La cible contient une restauration en cours, non remise en service : elle est remplacée." ;;
  *) [ "$lignes" = "0" ] || refus "la cible est déjà peuplée ($lignes lignes de comptes, relais, sites, fichiers ou réglages d'envoi)." ;;
esac

# Les droits par défaut du rôle de la plateforme (`supabase_admin`) : `postgres` ne peut pas les poser, ni en ligne ni dans
# la pile locale ; ils ne touchent que les objets que la plateforme créerait elle-même dans ces schémas.
plateforme="$(grep -c '^ALTER DEFAULT PRIVILEGES FOR ROLE "supabase_admin"' "$travail/base.sql" || true)"
grep -v '^ALTER DEFAULT PRIVILEGES FOR ROLE "supabase_admin"' "$travail/base.sql" >"$travail/base-cible.sql"

# 3. Une seule transaction. Les diagnostics ne donnent que le code SQLSTATE : jamais une valeur de l'archive.
{
  echo '\set ON_ERROR_STOP on'
  echo '\set VERBOSITY sqlstate'
  echo '\set SHOW_CONTEXT never'
  echo "select set_config('reprise.archive', '$(basename "$archive" | tr -cd 'A-Za-z0-9._-')', false),"
  echo "       set_config('reprise.empreinte', '$empreinte', false),"
  echo "       set_config('reprise.instantane', '$instantane', false);"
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
-- Les comptes de la restauration précédente (en cours) laissent la place à ceux de l'archive.
delete from auth.identities;
delete from auth.users;
-- Le déclencheur d'inscription ne joue pas : les relais sont dans le dump, tels qu'ils étaient.
set session_replication_role = replica;
SQL
  echo "\\copy auth.users ($(colonnes "$travail/identites/users.csv")) from '$travail/identites/users.csv' with (format csv, header)"
  echo "\\copy auth.identities ($(colonnes "$travail/identites/identities.csv")) from '$travail/identites/identities.csv' with (format csv, header)"
  cat <<'SQL'
set session_replication_role = origin;
-- Les jetons temporaires ne sont pas sauvegardés : vides, comme pour un compte qui n'attend rien.
update auth.users set confirmation_token = coalesce(confirmation_token, ''), recovery_token = coalesce(recovery_token, ''),
  email_change_token_new = coalesce(email_change_token_new, ''), email_change = coalesce(email_change, '');
SQL
  echo "\\i $ici/restauration/fermer-apres-restauration.sql"
} >"$travail/restaurer.sql"
if ! cible --single-transaction -f "$travail/restaurer.sql" >/dev/null 2>"$travail/journal.txt"; then
  echo "Restauration annulée, la cible est inchangée. Diagnostic (codes seulement) :" >&2
  grep -E 'ERROR|ERREUR|FATAL' "$travail/journal.txt" | sed -E 's#^psql:[^:]*:([0-9]+):#ligne \1 :#' >&2 || true
  exit 1
fi
echo "$plateforme lignes de droits par défaut de supabase_admin écartées (réservées à la plateforme)."

# 4. Les photos, au même chemin, dans le seau `releves` de la cible ; celles qui n'y ont plus leur place en partent.
attendues="$(grep -c . "$travail/photos.txt" || true)"
if [ -n "${RESTAURATION_SUPABASE_URL:-}" ] && [ -n "${RESTAURATION_SUPABASE_SECRET_KEY:-}" ]; then
  entetes=(-H "apikey: $RESTAURATION_SUPABASE_SECRET_KEY")
  case "$RESTAURATION_SUPABASE_SECRET_KEY" in eyJ*) entetes+=(-H "Authorization: Bearer $RESTAURATION_SUPABASE_SECRET_KEY") ;; esac
  replacees=0
  while IFS= read -r chemin; do
    [ -n "$chemin" ] || continue
    case "$chemin" in *.jpg) type="image/jpeg" ;; *) type="image/webp" ;; esac
    curl -fsS -o /dev/null --retry 3 --retry-delay 2 "${entetes[@]}" -H "Content-Type: $type" -H "x-upsert: true" \
      --data-binary @"$travail/photos/$chemin" "${RESTAURATION_SUPABASE_URL%/}/storage/v1/object/releves/$chemin" \
      || refus "une photo n'a pas pu être replacée (la base, elle, est restaurée)."
    replacees=$((replacees + 1))
  done <"$travail/photos.txt"
  cible -At -c "select name from storage.objects where bucket_id = 'releves' order by name" | while IFS= read -r chemin; do
    grep -qxF "$chemin" "$travail/photos.txt" \
      || curl -fsS -o /dev/null -X DELETE "${entetes[@]}" "${RESTAURATION_SUPABASE_URL%/}/storage/v1/object/releves/$chemin"
  done
  photos="$replacees photo(s) replacée(s) sur $attendues"
else
  photos="photos NON replacées ($attendues dans l'archive) : donner RESTAURATION_SUPABASE_URL et RESTAURATION_SUPABASE_SECRET_KEY"
fi

# 5. Ce qui est revenu, et ce qui attend.
fin="$(date +%s)"
cible -At -F ' ' -c "select
  (select count(*) from auth.users) || ' comptes, '
  || (select count(*) from public.relais) || ' relais, '
  || (select count(*) from public.campuses) || ' sites (dont ' || r.fiches_sorties || ' sortis de la publication) ; '
  || 'candidats au rapprochement : '
  || coalesce((select string_agg(right_kind || ' ' || n, ', ') from (select right_kind, count(*) n from reprise.droits_en_attente where restauration_id = r.id group by 1) x), 'aucun')
  || ' ; sessions : ' || (select count(*) from auth.sessions)
  || ' ; formulaires : ' || case when exists (select 1 from prive.public_request_secrets) then 'ouverts' else 'fermés' end
  from reprise.restaurations r where r.statut = 'en_cours'"
echo "Instantané du $instantane ; $photos."
echo "Restauration faite en $((fin - debut)) s. Rapprocher chaque droit (outils/restauration/rouvrir-un-acces.sql), comparer et republier les fiches, puis seulement remettre en service (remettre-en-service.sql)."
