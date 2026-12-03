-- Lot C des retours du 03/12 : « Utilisateurs » dans l'administration (`admin_accounts`, `admin_account`), avec le serveur
-- d'identité (adresses et sessions de Supabase Auth). Le nom en `.supabase.test.sql` l'exclut de la base restaurée sans
-- Supabase. Données fictives.
--
-- Une ligne par profil ; un relais mandaté par deux écoles est une ligne ; homonymes distingués par l'adresse ; recherche,
-- filtres, page ; l'origine d'une inscription relais ; l'effet exact d'une activation ; et le refus pour un compte ordinaire,
-- un relais et un administrateur sans second facteur, même quand la base n'exige pas encore `aal2`.

begin;
create extension if not exists pgtap with schema extensions;
select plan(41);

create function pg_temp.c(p text) returns uuid language sql immutable as $$
  select ('00000000-0000-4000-8000-0000000009' || p)::uuid;
$$;
create function pg_temp.jeton(p_sub uuid, p_aal text, p_session uuid) returns void language sql as $$
  select set_config('request.jwt.claims',
    jsonb_strip_nulls(jsonb_build_object('sub', p_sub, 'role', 'authenticated', 'aal', p_aal, 'session_id', p_session))::text, true);
$$;
create function pg_temp.s(p text) returns uuid language sql immutable as $$
  select ('5e550000-0000-4000-8000-0000000009' || p)::uuid;
$$;
create function pg_temp.liste(p_query text, p_filter text, p_limit int default 30, p_offset int default 0) returns jsonb
language sql as $$ select public.admin_accounts(p_query, p_filter, p_limit, p_offset) $$;
create function pg_temp.ids(p jsonb) returns text language sql immutable as $$
  select coalesce(string_agg(right(x ->> 'account_id', 2), ',' order by right(x ->> 'account_id', 2)), '')
  from jsonb_array_elements(p -> 'rows') x
  where x ->> 'account_id' like '00000000-0000-4000-8000-0000000009%';
$$;

select is((select string_agg(f || ':' || r, ',') from unnest(array[
             'supabase_layer.comptes_d_auth()', 'prive.comptes_d_auth()', 'prive.comptes_vus()',
             'prive.exiger_admin_aal2()', 'prive.site_a_ouvrir(uuid,uuid)', 'prive.motif_litteral(text)']) f,
           unnest(array['anon', 'authenticated', 'service_role']) r
           where has_function_privilege(r, f, 'execute')), null,
  'Aucun rôle de l''API n''exécute les aides : adresses et accès ne sortent que par les deux lectures gardées');
select is((select string_agg(r, ',') from unnest(array['anon', 'service_role']) r
           where has_function_privilege(r, 'public.admin_accounts(text,text,integer,integer)', 'execute')
              or has_function_privilege(r, 'public.admin_account(uuid)', 'execute')), null,
  'Ni `anon` ni `service_role` n''exécutent les lectures');

-- Mise en place (propriétaire) ------------------------------------------------------------------------------------------

-- Avant l'exigence : la première connexion inscrit encore le relais en attente (Bruno, d'origine incertaine).
insert into auth.users (id, email, aud, role, raw_app_meta_data, raw_user_meta_data) values
  (pg_temp.c('b1'), 'bruno@recette.invalid', 'authenticated', 'authenticated', '{"provider":"email"}', '{"given_name":"Bruno"}');
select prive.exiger_candidature_relais(true, 'Recette du lot C');
insert into auth.users (id, email, aud, role, raw_app_meta_data, raw_user_meta_data, last_sign_in_at) values
  (pg_temp.c('a1'), 'ada@recette.invalid', 'authenticated', 'authenticated', '{"provider":"email"}', '{"given_name":"Ada"}', now()),
  (pg_temp.c('a2'), 'basile@recette.invalid', 'authenticated', 'authenticated', '{"provider":"email"}', '{"given_name":"Basile"}', null),
  (pg_temp.c('c1'), 'claire@recette.invalid', 'authenticated', 'authenticated', '{"provider":"email"}', '{"given_name":"Claire"}', null),
  (pg_temp.c('d1'), 'odile@recette.invalid', 'authenticated', 'authenticated', '{"provider":"email"}', '{"given_name":"Odile"}', null),
  (pg_temp.c('e1'), 'remi@recette.invalid', 'authenticated', 'authenticated', '{"provider":"email"}', '{"given_name":"Rémi"}', null),
  (pg_temp.c('f1'), 'jean.mabiala@recette.invalid', 'authenticated', 'authenticated', '{"provider":"email"}', '{"full_name":"Jean Mabiala"}', null),
  (pg_temp.c('f2'), 'j.mabiala@recette.invalid', 'authenticated', 'authenticated', '{"provider":"email"}', '{"full_name":"Jean Mabiala"}', null),
  (pg_temp.c('fa'), 'zoe_50%@recette.invalid', 'authenticated', 'authenticated', '{"provider":"email"}', '{"given_name":"Zoé"}', null);
