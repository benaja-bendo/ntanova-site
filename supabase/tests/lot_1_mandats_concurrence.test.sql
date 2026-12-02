-- 20261201230000 : les mandats d'école, gestes SIMULTANÉS (lot 1 SaaS, ticket 254). De vraies connexions (dblink), lâchées
-- ensemble : une transaction unique ne prouverait rien de la concurrence. Ce test écrit donc pour de bon dans la base locale,
-- sur des établissements fictifs, et retire lui-même ce qu'il a écrit, au début et à la fin (la garde de l'historique ne le
-- permet qu'à la maintenance qui le demande). Les sessions sont celles du propriétaire ; chacune porte le nom d'une
-- administratrice fictive, comme une requête de l'API. Jamais sur une base en ligne.
\set ON_ERROR_STOP on
create extension if not exists pgtap with schema extensions;
select plan(13);

drop schema if exists essai_mandats cascade;
create schema essai_mandats;
create table essai_mandats.avant as
  select exists (select 1 from pg_extension where extname = 'dblink') as dblink;
create extension if not exists dblink with schema extensions;
create table essai_mandats.interblocages as select deadlocks as n from pg_stat_database where datname = current_database();

-- Ce qui est à ce test : deux établissements, onze sites, deux comptes (uuid en …09…).
create function essai_mandats.vider() returns void language plpgsql as $$
begin
  set local ntanova.effacer_historique_des_mandats = 'oui';
  delete from prive.journal_mandats where institution_id::text like 'a9000000-%' or account_id::text like '00000000-0000-4000-8000-0000000009%';
  -- Le courrier d'une invitation part avant elle ; mandats et invitations se désignent l'un l'autre : partis ensemble.
  delete from prive.school_invitation_mails where invitation_id in (
    select id from prive.school_invitations where institution_id::text like 'a9000000-%');
  with m as (delete from public.school_memberships where institution_id::text like 'a9000000-%' returning 1)
  delete from prive.school_invitations where institution_id::text like 'a9000000-%';
  delete from prive.school_profile_history where campus_id::text like 'b9000000-%';
  delete from prive.erasures where campus_id::text like 'b9000000-%';
  delete from public.campuses where id::text like 'b9000000-%';
  delete from public.institutions where id::text like 'a9000000-%';
  delete from prive.admins where id = '00000000-0000-4000-8000-0000000009d1';
  delete from public.profiles where id::text like '00000000-0000-4000-8000-0000000009%';
end $$;
select essai_mandats.vider();

-- La connexion d'une session de plus (comme `messages_concurrence.test.sql`).
create function essai_mandats.adresse() returns text language sql as $$
  select case when (select rolsuper from pg_roles where rolname = current_user)
    then format('host=%s port=%s dbname=%s user=%s', split_part(current_setting('unix_socket_directories'), ',', 1), current_setting('port'), current_database(), current_user)
    else format('host=%s port=%s dbname=%s user=postgres password=postgres', host(inet_server_addr()), inet_server_port(), current_database()) end $$;
-- Lâche toutes les requêtes ensemble ; rend « résultat=nombre », ou l'erreur.
create function essai_mandats.rafale(p_requetes text[]) returns text language plpgsql as $$
declare
  i integer;
  v text[] := '{}';
  t text;
begin
  perform pg_advisory_lock(2541);
  for i in 1..cardinality(p_requetes) loop
    perform extensions.dblink_connect('m' || i, essai_mandats.adresse());
    perform extensions.dblink_send_query('m' || i, format('select essai_mandats.lancer(%L)', p_requetes[i]));
  end loop;
  for i in 1..200 loop
    exit when (select count(*) from pg_locks l where l.locktype = 'advisory' and l.objid = 2541 and not l.granted) >= cardinality(p_requetes);
    perform pg_sleep(0.02);
  end loop;
  perform pg_advisory_unlock(2541);
  for i in 1..cardinality(p_requetes) loop
    begin
      select r.x into t from extensions.dblink_get_result('m' || i) as r(x text);
    exception when others then
      t := 'ERREUR-' || sqlstate;
    end;
    v := array_append(v, coalesce(t, 'rien'));
    perform extensions.dblink_disconnect('m' || i);
  end loop;
  return (select string_agg(c || '=' || n, ' ' order by c) from (select c, count(*) n from unnest(v) c group by c) g);
