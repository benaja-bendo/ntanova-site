-- Lot 1 SaaS, deuxième étape (ticket 254) : les mandats d'école. Ce que la base garantit sans serveur d'identité (ce fichier
-- tourne aussi sur la base restaurée SANS Supabase) : le modèle et ses contraintes, l'invitation par l'administration, ce
-- que chaque mandat permet (refus inter-écoles, portée établissement, comptes aux rôles multiples), la suspension et le
-- retrait en session ouverte, l'historique protégé, et le périmètre qui suit le site (rattachement, fusion, suppression,
-- écriture directe). Ici, le propriétaire ouvre les mandats comme le ferait l'acceptation. L'acceptation, qui lit le
-- serveur d'identité : `lot_1_mandats.supabase.test.sql` ; les gestes simultanés : `lot_1_mandats_concurrence.test.sql`.
-- Deux établissements de référence : « Palmiers » (un site) et « Manguiers » (plusieurs sites). Données fictives.

begin;
create extension if not exists pgtap with schema extensions;
select plan(106);

-- Mise en place (propriétaire) ------------------------------------------------------------------------------------------

select public.register_account(v.id::uuid, v.nom) from (values
  ('00000000-0000-4000-8000-0000000007d1', 'Ada'), ('00000000-0000-4000-8000-0000000007a1', 'Rose'),
  ('00000000-0000-4000-8000-0000000007a2', 'Paul'), ('00000000-0000-4000-8000-0000000007a3', 'Léa'),
  ('00000000-0000-4000-8000-0000000007a4', 'Marc'), ('00000000-0000-4000-8000-0000000007a5', 'Nina'),
  ('00000000-0000-4000-8000-0000000007a6', 'Zoé')) v(id, nom);
insert into prive.admins (id) values ('00000000-0000-4000-8000-0000000007d1');
select public.register_relay('00000000-0000-4000-8000-0000000007b1', 'google-7b1', 'Rémi');
select public.activer_relais('00000000-0000-4000-8000-0000000007b1', (select id from public.lots where nom = 'Tié-Tié'));

insert into public.institutions (id, name, kind) values
  ('a7000000-0000-4000-8000-000000000001', '[Exemple] École des Palmiers', 'privee'),
  ('a7000000-0000-4000-8000-000000000002', '[Exemple] Complexe scolaire Les Manguiers', 'privee'),
  ('a7000000-0000-4000-8000-000000000003', '[Exemple] Groupe scolaire du Fleuve', 'privee'),
  ('a7000000-0000-4000-8000-000000000004', '[Exemple] École à supprimer', 'privee');
insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, v.pub
from (values
  ('b7000000-0000-4000-8000-000000000011', 'a7000000-0000-4000-8000-000000000001', 'essai-palmiers', null, 'publiee'),
  ('b7000000-0000-4000-8000-000000000021', 'a7000000-0000-4000-8000-000000000002', 'essai-manguiers-centre', 'Centre', 'publiee'),
  ('b7000000-0000-4000-8000-000000000022', 'a7000000-0000-4000-8000-000000000002', 'essai-manguiers-annexe', 'Annexe', 'brouillon'),
  ('b7000000-0000-4000-8000-000000000023', 'a7000000-0000-4000-8000-000000000002', 'essai-manguiers-doublon', 'Doublon', 'brouillon'),
  ('b7000000-0000-4000-8000-000000000024', 'a7000000-0000-4000-8000-000000000002', 'essai-manguiers-pont', 'Pont', 'brouillon'),
  ('b7000000-0000-4000-8000-000000000031', 'a7000000-0000-4000-8000-000000000003', 'essai-fleuve', null, 'publiee'),
  ('b7000000-0000-4000-8000-000000000041', 'a7000000-0000-4000-8000-000000000004', 'essai-a-supprimer', null, 'brouillon')
) v(id, inst, slug, label, pub)
cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;

create function pg_temp.qui(p_sub text) returns void language sql as $$
  select set_config('request.jwt.claims',
    case when p_sub is null then '' else json_build_object('sub', p_sub, 'role', 'authenticated')::text end, true);
$$;
-- Ouvrir un mandat comme le fait l'acceptation (propriétaire) ; les noms viennent du périmètre, pas de l'appelant.
create function pg_temp.ouvrir(p_compte text, p_institution text, p_campus text, p_role text) returns uuid language sql as $$
  insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name)
  values (p_compte::uuid, p_institution::uuid, p_campus::uuid, p_role, '[nom de l''appelant]',
          case when p_campus is not null then '[nom de l''appelant]' end)
  returning id;
$$;
create function pg_temp.etat(p_mandat text) returns text language sql as $$
  select status::text from public.school_memberships where id = p_mandat::uuid;
$$;
-- Les mêmes uuid, plus courts : A = Ada (administration), R = Rose, P = Paul, L = Léa, M = Marc, N = Nina, Z = Zoé.
create function pg_temp.c(p text) returns text language sql immutable as $$
  select '00000000-0000-4000-8000-0000000007' || case p when 'A' then 'd1' when 'R' then 'a1' when 'P' then 'a2'
    when 'L' then 'a3' when 'M' then 'a4' when 'N' then 'a5' when 'Z' then 'a6' when 'B' then 'b1' end;
