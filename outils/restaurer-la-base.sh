#!/usr/bin/env bash
# Restaurer une sauvegarde chiffrée AVEC identités (lot 0, ticket 248) dans une cible NEUVE, ISOLÉE et HORS SERVICE, sans
# rouvrir aucun droit, aucune fiche publique ni aucun formulaire.
#
#   outils/restaurer-la-base.sh <sauvegarde-AAAA-MM-JJ.tar.gz.age>
#
# Variables (jamais écrites dans le dépôt) :
#   RESTAURATION_DB_URL      la base CIBLE, en propriétaire (`postgres`).
#   RESTAURATION_JETON       le jeton du marqueur posé sur cette cible (outils/restauration/preparer-la-cible.sql).
#   RESTAURATION_CLE_PRIVEE  le fichier de la clé privée `age` qui ouvre l'archive.
# Pour une archive contenant des photos : RESTAURATION_SUPABASE_URL et RESTAURATION_SUPABASE_SECRET_KEY
# (l'API du même projet que la base). Facultative : PSQL (version 17 de préférence).
#
# Une cible neuve par archive, avec ses propres clés de signature. La transaction contrôle la cible et son marqueur,
# remplace les schémas métier, charge les identités et ferme les droits, la publication et les formulaires.
# Les objets Storage sont replacés à part. La remise en service exige la fin de cette étape.
set -euo pipefail

archive="${1:?Usage : restaurer-la-base.sh <sauvegarde.tar.gz.age>}"
: "${RESTAURATION_DB_URL:?Il manque RESTAURATION_DB_URL}"
: "${RESTAURATION_JETON:?Il manque RESTAURATION_JETON (le jeton du marqueur de la cible)}"
: "${RESTAURATION_CLE_PRIVEE:?Il manque RESTAURATION_CLE_PRIVEE}"
psql_bin="${PSQL:-psql}"
ici="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
debut="$(date +%s)"

refus() { echo "Restauration refusée : $*" >&2; exit 1; }

# Valider la destination et le couple PostgreSQL / Storage avant tout appel. Ne pas laisser libpq
# remplacer l'hôte contrôlé par une adresse venue de l'environnement.
[[ "$RESTAURATION_JETON" =~ ^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$ ]] || refus "jeton illisible."
projet_cible="$(node "$ici/restauration/verifier-adresses.mjs")"
unset PGSERVICE PGSERVICEFILE PGHOST PGHOSTADDR PGPORT PGOPTIONS
if [ "$projet_cible" != "ntanova-recette-cible" ]; then export PGSSLMODE=require; fi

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

# Vérifier l'ordre et l'exhaustivité des champs durables. Le COPY reçoit la même liste.
durables_users="instance_id,id,aud,role,email,encrypted_password,email_confirmed_at,invited_at,last_sign_in_at,raw_app_meta_data,raw_user_meta_data,is_super_admin,created_at,updated_at,phone,phone_confirmed_at,banned_until,is_sso_user,deleted_at,is_anonymous"
durables_identities="id,provider_id,user_id,identity_data,provider,last_sign_in_at,created_at,updated_at"
colonnes() { head -1 "$1" | tr -d '\r'; }
[ "$(colonnes "$travail/identites/users.csv")" = "$durables_users" ] || refus "colonnes de compte inattendues."
[ "$(colonnes "$travail/identites/identities.csv")" = "$durables_identities" ] || refus "colonnes de lien inattendues."

attendues="$(grep -c . "$travail/photos.txt" || true)"
if [ "$attendues" -gt 0 ]; then
  [ -n "${RESTAURATION_SUPABASE_URL:-}" ] && [ -n "${RESTAURATION_SUPABASE_SECRET_KEY:-}" ] \
    || refus "l'archive contient des photos : donner l'API et la clé secrète de la cible."
