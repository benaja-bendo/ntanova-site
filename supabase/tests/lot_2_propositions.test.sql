-- Lot 2 SaaS, première PR (ticket 258) : proposer une correction de page, en commençant par les horaires. Ce que la base
-- garantit sans serveur d'identité : la provenance par rubrique (une correction d'horaires ne touche ni les langues ni leur
-- provenance), le droit de proposer relu sur le mandat (refus par rôle, par site, inter-écoles), l'envoi rejoué sans
-- doublon, la version de départ comparée à la fiche, le retrait par l'auteur, la suspension des entrées, la révocation
-- d'un mandat, le renvoi en vérification au rattachement et à la fusion, les états et l'historique protégés.
-- Les envois simultanés : `lot_2_propositions_concurrence.test.sql`. Établissements fictifs.

begin;
create extension if not exists pgtap with schema extensions;
select plan(82);

-- Mise en place (propriétaire) ------------------------------------------------------------------------------------------

select public.register_account(v.id::uuid, v.nom) from (values
  ('00000000-0000-4000-8000-0000000008d1', 'Ada'), ('00000000-0000-4000-8000-0000000008a1', 'Rose'),
  ('00000000-0000-4000-8000-0000000008a2', 'Paul'), ('00000000-0000-4000-8000-0000000008a3', 'Léa'),
  ('00000000-0000-4000-8000-0000000008a4', 'Marc'), ('00000000-0000-4000-8000-0000000008a5', 'Nina'),
  ('00000000-0000-4000-8000-0000000008a6', 'Zoé')) v(id, nom);
insert into prive.admins (id) values ('00000000-0000-4000-8000-0000000008d1');

insert into public.institutions (id, name, kind) values
  ('a8000000-0000-4000-8000-000000000001', '[Exemple] École des Palmiers', 'privee'),
  ('a8000000-0000-4000-8000-000000000002', '[Exemple] Complexe scolaire Les Manguiers', 'privee'),
  ('a8000000-0000-4000-8000-000000000003', '[Exemple] Groupe scolaire du Fleuve', 'privee');
insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, v.pub
from (values
  ('b8000000-0000-4000-8000-000000000011', 'a8000000-0000-4000-8000-000000000001', 'essai2-palmiers', null, 'publiee'),
  ('b8000000-0000-4000-8000-000000000021', 'a8000000-0000-4000-8000-000000000002', 'essai2-manguiers-centre', 'Centre', 'publiee'),
  ('b8000000-0000-4000-8000-000000000022', 'a8000000-0000-4000-8000-000000000002', 'essai2-manguiers-annexe', 'Annexe', 'brouillon'),
  ('b8000000-0000-4000-8000-000000000023', 'a8000000-0000-4000-8000-000000000002', 'essai2-manguiers-doublon', 'Doublon', 'brouillon'),
  ('b8000000-0000-4000-8000-000000000031', 'a8000000-0000-4000-8000-000000000003', 'essai2-fleuve', null, 'publiee')
) v(id, inst, slug, label, pub)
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
-- A = Ada (administration), R = Rose, P = Paul, L = Léa, M = Marc, N = Nina, Z = Zoé.
create function pg_temp.c(p text) returns text language sql immutable as $$
  select '00000000-0000-4000-8000-0000000008' || case p when 'A' then 'd1' when 'R' then 'a1' when 'P' then 'a2'
    when 'L' then 'a3' when 'M' then 'a4' when 'N' then 'a5' when 'Z' then 'a6' end;
$$;
create function pg_temp.e(p int) returns text language sql immutable as $$ select 'a8000000-0000-4000-8000-00000000000' || p $$;
create function pg_temp.s(p int) returns text language sql immutable as $$ select 'b8000000-0000-4000-8000-0000000000' || p $$;
create function pg_temp.p(p int) returns uuid language sql immutable as $$ select ('c8000000-0000-4000-8000-0000000000' || lpad(p::text, 2, '0'))::uuid $$;
-- La version de départ telle que `my_campus_page` la rend, lue avec les droits du propriétaire (appelée sous un compte).
create function pg_temp.base(p_campus text) returns jsonb language sql security definer as $$
  select prive.base_de_rubrique(c, 'horaires') from public.campuses c where c.id = p_campus::uuid;
