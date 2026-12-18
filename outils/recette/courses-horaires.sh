#!/bin/bash
# Deux connexions isolées sur la copie de contrôle (`postgres-laravel.sh verifier`, hors réseau, effacée ensuite) : deux
# envois d'horaires sur le même site et la même rubrique. Le premier garde son verrou trois secondes ; le second attend,
# puis lit l'état final. Une seule proposition est écrite, journalisée une fois. Une fiche sans horaires s'écrit
# « (vide) », pour que la comparaison ne dépende pas d'un espace en fin de ligne.
set -euo pipefail
id=$1
psql_() { docker exec -i "$id" psql -X -q -At -v ON_ERROR_STOP=1 -U postgres -d comptes_laravel "$@"; }

# Données fictives validées : deux sessions de Paul (mandat d'établissement des Manguiers, sans appareil).
psql_ <<'SQL'
insert into identite.sessions(empreinte,compte) values('course-horaires-1','c7000000-0000-4000-8000-0000000000a4'),
 ('course-horaires-2','c7000000-0000-4000-8000-0000000000a4');
SQL

# $1 : site ; $2, $3 : identifiants des deux envois ; $4, $5 : leurs horaires ; $6 : état attendu du second.
course() {
  local site=$1 base envoi second
  base=$(psql_ -c "set role ntanova_comptes; select identite.horaires_du_site('course-horaires-1','$site')->'base'")
  envoi="select identite.proposer_horaires('SESSION','ID'::uuid,'$site'::uuid,'$base'::jsonb,'HORAIRES'::text[])->>'etat'"
  local premier=${envoi/SESSION/course-horaires-1}; premier=${premier/ID/$2}; premier=${premier/HORAIRES/$4}
  local autre=${envoi/SESSION/course-horaires-2}; autre=${autre/ID/$3}; autre=${autre/HORAIRES/$5}
  psql_ -c "begin; set local role ntanova_comptes; $premier; select pg_sleep(3); commit;" >/dev/null &
  local tache=$!
  sleep 1
  second=$(psql_ -c "set role ntanova_comptes; select ($autre)||case when clock_timestamp()-statement_timestamp()
    >interval '1 second' then ' après attente' else ' sans attente' end")
  wait "$tache"
  echo "$site : second envoi → $second"
  psql_ -c "select count(*)||' proposition(s), journal '||(select count(*) from prive.journal_propositions j
    where j.campus_id='$site')||', fiche '||(select coalesce(nullif(array_to_string(c.shifts,','),''),'(vide)') from public.campuses c
    where c.id='$site') from prive.page_proposals p where p.campus_id='$site'"
}
centre=b7000000-0000-4000-8000-000000000021
mpita=b7000000-0000-4000-8000-000000000022
meme=$(uuidgen | tr "A-Z" "a-z")
bilan=$(
  course $centre "$(uuidgen | tr 'A-Z' 'a-z')" "$(uuidgen | tr 'A-Z' 'a-z')" '{matin}' '{soir}'
  course $mpita "$meme" "$meme" '{journee}' '{journee}'
)
echo "$bilan"
attendu="$centre : second envoi → deja_en_attente après attente
1 proposition(s), journal 1, fiche (vide)
$mpita : second envoi → rejouee après attente
1 proposition(s), journal 1, fiche (vide)"
[[ $bilan == "$attendu" ]] || { echo 'Courses des horaires : résultat inattendu.' >&2; exit 1; }
