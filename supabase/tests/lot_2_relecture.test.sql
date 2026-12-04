-- Lot 2 SaaS, deuxième PR (ticket 258) : la relecture de NTanova et la mise en ligne constatée. Ce que la base garantit :
-- la révision des horaires tirée à chaque changement et seulement alors ; les refus par rôle ; le dialogue de précision
-- (question, réponse de l'école, contenu d'origine intact, rejouable) ; l'acceptation qui n'écrit que les horaires et
-- relit la fiche (changement concurrent, site rattaché ailleurs) ; le constat à l'URL publique (construction échouée,
-- révisions successives, remplacement par une saisie de l'administration) ; une proposition à revérifier jamais mise en
-- ligne sans relecture ; une reprise après restauration (le catalogue reprend les horaires d'avant la correction, que la
-- nouvelle relecture réécrit : `20261206200000`) ; le délai ; l'historique protégé.
-- Établissements fictifs.

begin;
create extension if not exists pgtap with schema extensions;
select plan(99);

-- Mise en place (propriétaire) ------------------------------------------------------------------------------------------

select public.register_account(v.id::uuid, v.nom) from (values
  ('00000000-0000-4000-8000-0000000009d1', 'Ada'), ('00000000-0000-4000-8000-0000000009a1', 'Rose'),
  ('00000000-0000-4000-8000-0000000009a2', 'Paul'), ('00000000-0000-4000-8000-0000000009a3', 'Léa'),
  ('00000000-0000-4000-8000-0000000009a5', 'Nina'), ('00000000-0000-4000-8000-0000000009a9', 'Xavier')) v(id, nom);
insert into prive.admins (id) values ('00000000-0000-4000-8000-0000000009d1');

insert into public.institutions (id, name, kind) values
  ('a9000000-0000-4000-8000-000000000001', '[Exemple] École des Palmiers', 'privee'),
  ('a9000000-0000-4000-8000-000000000002', '[Exemple] Complexe scolaire Les Manguiers', 'privee'),
  ('a9000000-0000-4000-8000-000000000003', '[Exemple] Groupe scolaire du Fleuve', 'privee');
insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, 'publiee'
from (values
  ('b9000000-0000-4000-8000-000000000011', 'a9000000-0000-4000-8000-000000000001', 'essai3-palmiers', null),
  ('b9000000-0000-4000-8000-000000000021', 'a9000000-0000-4000-8000-000000000002', 'essai3-manguiers-centre', 'Centre'),
  ('b9000000-0000-4000-8000-000000000022', 'a9000000-0000-4000-8000-000000000002', 'essai3-manguiers-annexe', 'Annexe'),
  ('b9000000-0000-4000-8000-000000000031', 'a9000000-0000-4000-8000-000000000003', 'essai3-fleuve', null)
) v(id, inst, slug, label)
cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;

create function pg_temp.qui(p_sub text) returns void language sql as $$
  select set_config('request.jwt.claims',
    case when p_sub is null then '' else json_build_object('sub', p_sub, 'role', 'authenticated')::text end, true);
$$;
create function pg_temp.ouvrir(p_compte text, p_institution text, p_campus text, p_role text) returns uuid language sql as $$
  insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name)
  values (p_compte::uuid, p_institution::uuid, p_campus::uuid, p_role, '', case when p_campus is not null then '' end)
  returning id;
$$;
create function pg_temp.c(p text) returns text language sql immutable as $$
  select '00000000-0000-4000-8000-0000000009' || case p when 'A' then 'd1' when 'R' then 'a1' when 'P' then 'a2'
    when 'L' then 'a3' when 'N' then 'a5' when 'X' then 'a9' end;
$$;
create function pg_temp.e(p int) returns text language sql immutable as $$ select 'a9000000-0000-4000-8000-00000000000' || p $$;
create function pg_temp.s(p int) returns uuid language sql immutable as $$ select ('b9000000-0000-4000-8000-0000000000' || p)::uuid $$;
create function pg_temp.p(p int) returns uuid language sql immutable as $$ select ('c9000000-0000-4000-8000-0000000000' || lpad(p::text, 2, '0'))::uuid $$;
create function pg_temp.r(p int) returns uuid language sql immutable as $$ select ('d9000000-0000-4000-8000-0000000000' || lpad(p::text, 2, '0'))::uuid $$;
-- Lues avec les droits du propriétaire, appelées sous un compte.
create function pg_temp.base(p_campus uuid) returns jsonb language sql security definer as $$
  select prive.base_de_rubrique(c, 'horaires') from public.campuses c where c.id = p_campus;
