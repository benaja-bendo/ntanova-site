-- Lot 1 SaaS, première étape (ticket 254) : un compte n'est plus un relais d'office, et chaque compte a un profil neutre.
-- Ce que la base garantit sans serveur d'identité (ce fichier tourne aussi sur la base restaurée SANS Supabase) : le profil
-- et ses droits, la création rejouable, le lien relais → profil, la bascule de transition, et la candidature d'un compte
-- déjà relais (rendue telle quelle). La candidature d'un compte neuf, qui lit le serveur d'identité :
-- `lot_1_comptes.supabase.test.sql` ; sans serveur d'identité : le bloc à la fin de ce fichier.

begin;
create extension if not exists pgtap with schema extensions;
select plan(47);

-- Mise en place (propriétaire) ------------------------------------------------------------------------------------------

-- Trois relais fictifs (actif, suspendu, en attente) et un compte ordinaire, qui n'est que lui-même.
select public.register_relay('00000000-0000-4000-8000-0000000004a1', 'google-4a1', 'Actif');
select public.register_relay('00000000-0000-4000-8000-0000000004b1', 'google-4b1', 'Suspendu');
select public.register_relay('00000000-0000-4000-8000-0000000004c1', 'google-4c1', 'Attente');
select public.activer_relais(r, (select id from public.lots where nom = 'Tié-Tié'))
from unnest(array['00000000-0000-4000-8000-0000000004a1', '00000000-0000-4000-8000-0000000004b1']::uuid[]) r;
update public.relais set statut = 'suspendu' where id = '00000000-0000-4000-8000-0000000004b1';
select public.register_account('00000000-0000-4000-8000-0000000004d1', '  Marie   Ngoma ');
insert into public.field_submissions (id, relay_id, taken_at, sign_name) values
  ('51000000-0000-4000-8000-0000000004a1', '00000000-0000-4000-8000-0000000004a1', now(), '[Exemple] Relevé du relais actif');

create function pg_temp.qui(p_sub text) returns void language sql as $$
  select set_config('request.jwt.claims',
    case when p_sub is null then '' else json_build_object('sub', p_sub, 'role', 'authenticated')::text end, true);
$$;
create temp table relais_avant as
  select id, statut, lot_id, active_le, prenom, google_sub from public.relais
  where id in ('00000000-0000-4000-8000-0000000004a1', '00000000-0000-4000-8000-0000000004b1', '00000000-0000-4000-8000-0000000004c1');

-- Le profil : créé une fois, normalisé, jamais réécrit par le serveur d'identité ----------------------------------------

select is((select display_name from public.profiles where id = '00000000-0000-4000-8000-0000000004d1'), 'Marie Ngoma',
  'Le profil prend un nom sans espaces superflus');
select public.register_account('00000000-0000-4000-8000-0000000004d1', 'Autre nom');
select is((select display_name from public.profiles where id = '00000000-0000-4000-8000-0000000004d1'), 'Marie Ngoma',
  'Créer un profil est rejouable : un profil existant n''est jamais réécrit');
select lives_ok($$select public.register_account('00000000-0000-4000-8000-0000000004e1', repeat('Très long ', 40) || E'\u0007\n')$$,
  'Un nom trop long ou un caractère de contrôle ne fait jamais échouer une première connexion');
select is((select char_length(display_name) <= 80 and display_name !~ '[[:cntrl:]]' and display_name = btrim(display_name)
           from public.profiles where id = '00000000-0000-4000-8000-0000000004e1'), true,
  'Il est coupé à 80 caractères, sans caractère de contrôle ni espace en bord');
select is((select display_name from public.profiles where id = '00000000-0000-4000-8000-0000000004a1'), 'Actif',
  'Inscrire un relais crée aussi son profil, à son prénom');
select is((select count(*)::int from public.relais r left join public.profiles p on p.id = r.id where p.id is null), 0,
  'Chaque relais a un profil');
select throws_ok($$insert into public.relais (id) values ('00000000-0000-4000-8000-0000000004f9')$$, '23503', null,
  'Un relais sans profil est refusé : un relais est un compte');
select is((select count(*)::int from public.relais where id = '00000000-0000-4000-8000-0000000004d1'), 0,
  'Un compte ordinaire n''est pas un relais');