$$;
create function pg_temp.horaires(variadic p text[]) returns jsonb language sql immutable as $$
  select jsonb_build_object('shifts', to_jsonb(p));
$$;
create function pg_temp.statut(p uuid) returns text language sql as $$
  select status::text from prive.page_proposals where id = p;
$$;
create function pg_temp.profil(p_campus text) returns text language sql as $$
  select concat_ws(' | ', c.shifts::text, c.shifts_source, c.shifts_declared_on, c.teaching_languages::text, c.languages_source,
                   c.languages_declared_on, c.profile_source, c.profile_declared_on)
  from public.campuses c where c.id = p_campus::uuid;
$$;

select set_config('essai.m_rose', pg_temp.ouvrir(pg_temp.c('R'), pg_temp.e(1), pg_temp.s(11), 'tient_la_page')::text, true);
select set_config('essai.m_paul', pg_temp.ouvrir(pg_temp.c('P'), pg_temp.e(2), null, 'responsable')::text, true);
select set_config('essai.m_lea', pg_temp.ouvrir(pg_temp.c('L'), pg_temp.e(2), pg_temp.s(21), 'tient_la_page')::text, true);
select set_config('essai.m_nina', pg_temp.ouvrir(pg_temp.c('N'), pg_temp.e(3), pg_temp.s(31), 'tient_la_page')::text, true);
select set_config('essai.m_zoe', pg_temp.ouvrir(pg_temp.c('Z'), pg_temp.e(3), null, 'responsable')::text, true);

-- 1. La provenance par rubrique -----------------------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(pg_temp.s(11)::uuid, '{matin}', '{francais,lingala}', '2026-11-20', 'ecole');
select public.set_campus_profile(pg_temp.s(21)::uuid, '{journee}', '{francais}', '2026-11-18', 'administration');
select public.set_campus_profile(pg_temp.s(22)::uuid, '{matin}', '{}', '2026-11-18', 'administration');
select public.set_campus_profile(pg_temp.s(31)::uuid, '{matin}', '{francais}', '2026-11-18', 'ecole');
reset role;
select is(pg_temp.profil(pg_temp.s(11)),
  '{matin} | ecole | 2026-11-20 | {francais,lingala} | ecole | 2026-11-20 | ecole | 2026-11-20',
  'Les deux rubriques dites ensemble ont la même provenance');

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(pg_temp.s(11)::uuid, '{matin,apres_midi}', '{francais,lingala}', '2026-11-25', 'administration');
reset role;
select is(pg_temp.profil(pg_temp.s(11)),
  '{apres_midi,matin} | administration | 2026-11-25 | {francais,lingala} | ecole | 2026-11-20 | administration | 2026-11-25',
  'Changer les horaires seuls ne redate pas les langues (l''ancienne paire suit la plus récente)');

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(pg_temp.s(11)::uuid, '{apres_midi,matin}', '{lingala,francais}', '2026-11-26', 'ecole');
reset role;
select is(pg_temp.profil(pg_temp.s(11)),
  '{apres_midi,matin} | ecole | 2026-11-26 | {francais,lingala} | ecole | 2026-11-26 | ecole | 2026-11-26',
  'Redire le profil sans rien changer date de nouveau les deux rubriques');

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(pg_temp.s(11)::uuid, '{apres_midi,matin}', '{anglais}', '2026-11-27', 'administration');
reset role;
select is(pg_temp.profil(pg_temp.s(11)),
  '{apres_midi,matin} | ecole | 2026-11-26 | {anglais} | administration | 2026-11-27 | administration | 2026-11-27',
  'Changer les langues seules ne redate pas les horaires');