$$;
create function pg_temp.e(p int) returns text language sql immutable as $$ select 'a7000000-0000-4000-8000-00000000000' || p $$;
create function pg_temp.s(p int) returns text language sql immutable as $$ select 'b7000000-0000-4000-8000-0000000000' || p $$;

-- 1. Les tables et leurs droits --------------------------------------------------------------------------------------------

select is((select string_agg(c.oid::regclass::text, ',') from pg_class c
           where c.oid in ('public.school_memberships'::regclass, 'prive.school_invitations'::regclass, 'prive.journal_mandats'::regclass)
             and not c.relrowsecurity), null, 'La RLS est active sur les mandats, les invitations et le journal');
select is((select string_agg(g.table_schema || '.' || g.table_name || ':' || g.grantee || ':' || g.privilege_type, ',' order by 1)
           from information_schema.role_table_grants g
           where (g.table_schema, g.table_name) in (('public', 'school_memberships'), ('prive', 'school_invitations'), ('prive', 'journal_mandats'))
             and g.grantee in ('anon', 'authenticated', 'service_role')),
  'public.school_memberships:authenticated:SELECT', 'Un compte lit les mandats (les siens, par la RLS) ; rien d''autre pour l''API');
select is((select string_agg(p.proname, ',' order by p.proname collate "C") from pg_proc p
           where p.pronamespace = 'public'::regnamespace and has_function_privilege('authenticated', p.oid, 'execute')
             and p.proname in ('accept_school_invitation', 'cancel_school_invitation', 'invite_school_member', 'my_school_memberships', 'reinstate_school_membership', 'revoke_school_membership', 'school_invitations_of', 'school_membership_allows', 'school_membership_history', 'suspend_school_membership')),
  'accept_school_invitation,cancel_school_invitation,invite_school_member,my_school_memberships,reinstate_school_membership,revoke_school_membership,school_invitations_of,school_membership_allows,school_membership_history,suspend_school_membership',
  'Les fonctions des mandats sont ouvertes aux comptes connectés (chacune garde son accès)');
select is((select string_agg(p.proname || ':' || r, ',') from pg_proc p, unnest(array['anon', 'service_role']) r
           where p.pronamespace = 'public'::regnamespace and has_function_privilege(r, p.oid, 'execute')
             and p.proname in ('accept_school_invitation', 'cancel_school_invitation', 'invite_school_member', 'my_school_memberships', 'reinstate_school_membership', 'revoke_school_membership', 'school_invitations_of', 'school_membership_allows', 'school_membership_history', 'suspend_school_membership')),
  null, 'Ni un visiteur ni le service ne les appellent');

-- 2. Le modèle : un compte, un rôle, un périmètre ---------------------------------------------------------------------------

select throws_ok(format($$select pg_temp.ouvrir(%L, %L, null, 'tient_la_page')$$, pg_temp.c('L'), pg_temp.e(2)), '23514', null,
  'Tenir la page désigne un site');
select throws_ok(format($$select pg_temp.ouvrir(%L, %L, %L, 'responsable')$$, pg_temp.c('R'), pg_temp.e(1), pg_temp.s(21)),
  '22023', null, 'Un site doit appartenir à l''établissement du mandat');
select throws_ok(format($$select pg_temp.ouvrir(%L, 'a7000000-0000-4000-8000-00000000000f', null, 'responsable')$$, pg_temp.c('R')),
  'PT404', null, 'Un établissement inconnu ne reçoit pas de mandat');
select set_config('essai.m_rose', pg_temp.ouvrir(pg_temp.c('R'), pg_temp.e(1), pg_temp.s(11), 'responsable')::text, true);
select is((select institution_name || ' | ' || campus_name || ' | ' || status from public.school_memberships
           where id = current_setting('essai.m_rose')::uuid),
  '[Exemple] École des Palmiers | essai-palmiers | actif', 'Les noms gardés sont ceux du périmètre, au moment de l''octroi');
select throws_ok(format($$select pg_temp.ouvrir(%L, %L, %L, 'responsable')$$, pg_temp.c('R'), pg_temp.e(1), pg_temp.s(11)),
  '23505', null, 'Le même mandat de site n''est ouvert qu''une fois');
select set_config('essai.m_paul', pg_temp.ouvrir(pg_temp.c('P'), pg_temp.e(2), null, 'responsable')::text, true);
select throws_ok(format($$select pg_temp.ouvrir(%L, %L, null, 'responsable')$$, pg_temp.c('P'), pg_temp.e(2)),
  '23505', null, 'Le même mandat d''établissement non plus (un site vide compte comme une valeur)');
select throws_ok(format($$insert into public.school_memberships (account_id, institution_id, campus_id, role, status, institution_name)
                         values (%L, %L, null, 'responsable', 'suspendu', 'x')$$, pg_temp.c('Z'), pg_temp.e(1)),
  '22023', null, 'Un mandat s''ouvre actif');