-- Les droits sur le profil ----------------------------------------------------------------------------------------------

select is((select string_agg(r || ':' || d, ',' order by r, d) from unnest(array['anon', 'authenticated', 'service_role']) r,
             unnest(array['select', 'insert', 'update', 'delete']) d
           where has_table_privilege(r, 'public.profiles', d)), 'authenticated:select',
  'Seul un compte connecté lit un profil ; aucun rôle de l''API ne crée, n''efface ni ne réécrit une ligne entière');
select is((select string_agg(r || ':' || c, ',' order by r, c) from unnest(array['anon', 'authenticated', 'service_role']) r,
             unnest(array['id', 'display_name', 'created_at', 'updated_at']) c
           where has_column_privilege(r, 'public.profiles', c, 'update')), 'authenticated:display_name',
  'Le compte connecté ne change que le nom d''affichage');
select is((select string_agg(r, ',') from unnest(array['anon', 'authenticated', 'service_role']) r
           where has_function_privilege(r, 'public.register_account(uuid, text)', 'execute')), null,
  'Aucun rôle de l''API ne crée un profil');

set local role anon;
select pg_temp.qui(null);
select throws_ok($$select 1 from public.profiles$$, '42501', null, 'Un visiteur ne lit aucun profil');
reset role;

-- Un profil créé la veille : la date de création ne bouge plus, celle de mise à jour suit.
update public.profiles set created_at = now() - interval '1 day' where id = '00000000-0000-4000-8000-0000000004d1';
set local role authenticated;
select pg_temp.qui('00000000-0000-4000-8000-0000000004d1');
select results_eq($$select id::text from public.profiles$$, $$values ('00000000-0000-4000-8000-0000000004d1')$$,
  'Un compte ne lit que son profil');
select is((select display_name from public.profiles where id = '00000000-0000-4000-8000-0000000004a1'), null,
  'Pas celui d''un relais, même par son identifiant');
select lives_ok($$update public.profiles set display_name = E'  Marie\tN.  ' where id = '00000000-0000-4000-8000-0000000004d1'$$,
  'Il change son nom d''affichage');
select is((select display_name from public.profiles), 'Marie N.', 'Le nouveau nom est normalisé');
select is((select updated_at = now() and created_at < now() from public.profiles), true,
  'La date de mise à jour suit ; celle de création reste');
update public.profiles set display_name = '[Pris]' where id = '00000000-0000-4000-8000-0000000004a1';
select throws_ok($$update public.profiles set display_name = repeat('x', 81)$$, '23514', null,
  'Un nom de plus de 80 caractères est refusé à la personne (pas coupé en silence)');
select throws_ok($$update public.profiles set id = '00000000-0000-4000-8000-0000000004a1'$$, '42501', null,
  'Il ne réécrit pas l''identifiant');
select throws_ok($$update public.profiles set created_at = now() - interval '1 year'$$, '42501', null,
  'Ni la date de création');
select throws_ok($$insert into public.profiles (id, display_name) values ('00000000-0000-4000-8000-0000000004f1', '[Moi]')$$,
  '42501', null, 'Il ne crée aucun profil');
select throws_ok($$delete from public.profiles$$, '42501', null, 'Il n''en efface aucun');
reset role;
select is((select display_name from public.profiles where id = '00000000-0000-4000-8000-0000000004a1'), 'Actif',
  'Le profil d''un autre n''a pas bougé');

-- Un compte ordinaire n'a aucun droit relais -----------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui('00000000-0000-4000-8000-0000000004d1');
select is(public.est_relais_actif(), false, 'Un compte ordinaire n''est pas un relais actif');
select is((select count(*)::int from public.relais), 0, 'Il ne lit aucune ligne relais');
select throws_ok($$insert into public.field_submissions (id, relay_id, taken_at, sign_name)
                   values ('51000000-0000-4000-8000-0000000004d1', '00000000-0000-4000-8000-0000000004d1', now(), '[Exemple]')$$,
  '42501', null, 'Il n''envoie aucun relevé');
select is((select count(*)::int from public.field_submissions), 0, 'Il ne lit aucun relevé');
select is((select count(*)::int from public.my_batch()), 0, 'Il n''a aucun secteur');
reset role;

