-- 20261202100000 : les propositions de page, gestes SIMULTANÉS (lot 2 SaaS, ticket 258). De vraies connexions (dblink),
-- lâchées ensemble : une transaction unique ne prouverait rien de la concurrence. Ce test écrit donc pour de bon dans la
-- base locale, sur des établissements fictifs, et retire lui-même ce qu'il a écrit, au début et à la fin (les gardes de
-- l'historique ne le permettent qu'à la maintenance qui le demande). Jamais sur une base en ligne.
\set ON_ERROR_STOP on
create extension if not exists pgtap with schema extensions;
select plan(12);

drop schema if exists essai_propositions cascade;
create schema essai_propositions;
create table essai_propositions.avant as
  select exists (select 1 from pg_extension where extname = 'dblink') as dblink;
create extension if not exists dblink with schema extensions;
create table essai_propositions.interblocages as select deadlocks as n from pg_stat_database where datname = current_database();

-- Ce qui est à ce test : deux établissements, quatorze sites, deux comptes (uuid en …0a…).
create function essai_propositions.vider() returns void language plpgsql as $$
begin
  set local ntanova.effacer_historique_des_propositions = 'oui';
  set local ntanova.effacer_historique_des_mandats = 'oui';
  delete from prive.journal_propositions where institution_id::text like 'aa000000-%';
  delete from prive.page_proposals where institution_id::text like 'aa000000-%';
  delete from prive.journal_mandats where institution_id::text like 'aa000000-%' or account_id::text like '00000000-0000-4000-8000-0000000000a%';
  delete from public.school_memberships where account_id::text like '00000000-0000-4000-8000-0000000000a%';
  delete from prive.school_profile_history where campus_id::text like 'ba000000-%';
  delete from prive.erasures where campus_id::text like 'ba000000-%';
  delete from public.campuses where id::text like 'ba000000-%';
  delete from public.institutions where id::text like 'aa000000-%';
  delete from prive.admins where id = '00000000-0000-4000-8000-0000000000ad';
  delete from public.profiles where id::text like '00000000-0000-4000-8000-0000000000a%';
end $$;
select essai_propositions.vider();

create function essai_propositions.adresse() returns text language sql as $$
  select case when (select rolsuper from pg_roles where rolname = current_user)
    then format('host=%s port=%s dbname=%s user=%s', split_part(current_setting('unix_socket_directories'), ',', 1), current_setting('port'), current_database(), current_user)
    else format('host=%s port=%s dbname=%s user=postgres password=postgres', host(inet_server_addr()), inet_server_port(), current_database()) end $$;
-- Lâche toutes les requêtes ensemble ; rend « résultat=nombre », ou l'erreur. Chaque requête : « compte;sql ».
create function essai_propositions.rafale(p_requetes text[]) returns text language plpgsql as $$
declare
  i integer;
  v text[] := '{}';
  t text;
begin
  perform pg_advisory_lock(2581);
  for i in 1..cardinality(p_requetes) loop
    perform extensions.dblink_connect('p' || i, essai_propositions.adresse());
    perform extensions.dblink_send_query('p' || i, format('select essai_propositions.lancer(%L)', p_requetes[i]));
  end loop;
  for i in 1..200 loop
    exit when (select count(*) from pg_locks l where l.locktype = 'advisory' and l.objid = 2581 and not l.granted) >= cardinality(p_requetes);
    perform pg_sleep(0.02);
  end loop;
  perform pg_advisory_unlock(2581);
  for i in 1..cardinality(p_requetes) loop
    begin
      select r.x into t from extensions.dblink_get_result('p' || i) as r(x text);
    exception when others then
      t := 'ERREUR-' || sqlstate;
    end;
    v := array_append(v, coalesce(t, 'rien'));
    perform extensions.dblink_disconnect('p' || i);
  end loop;
  return (select string_agg(c || '=' || n, ' ' order by c collate "C") from (select c, count(*) n from unnest(v) c group by c) g);