select set_config('essai.m_lea', pg_temp.ouvrir(pg_temp.c('L'), pg_temp.e(2), pg_temp.s(21), 'tient_la_page')::text, true);
select set_config('essai.m_marc', pg_temp.ouvrir(pg_temp.c('M'), pg_temp.e(2), pg_temp.s(22), 'tient_la_page')::text, true);
select set_config('essai.m_rose_fleuve', pg_temp.ouvrir(pg_temp.c('R'), pg_temp.e(3), pg_temp.s(31), 'tient_la_page')::text, true);
select set_config('essai.m_remi', pg_temp.ouvrir(pg_temp.c('B'), pg_temp.e(2), pg_temp.s(21), 'responsable')::text, true);
select set_config('essai.m_zoe', pg_temp.ouvrir(pg_temp.c('Z'), pg_temp.e(1), null, 'responsable')::text, true);
select lives_ok(format($$select pg_temp.ouvrir(%L, %L, %L, 'tient_la_page')$$, pg_temp.c('R'), pg_temp.e(1), pg_temp.s(11)),
  'Un autre rôle sur le même site est un autre mandat');

-- 3. Inviter : l'administration seule, après vérification ------------------------------------------------------------------

set local role anon;
select pg_temp.qui(null);
select throws_ok(format($$select * from public.invite_school_member(%L, %L, 'site', 'responsable', 'x@exemple.test', 'appel', now(), 'Directrice')$$,
                        pg_temp.e(1), pg_temp.s(11)), '42501', null, 'Un visiteur n''invite personne');
set local role authenticated;
select pg_temp.qui(pg_temp.c('N'));
select throws_ok(format($$select * from public.invite_school_member(%L, %L, 'site', 'responsable', 'x@exemple.test', 'appel', now(), 'Directrice')$$,
                        pg_temp.e(1), pg_temp.s(11)), '42501', null, 'Un compte ordinaire n''invite personne');
select pg_temp.qui(pg_temp.c('B'));
select throws_ok(format($$select * from public.invite_school_member(%L, %L, 'site', 'responsable', 'x@exemple.test', 'appel', now(), 'Directrice')$$,
                        pg_temp.e(2), pg_temp.s(21)), '42501', null, 'Un relais actif non plus, même responsable d''un site');
select pg_temp.qui(pg_temp.c('A'));
select set_config('essai.j_nina', i.token, true), set_config('essai.i_nina', i.invitation_id::text, true),
       set_config('essai.x_nina', (i.expires_at - now())::text, true)
from public.invite_school_member(pg_temp.e(2)::uuid, pg_temp.s(22)::uuid, 'site', 'tient_la_page', '  Nina@Exemple.TEST ',
                                 'sur_place', now() - interval '2 hours', 'Secrétaire', 'Rencontre organisée par le relais') i;
select is(current_setting('essai.j_nina') ~ '^[0-9a-f]{64}$' and current_setting('essai.x_nina') = '7 days', true,
  'L''administration invite : un jeton de 64 signes, valable sept jours');
reset role;
select is((select i.email || ' | ' || i.status || ' | ' || (i.token_hash = sha256(convert_to(current_setting('essai.j_nina'), 'UTF8')))::text
                  || ' | ' || (i.created_by = pg_temp.c('A')::uuid)::text || ' | ' || i.campus_name
           from prive.school_invitations i where i.id = current_setting('essai.i_nina')::uuid),
  'nina@exemple.test | en_attente | true | true | Annexe', 'La base garde l''adresse normalisée, l''empreinte du jeton, l''auteur et le périmètre');
select is((select count(*)::int from prive.school_invitations i where i::text like '%' || current_setting('essai.j_nina') || '%'), 0,
  'Le jeton lui-même n''est écrit nulle part');
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select throws_ok(format($$select * from public.invite_school_member(%L, null, 'site', 'responsable', 'x@exemple.test', 'appel', now(), 'Directrice')$$,
                        pg_temp.e(1)), '22023', null, 'La portée se dit : « site » sans site est refusé');
select throws_ok(format($$select * from public.invite_school_member(%L, %L, 'etablissement', 'responsable', 'x@exemple.test', 'appel', now(), 'Directrice')$$,
                        pg_temp.e(1), pg_temp.s(11)), '22023', null, 'Et « etablissement » avec un site aussi');
select throws_ok(format($$select * from public.invite_school_member(%L, null, 'etablissement', 'tient_la_page', 'x@exemple.test', 'appel', now(), 'Secrétaire')$$,
                        pg_temp.e(2)), '22023', null, 'Tenir la page à l''échelle d''un établissement est refusé');
select throws_ok(format($$select * from public.invite_school_member(%L, %L, 'site', 'responsable', 'x@exemple.test', 'appel', now(), 'Directrice')$$,
                        pg_temp.e(1), pg_temp.s(21)), '22023', null, 'Un site d''un autre établissement est refusé');
