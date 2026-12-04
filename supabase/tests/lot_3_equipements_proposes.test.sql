-- Lot 3 SaaS (`20261206100000`) : l'école propose ses équipements et services depuis « Ma page ». Ce que la base garantit :
-- une révision des équipements par transaction qui les change, aucune quand rien ne change ; la projection publique qui
-- sert la dernière révision publiable ; la lecture et l'envoi réservés au mandat du site (un autre site, une autre école,
-- un compte sans mandat sont refusés) ; une proposition bien formée (l'école ne choisit pas la provenance, « non précisé »
-- n'a pas de précision, rien ne change = refus) ; la version de départ relue à l'envoi ; le dialogue de précision ;
-- l'acceptation qui relit la fiche (changement concurrent de l'administration), n'écrit que les équipements nommés,
-- comme une déclaration de l'école datée du jour de l'envoi, et garde l'historique avec la proposition ; l'attente de
-- publication et le constat à l'URL publique ; une acceptée à revérifier jamais publiée ; une reprise qui ne réécrit rien.
-- « Non précisé » retire la ligne : une absence ne se déduit jamais. Établissements fictifs.
--
-- Tout le test est UNE transaction ; la base ne tire qu'une révision par transaction et par site. `pg_temp.suite(site)`
-- efface le réglage local qui nomme la révision déjà tirée : c'est, pour la base, le début d'une autre transaction.

begin;
create extension if not exists pgtap with schema extensions;
select plan(88);

-- Mise en place (propriétaire) ------------------------------------------------------------------------------------------

select public.register_account(v.id::uuid, v.nom) from (values
  ('00000000-0000-4000-8000-0000000006d1', 'Ada'), ('00000000-0000-4000-8000-0000000006a1', 'Rose'),
  ('00000000-0000-4000-8000-0000000006a2', 'Paul'), ('00000000-0000-4000-8000-0000000006a5', 'Nina'),
  ('00000000-0000-4000-8000-0000000006a9', 'Xavier')) v(id, nom);
insert into prive.admins (id) values ('00000000-0000-4000-8000-0000000006d1');

insert into public.institutions (id, name, kind) values
  ('a6000000-0000-4000-8000-000000000001', '[Exemple] École des Palmiers', 'privee'),
  ('a6000000-0000-4000-8000-000000000002', '[Exemple] Complexe scolaire Les Manguiers', 'privee'),
  ('a6000000-0000-4000-8000-000000000003', '[Exemple] Groupe scolaire du Fleuve', 'privee');
insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, v.pub
from (values
  ('b6000000-0000-4000-8000-000000000011', 'a6000000-0000-4000-8000-000000000001', 'essai6-palmiers', null, 'publiee'),
  ('b6000000-0000-4000-8000-000000000012', 'a6000000-0000-4000-8000-000000000001', 'essai6-palmiers-annexe', 'Annexe', 'brouillon'),
  ('b6000000-0000-4000-8000-000000000021', 'a6000000-0000-4000-8000-000000000002', 'essai6-manguiers', null, 'publiee'),
  ('b6000000-0000-4000-8000-000000000031', 'a6000000-0000-4000-8000-000000000003', 'essai6-fleuve', null, 'publiee')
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
create function pg_temp.c(p text) returns text language sql immutable as $$
  select '00000000-0000-4000-8000-0000000006' || case p when 'A' then 'd1' when 'R' then 'a1' when 'P' then 'a2'
    when 'N' then 'a5' when 'X' then 'a9' end;
$$;
create function pg_temp.e(p int) returns text language sql immutable as $$ select 'a6000000-0000-4000-8000-00000000000' || p $$;
create function pg_temp.s(p int) returns uuid language sql immutable as $$ select ('b6000000-0000-4000-8000-0000000000' || p)::uuid $$;
create function pg_temp.p(p int) returns uuid language sql immutable as $$ select ('c6000000-0000-4000-8000-0000000000' || lpad(p::text, 2, '0'))::uuid $$;
create function pg_temp.r(p int) returns uuid language sql immutable as $$ select ('d6000000-0000-4000-8000-0000000000' || lpad(p::text, 2, '0'))::uuid $$;
-- Lues avec les droits du propriétaire, appelées sous un compte.
create function pg_temp.base(p_campus uuid) returns jsonb language sql security definer as $$
  select prive.base_de_rubrique(c, 'equipements') from public.campuses c where c.id = p_campus;
$$;
create function pg_temp.rev(p_campus uuid) returns uuid language sql security definer as $$
  select prive.revision_equipements_du_site(p_campus);
$$;
create function pg_temp.nb_rev(p_campus uuid) returns int language sql security definer as $$
  select count(*)::int from prive.revisions_equipements where campus_id = p_campus;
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
create function pg_temp.jour(p uuid) returns date language sql security definer as $$
  select (submitted_at at time zone 'Africa/Brazzaville')::date from prive.page_proposals where id = p;
$$;
create function pg_temp.fait(p_campus uuid, p_cle text) returns uuid language sql security definer as $$
  select id from public.campus_facts where campus_id = p_campus and key = p_cle::public.equipment_key and key <> 'autre';
$$;
create function pg_temp.fiche(p_campus uuid) returns text language sql security definer as $$
  select coalesce(string_agg(concat_ws(':', key, custom_label, value, source, observed_on, note), ' | '
                             order by key::text collate "C", custom_label collate "C" nulls first), '')
  from public.campus_facts where campus_id = p_campus;
$$;
-- Ce qu'une construction lit (droits d'un visiteur).
create function pg_temp.publie(p_campus uuid) returns text language sql as $$
  select coalesce(string_agg(concat_ws(':', l.key, l.custom_label, l.value, l.source, l.observed_on, l.note), ' | '
                             order by l.key collate "C", l.custom_label collate "C" nulls first), '')
  from public.public_campuses pc cross join lateral jsonb_array_elements(pc.facts) f(ligne)
  cross join lateral (select ligne ->> 'key' as key, ligne ->> 'label' as custom_label, ligne ->> 'value' as value,
                             ligne ->> 'source' as source, ligne ->> 'observed_on' as observed_on,
                             ligne ->> 'note' as note) l
  where pc.id = p_campus;
$$;
create function pg_temp.suite(p_campus uuid) returns void language sql as $$
  select set_config('ntanova.revision_equipements_' || replace(p_campus::text, '-', ''), '', true);
$$;
create function pg_temp.ch(p_cle text, p_etat text, p_nom text default null, p_note text default null) returns jsonb
language sql immutable as $$
  select jsonb_build_object('key', p_cle, 'value', p_etat)
    || case when p_nom is null then '{}'::jsonb else jsonb_build_object('label', p_nom) end
    || case when p_note is null then '{}'::jsonb else jsonb_build_object('note', p_note) end;