select prive.appliquer_horaires(pg_temp.s(11)::uuid, '{matin}', 'ecole', '2026-11-28', pg_temp.c('A')::uuid, pg_temp.p(99));
select is(pg_temp.profil(pg_temp.s(11)),
  '{matin} | ecole | 2026-11-28 | {anglais} | administration | 2026-11-27 | ecole | 2026-11-28',
  'appliquer_horaires écrit les horaires et leur provenance, sans toucher aux langues ni à la leur');
select is((select h.after_data ->> 'proposition' || ' ' || (h.before_data -> 'shifts')::text || ' → ' || (h.after_data -> 'shifts')::text
           || ' ' || h.recorded_by from prive.school_profile_history h where h.campus_id = pg_temp.s(11)::uuid order by h.id desc limit 1),
  pg_temp.p(99)::text || ' ["apres_midi", "matin"] → ["matin"] ' || pg_temp.c('A'),
  'L''historique garde l''avant, l''après, la proposition et qui l''a appliquée');
select throws_ok(format($$select prive.appliquer_horaires(%L, '{}', 'ecole', '2026-11-28', null, null)$$, pg_temp.s(11)), '22023', null,
  'appliquer_horaires refuse des horaires vides');
select throws_ok(format($$select prive.appliquer_horaires(%L, '{matin}', 'ecole', '2999-01-01', null, null)$$, pg_temp.s(11)), '22023', null,
  'appliquer_horaires refuse un jour futur');
select throws_ok(format($$update public.campuses set shifts = '{soir}', shifts_source = null where id = %L$$, pg_temp.s(31)), '23514', null,
  'Des horaires sans provenance sont refusés par la base');

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(pg_temp.s(11)::uuid, '{}', '{}', null, null);
reset role;
select is(pg_temp.profil(pg_temp.s(11)), '{} | {}', 'Vider le profil retire les deux provenances et l''ancienne paire');
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(pg_temp.s(11)::uuid, '{matin}', '{francais}', '2026-11-20', 'ecole');
reset role;

-- 2. Les droits sur les objets -----------------------------------------------------------------------------------------------

select is((select string_agg(c.oid::regclass::text, ',') from pg_class c
           where c.oid in ('prive.page_proposals'::regclass, 'prive.journal_propositions'::regclass, 'prive.reglages_vitrine'::regclass)
             and not c.relrowsecurity), null, 'La RLS est active sur les propositions, leur journal et le réglage');
select is((select count(*)::int from information_schema.role_table_grants g
           where g.table_schema = 'prive' and g.table_name in ('page_proposals', 'journal_propositions', 'reglages_vitrine')
             and g.grantee in ('anon', 'authenticated', 'service_role')), 0, 'Aucun rôle de l''API ne lit ni n''écrit ces tables');
select is((select string_agg(p.proname, ',' order by p.proname collate "C") from pg_proc p
           where p.pronamespace = 'public'::regnamespace and has_function_privilege('authenticated', p.oid, 'execute')
             and p.proname in ('my_campus_page', 'my_page_proposals', 'my_proposable_sites', 'page_proposals_open',
                               'set_page_proposals_open', 'submit_page_proposal', 'withdraw_page_proposal')),
  'my_campus_page,my_page_proposals,my_proposable_sites,page_proposals_open,set_page_proposals_open,submit_page_proposal,withdraw_page_proposal',
  'Les fonctions des propositions sont ouvertes aux comptes connectés (chacune garde son accès)');
select is((select string_agg(p.proname || ':' || r, ',') from pg_proc p, unnest(array['anon', 'service_role']) r
           where p.pronamespace = 'public'::regnamespace and has_function_privilege(r, p.oid, 'execute')
             and p.proname in ('my_campus_page', 'my_page_proposals', 'my_proposable_sites', 'page_proposals_open',
                               'set_page_proposals_open', 'submit_page_proposal', 'withdraw_page_proposal')),
  null, 'Ni un visiteur ni le service ne les exécutent');
select is((select string_agg(p.proname, ',') from pg_proc p
           where p.pronamespace = 'prive'::regnamespace and has_function_privilege('authenticated', p.oid, 'execute')
             and p.proname in ('appliquer_horaires', 'mandat_pour_proposer', 'normaliser_proposition', 'base_de_rubrique', 'propositions_ouvertes')),
  null, 'Les fonctions internes, dont appliquer_horaires, restent hors de l''API');

