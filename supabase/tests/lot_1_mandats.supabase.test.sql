-- Lot 1 SaaS, deuxième étape (ticket 254) : accepter une invitation, avec le serveur d'identité (Supabase Auth, ou son
-- simulacre du banc de portabilité). Le nom en `.supabase.test.sql` l'exclut de la base restaurée sans Supabase. L'adresse
-- confirmée et le lien Google sont lus chez Auth, au moment de l'acceptation. Données fictives.

begin;
create extension if not exists pgtap with schema extensions;
select plan(36);

create function pg_temp.qui(p_sub text) returns void language sql as $$
  select set_config('request.jwt.claims',
    case when p_sub is null then '' else json_build_object('sub', p_sub, 'role', 'authenticated')::text end, true);
$$;
create function pg_temp.c(p text) returns text language sql immutable as $$
  select '00000000-0000-4000-8000-0000000008' || p;
$$;
-- Une invitation de l'administration (Ada) ; rend le jeton.
create function pg_temp.inviter(p_institution text, p_campus text, p_role text, p_email text) returns text language sql as $$
  select i.token from public.invite_school_member(p_institution::uuid, p_campus::uuid,
    case when p_campus is null then 'etablissement' else 'site' end, p_role, p_email, 'appel', now() - interval '1 hour',
    'Directrice') i;
$$;

select is((select string_agg(r, ',') from unnest(array['anon', 'authenticated', 'service_role']) r
           where has_function_privilege(r, 'supabase_layer.adresse_confirmee(uuid)', 'execute')), null,
  'Aucun rôle de l''API ne lit l''adresse confirmée d''un compte');

-- Mise en place (propriétaire) ------------------------------------------------------------------------------------------

select public.register_account(pg_temp.c('d1')::uuid, 'Ada');
insert into prive.admins (id) values (pg_temp.c('d1')::uuid);
insert into auth.users (id, email, aud, role, email_confirmed_at, banned_until, deleted_at) values
  (pg_temp.c('a1')::uuid, 'Rose.Mbemba@Exemple.TEST', 'authenticated', 'authenticated', now(), null, null),
  (pg_temp.c('a5')::uuid, 'nina@exemple.test', 'authenticated', 'authenticated', now(), null, null),
  (pg_temp.c('a7')::uuid, 'ugo@exemple.test', 'authenticated', 'authenticated', null, null, null),
  (pg_temp.c('a8')::uuid, 'bea@exemple.test', 'authenticated', 'authenticated', now(), now() + interval '1 day', null),
  (pg_temp.c('a9')::uuid, 'dan@exemple.test', 'authenticated', 'authenticated', now(), null, now()),
  (pg_temp.c('aa')::uuid, 'gaby@exemple.test', 'authenticated', 'authenticated', now(), null, null);
insert into auth.identities (provider_id, user_id, identity_data, provider) values
  ('google-8aa', pg_temp.c('aa')::uuid, '{"sub":"google-8aa","given_name":"Gaby"}', 'google');

insert into public.institutions (id, name, kind) values
  ('a8000000-0000-4000-8000-000000000001', '[Exemple] Complexe scolaire Les Manguiers', 'privee'),
  ('a8000000-0000-4000-8000-000000000002', '[Exemple] Groupe scolaire du Fleuve', 'privee');
insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, v.pub
from (values
  ('b8000000-0000-4000-8000-000000000011', 'a8000000-0000-4000-8000-000000000001', 'essai-acc-centre', 'Centre', 'publiee'),
  ('b8000000-0000-4000-8000-000000000012', 'a8000000-0000-4000-8000-000000000001', 'essai-acc-annexe', 'Annexe', 'brouillon'),
  ('b8000000-0000-4000-8000-000000000021', 'a8000000-0000-4000-8000-000000000002', 'essai-acc-fleuve', null, 'publiee')
) v(id, inst, slug, label, pub)
cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;

set local role authenticated;
select pg_temp.qui(pg_temp.c('d1'));
select set_config('essai.j_rose', pg_temp.inviter('a8000000-0000-4000-8000-000000000001', 'b8000000-0000-4000-8000-000000000011',
                                                  'responsable', 'rose.mbemba@exemple.test'), true);

-- Une invitation nominative : l'autre identité ne passe pas, la bonne une fois -----------------------------------------------

select pg_temp.qui(pg_temp.c('a5'));
select throws_ok(format($$select * from public.accept_school_invitation(%L)$$, current_setting('essai.j_rose')), '42501',
  'Cette invitation est nominative : connectez-vous avec l''adresse qui l''a reçue.',
  'Un lien transféré ne sert à personne d''autre (Nina, avec le lien de Rose)');