$$;
create function pg_temp.rev(p_campus uuid) returns uuid language sql security definer as $$
  select shifts_revision from public.campuses where id = p_campus;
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
create function pg_temp.h(variadic p text[]) returns jsonb language sql immutable as $$ select jsonb_build_object('shifts', to_jsonb(p)) $$;
-- Envoyer, sous le compte courant.
create function pg_temp.envoyer(p_id uuid, p_campus uuid, variadic p text[]) returns text language sql as $$
  select status::text from public.submit_page_proposal(p_id, p_campus, 'horaires', pg_temp.base(p_campus), pg_temp.h(variadic p));
$$;
create function pg_temp.decider(p_id uuid, p_decision text, p_message text default null) returns text language sql as $$
  select status::text || ':' || replayed from public.decide_page_proposal(p_id, pg_temp.version(p_id), p_decision, p_message);
$$;
create function pg_temp.constater(p_campus uuid, p_vue uuid) returns text language sql as $$
  select coalesce(string_agg(status::text, ',' order by proposal_id), '') from public.record_public_revision(p_campus, 'horaires', pg_temp.url(p_campus), p_vue);
$$;
create function pg_temp.profil(p_campus uuid) returns text language sql as $$
  select concat_ws(' | ', c.shifts::text, c.shifts_source, c.shifts_declared_on, c.teaching_languages::text, c.languages_source,
                   c.languages_declared_on)
  from public.campuses c where c.id = p_campus;
$$;

select set_config('essai.m_rose', pg_temp.ouvrir(pg_temp.c('R'), pg_temp.e(1), pg_temp.s(11)::text, 'tient_la_page')::text, true);
select pg_temp.ouvrir(pg_temp.c('P'), pg_temp.e(2), null, 'responsable');
select pg_temp.ouvrir(pg_temp.c('L'), pg_temp.e(2), pg_temp.s(21)::text, 'tient_la_page');
select pg_temp.ouvrir(pg_temp.c('N'), pg_temp.e(3), pg_temp.s(31)::text, 'tient_la_page');

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(pg_temp.s(11), '{matin}', '{francais,lingala}', '2026-11-20', 'ecole');
select public.set_campus_profile(pg_temp.s(21), '{journee}', '{francais}', '2026-11-18', 'administration');
select public.set_campus_profile(pg_temp.s(22), '{matin}', '{}', '2026-11-18', 'administration');
reset role;

-- 1. Droits ------------------------------------------------------------------------------------------------------------------

select is((select string_agg(p.proname, ',' order by p.proname collate "C") from pg_proc p
           where p.pronamespace = 'public'::regnamespace and has_function_privilege('authenticated', p.oid, 'execute')
             and p.proname in ('admin_page_proposals', 'answer_page_proposal', 'decide_page_proposal', 'record_public_revision')),
  'admin_page_proposals,answer_page_proposal,decide_page_proposal,record_public_revision',
  'Les gestes de relecture sont ouverts aux comptes connectés (chacun garde son accès)');
select is((select string_agg(p.proname || ':' || r, ',') from pg_proc p, unnest(array['anon', 'service_role']) r
           where p.pronamespace = 'public'::regnamespace and has_function_privilege(r, p.oid, 'execute')
             and p.proname in ('admin_page_proposals', 'answer_page_proposal', 'decide_page_proposal', 'record_public_revision')),
  null, 'Ni un visiteur ni le service ne les exécutent');
select is((select string_agg(p.proname, ',') from pg_proc p
           where p.pronamespace = 'prive'::regnamespace and has_function_privilege('authenticated', p.oid, 'execute')
             and p.proname in ('revision_des_horaires', 'echeance_mise_en_ligne', 'dialogue_de')),
  null, 'Les fonctions internes restent hors de l''API');
select is((select string_agg(c.relname, ',') from pg_class c
           where c.oid in ('prive.page_proposal_messages'::regclass, 'prive.constats_publication'::regclass) and not c.relrowsecurity),
  null, 'La RLS est active sur le dialogue et les constats');
