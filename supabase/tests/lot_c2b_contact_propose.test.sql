-- Lot C2-b (`20261209100000`) : l'école propose son contact public et ses dates limites d'inscription depuis « Ma page ».
-- Ce que la base garantit :
-- - portée SITE (`proposer_site`) : un mandat limité à un site lit et propose pour ce site seulement, jamais pour un autre ;
-- - téléphone public : ajout, correction, retrait explicite (laisse `sign_phone` intact comme repli) ; accord requis (`consent = true`),
--   numéro congolais à 12 chiffres, rejet si rien ne change ;
-- - dates limites d'inscription : ajout, modification, retrait associés à la bonne année scolaire ; date passée refusée ;
-- - rejeu d'envoi idempotent sans doublon ; une seule proposition `contact` ouverte par site (`23505`) ;
-- - relecture NTanova (`preciser`, `repondre`, `refuser`, `accepter`) ; refus `PT409` si le catalogue a bougé ;
-- - traces privées (`public_contact_agreements` avec canal `espace_ecole` et `campus_enrollment_history`) ;
-- - révision `contact` servie avec téléphone + dates dans `public_campuses` (même sur page non confirmée) ;
-- - constat : ancienne révision A laisse `acceptee`, révision B passe `en_ligne`, plus récente écrasante passe `remplacee`,
--   plus récente conservant le changement passe `en_ligne` ;
-- - retour arrière quand une proposition acceptée repasse `a_reverifier`.

begin;
create extension if not exists pgtap with schema extensions;
select plan(85);

-- Mise en place (propriétaire) ------------------------------------------------------------------------------------------

select public.register_account(v.id::uuid, v.nom) from (values
  ('00000000-0000-4000-8000-0000000009d1', 'Ada'),
  ('00000000-0000-4000-8000-0000000009a1', 'Rose'),
  ('00000000-0000-4000-8000-0000000009a2', 'Paul'),
  ('00000000-0000-4000-8000-0000000009a3', 'Lina'),
  ('00000000-0000-4000-8000-0000000009a9', 'Xavier')) v(id, nom);
insert into prive.admins (id) values ('00000000-0000-4000-8000-0000000009d1');

insert into public.institutions (id, name, kind) values
  ('a9000000-0000-4000-8000-000000000001', '[Exemple] Complexe scolaire Les Palmiers', 'privee'),
  ('a9000000-0000-4000-8000-000000000002', '[Exemple] École des Acacias', 'privee');
insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication, verification_state, verified_on, sign_phone)
select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, v.pub, v.etat,
       case when v.etat = 'verifiee' then current_date end, v.enseigne::public.telephone
from (values
  ('b9000000-0000-4000-8000-000000000011', 'a9000000-0000-4000-8000-000000000001', 'essai9-palmiers-plateau', 'Plateau', 'publiee', 'verifiee', '242060000001'),
  ('b9000000-0000-4000-8000-000000000012', 'a9000000-0000-4000-8000-000000000001', 'essai9-palmiers-moungali', 'Moungali', 'publiee', 'relevee', null),
  ('b9000000-0000-4000-8000-000000000021', 'a9000000-0000-4000-8000-000000000002', 'essai9-acacias', null, 'publiee', 'relevee', '242050000099')
) v(id, inst, slug, label, pub, etat, enseigne)
cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;

create function pg_temp.qui(p_sub text) returns void language sql as $$
  select set_config('request.jwt.claims',
    case when p_sub is null then '' else json_build_object('sub', p_sub, 'role', 'authenticated')::text end, true);
$$;
create function pg_temp.ouvrir(p_compte text, p_institution text, p_campus text, p_role text, p_delegation boolean default false) returns uuid language sql as $$
  insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name, can_authorize_public_phone)
  values (p_compte::uuid, p_institution::uuid, p_campus::uuid, p_role, '', case when p_campus is not null then '' end, p_delegation)
  returning id;
$$;
create function pg_temp.c(p text) returns text language sql immutable as $$
  select '00000000-0000-4000-8000-0000000009' || case p when 'A' then 'd1' when 'R' then 'a1' when 'P' then 'a2' when 'L' then 'a3' when 'X' then 'a9' end;