select throws_ok(format($$select * from public.invite_school_member(%L, %L, 'site', 'responsable', 'pas une adresse', 'appel', now(), 'Directrice')$$,
                        pg_temp.e(1), pg_temp.s(11)), '22023', null, 'Une adresse invalide est refusée');
select throws_ok(format($$select * from public.invite_school_member(%L, %L, 'site', 'responsable', 'x@exemple.test', 'appel', now() + interval '1 day', 'Directrice')$$,
                        pg_temp.e(1), pg_temp.s(11)), '22023', null, 'Une vérification datée du futur est refusée');
select throws_ok(format($$select * from public.invite_school_member(%L, %L, 'site', 'responsable', 'x@exemple.test', 'autre', now(), 'Directrice')$$,
                        pg_temp.e(1), pg_temp.s(11)), '22023', null, 'Un canal « autre » se décrit');
select throws_ok(format($$select * from public.invite_school_member(%L, %L, 'site', 'responsable', 'x@exemple.test', 'appel', now(), 'D')$$,
                        pg_temp.e(1), pg_temp.s(11)), '22023', null, 'La fonction de la personne se note');
select throws_ok(format($$select * from public.invite_school_member(%L, %L, 'site', 'responsable', 'x@exemple.test', 'appel', now(), 'Directrice', null, 0)$$,
                        pg_temp.e(1), pg_temp.s(11)), '22023', null, 'Une invitation vaut au moins un jour');
select throws_ok(format($$select * from public.invite_school_member(%L, %L, 'site', 'tient_la_page', 'NINA@exemple.test', 'appel', now(), 'Secrétaire')$$,
                        pg_temp.e(2), pg_temp.s(22)), '23505', null, 'Une seule invitation ouverte par personne, périmètre et rôle');
select set_config('essai.i_zoe_e1', (select i.invitation_id::text from public.invite_school_member(
  pg_temp.e(1)::uuid, null, 'etablissement', 'responsable', 'nina@exemple.test', 'ecrit', now(), 'Promotrice', 'Lettre au cachet, origine vérifiée par appel') i), true);
select throws_ok(format($$select * from public.invite_school_member(%L, null, 'etablissement', 'responsable', 'nina@exemple.test', 'appel', now(), 'Promotrice')$$,
                        pg_temp.e(1)), '23505', null, 'Portée établissement comprise (un site vide compte comme une valeur)');
reset role;

-- Une invitation échue ne bloque pas la suivante : elle passe « expirée ».
insert into prive.school_invitations (token_hash, email, institution_id, campus_id, role, institution_name, campus_name,
  verified_channel, verified_at, verified_function, created_at, expires_at)
values (sha256(convert_to('echue', 'UTF8')), 'marc@exemple.test', pg_temp.e(2)::uuid, pg_temp.s(24)::uuid, 'tient_la_page', '', '',
  'appel', now() - interval '10 days', 'Secrétaire', now() - interval '10 days', now() - interval '3 days');
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select lives_ok(format($$select * from public.invite_school_member(%L, %L, 'site', 'tient_la_page', 'marc@exemple.test', 'appel', now(), 'Secrétaire')$$,
                       pg_temp.e(2), pg_temp.s(24)), 'Une invitation échue ne bloque pas la nouvelle');
reset role;
select is((select string_agg(i.status || ':' || coalesce(i.close_reason, '-'), ',' order by i.created_at) from prive.school_invitations i
           where i.email = 'marc@exemple.test'), 'expiree:échue,en_attente:-', 'L''ancienne passe « expirée », la nouvelle attend');

set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select throws_ok(format($$select public.cancel_school_invitation(%L, 'je ne veux pas')$$, current_setting('essai.i_zoe_e1')),
  '42501', null, 'Annuler une invitation : l''administration seule');
select pg_temp.qui(pg_temp.c('A'));
select throws_ok(format($$select public.cancel_school_invitation(%L, '')$$, current_setting('essai.i_zoe_e1')), '22023', null,
  'Annuler se motive');
select lives_ok(format($$select public.cancel_school_invitation(%L, 'la direction a désigné une autre personne')$$, current_setting('essai.i_zoe_e1')),
  'L''administration annule une invitation');
select throws_ok(format($$select public.cancel_school_invitation(%L, 'encore')$$, current_setting('essai.i_zoe_e1')), 'PT409', null,
  'Une invitation annulée ne s''annule pas deux fois');
select is((select string_agg(status::text || ':' || close_reason, ',') from public.school_invitations_of(pg_temp.e(1)::uuid)),
  'annulee:la direction a désigné une autre personne', 'L''administration relit les invitations d''un établissement, sans jeton');

-- 4. Ce que permettent les mandats : chacun le sien, et rien chez une autre école -------------------------------------------

select pg_temp.qui(pg_temp.c('N'));
select is((select count(*)::int from public.my_school_memberships()), 0, 'Un compte sans mandat n''en a aucun');
select is(public.school_membership_allows(pg_temp.s(11)::uuid, 'proposer_site'), false, 'Il ne peut rien sur aucun site');
select pg_temp.qui(pg_temp.c('R'));
select is(public.school_membership_allows(pg_temp.s(11)::uuid, 'proposer_site'), true, 'Rose propose sur son site (Palmiers)');
select is(public.school_membership_allows(pg_temp.s(21)::uuid, 'proposer_site'), false, 'Rien chez une autre école (Manguiers)');
select is(public.school_membership_allows(pg_temp.s(11)::uuid, 'proposer_commun'), false,
  'Une rubrique commune demande une portée établissement');