select is((select count(*)::int from public.my_school_memberships()), 0, 'Nina n''en tire aucun mandat');
select pg_temp.qui(pg_temp.c('a1'));
select is((select role || ' | ' || status || ' | ' || campus_id from public.accept_school_invitation(current_setting('essai.j_rose'))),
  'responsable | actif | b8000000-0000-4000-8000-000000000011',
  'Rose, connectée avec l''adresse invitée (casse indifférente), accepte : le mandat s''ouvre');
select is(public.school_membership_allows('b8000000-0000-4000-8000-000000000011', 'proposer_site'), true, 'Elle propose sur son site');
select set_config('essai.m_rose', (select membership_id::text from public.my_school_memberships()), true);
select is((select membership_id::text from public.accept_school_invitation(current_setting('essai.j_rose'))),
  current_setting('essai.m_rose'), 'Accepter de nouveau (double appui, réponse perdue) rend le même mandat');
select is((select count(*)::int from public.school_memberships), 1, 'Et rien de plus');
select pg_temp.qui(pg_temp.c('a5'));
select throws_ok(format($$select * from public.accept_school_invitation(%L)$$, current_setting('essai.j_rose')), '42501',
  'Cette invitation a déjà servi.', 'Une fois consommée, elle ne sert à personne d''autre');
reset role;
select is((select status || ' | ' || (accepted_by = pg_temp.c('a1')::uuid)::text || ' | ' || (membership_id::text = current_setting('essai.m_rose'))::text
           from prive.school_invitations where token_hash = sha256(convert_to(current_setting('essai.j_rose'), 'UTF8'))),
  'acceptee | true | true', 'L''invitation garde qui l''a consommée et le mandat ouvert');
select is((select string_agg(j.action || ':' || (j.account_id = pg_temp.c('a1')::uuid)::text || ':' || (j.actor = pg_temp.c('a1')::uuid)::text, ',' order by j.id)
           from prive.journal_mandats j where j.membership_id::text = current_setting('essai.m_rose')),
  'mandat_ouvert:true:true,invitation_acceptee:true:true', 'Le journal dit qui a accepté, et quel mandat s''est ouvert');
select is((select (j.details ->> 'canal') || ' | ' || (j.details ->> 'fonction') || ' | ' || ((j.details ->> 'invite_par') = pg_temp.c('d1'))::text
           from prive.journal_mandats j where j.membership_id::text = current_setting('essai.m_rose') and j.action = 'mandat_ouvert'),
  'appel | Directrice | true', 'Avec la vérification qui le fonde : le canal, la fonction notée, qui a vérifié');

-- Ce qui ne s'accepte pas ------------------------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('a1'));
select throws_ok($$select * from public.accept_school_invitation(repeat('ab', 32))$$, 'PT404', null, 'Un jeton inconnu n''ouvre rien');
select throws_ok($$select * from public.accept_school_invitation('pas-un-jeton')$$, 'PT404', null, 'Un jeton mal formé non plus');
select pg_temp.qui(null);
select throws_ok(format($$select * from public.accept_school_invitation(%L)$$, current_setting('essai.j_rose')), '42501',
  'Connectez-vous d''abord.', 'Sans connexion, rien');
