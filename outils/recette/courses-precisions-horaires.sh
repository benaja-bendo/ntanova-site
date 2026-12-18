#!/bin/bash
# Deux connexions isolées sur la copie de contrôle (`postgres-laravel.sh verifier`, hors réseau, effacée ensuite), après
# les courses des horaires : la réponse à une question de NTanova. Deux réponses différentes à la même question, la même
# réponse sur deux onglets, puis la réponse d'un collègue face au retrait de l'auteur, dans les deux ordres, à la même
# version de départ. Le premier geste garde son verrou trois secondes ; le second attend, puis lit l'état final. Une seule
# transition est retenue, journalisée une fois. Un retrait voulu ensuite, à la nouvelle version, reste possible.
set -euo pipefail
id=$1
psql_() { docker exec -i "$id" psql -X -q -At -v ON_ERROR_STOP=1 -U postgres -d comptes_laravel "$@"; }

# Données fictives validées : deux sessions de Paul (mandat d'établissement des Manguiers, auteur), une de Théo (mandat
# du site Centre, collègue), une d'Ada au second facteur pour les questions.
psql_ <<'SQL'
insert into identite.sessions(empreinte,compte) values('course-precision-1','c7000000-0000-4000-8000-0000000000a4'),
 ('course-precision-2','c7000000-0000-4000-8000-0000000000a4'),('course-precision-theo','c7000000-0000-4000-8000-0000000000a5');
insert into identite.sessions(empreinte,compte,facteur) values('course-precision-ada','c7000000-0000-4000-8000-0000000000a1',
 (select id from identite.facteurs where compte='c7000000-0000-4000-8000-0000000000a1' order by nom limit 1));
SQL
attente="case when clock_timestamp()-statement_timestamp()>interval '1 second' then ' après attente' else ' sans attente' end"
uuid() { uuidgen | tr 'A-Z' 'a-z'; }
# L'état d'une proposition : statut/version, genres des échanges dans l'ordre, événements au journal, fiche du site.
etat() {
  psql_ -c "select p.status||'/'||p.row_version||', échanges '||coalesce((select string_agg(m.kind,',' order by m.at,m.id)
    from prive.page_proposal_messages m where m.proposal_id=p.id),'aucun')||', journal '||(select count(*)
    from prive.journal_propositions j where j.proposal_id=p.id)||', fiche '||(select coalesce(nullif(array_to_string(
    c.shifts,','),''),'(vide)') from public.campuses c where c.id=p.campus_id) from prive.page_proposals p where p.id='$1'"
}
# Une proposition de Paul sur le site, puis une question d'Ada : version 2, NTanova attend la réponse de l'école.
question() {
  local p
  p=$(uuid)
  psql_ -c "set role ntanova_comptes; select identite.proposer_horaires('course-precision-1','$p'::uuid,'$1'::uuid,
    identite.horaires_du_site('course-precision-1','$1')->'base','{soir}'::text[])->>'etat'" >/dev/null
  psql_ -c "select set_config('ntanova.session','course-precision-ada',false);
    select status from public.decide_page_proposal('$p',$2,'preciser','Recette : course')" >/dev/null
  echo "$p"
}
# $1 : session ; $2 : site ; $3 : proposition ; $4 : version ; $5 : identifiant de réponse ; $6 : texte.
reponse() {
  echo "set role ntanova_comptes; select identite.repondre_horaires('$1','$2'::uuid,'$3'::uuid,$4,'$5'::uuid,'$6')->>'etat'"
}
retrait() {
  echo "set role ntanova_comptes; select identite.retirer_horaires('$1','$2'::uuid,'$3'::uuid,$4)->>'etat'"
}
# Le premier geste tenu trois secondes dans sa transaction, le second lancé pendant ce temps.
course() {
  psql_ -c "begin; $1; select pg_sleep(3); commit;" >/dev/null &
  local tache=$!
  sleep 1
  psql_ -c "$2||$attente"
  wait "$tache"
}
centre=b7000000-0000-4000-8000-000000000021
mpita=b7000000-0000-4000-8000-000000000022
bilan=$(
  # Deux réponses différentes, sur deux onglets, à la même question : la seconde trouve la question déjà répondue.
  p=$(question $mpita 1)
  echo "$mpita : seconde réponse → $(course "$(reponse course-precision-1 $mpita "$p" 2 "$(uuid)" 'Réponse A')" \
    "$(reponse course-precision-2 $mpita "$p" 2 "$(uuid)" 'Réponse B')")"
  etat "$p"

  # Nouvelle question sur la même proposition ; la même réponse envoyée deux fois (double appui) : un seul message.
  psql_ -c "select set_config('ntanova.session','course-precision-ada',false);
    select status from public.decide_page_proposal('$p',3,'preciser','Recette : encore')" >/dev/null
  r=$(uuid)
  echo "$mpita : même réponse rejouée → $(course "$(reponse course-precision-1 $mpita "$p" 4 "$r" 'Réponse C')" \
    "$(reponse course-precision-2 $mpita "$p" 4 "$r" 'Réponse C')")"
  etat "$p"

  # Réponse du collègue d'abord, retrait de l'auteur ensuite à la même version : le retrait fait relire. Retiré ensuite
  # pour de bon, à la nouvelle version.
  p=$(question $centre 1)
  echo "$centre : retrait après réponse → $(course "$(reponse course-precision-theo $centre "$p" 2 "$(uuid)" 'Réponse D')" \
    "$(retrait course-precision-1 $centre "$p" 2)")"
  echo "$centre : retrait voulu ensuite → $(psql_ -c "$(retrait course-precision-1 $centre "$p" 3)")"
  etat "$p"

  # Retrait de l'auteur d'abord, réponse du collègue ensuite : la réponse ne part pas.
  p=$(question $centre 1)
  echo "$centre : réponse après retrait → $(course "$(retrait course-precision-1 $centre "$p" 2)" \
    "$(reponse course-precision-theo $centre "$p" 2 "$(uuid)" 'Réponse E')")"
  etat "$p"
)
echo "$bilan"
attendu="$mpita : seconde réponse → deja_repondue après attente
envoyee/3, échanges precision,reponse, journal 3, fiche (vide)
$mpita : même réponse rejouée → rejouee après attente
envoyee/5, échanges precision,reponse,precision,reponse, journal 5, fiche (vide)
$centre : retrait après réponse → a_relire après attente
$centre : retrait voulu ensuite → retiree
retiree/4, échanges precision,reponse, journal 4, fiche (vide)
$centre : réponse après retrait → deja_traitee après attente
retiree/3, échanges precision, journal 3, fiche (vide)"
[[ $bilan == "$attendu" ]] || { echo 'Courses des réponses : résultat inattendu.' >&2; exit 1; }