$$;
create function pg_temp.e(p int) returns uuid language sql immutable as $$ select ('a9000000-0000-4000-8000-00000000000' || p)::uuid $$;
create function pg_temp.s(p int) returns uuid language sql immutable as $$ select ('b9000000-0000-4000-8000-0000000000' || p)::uuid $$;
create function pg_temp.p(p int) returns uuid language sql immutable as $$ select ('c9000000-0000-4000-8000-0000000000' || lpad(p::text, 2, '0'))::uuid $$;
create function pg_temp.r(p int) returns uuid language sql immutable as $$ select ('d9000000-0000-4000-8000-0000000000' || lpad(p::text, 2, '0'))::uuid $$;
create function pg_temp.base(p_campus uuid) returns jsonb language sql security definer as $$
  select prive.base_de_rubrique(c, 'contact') from public.campuses c where c.id = p_campus;
$$;
create function pg_temp.rev(p_campus uuid) returns uuid language sql security definer as $$
  select prive.revision_contact_du_site(p_campus);
$$;
create function pg_temp.url(p_campus uuid) returns text language sql security definer as $$
  select 'https://ntanova.com/ecoles/' || slug || '-' || public_number || '/' from public.campuses where id = p_campus;
$$;
create function pg_temp.version(p uuid) returns int language sql security definer as $$
  select row_version from prive.page_proposals where id = p;
$$;
create function pg_temp.statut(p uuid) returns text language sql security definer as $$
  select status::text from prive.page_proposals where id = p;
$$;
create function pg_temp.suite(p_campus uuid) returns void language sql as $$
  select set_config('ntanova.revision_contact_' || replace(p_campus::text, '-', ''), '', true);
$$;
create function pg_temp.demain(p_jours int default 30) returns text language sql stable as $$
  select (((current_timestamp at time zone 'Africa/Brazzaville')::date + p_jours))::text;
$$;
create function pg_temp.envoyer(p_id uuid, p_campus uuid, p_propose jsonb) returns text language sql as $$
  select status::text || ':' || replayed from public.submit_page_proposal(p_id, p_campus, 'contact', pg_temp.base(p_campus), p_propose);
$$;
create function pg_temp.decider(p_id uuid, p_decision text, p_message text default null) returns text language sql as $$
  select status::text || ':' || replayed from public.decide_page_proposal(p_id, pg_temp.version(p_id), p_decision, p_message);
$$;
create function pg_temp.constater(p_campus uuid, p_vue uuid) returns text language sql as $$
  select coalesce(string_agg(status::text, ',' order by proposal_id), '')
  from public.record_public_revision(p_campus, 'contact', pg_temp.url(p_campus), p_vue);
$$;

-- Rose : `tient_la_page` sur Plateau (s11) AVEC délégation explicite ; Lina : `tient_la_page` sur Plateau (s11) SANS délégation ;
-- Paul : `responsable` (établissement Palmiers, s11 + s12).
select set_config('essai.m_rose', pg_temp.ouvrir(pg_temp.c('R'), pg_temp.e(1)::text, pg_temp.s(11)::text, 'tient_la_page', true)::text, true);
select set_config('essai.m_lina', pg_temp.ouvrir(pg_temp.c('L'), pg_temp.e(1)::text, pg_temp.s(11)::text, 'tient_la_page', false)::text, true);
select set_config('essai.m_paul', pg_temp.ouvrir(pg_temp.c('P'), pg_temp.e(1)::text, null, 'responsable', false)::text, true);

-- 1. Droits ------------------------------------------------------------------------------------------------------------------

select is((select string_agg(p.proname, ',') from pg_proc p
           where p.pronamespace = 'prive'::regnamespace and has_function_privilege('authenticated', p.oid, 'execute')
             and p.proname in ('inscriptions_du_site', 'contact_du_site', 'revision_contact_du_site', 'tirer_revision_contact',
                               'contact_modifie', 'inscriptions_modifiees', 'contact_apres', 'contact_encore_servi',
                               'appliquer_contact', 'rendre_contact_d_avant', 'mandat_pour_contact')),
  null, 'Les fonctions internes du contact restent hors de l''API');