select is(public.school_membership_allows(pg_temp.s(31)::uuid, 'proposer_site'), true, 'Son second mandat, dans une autre école, vaut aussi');
select is(public.school_membership_allows(pg_temp.s(11)::uuid, 'engager_frais'), true, 'Engager les frais : ouvert au responsable (P10)');
select pg_temp.qui(pg_temp.c('P'));
select is(array[public.school_membership_allows(pg_temp.s(21)::uuid, 'proposer_site'), public.school_membership_allows(pg_temp.s(22)::uuid, 'proposer_site'),
                public.school_membership_allows(pg_temp.s(22)::uuid, 'proposer_commun')], array[true, true, true],
  'Paul, responsable de l''établissement, couvre ses sites et les rubriques communes');
select is(array[public.school_membership_allows(pg_temp.s(11)::uuid, 'proposer_site'), public.school_membership_allows(pg_temp.s(11)::uuid, 'engager_frais')],
  array[false, false], 'Rien chez une autre école, ni les frais');
select pg_temp.qui(pg_temp.c('L'));
select is(array[public.school_membership_allows(pg_temp.s(21)::uuid, 'proposer_site'), public.school_membership_allows(pg_temp.s(22)::uuid, 'proposer_site'),
                public.school_membership_allows(pg_temp.s(21)::uuid, 'proposer_commun')], array[true, false, false],
  'Léa tient la page du Centre, et seulement elle');
select throws_ok($$select public.school_membership_allows('b7000000-0000-4000-8000-000000000021', 'publier')$$, '22023', null,
  'Un geste inconnu est une erreur, pas un non');
select pg_temp.qui(pg_temp.c('R'));
select is((select string_agg(institution_name || ' / ' || coalesce(campus_name, '-') || ' / ' || role, ' ; '
                             order by institution_name collate "C", role collate "C")
           from public.my_school_memberships()),
  '[Exemple] Groupe scolaire du Fleuve / essai-fleuve / tient_la_page ; [Exemple] École des Palmiers / essai-palmiers / responsable ; [Exemple] École des Palmiers / essai-palmiers / tient_la_page',
  'Rose lit ses trois mandats, dans deux écoles');
select is((select count(*)::int from public.school_memberships), 3, 'Par la table, elle ne lit que les siens');
select throws_ok(format($$insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name)
                         values (%L, %L, %L, 'responsable', 'x', 'x')$$, pg_temp.c('R'), pg_temp.e(2), pg_temp.s(21)),
  '42501', null, 'Elle ne s''en donne pas un');
select throws_ok(format($$update public.school_memberships set status = 'actif' where id = %L$$, current_setting('essai.m_rose')),
  '42501', null, 'Ni ne réécrit le sien');
select throws_ok(format($$delete from public.school_memberships where id = %L$$, current_setting('essai.m_rose')),
  '42501', null, 'Ni ne l''efface');
select pg_temp.qui(pg_temp.c('A'));
select is((select count(*)::int from public.school_memberships where account_id::text like '00000000-0000-4000-8000-0000000007%'), 8,
  'L''administration les lit tous');
set local role anon;
select pg_temp.qui(null);
select throws_ok($$select * from public.my_school_memberships()$$, '42501', null, 'Un visiteur n''a pas de mandats à lire');
set local role authenticated;

-- 5. Un compte aux rôles multiples : relais et responsable, deux droits indépendants -----------------------------------------

select pg_temp.qui(pg_temp.c('B'));
select is(array[public.est_relais_actif(), public.school_membership_allows(pg_temp.s(21)::uuid, 'proposer_site')], array[true, true],
  'Rémi est relais actif et responsable du Centre');
reset role;
update public.relais set statut = 'suspendu' where id = pg_temp.c('B')::uuid;
set local role authenticated;
select pg_temp.qui(pg_temp.c('B'));
select is(array[public.est_relais_actif(), public.school_membership_allows(pg_temp.s(21)::uuid, 'proposer_site')], array[false, true],
  'Suspendre le relais ne touche pas son mandat');
reset role;
update public.relais set statut = 'actif' where id = pg_temp.c('B')::uuid;
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.revoke_school_membership(current_setting('essai.m_remi')::uuid, 'fin de mission à l''école');
select pg_temp.qui(pg_temp.c('B'));
select is(array[public.est_relais_actif(), public.school_membership_allows(pg_temp.s(21)::uuid, 'proposer_site')], array[true, false],
  'Retirer son mandat ne touche pas le relais');

-- 6. Les écritures de l'administration restent à l'administration --------------------------------------------------------------

