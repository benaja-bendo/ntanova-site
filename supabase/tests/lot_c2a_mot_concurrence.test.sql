-- 20261207100000 : le mot de la direction proposé par l'école, gestes SIMULTANÉS (lot C2-a, ticket 288). De vraies
-- connexions (dblink), lâchées ensemble : une transaction unique ne prouverait rien de la concurrence. Ce test écrit donc
-- pour de bon dans la base locale, sur des établissements fictifs, et retire lui-même ce qu'il a écrit, au début et à la
-- fin (les gardes de l'historique ne le permettent qu'à la maintenance qui le demande). Jamais sur une base en ligne.
\set ON_ERROR_STOP on
create extension if not exists pgtap with schema extensions;
select plan(7);

drop schema if exists essai_mot cascade;
create schema essai_mot;
create table essai_mot.avant as
  select exists (select 1 from pg_extension where extname = 'dblink') as dblink;
create extension if not exists dblink with schema extensions;
create table essai_mot.interblocages as select deadlocks as n from pg_stat_database where datname = current_database();

-- Ce qui est à ce test : huit établissements de deux sites, trois comptes (uuid en …e4…).
create function essai_mot.vider() returns void language plpgsql as $$
begin
  set local ntanova.effacer_historique_des_propositions = 'oui';
  set local ntanova.effacer_historique_des_mandats = 'oui';
  delete from prive.page_proposal_messages where proposal_id in (select id from prive.page_proposals where institution_id::text like 'ae400000-%');
  delete from prive.journal_propositions where institution_id::text like 'ae400000-%';
  delete from prive.page_proposals where institution_id::text like 'ae400000-%';
  delete from prive.journal_mandats where institution_id::text like 'ae400000-%' or account_id::text like '00000000-0000-4000-8000-000000000e4%';
  delete from public.school_memberships where account_id::text like '00000000-0000-4000-8000-000000000e4%';
  delete from prive.campus_statement_agreements where campus_id::text like 'be400000-%';
  delete from public.institution_statements where institution_id::text like 'ae400000-%';
  delete from prive.erasures where campus_id::text like 'be400000-%';
  delete from public.campuses where id::text like 'be400000-%';
  delete from public.institutions where id::text like 'ae400000-%';
  delete from prive.admins where id = '00000000-0000-4000-8000-000000000e4d';
  delete from public.profiles where id::text like '00000000-0000-4000-8000-000000000e4%';
end $$;
select essai_mot.vider();

create function essai_mot.adresse() returns text language sql as $$
  select case when (select rolsuper from pg_roles where rolname = current_user)
    then format('host=%s port=%s dbname=%s user=%s', split_part(current_setting('unix_socket_directories'), ',', 1), current_setting('port'), current_database(), current_user)
    else format('host=%s port=%s dbname=%s user=postgres password=postgres', host(inet_server_addr()), inet_server_port(), current_database()) end $$;
-- Lâche toutes les requêtes ensemble ; rend « résultat=nombre », ou l'erreur. Chaque requête : « compte;sql ».
create function essai_mot.rafale(p_requetes text[]) returns text language plpgsql as $$
declare
  i integer;
  v text[] := '{}';
  t text;
begin
  perform pg_advisory_lock(2583);
  for i in 1..cardinality(p_requetes) loop
    perform extensions.dblink_connect('q' || i, essai_mot.adresse());
    perform extensions.dblink_send_query('q' || i, format('select essai_mot.lancer(%L)', p_requetes[i]));
  end loop;
  for i in 1..200 loop
    exit when (select count(*) from pg_locks l where l.locktype = 'advisory' and l.objid = 2583 and not l.granted) >= cardinality(p_requetes);
    perform pg_sleep(0.02);
  end loop;
  perform pg_advisory_unlock(2583);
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
create function essai_mot.lancer(p_requete text) returns text language plpgsql volatile as $$
declare v text;
begin
  perform set_config('request.jwt.claims',
    json_build_object('sub', split_part(p_requete, ';', 1), 'role', 'authenticated')::text, true);
  perform pg_advisory_xact_lock_shared(2583);
  execute substr(p_requete, strpos(p_requete, ';') + 1) into v;
  return v;
end $$;
create function essai_mot.etab(g int) returns uuid language sql immutable as $$
  select ('ae400000-0000-4000-8000-0000000000' || lpad(g::text, 2, '0'))::uuid $$;
-- Le site « principal » (g) et le second (g + 10) de l'établissement g.
create function essai_mot.site(g int) returns uuid language sql immutable as $$
  select ('be400000-0000-4000-8000-0000000000' || lpad(g::text, 2, '0'))::uuid $$;
create function essai_mot.prop(g int) returns uuid language sql immutable as $$
  select ('ce400000-0000-4000-8000-0000000000' || lpad(g::text, 2, '0'))::uuid $$;
-- Un envoi, tel que l'écran le fait : la version de départ lue juste avant (un établissement sans mot).
create function essai_mot.envoi(p_id uuid, p_site uuid, p_texte text) returns text language sql as $$
  select format($q$select status || '-' || replayed from public.submit_page_proposal(%L, %L, 'mot', '{"body": null, "stated_on": null}', %L)$q$,
                p_id, p_site, jsonb_build_object('body', p_texte));
