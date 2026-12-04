-- 20261206100000 : les équipements proposés par l'école, gestes SIMULTANÉS (lot 3 SaaS). De vraies connexions (dblink),
-- lâchées ensemble : une transaction unique ne prouverait rien de la concurrence. Ce test écrit donc pour de bon dans la
-- base locale, sur des établissements fictifs, et retire lui-même ce qu'il a écrit, au début et à la fin (les gardes de
-- l'historique ne le permettent qu'à la maintenance qui le demande). Jamais sur une base en ligne.
\set ON_ERROR_STOP on
create extension if not exists pgtap with schema extensions;
select plan(9);

drop schema if exists essai_equipements cascade;
create schema essai_equipements;
create table essai_equipements.avant as
  select exists (select 1 from pg_extension where extname = 'dblink') as dblink;
create extension if not exists dblink with schema extensions;
create table essai_equipements.interblocages as select deadlocks as n from pg_stat_database where datname = current_database();

-- Ce qui est à ce test : un établissement, huit sites, deux comptes (uuid en …e3…).
create function essai_equipements.vider() returns void language plpgsql as $$
begin
  set local ntanova.effacer_historique_des_propositions = 'oui';
  set local ntanova.effacer_historique_des_mandats = 'oui';
  delete from prive.page_proposal_messages where proposal_id in (select id from prive.page_proposals where institution_id::text like 'ae300000-%');
  delete from prive.journal_propositions where institution_id::text like 'ae300000-%';
  delete from prive.page_proposals where institution_id::text like 'ae300000-%';
  delete from prive.journal_mandats where institution_id::text like 'ae300000-%' or account_id::text like '00000000-0000-4000-8000-000000000e3%';
  delete from public.school_memberships where account_id::text like '00000000-0000-4000-8000-000000000e3%';
  delete from prive.campus_fact_history where campus_id::text like 'be300000-%';
  delete from public.campus_facts where campus_id::text like 'be300000-%';
  delete from prive.erasures where campus_id::text like 'be300000-%';
  delete from public.campuses where id::text like 'be300000-%';
  delete from public.institutions where id::text like 'ae300000-%';
  delete from prive.admins where id = '00000000-0000-4000-8000-000000000e3d';
  delete from public.profiles where id::text like '00000000-0000-4000-8000-000000000e3%';
end $$;
select essai_equipements.vider();

create function essai_equipements.adresse() returns text language sql as $$
  select case when (select rolsuper from pg_roles where rolname = current_user)
    then format('host=%s port=%s dbname=%s user=%s', split_part(current_setting('unix_socket_directories'), ',', 1), current_setting('port'), current_database(), current_user)
    else format('host=%s port=%s dbname=%s user=postgres password=postgres', host(inet_server_addr()), inet_server_port(), current_database()) end $$;
-- Lâche toutes les requêtes ensemble ; rend « résultat=nombre », ou l'erreur. Chaque requête : « compte;sql ».
create function essai_equipements.rafale(p_requetes text[]) returns text language plpgsql as $$
declare
  i integer;
  v text[] := '{}';
  t text;
begin
  perform pg_advisory_lock(2582);
  for i in 1..cardinality(p_requetes) loop
    perform extensions.dblink_connect('q' || i, essai_equipements.adresse());
    perform extensions.dblink_send_query('q' || i, format('select essai_equipements.lancer(%L)', p_requetes[i]));
  end loop;
  for i in 1..200 loop
    exit when (select count(*) from pg_locks l where l.locktype = 'advisory' and l.objid = 2582 and not l.granted) >= cardinality(p_requetes);
    perform pg_sleep(0.02);
  end loop;
  perform pg_advisory_unlock(2582);
  for i in 1..cardinality(p_requetes) loop
    begin
      select r.x into t from extensions.dblink_get_result('q' || i) as r(x text);
    exception when others then
      t := 'ERREUR-' || sqlstate;
    end;
    v := array_append(v, coalesce(t, 'rien'));
    perform extensions.dblink_disconnect('q' || i);
  end loop;
  return (select string_agg(c || '=' || n, ' ' order by c collate "C") from (select c, count(*) n from unnest(v) c group by c) g);
end $$;
-- Chaque session agit pour le compte nommé avant le point-virgule, comme une requête de l'API.
create function essai_equipements.lancer(p_requete text) returns text language plpgsql volatile as $$
declare v text;
begin
  perform set_config('request.jwt.claims',
    json_build_object('sub', split_part(p_requete, ';', 1), 'role', 'authenticated')::text, true);
  perform pg_advisory_xact_lock_shared(2582);
  execute substr(p_requete, strpos(p_requete, ';') + 1) into v;
  return v;
end $$;
create function essai_equipements.site(g int) returns uuid language sql immutable as $$
  select ('be300000-0000-4000-8000-0000000000' || lpad(g::text, 2, '0'))::uuid $$;
create function essai_equipements.prop(g int) returns uuid language sql immutable as $$
  select ('ce300000-0000-4000-8000-0000000000' || lpad(g::text, 2, '0'))::uuid $$;
