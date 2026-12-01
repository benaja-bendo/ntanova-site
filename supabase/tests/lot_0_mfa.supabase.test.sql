-- Lot 0, volet 3 (ticket 248) : `aal2` exigé par la base pour l'administration, quand l'exigence est active ; activation,
-- récupération et maintenance hors de l'API. Les jetons sont posés comme PostgREST et Storage les posent
-- (`request.jwt.claims` : `sub`, `aal`, `session_id`) ; sessions et facteurs sont ceux de Supabase Auth (`auth.*`).

begin;
create extension if not exists pgtap with schema extensions;
select plan(41);

-- Des comptes fictifs : Ada et Basile administrateurs, Odile compte ordinaire (relais en attente).
insert into auth.users (id, email, aud, role, raw_app_meta_data, raw_user_meta_data) values
  ('00000000-0000-4000-8000-0000000003a1', 'ada@recette.invalid', 'authenticated', 'authenticated', '{"provider":"email"}', '{}'),
  ('00000000-0000-4000-8000-0000000003b1', 'basile@recette.invalid', 'authenticated', 'authenticated', '{"provider":"email"}', '{}'),
  ('00000000-0000-4000-8000-0000000003c1', 'odile@recette.invalid', 'authenticated', 'authenticated', '{"provider":"email"}', '{}');
insert into prive.admins (id) values ('00000000-0000-4000-8000-0000000003a1'), ('00000000-0000-4000-8000-0000000003b1');
insert into auth.sessions (id, user_id, aal, created_at, updated_at) values
  ('5e550000-0000-4000-8000-0000000003a1', '00000000-0000-4000-8000-0000000003a1', 'aal2', now(), now()),
  ('5e550000-0000-4000-8000-0000000003b1', '00000000-0000-4000-8000-0000000003b1', 'aal2', now(), now()),
  ('5e550000-0000-4000-8000-0000000003c1', '00000000-0000-4000-8000-0000000003c1', 'aal2', now(), now());
insert into auth.mfa_factors (id, user_id, friendly_name, factor_type, status, created_at, updated_at, secret) values
  ('fac00000-0000-4000-8000-0000000003a1', '00000000-0000-4000-8000-0000000003a1', 'Téléphone', 'totp', 'verified', now(), now(), 'X'),
  ('fac00000-0000-4000-8000-0000000003a2', '00000000-0000-4000-8000-0000000003a1', 'Secours', 'totp', 'verified', now(), now(), 'X'),
  ('fac00000-0000-4000-8000-0000000003b1', '00000000-0000-4000-8000-0000000003b1', 'Téléphone', 'totp', 'verified', now(), now(), 'X'),
  ('fac00000-0000-4000-8000-0000000003c1', '00000000-0000-4000-8000-0000000003c1', 'Téléphone', 'totp', 'verified', now(), now(), 'X');
-- Une photo de relevé dans le stockage : l'administration seule la voit.
insert into storage.objects (bucket_id, name) values ('releves', '51000000-0000-4000-8000-0000000003a1/photo.webp');

-- Le jeton d'une requête : compte, niveau, session.
create function pg_temp.jeton(p_sub text, p_aal text, p_session text) returns void language sql as $$
  select set_config('request.jwt.claims',
    jsonb_strip_nulls(jsonb_build_object('sub', p_sub, 'role', 'authenticated', 'aal', p_aal, 'session_id', p_session))::text, true);
$$;
create function pg_temp.ada(p_aal text, p_session text default '5e550000-0000-4000-8000-0000000003a1') returns void language sql as $$
  select pg_temp.jeton('00000000-0000-4000-8000-0000000003a1', p_aal, p_session);
$$;

-- L'exigence est livrée éteinte : rien ne change ------------------------------------------------------------------------