select is((select string_agg(p.proname || ':' || r, ',') from pg_proc p, unnest(array['anon', 'service_role']) r
           where p.pronamespace = 'public'::regnamespace and has_function_privilege(r, p.oid, 'execute')
             and p.proname in ('my_campus_contact', 'submit_page_proposal', 'decide_page_proposal',
                               'record_public_revision', 'admin_page_proposals',
                               'set_school_membership_phone_delegation')),
  null, 'Ni un visiteur ni le service n''exécutent les gestes du contact');
select is((select relrowsecurity from pg_class where oid = 'prive.revisions_contact'::regclass), true,
  'La RLS est active sur les révisions du contact');
select is((select count(*)::int from information_schema.role_table_grants g
           where g.table_schema = 'prive' and g.table_name in ('revisions_contact', 'contact_a_publier')
             and g.grantee in ('anon', 'authenticated', 'service_role')), 0,
  'Aucun rôle de l''API ne lit ni n''écrit les révisions du contact');
select is(has_column_privilege('anon', 'public.public_campuses', 'contact_revision', 'select')
          and has_column_privilege('anon', 'public.public_campuses', 'contact_deadlines', 'select'), true,
  'Un visiteur lit la révision et les dates d''inscription dans la projection publique');

-- 2. Initialisation par l'administration (numéro A + date limite 2026-2027) --------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_school_public_contact(pg_temp.s(11), '242061111111', '2026-11-10', 'directeur', 'appel');
select public.set_campus_enrollment_deadline(pg_temp.s(11), null, '2026-2027', pg_temp.demain(60)::date, '2026-11-10');
reset role;
select set_config('essai.rev_a', pg_temp.rev(pg_temp.s(11))::text, true);
select ok(current_setting('essai.rev_a') <> '', 'La saisie initiale tire une révision contact');

set local role anon;
select is((select public_phone::text || '|' || coalesce(signboard_phone::text, '∅') || '|' || jsonb_array_length(contact_deadlines) || '|' || contact_revision::text
           from public.public_campuses where id = pg_temp.s(11)),
  '242061111111|∅|1|' || current_setting('essai.rev_a'),
  'La projection publique sert le téléphone A, masque l''enseigne (différente) et sert les dates avec la révision');
reset role;

-- 3. Lecture & cloisonnement du mandat par site ------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select is((select concat_ws('|', campus_label, published, confirmed, public_phone, public_phone_source, signboard_phone, entries_open)
           from public.my_campus_contact(pg_temp.s(11))),
  'Plateau|t|t|242061111111|administration|242060000001|t',
  'Rose lit le contact, la provenance, l''enseigne en repli et la confirmation de son site Plateau');
select throws_ok(format($$select * from public.my_campus_contact(%L)$$, pg_temp.s(12)), '42501', null,
  'Rose (mandat Plateau) ne lit pas le contact de Moungali (42501)');
select throws_ok(format($$select * from public.my_campus_contact(%L)$$, pg_temp.s(21)), '42501', null,
  'Rose ne lit pas le contact d''une autre école (42501)');
select pg_temp.qui(pg_temp.c('X'));
select throws_ok(format($$select * from public.my_campus_contact(%L)$$, pg_temp.s(11)), '42501', null,
  'Un compte sans mandat ne lit rien (42501)');

-- 4. Contrôles de saisie & refus avant envoi ---------------------------------------------------------------------------------

select pg_temp.qui(pg_temp.c('R'));
select throws_ok(format($$select pg_temp.envoyer(%L, %L, '{"phone_change": null, "deadline_changes": []}'::jsonb)$$,
                        pg_temp.p(1), pg_temp.s(11)), '22023', null,
  'Une proposition vide est refusée');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, '{"phone_change": {"phone": "242062222222", "consent": false}, "deadline_changes": []}'::jsonb)$$,
                        pg_temp.p(1), pg_temp.s(11)), '22023', null,
  'Ajouter ou corriger un numéro sans accord (consent=false) est refusé');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, '{"phone_change": {"phone": "24206123", "consent": true}, "deadline_changes": []}'::jsonb)$$,
                        pg_temp.p(1), pg_temp.s(11)), '22023', null,
  'Un numéro congolais à longueur suspecte est refusé');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, '{"phone_change": {"phone": "242061111111", "consent": true}, "deadline_changes": []}'::jsonb)$$,
                        pg_temp.p(1), pg_temp.s(11)), '22023', null,
  'Proposer le même numéro déjà enregistré ne change rien');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, '{"phone_change": {"phone": null, "consent": true}, "deadline_changes": []}'::jsonb)$$,
                        pg_temp.p(1), pg_temp.s(11)), '22023', null,
  'Le retrait ne prend pas consent=true');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, jsonb_build_object('phone_change', null, 'deadline_changes', jsonb_build_array(jsonb_build_object('school_year', '2026-2027', 'deadline', pg_temp.demain(-2)))))$$,
                        pg_temp.p(1), pg_temp.s(11)), '22023', null,
  'Une date limite déjà passée est refusée');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, '{"phone_change": null, "deadline_changes": [{"school_year": "2028-2029", "deadline": null}]}'::jsonb)$$,
                        pg_temp.p(1), pg_temp.s(11)), '22023', null,
  'Retirer une année qui n''existe pas ne change rien');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, '{"phone_change": {"phone": "242062222222", "consent": true}, "deadline_changes": []}'::jsonb)$$,
                        pg_temp.p(1), pg_temp.s(12)), '42501', null,
  'Rose (mandat Plateau) ne propose pas pour Moungali (42501)');