set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select throws_ok($$select * from prive.page_proposals$$, '42501', null, 'Un compte mandaté ne lit pas la table des propositions');

-- 3. Qui peut lire sa page et proposer -------------------------------------------------------------------------------------------

select is((select shifts::text || ' ' || shifts_source || ' ' || shifts_declared_on || ' ' || entries_open from public.my_campus_page(pg_temp.s(11)::uuid, 'horaires')),
  '{matin} ecole 2026-11-20 true', 'Rose lit les horaires de son site et leur provenance');
select throws_ok(format($$select * from public.my_campus_page(%L, 'horaires')$$, pg_temp.s(31)), '42501', null,
  'Rose ne lit pas la page d''une autre école');
select throws_ok(format($$select * from public.my_campus_page(%L, 'frais')$$, pg_temp.s(11)), '22023', null,
  'Les frais ne se corrigent pas depuis l''espace école');
select is((select string_agg(institution_name || ' / ' || campus_name || ' / ' || published, ',') from public.my_proposable_sites()),
  '[Exemple] École des Palmiers / essai2-palmiers / true', 'Rose propose sur son seul site');
select pg_temp.qui(pg_temp.c('P'));
select is((select string_agg(campus_name, ',' order by campus_name) from public.my_proposable_sites()), 'Annexe,Centre,Doublon',
  'Paul, responsable de l''établissement, propose sur ses trois sites');
select lives_ok(format($$select * from public.my_campus_page(%L, 'horaires')$$, pg_temp.s(22)), 'Paul lit la page de l''Annexe');
select pg_temp.qui(pg_temp.c('L'));
select throws_ok(format($$select * from public.my_campus_page(%L, 'horaires')$$, pg_temp.s(22)), '42501', null,
  'Léa, limitée au Centre, ne lit pas la page de l''Annexe');
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'horaires', %L, %L)$$,
                        pg_temp.p(1), pg_temp.s(22), pg_temp.base(pg_temp.s(22)), pg_temp.horaires('soir')), '42501', null,
  'Léa ne propose rien pour l''Annexe');
select pg_temp.qui(pg_temp.c('M'));
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'horaires', %L, %L)$$,
                        pg_temp.p(1), pg_temp.s(11), pg_temp.base(pg_temp.s(11)), pg_temp.horaires('soir')), '42501', null,
  'Un compte sans mandat ne propose rien');
select is((select count(*)::int from public.my_proposable_sites()), 0, 'Un compte sans mandat n''a aucun site');
select pg_temp.qui(null);
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'horaires', %L, %L)$$,
                        pg_temp.p(1), pg_temp.s(11), pg_temp.base(pg_temp.s(11)), pg_temp.horaires('soir')), '42501', null,
  'Sans compte connecté, rien');

-- 4. Envoyer, rejouer, sans doublon ------------------------------------------------------------------------------------------

select pg_temp.qui(pg_temp.c('R'));
select is((select status::text || ' ' || replayed from public.submit_page_proposal(pg_temp.p(1), pg_temp.s(11)::uuid, 'horaires',
                                                                                    pg_temp.base(pg_temp.s(11)), pg_temp.horaires('matin', 'apres_midi'))),
  'envoyee false', 'Rose envoie une correction des horaires');
select is((select status::text || ' ' || replayed from public.submit_page_proposal(pg_temp.p(1), pg_temp.s(11)::uuid, 'horaires',
                                                                                    pg_temp.base(pg_temp.s(11)), pg_temp.horaires('apres_midi', 'matin', 'matin'))),
  'envoyee true', 'Le même envoi rejoué (double appui, réponse perdue) rend la même proposition');
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'horaires', %L, %L)$$,
                        pg_temp.p(1), pg_temp.s(11), pg_temp.base(pg_temp.s(11)), pg_temp.horaires('soir')), 'PT409', null,
  'Le même identifiant avec un autre contenu est refusé');
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'horaires', %L, %L)$$,
                        pg_temp.p(2), pg_temp.s(11), pg_temp.base(pg_temp.s(11)), pg_temp.horaires('soir')), '23505', null,
  'Une seule correction des horaires du site attend la relecture');