$$;
-- Envoyer, sous le compte courant, avec la version de départ lue juste avant (comme l'écran).
create function pg_temp.envoyer(p_id uuid, p_campus uuid, variadic p jsonb[]) returns text language sql as $$
  select status::text from public.submit_page_proposal(p_id, p_campus, 'equipements', pg_temp.base(p_campus),
                                                       jsonb_build_object('changes', to_jsonb(p)));
$$;
create function pg_temp.decider(p_id uuid, p_decision text, p_message text default null) returns text language sql as $$
  select status::text || ':' || replayed from public.decide_page_proposal(p_id, pg_temp.version(p_id), p_decision, p_message);
$$;
create function pg_temp.constater(p_campus uuid, p_vue uuid) returns text language sql as $$
  select coalesce(string_agg(status::text, ',' order by proposal_id), '')
  from public.record_public_revision(p_campus, 'equipements', pg_temp.url(p_campus), p_vue);
$$;

select set_config('essai.m_rose', pg_temp.ouvrir(pg_temp.c('R'), pg_temp.e(1), pg_temp.s(11)::text, 'tient_la_page')::text, true);
select pg_temp.ouvrir(pg_temp.c('P'), pg_temp.e(2), null, 'responsable');
select pg_temp.ouvrir(pg_temp.c('N'), pg_temp.e(3), pg_temp.s(31)::text, 'tient_la_page');

-- Ce que NTanova sait déjà, saisi par l'administration (une seule transaction pour tous les sites).
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_school_fact(pg_temp.s(11), null, 'cloture', null, 'present', 'terrain', '2026-11-10', null);
select public.set_school_fact(pg_temp.s(11), null, 'terrain_sport', null, 'present', 'terrain', '2026-11-10', null);
select public.set_school_fact(pg_temp.s(11), null, 'cantine', null, 'absent', 'ecole', '2026-11-12', 'Les élèves apportent leur repas');
select public.set_school_fact(pg_temp.s(11), null, 'autre', 'Infirmerie', 'present', 'ecole', '2026-11-12', null);
select public.set_school_fact(pg_temp.s(12), null, 'bibliotheque', null, 'present', 'ecole', '2026-11-12', null);
select public.set_school_fact(pg_temp.s(21), null, 'eau', null, 'present', 'ecole', '2026-11-15', null);
reset role;

-- 1. Droits ------------------------------------------------------------------------------------------------------------------

select is((select string_agg(p.proname, ',') from pg_proc p
           where p.pronamespace = 'prive'::regnamespace and has_function_privilege('authenticated', p.oid, 'execute')
             and p.proname in ('equipements_du_site', 'revision_equipements_du_site', 'tirer_revision_equipements',
                               'equipements_modifies', 'controler_changement', 'equipements_apres', 'appliquer_equipements')),
  null, 'Les fonctions internes des équipements restent hors de l''API');
select is((select string_agg(p.proname || ':' || r, ',') from pg_proc p, unnest(array['anon', 'service_role']) r
           where p.pronamespace = 'public'::regnamespace and has_function_privilege(r, p.oid, 'execute')
             and p.proname in ('my_campus_page', 'submit_page_proposal', 'decide_page_proposal', 'record_public_revision',
                               'admin_page_proposals', 'set_school_fact', 'withdraw_school_fact')),
  null, 'Ni un visiteur ni le service n''exécutent les gestes des propositions et des équipements');
select is((select relrowsecurity from pg_class where oid = 'prive.revisions_equipements'::regclass), true,
  'La RLS est active sur les révisions des équipements');
select is((select count(*)::int from information_schema.role_table_grants g
           where g.table_schema = 'prive' and g.table_name in ('revisions_equipements', 'equipements_a_publier')
             and g.grantee in ('anon', 'authenticated', 'service_role')), 0, 'Aucun rôle de l''API ne les lit ni ne les écrit');
select is(has_column_privilege('anon', 'public.public_campuses', 'facts', 'select')
          and not has_table_privilege('anon', 'public.public_campuses', 'insert')
          and not has_table_privilege('authenticated', 'public.public_campuses', 'update'), true,
  'Un visiteur lit les équipements servis dans la projection des sites, personne ne l''écrit');
select is(has_table_privilege('anon', 'public.campus_facts', 'select'), true,
  'Le code d''avant ce lot lit encore la table (compatibilité, retirée plus tard)');

-- 2. La révision des équipements et la projection publique -------------------------------------------------------------------

select is(pg_temp.nb_rev(pg_temp.s(11)), 1, 'Quatre saisies dans une transaction : une seule révision pour le site');
select is((select jsonb_array_length(facts) from prive.revisions_equipements where revision = pg_temp.rev(pg_temp.s(11))), 4,
  'La révision garde tout le contenu servi');
select is((select facts_revision from public.public_campuses where id = pg_temp.s(11)), pg_temp.rev(pg_temp.s(11)),
  'La fiche publique porte la révision des équipements');
set local role anon;
select is(pg_temp.publie(pg_temp.s(11)),
  'autre:Infirmerie:present:ecole:2026-11-12 | cantine:absent:ecole:2026-11-12:Les élèves apportent leur repas'
  || ' | cloture:present:terrain:2026-11-10 | terrain_sport:present:terrain:2026-11-10',
  'Un visiteur lit chaque équipement avec qui le dit et quand');
select is(pg_temp.publie(pg_temp.s(12)), '', 'Rien d''un site non publié');
reset role;
select pg_temp.suite(pg_temp.s(11));
update public.campus_facts set note = note where campus_id = pg_temp.s(11);
select is(pg_temp.nb_rev(pg_temp.s(11)), 1, 'Une écriture qui ne change rien ne tire pas de révision');
select set_config('essai.rev21', pg_temp.rev(pg_temp.s(21))::text, true);
select pg_temp.suite(pg_temp.s(21));
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_school_fact(pg_temp.s(21), null, 'electricite', null, 'present', 'ecole', '2026-11-20', null);
select public.set_school_fact(pg_temp.s(21), null, 'toilettes', null, 'present', 'ecole', '2026-11-20', null);
reset role;
select is(pg_temp.nb_rev(pg_temp.s(21)), 2, 'Une autre transaction qui change le site tire une révision, une seule');
select isnt(pg_temp.rev(pg_temp.s(21)), current_setting('essai.rev21')::uuid, 'Elle remplace la révision servie');

-- 3. L'école lit sa rubrique -------------------------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select is((select base from public.my_campus_page(pg_temp.s(11), 'equipements')),
  jsonb_build_object('facts', jsonb_build_array(
    jsonb_build_object('key', 'autre', 'label', 'Infirmerie', 'value', 'present', 'source', 'ecole', 'observed_on', '2026-11-12', 'note', null),
    jsonb_build_object('key', 'cantine', 'label', null, 'value', 'absent', 'source', 'ecole', 'observed_on', '2026-11-12',
                       'note', 'Les élèves apportent leur repas'),
    jsonb_build_object('key', 'cloture', 'label', null, 'value', 'present', 'source', 'terrain', 'observed_on', '2026-11-10', 'note', null),
    jsonb_build_object('key', 'terrain_sport', 'label', null, 'value', 'present', 'source', 'terrain', 'observed_on', '2026-11-10', 'note', null))),
  'Rose lit les équipements de son site, avec la provenance, sans identifiant');