select is((select count(*)::int from information_schema.role_table_grants g
           where g.table_schema = 'prive' and g.table_name in ('page_proposal_messages', 'constats_publication')
             and g.grantee in ('anon', 'authenticated', 'service_role')), 0, 'Aucun rôle de l''API ne lit ni n''écrit ces tables');

-- 2. La révision des horaires ------------------------------------------------------------------------------------------------

select set_config('essai.rev0', pg_temp.rev(pg_temp.s(11))::text, true);
select isnt(current_setting('essai.rev0'), null, 'Des horaires ont une révision');
select is((select shifts_revision from public.public_campuses where id = pg_temp.s(11)), current_setting('essai.rev0')::uuid,
  'La projection publique la donne');
select isnt(pg_temp.rev(pg_temp.s(31)), null, 'Une fiche sans horaires a aussi une révision');
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(pg_temp.s(11), '{matin}', '{francais,lingala}', '2026-11-21', 'ecole');
select public.set_campus_profile(pg_temp.s(11), '{matin}', '{anglais,francais,lingala}', '2026-11-21', 'ecole');
reset role;
select is(pg_temp.rev(pg_temp.s(11)), current_setting('essai.rev0')::uuid,
  'Redire les horaires ou changer les langues ne change pas la révision');
update public.campuses set shifts_revision = gen_random_uuid() where id = pg_temp.s(11);
select is(pg_temp.rev(pg_temp.s(11)), current_setting('essai.rev0')::uuid, 'Une révision ne se force pas à la main');
-- Remettre les langues de départ, avec leur provenance d'école.
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(pg_temp.s(11), '{matin}', '{francais,lingala}', '2026-11-20', 'ecole');
reset role;

-- 3. Refus par rôle ----------------------------------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select is(pg_temp.envoyer(pg_temp.p(1), pg_temp.s(11), 'matin', 'soir'), 'envoyee', 'Rose propose « matin, soir » pour les Palmiers');
select throws_ok($$select * from public.admin_page_proposals('a_traiter')$$, '42501', null, 'Rose ne lit pas la file de NTanova');
select throws_ok(format($$select * from public.decide_page_proposal(%L, 1, 'accepter', null)$$, pg_temp.p(1)), '42501', null,
  'Rose n''accepte pas sa propre proposition');
select throws_ok(format($$select * from public.record_public_revision(%L, 'horaires', %L, null)$$, pg_temp.s(11), pg_temp.url(pg_temp.s(11))),
  '42501', null, 'Rose ne constate pas la mise en ligne');
select pg_temp.qui(pg_temp.c('X'));
select throws_ok(format($$select * from public.decide_page_proposal(%L, 1, 'refuser', 'Non.')$$, pg_temp.p(1)), '42501', null,
  'Un compte sans rôle ne décide rien');
reset role;
set local role anon;
select throws_ok($$select * from public.admin_page_proposals('a_traiter')$$, '42501', null, 'Un visiteur n''exécute pas la file');
reset role;

-- 4. La précision et la réponse de l'école -----------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is((select string_agg(institution_name || ':' || status || ':' || (proposed -> 'shifts')::text || ':' || coalesce(author_name, '?'), ',')
           from public.admin_page_proposals('a_traiter')),
  '[Exemple] École des Palmiers:envoyee:["matin", "soir"]:Rose', 'La file montre le site, la proposition et son auteur');
select throws_ok(format($$select pg_temp.decider(%L, 'preciser', ' ')$$, pg_temp.p(1)), '22023', null,
  'Une précision dit sa question');
select is(pg_temp.decider(pg_temp.p(1), 'preciser', 'Le soir, est-ce pour les adultes ?'), 'precision_demandee:false',
  'NTanova demande une précision');
select is((select status::text || ':' || replayed from public.decide_page_proposal(pg_temp.p(1), 1, 'preciser', 'Le soir, est-ce pour les adultes ?')),
  'precision_demandee:true', 'La même décision rejouée ne réécrit rien');
select throws_ok(format($$select * from public.decide_page_proposal(%L, 1, 'preciser', 'Une autre question ?')$$, pg_temp.p(1)),
  'PT409', null, 'Un autre texte avec la même ancienne version ne passe pas pour la décision déjà prise');
select is((select count(*)::int from public.admin_page_proposals('attente_ecole')), 1, 'Elle passe dans « En attente de l''école »');