reset role;
select is((select count(*)::int || ' ' || min(p.author_id::text) || ' ' || min(p.membership_id::text) || ' ' || min(p.campus_name)
                  || ' ' || min(p.proposed::text) || ' ' || min(p.base::text)
           from prive.page_proposals p where p.campus_id = pg_temp.s(11)::uuid),
  '1 ' || pg_temp.c('R') || ' ' || current_setting('essai.m_rose') || ' essai2-palmiers {"shifts": ["apres_midi", "matin"]} '
  || '{"shifts": ["matin"], "source": "ecole", "declared_on": "2026-11-20"}',
  'Une seule ligne : le site, l''auteur, son mandat, la version de départ et la version proposée');
select is(pg_temp.profil(pg_temp.s(11)), '{matin} | ecole | 2026-11-20 | {francais} | ecole | 2026-11-20 | ecole | 2026-11-20',
  'Envoyer ne change pas la fiche : NTanova relit d''abord');
select is((select action || ' ' || actor || ' ' || to_status from prive.journal_propositions where proposal_id = pg_temp.p(1)),
  'proposition_envoyee ' || pg_temp.c('R') || ' envoyee', 'Le journal garde l''envoi et son auteur');
set local role authenticated;

select pg_temp.qui(pg_temp.c('N'));
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'horaires', %L, %L)$$,
                        pg_temp.p(3), pg_temp.s(31), pg_temp.base(pg_temp.s(31)), pg_temp.horaires('matin')), '22023', null,
  'Une proposition qui ne change rien est refusée');
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'horaires', %L, '{"shifts": []}')$$,
                        pg_temp.p(3), pg_temp.s(31), pg_temp.base(pg_temp.s(31))), '22023', null, 'Aucun horaire : refusé');
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'horaires', %L, '{"shifts": ["nuit"]}')$$,
                        pg_temp.p(3), pg_temp.s(31), pg_temp.base(pg_temp.s(31))), '22023', null, 'Un horaire inconnu : refusé');
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'horaires', %L, '{"shifts": ["soir"], "languages": ["anglais"]}')$$,
                        pg_temp.p(3), pg_temp.s(31), pg_temp.base(pg_temp.s(31))), '22023', null,
  'Une proposition d''horaires ne porte pas les langues');
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'inconnue', '{}', '{}')$$, pg_temp.p(3), pg_temp.s(31)), '22023', null,
  'Une autre rubrique : refusée');
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'horaires', %L, %L)$$,
                        pg_temp.p(3), pg_temp.s(31), '{"shifts": ["matin"], "source": "ecole", "declared_on": "2026-11-01"}', pg_temp.horaires('soir')),
  'PT409', null, 'Une version de départ qui n''est plus celle de la fiche demande de relire');

-- 5. Suivre et retirer --------------------------------------------------------------------------------------------------------

select pg_temp.qui(pg_temp.c('P'));
select is((select status::text from public.submit_page_proposal(pg_temp.p(4), pg_temp.s(21)::uuid, 'horaires',
                                                                pg_temp.base(pg_temp.s(21)), pg_temp.horaires('matin'))),
  'envoyee', 'Paul envoie une correction pour le Centre');
select pg_temp.qui(pg_temp.c('L'));
select is((select count(*)::int || ' ' || bool_or(mine) || ' ' || min(status::text) from public.my_page_proposals(pg_temp.s(21)::uuid)),
  '1 false envoyee', 'Léa voit la correction du Centre, envoyée par un autre compte');
select throws_ok(format($$select public.withdraw_page_proposal(%L, 1)$$, pg_temp.p(4)), 'PT404', null,
  'Léa ne retire pas la proposition de Paul');
select throws_ok(format($$select * from public.my_page_proposals(%L)$$, pg_temp.s(11)), '42501', null,
  'Léa ne suit pas les corrections d''une autre école');