select throws_ok(format($$select public.submit_page_proposal(%L, %L, 'contact', '{"public_phone": null, "agreed_on": null, "deadlines": []}'::jsonb, '{"phone_change": {"phone": "242062222222", "consent": true}, "deadline_changes": []}'::jsonb)$$,
                        pg_temp.p(1), pg_temp.s(11)), 'PT409', null,
  'Une version de départ périmée demande de relire (PT409)');

-- 5. Proposer B + date limite 2027-2028, rejeu idempotent, unicité ----------------------------------------------------------

select is(pg_temp.envoyer(pg_temp.p(1), pg_temp.s(11),
          jsonb_build_object(
            'phone_change', jsonb_build_object('phone', '242062222222', 'consent', true),
            'deadline_changes', jsonb_build_array(jsonb_build_object('school_year', '2027-2028', 'deadline', pg_temp.demain(90)))
          )), 'envoyee:false',
  'Rose propose le numéro B et la date limite 2027-2028 pour Plateau');
select is(pg_temp.envoyer(pg_temp.p(1), pg_temp.s(11),
          jsonb_build_object(
            'phone_change', jsonb_build_object('phone', '242062222222', 'consent', true),
            'deadline_changes', jsonb_build_array(jsonb_build_object('school_year', '2027-2028', 'deadline', pg_temp.demain(90)))
          )), 'envoyee:true',
  'Un second envoi du même identifiant (réponse perdue) rejoue sans doublon');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, '{"phone_change": {"phone": "242063333333", "consent": true}, "deadline_changes": []}'::jsonb)$$,
                        pg_temp.p(1), pg_temp.s(11)), 'PT409', null,
  'Le même identifiant avec un autre contenu est refusé (PT409)');
select pg_temp.qui(pg_temp.c('P'));
select throws_ok(format($$select pg_temp.envoyer(%L, %L, '{"phone_change": {"phone": "242063333333", "consent": true}, "deadline_changes": []}'::jsonb)$$,
                        pg_temp.p(2), pg_temp.s(11)), '23505', null,
  'Une seule proposition contact ouverte par site (23505)');
select is((select count(*)::int from public.my_page_proposals(pg_temp.s(11)) where rubric = 'contact'), 1,
  'Paul lit la proposition contact de Plateau');
select is((select count(*)::int from public.my_page_proposals(pg_temp.s(12)) where rubric = 'contact'), 0,
  'Elle n''apparaît pas sur le site Moungali');
reset role;
select is((select public_phone::text from public.campuses where id = pg_temp.s(11)), '242061111111',
  'Avant relecture NTanova, le catalogue garde l''ancien numéro A');

-- 6. Préciser, répondre, accepter, traces privées et révision B -------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is((select concat_ws('|', rubric, campus_confirmed, signboard_phone, current_contact ->> 'public_phone')
           from public.admin_page_proposals('a_traiter') where proposal_id = pg_temp.p(1)),
  'contact|t|242060000001|242061111111',
  'La file Corrections rend le contact du catalogue, la confirmation et le numéro d''enseigne');
select is(pg_temp.decider(pg_temp.p(1), 'preciser', 'Ce numéro répond-il aussi sur WhatsApp ?'), 'precision_demandee:false',
  'NTanova demande une précision');
