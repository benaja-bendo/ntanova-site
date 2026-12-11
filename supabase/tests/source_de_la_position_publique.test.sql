-- 20261214120000 : la fiche publique dit d'où vient la position (décision du fondateur, 11/12/2026, piste B). La vue publique
-- porte `position_source` ; une fiche non publiée n'y est pas, et la colonne de la table reste fermée au public.
begin;
create extension if not exists pgtap with schema extensions;
select plan(11);

select public.register_relay('00000000-0000-4000-8000-0000000000e1', 'google-source-admin', '[Admin]');
insert into prive.admins(id) values ('00000000-0000-4000-8000-0000000000e1');
insert into public.institutions(id, name, kind) values
  ('71000000-0000-4000-8000-000000000001', '[Source carte]', 'privee'),
  ('71000000-0000-4000-8000-000000000002', '[Source école]', 'privee'),
  ('71000000-0000-4000-8000-000000000003', '[Source jamais dite]', 'privee'),
  ('71000000-0000-4000-8000-000000000004', '[Source carte, non publiée]', 'privee');
insert into public.campuses(id, institution_id, slug, division_id, origin, publication)
select ('72000000-0000-4000-8000-00000000000' || n)::uuid, ('71000000-0000-4000-8000-00000000000' || n)::uuid, 'source-position-' || n,
       (select id from public.geo_divisions where level = 3 order by path limit 1), 'admin', 'brouillon'
from generate_series(1, 4) n;

-- « Situer », comme le fait l'administration : trois sources, dont aucune.
set local role authenticated;
select set_config('request.jwt.claims', '{"sub":"00000000-0000-4000-8000-0000000000e1","role":"authenticated"}', true);
select lives_ok($$select public.locate_campus('72000000-0000-4000-8000-000000000001', -4.25931, 15.25898, (select id from public.geo_divisions where level = 3 order by path limit 1), 'carte_en_ligne')$$,
  'Située d’après une carte en ligne');
select lives_ok($$select public.locate_campus('72000000-0000-4000-8000-000000000002', -4.2634, 15.2429, (select id from public.geo_divisions where level = 3 order by path limit 1), 'ecole')$$,
  'Située d’après l’école');
select lives_ok($$select public.locate_campus('72000000-0000-4000-8000-000000000003', -4.2701, 15.2501, (select id from public.geo_divisions where level = 3 order by path limit 1), null)$$,
  'Située sans dire d’où vient la position');
select lives_ok($$select public.locate_campus('72000000-0000-4000-8000-000000000004', -4.2801, 15.2601, (select id from public.geo_divisions where level = 3 order by path limit 1), 'carte_en_ligne')$$,
  'Une quatrième, qui ne sera pas publiée');
reset role;

-- Trois sont publiées ; la quatrième reste « prête ».
update public.campuses set publication = 'publiee'
where id in ('72000000-0000-4000-8000-000000000001', '72000000-0000-4000-8000-000000000002', '72000000-0000-4000-8000-000000000003');

set local role anon;
select is((select position_source from public.public_campuses where id = '72000000-0000-4000-8000-000000000001'), 'carte_en_ligne',
  'Le public lit la source « carte en ligne » d’une fiche publiée');
select is((select position_source from public.public_campuses where id = '72000000-0000-4000-8000-000000000002'), 'ecole',
  'Le public lit la source « école »');
select is((select position_source from public.public_campuses where id = '72000000-0000-4000-8000-000000000003'), null,
  'Une position sans source dite reste sans source : la vue n’en invente pas');
select ok((select located_at is not null from public.public_campuses where id = '72000000-0000-4000-8000-000000000001'),
  'La date où l’école a été située accompagne la source');
select is((select count(*)::int from public.public_campuses where id = '72000000-0000-4000-8000-000000000004'), 0,
  'Une fiche non publiée n’est pas dans la vue, source comprise');
select is(has_column_privilege('anon', 'public.public_campuses', 'position_source', 'select'), true,
  'La colonne de la vue est lisible par le public');
select throws_ok($$select position_source from public.campuses$$, '42501', null,
  'La table reste fermée au public : la source ne se lit que par la vue');
reset role;

select * from finish();
rollback;