select throws_ok(format($$select * from public.my_campus_page(%L, 'equipements')$$, pg_temp.s(21)), '42501', null,
  'Rose ne lit pas les équipements d''un site d''une autre école');
select throws_ok(format($$select * from public.my_campus_page(%L, 'equipements')$$, pg_temp.s(12)), '42501', null,
  'Ni ceux de l''annexe de son école, hors de son mandat');
select throws_ok(format($$select * from public.my_campus_page(%L, 'frais')$$, pg_temp.s(11)), '22023', null,
  'Les frais ne se corrigent pas depuis l''espace école');
select pg_temp.qui(pg_temp.c('X'));
select throws_ok(format($$select * from public.my_campus_page(%L, 'equipements')$$, pg_temp.s(11)), '42501', null,
  'Un compte sans mandat ne lit rien');
reset role;

-- 4. L'envoi : forme, refus, « rien ne change » ------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select throws_ok(format($$select pg_temp.envoyer(%L, %L, %L)$$, pg_temp.p(90), pg_temp.s(11), pg_temp.ch('piscine', 'present')),
  '22023', null, 'Un équipement inconnu est refusé');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, %L)$$, pg_temp.p(90), pg_temp.s(11), pg_temp.ch('eau', 'peut_etre')),
  '22023', null, 'Un état inconnu est refusé');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, %L)$$, pg_temp.p(90), pg_temp.s(11), pg_temp.ch('autre', 'present')),
  '22023', null, 'Un « autre » sans nom est refusé');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, %L)$$, pg_temp.p(90), pg_temp.s(11), pg_temp.ch('eau', 'present', 'Forage')),
  '22023', null, 'Un équipement connu ne prend pas de nom');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, %L)$$, pg_temp.p(90), pg_temp.s(11), pg_temp.ch('eau', 'non_precise', null, 'Je ne sais pas')),
  '22023', null, '« Non précisé » n''a pas de précision');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, %L)$$, pg_temp.p(90), pg_temp.s(11), pg_temp.ch('eau', 'present', null, repeat('x', 301))),
  '22023', null, 'Une précision de plus de 300 caractères est refusée');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, %L, %L)$$, pg_temp.p(90), pg_temp.s(11), pg_temp.ch('eau', 'present'), pg_temp.ch('eau', 'absent')),
  '22023', null, 'Un même équipement deux fois est refusé');
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'equipements', pg_temp.base(%L), '{"changes": []}')$$,
                        pg_temp.p(90), pg_temp.s(11), pg_temp.s(11)), '22023', null, 'Une proposition sans changement est refusée');
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'equipements', pg_temp.base(%L), %L)$$,
                        pg_temp.p(90), pg_temp.s(11), pg_temp.s(11),
                        jsonb_build_object('changes', jsonb_build_array(pg_temp.ch('eau', 'present') || '{"source": "terrain"}'))),
  '22023', null, 'L''école ne choisit pas la provenance : c''est elle qui déclare');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, %L)$$, pg_temp.p(90), pg_temp.s(11),
                        pg_temp.ch('cantine', 'absent', null, 'Les élèves apportent leur repas')),
  '22023', null, 'Redire ce que l''école a déjà déclaré ne change rien : refusé');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, %L)$$, pg_temp.p(90), pg_temp.s(11), pg_temp.ch('eau', 'non_precise')),
  '22023', null, '« Non précisé » là où rien n''est noté ne change rien : refusé');
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'equipements', '{"facts": []}', %L)$$,
                        pg_temp.p(90), pg_temp.s(11), jsonb_build_object('changes', jsonb_build_array(pg_temp.ch('eau', 'present')))),
  'PT409', null, 'Une version de départ qui n''est plus celle de la fiche : relire avant d''envoyer');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, %L)$$, pg_temp.p(90), pg_temp.s(21), pg_temp.ch('cantine', 'present')),
  '42501', null, 'Rose ne propose rien pour le site d''une autre école');
