#!/bin/bash
# Restaurer ou arrêter uniquement le conteneur créé pour cette recette.
set -euo pipefail
umask 077
appel=$PWD
cd "$(dirname "$0")"
dossier=/tmp/ntanova-laravel-autonome
[[ -d $dossier && -O $dossier && ! -L $dossier && $(LC_ALL=C ls -ld "$dossier") == drwx------* ]] || {
  echo 'Exporter d’abord les six comptes fictifs.' >&2; exit 1;
}
nom=ntanova-postgres-autonome
case ${1:-restaurer} in
  arreter)
    id=$(cat "$dossier/conteneur")
    [[ $id =~ ^[0-9a-f]{64}$ && $(docker inspect -f '{{.Name}}' "$id") == "/$nom" ]]
    docker stop "$id" >/dev/null
    unlink "$dossier/conteneur"
    if test -f "$dossier/portable.json"; then unlink "$dossier/portable.json"; fi
    exit 0 ;;
  effacer)
    test ! -e "$dossier/conteneur"
    for f in base.sql comptes facteurs recette.json integrite portable.json; do
      if test -f "$dossier/$f"; then unlink "$dossier/$f"; fi
    done
    rmdir "$dossier"
    exit 0 ;;
  restaurer|verifier) ;;
  # Copie jetable sur 56632 avec le SQL de recette du dépôt : lance la commande donnée, puis disparaît. La base en cours
  # sur 56622 n'est ni lue ni modifiée.
  essai) test $# -ge 2 || exit 2 ;;
  *) exit 2 ;;
esac
if [[ ${1:-} == essai ]]; then
  nom=ntanova-postgres-essai
  reseau=(-p 127.0.0.1:56632:5432)
elif [[ ${1:-restaurer} == verifier ]]; then
  nom=ntanova-postgres-verification
  reseau=(--network none)
else
  test ! -e "$dossier/conteneur"
  reseau=(-p 127.0.0.1:56622:5432)
fi
(cd "$dossier" && shasum -c integrite)
export POSTGRES_PASSWORD=$(openssl rand -hex 32)
id=$(docker run --platform linux/amd64 --rm -d --name "$nom" -e POSTGRES_PASSWORD \
  "${reseau[@]}" postgis/postgis:17-3.6@sha256:1ac10b2551ba84ae05db8e7da477afcd0a3fede99bcb7705da2ee157390cb095)
# Dans la copie jetable seulement, les tests HTTP en ont besoin pour jouer l'administration dans leur transaction annulée.
[[ ${1:-} == essai ]] && super=$POSTGRES_PASSWORD
unset POSTGRES_PASSWORD
if [[ ${1:-restaurer} == verifier || ${1:-} == essai ]]; then
  trap 'docker stop "$id" >/dev/null' EXIT
else
  echo "$id" > "$dossier/conteneur"
  trap './postgres-laravel.sh arreter' ERR
fi
for i in {1..90}; do
  if docker exec "$id" pg_isready -h 127.0.0.1 -U postgres >/dev/null; then break; fi
  sleep 1
done
docker exec "$id" createdb -U postgres -T template0 comptes_laravel
cible() { docker exec -i "$id" psql -X -q -v VERBOSITY=terse -U postgres -d comptes_laravel -v ON_ERROR_STOP=1 "$@"; }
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
-- Rôles de destination des politiques du dump. Aucun droit de connexion ou membre.
create role anon nologin;
create role authenticated nologin;
create role ntanova_proprietaire nologin;
grant create on database comptes_laravel to ntanova_proprietaire;
grant usage on schema extensions to ntanova_proprietaire;
SQL
{ echo 'set role ntanova_proprietaire;'; cat "$dossier/base.sql"; } | cible -1 -f - >/dev/null
mdp=$(openssl rand -hex 32)
cle=$(openssl rand -hex 32)
lecture=$(openssl rand -hex 32)
{
  printf "\\set mdp '%s'\n\\set cle '%s'\n\\set lecture '%s'\n" "$mdp" "$cle" "$lecture"
  cat comptes-laravel.sql
  echo 'copy import_comptes from stdin;'
  cat "$dossier/comptes"
  echo '\.'
  echo 'copy import_facteurs from stdin;'
  cat "$dossier/facteurs"
  echo '\.'
  cat <<'SQL'
update import_comptes set google='google-rose-recette' where courriel='rose@recette.invalid' and google is null;
insert into identite.comptes(id,courriel,empreinte,google,creation,derniere_connexion)
  select id,courriel,empreinte,google,creation,derniere_connexion from import_comptes;
insert into identite.facteurs(id,compte,nom,secret)
  select id,compte,nom,extensions.pgp_sym_encrypt(secret, :'cle') from import_facteurs;
SQL
  cat adapter-postgres-laravel.sql
  cat securite-comptes.sql
  cat invitations-laravel.sql
  cat horaires-laravel.sql
  cat jeu-fictif-laravel.sql
} | cible -1 -f -
cible -f - <verifier-comptes-laravel.sql
cible -f - <verifier-invitations-laravel.sql
cible -f - <verifier-horaires-laravel.sql
if [[ ${1:-restaurer} == verifier ]]; then
  ./courses-invitations.sh "$id"
  ./courses-horaires.sh "$id"
  echo 'Restauration et contrôles SQL réussis hors réseau.'
  exit 0
fi
if [[ ${1:-} == essai ]]; then
  echo "Copie jetable $nom sur 127.0.0.1:56632, conteneur ${id:0:12}. La base en cours n'est pas utilisée."
  statut=0
  NTANOVA_COMPTES_MDP=$mdp NTANOVA_COMPTES_CLE=$cle NTANOVA_ANNUAIRE_MOT_DE_PASSE=$lecture \
    NTANOVA_COMPTES_PORT=56632 NTANOVA_ANNUAIRE_PORT=56632 NTANOVA_ESSAI_SUPER_MDP=$super bash -c 'cd "$0" && exec "$@"' "$appel" "${@:2}" || statut=$?
  exit "$statut"
fi
printf '{"NTANOVA_COMPTES_MDP":"%s","NTANOVA_COMPTES_CLE":"%s","NTANOVA_ANNUAIRE_MOT_DE_PASSE":"%s"}\n' "$mdp" "$cle" "$lecture" > "$dossier/portable.json"
echo 'PostgreSQL autonome prêt sur 127.0.0.1:56622.'
