-- Retours d'essai du 02/12, session 3 : l'invitation part par courrier, se retrouve dans « Mon compte », s'accepte par son
-- identifiant avec les mêmes refus que le lien à jeton, et l'administration relance un envoi échoué sans doubler le mandat.
-- Avec le serveur d'identité (`.supabase.test.sql`). Données fictives.

begin;
create extension if not exists pgtap with schema extensions;
select plan(44);

create function pg_temp.qui(p_sub text) returns void language sql as $$
  select set_config('request.jwt.claims',
    case when p_sub is null then '' else json_build_object('sub', p_sub, 'role', 'authenticated')::text end, true);
$$;
create function pg_temp.c(p text) returns text language sql immutable as $$
  select '00000000-0000-4000-8000-0000000007' || p;
$$;
create function pg_temp.inviter(p_campus text, p_role text, p_email text, p_origin text default null) returns text language sql as $$
  select i.token from public.invite_school_member('a7000000-0000-4000-8000-000000000001'::uuid, p_campus::uuid,
    case when p_campus is null then 'etablissement' else 'site' end, p_role, p_email, 'appel', now() - interval '1 hour',
    'Directrice', null, 7, p_origin) i;
$$;
create function pg_temp.courrier(p_email text) returns prive.school_invitation_mails language sql as $$
  select m.* from prive.school_invitation_mails m join prive.school_invitations i on i.id = m.invitation_id
  where i.email = p_email order by i.created_at desc limit 1;
$$;

-- Mise en place (propriétaire) ------------------------------------------------------------------------------------------

select public.register_account(pg_temp.c('d1')::uuid, 'Ada');
insert into prive.admins (id) values (pg_temp.c('d1')::uuid);
insert into auth.users (id, email, aud, role, email_confirmed_at) values
  (pg_temp.c('a1')::uuid, 'rose@exemple.test', 'authenticated', 'authenticated', now()),
  (pg_temp.c('a2')::uuid, 'tiers@exemple.test', 'authenticated', 'authenticated', now()),
  (pg_temp.c('a3')::uuid, 'paul@exemple.test', 'authenticated', 'authenticated', null);
insert into public.institutions (id, name, kind) values
  ('a7000000-0000-4000-8000-000000000001', '[Exemple] Collège des Palmiers', 'privee');
insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
select v.id::uuid, 'a7000000-0000-4000-8000-000000000001'::uuid, v.slug, d.id, 'admin', v.label, 'publiee'
from (values
  ('b7000000-0000-4000-8000-000000000011', 'essai-cour-centre', 'Centre'),
  ('b7000000-0000-4000-8000-000000000012', 'essai-cour-annexe', 'Annexe')
) v(id, slug, label)
cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;
update prive.reglages_vitrine set origine_publique = 'https://ntanova.com' where seul;

-- Inviter met le courrier en file, sans jeton ---------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('d1'));
select set_config('essai.j_rose', pg_temp.inviter('b7000000-0000-4000-8000-000000000011', 'responsable', 'rose@exemple.test',
                                                  'https://essai.ntanova.com'), true);
select set_config('essai.j_paul', pg_temp.inviter('b7000000-0000-4000-8000-000000000012', 'tient_la_page', 'paul@exemple.test',
                                                  'https://ailleurs.exemple.test'), true);
reset role;
select is((pg_temp.courrier('rose@exemple.test')).state || ' | ' || (pg_temp.courrier('rose@exemple.test')).origin,
  'a_envoyer | https://essai.ntanova.com', 'L''invitation créée met son courrier en file, avec l''origine d''où l''on invite');
select is((pg_temp.courrier('paul@exemple.test')).origin, 'https://ntanova.com',
  'Une origine inconnue n''est jamais citée : le courrier cite l''origine publique réglée');
select is(current_setting('ntanova.origine_invitation', true), '', 'L''origine du geste ne reste pas dans la transaction');

-- « Mon compte » : la bonne personne voit son invitation, personne d'autre ---------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('a1'));
select is((select institution_name || ' | ' || campus_name || ' | ' || role from public.my_school_invitations()),
  '[Exemple] Collège des Palmiers | Centre | responsable', 'Rose voit l''établissement, le site et le rôle de son invitation');
select set_config('essai.i_rose', (select invitation_id::text from public.my_school_invitations()), true);
select pg_temp.qui(pg_temp.c('a2'));
select is((select count(*)::int from public.my_school_invitations()), 0, 'Une tierce personne ne voit aucune invitation');
select throws_ok(format($$select * from public.accept_my_school_invitation(%L)$$, current_setting('essai.i_rose')), 'PT404',
  'Cette invitation n''existe pas pour ce compte.', 'Ni ne l''accepte en connaissant son identifiant');
select throws_ok(format($$select * from public.preview_school_invitation(%L)$$, current_setting('essai.j_rose')), '42501',
  'Cette invitation est nominative : connectez-vous avec l''adresse qui l''a reçue.',
  'Avec le lien transféré, elle n''apprend ni l''établissement ni le site');