select pg_temp.qui(pg_temp.c('R'));
select is((select status_reason || ' | ' || (messages -> 0 ->> 'genre') || ' | ' || (messages -> 0 ->> 'auteur')
           from public.my_page_proposals(pg_temp.s(11)) where proposal_id = pg_temp.p(1)),
  'Le soir, est-ce pour les adultes ? | precision | ntanova', 'Rose lit la question à son retour');
select throws_ok(format($$select * from public.answer_page_proposal(%L, 1, %L, 'Oui, cours du soir.')$$, pg_temp.p(1), pg_temp.r(1)),
  'PT409', null, 'Une réponse sur une version dépassée demande de relire');
select throws_ok(format($$select * from public.answer_page_proposal(%L, %s, %L, 'ok')$$, pg_temp.p(1), pg_temp.version(pg_temp.p(1)), pg_temp.r(1)),
  '22023', null, 'Une réponse trop courte ne part pas');
select pg_temp.qui(pg_temp.c('X'));
select throws_ok(format($$select * from public.answer_page_proposal(%L, %s, %L, 'Je réponds.')$$, pg_temp.p(1), pg_temp.version(pg_temp.p(1)), pg_temp.r(2)),
  '42501', null, 'Un compte sans mandat ne répond pas');
select pg_temp.qui(pg_temp.c('N'));
select throws_ok(format($$select * from public.answer_page_proposal(%L, %s, %L, 'Je réponds.')$$, pg_temp.p(1), pg_temp.version(pg_temp.p(1)), pg_temp.r(2)),
  '42501', null, 'Une autre école ne répond pas');
select pg_temp.qui(pg_temp.c('R'));
select is((select status::text || ':' || replayed from public.answer_page_proposal(pg_temp.p(1), pg_temp.version(pg_temp.p(1)), pg_temp.r(1),
                                                                                  '  Oui, des cours du soir pour adultes.  ')),
  'envoyee:false', 'Rose répond ; la proposition repasse chez NTanova');
select is((select status::text || ':' || replayed from public.answer_page_proposal(pg_temp.p(1), 1, pg_temp.r(1), 'Oui, des cours du soir pour adultes.')),
  'envoyee:true', 'La même réponse rejouée (réseau perdu) ne s''écrit qu''une fois');
select throws_ok(format($$select * from public.answer_page_proposal(%L, 1, %L, 'Autre texte.')$$, pg_temp.p(1), pg_temp.r(1)), 'PT409', null,
  'Le même identifiant avec un autre texte est refusé');
select throws_ok(format($$select * from public.answer_page_proposal(%L, %s, %L, 'Encore une fois.')$$, pg_temp.p(1), pg_temp.version(pg_temp.p(1)), pg_temp.r(3)),
  'PT409', null, 'Sans question en attente, pas de réponse');
reset role;
select is((select (proposed -> 'shifts')::text || ' ' || (base -> 'shifts')::text from prive.page_proposals where id = pg_temp.p(1)),
  '["matin", "soir"] ["matin"]', 'La proposition d''origine reste intacte');
select is((select string_agg(author_kind || ':' || kind || ':' || body, ' / ' order by at, id) from prive.page_proposal_messages where proposal_id = pg_temp.p(1)),
  'ntanova:precision:Le soir, est-ce pour les adultes ? / ecole:reponse:Oui, des cours du soir pour adultes.',
  'Le dialogue garde la question et la réponse, dans l''ordre');

-- 5. Accepter : seulement les horaires ---------------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select throws_ok(format($$select * from public.decide_page_proposal(%L, 1, 'accepter', null)$$, pg_temp.p(1)), 'PT409', null,
  'Accepter une version dépassée demande de relire');
select is(pg_temp.decider(pg_temp.p(1), 'accepter'), 'acceptee:false', 'NTanova accepte');
reset role;
select is(pg_temp.profil(pg_temp.s(11)),
  '{matin,soir} | ecole | ' || (select (submitted_at at time zone 'Africa/Brazzaville')::date from prive.page_proposals where id = pg_temp.p(1))
  || ' | {francais,lingala} | ecole | 2026-11-20',
  'Les horaires prennent la proposition (école, jour de l''envoi) ; les langues et leur provenance ne bougent pas');
select set_config('essai.rev1', pg_temp.rev(pg_temp.s(11))::text, true);
select is((select applied_revision from prive.page_proposals where id = pg_temp.p(1)), current_setting('essai.rev1')::uuid,
  'La proposition retient la révision écrite');
