-- Lot 1 SaaS, première étape (ticket 254) : la première connexion et la candidature relais, avec le serveur d'identité
-- (Supabase Auth, ou son simulacre du banc de portabilité). Le nom en `.supabase.test.sql` l'exclut de la base restaurée
-- sans Supabase. Le comportement d'avant (relais inscrit à la première connexion) : `supabase_couche.supabase.test.sql`.

begin;
create extension if not exists pgtap with schema extensions;
select plan(27);

create function pg_temp.qui(p_sub text) returns void language sql as $$
  select set_config('request.jwt.claims',
    case when p_sub is null then '' else json_build_object('sub', p_sub, 'role', 'authenticated')::text end, true);
$$;

select is((select string_agg(f, ',') from unnest(array[
             'supabase_layer.identite_du_compte(uuid)', 'supabase_layer.register_relay_from_auth()',
             'supabase_layer.backfill_profiles()']) f, unnest(array['anon', 'authenticated', 'service_role']) r
           where has_function_privilege(r, f, 'execute')), null,
  'Aucun rôle de l''API n''exécute la couche des comptes');

-- Livrée éteinte : la première connexion crée le profil ET inscrit encore le relais, comme avant --------------------------

insert into auth.users (id, email, aud, role, raw_app_meta_data, raw_user_meta_data) values
  ('00000000-0000-4000-8000-0000000005a1', 'aline@exemple.test', 'authenticated', 'authenticated',
   '{"provider":"google"}', '{"given_name":"Aline","provider_id":"google-5a1"}');
select is((select display_name from public.profiles where id = '00000000-0000-4000-8000-0000000005a1'), 'Aline',
  'Une première connexion crée le profil, au prénom donné par Google');
select is((select statut::text from public.relais where id = '00000000-0000-4000-8000-0000000005a1'), 'en_attente',
  'Tant que la candidature n''est pas exigée, elle inscrit aussi le relais en attente : le client d''avant le retrouve');

-- La candidature exigée : un compte n'est plus un relais d'office ---------------------------------------------------------

select prive.exiger_candidature_relais(true, 'Recette du lot 1');
insert into auth.users (id, email, aud, role, raw_app_meta_data, raw_user_meta_data) values
  ('00000000-0000-4000-8000-0000000005b1', 'Bea@Exemple.test', 'authenticated', 'authenticated',
   '{"provider":"google"}', '{"given_name":"Béa","provider_id":"google-5b1"}'),
  ('00000000-0000-4000-8000-0000000005c1', 'cedric@exemple.test', 'authenticated', 'authenticated', '{"provider":"email"}', '{}'),
  ('00000000-0000-4000-8000-0000000005e1', 'efface@exemple.test', 'authenticated', 'authenticated', '{"provider":"email"}', '{}'),
  ('00000000-0000-4000-8000-0000000005f1', 'bloque@exemple.test', 'authenticated', 'authenticated', '{"provider":"email"}', '{}'),
  ('00000000-0000-4000-8000-0000000005a7', 'gael@exemple.test', 'authenticated', 'authenticated',
   '{"provider":"google"}', '{"given_name":"Gaël"}'),
  ('00000000-0000-4000-8000-0000000005a9', 'ines@exemple.test', 'authenticated', 'authenticated',
   '{"provider":"google"}', '{"full_name":"Inès Mabiala"}');
insert into auth.identities (provider_id, user_id, identity_data, provider) values
  ('google-5b1', '00000000-0000-4000-8000-0000000005b1', '{"sub":"google-5b1","given_name":"Béatrice"}', 'google'),
  -- Le même compte Google qu'un relais déjà inscrit (un compte effacé puis recréé).
  ('google-5a1', '00000000-0000-4000-8000-0000000005a7', '{"sub":"google-5a1","given_name":"Gaël"}', 'google');

select is((select count(*)::int from public.profiles where id in (
             '00000000-0000-4000-8000-0000000005b1', '00000000-0000-4000-8000-0000000005c1',
             '00000000-0000-4000-8000-0000000005a7', '00000000-0000-4000-8000-0000000005a9')), 4,
  'Candidature exigée, chaque première connexion crée son profil');
select is((select display_name from public.profiles where id = '00000000-0000-4000-8000-0000000005a9'), 'Inès',
  'Le prénom se tire aussi du nom complet');
select is((select count(*)::int from public.relais where id in (
             '00000000-0000-4000-8000-0000000005b1', '00000000-0000-4000-8000-0000000005c1',
             '00000000-0000-4000-8000-0000000005a7', '00000000-0000-4000-8000-0000000005a9')), 0,
  'Mais aucun relais');
select is((select count(*)::int from prive.relay_identity where relay_id in (
             '00000000-0000-4000-8000-0000000005b1', '00000000-0000-4000-8000-0000000005c1')), 0,
  'Et aucune adresse copiée dans la partie privée : elle reste chez le serveur d''identité');

-- Devenir relais se demande ----------------------------------------------------------------------------------------------

