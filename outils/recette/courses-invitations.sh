#!/bin/bash
# Deux connexions isolées sur la copie de contrôle (`postgres-laravel.sh verifier`, hors réseau, effacée ensuite) :
# la première décision tient le verrou, la seconde attend puis lit l'état final. Une seule produit ses effets.
set -euo pipefail
id=$1
psql_() { docker exec -i "$id" psql -X -q -At -v ON_ERROR_STOP=1 -U postgres -d comptes_laravel "$@"; }

# Données fictives validées : deux sessions de Paul (sans appareil), une session d'Ada au second facteur, trois
# invitations en attente pour Paul créées par le circuit existant.
psql_ <<'SQL'
insert into identite.sessions(empreinte,compte) values('course-paul-1','c7000000-0000-4000-8000-0000000000a4'),
 ('course-paul-2','c7000000-0000-4000-8000-0000000000a4');
insert into identite.sessions(empreinte,compte,facteur) values('course-ada','c7000000-0000-4000-8000-0000000000a1',
 (select id from identite.facteurs where compte='c7000000-0000-4000-8000-0000000000a1' order by nom limit 1));
begin;
do $$ begin perform set_config('ntanova.session','course-ada',true); end $$;
create table public.course_invitations(nom text primary key, id uuid not null);
insert into public.course_invitations
 select 'accepter_puis_refuser',invitation_id from public.invite_school_member('a7000000-0000-4000-8000-000000000001',
  'b7000000-0000-4000-8000-000000000011','site','tient_la_page','paul@recette.invalid','appel',now()-interval '1 hour','Secrétaire')
 union all
 select 'refuser_puis_accepter',invitation_id from public.invite_school_member('a7000000-0000-4000-8000-000000000001',
  null,'etablissement','responsable','paul@recette.invalid','appel',now()-interval '1 hour','Proviseur')
 union all
 select 'annuler_puis_accepter',invitation_id from public.invite_school_member('a7000000-0000-4000-8000-000000000002',
  'b7000000-0000-4000-8000-000000000022','site','tient_la_page','paul@recette.invalid','appel',now()-interval '1 hour','Adjoint');
commit;
SQL

# $1 : nom de la course ; $2 : premier geste, qui garde son verrou trois secondes ; $3 : choix du second geste.
# « INV » est remplacé par l'identifiant de l'invitation : le rôle web ne lit aucune table.
course() {
  local inv second premier
  inv=$(psql_ -c "select id from public.course_invitations where nom='$1'")
  psql_ -c "begin; ${2//INV/$inv}; select pg_sleep(3); commit;" >/dev/null &
  premier=$!
  sleep 1
  second=$(psql_ -c "set role ntanova_comptes; select identite.repondre_invitation('course-paul-2','$inv'::uuid,$3)
    ||case when clock_timestamp()-statement_timestamp()>interval '1 second' then ' après attente' else ' sans attente' end")
  wait "$premier"
  echo "$1 : second geste → $second"
  psql_ -c "select i.status||', mandats '||(select count(*) from public.school_memberships m where m.invitation_id=i.id)
    ||', journal '||coalesce((select string_agg(j.action,' ' order by j.action) from prive.journal_mandats j
       where j.invitation_id=i.id and j.action<>'invitation_creee'),'-')
    from prive.school_invitations i where i.id='$inv'"
}
web="set role ntanova_comptes; select identite.repondre_invitation('course-paul-1','INV'::uuid"
bilan=$(
  course accepter_puis_refuser "$web,true)" false
  course refuser_puis_accepter "$web,false)" true
  course annuler_puis_accepter "select set_config('ntanova.session','course-ada',true); select public.cancel_school_invitation('INV','Recette : course')" true
)
echo "$bilan"
attendu='accepter_puis_refuser : second geste → deja_acceptee après attente
acceptee, mandats 1, journal invitation_acceptee mandat_ouvert
refuser_puis_accepter : second geste → indisponible après attente
refusee, mandats 0, journal invitation_refusee
annuler_puis_accepter : second geste → indisponible après attente
annulee, mandats 0, journal invitation_annulee'
[[ $bilan == "$attendu" ]] || { echo 'Courses des invitations : résultat inattendu.' >&2; exit 1; }
