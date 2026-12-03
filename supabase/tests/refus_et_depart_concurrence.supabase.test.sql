-- Lot B des retours du 03/12 : refuser, accepter et quitter EN MÊME TEMPS. De vraies connexions (dblink), lâchées ensemble :
-- ce test écrit pour de bon dans la base locale (comptes d'identité fictifs, établissements `[Exemple]`) et retire lui-même ce
-- qu'il a écrit, au début et à la fin. Chaque session agit au nom d'un compte fictif, comme une requête de l'API. Jamais sur
-- une base en ligne.
\set ON_ERROR_STOP on
create extension if not exists pgtap with schema extensions;
select plan(9);

drop schema if exists essai_refus cascade;
create schema essai_refus;
create table essai_refus.avant as select exists (select 1 from pg_extension where extname = 'dblink') as dblink;
create extension if not exists dblink with schema extensions;
create table essai_refus.interblocages as select deadlocks as n from pg_stat_database where datname = current_database();

-- Ce qui est à ce test : l'établissement a3…, ses sites b3…, les comptes …e3….
create function essai_refus.vider() returns void language plpgsql as $$
begin
  set local ntanova.effacer_historique_des_mandats = 'oui';
  delete from prive.journal_mandats where institution_id::text like 'a3000000-%';
  delete from prive.school_takeovers where institution_id::text like 'a3000000-%';
  delete from prive.school_invitation_mails where invitation_id in (
    select id from prive.school_invitations where institution_id::text like 'a3000000-%');
  with m as (delete from public.school_memberships where institution_id::text like 'a3000000-%' returning 1)
  delete from prive.school_invitations where institution_id::text like 'a3000000-%';
  delete from prive.school_profile_history where campus_id::text like 'b3000000-%';
  delete from prive.erasures where campus_id::text like 'b3000000-%';
  delete from public.campuses where id::text like 'b3000000-%';
  delete from public.institutions where id::text like 'a3000000-%';
  delete from prive.admins where id::text like '00000000-0000-4000-8000-0000000e30%';
  delete from public.relais where id::text like '00000000-0000-4000-8000-0000000e30%';
  delete from public.profiles where id::text like '00000000-0000-4000-8000-0000000e30%';
  delete from auth.users where id::text like '00000000-0000-4000-8000-0000000e30%';
end $$;
select essai_refus.vider();

create function essai_refus.adresse() returns text language sql as $$
  select case when (select rolsuper from pg_roles where rolname = current_user)
    then format('host=%s port=%s dbname=%s user=%s', split_part(current_setting('unix_socket_directories'), ',', 1), current_setting('port'), current_database(), current_user)
    else format('host=%s port=%s dbname=%s user=postgres password=postgres', host(inet_server_addr()), inet_server_port(), current_database()) end $$;
-- Lâche les requêtes ensemble, chacune au nom de son compte (« compte|requête ») ; rend « résultat=nombre », ou l'erreur.
create function essai_refus.rafale(p_requetes text[]) returns text language plpgsql as $$
declare
  i integer;
  v text[] := '{}';
  t text;
begin
  perform pg_advisory_lock(2542);
  for i in 1..cardinality(p_requetes) loop
    perform extensions.dblink_connect('r' || i, essai_refus.adresse());
    perform extensions.dblink_send_query('r' || i, format('select essai_refus.lancer(%L, %L)',
      split_part(p_requetes[i], '|', 1), substr(p_requetes[i], position('|' in p_requetes[i]) + 1)));
  end loop;
  for i in 1..200 loop
    exit when (select count(*) from pg_locks l where l.locktype = 'advisory' and l.objid = 2542 and not l.granted) >= cardinality(p_requetes);
    perform pg_sleep(0.02);
  end loop;
  perform pg_advisory_unlock(2542);
  for i in 1..cardinality(p_requetes) loop
    begin
      select r.x into t from extensions.dblink_get_result('r' || i) as r(x text);
    exception when others then
      t := 'ERREUR-' || sqlstate;
    end;
    v := array_append(v, coalesce(t, 'rien'));
    perform extensions.dblink_disconnect('r' || i);
  end loop;
  return (select string_agg(c || '=' || n, ' ' order by c) from (select c, count(*) n from unnest(v) c group by c) g);
end $$;
create function essai_refus.lancer(p_compte text, p_sql text) returns text language plpgsql volatile as $$
declare v text;
begin
  perform set_config('request.jwt.claims', json_build_object('sub', p_compte, 'role', 'authenticated')::text, true);
  perform pg_advisory_xact_lock_shared(2542);
  execute p_sql into v;
  return v;
end $$;
create function essai_refus.c(p text) returns text language sql immutable as $$ select '00000000-0000-4000-8000-0000000e30' || p $$;
create function essai_refus.inviter(p_campus text, p_role text, p_email text) returns uuid language plpgsql as $$
declare v uuid;
begin
  perform set_config('request.jwt.claims', json_build_object('sub', essai_refus.c('d1'), 'role', 'authenticated')::text, true);
  select i.invitation_id into v from public.invite_school_member('a3000000-0000-4000-8000-000000000001', p_campus::uuid,
    case when p_campus is null then 'etablissement' else 'site' end, p_role, p_email, 'appel', now(), 'Directrice') i;
  perform set_config('request.jwt.claims', '', true);
  return v;
end $$;
create function essai_refus.ouvrir(p_compte text, p_campus text, p_role text) returns uuid language sql as $$
  insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name)
  values (p_compte::uuid, 'a3000000-0000-4000-8000-000000000001', p_campus::uuid, p_role, '', case when p_campus is not null then '' end)
  returning id;
$$;