select isnt(current_setting('essai.rev1'), current_setting('essai.rev0'), 'Une nouvelle révision est tirée');
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is((select status::text || ':' || replayed from public.decide_page_proposal(pg_temp.p(1), pg_temp.version(pg_temp.p(1)) - 1, 'accepter', null)), 'acceptee:true',
  'Un double appui sur « Accepter » ne réécrit rien');
select throws_ok(format($$select pg_temp.decider(%L, 'refuser', 'Non.')$$, pg_temp.p(1)), 'PT409', null,
  'Une proposition acceptée ne se refuse plus');
select is((select due_at > accepted_at from public.admin_page_proposals('a_publier') where proposal_id = pg_temp.p(1)), true,
  'La file « À mettre en ligne » donne l''échéance');
select pg_temp.qui(pg_temp.c('R'));
select is((select status::text from public.my_page_proposals(pg_temp.s(11)) where proposal_id = pg_temp.p(1)), 'acceptee',
  'L''école lit « acceptée, en attente de mise en ligne »');
reset role;

-- 6. Refuser -----------------------------------------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('L'));
select is(pg_temp.envoyer(pg_temp.p(2), pg_temp.s(21), 'soir'), 'envoyee', 'Léa propose « soir » pour le Centre');
select pg_temp.qui(pg_temp.c('A'));
select throws_ok(format($$select pg_temp.decider(%L, 'refuser', null)$$, pg_temp.p(2)), '22023', null, 'Un refus dit pourquoi');
select is(pg_temp.decider(pg_temp.p(2), 'refuser', 'Le Centre n''ouvre pas le soir d''après notre visite.'), 'refusee:false', 'NTanova refuse');
select pg_temp.qui(pg_temp.c('L'));
select is((select status || ' | ' || status_reason from public.my_page_proposals(pg_temp.s(21)) where proposal_id = pg_temp.p(2)),
  'refusee | Le Centre n''ouvre pas le soir d''après notre visite.', 'Léa lit le refus et sa raison');
select throws_ok(format($$select public.withdraw_page_proposal(%L, %s)$$, pg_temp.p(2), pg_temp.version(pg_temp.p(2))), 'PT409', null,
  'Une proposition refusée ne se retire plus');
reset role;
select is(pg_temp.profil(pg_temp.s(21)), '{journee} | administration | 2026-11-18 | {francais} | administration | 2026-11-18',
  'Un refus ne touche pas la fiche');

-- 7. Un changement concurrent de la fiche ------------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('P'));
select is(pg_temp.envoyer(pg_temp.p(3), pg_temp.s(22), 'matin', 'apres_midi'), 'envoyee', 'Paul propose pour l''Annexe');
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(pg_temp.s(22), '{journee}', '{}', '2026-11-29', 'administration');
select throws_ok(format($$select pg_temp.decider(%L, 'accepter')$$, pg_temp.p(3)), 'PT409', null,
  'Les horaires ont changé depuis l''envoi : l''acceptation est refusée');
select is(pg_temp.decider(pg_temp.p(3), 'preciser', 'Nous avons noté « journée » entre-temps : confirmez-vous ?'), 'precision_demandee:false',
  'NTanova demande alors une précision');
reset role;
select is((select shifts::text from public.campuses where id = pg_temp.s(22)), '{journee}', 'La fiche garde la saisie de l''administration');

-- 8. Le constat à l'URL publique ---------------------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select throws_ok(format($$select * from public.record_public_revision(%L, 'horaires', 'https://essai.ntanova.com/ecoles/x/', %L)$$,
                        pg_temp.s(11), current_setting('essai.rev1')), '22023', null, 'Un constat ailleurs qu''à l''URL publique est refusé');
select is(pg_temp.constater(pg_temp.s(11), current_setting('essai.rev0')::uuid), 'acceptee',
  'Construction échouée : l''ancienne révision est servie, la proposition reste en attente');
select is(pg_temp.constater(pg_temp.s(11), null), 'acceptee', 'Une page sans révision ne met rien en ligne');
-- Lot D (`20261204100000`) : le moment de construction lu dans la page servie se garde avec la mise en ligne.
select throws_ok(format($$select * from public.record_public_revision(%L, 'horaires', %L, %L, now() + interval '1 hour')$$,
                        pg_temp.s(11), pg_temp.url(pg_temp.s(11)), current_setting('essai.rev1')), '22023', null,
  'Un moment de construction dans l''avenir est refusé');
