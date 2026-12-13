-- Lot 0, volet 2 (ticket 248) : RLS partout, `campuses` fermée et sa projection publique, `contact_received` bornée, un seul
-- chemin pour la maintenance du propriétaire. Visiteur, compte neuf (relais en attente), relais actif, relais suspendu,
-- administration, service ; les identités sont posées comme le fait PostgREST (`request.jwt.claims`).

begin;
create extension if not exists pgtap with schema extensions;
select plan(43);

-- Mise en place (propriétaire) ------------------------------------------------------------------------------------------

select public.register_relay('00000000-0000-4000-8000-0000000002a1', 'google-2a1', 'Actif');
select public.register_relay('00000000-0000-4000-8000-0000000002b1', 'google-2b1', 'Autre');
select public.register_relay('00000000-0000-4000-8000-0000000002c1', 'google-2c1', 'Neuf');
select public.register_relay('00000000-0000-4000-8000-0000000002e1', 'google-2e1', 'Suspendu');
select public.register_relay('00000000-0000-4000-8000-0000000002d1', 'google-2d1', 'Admin');
insert into prive.admins (id) values ('00000000-0000-4000-8000-0000000002d1');
select public.activer_relais(r, (select id from public.lots where nom = 'Tié-Tié'))
from unnest(array['00000000-0000-4000-8000-0000000002a1', '00000000-0000-4000-8000-0000000002b1',
                  '00000000-0000-4000-8000-0000000002e1']::uuid[]) r;
update public.relais set statut = 'suspendu' where id = '00000000-0000-4000-8000-0000000002e1';

insert into public.institutions (id, name, kind) values
  ('a2000000-0000-4000-8000-000000000001', '[Exemple] École au contact autorisé', 'privee'),
  ('a2000000-0000-4000-8000-000000000002', '[Exemple] École sans contact autorisé', 'privee'),
  ('a2000000-0000-4000-8000-000000000003', '[Exemple] École en brouillon', 'privee');
insert into public.campuses (id, institution_id, slug, division_id, publication, origin, sign_phone, public_phone,
                             public_phone_agreed_on, located_by, located_at)
select v.id::uuid, v.inst::uuid, v.slug, d.id, v.pub, 'admin', v.enseigne, v.contact, v.accord::date,
       '00000000-0000-4000-8000-0000000002d1', now()
from (values
  ('b2000000-0000-4000-8000-000000000001', 'a2000000-0000-4000-8000-000000000001', 'au-contact', 'publiee', '242060000201', '242060000211', '2026-11-30'),
  ('b2000000-0000-4000-8000-000000000002', 'a2000000-0000-4000-8000-000000000002', 'sans-contact', 'publiee', '242060000202', null, null),
  ('b2000000-0000-4000-8000-000000000003', 'a2000000-0000-4000-8000-000000000003', 'brouillon', 'brouillon', '242060000203', null, null),
  ('b2000000-0000-4000-8000-000000000004', 'a2000000-0000-4000-8000-000000000001', 'meme-numero', 'publiee', '242060000214', '242060000214', '2026-11-30')
) v(id, inst, slug, pub, enseigne, contact, accord)
cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;
insert into public.campus_cycles (id, campus_id, cycle) values
  ('c2000000-0000-4000-8000-000000000001', 'b2000000-0000-4000-8000-000000000001', 'primaire'),
  ('c2000000-0000-4000-8000-000000000003', 'b2000000-0000-4000-8000-000000000003', 'primaire');
insert into public.campus_programs (campus_cycle_id, title) values
  ('c2000000-0000-4000-8000-000000000001', '[Exemple] Formation publiée'),
  ('c2000000-0000-4000-8000-000000000003', '[Exemple] Formation en brouillon');

-- Deux relevés : celui du relais actif (avec un contact) et celui du relais suspendu.
insert into public.field_submissions (id, relay_id, taken_at, sign_name) values
  ('51000000-0000-4000-8000-0000000002a1', '00000000-0000-4000-8000-0000000002a1', now(), '[Exemple] Relevé actif'),
  ('51000000-0000-4000-8000-0000000002e1', '00000000-0000-4000-8000-0000000002e1', now(), '[Exemple] Relevé suspendu');
insert into prive.direction_contacts (submission_id, role, name, whatsapp, contact_agreement)
values ('51000000-0000-4000-8000-0000000002a1', 'directeur', '[Exemple] Nom', '242060000221', true);

create function pg_temp.qui(p_sub text) returns void language sql as $$
  select set_config('request.jwt.claims',
    case when p_sub is null then '' else json_build_object('sub', p_sub, 'role', 'authenticated')::text end, true);