select pg_temp.qui(pg_temp.c('P'));
select is((select bool_and(mine) from public.my_page_proposals(pg_temp.s(21)::uuid)), true, 'Paul voit la sienne');
select throws_ok(format($$select public.withdraw_page_proposal(%L, 7)$$, pg_temp.p(4)), 'PT409', null,
  'Retirer une version qui n''est plus celle lue demande de relire');
select is(public.withdraw_page_proposal(pg_temp.p(4), 1)::text, 'retiree', 'Paul retire sa proposition');
select is(public.withdraw_page_proposal(pg_temp.p(4), 1)::text, 'retiree', 'Le retrait rejoué rend le même état');
select is((select status::text from public.submit_page_proposal(pg_temp.p(5), pg_temp.s(21)::uuid, 'horaires',
                                                                pg_temp.base(pg_temp.s(21)), pg_temp.horaires('matin', 'soir'))),
  'envoyee', 'Après un retrait, une nouvelle correction peut partir');

-- 6. Suspendre les nouvelles entrées ------------------------------------------------------------------------------------------

select pg_temp.qui(pg_temp.c('R'));
select throws_ok($$select public.set_page_proposals_open(false, 'essai')$$, '42501', null, 'Une école ne suspend pas les entrées');
select pg_temp.qui(pg_temp.c('A'));
select throws_ok($$select public.set_page_proposals_open(false, '')$$, '22023', null, 'Suspendre demande un motif');
select is(public.set_page_proposals_open(false, 'relecture en retard'), false, 'L''administration suspend les nouvelles entrées');
select pg_temp.qui(pg_temp.c('N'));
select is((select page_proposals_open()), false, 'L''école le lit avant de remplir');
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'horaires', %L, %L)$$,
                        pg_temp.p(6), pg_temp.s(31), pg_temp.base(pg_temp.s(31)), pg_temp.horaires('soir')), 'PT423', null,
  'Entrées suspendues : rien de nouveau ne part');
select pg_temp.qui(pg_temp.c('R'));
select is((select replayed from public.submit_page_proposal(pg_temp.p(1), pg_temp.s(11)::uuid, 'horaires',
                                                            '{"shifts": ["matin"], "source": "ecole", "declared_on": "2026-11-20"}', pg_temp.horaires('matin', 'apres_midi'))),
  true, 'Un envoi déjà reçu se rejoue encore (la réponse perdue avant la suspension)');
select pg_temp.qui(pg_temp.c('A'));
select is(public.set_page_proposals_open(true, 'relecture à jour'), true, 'L''administration rouvre');
reset role;
select is((select string_agg(action || ':' || actor || ':' || reason, ',' order by id) from prive.journal_propositions where action like 'entrees_%'),
  'entrees_suspendues:' || pg_temp.c('A') || ':relecture en retard,entrees_rouvertes:' || pg_temp.c('A') || ':relecture à jour',
  'Le journal garde la suspension, la réouverture, qui et pourquoi');
delete from prive.reglages_vitrine;
set local role authenticated;
select pg_temp.qui(pg_temp.c('N'));
select is((select page_proposals_open()), false, 'Sans réglage lisible, les entrées sont fermées');
reset role;
insert into prive.reglages_vitrine (propositions_ouvertes, reason) values (true, 'essai');
set local role authenticated;

-- 7. Retirer ou suspendre le mandat ---------------------------------------------------------------------------------------------

select pg_temp.qui(pg_temp.c('N'));
select is((select status::text from public.submit_page_proposal(pg_temp.p(7), pg_temp.s(31)::uuid, 'horaires',
                                                                pg_temp.base(pg_temp.s(31)), pg_temp.horaires('matin', 'apres_midi'))),
  'envoyee', 'Nina envoie une correction pour le Fleuve');
select pg_temp.qui(pg_temp.c('A'));
select public.suspend_school_membership(current_setting('essai.m_nina')::uuid, 'vérification en cours');
select pg_temp.qui(pg_temp.c('N'));
select throws_ok(format($$select * from public.my_page_proposals(%L)$$, pg_temp.s(31)), '42501', null,
  'Mandat suspendu : Nina ne suit plus les corrections, même session');