insert into auth.users (id, email, aud, role, email_confirmed_at) values
  (essai_refus.c('a1')::uuid, 'rose.concurrence@exemple.test', 'authenticated', 'authenticated', now()),
  (essai_refus.c('a2')::uuid, 'paul.concurrence@exemple.test', 'authenticated', 'authenticated', now()),
  (essai_refus.c('a3')::uuid, 'zoe.concurrence@exemple.test', 'authenticated', 'authenticated', now());
select public.register_account(essai_refus.c('d1')::uuid, 'Ada');
insert into prive.admins (id) values (essai_refus.c('d1')::uuid);
insert into public.institutions (id, name, kind) values
  ('a3000000-0000-4000-8000-000000000001', '[Exemple] Collège du Fleuve (concurrence)', 'privee');
insert into public.campuses (id, institution_id, slug, origin, label, publication) values
  ('b3000000-0000-4000-8000-000000000011', 'a3000000-0000-4000-8000-000000000001', 'essai-refus-centre', 'admin', 'Centre', 'brouillon'),
  ('b3000000-0000-4000-8000-000000000012', 'a3000000-0000-4000-8000-000000000001', 'essai-refus-annexe', 'admin', 'Annexe', 'brouillon');

-- Refuser et accepter la même invitation en même temps : un seul geste gagne, jamais les deux ----------------------------------

create table essai_refus.i as select essai_refus.inviter('b3000000-0000-4000-8000-000000000011', 'responsable', 'rose.concurrence@exemple.test') as id;
select ok(essai_refus.rafale((select array_agg(x order by random()) from (
    select format($q$%s|select public.decline_my_school_invitation(%L)::text$q$, essai_refus.c('a1'), id) x from essai_refus.i, generate_series(1, 5)
    union all
    select format($q$%s|select (select 'acceptee' from public.accept_my_school_invitation(%L))$q$, essai_refus.c('a1'), id)
    from essai_refus.i, generate_series(1, 5)) y))
  ~ '^(acceptee=5 ERREUR-PT409=5|ERREUR-PT409=5 acceptee=5|ERREUR-PT410=5 refusee=5|refusee=5 ERREUR-PT410=5)$',
  'Cinq refus et cinq acceptations mêlés : tous les refus, ou toutes les acceptations (rejouées) ; jamais un mélange');
select is((select (status = 'acceptee')::int + (select count(*)::int from public.school_memberships m where m.invitation_id = i.id)
           from prive.school_invitations i where i.id = (select id from essai_refus.i)) in (0, 2), true,
  'Acceptée : un mandat, un seul ; refusée : aucun');
select is((select count(*)::int from prive.journal_mandats j
           where j.invitation_id = (select id from essai_refus.i) and j.action in ('invitation_refusee', 'invitation_acceptee')), 1,
  'Le journal garde une seule décision');

-- Dix « Quitter cette école » à la fois (double appui, plusieurs onglets) : un seul départ --------------------------------------

select essai_refus.ouvrir(essai_refus.c('a2'), 'b3000000-0000-4000-8000-000000000011', 'responsable');
select essai_refus.ouvrir(essai_refus.c('a2'), 'b3000000-0000-4000-8000-000000000012', 'tient_la_page');
select is(essai_refus.rafale((select array_agg(format($q$%s|select (select memberships_closed || ':' || already_left from public.leave_school('a3000000-0000-4000-8000-000000000001'))$q$,
                                                       essai_refus.c('a2'))) from generate_series(1, 10))),
  '0:true=9 2:false=1', 'Dix départs simultanés : un seul ferme les deux accès, les autres rendent le même départ');
select is((select count(*)::int from prive.journal_mandats where account_id = essai_refus.c('a2')::uuid and action = 'mandat_quitte'), 2,
  'Deux départs au journal, pas vingt');

-- Les deux derniers responsables partent ensemble : l'école est signalée une fois, jamais oubliée --------------------------------

select essai_refus.ouvrir(essai_refus.c('a2'), null, 'responsable');
select essai_refus.ouvrir(essai_refus.c('a3'), 'b3000000-0000-4000-8000-000000000012', 'responsable');
-- Rose (responsable si elle a accepté plus haut) s'en va d'abord, hors de la rafale : Paul et Zoé restent, rien n'est signalé.
-- Un signalement laissé par le départ de Paul plus haut a été clos par sa nouvelle ouverture de responsable.
select essai_refus.lancer(essai_refus.c('a1'), $q$select coalesce((select 'parti' from public.leave_school('a3000000-0000-4000-8000-000000000001')), 'rien')$q$)
where exists (select 1 from public.school_memberships where account_id = essai_refus.c('a1')::uuid and status = 'actif');
select is(essai_refus.rafale(array[
    format($q$%s|select (select takeover::text from public.leave_school('a3000000-0000-4000-8000-000000000001'))$q$, essai_refus.c('a2')),
    format($q$%s|select (select takeover::text from public.leave_school('a3000000-0000-4000-8000-000000000001'))$q$, essai_refus.c('a3'))]),
  'false=1 true=1', 'Deux responsables partent ensemble : le second voit qu''il était le dernier');
select is((select count(*)::int from prive.school_takeovers where institution_id = 'a3000000-0000-4000-8000-000000000001' and resolved_at is null), 1,
  'Un seul signalement ouvert');
select is((select count(*)::int from public.school_memberships where institution_id = 'a3000000-0000-4000-8000-000000000001' and status <> 'retire'), 0,
  'Plus aucun accès ouvert');

select pg_sleep(1);
select is((select d.deadlocks from pg_stat_database d where d.datname = current_database()), (select n from essai_refus.interblocages),
  'Aucun interblocage');

select * from finish();
select essai_refus.vider();
select not dblink as a_retirer from essai_refus.avant \gset
drop schema essai_refus cascade;
\if :a_retirer
drop extension dblink;
\endif