select pg_temp.qui(pg_temp.c('R'));
select is((select status::text from public.answer_page_proposal(pg_temp.p(1), pg_temp.version(pg_temp.p(1)), pg_temp.r(1),
                                                                 'Oui, le secrétariat y répond.')), 'envoyee',
  'Rose répond à NTanova');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.suite(pg_temp.s(11));
select is(pg_temp.decider(pg_temp.p(1), 'accepter'), 'acceptee:false',
  'NTanova accepte la proposition contact');
select is((select status::text || ':' || replayed from public.decide_page_proposal(pg_temp.p(1), pg_temp.version(pg_temp.p(1)) - 1, 'accepter', null)),
  'acceptee:true',
  'Une acceptation rejouée ne réécrit rien');
reset role;

select set_config('essai.rev_b', pg_temp.rev(pg_temp.s(11))::text, true);
select ok(current_setting('essai.rev_b') <> current_setting('essai.rev_a'),
  'L''acceptation tire une nouvelle révision B');
select is((select public_phone::text || '|' || public_phone_agreed_on::text from public.campuses where id = pg_temp.s(11)),
  '242062222222|' || (current_timestamp at time zone 'Africa/Brazzaville')::date,
  'Le téléphone public passe à B, daté du jour de l''envoi à Brazzaville');
select is((select string_agg(school_year || ':' || deadline::text, ',' order by school_year)
           from public.campus_enrollment_deadlines where campus_id = pg_temp.s(11)),
  '2026-2027:' || pg_temp.demain(60) || ',2027-2028:' || pg_temp.demain(90),
  'Les deux années scolaires coexistent avec la bonne date chacune');
select is((select concat_ws('|', phone, agreed_role, channel, proposal_step, school_role)
           from prive.public_contact_agreements where campus_id = pg_temp.s(11) order by id desc limit 1),
  '242062222222|autre|espace_ecole|acceptation|tient_la_page',
  'L''accord du numéro est tracé en privé (canal espace_ecole, rôle du mandat)');
select is((select concat_ws('|', action, after_data ->> 'school_year', proposal_step)
           from prive.campus_enrollment_history where campus_id = pg_temp.s(11) order by id desc limit 1),
  'ajout|2027-2028|acceptation',
  'L''ajout de date d''inscription est tracé en privé avec la proposition');
set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select is((select public_phone_source from public.my_campus_contact(pg_temp.s(11))), 'ecole',
  'La provenance lue par l''école passe à « ecole »');

-- 7. Constat avant reconstruction (A servie -> reste acceptee) puis après reconstruction (B servie -> en_ligne) -------------

select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.constater(pg_temp.s(11), current_setting('essai.rev_a')::uuid), 'acceptee',
  'Tant que la page publique sert encore la révision A, la proposition B reste en attente (acceptee)');
select is(pg_temp.constater(pg_temp.s(11), current_setting('essai.rev_b')::uuid), 'en_ligne',
  'Après reconstruction, la révision B constatée passe la proposition en ligne');

-- 8. Retrait du contact public avec numéro d'enseigne conservé en repli -----------------------------------------------------

select pg_temp.qui(pg_temp.c('R'));
select is(pg_temp.envoyer(pg_temp.p(3), pg_temp.s(11),
          '{"phone_change": {"phone": null, "consent": false}, "deadline_changes": [{"school_year": "2026-2027", "deadline": null}]}'::jsonb),
  'envoyee:false',
  'Rose propose le retrait du téléphone public et de la date 2026-2027');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.suite(pg_temp.s(11));
select is(pg_temp.decider(pg_temp.p(3), 'accepter'), 'acceptee:false',
  'NTanova accepte le retrait');
reset role;
select set_config('essai.rev_retrait', pg_temp.rev(pg_temp.s(11))::text, true);
select is((select coalesce(public_phone::text, '∅') || '|' || coalesce(sign_phone::text, '∅') from public.campuses where id = pg_temp.s(11)),
  '∅|242060000001',
  'Le retrait efface le téléphone public mais conserve intact le numéro lu sur l''enseigne');
set local role anon;
select is((select coalesce(public_phone::text, '∅') || '|' || coalesce(signboard_phone::text, '∅') || '|' || jsonb_array_length(contact_deadlines)
           from public.public_campuses where id = pg_temp.s(11)),
  '∅|242060000001|1',
  'La projection publique bascule sur le repli d''enseigne et ne sert plus que la date restante');