update public.profiles set display_name = 'Jean Mabiala' where id in (pg_temp.c('f1'), pg_temp.c('f2'));
insert into prive.admins (id) values (pg_temp.c('a1')), (pg_temp.c('a2'));
insert into auth.sessions (id, user_id, aal, created_at, updated_at) values
  (pg_temp.s('a1'), pg_temp.c('a1'), 'aal2', now(), now()),
  (pg_temp.s('a2'), pg_temp.c('a2'), 'aal1', now(), now()),
  (pg_temp.s('c1'), pg_temp.c('c1'), 'aal1', now(), now()),
  (pg_temp.s('d1'), pg_temp.c('d1'), 'aal2', now(), now()),
  (pg_temp.s('e1'), pg_temp.c('e1'), 'aal2', now(), now());

insert into public.institutions (id, name, kind) values
  ('a9000000-0000-4000-8000-000000000001', '[Exemple] Complexe scolaire Les Manguiers', 'privee'),
  ('a9000000-0000-4000-8000-000000000002', '[Exemple] Groupe scolaire du Fleuve', 'privee');
insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, 'publiee'
from (values
  ('b9000000-0000-4000-8000-000000000011', 'a9000000-0000-4000-8000-000000000001', 'essai-util-centre', 'Centre'),
  ('b9000000-0000-4000-8000-000000000021', 'a9000000-0000-4000-8000-000000000002', 'essai-util-fleuve', null)
) v(id, inst, slug, label)
cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;

-- Rémi : relais actif, et mandaté par deux écoles (un site, puis tout un établissement).
set local role authenticated;
select pg_temp.jeton(pg_temp.c('e1'), 'aal2', pg_temp.s('e1'));
select public.apply_as_relay();
select pg_temp.jeton(pg_temp.c('c1'), 'aal1', pg_temp.s('c1'));
select is(public.apply_as_relay()::text, 'en_attente', 'Claire, compte neuf, demande à devenir relais');
reset role;
select public.activer_relais(pg_temp.c('e1'), null);
insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name) values
  (pg_temp.c('e1'), 'a9000000-0000-4000-8000-000000000001', 'b9000000-0000-4000-8000-000000000011', 'responsable',
   '[Exemple] Complexe scolaire Les Manguiers', 'Centre'),
  (pg_temp.c('e1'), 'a9000000-0000-4000-8000-000000000002', null, 'responsable', '[Exemple] Groupe scolaire du Fleuve', null);
-- Une invitation en attente à l'adresse de Zoé, qui n'a encore aucun accès.
insert into prive.school_invitations (token_hash, email, institution_id, campus_id, role, institution_name, campus_name,
  verified_channel, verified_at, verified_function, expires_at) values
  (sha256('lot-c-zoe'::bytea), 'zoe_50%@recette.invalid', 'a9000000-0000-4000-8000-000000000002',
   'b9000000-0000-4000-8000-000000000021', 'tient_la_page', '[Exemple] Groupe scolaire du Fleuve', '[Exemple] Groupe scolaire du Fleuve',
   'appel', now() - interval '1 hour', 'Secrétaire', now() + interval '7 days');

-- Les refus ---------------------------------------------------------------------------------------------------------------

set local role anon;
select throws_ok($$select public.admin_accounts(null, null, 30, 0)$$, '42501', null, 'Sans compte : refusé');
set local role authenticated;
select pg_temp.jeton(pg_temp.c('d1'), 'aal2', pg_temp.s('d1'));
select throws_ok($$select public.admin_accounts(null, null, 30, 0)$$, '42501', 'Réservé à l''administration.',
  'Un compte ordinaire, même en aal2, ne lit pas la liste');
select throws_ok(format($$select public.admin_account(%L)$$, pg_temp.c('a1')), '42501', 'Réservé à l''administration.',
  '… ni une fiche');
select pg_temp.jeton(pg_temp.c('e1'), 'aal2', pg_temp.s('e1'));
select throws_ok($$select public.admin_accounts('mabiala', null, 30, 0)$$, '42501', 'Réservé à l''administration.',
  'Un relais actif et mandaté non plus');
reset role;
select is((select admin_aal2_exige from prive.reglages_securite), false, 'L''exigence globale de aal2 est éteinte…');
set local role authenticated;
select pg_temp.jeton(pg_temp.c('a2'), 'aal1', pg_temp.s('a2'));
select ok(public.est_admin(), '… Basile, administrateur en aal1, garde donc l''administration ordinaire');
select throws_ok($$select public.admin_accounts(null, null, 30, 0)$$, 'PT403', 'Les comptes se lisent avec la double vérification.',
  'Mais pas la liste des comptes : la fonction exige elle-même aal2');