end $$;
-- Chaque session agit pour l'administratrice fictive (Ada), comme par l'API : ses gestes portent son nom.
create function essai_mandats.lancer(p_sql text) returns text language plpgsql volatile as $$
declare v text;
begin
  perform set_config('request.jwt.claims', '{"sub":"00000000-0000-4000-8000-0000000009d1","role":"authenticated"}', true);
  perform pg_advisory_xact_lock_shared(2541);
  execute p_sql into v;
  return v;
end $$;
-- Ouvrir un mandat comme le fait l'acceptation.
create function essai_mandats.ouvrir(p_compte uuid, p_institution uuid, p_campus uuid, p_role text) returns text language sql as $$
  insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name)
  values (p_compte, p_institution, p_campus, p_role, '', case when p_campus is not null then '' end)
  returning 'ouvert';
$$;

select public.register_account('00000000-0000-4000-8000-0000000009d1', 'Ada');
insert into prive.admins (id) values ('00000000-0000-4000-8000-0000000009d1');
select public.register_account('00000000-0000-4000-8000-0000000009a1', 'Rose');
select public.register_account('00000000-0000-4000-8000-0000000009a2', 'Paul');
insert into public.institutions (id, name, kind) values
  ('a9000000-0000-4000-8000-000000000001', '[Exemple] Complexe scolaire Les Manguiers (concurrence)', 'privee'),
  ('a9000000-0000-4000-8000-000000000002', '[Exemple] Groupe scolaire du Fleuve (concurrence)', 'privee');
insert into public.campuses (id, institution_id, slug, origin, label, publication)
select ('b9000000-0000-4000-8000-0000000000' || lpad(g::text, 2, '0'))::uuid,
       case when g = 99 then 'a9000000-0000-4000-8000-000000000002' else 'a9000000-0000-4000-8000-000000000001' end::uuid,
       'essai-concurrence-' || g, 'admin', 'Site ' || g, 'brouillon'
from (select generate_series(1, 11) g union all select 99) s;

-- Dix invitations simultanées pour le même mandat d'établissement : une seule ------------------------------------------------

select is(essai_mandats.rafale((select array_agg($q$select (select 'invitee' from public.invite_school_member('a9000000-0000-4000-8000-000000000001', null,
  'etablissement', 'responsable', 'zoe@exemple.test', 'appel', now(), 'Promotrice'))$q$::text) from generate_series(1, 10))),
  'ERREUR-23505=9 invitee=1', 'Dix invitations simultanées, portée établissement : une seule est ouverte');
select is((select count(*)::int from prive.school_invitations where institution_id = 'a9000000-0000-4000-8000-000000000001' and status = 'en_attente'), 1,
  'Une invitation en attente, un seul jeton');

-- Dix ouvertures simultanées du même mandat d'établissement : une seule (un site vide compte comme une valeur) -----------------

select is(essai_mandats.rafale((select array_agg($q$select essai_mandats.ouvrir('00000000-0000-4000-8000-0000000009a2', 'a9000000-0000-4000-8000-000000000001',
  null, 'responsable')$q$::text) from generate_series(1, 10))),
  'ERREUR-23505=9 ouvert=1', 'Dix ouvertures simultanées du même mandat d''établissement : une seule passe');
select is((select count(*)::int from prive.journal_mandats where account_id = '00000000-0000-4000-8000-0000000009a2' and action = 'mandat_ouvert'), 1,
  'Et le journal n''en garde qu''une');

-- Ouvrir un mandat de site pendant qu'on rattache ce site ailleurs : jamais un mandat ouvert sur le mauvais périmètre -----------

select is(essai_mandats.rafale((select array_agg(x order by random()) from (
    select format($q$select essai_mandats.ouvrir('00000000-0000-4000-8000-0000000009a1', 'a9000000-0000-4000-8000-000000000001', %L, 'tient_la_page')$q$,
                  'b9000000-0000-4000-8000-0000000000' || lpad(g::text, 2, '0')) x from generate_series(1, 10) g
    union all
    select format($q$select (public.attach_campus_to_institution(%L, 'a9000000-0000-4000-8000-000000000002') ->> 'institution' is not null)::text || '-rattache'$q$,
                  'b9000000-0000-4000-8000-0000000000' || lpad(g::text, 2, '0')) from generate_series(1, 10) g) y))
  ~ '^(ERREUR-22023=[0-9]+ )?(ouvert=[0-9]+ )?true-rattache=10$', true,
  'Dix ouvertures et dix rattachements mêlés : chaque rattachement passe, chaque ouverture passe ou voit le site parti');
