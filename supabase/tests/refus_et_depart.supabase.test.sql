-- Lot B des retours du 03/12 : refuser une invitation, quitter une école. Avec le serveur d'identité (`.supabase.test.sql`) :
-- l'adresse confirmée décide qui refuse. Le refus clôt l'invitation (rejouable, plus de courrier, plus d'acceptation) ;
-- le départ retire tous les mandats de l'établissement, suspendus compris (rejouable, refusé à toute autre identité) ; une
-- invitation acceptée ne rouvre pas l'accès quitté ; les propositions continuent leur relecture ; le dernier responsable
-- parti signale l'école à NTanova, jusqu'au prochain responsable vérifié. Les gestes simultanés :
-- `refus_et_depart_concurrence.supabase.test.sql`. Données fictives.

begin;
create extension if not exists pgtap with schema extensions;
select plan(65);

create function pg_temp.qui(p_sub text) returns void language sql as $$
  select set_config('request.jwt.claims',
    case when p_sub is null then '' else json_build_object('sub', p_sub, 'role', 'authenticated')::text end, true);
$$;
-- d1 Ada (administration), a1 Rose, a2 tiers, a3 Paul, a4 Zoé, a5 Marc (adresse non confirmée).
create function pg_temp.c(p text) returns text language sql immutable as $$ select '00000000-0000-4000-8000-000000b500' || p $$;
create function pg_temp.e(p int) returns text language sql immutable as $$ select 'a5000000-0000-4000-8000-00000000000' || p $$;
create function pg_temp.s(p int) returns text language sql immutable as $$ select 'b5000000-0000-4000-8000-0000000000' || p $$;
create function pg_temp.inviter(p_inst int, p_campus int, p_role text, p_email text) returns text language sql as $$
  select i.token from public.invite_school_member(pg_temp.e(p_inst)::uuid, pg_temp.s(p_campus)::uuid,
    case when p_campus is null then 'etablissement' else 'site' end, p_role, p_email, 'appel', now() - interval '1 hour',
    'Directrice', null, 7, null) i;
$$;
create function pg_temp.id_du_jeton(p text) returns uuid language sql security definer as $$
  select id from prive.school_invitations where token_hash = sha256(convert_to(p, 'UTF8'));
$$;
create function pg_temp.invitation(p text) returns prive.school_invitations language sql security definer as $$
  select * from prive.school_invitations where token_hash = sha256(convert_to(p, 'UTF8'));
$$;
create function pg_temp.journal(p_action text, p_compte text) returns int language sql security definer as $$
  select count(*)::int from prive.journal_mandats where action = p_action and account_id is not distinct from p_compte::uuid;
$$;
create function pg_temp.version(p uuid) returns integer language sql security definer as $$
  select row_version from prive.page_proposals where id = p;
$$;
create function pg_temp.base(p_campus text) returns jsonb language sql security definer as $$
  select prive.base_de_rubrique(c, 'horaires') from public.campuses c where c.id = p_campus::uuid;
$$;

-- Mise en place (propriétaire) ------------------------------------------------------------------------------------------

select public.register_account(pg_temp.c('d1')::uuid, 'Ada');
insert into prive.admins (id) values (pg_temp.c('d1')::uuid);
insert into auth.users (id, email, aud, role, email_confirmed_at) values
  (pg_temp.c('a1')::uuid, 'rose@exemple.test', 'authenticated', 'authenticated', now()),
  (pg_temp.c('a2')::uuid, 'tiers@exemple.test', 'authenticated', 'authenticated', now()),
  (pg_temp.c('a3')::uuid, 'paul@exemple.test', 'authenticated', 'authenticated', now()),
  (pg_temp.c('a4')::uuid, 'zoe@exemple.test', 'authenticated', 'authenticated', now()),
  (pg_temp.c('a5')::uuid, 'marc@exemple.test', 'authenticated', 'authenticated', null);
select public.register_account(pg_temp.c('a3')::uuid, 'Paul');
update public.profiles set display_name = 'Paul' where id = pg_temp.c('a3')::uuid;
insert into public.institutions (id, name, kind) values
  (pg_temp.e(1)::uuid, '[Exemple] Collège des Palmiers', 'privee'),
  (pg_temp.e(2)::uuid, '[Exemple] Lycée des Manguiers', 'privee');
insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, 'publiee'
from (values
  (pg_temp.s(11), pg_temp.e(1), 'essai-b-centre', 'Centre'),
  (pg_temp.s(12), pg_temp.e(1), 'essai-b-annexe', 'Annexe'),
  (pg_temp.s(21), pg_temp.e(2), 'essai-b-manguiers', null)
) v(id, inst, slug, label)
cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;
-- Une invitation déjà échue, sans avoir été marquée (créée il y a dix jours pour une semaine).
insert into prive.school_invitations (token_hash, email, institution_id, campus_id, role, institution_name, campus_name,
  verified_channel, verified_at, verified_function, created_at, expires_at)
values (sha256(convert_to(repeat('e', 64), 'UTF8')), 'rose@exemple.test', pg_temp.e(1)::uuid, pg_temp.s(12)::uuid,
  'tient_la_page', '', '', 'appel', now() - interval '10 days', 'Secrétaire', now() - interval '10 days',
  now() - interval '3 days');

set local role authenticated;
select pg_temp.qui(pg_temp.c('d1'));
select set_config('essai.j_rose', pg_temp.inviter(1, 11, 'responsable', 'rose@exemple.test'), true);
select set_config('essai.j_paul_c', pg_temp.inviter(1, 11, 'responsable', 'paul@exemple.test'), true);
select set_config('essai.j_paul_a', pg_temp.inviter(1, 12, 'tient_la_page', 'paul@exemple.test'), true);
select set_config('essai.j_paul_m', pg_temp.inviter(2, 21, 'responsable', 'paul@exemple.test'), true);
select set_config('essai.j_zoe', pg_temp.inviter(2, null, 'responsable', 'zoe@exemple.test'), true);
select set_config('essai.j_marc', pg_temp.inviter(1, 12, 'tient_la_page', 'marc@exemple.test'), true);
reset role;
select set_config('essai.i_rose', pg_temp.id_du_jeton(current_setting('essai.j_rose'))::text, true);

-- 1. Refuser : seul le destinataire, à son adresse confirmée -----------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(null);
select throws_ok(format($$select public.decline_my_school_invitation(%L)$$, current_setting('essai.i_rose')), '42501',
  'Connectez-vous d''abord.', 'Sans connexion, on ne refuse rien');
select pg_temp.qui(pg_temp.c('a2'));
select throws_ok(format($$select public.decline_my_school_invitation(%L)$$, current_setting('essai.i_rose')), 'PT404',
  'Cette invitation n''existe pas pour ce compte.', 'Une autre identité ne refuse pas l''invitation de Rose par son identifiant');
select throws_ok(format($$select public.decline_school_invitation(%L)$$, current_setting('essai.j_rose')), '42501',
  'Cette invitation est nominative : connectez-vous avec l''adresse qui l''a reçue.', 'Ni avec le lien transféré');
select pg_temp.qui(pg_temp.c('a5'));
select throws_ok(format($$select public.decline_school_invitation(%L)$$, current_setting('essai.j_marc')), '42501',
  'Votre adresse de connexion n''est pas confirmée : l''invitation ne peut pas être vérifiée.',
  'Une adresse non confirmée ne refuse pas, même son invitation');
select throws_ok($$select public.decline_school_invitation('pas-un-jeton')$$, 'PT404', null, 'Un lien mal formé n''existe pas');
reset role;
select is((pg_temp.invitation(current_setting('essai.j_rose'))).status::text, 'en_attente', 'Rien n''a changé pour Rose');

set local role authenticated;
select pg_temp.qui(pg_temp.c('a1'));
select is(public.decline_my_school_invitation(current_setting('essai.i_rose')::uuid)::text, 'refusee', 'Rose refuse son invitation');
select is(public.decline_my_school_invitation(current_setting('essai.i_rose')::uuid)::text, 'refusee',
  'Un double appui rend le même refus');
select is(public.decline_school_invitation(current_setting('essai.j_rose'))::text, 'refusee',
  'Par le lien de secours aussi, sans rien réécrire');
select is((select count(*)::int from public.my_school_invitations() where invitation_id = current_setting('essai.i_rose')::uuid), 0,
  'L''invitation refusée n''est plus dans « Mon compte »');
select throws_ok(format($$select * from public.accept_my_school_invitation(%L)$$, current_setting('essai.i_rose')), 'PT410',
  'Cette invitation a été refusée : demandez-en une nouvelle à NTanova.', 'Refusée, elle ne s''accepte plus');
select throws_ok(format($$select * from public.accept_school_invitation(%L)$$, current_setting('essai.j_rose')), 'PT410', null,
  'Ni par le lien');
select throws_ok(format($$select * from public.preview_school_invitation(%L)$$, current_setting('essai.j_rose')), 'PT410', null,
  'Son aperçu dit qu''elle n''est plus valable');
reset role;
select is((select status || ' | ' || (closed_by = pg_temp.c('a1')::uuid) || ' | ' || (closed_at is not null) || ' | ' || coalesce(close_reason, '—')
           from pg_temp.invitation(current_setting('essai.j_rose'))),
  'refusee | true | true | —', 'Close côté serveur : son auteur, son moment, sans justification');
select is(pg_temp.journal('invitation_refusee', pg_temp.c('a1')), 1, 'Le journal garde un seul refus, au nom de Rose');
select is((select actor::text from prive.journal_mandats where action = 'invitation_refusee'), pg_temp.c('a1'),
  'Écrit par Rose elle-même');
select is((select m.state from prive.school_invitation_mails m where m.invitation_id = current_setting('essai.i_rose')::uuid),
  'sans_objet', 'Le courrier pas encore parti ne partira pas');
select is((select count(*)::int from jsonb_array_elements(prive.claim_school_invitation_mails_at(20, now()) -> 'mails') m
           where m ->> 'email' = 'rose@exemple.test'), 0, 'Le service ne le réserve pas');

set local role authenticated;
select pg_temp.qui(pg_temp.c('d1'));
select throws_ok(format($$select public.resend_school_invitation(%L)$$, current_setting('essai.i_rose')), 'PT409', null,
  'L''administration ne relance plus une invitation refusée');
select is((select status::text from public.school_invitations_of(pg_temp.e(1)::uuid)
           where invitation_id = current_setting('essai.i_rose')::uuid), 'refusee', 'L''administration lit « refusée »');
select is((select count(*)::int from public.school_membership_history(pg_temp.e(1)::uuid, null) where action = 'invitation_refusee'),
  1, 'L''historique de l''établissement dit le refus');
select throws_ok(format($$select public.cancel_school_invitation(%L, 'erreur')$$, current_setting('essai.i_rose')), 'PT409', null,
  'Une invitation refusée ne s''annule plus');

-- 2. Refuser : expirée, annulée, déjà acceptée -------------------------------------------------------------------------------

select pg_temp.qui(pg_temp.c('a1'));
select throws_ok(format($$select public.decline_school_invitation(%L)$$, repeat('e', 64)), 'PT410',
  'Cette invitation a expiré : demandez-en une nouvelle à NTanova.', 'Une invitation échue ne se refuse pas : elle a expiré');
select pg_temp.qui(pg_temp.c('d1'));
select set_config('essai.j_rose2', pg_temp.inviter(1, 11, 'responsable', 'rose@exemple.test'), true);
select lives_ok(format($$select public.cancel_school_invitation(%L, 'erreur de saisie')$$,
                       (select invitation_id from public.school_invitations_of(pg_temp.e(1)::uuid)
                        where email = 'rose@exemple.test' and status = 'en_attente' and not expired)),
  'Après un refus, NTanova peut inviter à nouveau (puis annule ici)');
select pg_temp.qui(pg_temp.c('a1'));
select throws_ok(format($$select public.decline_school_invitation(%L)$$, current_setting('essai.j_rose2')), 'PT410',
  'Cette invitation a été annulée.', 'Une invitation annulée ne se refuse pas');
select pg_temp.qui(pg_temp.c('a3'));
select ok((select count(*) = 1 from public.accept_school_invitation(current_setting('essai.j_paul_c'))), 'Paul accepte le Centre');
select throws_ok(format($$select public.decline_school_invitation(%L)$$, current_setting('essai.j_paul_c')), 'PT409',
  'Vous avez déjà accepté cette invitation : pour rendre cet accès, quittez l''école.',
  'Une invitation acceptée ne se refuse plus : on quitte l''école');
select ok((select count(*) = 1 from public.accept_school_invitation(current_setting('essai.j_paul_a'))), 'Paul accepte l''Annexe');
select ok((select count(*) = 1 from public.accept_school_invitation(current_setting('essai.j_paul_m'))), 'Paul accepte les Manguiers');
select pg_temp.qui(pg_temp.c('a4'));
select ok((select count(*) = 1 from public.accept_school_invitation(current_setting('essai.j_zoe'))), 'Zoé accepte les Manguiers');

-- 3. Quitter une école : tous les mandats de l'établissement, suspendus compris ----------------------------------------------

reset role;
select set_config('essai.m_annexe', (select id::text from public.school_memberships
  where account_id = pg_temp.c('a3')::uuid and campus_id = pg_temp.s(12)::uuid), true);
set local role authenticated;
select pg_temp.qui(pg_temp.c('d1'));
select is(public.suspend_school_membership(current_setting('essai.m_annexe')::uuid, 'à vérifier')::text, 'suspendu',
  'NTanova suspend l''accès de Paul à l''Annexe');
-- Paul propose une correction sur le Centre avant de partir.
select pg_temp.qui(pg_temp.c('a3'));
select is((select status::text from public.submit_page_proposal('c5000000-0000-4000-8000-000000000001', pg_temp.s(11)::uuid,
            'horaires', pg_temp.base(pg_temp.s(11)), jsonb_build_object('shifts', jsonb_build_array('matin')))),
  'envoyee', 'Paul envoie une correction des horaires du Centre');

select pg_temp.qui(null);
select throws_ok(format($$select * from public.leave_school(%L)$$, pg_temp.e(1)), '42501', null, 'Sans connexion, on ne quitte rien');
select pg_temp.qui(pg_temp.c('a2'));
select throws_ok(format($$select * from public.leave_school(%L)$$, pg_temp.e(1)), 'PT404',
  'Aucun accès à cette école pour ce compte.', 'Une autre identité ne quitte rien à la place de Paul');
reset role;
select is((select count(*)::int from public.school_memberships where account_id = pg_temp.c('a3')::uuid and status <> 'retire'), 3,
  'Les trois accès de Paul sont intacts');

set local role authenticated;
select pg_temp.qui(pg_temp.c('a3'));
select is((select institution_name || ' | ' || memberships_closed || ' | ' || already_left || ' | ' || takeover
           from public.leave_school(pg_temp.e(1)::uuid)),
  '[Exemple] Collège des Palmiers | 2 | false | true', 'Paul quitte les Palmiers : ses deux accès, l''école signalée');
select is((select string_agg(institution_name, ',') from public.my_school_memberships()), '[Exemple] Lycée des Manguiers',
  'Son autre école reste ouverte');
select is((select institution_name || ' | ' || memberships_closed || ' | ' || already_left || ' | ' || takeover
           from public.leave_school(pg_temp.e(1)::uuid)),
  '[Exemple] Collège des Palmiers | 0 | true | true', 'Un double appui rend le même départ, sans rien refaire');
select is(public.school_membership_allows(pg_temp.s(11)::uuid, 'proposer_site'), false, 'Le Centre ne lui permet plus rien');
select throws_ok(format($$select * from public.submit_page_proposal('c5000000-0000-4000-8000-000000000002', %L, 'horaires', %L, %L)$$,
                        pg_temp.s(11), pg_temp.base(pg_temp.s(11)), jsonb_build_object('shifts', jsonb_build_array('soir'))),
  '42501', null, 'La page restée ouverte ne propose plus rien : le serveur refuse dès le départ');
select throws_ok(format($$select * from public.accept_school_invitation(%L)$$, current_setting('essai.j_paul_c')), '42501',
  'Cette invitation a déjà servi.', 'L''invitation déjà acceptée ne rouvre pas l''accès quitté');
select throws_ok(format($$select * from public.accept_my_school_invitation(%L)$$, pg_temp.id_du_jeton(current_setting('essai.j_paul_a'))),
  '42501', null, 'Ni celle de l''accès suspendu');
reset role;
select is((select string_agg(status || ':' || coalesce(campus_id::text, '-'), ',' order by campus_id)
           from public.school_memberships where account_id = pg_temp.c('a3')::uuid and institution_id = pg_temp.e(1)::uuid),
  'retire:' || pg_temp.s(11) || ',retire:' || pg_temp.s(12), 'Les deux accès sont retirés, le suspendu compris');
select is(pg_temp.journal('mandat_quitte', pg_temp.c('a3')), 2, 'Le journal garde un départ par accès, une fois');
select is((select string_agg(distinct actor::text || ' ' || reason || ' ' || coalesce(campus_name, '-'), ',')
           from prive.journal_mandats where action = 'mandat_quitte' and campus_id = pg_temp.s(12)::uuid),
  pg_temp.c('a3') || ' quitté par le titulaire Annexe', 'Auteur, motif et périmètre de chaque départ');
select is(pg_temp.journal('ecole_a_reprendre', pg_temp.c('a3')), 1, 'Et le signalement, une fois');
select is((select status::text from prive.page_proposals where id = 'c5000000-0000-4000-8000-000000000001'), 'envoyee',
  'La correction déjà envoyée attend toujours sa relecture');

-- 4. NTanova voit l'école à reprendre, et la relecture continue ---------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('a3'));
select throws_ok($$select * from public.school_takeovers()$$, '42501', null, 'Un compte ordinaire ne lit pas les écoles à reprendre');
select pg_temp.qui(pg_temp.c('d1'));
select is((select institution_name || ' | ' || left_by_name || ' | ' || (campus_id is not null) from public.school_takeovers()),
  '[Exemple] Collège des Palmiers | Paul | true', 'L''administration voit l''école à reprendre, qui est parti, et un site à ouvrir');
select is((select status::text from public.decide_page_proposal('c5000000-0000-4000-8000-000000000001',
            pg_temp.version('c5000000-0000-4000-8000-000000000001'), 'preciser',
            'Quel est l''horaire du samedi ?')),
  'precision_demandee', 'NTanova relit la correction de Paul comme après un retrait');
select throws_ok(format($$select public.close_school_takeover(%L, 'ok')$$, pg_temp.e(1)), '22023', null,
  'Clore à la main demande une note');

-- 5. Pas de signalement quand un autre responsable reste ; clos par le prochain responsable -------------------------------------

select pg_temp.qui(pg_temp.c('a3'));
select is((select memberships_closed || ' | ' || takeover from public.leave_school(pg_temp.e(2)::uuid)), '1 | false',
  'Paul quitte les Manguiers, où Zoé reste responsable : pas de signalement');
select is((select count(*)::int from public.my_school_memberships()), 0, 'Paul n''a plus aucun accès ; son compte reste');
select pg_temp.qui(pg_temp.c('d1'));
select set_config('essai.j_rose3', pg_temp.inviter(1, null, 'responsable', 'rose@exemple.test'), true);
select pg_temp.qui(pg_temp.c('a1'));
select ok((select count(*) = 1 from public.accept_school_invitation(current_setting('essai.j_rose3'))),
  'Rose, invitée à nouveau après vérification, accepte');
select pg_temp.qui(pg_temp.c('d1'));
select is((select count(*)::int from public.school_takeovers()), 0, 'Le nouveau responsable clôt le signalement');
select is(public.close_school_takeover(pg_temp.e(1)::uuid, 'Déjà repris'), false, 'Clore un signalement déjà clos ne fait rien');
select set_config('essai.j_paul2', pg_temp.inviter(1, 12, 'tient_la_page', 'paul@exemple.test'), true);
select pg_temp.qui(pg_temp.c('a3'));
select isnt((select membership_id::text from public.accept_school_invitation(current_setting('essai.j_paul2'))), current_setting('essai.m_annexe'),
  'Revenir : une invitation valable, une nouvelle acceptation, un accès neuf');
reset role;
select is(pg_temp.journal('ecole_reprise', pg_temp.c('a1')), 1, 'Le journal dit la reprise, par le nouveau responsable');
select is((select resolution from prive.school_takeovers where institution_id = pg_temp.e(1)::uuid), 'nouveau_responsable',
  'Et le signalement garde comment il a été clos');

-- 6. Un retrait par NTanova reste un retrait ; les droits -----------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('d1'));
select is(public.revoke_school_membership((select id from public.school_memberships where account_id = pg_temp.c('a4')::uuid),
  'départ signalé')::text, 'retire', 'NTanova retire l''accès de Zoé');