$$;

-- RLS partout ---------------------------------------------------------------------------------------------------------

select is((select string_agg(n.nspname || '.' || c.relname, ',') from pg_class c join pg_namespace n on n.oid = c.relnamespace
           where n.nspname in ('public', 'prive') and c.relkind in ('r', 'p') and not c.relrowsecurity), null,
  'La RLS est active sur chaque table de public et de prive');

-- La projection publique ----------------------------------------------------------------------------------------------

select is((select string_agg(column_name, ',' order by column_name) from information_schema.columns
           where table_schema = 'public' and table_name = 'public_campuses'
             and column_name in ('sign_phone', 'located_by', 'located_at', 'retirement_note', 'public_phone', 'signboard_phone')),
  'located_at,public_phone,signboard_phone', 'La projection ne porte ni le numéro d''enseigne brut, ni l''auteur de la position, ni une note interne');
select is((select string_agg(privilege_type, ',') from information_schema.role_table_grants
           where table_schema = 'public' and table_name = 'campuses' and grantee = 'anon'), null,
  'Un visiteur n''a plus aucun droit sur la table des campus');

set local role anon;
select pg_temp.qui(null);
select throws_ok($$select sign_phone from public.campuses$$, '42501', null, 'Un visiteur ne lit pas le numéro d''enseigne brut');
select is((select count(*)::int from public.public_campuses where id::text like 'b2000000%'), 3, 'Un visiteur lit les trois écoles publiées, pas le brouillon');
select is((select coalesce(public_phone, '-') || '|' || coalesce(signboard_phone, '-') || '|' || public_phone_on_signboard::text
           from public.public_campuses where id = 'b2000000-0000-4000-8000-000000000001'),
  '242060000211|-|false', 'Contact autorisé : le numéro d''enseigne n''est pas publié');
select is((select coalesce(public_phone, '-') || '|' || coalesce(signboard_phone, '-') || '|' || public_phone_on_signboard::text
           from public.public_campuses where id = 'b2000000-0000-4000-8000-000000000002'),
  '-|242060000202|false', 'Sans contact autorisé : le repli, le numéro de l''enseigne contrôlé');
select is((select coalesce(signboard_phone, '-') || '|' || public_phone_on_signboard::text
           from public.public_campuses where id = 'b2000000-0000-4000-8000-000000000004'),
  '-|true', 'Contact autorisé identique à l''enseigne : la projection le dit, sans le répéter');
select is((select count(*)::int from public.campus_cycles where campus_id::text like 'b2000000%'), 1, 'Un visiteur lit les cycles des écoles publiées seulement');
select is((select count(*)::int from public.campus_programs where title like '[Exemple] Formation%'), 1, 'Et leurs formations seulement');
select is((select count(*)::int from public.institutions where id::text like 'a2000000%'), 2, 'Et les institutions qui ont une école publiée');
select is((select count(*)::int from public.public_campus_cycles where campus_id::text like 'b2000000%'), 1, 'La vue des cycles reste lisible');
select is((select count(*)::int from public.public_institution_sites where institution_id = 'a2000000-0000-4000-8000-000000000001'), 2,
  'La vue des sites d''une institution reste lisible');
select is((select count(*)::int from public.search_campuses('[Exemple] École')), 3, 'La recherche ne rend que les écoles publiées');
reset role;

-- Compte connecté qui n'est pas l'administration : rien de plus que le visiteur sur les campus
set local role authenticated;
select pg_temp.qui('00000000-0000-4000-8000-0000000002a1');
select is((select count(*)::int from public.campuses), 0, 'Un relais actif ne lit pas la table des campus');
select is((select count(*)::int from public.public_campuses where id::text like 'b2000000%'), 3, 'Il lit la projection publique');
select is((select count(*)::int from public.campus_cycles where campus_id::text like 'b2000000%'), 1, 'Il lit les cycles publiés');
reset role;

-- L'administration garde la table entière
set local role authenticated;
select pg_temp.qui('00000000-0000-4000-8000-0000000002d1');
select is((select count(*)::int from public.campuses where id::text like 'b2000000%'), 4, 'L''administration lit tous les campus, brouillon compris');
select is((select sign_phone::text from public.campuses where id = 'b2000000-0000-4000-8000-000000000001'), '242060000201',
  'L''administration lit le numéro d''enseigne de la fiche');
select is((select count(*)::int from public.search_campuses('[Exemple] École')), 3, 'La recherche ne rend que le publié, même à l''administration');
reset role;

-- contact_received ----------------------------------------------------------------------------------------------------