select set_config('essai.construite', (now() - interval '20 minutes')::text, true);
select is((select string_agg(status::text, ',') from public.record_public_revision(pg_temp.s(11), 'horaires', pg_temp.url(pg_temp.s(11)),
            current_setting('essai.rev1')::uuid, current_setting('essai.construite')::timestamptz)), 'en_ligne',
  'La révision acceptée est servie : en ligne');
select is(pg_temp.constater(pg_temp.s(11), current_setting('essai.rev1')::uuid), '', 'Un second constat ne trouve plus rien à mettre en ligne');
reset role;
select is((select online_url = pg_temp.url(pg_temp.s(11)) and online_at is not null from prive.page_proposals where id = pg_temp.p(1)), true,
  'La mise en ligne garde l''adresse et le moment du constat');
select is((select online_built_at from prive.page_proposals where id = pg_temp.p(1)), current_setting('essai.construite')::timestamptz,
  'Et le moment de construction de la page servie');
select is((select string_agg(case when built_at is null then '-' when built_at = current_setting('essai.construite')::timestamptz then 'lu' else '?' end,
                              ' / ' order by id) from prive.constats_publication where campus_id = pg_temp.s(11)),
  '- / - / lu / -', 'Chaque constat garde le moment de construction lu, s''il y en avait un');
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is((select online_built_at from public.admin_page_proposals('closes') where proposal_id = pg_temp.p(1)),
  current_setting('essai.construite')::timestamptz, 'La file de l''administration le rend, pour mesurer');
reset role;
select is((select string_agg(coalesce(result::text, ''), ' / ' order by id) from prive.constats_publication where campus_id = pg_temp.s(11)),
  '[{"etat": "acceptee", "proposition": "' || pg_temp.p(1) || '"}] / [{"etat": "acceptee", "proposition": "' || pg_temp.p(1)
  || '"}] / [{"etat": "en_ligne", "proposition": "' || pg_temp.p(1) || '"}] / []', 'Chaque constat s''écrit, même sans effet');

-- 9. Plusieurs révisions qui se succèdent, et une saisie de l'administration ---------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select is(pg_temp.envoyer(pg_temp.p(4), pg_temp.s(11), 'soir'), 'envoyee', 'Rose propose « soir »');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.decider(pg_temp.p(4), 'accepter');
select set_config('essai.rev4', pg_temp.rev(pg_temp.s(11))::text, true);
select pg_temp.qui(pg_temp.c('R'));
select is(pg_temp.envoyer(pg_temp.p(5), pg_temp.s(11), 'apres_midi'), 'envoyee', 'Puis « après-midi », avant toute mise en ligne');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.decider(pg_temp.p(5), 'accepter');
select set_config('essai.rev5', pg_temp.rev(pg_temp.s(11))::text, true);
select is(pg_temp.constater(pg_temp.s(11), current_setting('essai.rev4')::uuid), 'en_ligne,acceptee',
  'La première révision servie : elle est en ligne, la seconde attend');
select is(pg_temp.constater(pg_temp.s(11), current_setting('essai.rev5')::uuid), 'en_ligne', 'Puis la seconde');

select pg_temp.qui(pg_temp.c('R'));
select pg_temp.envoyer(pg_temp.p(6), pg_temp.s(11), 'matin');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.decider(pg_temp.p(6), 'accepter');
select public.set_campus_profile(pg_temp.s(11), '{journee}', '{francais,lingala}', '2026-11-30', 'administration');
select set_config('essai.rev7', pg_temp.rev(pg_temp.s(11))::text, true);
select is(pg_temp.constater(pg_temp.s(11), current_setting('essai.rev7')::uuid), 'remplacee',
  'La saisie de l''administration est servie à sa place : la proposition est « remplacée », jamais « en ligne »');
reset role;
select is((select online_built_at from prive.page_proposals where id = pg_temp.p(6)), null,
  'Une proposition remplacée ne garde aucun moment de construction');
set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select is((select status::text from public.my_page_proposals(pg_temp.s(11)) where proposal_id = pg_temp.p(6)), 'remplacee',
  'L''école le lit');