select pg_temp.qui(pg_temp.c('P'));
select is(public.peut_gerer_site(pg_temp.s(21)::uuid), false, 'Un responsable d''établissement ne gère pas la fiche (peut_gerer_site)');
select throws_ok(format($$select public.attach_campus_to_institution(%L, %L)$$, pg_temp.s(22), pg_temp.e(3)), '42501', null,
  'Il ne rattache pas un site');
update public.campuses set label = 'Réécrit' where id = pg_temp.s(21)::uuid;
reset role;
select is((select label from public.campuses where id = pg_temp.s(21)::uuid), 'Centre', 'Il n''écrit pas la table des sites');
set local role authenticated;

-- 7. Suspendre, rétablir, retirer : dès l'appel suivant, session ouverte comprise ---------------------------------------------

-- La « session ouverte » de Léa : les mêmes jetons d'un bout à l'autre ; seule la table change entre deux appels.
select pg_temp.qui(pg_temp.c('L'));
select is(public.school_membership_allows(pg_temp.s(21)::uuid, 'proposer_site'), true, 'Léa, session ouverte, propose');
select pg_temp.qui(pg_temp.c('A'));
select throws_ok(format($$select public.suspend_school_membership(%L, '')$$, current_setting('essai.m_lea')), '22023', null,
  'Suspendre se motive');
select is(public.suspend_school_membership(current_setting('essai.m_lea')::uuid, 'désaccord à vérifier avec la direction')::text,
  'suspendu', 'L''administration suspend le mandat');
select pg_temp.qui(pg_temp.c('L'));
select is(array[public.school_membership_allows(pg_temp.s(21)::uuid, 'proposer_site')::text,
                (select status::text from public.my_school_memberships())], array['false', 'suspendu'],
  'Dès l''appel suivant, Léa ne peut plus rien et voit son mandat suspendu');
select pg_temp.qui(pg_temp.c('A'));
select is(public.reinstate_school_membership(current_setting('essai.m_lea')::uuid, 'la direction confirme')::text, 'actif',
  'L''administration le rétablit');
select pg_temp.qui(pg_temp.c('L'));
select is(public.school_membership_allows(pg_temp.s(21)::uuid, 'proposer_site'), true, 'Léa propose de nouveau');
select pg_temp.qui(pg_temp.c('R'));
select throws_ok(format($$select public.revoke_school_membership(%L, 'je la retire')$$, current_setting('essai.m_lea')), '42501', null,
  'Retirer un mandat : l''administration seule');
select pg_temp.qui(pg_temp.c('A'));
select is(public.revoke_school_membership(current_setting('essai.m_lea')::uuid, 'départ de l''école')::text, 'retire',
  'L''administration le retire');
select pg_temp.qui(pg_temp.c('L'));
select is(array[public.school_membership_allows(pg_temp.s(21)::uuid, 'proposer_site')::text,
                (select count(*)::text from public.my_school_memberships())], array['false', '0'],
  'Dès l''appel suivant, Léa n''a plus rien');
select pg_temp.qui(pg_temp.c('P'));
select is(public.school_membership_allows(pg_temp.s(21)::uuid, 'proposer_site'), true, 'Les autres mandats du site demeurent (Paul)');
select pg_temp.qui(pg_temp.c('A'));
select throws_ok(format($$select public.revoke_school_membership(%L, 'encore')$$, current_setting('essai.m_lea')), 'PT409', null,
  'Un mandat retiré ne se retire pas deux fois');
select throws_ok(format($$select public.reinstate_school_membership(%L, 'erreur')$$, current_setting('essai.m_lea')), 'PT409', null,
  'Ni ne se rétablit');
select public.revoke_school_membership(current_setting('essai.m_rose')::uuid, 'remplacée par une autre responsable');
select pg_temp.qui(pg_temp.c('R'));
select is(array[public.school_membership_allows(pg_temp.s(11)::uuid, 'proposer_site'), public.school_membership_allows(pg_temp.s(31)::uuid, 'proposer_site')],
  array[true, true], 'Rose, retirée comme responsable des Palmiers, y tient encore la page, et garde le Fleuve');
reset role;
select is((select string_agg(j.action || ':' || coalesce(j.reason, '-') || ':'
                             || coalesce((j.actor = pg_temp.c('A')::uuid)::text, 'maintenance'), ' > ' order by j.id)
           from prive.journal_mandats j where j.membership_id = current_setting('essai.m_lea')::uuid),
  'mandat_ouvert:-:maintenance > mandat_suspendu:désaccord à vérifier avec la direction:true > mandat_retabli:la direction confirme:true > mandat_retire:départ de l''école:true',
  'Chaque décision est au journal : quoi, pourquoi, qui');

-- 8. L'historique ne s'efface ni ne se réécrit --------------------------------------------------------------------------------

select throws_ok($$update prive.journal_mandats set reason = 'autre chose'$$, '42501', null, 'Le journal ne se réécrit pas');
select throws_ok($$delete from prive.journal_mandats$$, '42501', null, 'Ni ne s''efface');
select throws_ok($$truncate prive.journal_mandats$$, '42501', null, 'Ni ne se vide');
select throws_ok(format($$delete from public.school_memberships where id = %L$$, current_setting('essai.m_lea')), '42501', null,
  'Un mandat retiré reste (propriétaire compris)');