select ok(not has_function_privilege('anon', 'public.contact_received(uuid)', 'execute'), 'Un visiteur ne peut pas l''appeler');
set local role authenticated;
select pg_temp.qui('00000000-0000-4000-8000-0000000002a1');
select is(public.contact_received('51000000-0000-4000-8000-0000000002a1'), true, 'Le relais qui a envoyé le relevé sait que le contact est arrivé');
select throws_ok($$select public.contact_received('51000000-0000-4000-8000-0000000002e1')$$, '42501', null,
  'Pas pour le relevé d''un autre relais');
select throws_ok($$select public.contact_received('51000000-0000-4000-8000-00000000ffff')$$, '42501', null,
  'Un relevé inconnu se refuse de la même façon : rien à deviner');
select pg_temp.qui('00000000-0000-4000-8000-0000000002b1');
select throws_ok($$select public.contact_received('51000000-0000-4000-8000-0000000002a1')$$, '42501', null,
  'Un autre relais actif ne le sait pas');
select pg_temp.qui('00000000-0000-4000-8000-0000000002c1');
select throws_ok($$select public.contact_received('51000000-0000-4000-8000-0000000002a1')$$, '42501', null,
  'Un compte neuf (relais en attente) ne le sait pas');
select pg_temp.qui('00000000-0000-4000-8000-0000000002e1');
select is(public.contact_received('51000000-0000-4000-8000-0000000002e1'), false,
  'Le relais suspendu relit son propre relevé, comme la table le lui permet');
select pg_temp.qui('00000000-0000-4000-8000-0000000002d1');
select is(public.contact_received('51000000-0000-4000-8000-0000000002a1'), true, 'L''administration le sait');
select is((select count(*)::int from public.submissions_to_review where id::text like '51000000-0000-4000-8000-0000000002%' and contact_received), 1,
  'La file des relevés à valider le montre à l''administration');
select pg_temp.qui('00000000-0000-4000-8000-0000000002a1');
select is((select string_agg(contact_received::text, ',') from public.submissions_to_review where id::text like '51000000-0000-4000-8000-0000000002%'),
  'true', 'Le relais n''y voit que son relevé, sans erreur');
reset role;

-- La maintenance du propriétaire et la règle d'administration ----------------------------------------------------------

select lives_ok($$select public.exiger_admin_session()$$, 'La session du propriétaire passe (maintenance SQL)');
select is(public.contact_received('51000000-0000-4000-8000-0000000002a1'), true, 'La maintenance lit aussi « contact reçu »');
select set_config('request.method', 'POST', true);
select throws_ok($$select public.exiger_admin_session()$$, '42501', null,
  'Dans une requête de l''API, même la session du propriétaire n''est pas la maintenance');
select set_config('request.method', '', true);
select ok((select bool_and(not has_function_privilege(r, 'prive.session_de_maintenance()', 'execute'))
           from unnest(array['anon', 'authenticated', 'service_role']) r), 'Aucun rôle de l''API n''exécute le chemin de maintenance');

-- L'ancienne garde regardait `current_user` : appelée depuis une fonction `security definer`, elle laissait tout passer.
create function pg_temp.definer_qui_exige() returns void language plpgsql security definer set search_path = '' as $$
begin perform public.exiger_admin(); end $$;
set local role authenticated;
select pg_temp.qui('00000000-0000-4000-8000-0000000002a1');
select throws_ok($$select pg_temp.definer_qui_exige()$$, '42501', null,
  'exiger_admin() refuse un relais même appelée depuis une fonction du propriétaire');
select throws_ok($$select public.exiger_admin()$$, '42501', null, 'exiger_admin() refuse un relais');
select pg_temp.qui('00000000-0000-4000-8000-0000000002d1');
select lives_ok($$select pg_temp.definer_qui_exige()$$, 'Et laisse passer l''administration');
reset role;
set local role service_role;
select set_config('request.jwt.claims', '{"role":"service_role"}', true);
select throws_ok($$select public.exiger_admin_session()$$, '42501', null, 'Le service (clé secrète) n''est pas l''administration');
reset role;

-- Les droits d'exécution, relus dans le catalogue ----------------------------------------------------------------------

select is((select string_agg(p.proname, ',' order by p.proname collate "C") from pg_proc p
           where p.pronamespace = 'public'::regnamespace and has_function_privilege('anon', p.oid, 'execute')
             and not exists (select 1 from pg_depend d where d.objid = p.oid and d.deptype = 'e')),
  -- Ticket 311 : `read_publication_intentions` et `close_publication_intention`, ouvertes au visiteur parce que la
  -- publication ciblée n'a que la clé publique ; fermées sans le jeton réglé par la maintenance.
  'campus_cycle_publie,campus_media_avant_ecriture,campus_publie,close_publication_intention,count_family_demand,current_user_id,division_of_position,institution_publiee,is_open_for_fieldwork,issue_public_request_pass,norm_text,photo_role_is_public,read_publication_intentions,school_name_core,search_campuses,send_public_request,slugifier',
  'Un visiteur n''exécute que ces fonctions');