fi
while IFS= read -r chemin; do
  [[ "$chemin" =~ ^[A-Za-z0-9._/-]+$ && "$chemin" != /* && "/$chemin/" != *"/../"* && "/$chemin/" != *"/./"* ]] \
    && [ -f "$travail/photos/$chemin" ] || refus "un chemin ou fichier photo de l'archive est invalide."
done <"$travail/photos.txt"

cible() { LC_ALL=C "$psql_bin" "$RESTAURATION_DB_URL" -X -q -v ON_ERROR_STOP=1 -v VERBOSITY=sqlstate "$@"; }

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
  echo "       set_config('reprise.instantane', '$instantane', false),"
  echo "       set_config('reprise.photos_attendues', '$attendues', false),"
  echo "       set_config('reprise.cible', '$projet_cible', false),"
  echo "       set_config('reprise.jeton', '$RESTAURATION_JETON', false);"
  echo "create temp table migrations_attendues (version text not null) on commit drop;"
  echo "\\copy pg_temp.migrations_attendues from '$travail/migrations.txt'"
  echo "\\i $ici/restauration/verifier-etat-cible.sql"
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
-- Le déclencheur d'inscription ne joue pas : les relais sont dans le dump, tels qu'ils étaient.
set session_replication_role = replica;
SQL
  echo "\\copy auth.users ($durables_users) from '$travail/identites/users.csv' with (format csv, header)"
  echo "\\copy auth.identities ($durables_identities) from '$travail/identites/identities.csv' with (format csv, header)"
  cat <<'SQL'
set session_replication_role = origin;
do $$
begin
  if exists (select 1 from auth.identities i left join auth.users u on u.id = i.user_id where u.id is null) then
    raise exception 'Lien Auth orphelin.' using errcode = 'P2485';
  end if;
end
$$;
-- Les jetons temporaires ne sont pas sauvegardés : vides, comme pour un compte qui n'attend rien.
update auth.users set confirmation_token = coalesce(confirmation_token, ''), recovery_token = coalesce(recovery_token, ''),
  email_change_token_new = coalesce(email_change_token_new, ''), email_change = coalesce(email_change, '');
SQL
  echo "\\i $ici/restauration/fermer-apres-restauration.sql"
} >"$travail/restaurer.sql"
if ! cible --single-transaction -f "$travail/restaurer.sql" >/dev/null 2>"$travail/journal.txt"; then
  codes="$(sed -nE 's#^psql:[^:]+:([0-9]+): (ERROR|FATAL):  *([A-Z0-9]{5})[[:space:]]*$#ligne \1 : \2: \3#p' "$travail/journal.txt")"
  case "$codes" in
    *P2481) refus "la base ne porte pas le marqueur de cible attendu." ;;
    *P2482) refus "les migrations de la cible diffèrent de celles de l'archive." ;;
    *P2483) refus "la cible est déjà peuplée." ;;
    *P2484) refus "une archive a déjà été importée dans cette cible ; préparer un projet neuf, jamais une cible en cours ou remise en service." ;;
    *P2485) refus "une identité restaurée n'a pas de compte." ;;
  esac
  echo "Import SQL arrêté. Diagnostic : ${codes:-aucun code SQLSTATE disponible.}" >&2
  exit 1
fi
echo "$plateforme lignes de droits par défaut de supabase_admin écartées (réservées à la plateforme)."

# 4. Les photos. La cible était vide et n'a pas d'objets à effacer.
if [ "$attendues" -gt 0 ]; then
  entetes=(-H "apikey: $RESTAURATION_SUPABASE_SECRET_KEY")
  case "$RESTAURATION_SUPABASE_SECRET_KEY" in eyJ*) entetes+=(-H "Authorization: Bearer $RESTAURATION_SUPABASE_SECRET_KEY") ;; esac
  while IFS= read -r chemin; do
    case "$chemin" in *.jpg | *.jpeg) type="image/jpeg" ;; *) type="image/webp" ;; esac
    curl -fs -o /dev/null --retry 3 --retry-delay 2 "${entetes[@]}" -H "Content-Type: $type" \
      --data-binary @"$travail/photos/$chemin" "${RESTAURATION_SUPABASE_URL%/}/storage/v1/object/releves/$chemin" \
      || refus "une photo n'a pas pu être replacée ; l'import SQL a réussi, mais la cible reste hors service."
  done <"$travail/photos.txt"
  {
    echo 'select pg_advisory_xact_lock(248, 1);'
    echo 'create temp table photos_attendues (name text primary key) on commit drop;'
    echo "\\copy pg_temp.photos_attendues from '$travail/photos.txt'"
    cat <<'SQL'
do $$
begin
  if (select array_agg(name order by name) from storage.objects where bucket_id = 'releves')
      is distinct from (select array_agg(name order by name) from pg_temp.photos_attendues) then
    raise exception 'Inventaire Storage différent.';
  end if;
  update reprise.restaurations set photos_pretes = true
  where statut = 'en_cours' and empreinte = current_setting('reprise.empreinte');
  if not found then
    raise exception 'Restauration en cours introuvable.';
  end if;
end
$$;
SQL
  } >"$travail/verifier-photos.sql"
  if ! cible --single-transaction -c "select set_config('reprise.empreinte', '$empreinte', false)" \
    -f "$travail/verifier-photos.sql" >/dev/null 2>&1; then
    refus "l'inventaire des photos n'a pas pu être confirmé ; la cible reste hors service."
  fi
fi
photos="$attendues photo(s) replacée(s) et vérifiée(s)"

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