select pg_temp.qui(pg_temp.c('N'));
select throws_ok(format($$select pg_temp.envoyer(%L, %L, %L)$$, pg_temp.p(90), pg_temp.s(11), pg_temp.ch('cantine', 'present')),
  '42501', null, 'Nina, d''une autre école, non plus pour celui de Rose');
reset role;
select is((select count(*)::int from prive.page_proposals where id = pg_temp.p(90)), 0, 'Aucun refus n''a rien écrit');

set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select set_config('essai.base1', pg_temp.base(pg_temp.s(11))::text, true);
select is(pg_temp.envoyer(pg_temp.p(1), pg_temp.s(11),
            pg_temp.ch('eau', 'absent', null, 'Pas de point d''eau'), pg_temp.ch('cantine', 'present', null, '  Repas chaud à midi  '),
            pg_temp.ch('cloture', 'present'), pg_temp.ch('autre', 'non_precise', ' Infirmerie ')),
  'envoyee', 'Rose propose quatre changements pour son site');
select is((select replayed from public.submit_page_proposal(pg_temp.p(1), pg_temp.s(11), 'equipements', current_setting('essai.base1')::jsonb,
            jsonb_build_object('changes', jsonb_build_array(pg_temp.ch('cloture', 'present'), pg_temp.ch('autre', 'non_precise', 'Infirmerie'),
              pg_temp.ch('cantine', 'present', null, 'Repas chaud à midi'), pg_temp.ch('eau', 'absent', null, 'Pas de point d''eau'))))),
  true, 'Le même envoi rejoué (réponse perdue), dans un autre ordre, ne s''écrit qu''une fois');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, %L)$$, pg_temp.p(1), pg_temp.s(11), pg_temp.ch('eau', 'present')),
  'PT409', null, 'Le même identifiant avec un autre contenu est refusé');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, %L)$$, pg_temp.p(2), pg_temp.s(11), pg_temp.ch('informatique', 'present')),
  '23505', null, 'Une seule correction des équipements attend la relecture pour ce site');
reset role;
select is((select string_agg(e ->> 'key' || ':' || coalesce(e ->> 'label', '') || ':' || (e ->> 'value') || ':' || coalesce(e ->> 'note', ''), ' | ')
           from prive.page_proposals p, jsonb_array_elements(p.proposed -> 'changes') e where p.id = pg_temp.p(1)),
  'autre:Infirmerie:non_precise: | cantine::present:Repas chaud à midi | cloture::present: | eau::absent:Pas de point d''eau',
  'La proposition est rangée et nettoyée');
select is((select base from prive.page_proposals where id = pg_temp.p(1)), current_setting('essai.base1')::jsonb,
  'Elle garde ce que Rose a vu');
select is(pg_temp.fiche(pg_temp.s(11)),
  'autre:Infirmerie:present:ecole:2026-11-12 | cantine:absent:ecole:2026-11-12:Les élèves apportent leur repas'
  || ' | cloture:present:terrain:2026-11-10 | terrain_sport:present:terrain:2026-11-10', 'Envoyer ne touche pas la fiche');

-- 5. La précision et la réponse de l'école -----------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is((select rubric || ':' || status || ':' || jsonb_array_length(current_facts) || ':' || (current_revision = pg_temp.rev(pg_temp.s(11)))
           from public.admin_page_proposals('a_traiter') where proposal_id = pg_temp.p(1)),
  'equipements:envoyee:4:true', 'La file montre la rubrique, la fiche du catalogue à cet instant et sa révision');