reset role;

-- 10. Un transfert de site après acceptation ---------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('L'));
select pg_temp.envoyer(pg_temp.p(8), pg_temp.s(21), 'matin');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.decider(pg_temp.p(8), 'accepter');
select set_config('essai.rev8', pg_temp.rev(pg_temp.s(21))::text, true);
select lives_ok(format($$select public.attach_campus_to_institution(%L, %L)$$, pg_temp.s(21), pg_temp.e(3)),
  'L''administration rattache le Centre au Fleuve après l''acceptation');
reset role;
select is(pg_temp.statut(pg_temp.p(8)), 'a_reverifier', 'L''acceptée non publiée repasse par une vérification');
select is((select shifts::text from public.public_campuses where id = pg_temp.s(21)), '{journee}',
  'Après le transfert, une construction voit les horaires antérieurs');
select isnt((select shifts_revision from public.public_campuses where id = pg_temp.s(21)), current_setting('essai.rev8')::uuid,
  'Le marqueur public vient lui aussi de la révision antérieure');
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.constater(pg_temp.s(21), current_setting('essai.rev8')::uuid), '',
  'Un ancien artefact ne suffit pas à remettre cette proposition en ligne');
select throws_ok(format($$select pg_temp.decider(%L, 'accepter')$$, pg_temp.p(8)), 'PT409', null,
  'Elle ne s''accepte plus : le site appartient à un autre établissement');
select throws_ok(format($$select pg_temp.decider(%L, 'preciser', 'Quel créneau ?')$$, pg_temp.p(8)), 'PT409', null,
  'Elle ne peut pas non plus être renvoyée à une école qui ne peut plus la lire');
select is(pg_temp.decider(pg_temp.p(8), 'refuser', 'Le site a changé d''établissement.'), 'refusee:false', 'Elle se refuse');
select is((select bool_and(campus_moved) from public.admin_page_proposals('closes') where proposal_id = pg_temp.p(8)), true,
  'La file signale le site parti ailleurs');
reset role;
select is((select shifts::text from public.public_campuses where id = pg_temp.s(21)), '{journee}',
  'Refuser la correction ne rend pas ses horaires publiables');

-- 11. La reprise après restauration ------------------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select pg_temp.envoyer(pg_temp.p(9), pg_temp.s(11), 'soir');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.decider(pg_temp.p(9), 'accepter');
reset role;
select set_config('essai.rev9', pg_temp.rev(pg_temp.s(11))::text, true);
-- La recette historique du lot D s'arrête avant la migration qui rend les horaires.
select set_config('essai.retour_horaires',
  (to_regprocedure('prive.rendre_horaires_d_avant(uuid,uuid)') is not null)::text, true);
-- Ce que fait `outils/restauration/fermer-apres-restauration.sql` à une acceptée non publiée.
update prive.page_proposals set status = 'a_reverifier', status_reason = 'restauration' where id = pg_temp.p(9);
select is((select shifts::text from public.public_campuses where id = pg_temp.s(11)) || ' '
          || (select shifts::text from public.campuses where id = pg_temp.s(11)),
  case when current_setting('essai.retour_horaires')::boolean then '{journee} {journee}' else '{journee} {soir}' end,
  'La révision en vérification reste hors de la construction, et le catalogue reflète le comportement de la version installée');
select set_config('essai.histo', (select count(*)::text from prive.school_profile_history where campus_id = pg_temp.s(11)), true);
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.constater(pg_temp.s(11), current_setting('essai.rev9')::uuid), '',
  'Après restauration, rien n''est mis en ligne avant relecture');
select is(pg_temp.decider(pg_temp.p(9), 'accepter'), 'acceptee:false', 'Relue, elle est acceptée de nouveau');
reset role;
select set_config('essai.rev9b', (select applied_revision::text from prive.page_proposals where id = pg_temp.p(9)), true);
select is((select count(*)::text from prive.school_profile_history where campus_id = pg_temp.s(11)) || ' '
          || (current_setting('essai.rev9b') <> current_setting('essai.rev9')) || ' '
          || (select shifts::text from public.campuses where id = pg_temp.s(11)),
  case when current_setting('essai.retour_horaires')::boolean
    then (current_setting('essai.histo')::int + 1) || ' true {soir}'
    else current_setting('essai.histo') || ' false {soir}'
  end,
  'Relue, elle réécrit ses horaires seulement si le catalogue les avait rendus');
