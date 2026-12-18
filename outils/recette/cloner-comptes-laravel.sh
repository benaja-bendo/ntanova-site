#!/bin/bash
# Uniquement après donnees-laravel.mjs --garder, sur la pile fictive au repos.
# La base distincte et son rôle disparaissent avec le conteneur de recette.
set -euo pipefail
cd "$(dirname "$0")"
source_db=supabase_db_ntanova-recette-source
./pile-ephemere.sh etat source >/dev/null
test "$(./pile-ephemere.sh psql source -Atc "select count(*)=6 and bool_and(email like '%@recette.invalid') from auth.users")" = t
cible() { docker exec -i "$source_db" psql -X -q -v VERBOSITY=terse -U postgres -d comptes_laravel -v ON_ERROR_STOP=1 "$@"; }
# Pas de remplacement implicite d'une copie existante.
docker exec "$source_db" createdb -U postgres -T template0 comptes_laravel
cible <<'SQL'
revoke all on database comptes_laravel from public;
drop schema public;
create schema extensions;
create extension postgis schema extensions;
create extension pg_trgm schema extensions;
create extension unaccent schema extensions;
create extension ltree schema extensions;
create extension pgcrypto schema extensions;
create extension "uuid-ossp" schema extensions;
SQL
docker exec "$source_db" pg_dump -U postgres -d postgres --schema=public --schema=prive --no-owner --no-acl |
  cible -1 -f - >/dev/null
# Transfert direct, sans exporter les jetons, sessions ni métadonnées modifiables.
# Un compte ambigu, un facteur illisible ou une méthode inconnue font échouer la copie.
umask 077
dossier=/tmp/ntanova-recette-source
mdp=$(openssl rand -hex 32)
cle=$(openssl rand -hex 32)
{
  printf "\\set mdp '%s'\n\\set cle '%s'\n" "$mdp" "$cle"
  cat comptes-laravel.sql
  echo 'copy import_comptes from stdin;'
  ./pile-ephemere.sh psql source -c "
    copy (select u.id, lower(trim(u.email)), nullif(u.encrypted_password,''),
      (select i.provider_id from auth.identities i where i.user_id=u.id and i.provider='google'),
      u.email_confirmed_at is not null and u.deleted_at is null
        and (u.banned_until is null or u.banned_until<=now()) and not u.is_anonymous and not u.is_sso_user
        and not exists(select from auth.identities i where i.user_id=u.id and i.provider not in ('email','google'))
      from auth.users u) to stdout"
  echo '\.'
  echo 'copy import_facteurs from stdin;'
  ./pile-ephemere.sh psql source -c "
    copy (select id,user_id,coalesce(friendly_name,'Appareil'),factor_type,secret
      from auth.mfa_factors where status='verified') to stdout"
  echo '\.'
  cat <<'SQL'
-- Seule la copie reçoit ce lien Google fictif, pour simuler le fournisseur.
update import_comptes set google='google-rose-recette' where courriel='rose@recette.invalid' and google is null;
insert into identite.comptes select id,courriel,empreinte,google from import_comptes;
insert into identite.facteurs(id,compte,nom,secret)
  select id,compte,nom,extensions.pgp_sym_encrypt(secret, :'cle') from import_facteurs;
do $$ begin
  if (select count(*) from identite.comptes) <> 6 or
     (select count(*) from identite.facteurs) <> 2 or
     exists(select from identite.comptes c left join public.profiles p on p.id=c.id where p.id is null)
  then raise exception 'Copie fictive incomplète'; end if;
end $$;
SQL
} | cible -1 -f -
cible -f - <verifier-comptes-laravel.sql
printf '{"NTANOVA_COMPTES_MDP":"%s","NTANOVA_COMPTES_CLE":"%s"}\n' "$mdp" "$cle" > "$dossier/portable.json"