end $$;
-- Chaque session agit pour le compte nommé avant le point-virgule, comme une requête de l'API.
create function essai_propositions.lancer(p_requete text) returns text language plpgsql volatile as $$
declare v text;
begin
  perform set_config('request.jwt.claims',
    json_build_object('sub', split_part(p_requete, ';', 1), 'role', 'authenticated')::text, true);
  perform pg_advisory_xact_lock_shared(2581);
  execute substr(p_requete, strpos(p_requete, ';') + 1) into v;
  return v;
end $$;
create function essai_propositions.site(g int) returns uuid language sql immutable as $$
  select ('ba000000-0000-4000-8000-0000000000' || lpad(g::text, 2, '0'))::uuid $$;
-- Pour imposer un ordre, sans dormir au hasard : une session dblink ouverte dans une transaction, au nom d'un compte ;
-- rend son pid. `bloque_par` attend que `p_attend` soit bloquée par `p_bloqueur` (pg_blocking_pids), 20 s au plus.
create function essai_propositions.ouvrir(p_nom text, p_compte text) returns int language plpgsql as $$
declare v int;
begin
  perform extensions.dblink_connect(p_nom, essai_propositions.adresse());
  perform extensions.dblink_exec(p_nom, 'begin isolation level read committed');
  perform extensions.dblink_exec(p_nom, format('set local request.jwt.claims = %L',
    json_build_object('sub', p_compte, 'role', 'authenticated')::text));
  select r.pid into v from extensions.dblink(p_nom, 'select pg_backend_pid()') as r(pid int);
  return v;
end $$;
create function essai_propositions.bloque_par(p_attend int, p_bloqueur int) returns boolean language plpgsql as $$
declare i integer;
begin
  for i in 1..2000 loop
    if p_bloqueur = any (pg_blocking_pids(p_attend)) then return true; end if;
    perform pg_sleep(0.01);
  end loop;
  return false;
end $$;
-- Le résultat d'une requête lancée par dblink_send_query, ou « ERREUR-code ».
create function essai_propositions.recevoir(p_nom text) returns text language plpgsql as $$
declare t text;
begin
  begin
    select r.x into t from extensions.dblink_get_result(p_nom) as r(x text);
  exception when others then
    t := 'ERREUR-' || sqlstate;
  end;
  perform 1 from extensions.dblink_get_result(p_nom, false) as r(x text);
  return coalesce(t, 'rien');
end $$;
-- Un nouveau mandat d'établissement pour Rose (un mandat retiré ne se rouvre pas).
create function essai_propositions.nouveau_mandat() returns uuid language sql as $$
  insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name)
  values ('00000000-0000-4000-8000-0000000000a1', 'aa000000-0000-4000-8000-000000000001', null, 'responsable', '', null)
  returning id $$;
create table essai_propositions.ordre (cas text primary key, resultat text);
-- Un envoi, tel que l'écran le fait (la version de départ lue juste avant).
create function essai_propositions.envoi(p_id uuid, p_site uuid, p_shift text) returns text language sql as $$
  select format($q$select status || '-' || replayed from public.submit_page_proposal(%L, %L, 'horaires', %L, %L)$q$,
                p_id, p_site, '{"shifts": [], "source": null, "declared_on": null}', jsonb_build_object('shifts', jsonb_build_array(p_shift)));
$$;

select public.register_account('00000000-0000-4000-8000-0000000000ad', 'Ada');
insert into prive.admins (id) values ('00000000-0000-4000-8000-0000000000ad');
select public.register_account('00000000-0000-4000-8000-0000000000a1', 'Rose');
insert into public.institutions (id, name, kind) values
  ('aa000000-0000-4000-8000-000000000001', '[Exemple] Complexe scolaire Les Manguiers (propositions)', 'privee'),
  ('aa000000-0000-4000-8000-000000000002', '[Exemple] Groupe scolaire du Fleuve (propositions)', 'privee');
insert into public.campuses (id, institution_id, slug, origin, label, publication)
select essai_propositions.site(g),
       case when g = 99 then 'aa000000-0000-4000-8000-000000000002' else 'aa000000-0000-4000-8000-000000000001' end::uuid,
       'essai-propositions-' || g, 'admin', 'Site ' || g, 'brouillon'