select pg_temp.qui(pg_temp.c('A'));
select public.revoke_school_membership(current_setting('essai.m_nina')::uuid, 'départ de l''école');
select pg_temp.qui(pg_temp.c('N'));
select throws_ok(format($$select public.withdraw_page_proposal(%L, 1)$$, pg_temp.p(7)), '42501', null,
  'Mandat retiré : Nina ne retire plus sa proposition');
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'horaires', %L, %L)$$,
                        pg_temp.p(8), pg_temp.s(31), pg_temp.base(pg_temp.s(31)), pg_temp.horaires('soir')), '42501', null,
  'Mandat retiré : rien de nouveau ne part');
reset role;
select is(pg_temp.statut(pg_temp.p(7)), 'envoyee', 'La proposition déjà reçue reste à traiter par NTanova');
set local role authenticated;
select pg_temp.qui(pg_temp.c('Z'));
select is((select count(*)::int || ' ' || bool_or(mine) from public.my_page_proposals(pg_temp.s(31)::uuid)), '1 false',
  'Zoé, responsable du Fleuve, voit la correction envoyée par Nina');

-- 8. Le périmètre suit le site : les propositions non publiées repassent par une vérification ----------------------------------

-- À l'Annexe : une proposition retirée et une acceptée mais pas encore en ligne (posées par le propriétaire), puis une
-- envoyée par Paul.
reset role;
select pg_temp.qui(null);
insert into prive.page_proposals (id, institution_id, institution_name, campus_id, campus_name, rubric, author_id, membership_id, base, proposed)
values (pg_temp.p(10), pg_temp.e(2)::uuid, '[Exemple] Complexe scolaire Les Manguiers', pg_temp.s(22)::uuid, 'Annexe', 'horaires',
        pg_temp.c('P')::uuid, current_setting('essai.m_paul')::uuid, '{}', pg_temp.horaires('journee'));
update prive.page_proposals set status = 'retiree' where id = pg_temp.p(10);
select throws_ok(format($$update prive.page_proposals set status = 'acceptee' where id = %L$$, pg_temp.p(10)), 'PT409', null,
  'Une proposition retirée ne s''accepte plus');
insert into prive.page_proposals (id, institution_id, institution_name, campus_id, campus_name, rubric, author_id, membership_id, base, proposed)
values (pg_temp.p(11), pg_temp.e(2)::uuid, '[Exemple] Complexe scolaire Les Manguiers', pg_temp.s(22)::uuid, 'Annexe', 'horaires',
        pg_temp.c('P')::uuid, current_setting('essai.m_paul')::uuid, '{}', pg_temp.horaires('journee'));
-- Une acceptation porte sa révision (deuxième PR du lot) ; ici écrite à la main, sans relecture.
update prive.page_proposals set status = 'acceptee', accepted_at = now(), applied_revision = gen_random_uuid() where id = pg_temp.p(11);
set local role authenticated;
select pg_temp.qui(pg_temp.c('P'));
select is((select status::text from public.submit_page_proposal(pg_temp.p(9), pg_temp.s(22)::uuid, 'horaires',
                                                                pg_temp.base(pg_temp.s(22)), pg_temp.horaires('soir'))),
  'envoyee', 'Paul envoie une correction pour l''Annexe (l''acceptée non publiée ne bloque pas)');

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select lives_ok(format($$select public.attach_campus_to_institution(%L, %L)$$, pg_temp.s(22), pg_temp.e(3)),
  'L''administration rattache l''Annexe au Fleuve');
reset role;
select is((select string_agg(id::text || ':' || status || ':' || coalesce(status_reason, ''), ',' order by id)
           from prive.page_proposals where id in (pg_temp.p(9), pg_temp.p(10), pg_temp.p(11))),
  pg_temp.p(9) || ':a_reverifier:site_rattache_ailleurs,' || pg_temp.p(10) || ':retiree:,' || pg_temp.p(11) || ':a_reverifier:site_rattache_ailleurs',
  'L''envoyée et l''acceptée non publiée repassent par une vérification ; la retirée ne bouge pas');