select throws_ok(format($$select public.admin_account(%L)$$, pg_temp.c('c1')), 'PT403', null, 'Ni une fiche');
select pg_temp.jeton(pg_temp.c('a1'), 'aal2', 'ffffffff-0000-4000-8000-000000000000'::uuid);
select throws_ok($$select public.admin_accounts(null, null, 30, 0)$$, 'PT403', null,
  'Un jeton aal2 dont la session est fermée ne suffit pas');

-- La liste : une ligne par profil ------------------------------------------------------------------------------------------

select pg_temp.jeton(pg_temp.c('a1'), 'aal2', pg_temp.s('a1'));
select set_config('essai.tous', pg_temp.liste(null, null, 100)::text, true);
select is(pg_temp.ids(current_setting('essai.tous')::jsonb), 'a1,a2,b1,c1,d1,e1,f1,f2,fa',
  'Une ligne par profil, profils sans accès compris');
select is((select count(*)::int from jsonb_array_elements(current_setting('essai.tous')::jsonb -> 'rows') x
           where x ->> 'account_id' = pg_temp.c('e1')::text), 1,
  'Rémi, relais et mandaté par deux écoles, n''apparaît qu''une fois');
select is((select x ->> 'schools' || ' | ' || (x ->> 'relay_status') from jsonb_array_elements(current_setting('essai.tous')::jsonb -> 'rows') x
           where x ->> 'account_id' = pg_temp.c('e1')::text), '2 | actif', '… avec ses deux écoles et son statut de relais');
select is((select (x ->> 'is_admin') || ' | ' || coalesce(x ->> 'relay_status', '-') || ' | ' || (x ->> 'email')
           from jsonb_array_elements(current_setting('essai.tous')::jsonb -> 'rows') x
           where x ->> 'account_id' = pg_temp.c('a1')::text), 'true | - | ada@recette.invalid',
  'Ada : administratrice, pas relais, son adresse lue chez Auth');

-- Recherche et homonymes.
select set_config('essai.homonymes', pg_temp.liste('  MABIALA ', null)::text, true);
select is(pg_temp.ids(current_setting('essai.homonymes')::jsonb), 'f1,f2', 'Deux homonymes, par le nom (casse et espaces ignorés)');
select is((select string_agg(x ->> 'email', ',' order by x ->> 'email') from jsonb_array_elements(current_setting('essai.homonymes')::jsonb -> 'rows') x),
  'j.mabiala@recette.invalid,jean.mabiala@recette.invalid', '… distingués par leur adresse');
select is(pg_temp.ids(pg_temp.liste('remi', null)), 'e1', 'Le nom se cherche sans accents');
select is(pg_temp.ids(pg_temp.liste('claire@recette', null)), 'c1', 'Et l''adresse de connexion');
select is(pg_temp.liste('personne-inconnue', null) -> 'rows', '[]'::jsonb, 'Une recherche sans résultat rend une liste vide');
select is(pg_temp.ids(pg_temp.liste('_50%', null)), 'fa', '`%` et `_` se cherchent tels quels, jamais en jokers');
select is((pg_temp.liste('%', null) ->> 'total')::int, 1, '… un `%` seul ne rend pas tout le monde');

-- Filtres, cumulables côté données.
select is(pg_temp.ids(pg_temp.liste(null, 'sans_acces', 100)), 'd1,f1,f2,fa', '« Sans accès » : ni relais, ni école, ni administration');
select is(pg_temp.ids(pg_temp.liste(null, 'candidatures')), 'b1,c1', '« Candidatures relais » : les relais en attente');
select is(pg_temp.ids(pg_temp.liste(null, 'relais_actifs')), 'e1', '« Relais actifs »');
select is(pg_temp.ids(pg_temp.liste(null, 'avec_ecole')), 'e1', '« Avec école » : le même Rémi, dans un autre filtre');
select is(pg_temp.ids(pg_temp.liste(null, 'administration')), 'a1,a2', '« Administration »');
select is(pg_temp.liste('remi', null) -> 'counts',
  '{"tous": 1, "sans_acces": 0, "candidatures": 0, "relais_actifs": 1, "avec_ecole": 1, "administration": 0}'::jsonb,
  'Les compteurs suivent la recherche, une personne comptant dans chaque filtre qui la concerne');
select throws_ok($$select public.admin_accounts(null, 'tout_le_monde', 30, 0)$$, '22023', 'Filtre inconnu.', 'Un filtre inconnu est refusé');

-- Page.
select is((select count(*)::int from (
             select jsonb_array_elements(pg_temp.liste(null, null, 4, 0) -> 'rows') ->> 'account_id' x
             intersect
             select jsonb_array_elements(pg_temp.liste(null, null, 4, 4) -> 'rows') ->> 'account_id') t), 0,
  'Deux pages ne se recouvrent pas');