reset role;
select is((select concat_ws('|', coalesce(phone::text, '∅'), channel, proposal_step)
           from prive.public_contact_agreements where campus_id = pg_temp.s(11) order by id desc limit 1),
  '∅|espace_ecole|acceptation',
  'Le retrait est tracé en privé');

-- 9. Retour arrière quand une acceptée repasse à revérifier -----------------------------------------------------------------

select pg_temp.suite(pg_temp.s(11));
update prive.page_proposals set status = 'a_reverifier', status_reason = 'essai retour' where id = pg_temp.p(3);
select is((select public_phone::text from public.campuses where id = pg_temp.s(11)), '242062222222',
  'Le retour arrière rend le numéro B d''avant le retrait');
select is((select count(*)::int from public.campus_enrollment_deadlines where campus_id = pg_temp.s(11)), 2,
  'Le retour arrière restaure la date limite 2026-2027 retirée');
select is((select proposal_step from prive.public_contact_agreements where campus_id = pg_temp.s(11) order by id desc limit 1),
  'retour', 'Le retour du téléphone est tracé');
select is((select proposal_step from prive.campus_enrollment_history where campus_id = pg_temp.s(11) order by id desc limit 1),
  'retour', 'Le retour de la date d''inscription est tracé');

-- 10. Page non confirmée (Moungali, sans enseigne) : ajout, acceptation, constat autorisé (contrairement au mot) ------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('P'));
select is((select concat_ws('|', confirmed, coalesce(public_phone, '∅'), coalesce(signboard_phone, '∅'))
           from public.my_campus_contact(pg_temp.s(12))),
  'f|∅|∅',
  'Moungali est non confirmée, sans téléphone ni numéro d''enseigne');
select is(pg_temp.envoyer(pg_temp.p(4), pg_temp.s(12),
          '{"phone_change": {"phone": "242064444444", "consent": true}, "deadline_changes": []}'::jsonb),
  'envoyee:false',
  'Paul (mandat établissement) ajoute un numéro public sur Moungali');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.suite(pg_temp.s(12));
select is(pg_temp.decider(pg_temp.p(4), 'accepter'), 'acceptee:false',
  'NTanova accepte sur la page non confirmée');
select set_config('essai.rev_m1', pg_temp.rev(pg_temp.s(12))::text, true);
select is(pg_temp.constater(pg_temp.s(12), current_setting('essai.rev_m1')::uuid), 'en_ligne',
  'Le contact se constate même sur une page non confirmée (seul WhatsApp demande une page confirmée)');

-- 11. Conflit de catalogue (`PT409`) et révision plus récente (remplacée vs encore servie) ----------------------------------

select pg_temp.qui(pg_temp.c('P'));
select is(pg_temp.envoyer(pg_temp.p(5), pg_temp.s(12),
          jsonb_build_object('phone_change', null, 'deadline_changes', jsonb_build_array(jsonb_build_object('school_year', '2026-2027', 'deadline', pg_temp.demain(45))))),
  'envoyee:false',
  'Paul propose une date d''inscription sur Moungali');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.suite(pg_temp.s(12));
select public.set_school_public_contact(pg_temp.s(12), '242065555555', '2026-11-20', 'directeur', 'appel');
select throws_ok(format($$select pg_temp.decider(%L, 'accepter')$$, pg_temp.p(5)), 'PT409', null,
  'Si le catalogue contact a changé entre-temps, l''acceptation est refusée (PT409)');
select is(pg_temp.decider(pg_temp.p(5), 'refuser', 'Le numéro a changé entre-temps, merci de renvoyer.'), 'refusee:false',
  'NTanova peut refuser avec une phrase');

-- Nouvelle proposition acceptée sur Moungali, puis une date ajoutée par l'admin : la révision plus récente garde le numéro proposé -> en_ligne !
select pg_temp.qui(pg_temp.c('P'));
select is(pg_temp.envoyer(pg_temp.p(6), pg_temp.s(12),
          '{"phone_change": {"phone": "242066666666", "consent": true}, "deadline_changes": []}'::jsonb),
  'envoyee:false',
  'Paul propose un nouveau numéro sur Moungali');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.suite(pg_temp.s(12));