select is((select string_agg(from_status || '→' || to_status || ':' || actor, ',' order by id) from prive.journal_propositions
           where proposal_id in (pg_temp.p(9), pg_temp.p(11)) and to_status = 'a_reverifier'),
  'acceptee→a_reverifier:' || pg_temp.c('A') || ',envoyee→a_reverifier:' || pg_temp.c('A'),
  'Le journal garde le renvoi, dans la transaction du rattachement');
select is((select institution_name from prive.page_proposals where id = pg_temp.p(9)), '[Exemple] Complexe scolaire Les Manguiers',
  'La proposition garde l''établissement du moment');
set local role authenticated;
select pg_temp.qui(pg_temp.c('P'));
select throws_ok(format($$select * from public.my_campus_page(%L, 'horaires')$$, pg_temp.s(22)), '42501', null,
  'Paul n''a plus la main sur l''Annexe partie ailleurs');
select pg_temp.qui(pg_temp.c('Z'));
select is((select count(*)::int from public.my_page_proposals(pg_temp.s(22)::uuid)), 0,
  'Zoé, au Fleuve, ne voit pas les propositions de l''ancien établissement de l''Annexe');
select is((select status::text from public.submit_page_proposal(pg_temp.p(12), pg_temp.s(22)::uuid, 'horaires',
                                                                pg_temp.base(pg_temp.s(22)), pg_temp.horaires('apres_midi'))),
  'envoyee', 'Zoé peut proposer pour l''Annexe, désormais au Fleuve');

-- La fusion d'un doublon : sa proposition repasse par une vérification.
select pg_temp.qui(pg_temp.c('P'));
select lives_ok(format($$select * from public.submit_page_proposal(%L, %L, 'horaires', %L, %L)$$,
                       pg_temp.p(13), pg_temp.s(23), pg_temp.base(pg_temp.s(23)), pg_temp.horaires('soir')),
  'Paul envoie une correction pour le Doublon');
select pg_temp.qui(pg_temp.c('A'));
select lives_ok(format($$select public.merge_campuses(%L, %L)$$, pg_temp.s(23), pg_temp.s(21)), 'L''administration fusionne le Doublon dans le Centre');
reset role;
select is(pg_temp.statut(pg_temp.p(13)) || ':' || (select status_reason from prive.page_proposals where id = pg_temp.p(13)),
  'a_reverifier:site_fusionne', 'La proposition du doublon fusionné repasse par une vérification');
select is(pg_temp.statut(pg_temp.p(5)), 'envoyee', 'Celle du Centre, qui reste, ne bouge pas');

-- 9. États et historique protégés ----------------------------------------------------------------------------------------------

select throws_ok(format($$update prive.page_proposals set proposed = '{"shifts": ["soir"]}' where id = %L$$, pg_temp.p(5)), '42501', null,
  'Le contenu d''une proposition ne se réécrit pas');
select throws_ok(format($$update prive.page_proposals set status = 'en_ligne' where id = %L$$, pg_temp.p(5)), 'PT409', null,
  'Une proposition envoyée ne passe pas en ligne sans être acceptée');
select throws_ok(format($$delete from prive.page_proposals where id = %L$$, pg_temp.p(5)), '42501', null, 'Une proposition ne s''efface pas');
select throws_ok($$update prive.journal_propositions set reason = 'réécrit'$$, '42501', null, 'Le journal ne se réécrit pas');
select throws_ok($$insert into prive.page_proposals (id, institution_id, institution_name, campus_id, campus_name, rubric, author_id, membership_id, base, proposed, status)
                  values (gen_random_uuid(), gen_random_uuid(), 'x', gen_random_uuid(), 'x', 'horaires', gen_random_uuid(), gen_random_uuid(), '{}', '{}', 'acceptee')$$,
  '22023', null, 'Une proposition s''ouvre envoyée');

select * from finish();
rollback;