select is(pg_temp.decider(pg_temp.p(1), 'preciser', 'La cantine est-elle payante ?'), 'precision_demandee:false',
  'NTanova demande une précision');
select pg_temp.qui(pg_temp.c('R'));
select is((select status || ' | ' || status_reason from public.my_page_proposals(pg_temp.s(11)) where proposal_id = pg_temp.p(1)),
  'precision_demandee | La cantine est-elle payante ?', 'Rose lit la question');
select is((select status::text || ':' || replayed from public.answer_page_proposal(pg_temp.p(1), pg_temp.version(pg_temp.p(1)), pg_temp.r(1),
                                                                                  'Oui, 500 F par repas.')),
  'envoyee:false', 'Rose répond ; la proposition repasse chez NTanova');
reset role;
select is((select proposed from prive.page_proposals where id = pg_temp.p(1)) -> 'changes' -> 1 ->> 'note', 'Repas chaud à midi',
  'La réponse ne réécrit pas la proposition');
select is(pg_temp.nb_rev(pg_temp.s(11)), 1, 'Le dialogue ne touche pas la fiche');

-- 6. Un changement concurrent de la fiche ------------------------------------------------------------------------------------

select pg_temp.suite(pg_temp.s(11));
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_school_fact(pg_temp.s(11), pg_temp.fait(pg_temp.s(11), 'cantine'), 'cantine', null, 'absent', 'ecole', '2026-11-25',
                              'Fermée pour travaux');
select throws_ok(format($$select pg_temp.decider(%L, 'accepter')$$, pg_temp.p(1)), 'PT409', null,
  'Les équipements ont changé depuis l''envoi : l''acceptation est refusée');
reset role;
select is((select note from public.campus_facts where id = pg_temp.fait(pg_temp.s(11), 'cantine')), 'Fermée pour travaux',
  'La fiche garde la saisie de l''administration');
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.decider(pg_temp.p(1), 'preciser', 'Nous avons noté la cantine fermée pour travaux : confirmez-vous ?'),
  'precision_demandee:false', 'NTanova demande alors une précision');
select pg_temp.qui(pg_temp.c('R'));
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'equipements', %L, %L)$$,
                        pg_temp.p(3), pg_temp.s(11), current_setting('essai.base1'),
                        jsonb_build_object('changes', jsonb_build_array(pg_temp.ch('informatique', 'present')))),
  'PT409', null, 'Un envoi depuis une page lue avant la saisie de l''administration demande de relire');
select is(public.withdraw_page_proposal(pg_temp.p(1), pg_temp.version(pg_temp.p(1)))::text, 'retiree', 'Rose retire sa proposition');

-- 7. Accepter : seulement les équipements nommés -----------------------------------------------------------------------------

select is(pg_temp.envoyer(pg_temp.p(2), pg_temp.s(11),
            pg_temp.ch('eau', 'absent', null, 'Pas de point d''eau'), pg_temp.ch('cantine', 'present', null, 'Repas chaud à midi'),
            pg_temp.ch('cloture', 'present'), pg_temp.ch('autre', 'non_precise', 'Infirmerie')),
  'envoyee', 'Rose renvoie sa correction, depuis la fiche relue');
reset role;
select set_config('essai.rev_avant', pg_temp.rev(pg_temp.s(11))::text, true);
select set_config('essai.nb_avant', pg_temp.nb_rev(pg_temp.s(11))::text, true);
select pg_temp.suite(pg_temp.s(11));
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.decider(pg_temp.p(2), 'accepter'), 'acceptee:false', 'NTanova accepte');
reset role;
select is(pg_temp.fiche(pg_temp.s(11)),
  'cantine:present:ecole:' || pg_temp.jour(pg_temp.p(2)) || ':Repas chaud à midi | cloture:present:ecole:' || pg_temp.jour(pg_temp.p(2))
  || ' | eau:absent:ecole:' || pg_temp.jour(pg_temp.p(2)) || ':Pas de point d''eau | terrain_sport:present:terrain:2026-11-10',
  'Les équipements nommés deviennent la déclaration de l''école du jour de l''envoi ; « non précisé » retire la ligne ; le reste ne bouge pas');