select is(pg_temp.decider(pg_temp.p(6), 'accepter'), 'acceptee:false', 'NTanova accepte le numéro');
select pg_temp.suite(pg_temp.s(12));
select public.set_campus_enrollment_deadline(pg_temp.s(12), null, '2026-2027', pg_temp.demain(40)::date, '2026-11-20');
select set_config('essai.rev_m2', pg_temp.rev(pg_temp.s(12))::text, true);
select is(pg_temp.constater(pg_temp.s(12), current_setting('essai.rev_m2')::uuid), 'en_ligne',
  'Une révision plus récente qui garde le numéro accepté (autre champ modifié) confirme la mise en ligne');

-- Nouvelle proposition acceptée puis écrasée par l'administration -> remplacee !
select pg_temp.qui(pg_temp.c('P'));
select is(pg_temp.envoyer(pg_temp.p(7), pg_temp.s(12),
          '{"phone_change": {"phone": "242067777777", "consent": true}, "deadline_changes": []}'::jsonb),
  'envoyee:false',
  'Paul propose encore un numéro sur Moungali');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.suite(pg_temp.s(12));
select is(pg_temp.decider(pg_temp.p(7), 'accepter'), 'acceptee:false', 'NTanova accepte');
select pg_temp.suite(pg_temp.s(12));
select public.set_school_public_contact(pg_temp.s(12), '242068888888', '2026-11-21', 'directeur', 'appel');
select set_config('essai.rev_m3', pg_temp.rev(pg_temp.s(12))::text, true);
select is(pg_temp.constater(pg_temp.s(12), current_setting('essai.rev_m3')::uuid), 'remplacee',
  'Une révision plus récente qui écrase le numéro accepté passe la proposition en « remplacee »');

-- 12. Retrait par l'auteur ---------------------------------------------------------------------------------------------------

select pg_temp.qui(pg_temp.c('R'));
select is(pg_temp.envoyer(pg_temp.p(8), pg_temp.s(11),
          '{"phone_change": {"phone": "242069999999", "consent": true}, "deadline_changes": []}'::jsonb),
  'envoyee:false', 'Rose propose une correction sur Plateau');
select is(public.withdraw_page_proposal(pg_temp.p(8), pg_temp.version(pg_temp.p(8)))::text, 'retiree',
  'Rose peut retirer sa proposition avant relecture');
select pg_temp.qui(pg_temp.c('P'));
select throws_ok(format($$select public.withdraw_page_proposal(%L, %s)$$, pg_temp.p(8), pg_temp.version(pg_temp.p(8))), 'PT404', null,
  'Un autre compte ne retire pas la proposition de Rose');

-- 13. Délégation explicite pour le numéro public (arbitrage mandats) ---------------------------------------------------------

-- Paul (responsable) et Rose (tient_la_page déléguée) ont `autoriser_contact` ; Lina (tient_la_page sans délégation) non.
select is(public.school_membership_allows(pg_temp.s(11), 'autoriser_contact'), true,
  'Paul (responsable) est autorisé sur le numéro public');
select pg_temp.qui(pg_temp.c('R'));
select is(public.school_membership_allows(pg_temp.s(11), 'autoriser_contact'), true,
  'Rose (tient_la_page avec délégation explicite) est autorisée sur Plateau');
select is(public.school_membership_allows(pg_temp.s(12), 'autoriser_contact'), false,
  'La délégation de Rose reste limitée à son site Plateau (refusée sur Moungali)');
select pg_temp.qui(pg_temp.c('L'));
select is(public.school_membership_allows(pg_temp.s(11), 'proposer_site'), true,
  'Lina (tient_la_page sans délégation) garde le droit de proposer sur Plateau');
select is(public.school_membership_allows(pg_temp.s(11), 'autoriser_contact'), false,
  'Lina (sans délégation) n''a pas autoriser_contact');
select is((select can_authorize_public_phone from public.my_campus_contact(pg_temp.s(11))), false,
  'my_campus_contact annonce can_authorize_public_phone = false à Lina');