from (select generate_series(1, 13) g union all select 99) s;
insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name)
values ('00000000-0000-4000-8000-0000000000a1', 'aa000000-0000-4000-8000-000000000001', null, 'responsable', '', null);

-- Dix envois simultanés du même identifiant (un double appui, une réponse perdue puis rejouée) : une seule proposition ----------

select is(essai_propositions.rafale((select array_agg('00000000-0000-4000-8000-0000000000a1;' ||
    essai_propositions.envoi('ca000000-0000-4000-8000-000000000001', essai_propositions.site(1), 'matin')) from generate_series(1, 10))),
  'envoyee-false=1 envoyee-true=9', 'Dix envois du même identifiant : un seul écrit, neuf rejoués');
select is((select count(*)::int from prive.page_proposals where campus_id = essai_propositions.site(1)), 1, 'Une seule proposition');
select is((select count(*)::int from prive.journal_propositions where campus_id = essai_propositions.site(1)), 1, 'Un seul envoi au journal');

-- Dix envois différents pour la même rubrique du même site : un seul attend la relecture ---------------------------------------

select is(essai_propositions.rafale((select array_agg('00000000-0000-4000-8000-0000000000a1;' ||
    essai_propositions.envoi(gen_random_uuid(), essai_propositions.site(2), 'soir')) from generate_series(1, 10))),
  'ERREUR-23505=9 envoyee-false=1', 'Dix envois différents pour la même rubrique : un seul passe, les autres le disent');

-- Envoyer pendant qu'on rattache le site ailleurs : chaque envoi passe avant (et repasse par une vérification) ou voit le site parti

select is(essai_propositions.rafale((select array_agg(x order by random()) from (
    select '00000000-0000-4000-8000-0000000000a1;' || essai_propositions.envoi(gen_random_uuid(), essai_propositions.site(g), 'journee') x
    from generate_series(3, 8) g
    union all
    select format($q$00000000-0000-4000-8000-0000000000ad;select (public.attach_campus_to_institution(%L, 'aa000000-0000-4000-8000-000000000002') ->> 'institution' is not null)::text || '-rattache'$q$,
                  essai_propositions.site(g)) from generate_series(3, 8) g) y))
  ~ '^(ERREUR-42501=[0-9]+ )?(envoyee-false=[0-9]+ )?true-rattache=6$', true,
  'Six envois et six rattachements mêlés : chaque rattachement passe, chaque envoi passe ou voit le site parti');
select is((select count(*)::int from prive.page_proposals p where p.campus_id in (select essai_propositions.site(g) from generate_series(3, 8) g)
             and p.status <> 'a_reverifier'), 0,
  'Aucune proposition écrite avant un rattachement n''échappe à la vérification');

-- Envoyer pendant qu'on retire le mandat : pas d'interblocage, et après le retrait rien ne part --------------------------------

select is(essai_propositions.rafale((select array_agg(x order by random()) from (
    select '00000000-0000-4000-8000-0000000000a1;' || essai_propositions.envoi(gen_random_uuid(), essai_propositions.site(g), 'apres_midi') x
    from generate_series(9, 11) g
    union all
    select format($q$00000000-0000-4000-8000-0000000000ad;select public.revoke_school_membership(%L, 'départ')::text$q$, m.id)
    from public.school_memberships m where m.account_id = '00000000-0000-4000-8000-0000000000a1' and m.status = 'actif') y))
  ~ '^(ERREUR-42501=[0-9]+ )?(envoyee-false=[0-9]+ )?retire=1$', true,
  'Trois envois et un retrait mêlés : le retrait passe, chaque envoi passe ou est refusé');