-- La candidature d'un compte déjà relais : rendue telle quelle, rien ne bouge --------------------------------------------

select is((select string_agg(r, ',') from unnest(array['anon', 'service_role']) r
           where has_function_privilege(r, 'public.apply_as_relay()', 'execute')), null,
  'Seul un compte connecté demande à devenir relais');
set local role authenticated;
select pg_temp.qui(null);
select throws_ok($$select public.apply_as_relay()$$, '42501', null, 'Sans identité, aucune candidature');
select pg_temp.qui('00000000-0000-4000-8000-0000000004a1');
select is(public.apply_as_relay()::text, 'actif', 'Un relais actif qui la redemande reste actif');
select pg_temp.qui('00000000-0000-4000-8000-0000000004b1');
select is(public.apply_as_relay()::text, 'suspendu', 'Un relais suspendu reste suspendu : seule l''administration en décide');
select pg_temp.qui('00000000-0000-4000-8000-0000000004c1');
select is(public.apply_as_relay()::text, 'en_attente', 'Un relais en attente le reste');
reset role;
select is((select count(*)::int from (
             select id, statut, lot_id, active_le, prenom, google_sub from public.relais
             where id in (select id from relais_avant)
             except select * from relais_avant) d), 0,
  'Statut, secteur, date d''activation, prénom et identifiant Google : rien n''a changé');
select is((select count(*)::int from public.field_submissions where relay_id = '00000000-0000-4000-8000-0000000004a1'), 1,
  'Les relevés du relais actif sont là');
set local role authenticated;
select pg_temp.qui('00000000-0000-4000-8000-0000000004a1');
select is(public.est_relais_actif(), true, 'Le relais actif garde son droit');
select is((select count(*)::int from public.field_submissions), 1, 'Et relit ses relevés');
reset role;

-- La bascule de transition : livrée éteinte, maintenance seulement, journalisée -----------------------------------------

select is(prive.candidature_relais_exigee(), false,
  'Livrée éteinte : tant que le nouveau client n''est pas servi partout, une première connexion inscrit encore le relais');
select throws_ok($$select prive.exiger_candidature_relais(true, 'x')$$, '22023', null, 'Exiger demande un motif');
select set_config('request.method', 'POST', true);
select throws_ok($$select prive.exiger_candidature_relais(true, 'Depuis l''API')$$, '42501', null,
  'Dans une requête de l''API, même le propriétaire ne bascule pas');
select set_config('request.method', '', true);
create temp table journal_avant as select count(*)::int as n from prive.journal_comptes;
select is(prive.exiger_candidature_relais(true, 'Nouveau client servi par essai et production') ->> 'candidature_relais_exigee', 'true',
  'La maintenance exige la candidature');
select is(prive.candidature_relais_exigee(), true, 'Elle est exigée');
select is((select count(*)::int - (select n from journal_avant) from prive.journal_comptes where quoi = 'candidature_relais_exigee'), 1,
  'Le geste est journalisé, avec son motif');
delete from prive.reglages_comptes;
select is(prive.candidature_relais_exigee(), true, 'Sans réglage lisible, la candidature est exigée : aucun relais d''office');
select throws_ok($$select prive.exiger_candidature_relais(false, 'Réglage disparu')$$, '55000', null,
  'Et la bascule refuse de deviner l''état');

-- Sans serveur d'identité (la base restaurée sur un PostgreSQL ordinaire) : la candidature d'un compte neuf -------------

select (to_regprocedure('supabase_layer.identite_du_compte(uuid)') is null) as sans_identite \gset
\if :sans_identite
set local role authenticated;
select pg_temp.qui('00000000-0000-4000-8000-0000000004d1');
select is(public.apply_as_relay()::text, 'en_attente', 'Sans serveur d''identité, un compte demande aussi à devenir relais');
reset role;
select is((select prenom || '|' || coalesce(google_sub, '-') from public.relais where id = '00000000-0000-4000-8000-0000000004d1'),
  'Marie|-', 'Son prénom vient de son profil ; aucun identifiant Google n''est inventé');
\else
select skip('le serveur d''identité est branché : lot_1_comptes.supabase.test.sql', 2);
\endif

select * from finish();
rollback;
