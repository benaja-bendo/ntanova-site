#!/bin/bash
# Deux connexions isolées sur la copie de contrôle (`postgres-laravel.sh verifier`, hors réseau, effacée ensuite). D'abord
# deux envois d'horaires sur le même site et la même rubrique ; puis le retrait d'une proposition face à la décision de
# l'administration, dans les deux ordres, et deux retraits de la même proposition. Le premier geste garde son verrou trois
# secondes ; le second attend, puis lit l'état final. Un seul geste produit ses effets, journalisé une fois. Une fiche
# sans horaires s'écrit « (vide) ».
set -euo pipefail
id=$1
psql_() { docker exec -i "$id" psql -X -q -At -v ON_ERROR_STOP=1 -U postgres -d comptes_laravel "$@"; }

# Données fictives validées : deux sessions de Paul (mandat d'établissement des Manguiers, sans appareil), une session
# d'Ada au second facteur pour les décisions.
psql_ <<'SQL'
insert into identite.sessions(empreinte,compte) values('course-horaires-1','c7000000-0000-4000-8000-0000000000a4'),
 ('course-horaires-2','c7000000-0000-4000-8000-0000000000a4');
insert into identite.sessions(empreinte,compte,facteur) values('course-horaires-ada','c7000000-0000-4000-8000-0000000000a1',
 (select id from identite.facteurs where compte='c7000000-0000-4000-8000-0000000000a1' order by nom limit 1));
SQL
attente="case when clock_timestamp()-statement_timestamp()>interval '1 second' then ' après attente' else ' sans attente' end"
etat() {
  psql_ -c "select count(*)||' proposition(s), journal '||(select count(*) from prive.journal_propositions j
    where j.campus_id='$1')||', fiche '||(select coalesce(nullif(array_to_string(c.shifts,','),''),'(vide)')
    from public.campuses c where c.id='$1')||', états '||string_agg(p.status::text,',' order by p.submitted_at,p.id)
    from prive.page_proposals p where p.campus_id='$1'"
}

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
  etat "$site"
}
# Le retrait (rôle web, session de Paul) et le refus (Ada) de la proposition ouverte du site, à sa version 1.
retrait() {
  echo "set role ntanova_comptes; select identite.retirer_horaires('$1','$2'::uuid,'$3'::uuid,1)->>'etat'"
}
refus() {
  echo "do \$\$ declare t text; begin perform set_config('ntanova.session','course-horaires-ada',true);
    begin perform public.decide_page_proposal('$1',1,'refuser','Recette : course'); t:='refusee';
    exception when sqlstate 'PT409' then t:='deja_tranchee'; end;
    raise notice '%', t||$attente; end \$\$;"
}
ouverte() { psql_ -c "select id from prive.page_proposals where campus_id='$1' and status='envoyee'"; }
centre=b7000000-0000-4000-8000-000000000021
mpita=b7000000-0000-4000-8000-000000000022
meme=$(uuidgen | tr "A-Z" "a-z")
bilan=$(
  course $centre "$(uuidgen | tr 'A-Z' 'a-z')" "$(uuidgen | tr 'A-Z' 'a-z')" '{matin}' '{soir}'
  course $mpita "$meme" "$meme" '{journee}' '{journee}'

  # Retrait d'abord, refus ensuite : le refus trouve la proposition retirée et n'a aucun effet.
  p=$(ouverte $centre)
  psql_ -c "begin; $(retrait course-horaires-1 $centre "$p"); select pg_sleep(3); commit;" >/dev/null &
  tache=$!
  sleep 1
  echo "$centre : refus après retrait → $(psql_ -c "$(refus "$p")" 2>&1 | sed 's/^NOTICE:  //')"
  wait "$tache"
  etat $centre

  # Refus d'abord, retrait ensuite : le retrait trouve la proposition tranchée et ne l'écrit pas.
  p=$(ouverte $mpita)
  psql_ -c "begin; select set_config('ntanova.session','course-horaires-ada',true);
    select public.decide_page_proposal('$p',1,'refuser','Recette : course'); select pg_sleep(3); commit;" >/dev/null &
  tache=$!
  sleep 1
  echo "$mpita : retrait après refus → $(psql_ -c "$(retrait course-horaires-2 $mpita "$p")||$attente")"
  wait "$tache"
  etat $mpita

  # Deux retraits de la même proposition (double clic sur deux onglets) : un seul événement.
  base=$(psql_ -c "set role ntanova_comptes; select identite.horaires_du_site('course-horaires-1','$centre')->'base'")
  psql_ -c "set role ntanova_comptes; select identite.proposer_horaires('course-horaires-1','$(uuidgen | tr 'A-Z' 'a-z')'::uuid,
    '$centre'::uuid,'$base'::jsonb,'{journee}'::text[])->>'etat'" >/dev/null
  p=$(ouverte $centre)
  psql_ -c "begin; $(retrait course-horaires-1 $centre "$p"); select pg_sleep(3); commit;" >/dev/null &
  tache=$!
  sleep 1
  echo "$centre : second retrait → $(psql_ -c "$(retrait course-horaires-2 $centre "$p")||$attente")"
  wait "$tache"
  etat $centre
)
echo "$bilan"
attendu="$centre : second envoi → deja_en_attente après attente
1 proposition(s), journal 1, fiche (vide), états envoyee
$mpita : second envoi → rejouee après attente
1 proposition(s), journal 1, fiche (vide), états envoyee
$centre : refus après retrait → deja_tranchee après attente
1 proposition(s), journal 2, fiche (vide), états retiree
$mpita : retrait après refus → deja_traitee après attente
1 proposition(s), journal 2, fiche (vide), états refusee
$centre : second retrait → retiree après attente
2 proposition(s), journal 4, fiche (vide), états retiree,retiree"
[[ $bilan == "$attendu" ]] || { echo 'Courses des horaires : résultat inattendu.' >&2; exit 1; }