select is((select shifts_revision from public.public_campuses where id = pg_temp.s(11)), current_setting('essai.rev9b')::uuid,
  'La nouvelle relecture autorise la projection à servir sa révision');
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.constater(pg_temp.s(11), current_setting('essai.rev9b')::uuid), 'en_ligne', 'Puis constatée en ligne');
reset role;

-- Une fiche peut publier une révision intermédiaire (y compris une suppression des créneaux) pendant que
-- le catalogue a déjà une version suivante. Seule la révision observée peut départager les deux propositions.
set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select pg_temp.envoyer(pg_temp.p(11), pg_temp.s(11), 'matin');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.decider(pg_temp.p(11), 'accepter');
select public.set_campus_profile(pg_temp.s(11), '{}', '{francais,lingala}', '2026-11-29', 'administration');
select set_config('essai.rev_vide', pg_temp.rev(pg_temp.s(11))::text, true);
select pg_temp.qui(pg_temp.c('R'));
select pg_temp.envoyer(pg_temp.p(12), pg_temp.s(11), 'journee');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.decider(pg_temp.p(12), 'accepter');
select is(pg_temp.constater(pg_temp.s(11), current_setting('essai.rev_vide')::uuid), 'remplacee,acceptee',
  'La version vide et intermédiaire remplace seulement la correction antérieure');
reset role;

-- 12. Un mandat retiré pendant le dialogue -----------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select pg_temp.envoyer(pg_temp.p(10), pg_temp.s(11), 'matin');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.decider(pg_temp.p(10), 'preciser', 'Seulement le matin ?');
reset role;
update public.school_memberships set status = 'retire' where id = current_setting('essai.m_rose')::uuid;
set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select throws_ok(format($$select * from public.answer_page_proposal(%L, %s, %L, 'Oui, le matin.')$$, pg_temp.p(10), pg_temp.version(pg_temp.p(10)), pg_temp.r(10)),
  '42501', null, 'Mandat retiré, session encore ouverte : Rose ne répond plus');
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.decider(pg_temp.p(10), 'refuser', 'Sans réponse de l''école.'), 'refusee:false', 'NTanova traite la proposition');
reset role;

-- 13. Le délai ---------------------------------------------------------------------------------------------------------------

select is(prive.echeance_mise_en_ligne('2026-12-03 15:00+01'), '2026-12-05 00:00+01'::timestamptz,
  'Acceptée un jeudi : avant la fin du vendredi');
select is(prive.echeance_mise_en_ligne('2026-12-04 15:00+01'), '2026-12-08 00:00+01'::timestamptz,
  'Acceptée un vendredi : avant la fin du lundi');
select is(prive.echeance_mise_en_ligne('2026-12-05 23:30+01'), '2026-12-08 00:00+01'::timestamptz,
  'Acceptée un samedi soir : avant la fin du lundi');

-- 14. États et historique protégés -------------------------------------------------------------------------------------------

select throws_ok(format($$update prive.page_proposals set status = 'en_ligne' where id = %L$$, pg_temp.p(5)), 'PT409', null,
  'Une proposition déjà en ligne ne repasse pas en ligne');
select throws_ok(format($$update prive.page_proposals set status = 'acceptee' where id = %L$$, pg_temp.p(3)), '22023', null,
  'Une acceptation sans révision est refusée');
select throws_ok(format($$update prive.page_proposals set applied_revision = gen_random_uuid(), status = 'refusee' where id = %L$$, pg_temp.p(3)),
  '42501', null, 'La révision d''une proposition ne s''écrit qu''avec son acceptation');
select throws_ok(format($$update prive.page_proposals set online_built_at = now(), status = 'refusee' where id = %L$$, pg_temp.p(3)),
  '42501', null,
  'Le moment de construction ne s''écrit qu''avec la mise en ligne');
select throws_ok($$delete from prive.page_proposal_messages$$, '42501', null, 'Le dialogue ne s''efface pas');
select throws_ok($$update prive.constats_publication set revision_seen = null$$, '42501', null, 'Un constat ne se réécrit pas');
select throws_ok($$update prive.reglages_vitrine set origine_publique = 'javascript:alert(1)'$$, '23514', null,
  'L''origine publique est une adresse http(s)');

select * from finish();
rollback;