$$;
create function essai_mot.accepter(p_id uuid) returns text language sql as $$
  select format($q$select status || '-' || replayed from public.decide_page_proposal(%L, 1, 'accepter', null)$q$, p_id);
$$;
create function essai_mot.saisir(p_site uuid) returns text language sql as $$
  select format($q$select 'saisi' from public.set_campus_statement(%L, 'Le mot recueilli par NTanova.', '2026-12-01', 'directeur', 'appel')$q$, p_site);
$$;

select public.register_account('00000000-0000-4000-8000-000000000e4d', 'Ada');
insert into prive.admins (id) values ('00000000-0000-4000-8000-000000000e4d');
select public.register_account('00000000-0000-4000-8000-000000000e41', 'Rose');
select public.register_account('00000000-0000-4000-8000-000000000e42', 'Paul');
insert into public.institutions (id, name, kind)
select essai_mot.etab(g), '[Exemple] École ' || g || ' (mot)', 'privee' from generate_series(1, 8) g;
insert into public.campuses (id, institution_id, slug, origin, label, publication)
select essai_mot.site(g + k), essai_mot.etab(g), 'essai-mot-' || (g + k), 'admin', 'Site ' || (g + k), 'brouillon'
from generate_series(1, 8) g, (values (0), (10)) v(k);
insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name)
select a::uuid, essai_mot.etab(g), null, 'responsable', '', null
from generate_series(1, 8) g, unnest(array['00000000-0000-4000-8000-000000000e41', '00000000-0000-4000-8000-000000000e42']) a;

-- Dix envois simultanés, d'identifiants différents, par deux personnes, depuis les deux sites : une seule proposition ---------

select is(essai_mot.rafale((select array_agg(
    case when i % 2 = 0 then '00000000-0000-4000-8000-000000000e41;' else '00000000-0000-4000-8000-000000000e42;' end ||
    essai_mot.envoi(('ce400000-0000-4000-8000-0000000001' || lpad(i::text, 2, '0'))::uuid,
                    essai_mot.site(1 + (i % 2) * 10), 'Le mot numéro ' || i)) from generate_series(1, 10) i)),
  'ERREUR-23505=9 envoyee-false=1', 'Dix envois simultanés depuis deux sites : une seule proposition du mot ouverte');
select is((select count(*)::int from prive.page_proposals where institution_id = essai_mot.etab(1)), 1,
  'Une seule ligne écrite pour l''établissement');

-- Accepter pendant que l'administration saisit le mot depuis l'autre site : jamais un mot perdu ni une révision fausse --------

select essai_mot.lancer('00000000-0000-4000-8000-000000000e41;' || essai_mot.envoi(essai_mot.prop(g), essai_mot.site(g), 'Le mot de l''école ' || g))
from generate_series(2, 8) g;
create table essai_mot.melee as select essai_mot.rafale((select array_agg(x order by random()) from (
    select '00000000-0000-4000-8000-000000000e4d;' || essai_mot.accepter(essai_mot.prop(g)) x from generate_series(2, 8) g
    union all
    select '00000000-0000-4000-8000-000000000e4d;' || essai_mot.saisir(essai_mot.site(g + 10)) from generate_series(2, 8) g) y)) as r;
select diag(r) from essai_mot.melee;
select is((select r from essai_mot.melee) ~ '^(ERREUR-PT409=[0-9]+ )?(acceptee-false=[0-9]+ )?saisi=7$', true,
  'Sept acceptations et sept saisies mêlées : chaque saisie passe, chaque acceptation passe ou voit le mot changé');
select is((select count(*)::int from generate_series(2, 8) g
           where (select a.proposal_id is null from prive.campus_statement_agreements a
                  where a.institution_id = essai_mot.etab(g) order by a.id desc limit 1)
                 is distinct from ((select s.body from public.institution_statements s where s.institution_id = essai_mot.etab(g))
                                   = 'Le mot recueilli par NTanova.')), 0,
  'Le mot en place est celui du dernier accord écrit (saisie ou acceptation)');
select is((select count(*)::int from prive.page_proposals p where p.institution_id in (select essai_mot.etab(g) from generate_series(2, 8) g)
             and (p.status = 'acceptee') <> exists (select 1 from prive.campus_statement_agreements a where a.proposal_id = p.id)), 0,
  'Un accord de l''espace école n''est écrit que par une acceptation qui a passé');
select is((select count(*)::int from generate_series(1, 8) g
           where (select (r.body, r.stated_on) from prive.revisions_mot r where r.institution_id = essai_mot.etab(g) order by r.ordre desc limit 1)
                 is distinct from (select (s.body, s.stated_on) from public.institution_statements s where s.institution_id = essai_mot.etab(g))), 0,
  'La dernière révision de chaque établissement est son mot réel');

select pg_sleep(1);
select is((select d.deadlocks from pg_stat_database d where d.datname = current_database()), (select n from essai_mot.interblocages),
  'Aucun interblocage');

select * from finish();
select essai_mot.vider();
select not dblink as a_retirer from essai_mot.avant \gset
drop schema essai_mot cascade;
\if :a_retirer
drop extension dblink;
\endif