-- L'ordre, imposé. Comparer `submitted_at` à `revoked_at` ne prouve rien : les deux valent `now()`, l'heure de DÉBUT de
-- chaque transaction, pas celle de son commit (un envoi commencé après le retrait peut passer avant lui, et c'est juste).

-- (a) L'envoi tient déjà le mandat (`for share`), puis le retrait arrive : il attend la fin de l'envoi, qui est écrit.
select essai_propositions.nouveau_mandat() as mandat_a \gset
select essai_propositions.ouvrir('r', '00000000-0000-4000-8000-0000000000ad') as pid_r \gset
select essai_propositions.ouvrir('e', '00000000-0000-4000-8000-0000000000a1') as pid_e \gset
insert into essai_propositions.ordre select 'a-envoi', r.x from extensions.dblink('e',
  essai_propositions.envoi(gen_random_uuid(), essai_propositions.site(12), 'matin')) as r(x text);
select extensions.dblink_send_query('r', format($q$select public.revoke_school_membership(%L, 'départ')::text$q$, :'mandat_a'));
insert into essai_propositions.ordre values ('a-attente', essai_propositions.bloque_par(:pid_r, :pid_e)::text);
select extensions.dblink_exec('e', 'commit');
insert into essai_propositions.ordre values ('a-retrait', essai_propositions.recevoir('r'));
select extensions.dblink_exec('r', 'commit');
select extensions.dblink_disconnect('r'), extensions.dblink_disconnect('e');
select is((select string_agg(cas || '=' || resultat, ' ' order by cas) from essai_propositions.ordre where cas like 'a-%')
            || ' propositions=' || (select count(*) from prive.page_proposals where campus_id = essai_propositions.site(12)),
  'a-attente=true a-envoi=envoyee-false a-retrait=retire propositions=1',
  'Envoi parti avant le retrait : le retrait l''attend, puis passe ; la proposition est écrite');

-- (b) Le retrait a pris le mandat (non commité), puis l'envoi arrive : il attend, relit le mandat retiré et est refusé.
select essai_propositions.nouveau_mandat() as mandat_b \gset
select essai_propositions.ouvrir('r', '00000000-0000-4000-8000-0000000000ad') as pid_r \gset
insert into essai_propositions.ordre select 'b-retrait', r.x from extensions.dblink('r',
  format($q$select public.revoke_school_membership(%L, 'départ')::text$q$, :'mandat_b')) as r(x text);
select essai_propositions.ouvrir('e', '00000000-0000-4000-8000-0000000000a1') as pid_e \gset
select extensions.dblink_send_query('e', essai_propositions.envoi(gen_random_uuid(), essai_propositions.site(13), 'matin'));
insert into essai_propositions.ordre values ('b-attente', essai_propositions.bloque_par(:pid_e, :pid_r)::text);
select extensions.dblink_exec('r', 'commit');
insert into essai_propositions.ordre values ('b-envoi', essai_propositions.recevoir('e'));
select extensions.dblink_disconnect('r'), extensions.dblink_disconnect('e');
select is((select string_agg(cas || '=' || resultat, ' ' order by cas) from essai_propositions.ordre where cas like 'b-%')
            || ' propositions=' || (select count(*) from prive.page_proposals where campus_id = essai_propositions.site(13)),
  'b-attente=true b-envoi=ERREUR-42501 b-retrait=retire propositions=0',
  'Retrait pris avant l''envoi : l''envoi l''attend puis est refusé, rien n''est écrit');

-- (c) Le retrait est commité avant que l'envoi commence.
select is(essai_propositions.rafale(array['00000000-0000-4000-8000-0000000000a1;' ||
    essai_propositions.envoi(gen_random_uuid(), essai_propositions.site(13), 'soir')]),
  'ERREUR-42501=1', 'Retrait déjà effectif : l''envoi est refusé');
select is((select count(*)::int from prive.page_proposals where campus_id = essai_propositions.site(13)), 0,
  'Aucune proposition écrite quand le retrait est déjà effectif');

select pg_sleep(1);
select is((select d.deadlocks from pg_stat_database d where d.datname = current_database()), (select n from essai_propositions.interblocages),
  'Aucun interblocage');

select * from finish();
select essai_propositions.vider();
select not dblink as a_retirer from essai_propositions.avant \gset
drop schema essai_propositions cascade;
\if :a_retirer
drop extension dblink;
\endif