select is((select admin_aal2_exige from prive.reglages_securite), false, 'L''exigence est livrée éteinte');
set local role authenticated;
select pg_temp.ada('aal1');
select ok(public.est_admin(), 'Éteinte : l''administratrice en aal1 garde l''accès, comme avant');
select is(public.mon_acces_admin(), '{"acces": true, "niveau": "aal1", "aal2_exige": false, "administrateur": true}'::jsonb,
  'Son statut dit aal1 et une exigence éteinte : l''écran lui propose le second facteur');
reset role;

-- L'activation : maintenance seulement, et pas sans deux facteurs pour chaque administrateur -----------------------------

set local role authenticated;
select pg_temp.ada('aal2');
select throws_ok($$select prive.exiger_aal2_admin(true, 'essai par l''API')$$, '42501', null,
  'L''administration elle-même ne peut pas changer l''exigence par l''API');
reset role;
select throws_ok($$select prive.exiger_aal2_admin(true, 'activation')$$, '55000', null,
  'Refusée tant qu''un administrateur n''a pas deux facteurs vérifiés (Basile n''en a qu''un)');
select is((select admin_aal2_exige from prive.reglages_securite), false, '… et rien n''a changé');
insert into auth.mfa_factors (id, user_id, friendly_name, factor_type, status, created_at, updated_at, secret) values
  ('fac00000-0000-4000-8000-0000000003b2', '00000000-0000-4000-8000-0000000003b1', 'Secours', 'totp', 'unverified', now(), now(), 'X');
select throws_ok($$select prive.exiger_aal2_admin(true, 'activation')$$, '55000', null, 'Un facteur non vérifié ne compte pas');
update auth.mfa_factors set status = 'verified' where id = 'fac00000-0000-4000-8000-0000000003b2';
select set_config('request.method', 'POST', true);
select throws_ok($$select prive.exiger_aal2_admin(true, 'activation')$$, '42501', null,
  'Dans une requête de l''API, même le propriétaire n''active rien');
select set_config('request.method', '', true);
select lives_ok($$select prive.exiger_aal2_admin(true, 'activation de la recette')$$, 'La maintenance active l''exigence');
select is((select quoi || '|' || motif || '|' || par from prive.journal_securite order by id desc limit 1),
  'aal2_active|activation de la recette|postgres', 'Le journal dit quoi, pourquoi et qui');

-- Exigence active : le même compte avant et après le second facteur ------------------------------------------------------

set local role authenticated;
select pg_temp.ada('aal1');
select ok(not public.est_admin(), 'aal1 : l''administratrice n''est plus l''administration');
select throws_ok($$select public.exiger_admin_session()$$, '42501', null, 'aal1 : les fonctions d''administration refusent');
select throws_ok($$select public.exiger_admin()$$, '42501', null, 'aal1 : la garde des fonctions invocatrices aussi');
select is((select count(*)::int from public.field_submissions), 0, 'aal1 : les règles de ligne ne lui montrent aucun relevé');
select is((select count(*)::int from public.relais), 1, 'aal1 : des relais, seulement sa propre ligne (comme tout compte)');
select is((select count(*)::int from storage.objects where bucket_id = 'releves'), 0, 'aal1 : le stockage ne lui montre aucune photo');
select is(public.mon_acces_admin(), '{"acces": false, "niveau": "aal1", "aal2_exige": true, "administrateur": true}'::jsonb,
  'aal1 : elle lit son seul statut, qui l''envoie vers son second facteur');
select pg_temp.ada('aal2');
select ok(public.est_admin(), 'aal2 : l''accès est ouvert');
select lives_ok($$select public.exiger_admin_session()$$, 'aal2 : les fonctions d''administration acceptent');
select is((select count(*)::int from public.relais), 3, 'aal2 : elle lit les relais');
select is((select count(*)::int from storage.objects where bucket_id = 'releves'), 1, 'aal2 : et les photos du stockage');
select is(public.mon_acces_admin() ->> 'acces', 'true', 'aal2 : son statut le dit');
select pg_temp.ada('aal2', '5e550000-0000-4000-8000-00000000ffff');
select ok(not public.est_admin(), 'aal2 d''une session inconnue du serveur d''identité : refusé');
select pg_temp.ada('aal2', null);
select ok(not public.est_admin(), 'aal2 sans session : refusé');