select pg_temp.qui(pg_temp.c('a3'));
select is((select count(*)::int from public.my_school_invitations()), 0, 'Une adresse non confirmée ne lit aucune invitation, même la sienne');
select throws_ok(format($$select * from public.preview_school_invitation(%L)$$, current_setting('essai.j_paul')), '42501',
  'Votre adresse de connexion n''est pas confirmée : l''invitation ne peut pas être vérifiée.', 'Ni par le lien');
select pg_temp.qui(null);
select is((select count(*)::int from public.my_school_invitations()), 0, 'Sans connexion, rien');
select throws_ok($$select * from public.accept_my_school_invitation(gen_random_uuid())$$, '42501', 'Connectez-vous d''abord.',
  'Sans connexion, aucune acceptation');

-- Le lien à jeton montre avant d'accepter -------------------------------------------------------------------------------

select pg_temp.qui(pg_temp.c('a1'));
select is((select institution_name || ' | ' || campus_name || ' | ' || role || ' | ' || accepted::text
           from public.preview_school_invitation(current_setting('essai.j_rose'))),
  '[Exemple] Collège des Palmiers | Centre | responsable | false', 'Le lien montre l''invitation à la bonne adresse, sans rien ouvrir');
select is((select count(*)::int from public.my_school_memberships()), 0, 'Regarder n''ouvre aucun droit');
select throws_ok($$select * from public.preview_school_invitation(repeat('ab', 32))$$, 'PT404', null, 'Un jeton inconnu : PT404');

-- Accepter par l'identifiant : une fois, comme par le lien -------------------------------------------------------------

select is((select role || ' | ' || status from public.accept_my_school_invitation(current_setting('essai.i_rose')::uuid)),
  'responsable | actif', 'Rose accepte depuis « Mon compte » : le mandat s''ouvre');
select set_config('essai.m_rose', (select membership_id::text from public.my_school_memberships()), true);
select is((select membership_id::text from public.accept_my_school_invitation(current_setting('essai.i_rose')::uuid)),
  current_setting('essai.m_rose'), 'Accepter de nouveau rend le même mandat');
select is((select membership_id::text from public.accept_school_invitation(current_setting('essai.j_rose'))),
  current_setting('essai.m_rose'), 'L''ancien lien à jeton de la même invitation rend aussi ce mandat');
select is((select count(*)::int from public.my_school_memberships()), 1, 'Un seul mandat');
select is((select count(*)::int from public.my_school_invitations()), 0, 'L''invitation acceptée ne s''affiche plus');
select is((select accepted from public.preview_school_invitation(current_setting('essai.j_rose'))), true,
  'Le lien déjà accepté par elle le dit, sans refus');
select pg_temp.qui(pg_temp.c('a2'));
select throws_ok(format($$select * from public.preview_school_invitation(%L)$$, current_setting('essai.j_rose')), '42501',
  'Cette invitation a déjà servi.', 'Pour un autre, le lien a déjà servi');

-- Le service : réserver, marquer, plafonner -----------------------------------------------------------------------------

reset role;
select is((select string_agg(r, ',') from unnest(array['anon', 'authenticated']) r
           where has_function_privilege(r, 'public.claim_school_invitation_mails(integer)', 'execute')
              or has_function_privilege(r, 'public.report_school_invitation_mail(uuid, text)', 'execute')), null,
  'Ni un visiteur ni un compte ne réservent ou ne marquent un courrier');
select is(has_function_privilege('service_role', 'public.my_school_invitations()', 'execute'), false,
  'Le service ne lit pas les invitations d''un compte');
set local role service_role;
select set_config('essai.r1', public.claim_school_invitation_mails(20)::text, true);
reset role;
select is((select string_agg(m ->> 'email', ',') from jsonb_array_elements(current_setting('essai.r1')::jsonb -> 'mails') m),
  'paul@exemple.test', 'Le courrier d''une invitation acceptée ne part pas ; celui de Paul est réservé');
select is((pg_temp.courrier('rose@exemple.test')).state, 'sans_objet', 'Celui de Rose est sans objet');
select is((select string_agg(k, ',' order by k) from jsonb_array_elements(current_setting('essai.r1')::jsonb -> 'mails') m,
           jsonb_object_keys(m) k),
  'campus,email,expires_at,institution,lease,message_id,origin,role', 'Le service reçoit ce que dit le courrier, jamais le jeton');
select is((select (m ->> 'institution') || ' | ' || (m ->> 'campus') || ' | ' || (m ->> 'role') || ' | ' || (m ->> 'origin')
           from jsonb_array_elements(current_setting('essai.r1')::jsonb -> 'mails') m),
  '[Exemple] Collège des Palmiers | Annexe | tient_la_page | https://ntanova.com', 'Avec les noms d''aujourd''hui et l''origine citée');
set local role service_role;
select is(public.report_school_invitation_mail(
  ((current_setting('essai.r1')::jsonb -> 'mails' -> 0 ->> 'lease'))::uuid, 'refus_definitif'), true, 'Le service marque le refus');