-- Un envoi, tel que l'écran le fait : la version de départ lue juste avant (un site sans équipement).
create function essai_equipements.envoi(p_id uuid, p_site uuid, p_cle text) returns text language sql as $$
  select format($q$select status || '-' || replayed from public.submit_page_proposal(%L, %L, 'equipements', '{"facts": []}', %L)$q$,
                p_id, p_site, jsonb_build_object('changes', jsonb_build_array(jsonb_build_object('key', p_cle, 'value', 'present'))));
$$;
create function essai_equipements.accepter(p_id uuid) returns text language sql as $$
  select format($q$select status || '-' || replayed from public.decide_page_proposal(%L, 1, 'accepter', null)$q$, p_id);
$$;
create function essai_equipements.saisir(p_site uuid) returns text language sql as $$
  select format($q$select (public.set_school_fact(%L, null, 'eau', null, 'present', 'ecole', '2026-11-20', null) is not null)::text || '-saisi'$q$, p_site);
$$;

select public.register_account('00000000-0000-4000-8000-000000000e3d', 'Ada');
insert into prive.admins (id) values ('00000000-0000-4000-8000-000000000e3d');
select public.register_account('00000000-0000-4000-8000-000000000e31', 'Rose');
insert into public.institutions (id, name, kind) values
  ('ae300000-0000-4000-8000-000000000001', '[Exemple] École des Palmiers (équipements)', 'privee');
insert into public.campuses (id, institution_id, slug, origin, label, publication)
select essai_equipements.site(g), 'ae300000-0000-4000-8000-000000000001', 'essai-equipements-' || g, 'admin', 'Site ' || g, 'brouillon'
from generate_series(1, 8) g;
insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name)
values ('00000000-0000-4000-8000-000000000e31', 'ae300000-0000-4000-8000-000000000001', null, 'responsable', '', null);

-- Dix envois simultanés du même identifiant (double appui, réponse perdue puis rejouée) : une seule proposition --------------

select is(essai_equipements.rafale((select array_agg('00000000-0000-4000-8000-000000000e31;' ||
    essai_equipements.envoi(essai_equipements.prop(1), essai_equipements.site(1), 'cantine')) from generate_series(1, 10))),
  'envoyee-false=1 envoyee-true=9', 'Dix envois du même identifiant : un seul écrit, neuf rejoués');

-- Dix « Accepter » simultanés sur la même proposition (double appui, deux onglets) : une seule écriture ---------------------

select is(essai_equipements.rafale((select array_agg('00000000-0000-4000-8000-000000000e3d;' ||
    essai_equipements.accepter(essai_equipements.prop(1))) from generate_series(1, 10))),
  'acceptee-false=1 acceptee-true=9', 'Dix acceptations simultanées : une seule écrit, neuf rejouées');
select is((select count(*)::int || ':' || count(*) filter (where proposal_id = essai_equipements.prop(1))
           from prive.revisions_equipements where campus_id = essai_equipements.site(1)), '1:1',
  'Une seule révision, celle de la proposition');
select is((select count(*)::int from prive.campus_fact_history where campus_id = essai_equipements.site(1)), 1,
  'Une seule ligne d''historique');

-- Accepter pendant que l'administration saisit un autre équipement du même site : jamais une saisie perdue ----------------

select essai_equipements.lancer('00000000-0000-4000-8000-000000000e31;' || essai_equipements.envoi(essai_equipements.prop(g), essai_equipements.site(g), 'cantine'))
from generate_series(2, 8) g;
select is(essai_equipements.rafale((select array_agg(x order by random()) from (
    select '00000000-0000-4000-8000-000000000e3d;' || essai_equipements.accepter(essai_equipements.prop(g)) x from generate_series(2, 8) g
    union all
    select '00000000-0000-4000-8000-000000000e3d;' || essai_equipements.saisir(essai_equipements.site(g)) from generate_series(2, 8) g) y))
  ~ '^(ERREUR-PT409=[0-9]+ )?(acceptee-false=[0-9]+ )?true-saisi=7$', true,
  'Sept acceptations et sept saisies mêlées : chaque saisie passe, chaque acceptation passe ou voit la fiche changée');
select is((select count(*)::int from generate_series(2, 8) g
           where not exists (select 1 from public.campus_facts f where f.campus_id = essai_equipements.site(g) and f.key = 'eau')), 0,
  'Aucune saisie de l''administration n''est perdue');
select is((select count(*)::int from prive.page_proposals p where p.campus_id in (select essai_equipements.site(g) from generate_series(2, 8) g)
             and (p.status = 'acceptee') <> exists (select 1 from public.campus_facts f where f.campus_id = p.campus_id and f.key = 'cantine')), 0,
  'Une cantine n''est écrite que par une acceptation qui a passé');
select is((select count(*)::int from generate_series(1, 8) g
           where (select r.facts from prive.revisions_equipements r where r.campus_id = essai_equipements.site(g) order by r.ordre desc limit 1)
                 is distinct from prive.equipements_du_site(essai_equipements.site(g), true)), 0,
  'La dernière révision de chaque site est son contenu réel');

select pg_sleep(1);
select is((select d.deadlocks from pg_stat_database d where d.datname = current_database()), (select n from essai_equipements.interblocages),
  'Aucun interblocage');

select * from finish();
select essai_equipements.vider();
select not dblink as a_retirer from essai_equipements.avant \gset
drop schema essai_equipements cascade;
\if :a_retirer
drop extension dblink;
\endif