select throws_ok(format($$update public.school_memberships set campus_id = %L where id = %L$$, pg_temp.s(21), current_setting('essai.m_marc')),
  '42501', null, 'Un mandat ne change pas de site');
select throws_ok(format($$update public.school_memberships set status = 'actif' where id = %L$$, current_setting('essai.m_lea')),
  '42501', null, 'Un mandat retiré ne se rouvre pas en place');
select throws_ok(format($$update prive.school_invitations set email = 'autre@exemple.test' where id = %L$$, current_setting('essai.i_nina')),
  '42501', null, 'Une invitation ne change pas de personne');
select throws_ok(format($$update prive.school_invitations set status = 'en_attente', closed_at = null, closed_by = null, close_reason = null where id = %L$$,
                        current_setting('essai.i_zoe_e1')), '55000', null, 'Une invitation annulée ne se rouvre pas');

-- 9. Le périmètre suit le site ------------------------------------------------------------------------------------------------

-- 9a. Rattacher l'Annexe des Manguiers au Fleuve : le mandat de Marc et l'invitation de Nina (Annexe) tombent ensemble.
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select lives_ok(format($$select public.attach_campus_to_institution(%L, %L)$$, pg_temp.s(22), pg_temp.e(3)),
  'L''administration rattache l''Annexe au Fleuve');
reset role;
select is((select pg_temp.etat(current_setting('essai.m_marc')) || ' | ' || j.reason || ' | ' || j.institution_name
           from prive.journal_mandats j where j.membership_id = current_setting('essai.m_marc')::uuid and j.action = 'mandat_retire'),
  'retire | site_rattache_ailleurs | [Exemple] Complexe scolaire Les Manguiers',
  'Le mandat de Marc sur l''Annexe est retiré, avec l''établissement d''avant au journal');
select is((select status || ' | ' || close_reason from prive.school_invitations where id = current_setting('essai.i_nina')::uuid),
  'annulee | site_rattache_ailleurs', 'L''invitation ouverte pour l''Annexe est annulée dans la même transaction');
set local role authenticated;
select pg_temp.qui(pg_temp.c('P'));
select is(array[public.school_membership_allows(pg_temp.s(22)::uuid, 'proposer_site'), public.school_membership_allows(pg_temp.s(21)::uuid, 'proposer_site')],
  array[false, true], 'Paul ne couvre plus l''Annexe, et garde le Centre');
select pg_temp.qui(pg_temp.c('A'));
select is((select string_agg(h.action || ':' || h.institution_name, ',' order by h.at, h.action)
           from public.school_membership_history(null, pg_temp.s(22)::uuid) h where h.account_id = pg_temp.c('M')::uuid),
  'mandat_ouvert:[Exemple] Complexe scolaire Les Manguiers,mandat_retire:[Exemple] Complexe scolaire Les Manguiers',
  'L''historique du site garde son ancien établissement');