select is(public.report_school_invitation_mail(
  ((current_setting('essai.r1')::jsonb -> 'mails' -> 0 ->> 'lease'))::uuid, 'envoyee'), false, 'Un bail ne vaut qu''une fois');
reset role;

-- L'administration : quatre états, et la relance sans second mandat ----------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('d1'));
select is((select string_agg(email || ':' || status || ':' || coalesce(mail_state, '-') || ':' || coalesce(mail_error, '-'), ',' order by email)
           from public.school_invitations_of('a7000000-0000-4000-8000-000000000001')),
  'paul@exemple.test:en_attente:echec:refus_definitif,rose@exemple.test:acceptee:sans_objet:-',
  'L''administration lit l''état de l''invitation et celui de son courrier');
select set_config('essai.i_paul', (select invitation_id::text from public.school_invitations_of('a7000000-0000-4000-8000-000000000001')
                                   where email = 'paul@exemple.test'), true);
select is(public.resend_school_invitation(current_setting('essai.i_paul')::uuid), 'a_envoyer', 'Un envoi échoué se relance');
select throws_ok(format($$select public.resend_school_invitation(%L)$$, current_setting('essai.i_paul')), 'PT409',
  'Ce courrier attend déjà son envoi.', 'Pas deux fois de suite pendant qu''il attend');
select throws_ok(format($$select public.resend_school_invitation(%L)$$, current_setting('essai.i_rose')), 'PT409', null,
  'Une invitation acceptée ne se renvoie pas');
select pg_temp.qui(pg_temp.c('a2'));
select throws_ok(format($$select public.resend_school_invitation(%L)$$, current_setting('essai.i_paul')), '42501', null,
  'Seule l''administration relance');
reset role;
select is((select state || ' | ' || attempts || ' | ' || resends || ' | ' || coalesce(last_error, '-') from pg_temp.courrier('paul@exemple.test')),
  'a_envoyer | 0 | 1 | -', 'La relance repart de zéro et se compte');
select is((select count(*)::int from prive.school_invitations where email = 'paul@exemple.test'), 1, 'Aucune invitation de plus');
select is((select count(*)::int from public.school_memberships where institution_id = 'a7000000-0000-4000-8000-000000000001'), 1,
  'Aucun mandat de plus');

-- Trois essais au plus ; une invitation échue ne reçoit rien ------------------------------------------------------------

select is((select string_agg(x, ',') from (
  select prive.report_school_invitation_mail_at(((prive.claim_school_invitation_mails_at(20, now() + make_interval(hours => n))
    -> 'mails' -> 0 ->> 'lease'))::uuid, 'connexion', now() + make_interval(hours => n))::text || ':' ||
    (pg_temp.courrier('paul@exemple.test')).state as x
  from generate_series(1, 3) n) s),
  'true:a_envoyer,true:a_envoyer,true:echec', 'Une panne du courrier se retente, puis se voit au troisième essai');
select is((prive.claim_school_invitation_mails_at(20, now() + interval '4 hours') -> 'mails'), '[]'::jsonb,
  'Un échec ne repart pas seul');
update prive.school_invitation_mails set state = 'a_envoyer', attempts = 0, last_error = null
where invitation_id = current_setting('essai.i_paul')::uuid;
select is((prive.claim_school_invitation_mails_at(20, now() + interval '8 days') -> 'mails'), '[]'::jsonb,
  'Une invitation échue ne reçoit pas de courrier');
select is((pg_temp.courrier('paul@exemple.test')).state, 'sans_objet', 'Son courrier est sans objet');

-- Le plafond horaire ----------------------------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('d1'));
select pg_temp.inviter(null, 'responsable', 'chef' || n || '@exemple.test') from generate_series(1, 2) n;
reset role;
update prive.school_invitation_mails set state = 'envoyee', sent_at = now() - interval '10 minutes'
where invitation_id in (select id from prive.school_invitations where email = 'chef1@exemple.test');
insert into prive.school_invitations (token_hash, email, institution_id, role, institution_name, verified_channel, verified_at,
  verified_function, expires_at)
select sha256(convert_to('plafond' || n, 'UTF8')), 'plafond' || n || '@exemple.test', 'a7000000-0000-4000-8000-000000000001',
  'responsable', '', 'appel', now(), 'Secrétaire', now() + interval '7 days'
from generate_series(1, 29) n;
update prive.school_invitation_mails set state = 'envoyee', sent_at = now() - interval '5 minutes'
where invitation_id in (select id from prive.school_invitations where email like 'plafond%');
select is((prive.claim_school_invitation_mails_at(20, now()) ->> 'sent_last_hour')::int || ' | ' ||
          jsonb_array_length(prive.claim_school_invitation_mails_at(20, now()) -> 'mails'),
  '30 | 0', 'Trente courriers dans l''heure : le suivant attend');
select is((pg_temp.courrier('chef2@exemple.test')).state, 'a_envoyer', 'Il n''est pas perdu');
select is(jsonb_array_length(prive.claim_school_invitation_mails_at(20, now() + interval '61 minutes') -> 'mails'), 1,
  'Il part quand l''heure est passée');

select * from finish();
rollback;