-- Un compte ordinaire en aal2 : rien
select pg_temp.jeton('00000000-0000-4000-8000-0000000003c1', 'aal2', '5e550000-0000-4000-8000-0000000003c1');
select ok(not public.est_admin(), 'Un compte ordinaire en aal2 n''est pas l''administration');
select throws_ok($$select public.exiger_admin_session()$$, '42501', null, '… les fonctions d''administration le refusent');
select is((select count(*)::int from storage.objects where bucket_id = 'releves'), 0, '… le stockage ne lui montre rien');
select is(public.mon_acces_admin() ->> 'administrateur', 'false', '… son statut le dit, sans rien d''autre');
reset role;

-- Le rôle retiré pendant une session ouverte en aal2
delete from prive.admins where id = '00000000-0000-4000-8000-0000000003b1';
set local role authenticated;
select pg_temp.jeton('00000000-0000-4000-8000-0000000003b1', 'aal2', '5e550000-0000-4000-8000-0000000003b1');
select ok(not public.est_admin(), 'Un rôle retiré ferme l''accès à l''appel suivant, session ouverte en aal2');
reset role;

-- Le service (clé secrète) et la maintenance
set local role service_role;
select set_config('request.jwt.claims', '{"role":"service_role"}', true);
select ok(not public.est_admin(), 'Le service n''est pas l''administration');
select throws_ok($$select public.exiger_admin_session()$$, '42501', null, '… ses fonctions le refusent');
reset role;
select lives_ok($$select public.exiger_admin_session()$$, 'La maintenance SQL du propriétaire reste ouverte, hors de l''API');

-- La récupération après perte des facteurs --------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.ada('aal2');
select throws_ok($$select prive.reinitialiser_double_verification('00000000-0000-4000-8000-0000000003a1', 'perte')$$, '42501', null,
  'La récupération ne passe jamais par l''API');
reset role;
select is(prive.reinitialiser_double_verification('00000000-0000-4000-8000-0000000003a1', 'téléphone perdu, identité vérifiée'),
  '{"facteurs": 2, "sessions": 1}'::jsonb, 'La maintenance efface ses deux facteurs et sa session');
set local role authenticated;
select pg_temp.ada('aal2');
select ok(not public.est_admin(), 'Le jeton aal2 de la session effacée ne passe plus, sans attendre son expiration');
reset role;
select is((select count(*)::int from auth.mfa_factors where user_id = '00000000-0000-4000-8000-0000000003a1'), 0,
  'Plus aucun facteur : la connexion suivante mène au nouvel enrôlement');
select ok(exists (select 1 from prive.admins where id = '00000000-0000-4000-8000-0000000003a1'), 'Le rôle, lui, reste');
select is((select quoi || '|' || (detail ->> 'facteurs') from prive.journal_securite order by id desc limit 1),
  'facteurs_reinitialises|2', 'Le journal garde la récupération');

-- Désactiver : maintenance seulement, journalisé ----------------------------------------------------------------------------

select lives_ok($$select prive.exiger_aal2_admin(false, 'retour décidé')$$, 'La maintenance peut éteindre l''exigence');
select is((select quoi from prive.journal_securite order by id desc limit 1), 'aal2_desactive', '… et le journal le garde');

-- Les droits, relus dans le catalogue ---------------------------------------------------------------------------------------

select is((select string_agg(r, ',' order by r) from unnest(array['anon', 'authenticated', 'service_role']) r
           where has_function_privilege(r, 'public.mon_acces_admin()', 'execute')), 'authenticated',
  'Seul un compte connecté lit son statut');

select * from finish();
rollback;
