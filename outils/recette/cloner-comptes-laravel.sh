#!/bin/bash
# Export strictement local des six comptes fictifs. La restauration n'a ensuite besoin que de PostgreSQL.
set -euo pipefail
umask 077
cd "$(dirname "$0")"
source_db=supabase_db_ntanova-recette-source
./pile-ephemere.sh etat source >/dev/null
dossier=/tmp/ntanova-laravel-autonome
mkdir -m 700 "$dossier"
# Le même instant pour le catalogue, les mandats, les comptes et les facteurs.
# Le répertoire temporaire interne est détruit avec la pile source.
temp=$(docker exec "$source_db" mktemp -d)
[[ $temp =~ ^/tmp/tmp\.[a-zA-Z0-9]+$ ]]
./pile-ephemere.sh psql source <<SQL
begin isolation level repeatable read read only;
select count(*)=6 and bool_and(email like '%@recette.invalid') as fictif from auth.users \gset
\if :fictif
\else
  select 1/0;
\endif
select pg_export_snapshot() as instant \gset
\setenv INSTANT :instant
\! pg_dump -U postgres -d postgres --snapshot="\$INSTANT" --schema=public --schema=prive --no-owner --no-acl -f "$temp/base.sql" && touch "$temp/ok"
\copy (select u.id, lower(trim(u.email)), nullif(u.encrypted_password,''), (select i.provider_id from auth.identities i where i.user_id=u.id and i.provider='google'), u.created_at,u.last_sign_in_at, u.email_confirmed_at is not null and u.deleted_at is null and (u.banned_until is null or u.banned_until<=now()) and not u.is_anonymous and not u.is_sso_user and not exists(select from auth.identities i where i.user_id=u.id and i.provider not in ('email','google')) from auth.users u) to '$temp/comptes'
\copy (select id,user_id,coalesce(friendly_name,'Appareil'),factor_type,secret from auth.mfa_factors where status='verified') to '$temp/facteurs'
commit;
SQL
docker exec "$source_db" test -f "$temp/ok"
for f in base.sql comptes facteurs; do
  docker exec "$source_db" cat "$temp/$f" > "$dossier/$f"
  test -s "$dossier/$f"
done
# Aucun jeton ni réglage de la source ne passe dans le jeu de recette autonome.
node -e 'const {comptes}=require("/tmp/ntanova-recette-source/identifiants-recette.json");console.log(JSON.stringify({comptes}))' >"$dossier/recette.json"
(cd "$dossier" && shasum -a 256 base.sql comptes facteurs recette.json > integrite)
echo 'Export fictif terminé. La source peut être arrêtée.'
