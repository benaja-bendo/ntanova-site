-- Ticket 291 (revue de la PR 293) : chaque lecture de l'espace école rend le libellé brut du site (`campus_label`), nul
-- quand il manque, à côté de `campus_name`, qui ne change pas (l'identifiant quand le libellé manque). Un vrai nom en
-- minuscules (« annexe ») reste un nom. Les droits ne changent pas : rien pour `anon`. Établissement fictif.

begin;
create extension if not exists pgtap with schema extensions;
select plan(16);

select public.register_account('00000000-0000-4000-8000-0000000009a1'::uuid, 'Rose');

insert into public.institutions (id, name, kind) values
  ('a9000000-0000-4000-8000-000000000001', '[Exemple] École des Libellés', 'privee');
insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
select v.id::uuid, 'a9000000-0000-4000-8000-000000000001', v.slug, d.id, 'admin', v.label, 'publiee'
from (values
  ('b9000000-0000-4000-8000-000000000011', 'essai-libelles-annexe', 'annexe'),
  ('b9000000-0000-4000-8000-000000000012', 'essai-libelles-sans-nom', null)
) v(id, slug, label)
cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;

insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name)
values ('00000000-0000-4000-8000-0000000009a1', 'a9000000-0000-4000-8000-000000000001', null, 'responsable', '', null),
       ('00000000-0000-4000-8000-0000000009a1', 'a9000000-0000-4000-8000-000000000001',
        'b9000000-0000-4000-8000-000000000012', 'tient_la_page', '', '');

set local role authenticated;
select set_config('request.jwt.claims',
  json_build_object('sub', '00000000-0000-4000-8000-0000000009a1', 'role', 'authenticated')::text, true);

-- Les sites proposables : le libellé brut, nul quand il manque ; le nom affiché d'avant ne change pas.
select results_eq(
  $$ select campus_label, campus_name from public.my_proposable_sites() order by campus_id $$,
  $$ values ('annexe'::text, 'annexe'::text), (null, 'essai-libelles-sans-nom') $$,
  'my_proposable_sites : « annexe » est un nom ; sans libellé, nul, et campus_name garde l''identifiant');

-- Les mandats : nul pour la portée établissement, nul pour un site sans libellé.
select results_eq(
  $$ select campus_label, campus_name from public.my_school_memberships() order by campus_id nulls first $$,
  $$ values (null::text, null::text), (null, 'essai-libelles-sans-nom') $$,
  'my_school_memberships : nul pour l''établissement et pour un site sans libellé ; campus_name inchangé');

-- La page d'un site (horaires et équipements).
select is((select campus_label from public.my_campus_page('b9000000-0000-4000-8000-000000000011', 'horaires')),
  'annexe', 'my_campus_page (horaires) : le libellé « annexe »');
select is((select campus_name from public.my_campus_page('b9000000-0000-4000-8000-000000000011', 'horaires')),
  'annexe', 'my_campus_page : campus_name inchangé');
select is((select campus_label from public.my_campus_page('b9000000-0000-4000-8000-000000000012', 'equipements')),
  null, 'my_campus_page (équipements) : nul sans libellé');
select is((select campus_name from public.my_campus_page('b9000000-0000-4000-8000-000000000012', 'equipements')),
  'essai-libelles-sans-nom', 'my_campus_page : campus_name garde l''identifiant sans libellé');

-- Le mot : le site et chaque site de la liste.
select is((select campus_label from public.my_institution_statement('b9000000-0000-4000-8000-000000000011')),
  'annexe', 'my_institution_statement : le libellé du site');
select is((select campus_name from public.my_institution_statement('b9000000-0000-4000-8000-000000000012')),
  'essai-libelles-sans-nom', 'my_institution_statement : campus_name inchangé sans libellé');
select results_eq(
  $$ select x->>'campus_label', x->>'campus_name'
     from public.my_institution_statement('b9000000-0000-4000-8000-000000000011') m, jsonb_array_elements(m.sites) x
     order by x->>'campus_id' $$,
  $$ values ('annexe'::text, 'annexe'::text), (null, 'essai-libelles-sans-nom') $$,
  'my_institution_statement : chaque site de la liste porte campus_label, et campus_name inchangé');
reset role;

-- Les invitations : la colonne existe, en fin de ligne (sans compte à adresse confirmée ici ; voir
-- `invitations_par_courrier.supabase.test.sql` pour leurs lectures).
select ok(pg_get_function_result('public.my_school_invitations()'::regprocedure) like '%campus_name text%campus_label text)',
  'my_school_invitations rend campus_label après les colonnes d''avant');
select ok(pg_get_function_result('public.preview_school_invitation(text)'::regprocedure) like '%campus_name text%campus_label text)',
  'preview_school_invitation rend campus_label après les colonnes d''avant');

-- Les droits n'ont pas changé : exécution pour authenticated, rien pour anon.
select ok(not has_function_privilege('anon', 'public.my_proposable_sites()', 'execute'), 'anon ne lit pas my_proposable_sites');
select ok(not has_function_privilege('anon', 'public.my_school_memberships()', 'execute'), 'anon ne lit pas my_school_memberships');
select ok(not has_function_privilege('anon', 'public.my_institution_statement(uuid)', 'execute'), 'anon ne lit pas my_institution_statement');
select ok(has_function_privilege('authenticated', 'public.my_campus_page(uuid, text)', 'execute'), 'authenticated lit my_campus_page');
select ok(
  (select bool_and(p.prosecdef and p.proconfig @> array['search_path=""'])
   from pg_proc p where p.oid in ('public.my_school_invitations()'::regprocedure, 'public.preview_school_invitation(text)'::regprocedure,
     'public.my_school_memberships()'::regprocedure, 'public.my_proposable_sites()'::regprocedure,
     'public.my_campus_page(uuid, text)'::regprocedure, 'public.my_institution_statement(uuid)'::regprocedure)),
  'les six lectures restent security definer, search_path vide');

select * from finish();
rollback;