reset role;
select is(pg_temp.journal('mandat_retire', pg_temp.c('a4')) || ' ' || pg_temp.journal('mandat_quitte', pg_temp.c('a4')), '1 0',
  'Un retrait par NTanova ne se lit pas comme un départ');
select is((select count(*)::int from prive.school_takeovers where institution_id = pg_temp.e(2)::uuid), 0,
  'Ni ne signale l''école : NTanova l''a décidé elle-même');
select is((select string_agg(p.proname, ',' order by p.proname) from pg_proc p
           where p.pronamespace = 'public'::regnamespace and has_function_privilege('anon', p.oid, 'execute')
             and p.proname in ('decline_my_school_invitation', 'decline_school_invitation', 'leave_school', 'school_takeovers',
                               'close_school_takeover')), null, 'Un visiteur n''exécute aucun de ces gestes');
select is((select string_agg(p.proname || ':' || r, ',') from pg_proc p, unnest(array['anon', 'authenticated', 'service_role']) r
           where p.pronamespace = 'prive'::regnamespace and has_function_privilege(r, p.oid, 'execute')
             and p.proname in ('refuser_invitation', 'journal_reprise', 'reprise_par_un_responsable')), null,
  'Les corps privés ne sont exécutables par aucun rôle de l''API');
select throws_ok($$delete from prive.school_takeovers$$, '42501', null, 'Les signalements ne s''effacent pas');

select * from finish();
rollback;