-- La personne réécrit ses métadonnées avant de demander : ni son prénom ni son identifiant Google n'en viennent.
update auth.users set raw_user_meta_data = raw_user_meta_data || '{"provider_id":"google-pirate","sub":"google-pirate","given_name":"Pirate"}'
where id = '00000000-0000-4000-8000-0000000005b1';
set local role authenticated;
select pg_temp.qui('00000000-0000-4000-8000-0000000005b1');
select is((select count(*)::int from public.relais), 0, 'Avant sa demande, elle n''a aucune ligne relais');
select is(public.apply_as_relay()::text, 'en_attente', 'Elle demande à devenir relais : en attente');
select is(public.apply_as_relay()::text, 'en_attente', 'Un double appui, une réponse perdue : rien de plus');
select is((select count(*)::int from public.relais), 1, 'Elle lit sa ligne relais, une seule');
select is(public.est_relais_actif(), false, 'En attente, aucun droit de relais');
reset role;
select is((select prenom || '|' || google_sub from public.relais where id = '00000000-0000-4000-8000-0000000005b1'),
  'Béatrice|google-5b1', 'Prénom et identifiant Google viennent du lien tenu par le serveur d''identité');
select is((select email from prive.relay_identity where relay_id = '00000000-0000-4000-8000-0000000005b1'), 'bea@exemple.test',
  'Son adresse rejoint la partie privée, nettoyée, comme à la première connexion d''avant (ticket #78)');
select is((select lot_id is null and active_le is null from public.relais where id = '00000000-0000-4000-8000-0000000005b1'), true,
  'Ni secteur ni activation : l''administration seule active');

set local role authenticated;
select pg_temp.qui('00000000-0000-4000-8000-0000000005c1');
select is(public.apply_as_relay()::text, 'en_attente', 'Un compte sans Google demande aussi');
reset role;
select is((select coalesce(r.google_sub, '-') || '|' || i.email from public.relais r join prive.relay_identity i on i.relay_id = r.id
           where r.id = '00000000-0000-4000-8000-0000000005c1'), '-|cedric@exemple.test',
  'Sans Google, aucun identifiant inventé ; l''adresse est gardée');

set local role authenticated;
select pg_temp.qui('00000000-0000-4000-8000-0000000005a7');
select is(public.apply_as_relay()::text, 'en_attente', 'Un identifiant Google déjà porté par un autre relais n''empêche pas la demande');
reset role;
select is((select coalesce(google_sub, '-') from public.relais where id = '00000000-0000-4000-8000-0000000005a7'), '-',
  'Il n''est pas copié : l''administration reconnaît la personne à son adresse');

-- Un compte effacé ou bloqué, dont le jeton vit encore, ne devient pas relais
update auth.users set deleted_at = now() where id = '00000000-0000-4000-8000-0000000005e1';
update auth.users set banned_until = now() + interval '1 day' where id = '00000000-0000-4000-8000-0000000005f1';
set local role authenticated;
select pg_temp.qui('00000000-0000-4000-8000-0000000005e1');
select throws_ok($$select public.apply_as_relay()$$, '42501', null, 'Un compte effacé ne devient pas relais');
select pg_temp.qui('00000000-0000-4000-8000-0000000005f1');
select throws_ok($$select public.apply_as_relay()$$, '42501', null, 'Un compte bloqué non plus');
reset role;

-- L'administration active ; une candidature redemandée ne change rien
select public.activer_relais('00000000-0000-4000-8000-0000000005b1', (select id from public.lots where nom = 'Tié-Tié'));
set local role authenticated;
select pg_temp.qui('00000000-0000-4000-8000-0000000005b1');
select is(public.apply_as_relay()::text, 'actif', 'Activée par l''administration, elle reste active si elle redemande');
select is(public.est_relais_actif(), true, 'Et elle a ses droits de relais');
reset role;

-- La reprise des profils manquants : les comptes ouverts seulement ----------------------------------------------------------

delete from public.profiles where id in ('00000000-0000-4000-8000-0000000005a9', '00000000-0000-4000-8000-0000000005e1');
select is(supabase_layer.backfill_profiles(), 1, 'La reprise rend le profil manquant d''un compte ouvert, pas d''un compte effacé');
select is((select display_name from public.profiles where id = '00000000-0000-4000-8000-0000000005a9'), 'Inès',
  'Avec le prénom donné par Google');

-- Levée : le comportement d'avant revient, sans migration -------------------------------------------------------------------

select prive.exiger_candidature_relais(false, 'Retour de la recette');
insert into auth.users (id, email, aud, role, raw_app_meta_data, raw_user_meta_data) values
  ('00000000-0000-4000-8000-0000000005a8', 'hugo@exemple.test', 'authenticated', 'authenticated', '{"provider":"email"}', '{"given_name":"Hugo"}');
select is((select statut::text from public.relais where id = '00000000-0000-4000-8000-0000000005a8'), 'en_attente',
  'Levée, une première connexion inscrit de nouveau le relais en attente');
select is((select string_agg(quoi, ',' order by id) from prive.journal_comptes where motif in ('Recette du lot 1', 'Retour de la recette')),
  'candidature_relais_exigee,candidature_relais_levee', 'Les deux gestes sont journalisés');

select * from finish();
rollback;