reset role;
-- Une invitation échue (posée par le propriétaire, datée d'avant).
insert into prive.school_invitations (token_hash, email, institution_id, campus_id, role, institution_name, campus_name,
  verified_channel, verified_at, verified_function, created_at, expires_at)
values (sha256(convert_to(repeat('e', 64), 'UTF8')), 'rose.mbemba@exemple.test', 'a8000000-0000-4000-8000-000000000001',
  'b8000000-0000-4000-8000-000000000012', 'tient_la_page', '', '', 'appel', now() - interval '9 days', 'Secrétaire',
  now() - interval '9 days', now() - interval '2 days');
set local role authenticated;
select pg_temp.qui(pg_temp.c('a1'));
select throws_ok(format($$select * from public.accept_school_invitation(%L)$$, repeat('e', 64)), 'PT410',
  'Cette invitation a expiré : demandez-en une nouvelle à NTanova.', 'Une invitation échue ne s''accepte plus');
reset role;
select is((select status::text from prive.school_invitations where token_hash = sha256(convert_to(repeat('e', 64), 'UTF8'))), 'en_attente',
  'Le refus n''écrit rien');
set local role authenticated;
select pg_temp.qui(pg_temp.c('d1'));
select set_config('essai.j_annulee', pg_temp.inviter('a8000000-0000-4000-8000-000000000002', 'b8000000-0000-4000-8000-000000000021',
                                                     'tient_la_page', 'rose.mbemba@exemple.test'), true);
select public.cancel_school_invitation(i.invitation_id, 'personne désignée par erreur')
from public.school_invitations_of('a8000000-0000-4000-8000-000000000002') i where i.status = 'en_attente';
select pg_temp.qui(pg_temp.c('a1'));
select throws_ok(format($$select * from public.accept_school_invitation(%L)$$, current_setting('essai.j_annulee')), 'PT410',
  'Cette invitation a été annulée.', 'Une invitation annulée ne s''accepte pas');

-- Un mandat retiré ne revient pas par l'ancien lien.
select pg_temp.qui(pg_temp.c('d1'));
select public.revoke_school_membership(current_setting('essai.m_rose')::uuid, 'remplacée');
select pg_temp.qui(pg_temp.c('a1'));
select throws_ok(format($$select * from public.accept_school_invitation(%L)$$, current_setting('essai.j_rose')), '42501',
  'Cette invitation a déjà servi.', 'L''ancien lien ne rouvre pas un mandat retiré');
select is(public.school_membership_allows('b8000000-0000-4000-8000-000000000011', 'proposer_site'), false, 'Rose ne peut plus rien');

-- Des identités que le serveur ne confirme pas.
select pg_temp.qui(pg_temp.c('d1'));
select set_config('essai.j_ugo', pg_temp.inviter('a8000000-0000-4000-8000-000000000001', 'b8000000-0000-4000-8000-000000000012',
                                                 'tient_la_page', 'ugo@exemple.test'), true),
       set_config('essai.j_bea', pg_temp.inviter('a8000000-0000-4000-8000-000000000001', 'b8000000-0000-4000-8000-000000000012',
                                                 'tient_la_page', 'bea@exemple.test'), true),
       set_config('essai.j_dan', pg_temp.inviter('a8000000-0000-4000-8000-000000000001', 'b8000000-0000-4000-8000-000000000012',
                                                 'tient_la_page', 'dan@exemple.test'), true);
select pg_temp.qui(pg_temp.c('a7'));
select throws_ok(format($$select * from public.accept_school_invitation(%L)$$, current_setting('essai.j_ugo')), '42501',
  'Votre adresse de connexion n''est pas confirmée : l''invitation ne peut pas être vérifiée.',
  'Une adresse que le serveur d''identité n''a pas confirmée n''accepte rien');
select pg_temp.qui(pg_temp.c('a8'));
select throws_ok(format($$select * from public.accept_school_invitation(%L)$$, current_setting('essai.j_bea')), '42501', null,
  'Un compte bloqué non plus');
select pg_temp.qui(pg_temp.c('a9'));
select throws_ok(format($$select * from public.accept_school_invitation(%L)$$, current_setting('essai.j_dan')), '42501', null,
  'Un compte effacé non plus');

-- Le lien Google noté à l'acceptation (il servira à rouvrir le droit après une restauration).
select pg_temp.qui(pg_temp.c('d1'));
select set_config('essai.j_gaby', pg_temp.inviter('a8000000-0000-4000-8000-000000000002', 'b8000000-0000-4000-8000-000000000021',
                                                  'tient_la_page', 'gaby@exemple.test'), true);
select pg_temp.qui(pg_temp.c('aa'));
select set_config('essai.m_gaby', (select membership_id::text from public.accept_school_invitation(current_setting('essai.j_gaby'))), true);
reset role;
select is((select accepted_google_sub from prive.school_invitations where token_hash = sha256(convert_to(current_setting('essai.j_gaby'), 'UTF8'))),
  'google-8aa', 'L''acceptation note le lien Google que le serveur d''identité tient');

-- Une seconde invitation pour un mandat déjà ouvert : aucun droit de plus.
set local role authenticated;
select pg_temp.qui(pg_temp.c('d1'));
select set_config('essai.j_gaby2', pg_temp.inviter('a8000000-0000-4000-8000-000000000002', 'b8000000-0000-4000-8000-000000000021',
                                                   'tient_la_page', 'gaby@exemple.test'), true);
select pg_temp.qui(pg_temp.c('aa'));
select is((select membership_id::text from public.accept_school_invitation(current_setting('essai.j_gaby2'))), current_setting('essai.m_gaby'),
  'Une seconde invitation pour le même mandat, encore ouvert, rend ce mandat');
select is((select count(*)::int from public.my_school_memberships()), 1, 'Gaby n''a toujours qu''un mandat');
select pg_temp.qui(pg_temp.c('d1'));
select public.suspend_school_membership(current_setting('essai.m_gaby')::uuid, 'à revérifier avec la direction');
select set_config('essai.j_gaby3', pg_temp.inviter('a8000000-0000-4000-8000-000000000002', 'b8000000-0000-4000-8000-000000000021',
                                                   'tient_la_page', 'gaby@exemple.test'), true);
select pg_temp.qui(pg_temp.c('aa'));
select throws_ok(format($$select * from public.accept_school_invitation(%L)$$, current_setting('essai.j_gaby3')), 'PT409',
  'Ce mandat est suspendu : l''administration le rétablit si besoin.', 'Une invitation ne rétablit pas un mandat suspendu');
select is(public.school_membership_allows('b8000000-0000-4000-8000-000000000021', 'proposer_site'), false, 'Il reste suspendu');
reset role;
select is((select status::text from prive.school_invitations where token_hash = sha256(convert_to(current_setting('essai.j_gaby3'), 'UTF8'))),
  'en_attente', 'Et l''invitation n''a pas servi');

-- Le périmètre change avant l'acceptation : l'invitation est déjà tombée.
set local role authenticated;
select pg_temp.qui(pg_temp.c('d1'));
select set_config('essai.j_nina', pg_temp.inviter('a8000000-0000-4000-8000-000000000001', 'b8000000-0000-4000-8000-000000000012',
                                                  'responsable', 'nina@exemple.test'), true);
select public.attach_campus_to_institution('b8000000-0000-4000-8000-000000000012', 'a8000000-0000-4000-8000-000000000002');
select pg_temp.qui(pg_temp.c('a5'));
select throws_ok(format($$select * from public.accept_school_invitation(%L)$$, current_setting('essai.j_nina')), 'PT410',
  'Cette invitation a été annulée.', 'Une invitation pour un site rattaché ailleurs ne s''accepte plus');
select is((select count(*)::int from public.my_school_memberships()), 0, 'Nina n''a aucun mandat');
reset role;
select is((select close_reason from prive.school_invitations where token_hash = sha256(convert_to(current_setting('essai.j_nina'), 'UTF8'))),
  'site_rattache_ailleurs', 'L''invitation dit pourquoi elle est tombée');

-- Un site mis à la corbeille après l'invitation : elle ne vaut pas pour lui.
set local role authenticated;
select pg_temp.qui(pg_temp.c('d1'));
select set_config('essai.j_rose_t1', pg_temp.inviter('a8000000-0000-4000-8000-000000000002', 'b8000000-0000-4000-8000-000000000021',
                                                     'responsable', 'rose.mbemba@exemple.test'), true);
select public.trash_campus('b8000000-0000-4000-8000-000000000021', 'erreur', 'essai');
select pg_temp.qui(pg_temp.c('a1'));
select throws_ok(format($$select * from public.accept_school_invitation(%L)$$, current_setting('essai.j_rose_t1')), 'PT410',
  'Ce site n''est plus actif : l''invitation ne vaut pas pour lui.', 'Une invitation pour un site à la corbeille ne s''accepte pas');
reset role;

-- Un mandat d'établissement : l'invitation, puis ce qu'il couvre.
set local role authenticated;
select pg_temp.qui(pg_temp.c('d1'));
select set_config('essai.j_nina_e', pg_temp.inviter('a8000000-0000-4000-8000-000000000001', null, 'responsable', 'nina@exemple.test'), true);
select pg_temp.qui(pg_temp.c('a5'));
select is((select coalesce(campus_id::text, 'établissement') || ' | ' || role from public.accept_school_invitation(current_setting('essai.j_nina_e'))),
  'établissement | responsable', 'Nina accepte un mandat d''établissement');
select is(array[public.school_membership_allows('b8000000-0000-4000-8000-000000000011', 'proposer_commun'),
                public.school_membership_allows('b8000000-0000-4000-8000-000000000012', 'proposer_site'),
                public.school_membership_allows('b8000000-0000-4000-8000-000000000021', 'proposer_site')],
  array[true, false, false], 'Il couvre les sites de l''établissement d''aujourd''hui, pas celui rattaché ailleurs');
reset role;
select is((select count(*)::int from prive.journal_mandats j where j.action = 'mandat_ouvert'
             and j.account_id in (pg_temp.c('a1')::uuid, pg_temp.c('a5')::uuid, pg_temp.c('aa')::uuid)), 3,
  'Trois mandats ouverts en tout, chacun une fois au journal');
select is((select count(*)::int from public.relais r where r.id in (pg_temp.c('a1')::uuid, pg_temp.c('a5')::uuid) and r.statut = 'actif'), 0,
  'Un mandat ne donne aucun droit relais');

select * from finish();
rollback;
