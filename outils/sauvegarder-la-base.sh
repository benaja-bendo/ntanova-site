#!/usr/bin/env bash
# Sauvegarde chiffrée de la base et des photos (ticket #81).
#
#   outils/sauvegarder-la-base.sh <dossier-de-sortie>
#
# Produit UN fichier, `sauvegarde-AAAA-MM-JJ.tar.gz.age` : le dump des schémas `public` et `prive` (PostgreSQL 17),
# la liste des photos du seau `releves` et les photos elles-mêmes, le tout CHIFFRÉ pour la clé publique `age` donnée.
# Rien n'est jamais écrit en clair hors d'un dossier temporaire, effacé à la sortie : la base contient des contacts de
# directions et des numéros Mobile Money.
#
# Variables (des secrets GitHub en ligne ; jamais écrites dans le dépôt) :
#   SAUVEGARDE_DB_URL        la chaîne de connexion de la base (le « Session pooler » de Supabase : la connexion
#                            directe est en IPv6, les exécuteurs de GitHub n'ont que de l'IPv4)
#   SUPABASE_URL             l'adresse de l'API du projet (https://<projet>.supabase.co)
#   SUPABASE_SECRET_KEY      une clé secrète du projet (sb_secret_…), pour lire les photos ; PAS l'ancienne `service_role`
#   SAUVEGARDE_CLE_PUBLIQUE  la clé publique `age` (age1…) ; la clé privée reste chez le fondateur, hors du dépôt
# Facultatives : PG_DUMP (le pg_dump à utiliser, version 17), TAILLE_MINIMALE (octets, 20000 par défaut).
#
# L'EXPORT DES IDENTITÉS (lot 0, ticket 248) est DÉSACTIVÉ par défaut ; la sauvegarde planifiée ne le demande pas. Il ne
# s'active que sur ordre du fondateur, par `SAUVEGARDE_IDENTITES=oui`. Alors, dans UN SEUL INSTANTANÉ de la base
# (`pg_export_snapshot`, puis `pg_dump --snapshot`) : le dump, les champs durables des comptes (`identites/users.csv`) et
# de leurs liens de connexion (`identites/identities.csv`), les versions de migration (`migrations.txt`), la liste des
# photos et l'heure de l'instantané (`instantane.txt`). Jamais un jeton temporaire, une session ou un facteur MFA. Les
# mots de passe hachés ne sont gardés que sur `SAUVEGARDE_HACHAGES=oui` (comptes fictifs de la recette) : sinon la colonne
# part vide, et un compte à mot de passe devra en choisir un nouveau après une restauration (NTanova se connecte par Google).
# La restauration : `outils/restaurer-la-base.sh`.
set -euo pipefail

sortie="${1:?Usage : sauvegarder-la-base.sh <dossier-de-sortie>}"
: "${SAUVEGARDE_DB_URL:?Il manque SAUVEGARDE_DB_URL}"
: "${SUPABASE_URL:?Il manque SUPABASE_URL}"
: "${SUPABASE_SECRET_KEY:?Il manque SUPABASE_SECRET_KEY}"
: "${SAUVEGARDE_CLE_PUBLIQUE:?Il manque SAUVEGARDE_CLE_PUBLIQUE}"
pg_dump_bin="${PG_DUMP:-pg_dump}"
taille_minimale="${TAILLE_MINIMALE:-20000}"
identites="${SAUVEGARDE_IDENTITES:-non}"
hachages="${SAUVEGARDE_HACHAGES:-non}"
case "$identites" in oui | non) ;; *) echo "SAUVEGARDE_IDENTITES vaut oui ou non." >&2; exit 1 ;; esac

mkdir -p "$sortie"
travail="$(mktemp -d)"
trap 'rm -rf "$travail"' EXIT
mkdir -p "$travail/photos"

# Les champs DURABLES d'un compte : qui il est et comment il se connecte. Exclus : les jetons et dates de confirmation,
# de récupération, de changement d'adresse ou de numéro, de réauthentification (temporaires), la colonne calculée
# `confirmed_at`. Une colonne qui manquerait dans une autre version d'Auth fait échouer la sauvegarde, jamais la taire.
colonnes_users="instance_id, id, aud, role, email, encrypted_password, email_confirmed_at, invited_at, last_sign_in_at,
  raw_app_meta_data, raw_user_meta_data, is_super_admin, created_at, updated_at, phone, phone_confirmed_at, banned_until,
  is_sso_user, deleted_at, is_anonymous"
hachage="null::varchar as encrypted_password"
if [ "$hachages" = "oui" ]; then
  hachage="case when email like '%@recette.invalid' then encrypted_password end as encrypted_password"
fi
selection_users="${colonnes_users/encrypted_password,/$hachage,}"
colonnes_identities="id, provider_id, user_id, identity_data, provider, last_sign_in_at, created_at, updated_at"

if [ "$identites" = "oui" ]; then
  # 1. Un seul instantané : la session qui l'exporte reste ouverte pendant le `pg_dump` et les copies (même transaction).
  mkdir -p "$travail/identites"
  cat >"$travail/instantane.sql" <<SQL