select is(pg_temp.nb_rev(pg_temp.s(11)), current_setting('essai.nb_avant')::int + 1, 'Quatre écritures, une révision');
select is((select applied_revision from prive.page_proposals where id = pg_temp.p(2)), pg_temp.rev(pg_temp.s(11)),
  'La proposition retient la révision écrite');
select is((select proposal_id from prive.revisions_equipements where revision = pg_temp.rev(pg_temp.s(11))), pg_temp.p(2),
  'La révision connaît la proposition qui l''a écrite');
select is((select string_agg(action || ':' || coalesce(after_data ->> 'key', before_data ->> 'key'), ' | ' order by id)
           from prive.campus_fact_history where campus_id = pg_temp.s(11) and proposal_id = pg_temp.p(2)),
  'retrait:autre | modification:cantine | modification:cloture | ajout:eau', 'L''historique garde chaque ligne avec la proposition');
select is((select count(*)::int from prive.campus_fact_history where campus_id = pg_temp.s(21) and proposal_id is not null), 0,
  'Les autres sites ne bougent pas');
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is((select status::text || ':' || replayed from public.decide_page_proposal(pg_temp.p(2), pg_temp.version(pg_temp.p(2)) - 1, 'accepter', null)),
  'acceptee:true', 'Un double appui sur « Accepter » ne réécrit rien');
reset role;
select is(pg_temp.nb_rev(pg_temp.s(11)), current_setting('essai.nb_avant')::int + 1, 'Ni révision ni ligne de plus');
set local role anon;
select is(pg_temp.publie(pg_temp.s(11)), pg_temp.fiche(pg_temp.s(11)),
  'Acceptée sur le même établissement : la prochaine construction la publie');
select is(pg_temp.publie(pg_temp.s(11)) like '%eau:absent:ecole:%' and pg_temp.publie(pg_temp.s(11)) not like '%Infirmerie%', true,
  'Une absence n''est publiée que déclarée par l''école ; un « non précisé » n''est jamais publié comme une absence');
reset role;
set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select is((select status::text from public.my_page_proposals(pg_temp.s(11)) where proposal_id = pg_temp.p(2)), 'acceptee',
  'Rose lit « acceptée, en attente de mise en ligne »');
reset role;

-- 8. L'attente de publication et le constat ----------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is((select current_revision = pg_temp.rev(pg_temp.s(11)) and applied_revision = pg_temp.rev(pg_temp.s(11))
           from public.admin_page_proposals('a_publier') where proposal_id = pg_temp.p(2)), true,
  '« À mettre en ligne » compare la révision des équipements, pas celle des horaires');
select throws_ok(format($$select * from public.record_public_revision(%L, 'equipements', 'https://essai.ntanova.com/ecoles/x/', %L)$$,
                        pg_temp.s(11), pg_temp.rev(pg_temp.s(11))), '22023', null, 'Un constat ailleurs qu''à l''URL publique est refusé');
select is(pg_temp.constater(pg_temp.s(11), current_setting('essai.rev_avant')::uuid), 'acceptee',
  'Construction échouée : l''ancienne révision est servie, la proposition attend');
select is(pg_temp.constater(pg_temp.s(11), null), 'acceptee', 'Une page sans révision des équipements ne met rien en ligne');
select is((select string_agg(status::text, ',') from public.record_public_revision(pg_temp.s(11), 'horaires', pg_temp.url(pg_temp.s(11)),
                                                                                pg_temp.rev(pg_temp.s(11)))), null,
  'Un constat des horaires ne met pas en ligne une correction des équipements');
select is(pg_temp.constater(pg_temp.s(11), pg_temp.rev(pg_temp.s(11))), 'en_ligne', 'La révision acceptée est servie : en ligne');
reset role;
select is((select rubric::text || ':' || (campus_revision = pg_temp.rev(pg_temp.s(11)))
           from prive.constats_publication where campus_id = pg_temp.s(11) order by id desc limit 1),
  'equipements:true', 'Le constat garde la rubrique et la révision du catalogue');

set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select is(pg_temp.envoyer(pg_temp.p(4), pg_temp.s(11), pg_temp.ch('informatique', 'present', null, 'Une salle de 12 postes')), 'envoyee',
  'Rose propose une salle informatique');