-- Lina ne peut ni modifier, ni retirer le numéro public, ni combiner numéro + date limite.
select throws_ok(format($$select pg_temp.envoyer(%L, %L, '{"phone_change": {"phone": "242069111111", "consent": true}, "deadline_changes": []}'::jsonb)$$,
                        pg_temp.p(9), pg_temp.s(11)), '42501', null,
  'Lina (sans délégation) est refusée (42501) pour corriger le numéro public');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, '{"phone_change": {"phone": null, "consent": false}, "deadline_changes": []}'::jsonb)$$,
                        pg_temp.p(9), pg_temp.s(11)), '42501', null,
  'Lina (sans délégation) est refusée (42501) pour retirer le numéro public');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, jsonb_build_object('phone_change', jsonb_build_object('phone', '242069111111', 'consent', true), 'deadline_changes', jsonb_build_array(jsonb_build_object('school_year', '2028-2029', 'deadline', pg_temp.demain(120)))))$$,
                        pg_temp.p(9), pg_temp.s(11)), '42501', null,
  'Lina (sans délégation) est refusée (42501) même si une date limite accompagne le numéro');

-- En revanche, Lina peut proposer une date limite d'inscription seule (et NTanova relit avant parution).
select is(pg_temp.envoyer(pg_temp.p(9), pg_temp.s(11),
          jsonb_build_object('phone_change', null, 'deadline_changes', jsonb_build_array(jsonb_build_object('school_year', '2028-2029', 'deadline', pg_temp.demain(120))))),
  'envoyee:false',
  'Lina (sans délégation) peut toujours proposer une date limite d''inscription seule');
select is(public.withdraw_page_proposal(pg_temp.p(9), pg_temp.version(pg_temp.p(9)))::text, 'retiree',
  'Lina retire sa proposition de date seule');

-- Gestion de la délégation par l'administration (`set_school_membership_phone_delegation`)
select throws_ok(format($$select public.set_school_membership_phone_delegation(%L, true, 'essai non admin')$$,
                        current_setting('essai.m_lina')), '42501', null,
  'Un compte non admin ne peut pas accorder la délégation (42501)');
select pg_temp.qui(pg_temp.c('A'));
select throws_ok(format($$select public.set_school_membership_phone_delegation(%L, true, 'pour responsable')$$,
                        current_setting('essai.m_paul')), '22023', null,
  'La délégation ne vise pas un responsable (22023)');
select throws_ok(format($$select public.set_school_membership_phone_delegation(%L, true, 'ok')$$,
                        current_setting('essai.m_lina')), '22023', null,
  'Un motif trop court est refusé (22023)');
select lives_ok(format($$select public.set_school_membership_phone_delegation(%L, true, 'Accord téléphonique de la directrice')$$,
                       current_setting('essai.m_lina')),
  'NTanova accorde la délégation explicite à Lina');
select pg_temp.qui(pg_temp.c('L'));
select is(pg_temp.envoyer(pg_temp.p(10), pg_temp.s(11),
          '{"phone_change": {"phone": "242069222222", "consent": true}, "deadline_changes": []}'::jsonb),
  'envoyee:false',
  'Une fois déléguée, Lina peut proposer le numéro public');
select is(public.withdraw_page_proposal(pg_temp.p(10), pg_temp.version(pg_temp.p(10)))::text, 'retiree',
  'Lina retire sa proposition de numéro');
select pg_temp.qui(pg_temp.c('A'));
select lives_ok(format($$select public.set_school_membership_phone_delegation(%L, false, 'Fin de délégation demandée par la direction')$$,
                       current_setting('essai.m_lina')),
  'NTanova retire la délégation de Lina');
select pg_temp.qui(pg_temp.c('L'));
select throws_ok(format($$select pg_temp.envoyer(%L, %L, '{"phone_change": {"phone": "242069333333", "consent": true}, "deadline_changes": []}'::jsonb)$$,
                        pg_temp.p(11), pg_temp.s(11)), '42501', null,
  'Dès le retrait de la délégation, Lina ne peut plus proposer de numéro public (42501)');
reset role;
select is((select string_agg(action, ',' order by id) from prive.journal_mandats
           where membership_id = current_setting('essai.m_lina')::uuid
             and action in ('delegation_contact_accordee', 'delegation_contact_retiree')),
  'delegation_contact_accordee,delegation_contact_retiree',
  'L''octroi et le retrait de la délégation sont tracés dans prive.journal_mandats');

select * from finish();
rollback;