select is((select count(*)::int from public.school_memberships m
           where m.account_id = '00000000-0000-4000-8000-0000000009a1' and m.status <> 'retire'), 0,
  'Aucun mandat de site ne reste ouvert sur l''établissement quitté');
select is((select count(*)::int from public.school_memberships m join prive.journal_mandats j on j.membership_id = m.id and j.action = 'mandat_retire'
           where m.account_id = '00000000-0000-4000-8000-0000000009a1' and j.reason = 'site_rattache_ailleurs'),
  (select count(*)::int from public.school_memberships m where m.account_id = '00000000-0000-4000-8000-0000000009a1'),
  'Chaque mandat ouvert avant le rattachement est retiré par lui, et le journal le dit');

-- Retirer et suspendre en même temps : un seul état final, une seule décision au journal -------------------------------------

select essai_mandats.ouvrir('00000000-0000-4000-8000-0000000009a1', 'a9000000-0000-4000-8000-000000000001',
                            'b9000000-0000-4000-8000-000000000011', 'responsable');
create table essai_mandats.cible as select id from public.school_memberships
  where account_id = '00000000-0000-4000-8000-0000000009a1' and campus_id = 'b9000000-0000-4000-8000-000000000011';
select is(essai_mandats.rafale((select array_agg(x order by random()) from (
    select format($q$select public.revoke_school_membership(%L, 'départ')::text$q$, id) x from essai_mandats.cible, generate_series(1, 8)
    union all
    select format($q$select public.suspend_school_membership(%L, 'à vérifier')::text$q$, id) from essai_mandats.cible, generate_series(1, 8)) y))
  ~ '^(ERREUR-PT409=[0-9]+ )retire=1( suspendu=1)?$', true,
  'Huit retraits et huit suspensions mêlés : un retrait passe, une suspension au plus, les autres sont refusés');
select is((select status::text from public.school_memberships where id = (select id from essai_mandats.cible)), 'retire', 'Le mandat finit retiré');
select is((select count(*)::int from prive.journal_mandats where membership_id = (select id from essai_mandats.cible) and action = 'mandat_retire'), 1,
  'Le retrait n''est écrit qu''une fois');

-- Rétablir pendant qu'on rattache : pas d'interblocage, et le mandat ne survit pas au départ du site -------------------------

select essai_mandats.ouvrir('00000000-0000-4000-8000-0000000009a1', 'a9000000-0000-4000-8000-000000000001',
                            'b9000000-0000-4000-8000-000000000011', 'tient_la_page');
truncate essai_mandats.cible;
insert into essai_mandats.cible select id from public.school_memberships
  where account_id = '00000000-0000-4000-8000-0000000009a1' and campus_id = 'b9000000-0000-4000-8000-000000000011' and status = 'actif';
select public.suspend_school_membership(id, 'à vérifier') from essai_mandats.cible;
select is(essai_mandats.rafale((select array_agg(x order by random()) from (
    select format($q$select public.reinstate_school_membership(%L, 'confirmé')::text$q$, id) x from essai_mandats.cible
    union all
    select $q$select (public.attach_campus_to_institution('b9000000-0000-4000-8000-000000000011', 'a9000000-0000-4000-8000-000000000002') ->> 'institution' is not null)::text || '-rattache'$q$::text) y))
  !~ 'ERREUR-40P01', true, 'Rétablir et rattacher en même temps : aucun interblocage');
select is((select status::text from public.school_memberships where id = (select id from essai_mandats.cible)), 'retire',
  'Le mandat ne reste pas ouvert sur un site parti');

select pg_sleep(1);
select is((select d.deadlocks from pg_stat_database d where d.datname = current_database()), (select n from essai_mandats.interblocages),
  'Aucun interblocage');

select * from finish();
select essai_mandats.vider();
select not dblink as a_retirer from essai_mandats.avant \gset
drop schema essai_mandats cascade;
\if :a_retirer
drop extension dblink;
\endif