\\set ON_ERROR_STOP on
\\set VERBOSITY terse
begin isolation level repeatable read, read only;
select pg_export_snapshot() as instantane \\gset
\\setenv NTANOVA_INSTANTANE :instantane
\\! "\$NTANOVA_PG_DUMP" "\$SAUVEGARDE_DB_URL" --snapshot="\$NTANOVA_INSTANTANE" --schema=public --schema=prive --no-owner --quote-all-identifiers --format=plain --file="$travail/base.sql"; echo \$? >"$travail/pg_dump.code"
\\copy (select to_char(now() at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"')) to '$travail/instantane.txt'
\\copy (select $(echo $selection_users) from auth.users order by id) to '$travail/identites/users.csv' with (format csv, header)
\\copy (select $colonnes_identities from auth.identities order by id) to '$travail/identites/identities.csv' with (format csv, header)
\\copy (select version from supabase_migrations.schema_migrations order by version) to '$travail/migrations.txt'
\\copy (select name from storage.objects where bucket_id = 'releves' order by name) to '$travail/photos.txt'
\\copy (select count(*) || ' ' || count(*) filter (where coalesce(encrypted_password, '') <> '') from auth.users) to '$travail/comptes.txt'
commit;
SQL
  NTANOVA_PG_DUMP="$pg_dump_bin" psql "$SAUVEGARDE_DB_URL" -X -q -f "$travail/instantane.sql" >/dev/null
  [ "$(cat "$travail/pg_dump.code" 2>/dev/null)" = "0" ] || { echo "pg_dump a échoué dans l'instantané : la sauvegarde est refusée." >&2; exit 1; }
  grep -q . "$travail/migrations.txt" || { echo "Aucune version de migration lue : la sauvegarde est refusée." >&2; exit 1; }
  head -1 "$travail/identites/users.csv" | grep -q '^instance_id,id,' \
    || { echo "Les comptes n'ont pas été lus : la sauvegarde est refusée." >&2; exit 1; }
else
  # 1. La base : les deux schémas du cœur, comme le dit « Sortir de Supabase » dans supabase/schema.md.
  "$pg_dump_bin" "$SAUVEGARDE_DB_URL" --schema=public --schema=prive --no-owner --quote-all-identifiers \
    --format=plain --file="$travail/base.sql"
fi

# Un dump vide ou tronqué n'est pas une sauvegarde : on s'arrête, et la nuit passe en rouge.
taille="$(wc -c <"$travail/base.sql" | tr -d ' ')"
if [ "$taille" -lt "$taille_minimale" ]; then
  echo "Le dump ne fait que $taille octets (au moins $taille_minimale attendus) : la sauvegarde est refusée." >&2
  exit 1
fi
for attendu in '"field_submissions"' '"campuses"' '"admins"'; do
  grep -q "CREATE TABLE .*$attendu" "$travail/base.sql" \
    || { echo "Le dump ne contient pas la table $attendu : la sauvegarde est refusée." >&2; exit 1; }
done

# 2. Les photos : leurs chemins viennent de la base (de l'instantané, avec les identités), leur contenu du stockage.
if [ "$identites" = "non" ]; then
  psql "$SAUVEGARDE_DB_URL" -X -At -v ON_ERROR_STOP=1 \
    -c "select name from storage.objects where bucket_id = 'releves' order by name" >"$travail/photos.txt"
fi
entetes=(-H "apikey: $SUPABASE_SECRET_KEY")
# Une ancienne clé (un jeton) se présente aussi en `Authorization` ; une clé « sb_secret_… » ne va que dans `apikey`.
case "$SUPABASE_SECRET_KEY" in eyJ*) entetes+=(-H "Authorization: Bearer $SUPABASE_SECRET_KEY");; esac
nombre=0
while IFS= read -r chemin; do
  [ -n "$chemin" ] || continue
  mkdir -p "$travail/photos/$(dirname "$chemin")"
  curl -fsS --retry 3 --retry-delay 2 "${entetes[@]}" \
    "${SUPABASE_URL%/}/storage/v1/object/releves/$chemin" -o "$travail/photos/$chemin"
  nombre=$((nombre + 1))
done <"$travail/photos.txt"
attendues="$(grep -c . "$travail/photos.txt" || true)"
if [ "$nombre" -ne "$attendues" ]; then
  echo "$nombre photos copiées sur $attendues : la sauvegarde est refusée." >&2
  exit 1
fi

# 3. Une archive, chiffrée. `age` n'écrit le fichier qu'en entier : jamais une demi-sauvegarde en clair.
fichier="$sortie/sauvegarde-$(date -u +%F).tar.gz.age"
contenu=(base.sql photos.txt photos)
if [ "$identites" = "oui" ]; then contenu+=(identites migrations.txt instantane.txt); fi
tar -C "$travail" -cz "${contenu[@]}" | age -r "$SAUVEGARDE_CLE_PUBLIQUE" -o "$fichier"
complement=""
if [ "$identites" = "oui" ]; then
  gardes="non gardés"
  if [ "$hachages" = "oui" ]; then gardes="gardés pour les comptes fictifs seulement"; fi
  read -r comptes avec_hachage <"$travail/comptes.txt"
  complement=" ; identités : $comptes comptes, dont $avec_hachage avec un mot de passe haché ($gardes) ; instantané $(cat "$travail/instantane.txt")"
fi
echo "Sauvegarde chiffrée : $fichier ($(wc -c <"$fichier" | tr -d ' ') octets ; base : $taille octets ; $nombre photos$complement)."
