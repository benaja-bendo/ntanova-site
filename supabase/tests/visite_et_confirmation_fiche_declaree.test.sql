-- 20261214110000 : la fiche déclarée par l'école se passe du relais (décision du fondateur, 11/12/2026). Elle ne manque plus
-- de « visite sur place » et peut être confirmée par la direction sans relevé ; les autres fiches gardent leurs règles.
begin;
create extension if not exists pgtap with schema extensions;
select plan(16);

select public.register_relay('00000000-0000-4000-8000-0000000000f1', 'google-vc-admin', '[Admin]');
select public.register_relay('00000000-0000-4000-8000-0000000000f2', 'google-vc-relais', '[Relais]');
insert into prive.admins(id) values ('00000000-0000-4000-8000-0000000000f1');
create temporary table resultat (nom text, id uuid);
grant all on resultat to authenticated, anon;
create function pg_temp.entree(p_name text) returns jsonb language sql as $$
select jsonb_build_object('name', p_name, 'campuses', jsonb_build_array(jsonb_build_object('division', null, 'cycles', jsonb_build_array('superieur'))));
$$;

-- Trois fiches ajoutées par NTanova : l'une sera déclarée par l'école, l'autre reste ajoutée, la troisième sera relevée.
set local role authenticated;
select set_config('request.jwt.claims', '{"sub":"00000000-0000-4000-8000-0000000000f1","role":"authenticated"}', true);
insert into resultat select '[Déclarée]', (public.create_catalog_entry(pg_temp.entree('[Déclarée par l’école]'), 'admin')->'campus_ids'->>0)::uuid;
insert into resultat select '[Ajoutée]', (public.create_catalog_entry(pg_temp.entree('[Ajoutée par NTanova]'), 'admin')->'campus_ids'->>0)::uuid;
insert into resultat select '[Relevée]', (public.create_catalog_entry(pg_temp.entree('[Relevée par un relais]'), 'admin')->'campus_ids'->>0)::uuid;
reset role;

-- Avant la déclaration, les trois ont le manque « visite » : ni passage, ni confirmation.
set local role authenticated;
select set_config('request.jwt.claims', '{"sub":"00000000-0000-4000-8000-0000000000f1","role":"authenticated"}', true);
select ok(exists (select 1 from public.campus_gaps((select id from resultat where nom = '[Déclarée]')) where topic = 'visite'),
  'Avant la déclaration, la fiche ajoutée par NTanova manque de visite sur place');
select lives_ok($$select public.record_school_declaration((select id from resultat where nom = '[Déclarée]'), current_date, true)$$,
  'L’administration note la déclaration de l’école');

-- 1. Le manque « visite ».
select ok(not exists (select 1 from public.campus_gaps((select id from resultat where nom = '[Déclarée]')) where topic = 'visite'),
  'Déclarée par l’école : la visite sur place ne manque plus');
select ok(exists (select 1 from public.campus_gaps((select id from resultat where nom = '[Ajoutée]')) where topic = 'visite'),
  'Ajoutée par NTanova : la visite sur place manque toujours');
select ok(exists (select 1 from public.campus_gaps((select id from resultat where nom = '[Déclarée]')) where topic = 'logo'),
  'Les autres manques de la fiche déclarée restent (le logo)');

-- 2. La confirmation par la direction.
select throws_ok($$select public.record_verification((select id from resultat where nom = '[Ajoutée]'), current_date, 'directeur', 'fondateur', null)$$,
  '22023', null, 'Ni relevée ni déclarée : le badge reste refusé');
select throws_ok($$select public.record_verification((select id from resultat where nom = '[Déclarée]'), null, 'directeur', 'fondateur', null)$$,
  '22023', null, 'Déclarée : la date de l’accord reste obligatoire');
select throws_ok($$select public.record_verification((select id from resultat where nom = '[Déclarée]'), current_date + 2, 'directeur', 'fondateur', null)$$,
  '22023', null, 'Déclarée : l’accord ne se date pas dans le futur');
select lives_ok($$select public.record_verification((select id from resultat where nom = '[Déclarée]'), current_date - 1, 'directeur', 'fondateur', 'Accord de la direction, noté sans relevé')$$,
  'Déclarée par l’école : l’accord daté suffit, sans relevé accepté');

set local role authenticated;
select set_config('request.jwt.claims', '{"sub":"00000000-0000-4000-8000-0000000000f2","role":"authenticated"}', true);
select throws_ok($$select public.record_verification((select id from resultat where nom = '[Déclarée]'), current_date, 'directeur', 'fondateur', null)$$,
  '42501', null, 'Un relais ne confirme pas au nom d’une direction');
reset role;

select is((select verification_state::text from public.campuses where id = (select id from resultat where nom = '[Déclarée]')), 'verifiee',
  'La fiche déclarée est confirmée');
select is((select verified_on from public.campuses where id = (select id from resultat where nom = '[Déclarée]')), current_date - 1,
  'Le jour de l’accord est celui qui a été donné');
select ok((select surveyed_at is null from public.campuses where id = (select id from resultat where nom = '[Déclarée]')),
  'Aucun passage sur place n’est inventé par la confirmation');
select is((select count(*)::int from prive.verification_agreements where campus_id = (select id from resultat where nom = '[Déclarée]')), 1,
  'L’accord est tracé en privé, avec son canal');
select isnt((select verification_state::text from public.campuses where id = (select id from resultat where nom = '[Ajoutée]')), 'verifiee',
  'La fiche refusée n’a reçu aucun badge');

-- Une fiche relevée par un relais garde sa voie d'avant : relevé accepté, puis accord daté. Les identités de l'appel sont
-- vidées d'abord : sinon la base prend l'insertion pour un appel de l'API et remet le relevé « à valider ».
select set_config('request.jwt.claims', '{}', true);
insert into public.field_submissions(id, relay_id, taken_at, sign_name, status, campus_id)
values ('f0000000-0000-4000-8000-0000000000f1', '00000000-0000-4000-8000-0000000000f2', now(), '[Relevée par un relais]', 'accepte',
        (select id from resultat where nom = '[Relevée]'));
set local role authenticated;
select set_config('request.jwt.claims', '{"sub":"00000000-0000-4000-8000-0000000000f1","role":"authenticated"}', true);
select lives_ok($$select public.record_verification((select id from resultat where nom = '[Relevée]'), current_date, 'directeur', 'whatsapp', null)$$,
  'Une fiche relevée par un relais se confirme toujours, comme avant');
reset role;

select * from finish();
rollback;