reset role;
select pg_temp.suite(pg_temp.s(11));
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.decider(pg_temp.p(4), 'accepter');
reset role;
select pg_temp.suite(pg_temp.s(11));
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.withdraw_school_fact(pg_temp.s(11), pg_temp.fait(pg_temp.s(11), 'terrain_sport'));
select is(pg_temp.constater(pg_temp.s(11), pg_temp.rev(pg_temp.s(11))), 'en_ligne',
  'Une saisie de l''administration sur un autre équipement est servie : la salle informatique y est, « en ligne »');
select pg_temp.qui(pg_temp.c('R'));
select is((select status::text from public.my_page_proposals(pg_temp.s(11)) where proposal_id = pg_temp.p(4)), 'en_ligne',
  'Rose le lit');
reset role;

-- 9. Un transfert de site après acceptation ----------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('P'));
select is(pg_temp.envoyer(pg_temp.p(5), pg_temp.s(21), pg_temp.ch('cantine', 'present')), 'envoyee',
  'Paul, responsable des Manguiers, propose pour son site');
reset role;
select pg_temp.suite(pg_temp.s(21));
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.decider(pg_temp.p(5), 'accepter');
select set_config('essai.rev5', pg_temp.rev(pg_temp.s(21))::text, true);
select lives_ok(format($$select public.attach_campus_to_institution(%L, %L)$$, pg_temp.s(21), pg_temp.e(3)),
  'L''administration rattache le site au Fleuve après l''acceptation');
reset role;
select is(pg_temp.statut(pg_temp.p(5)), 'a_reverifier', 'L''acceptée non publiée repasse par une vérification');
set local role anon;
select is(pg_temp.publie(pg_temp.s(21)) like '%cantine%', false, 'Une construction ne publie pas une correction à revérifier');
reset role;
select isnt((select facts_revision from public.public_campuses where id = pg_temp.s(21)), current_setting('essai.rev5')::uuid,
  'Le marqueur public vient de la révision antérieure');
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.constater(pg_temp.s(21), current_setting('essai.rev5')::uuid), '',
  'Un ancien artefact ne remet pas cette proposition en ligne');
select throws_ok(format($$select pg_temp.decider(%L, 'accepter')$$, pg_temp.p(5)), 'PT409', null,
  'Elle ne s''accepte plus : le site appartient à un autre établissement');
select is(pg_temp.decider(pg_temp.p(5), 'refuser', 'Le site a changé d''établissement.'), 'refusee:false', 'Elle se refuse');
reset role;

-- 10. Une acceptation déjà appliquée (reprise après restauration) ------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select is(pg_temp.envoyer(pg_temp.p(6), pg_temp.s(11), pg_temp.ch('bibliotheque', 'present')), 'envoyee', 'Rose propose une bibliothèque');
reset role;
select pg_temp.suite(pg_temp.s(11));
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_school_fact(pg_temp.s(11), null, 'bibliotheque', null, 'present', 'ecole', pg_temp.jour(pg_temp.p(6)), null);
reset role;
select set_config('essai.nb6', pg_temp.nb_rev(pg_temp.s(11))::text, true);
select pg_temp.suite(pg_temp.s(11));
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.decider(pg_temp.p(6), 'accepter'), 'acceptee:false', 'Le résultat est déjà là : l''acceptation passe');
reset role;
select is(pg_temp.nb_rev(pg_temp.s(11)) || ':' || ((select applied_revision from prive.page_proposals where id = pg_temp.p(6)) = pg_temp.rev(pg_temp.s(11))),
  current_setting('essai.nb6') || ':true', 'Sans rien réécrire : elle retient la révision en place');

-- 11. Après le refus de l'acceptée transférée ----------------------------------------------------------------------------

set local role anon;
select is(pg_temp.publie(pg_temp.s(21)),
  'eau:present:ecole:2026-11-15 | electricite:present:ecole:2026-11-20 | toilettes:present:ecole:2026-11-20',
  'Refuser la correction ne la rend pas publiable : la construction sert la révision d''avant');
reset role;
select is((select string_agg(action, ',' order by id) from prive.campus_fact_history where proposal_id = pg_temp.p(5)),
  'ajout,retrait', 'L''acceptation transférée et son retour du catalogue gardent leur trace dans l''historique');

select * from finish();
rollback;