-- 9b. L'écriture directe de l'administration (l'API sur la table) suit la même règle.
reset role;
select set_config('essai.m_nina_pont', pg_temp.ouvrir(pg_temp.c('N'), pg_temp.e(2), pg_temp.s(24), 'tient_la_page')::text, true);
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
update public.campuses set institution_id = pg_temp.e(3)::uuid where id = pg_temp.s(24)::uuid;
reset role;
select is((select institution_id::text from public.campuses where id = pg_temp.s(24)::uuid), pg_temp.e(3),
  'L''administration change l''établissement d''un site par la table');
select is(pg_temp.etat(current_setting('essai.m_nina_pont')), 'retire', 'Le mandat du site tombe de même');
select is((select string_agg(status::text, ',') from prive.school_invitations where email = 'marc@exemple.test' and status = 'annulee'),
  'annulee', 'Et l''invitation ouverte pour ce site (Marc, au Pont) est annulée');

-- 9c. Fusionner un doublon : ses mandats tombent ; ceux du site gardé restent.
select set_config('essai.m_marc_doublon', pg_temp.ouvrir(pg_temp.c('M'), pg_temp.e(2), pg_temp.s(23), 'tient_la_page')::text, true);
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select lives_ok(format($$select public.merge_campuses(%L, %L)$$, pg_temp.s(23), pg_temp.s(21)), 'L''administration fusionne le doublon dans le Centre');
reset role;
select is((select pg_temp.etat(current_setting('essai.m_marc_doublon')) || ' | ' || j.reason from prive.journal_mandats j
           where j.membership_id = current_setting('essai.m_marc_doublon')::uuid and j.action = 'mandat_retire'),
  'retire | site_fusionne', 'Le mandat du doublon est retiré');
select is(pg_temp.etat(current_setting('essai.m_paul')), 'actif', 'Le mandat d''établissement reste');

-- 9d. Rattacher le seul site des Palmiers : l'établissement disparaît, ses mandats tombent, son historique reste lisible.
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select set_config('essai.i_palmiers', (select i.invitation_id::text from public.invite_school_member(
  pg_temp.e(1)::uuid, null, 'etablissement', 'responsable', 'paul@exemple.test', 'appel', now(), 'Censeur') i), true);
select is((select r ->> 'deleted_institution' from public.attach_campus_to_institution(pg_temp.s(11)::uuid, pg_temp.e(3)::uuid) r),
  pg_temp.e(1), 'Rattacher son seul site supprime l''établissement des Palmiers');
reset role;
select is((select string_agg(m.role || ':' || coalesce(m.campus_id::text, 'établissement') || ':' || m.status, ',' order by m.role, m.campus_id)
           from public.school_memberships m where m.institution_id = pg_temp.e(1)::uuid and m.status <> 'retire'), null,
  'Aucun mandat des Palmiers ne reste ouvert');
select is((select j.reason from prive.journal_mandats j where j.membership_id = current_setting('essai.m_zoe')::uuid and j.action = 'mandat_retire'),
  'etablissement_supprime', 'Celui de Zoé, à l''échelle de l''établissement, tombe avec lui');
select is((select status || ' | ' || close_reason from prive.school_invitations where id = current_setting('essai.i_palmiers')::uuid),
  'annulee | etablissement_supprime', 'Son invitation d''établissement aussi');
select set_config('essai.n_palmiers', (select count(*)::text from prive.journal_mandats j where j.institution_id = pg_temp.e(1)::uuid), true);
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is((select count(*)::text from public.school_membership_history(pg_temp.e(1)::uuid, null) h
           where h.institution_name = '[Exemple] École des Palmiers'),
  current_setting('essai.n_palmiers'), 'Son historique reste lisible, à son nom, après sa disparition');
select pg_temp.qui(pg_temp.c('R'));
select is(public.school_membership_allows(pg_temp.s(11)::uuid, 'proposer_site'), false,
  'Rose ne tient plus la page des Palmiers dans sa nouvelle école');

-- 9e. Supprimer une école pour de bon (corbeille, puis purge) : ses mandats tombent, la trace reste.
reset role;
select set_config('essai.m_paul_e4', pg_temp.ouvrir(pg_temp.c('P'), pg_temp.e(4), pg_temp.s(41), 'responsable')::text, true);
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.trash_campus(pg_temp.s(41)::uuid, 'erreur', 'fiche créée par erreur (essai)');
select pg_temp.qui(pg_temp.c('P'));
select is(public.school_membership_allows(pg_temp.s(41)::uuid, 'proposer_site'), false, 'Une école à la corbeille ne permet rien');
select pg_temp.qui(pg_temp.c('A'));
select lives_ok(format($$select public.purge_campus(%L)$$, pg_temp.s(41)), 'L''administration la supprime pour de bon');
reset role;
select is((select pg_temp.etat(current_setting('essai.m_paul_e4')) || ' | ' || j.reason || ' | ' || j.institution_name
           from prive.journal_mandats j where j.membership_id = current_setting('essai.m_paul_e4')::uuid and j.action = 'mandat_retire'),
  'retire | site_supprime | [Exemple] École à supprimer', 'Le mandat est retiré, la trace garde le nom');

-- 9f. Ce qui reste ouvert est cohérent : chaque mandat ou invitation ouvert désigne un site actif de son établissement.
select is((select count(*)::int from public.school_memberships m
           where m.status <> 'retire' and m.campus_id is not null and not exists (
             select 1 from public.campuses c where c.id = m.campus_id and c.institution_id = m.institution_id)), 0,
  'Aucun mandat ouvert ne désigne un site d''un autre établissement');
select is((select count(*)::int from prive.school_invitations i
           where i.status = 'en_attente' and ((i.campus_id is not null and not exists (
             select 1 from public.campuses c where c.id = i.campus_id and c.institution_id = i.institution_id))
             or not exists (select 1 from public.institutions e where e.id = i.institution_id))), 0,
  'Aucune invitation ouverte non plus');

-- 10. Une adresse de connexion non confirmée n'accepte rien ------------------------------------------------------------------

-- Nina n'a ici qu'un profil : aucune identité confirmée (sur la base restaurée sans Supabase, aucun serveur d'identité).
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select set_config('essai.j_nina2', (select i.token from public.invite_school_member(
  pg_temp.e(3)::uuid, pg_temp.s(31)::uuid, 'site', 'tient_la_page', 'nina@exemple.test', 'appel', now(), 'Secrétaire') i), true);
select pg_temp.qui(pg_temp.c('N'));
select throws_ok(format($$select * from public.accept_school_invitation(%L)$$, current_setting('essai.j_nina2')), '42501',
  'Votre adresse de connexion n''est pas confirmée : l''invitation ne peut pas être vérifiée.',
  'Sans adresse de connexion confirmée, une invitation ne s''accepte pas');
reset role;
select is((select status::text from prive.school_invitations where token_hash = sha256(convert_to(current_setting('essai.j_nina2'), 'UTF8'))),
  'en_attente', 'Elle reste en attente, pour la bonne personne');

select * from finish();
rollback;