-- Toute fonction `security definer` ouverte aux comptes connectés exige l'administration, la gestion du site ou un relais
-- actif ; sinon elle est dans cette liste, relue une à une (lecture publique, identité, formulaires publics ; lot 1 SaaS :
-- `apply_as_relay`, la candidature du compte connecté à son propre nom, en attente, sans aucun droit relais ;
-- `accept_school_invitation`, l'invitation consommée par le seul compte à l'adresse confirmée invitée ;
-- `my_school_memberships` et `school_membership_allows`, les mandats du compte connecté et ce qu'ils lui permettent ;
-- lot 2 SaaS : `my_proposable_sites`, `my_campus_page`, `submit_page_proposal`, `my_page_proposals`,
-- `withdraw_page_proposal` et, à la relecture, `answer_page_proposal`, gardés par le mandat du compte sur le site (`school_membership_allows` ou
-- `prive.mandat_pour_proposer`), et `page_proposals_open`, un oui ou un non ; retours d'essai du 02/12 : `my_school_invitations`,
-- `preview_school_invitation` et `accept_my_school_invitation`, bornés à l'adresse confirmée du compte connecté ; lot B du 03/12 :
-- `decline_my_school_invitation` et `decline_school_invitation`, bornés à la même adresse, et `leave_school`, qui ne retire que
-- les mandats du compte connecté). Lot C du 03/12 : `prive.exiger_admin_aal2`, l'administration en `aal2` quel que soit le
-- réglage global, est une garde (`admin_accounts`, `admin_account`). Lot C2-a : `my_institution_statement`, gardée par le
-- mandat du compte sur le site (`school_membership_allows`). Lot C2-b : `my_campus_contact`, gardée de même (`proposer_site`).
-- Lot éditeur 1 : `my_campus_editor_state`, `submit_page_proposal_batch`, `submit_page_proposal_urgent`, gardées par
-- `school_membership_allows` / `prive.mandat_pour_proposer`.
select is((select string_agg(x, ',' order by x collate "C") from (
             select distinct p.proname as x from pg_proc p
             where p.pronamespace = 'public'::regnamespace and p.prosecdef and has_function_privilege('authenticated', p.oid, 'execute')
               and p.prosrc !~ '(exiger_admin_session|exiger_gestion_site|exiger_admin|exiger_admin_aal2|est_relais_actif)\(') s),
  'accept_my_school_invitation,accept_school_invitation,answer_page_proposal,apply_as_relay,campus_cycle_publie,campus_publie,count_family_demand,decline_my_school_invitation,decline_school_invitation,est_admin,est_relais_actif,exiger_admin_session,institution_publiee,issue_public_request_pass,leave_school,mon_acces_admin,mon_lot,my_campus_contact,my_campus_editor_state,my_campus_page,my_institution_statement,my_page_proposals,my_proposable_sites,my_school_invitations,my_school_memberships,page_proposals_open,peut_gerer_site,preview_school_invitation,school_membership_allows,search_campuses,send_public_request,submit_page_proposal,submit_page_proposal_batch,submit_page_proposal_urgent,withdraw_page_proposal',
  'Les fonctions du propriétaire sans garde ouvertes aux comptes connectés sont connues');
select is((select string_agg(p.proname || ':' || r, ',') from pg_proc p, unnest(array['anon', 'authenticated', 'service_role']) r
           where p.pronamespace = 'prive'::regnamespace and has_function_privilege(r, p.oid, 'execute')), null,
  'Aucune fonction de prive n''est exécutable par un rôle de l''API');
select is((select string_agg(n.nspname || '.' || p.proname, ',') from pg_proc p join pg_namespace n on n.oid = p.pronamespace
           where n.nspname in ('public', 'prive') and p.prosecdef and not coalesce('search_path=""' = any (p.proconfig), false)), null,
  'Chaque fonction du propriétaire fige un chemin de recherche vide');
select is((select string_agg(p.proname, ',') from pg_proc p
           where p.pronamespace = 'public'::regnamespace and p.prosecdef and p.proname in ('campus_publie', 'campus_cycle_publie', 'institution_publiee')
             and pg_get_function_result(p.oid) <> 'boolean'), null, 'Les fonctions des règles publiques ne rendent qu''un oui ou un non');

select * from finish();
rollback;