-- La fiche -------------------------------------------------------------------------------------------------------------------

select is((select (f -> 'relay' ->> 'status') || ' | ' || coalesce(f -> 'relay' ->> 'applied_at', 'origine à vérifier')
           from public.admin_account(pg_temp.c('b1')) f), 'en_attente | origine à vérifier',
  'Bruno, inscrit à la première connexion avant l''exigence : aucune date de candidature');
select ok((select (f -> 'relay' ->> 'applied_at') is not null from public.admin_account(pg_temp.c('c1')) f),
  'Claire : sa candidature volontaire est datée');
select is((select string_agg((m ->> 'institution_name') || ' / ' || coalesce(m ->> 'campus_name', 'tout l''établissement')
                             || ' / ' || (m ->> 'status') || ' / ' || (m ->> 'open_campus_id'), ' ; ' order by m ->> 'institution_name')
           from public.admin_account(pg_temp.c('e1')) f, jsonb_array_elements(f -> 'memberships') m),
  '[Exemple] Complexe scolaire Les Manguiers / Centre / actif / b9000000-0000-4000-8000-000000000011 ; '
  || '[Exemple] Groupe scolaire du Fleuve / tout l''établissement / actif / b9000000-0000-4000-8000-000000000021',
  'Rémi : ses deux écoles, leur site (ou tout l''établissement) et le site à ouvrir');
select is((select (i ->> 'institution_name') || ' | ' || (i ->> 'role')
           from public.admin_account(pg_temp.c('fa')) f, jsonb_array_elements(f -> 'invitations') i),
  '[Exemple] Groupe scolaire du Fleuve | tient_la_page', 'Zoé : l''invitation en attente à son adresse');
select throws_ok(format($$select public.admin_account(%L)$$, '00000000-0000-4000-8000-00000000ffff'), 'PT404',
  'Ce compte est introuvable.', 'Un compte inconnu : PT404');

-- L'effet exact d'une activation ------------------------------------------------------------------------------------------

select set_config('essai.candidature', (select applied_at::text from public.relais where id = pg_temp.c('c1')), true);
select public.activer_relais(pg_temp.c('c1'), null);
select is((select (f -> 'relay' ->> 'status') || ' | ' || ((f -> 'relay' ->> 'activated_at') is not null)::text || ' | '
                  || coalesce(f -> 'relay' ->> 'lot_id', 'sans lot') || ' | '
                  || ((f -> 'relay' ->> 'applied_at')::timestamptz = current_setting('essai.candidature')::timestamptz)::text
                  || ' | ' || (f ->> 'is_admin') || ' | ' || jsonb_array_length(f -> 'memberships')
           from public.admin_account(pg_temp.c('c1')) f), 'actif | true | sans lot | true | false | 0',
  'Activer Claire : relais actif, daté, sans lot ; sa candidature garde sa date ; ni administration ni école en plus');
set local role authenticated;
select pg_temp.jeton(pg_temp.c('c1'), 'aal1', pg_temp.s('c1'));
select is(public.apply_as_relay()::text, 'actif', 'Redemander ne change rien (rejouable)');
reset role;
select is((select applied_at::text from public.relais where id = pg_temp.c('c1')), current_setting('essai.candidature'),
  '… ni la date de sa candidature');

-- Un accès suspendu n'est pas une école active : la ligne les compte à part --------------------------------------------

create function pg_temp.ecoles_de_remi() returns text language sql as $$
  select (x ->> 'schools') || ' | ' || coalesce(x ->> 'suspended_schools', '?')
  from jsonb_array_elements(public.admin_accounts(null, 'avec_ecole', 100, 0) -> 'rows') x
  where x ->> 'account_id' = pg_temp.c('e1')::text;
$$;
update public.school_memberships set status = 'suspendu', status_changed_at = now()
where account_id = pg_temp.c('e1') and institution_id = 'a9000000-0000-4000-8000-000000000001';
set local role authenticated;
select pg_temp.jeton(pg_temp.c('a1'), 'aal2', pg_temp.s('a1'));
select is(pg_temp.ecoles_de_remi(), '2 | 1',
  'Rémi, un accès suspendu sur deux : toujours « Avec école », dont une école suspendue');
reset role;
update public.school_memberships set status = 'suspendu', status_changed_at = now()
where account_id = pg_temp.c('e1');
set local role authenticated;
select pg_temp.jeton(pg_temp.c('a1'), 'aal2', pg_temp.s('a1'));
select is(pg_temp.ecoles_de_remi(), '2 | 2', '… les deux suspendus : aucune école active');
reset role;

select * from finish();
rollback;
