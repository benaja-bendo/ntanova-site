-- Lot C2-a (`20261207100000`, ticket 288) : la direction propose le mot de la direction depuis « Ma page ». Ce que la
-- base garantit : la portée d'établissement (droit `proposer_commun` ; un mandat limité à un site refusé pour lire le droit,
-- proposer, répondre, retirer) ; une seule proposition du mot ouverte par établissement, depuis n'importe quel site ;
-- l'envoi rejoué ; une proposition bien formée (1 à 400 signes, retrait explicite, rien ne change = refus) ; la version
-- de départ relue ; préciser, répondre, refuser, accepter, retirer ; l'accord daté écrit en privé avec le canal de
-- l'espace école ; le retrait du mot ; une révision par établissement servie avec son texte sur les seules pages
-- confirmées ; le constat refusé sur une page non confirmée (un établissement sans page confirmée accepte sans paraître) ;
-- une saisie de l'administration entre l'envoi et l'acceptation ; le transfert du site d'envoi (la proposition suit
-- l'établissement) ; la fusion d'établissements par rattachement ; une acceptée renvoyée en vérification (restauration)
-- qui rend le mot d'avant. Établissements fictifs.
--
-- Tout le test est UNE transaction ; la base ne tire qu'une révision du mot par transaction et par établissement.
-- `pg_temp.suite(établissement)` efface le réglage local qui nomme la révision déjà tirée : c'est, pour la base, le début
-- d'une autre transaction.

begin;
create extension if not exists pgtap with schema extensions;
select plan(91);

-- Mise en place (propriétaire) ------------------------------------------------------------------------------------------

select public.register_account(v.id::uuid, v.nom) from (values
  ('00000000-0000-4000-8000-0000000008d1', 'Ada'), ('00000000-0000-4000-8000-0000000008a1', 'Rose'),
  ('00000000-0000-4000-8000-0000000008a2', 'Paul'), ('00000000-0000-4000-8000-0000000008a3', 'Quentin'),
  ('00000000-0000-4000-8000-0000000008a5', 'Nina'), ('00000000-0000-4000-8000-0000000008a6', 'Marc'),
  ('00000000-0000-4000-8000-0000000008a9', 'Xavier')) v(id, nom);
insert into prive.admins (id) values ('00000000-0000-4000-8000-0000000008d1');

insert into public.institutions (id, name, kind) values
  ('a8000000-0000-4000-8000-000000000001', '[Exemple] Complexe scolaire Les Manguiers', 'privee'),
  ('a8000000-0000-4000-8000-000000000002', '[Exemple] École des Palmiers', 'privee'),
  ('a8000000-0000-4000-8000-000000000003', '[Exemple] Groupe scolaire du Fleuve', 'privee'),
  ('a8000000-0000-4000-8000-000000000004', '[Exemple] École de la Colline', 'privee');
insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication, verification_state, verified_on)
select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, v.pub, v.etat, case when v.etat = 'verifiee' then current_date end
from (values
  ('b8000000-0000-4000-8000-000000000011', 'a8000000-0000-4000-8000-000000000001', 'essai8-manguiers', 'Plateau', 'publiee', 'verifiee'),
  ('b8000000-0000-4000-8000-000000000012', 'a8000000-0000-4000-8000-000000000001', 'essai8-manguiers-moungali', 'Moungali', 'publiee', 'relevee'),
  ('b8000000-0000-4000-8000-000000000013', 'a8000000-0000-4000-8000-000000000001', 'essai8-manguiers-annexe', 'Annexe', 'brouillon', 'relevee'),
  ('b8000000-0000-4000-8000-000000000021', 'a8000000-0000-4000-8000-000000000002', 'essai8-palmiers', null, 'publiee', 'relevee'),
  ('b8000000-0000-4000-8000-000000000031', 'a8000000-0000-4000-8000-000000000003', 'essai8-fleuve', null, 'publiee', 'verifiee'),
  ('b8000000-0000-4000-8000-000000000041', 'a8000000-0000-4000-8000-000000000004', 'essai8-colline', null, 'publiee', 'verifiee')
) v(id, inst, slug, label, pub, etat)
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
  select '00000000-0000-4000-8000-0000000008' || case p when 'A' then 'd1' when 'R' then 'a1' when 'P' then 'a2'
    when 'Q' then 'a3' when 'N' then 'a5' when 'M' then 'a6' when 'X' then 'a9' end;
$$;
create function pg_temp.e(p int) returns uuid language sql immutable as $$ select ('a8000000-0000-4000-8000-00000000000' || p)::uuid $$;
create function pg_temp.s(p int) returns uuid language sql immutable as $$ select ('b8000000-0000-4000-8000-0000000000' || p)::uuid $$;
create function pg_temp.p(p int) returns uuid language sql immutable as $$ select ('c8000000-0000-4000-8000-0000000000' || lpad(p::text, 2, '0'))::uuid $$;
create function pg_temp.r(p int) returns uuid language sql immutable as $$ select ('d8000000-0000-4000-8000-0000000000' || lpad(p::text, 2, '0'))::uuid $$;
-- Lues avec les droits du propriétaire, appelées sous un compte.
create function pg_temp.base(p_campus uuid) returns jsonb language sql security definer as $$
  select prive.base_de_rubrique(c, 'mot') from public.campuses c where c.id = p_campus;
$$;
create function pg_temp.rev(p_inst uuid) returns uuid language sql security definer as $$
  select prive.revision_mot_de(p_inst);
$$;
create function pg_temp.nb_rev(p_inst uuid) returns int language sql security definer as $$
  select count(*)::int from prive.revisions_mot where institution_id = p_inst;
$$;
create function pg_temp.url(p_campus uuid) returns text language sql security definer as $$
  select 'https://ntanova.com/ecoles/' || slug || '-' || public_number || '/' from public.campuses where id = p_campus;
$$;
create function pg_temp.version(p uuid) returns int language sql security definer as $$
  select row_version from prive.page_proposals where id = p;
$$;
create function pg_temp.prop(p uuid) returns jsonb language sql security definer as $$
  select to_jsonb(x) from prive.page_proposals x where x.id = p;
$$;
create function pg_temp.site_accord(p uuid) returns uuid language sql security definer as $$
  select campus_id from prive.campus_statement_agreements where proposal_id = p and proposal_step = 'acceptation';
$$;
create function pg_temp.statut(p uuid) returns text language sql security definer as $$
  select status::text from prive.page_proposals where id = p;
$$;
create function pg_temp.mot(p_inst uuid) returns text language sql security definer as $$
  select coalesce((select body || ' (' || stated_on || ')' from public.institution_statements where institution_id = p_inst), 'aucun');
$$;
create function pg_temp.accord(p_inst uuid) returns text language sql security definer as $$
  select concat_ws('|', coalesce(body, '∅'), stated_on, agreed_role, channel, proposal_step, school_role,
                   case when recorded_by = pg_temp.c('A')::uuid then 'true' else 'false' end)
  from prive.campus_statement_agreements where institution_id = p_inst order by id desc limit 1;
$$;
-- Ce qu'une construction lit (droits d'un visiteur).
create function pg_temp.servi(p_campus uuid) returns text language sql as $$
  select coalesce(statement_body, '∅') || '|' || coalesce(statement_revision::text, '∅')
  from public.public_campuses where id = p_campus;
$$;
create function pg_temp.suite(p_inst uuid) returns void language sql as $$
  select set_config('ntanova.revision_mot_' || replace(p_inst::text, '-', ''), '', true);
$$;
-- Envoyer, sous le compte courant, avec la version de départ lue juste avant (comme l'écran). `p_texte` nul : le retrait.
create function pg_temp.envoyer(p_id uuid, p_campus uuid, p_texte text) returns text language sql as $$
  select status::text || ':' || replayed from public.submit_page_proposal(p_id, p_campus, 'mot', pg_temp.base(p_campus),
                                                                          jsonb_build_object('body', p_texte));
$$;
create function pg_temp.decider(p_id uuid, p_decision text, p_message text default null) returns text language sql as $$
  select status::text || ':' || replayed from public.decide_page_proposal(p_id, pg_temp.version(p_id), p_decision, p_message);
$$;
create function pg_temp.constater(p_campus uuid, p_vue uuid) returns text language sql as $$
  select coalesce(string_agg(status::text, ',' order by proposal_id), '')
  from public.record_public_revision(p_campus, 'mot', pg_temp.url(p_campus), p_vue);
$$;

select pg_temp.ouvrir(pg_temp.c('R'), pg_temp.e(1)::text, pg_temp.s(11)::text, 'tient_la_page');
select set_config('essai.m_paul', pg_temp.ouvrir(pg_temp.c('P'), pg_temp.e(1)::text, null, 'responsable')::text, true);
select set_config('essai.m_quentin', pg_temp.ouvrir(pg_temp.c('Q'), pg_temp.e(1)::text, null, 'responsable')::text, true);
select pg_temp.ouvrir(pg_temp.c('N'), pg_temp.e(2)::text, null, 'responsable');
select pg_temp.ouvrir(pg_temp.c('M'), pg_temp.e(4)::text, null, 'responsable');

-- 1. Droits ------------------------------------------------------------------------------------------------------------------

select is((select string_agg(p.proname, ',') from pg_proc p
           where p.pronamespace = 'prive'::regnamespace and has_function_privilege('authenticated', p.oid, 'execute')
             and p.proname in ('mot_de_l_etablissement', 'revision_mot_de', 'tirer_revision_mot', 'mot_modifie',
                               'appliquer_mot', 'rendre_mot_d_avant', 'mandat_pour_le_mot', 'pages_du_mot')),
  null, 'Les fonctions internes du mot restent hors de l''API');
select is((select string_agg(p.proname || ':' || r, ',') from pg_proc p, unnest(array['anon', 'service_role']) r
           where p.pronamespace = 'public'::regnamespace and has_function_privilege(r, p.oid, 'execute')
             and p.proname in ('my_institution_statement', 'submit_page_proposal', 'decide_page_proposal',
                               'record_public_revision', 'admin_page_proposals', 'set_campus_statement')),
  null, 'Ni un visiteur ni le service n''exécutent les gestes du mot');
select is((select relrowsecurity from pg_class where oid = 'prive.revisions_mot'::regclass), true,
  'La RLS est active sur les révisions du mot');
select is((select count(*)::int from information_schema.role_table_grants g
           where g.table_schema = 'prive' and g.table_name in ('revisions_mot', 'mot_a_publier')
             and g.grantee in ('anon', 'authenticated', 'service_role')), 0, 'Aucun rôle de l''API ne les lit ni ne les écrit');
select is(has_column_privilege('anon', 'public.public_campuses', 'statement_body', 'select')
          and has_column_privilege('anon', 'public.public_campuses', 'statement_revision', 'select')
          and not has_table_privilege('anon', 'public.institution_statements', 'select'), true,
  'Un visiteur lit le mot servi dans la projection, jamais la table');

-- 2. La révision du mot et la projection publique -----------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_statement(pg_temp.s(11), 'Bienvenue aux familles.', '2026-11-10', 'directeur', 'appel');
reset role;
select is(pg_temp.nb_rev(pg_temp.e(1)), 1, 'Le premier mot de l''établissement tire une révision');
select set_config('essai.rev_t0', pg_temp.rev(pg_temp.e(1))::text, true);
set local role anon;
select is(pg_temp.servi(pg_temp.s(11)), 'Bienvenue aux familles.|' || current_setting('essai.rev_t0'),
  'La page confirmée sert le mot et sa révision dans la même ligne');
select is(pg_temp.servi(pg_temp.s(12)), '∅|∅', 'Une page publiée non confirmée ne sert ni le mot ni sa révision');
select is((select count(*)::int from public.public_campus_statements where campus_id in (pg_temp.s(11), pg_temp.s(12))), 1,
  'La vue d''avant ne montre le mot que sur la page confirmée');
reset role;
select pg_temp.suite(pg_temp.e(1));
update public.institution_statements set body = body where institution_id = pg_temp.e(1);
select is(pg_temp.nb_rev(pg_temp.e(1)), 1, 'Une écriture qui ne change rien ne tire pas de révision');

-- 3. L'école lit le mot -------------------------------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('P'));
select is((select concat_ws('|', body, stated_on, source, can_propose, entries_open) from public.my_institution_statement(pg_temp.s(12))),
  'Bienvenue aux familles.|2026-11-10|administration|t|t',
  'Paul (mandat d''établissement) lit le mot depuis n''importe quel site, recueilli par NTanova, et peut le proposer');
select is((select base from public.my_institution_statement(pg_temp.s(12))),
  jsonb_build_object('body', 'Bienvenue aux familles.', 'stated_on', '2026-11-10'), 'La version de départ : le texte et sa date');
select is((select string_agg((x ->> 'campus_name') || ':' || (x ->> 'shows_statement'), ',' order by x ->> 'campus_name')
           from public.my_institution_statement(pg_temp.s(11)) m, jsonb_array_elements(m.sites) x),
  'Annexe:false,Moungali:false,Plateau:true', 'Les sites de l''établissement, et ceux qui montrent le mot (publiés et confirmés)');
select pg_temp.qui(pg_temp.c('R'));
select is((select can_propose from public.my_institution_statement(pg_temp.s(11))), false,
  'Rose (mandat limité au Plateau) lit le mot sans pouvoir le proposer');
select is((select string_agg(x ->> 'campus_name', ',' order by x ->> 'campus_name')
           from public.my_institution_statement(pg_temp.s(11)) m, jsonb_array_elements(m.sites) x),
  'Moungali,Plateau', 'Rose ne lit, des autres sites, que les publiés : pas le nom de l''Annexe en préparation');
select throws_ok(format($$select * from public.my_institution_statement(%L)$$, pg_temp.s(12)), '42501', null,
  'Rose ne lit pas un site hors de son mandat');
select pg_temp.qui(pg_temp.c('X'));
select throws_ok(format($$select * from public.my_institution_statement(%L)$$, pg_temp.s(11)), '42501', null,
  'Un compte sans mandat ne lit rien');

-- 4. Proposer : la portée d'établissement -------------------------------------------------------------------------------------

select pg_temp.qui(pg_temp.c('R'));
select throws_ok(format($$select pg_temp.envoyer(%L, %L, 'Un autre mot.')$$, pg_temp.p(1), pg_temp.s(11)), '42501', null,
  'Un mandat limité à un site ne propose pas le mot commun (42501)');
select pg_temp.qui(pg_temp.c('P'));
select is(pg_temp.envoyer(pg_temp.p(1), pg_temp.s(12), '  Notre école accueille chaque enfant.  '), 'envoyee:false',
  'Paul propose un nouveau mot depuis Moungali');
select is(pg_temp.envoyer(pg_temp.p(1), pg_temp.s(12), 'Notre école accueille chaque enfant.'), 'envoyee:true',
  'Le même envoi rejoué ne fait qu''une proposition');
select is(pg_temp.prop(pg_temp.p(1)) -> 'proposed',
  jsonb_build_object('body', 'Notre école accueille chaque enfant.'), 'Le texte est gardé sans espaces au bord');
select pg_temp.qui(pg_temp.c('Q'));
select throws_ok(format($$select pg_temp.envoyer(%L, %L, 'Encore un autre mot.')$$, pg_temp.p(2), pg_temp.s(11)), '23505', null,
  'Une seule proposition du mot ouverte par établissement, même depuis un autre site et par une autre personne');
select throws_ok(format($$select public.submit_page_proposal(%L, %L, 'mot', %L::jsonb, '{"body": "x", "stated_on": "2026-11-01"}')$$,
                        pg_temp.p(2), pg_temp.s(11), pg_temp.base(pg_temp.s(11))), '22023', null,
  'L''école ne choisit pas la date du mot');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, '   ')$$, pg_temp.p(2), pg_temp.s(11)), '22023', null,
  'Un texte vide est refusé (le retrait se dit par un texte nul)');
select throws_ok(format($$select pg_temp.envoyer(%L, %L, %L)$$, pg_temp.p(2), pg_temp.s(11), repeat('é', 401)), '22023', null,
  '401 caractères sont refusés');
select throws_ok(format($$select public.submit_page_proposal(%L, %L, 'mot', '{"body": null, "stated_on": null}', '{"body": "Un mot."}')$$,
                        pg_temp.p(2), pg_temp.s(11)), 'PT409', null, 'Une version de départ qui n''est plus la fiche demande de relire');
select pg_temp.qui(pg_temp.c('N'));
select throws_ok(format($$select pg_temp.envoyer(%L, %L, null)$$, pg_temp.p(2), pg_temp.s(21)), '22023', null,
  'Retirer un mot qui n''existe pas ne change rien');
select pg_temp.qui(pg_temp.c('P'));
select is((select count(*)::int from public.my_page_proposals(pg_temp.s(11)) where rubric = 'mot'), 1,
  'Paul suit la proposition du mot depuis le Plateau, quoiqu''envoyée de Moungali');
select pg_temp.qui(pg_temp.c('R'));
select is((select count(*)::int from public.my_page_proposals(pg_temp.s(11)) where rubric = 'mot'), 0,
  'Rose ne voit pas le dialogue du mot commun');
reset role;
select is(pg_temp.mot(pg_temp.e(1)), 'Bienvenue aux familles. (2026-11-10)', 'Une proposition ne change pas la fiche');

-- 5. Préciser, répondre, accepter, constater ------------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.decider(pg_temp.p(1), 'preciser', 'Ce mot vaut-il pour vos deux sites ?'), 'precision_demandee:false',
  'NTanova demande une précision');
select pg_temp.qui(pg_temp.c('R'));
select throws_ok(format($$select * from public.answer_page_proposal(%L, %s, %L, 'Oui, pour les deux.')$$,
                        pg_temp.p(1), pg_temp.version(pg_temp.p(1)), pg_temp.r(1)), '42501', null,
  'Un mandat limité à un site ne répond pas pour le mot');
select pg_temp.qui(pg_temp.c('Q'));
select is((select status::text from public.answer_page_proposal(pg_temp.p(1), pg_temp.version(pg_temp.p(1)), pg_temp.r(1),
                                                                 'Oui, pour les deux.')), 'envoyee',
  'Un collègue mandaté sur l''établissement répond ; la proposition repasse envoyée');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.suite(pg_temp.e(1));
select is(pg_temp.decider(pg_temp.p(1), 'accepter'), 'acceptee:false', 'NTanova accepte');
select is((select status::text || ':' || replayed from public.decide_page_proposal(pg_temp.p(1), pg_temp.version(pg_temp.p(1)) - 1, 'accepter', null)),
  'acceptee:true', 'Une acceptation rejouée ne réécrit rien');
reset role;
select is(pg_temp.mot(pg_temp.e(1)), 'Notre école accueille chaque enfant. (' || (current_timestamp at time zone 'Africa/Brazzaville')::date || ')',
  'Le mot de l''établissement change, daté du jour de l''envoi à Brazzaville');
select is(pg_temp.accord(pg_temp.e(1)),
  'Notre école accueille chaque enfant.|' || (current_timestamp at time zone 'Africa/Brazzaville')::date || '|autre|espace_ecole|acceptation|responsable|true',
  'L''accord est écrit en privé : jour de l''envoi, canal de l''espace école, rôle du mandat, accepté par NTanova');
select is(pg_temp.site_accord(pg_temp.p(1)), pg_temp.s(12),
  'L''accord porte le site d''envoi');
select is((select proposal_id from prive.revisions_mot where revision = pg_temp.rev(pg_temp.e(1))), pg_temp.p(1),
  'La révision écrite est celle de la proposition');
select is(pg_temp.servi(pg_temp.s(11)), 'Notre école accueille chaque enfant.|' || pg_temp.rev(pg_temp.e(1)),
  'La projection sert la correction acceptée (la page en ligne la reprendra à sa construction)');
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is((select (current_statement ->> 'body') || '|' || jsonb_array_length(statement_pages)
           from public.admin_page_proposals('a_publier') where proposal_id = pg_temp.p(1)),
  'Notre école accueille chaque enfant.|3', 'La file montre le mot du catalogue et les pages de l''établissement');
select throws_ok(format($$select pg_temp.constater(%L, %L)$$, pg_temp.s(12), pg_temp.rev(pg_temp.e(1))), 'PT409', null,
  'Le mot ne se constate pas sur une page non confirmée');
select is(pg_temp.constater(pg_temp.s(11), current_setting('essai.rev_t0')::uuid), 'acceptee',
  'La page servie porte encore l''ancien mot : rien ne change');
select is(pg_temp.constater(pg_temp.s(11), pg_temp.rev(pg_temp.e(1))), 'en_ligne',
  'La page confirmée sert la révision acceptée : en ligne');
select pg_temp.qui(pg_temp.c('P'));
select is((select status::text from public.my_page_proposals(pg_temp.s(12)) where proposal_id = pg_temp.p(1)), 'en_ligne',
  'L''école lit « en ligne »');
select is((select source from public.my_institution_statement(pg_temp.s(11))), 'ecole', 'Le mot vient désormais de l''école');

-- 6. Le retrait du mot -----------------------------------------------------------------------------------------------------------

select is(pg_temp.envoyer(pg_temp.p(3), pg_temp.s(11), null), 'envoyee:false', 'Paul propose le retrait du mot');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.suite(pg_temp.e(1));
select is(pg_temp.decider(pg_temp.p(3), 'accepter'), 'acceptee:false', 'NTanova accepte le retrait');
reset role;
select is(pg_temp.mot(pg_temp.e(1)), 'aucun', 'L''établissement n''a plus de mot');
select is(pg_temp.accord(pg_temp.e(1)), '∅|autre|espace_ecole|acceptation|responsable|true',
  'Le retrait garde son accord : canal et rôle, sans texte ni date');
select is(pg_temp.servi(pg_temp.s(11)), '∅|' || pg_temp.rev(pg_temp.e(1)),
  'La page confirmée ne sert plus de mot, mais sa révision, pour constater le retrait');
select is((select count(*)::int from public.public_campus_statements where campus_id = pg_temp.s(11)), 0,
  'La vue d''avant ne montre plus de mot');
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.constater(pg_temp.s(11), pg_temp.rev(pg_temp.e(1))), 'en_ligne', 'Le retrait se constate en ligne');

-- 7. Retirer, refuser ----------------------------------------------------------------------------------------------------------

select pg_temp.qui(pg_temp.c('P'));
select is(pg_temp.envoyer(pg_temp.p(4), pg_temp.s(11), 'Un mot à reprendre.'), 'envoyee:false', 'Paul propose un mot');
select pg_temp.qui(pg_temp.c('Q'));
select throws_ok(format($$select public.withdraw_page_proposal(%L, 1)$$, pg_temp.p(4)), 'PT404', null,
  'Seul l''auteur retire sa proposition');
select pg_temp.qui(pg_temp.c('P'));
select is(public.withdraw_page_proposal(pg_temp.p(4), 1)::text, 'retiree', 'Paul la retire');
select is(public.withdraw_page_proposal(pg_temp.p(4), 1)::text, 'retiree', 'Le retrait rejoué rend le même état');
select is(pg_temp.envoyer(pg_temp.p(5), pg_temp.s(11), 'Un mot que NTanova ne retient pas.'), 'envoyee:false',
  'Une nouvelle proposition peut partir');
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.decider(pg_temp.p(5), 'refuser', 'Le mot nomme une personne.'), 'refusee:false', 'NTanova refuse');
select pg_temp.qui(pg_temp.c('P'));
select is((select status_reason from public.my_page_proposals(pg_temp.s(11)) where proposal_id = pg_temp.p(5)),
  'Le mot nomme une personne.', 'L''école lit la phrase du refus');
reset role;
select is(pg_temp.mot(pg_temp.e(1)), 'aucun', 'Ni le retrait ni le refus ne changent la fiche');

-- 8. Une saisie de NTanova entre l'envoi et l'acceptation ------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('P'));
select is(pg_temp.envoyer(pg_temp.p(6), pg_temp.s(11), 'Le mot de Paul.'), 'envoyee:false', 'Paul propose un mot');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.suite(pg_temp.e(1));
select public.set_campus_statement(pg_temp.s(12), 'Le mot recueilli par téléphone.', '2026-12-01', 'promoteur', 'appel');
select pg_temp.suite(pg_temp.e(1));
select throws_ok(format($$select pg_temp.decider(%L, 'accepter')$$, pg_temp.p(6)), 'PT409', null,
  'Le mot a changé depuis l''envoi : l''acceptation est refusée');
select is(pg_temp.decider(pg_temp.p(6), 'refuser', 'NTanova a recueilli un autre mot entre-temps.'), 'refusee:false',
  'NTanova peut refuser');
select pg_temp.qui(pg_temp.c('P'));
select is(pg_temp.envoyer(pg_temp.p(7), pg_temp.s(11), 'Le mot redit par NTanova.'), 'envoyee:false', 'Paul propose un autre mot');
select pg_temp.qui(pg_temp.c('A'));
select pg_temp.suite(pg_temp.e(1));
select public.set_campus_statement(pg_temp.s(11), 'Le mot redit par NTanova.', '2026-12-02', 'directeur', 'sur_place');
select set_config('essai.rev_admin', pg_temp.rev(pg_temp.e(1))::text, true);
select pg_temp.suite(pg_temp.e(1));
select is(pg_temp.decider(pg_temp.p(7), 'accepter'), 'acceptee:false',
  'NTanova a déjà saisi le même texte : l''acceptation ne réécrit rien');
select is((pg_temp.prop(pg_temp.p(7)) ->> 'applied_revision')::uuid, current_setting('essai.rev_admin')::uuid,
  'La révision retenue est celle de la saisie');
reset role;
select is(pg_temp.accord(pg_temp.e(1)), 'Le mot redit par NTanova.|2026-12-02|directeur|sur_place|true',
  'Aucun accord de l''espace école n''est écrit par-dessus la saisie');

-- 9. Un établissement sans page confirmée -----------------------------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('N'));
select is(pg_temp.envoyer(pg_temp.p(8), pg_temp.s(21), 'Le mot des Palmiers.'), 'envoyee:false', 'Nina propose un mot');
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.decider(pg_temp.p(8), 'accepter'), 'acceptee:false', 'NTanova l''accepte');
select is(pg_temp.servi(pg_temp.s(21)), '∅|∅', 'Aucune page ne le sert : la seule page n''est pas confirmée');
select throws_ok(format($$select pg_temp.constater(%L, %L)$$, pg_temp.s(21), pg_temp.rev(pg_temp.e(2))), 'PT409', null,
  'Le constat est refusé : la correction ne passe jamais « en ligne »');
select pg_temp.qui(pg_temp.c('N'));
select is((select body || '|' || (select bool_or((x ->> 'shows_statement')::boolean) from jsonb_array_elements(sites) x)
           from public.my_institution_statement(pg_temp.s(21))), 'Le mot des Palmiers.|false',
  'Ma page peut dire que le mot accepté n''apparaît sur aucune page');
select is((select status::text from public.my_page_proposals(pg_temp.s(21)) where proposal_id = pg_temp.p(8)), 'acceptee',
  'La correction reste acceptée, en attente');

-- 10. Le transfert du site d'envoi : la proposition suit l'établissement -----------------------------------------------------------

select pg_temp.qui(pg_temp.c('P'));
select is(pg_temp.envoyer(pg_temp.p(9), pg_temp.s(12), 'Le mot envoyé de Moungali.'), 'envoyee:false', 'Paul propose depuis Moungali');
select pg_temp.qui(pg_temp.c('A'));
select public.attach_campus_to_institution(pg_temp.s(12), pg_temp.e(3));
select is(pg_temp.statut(pg_temp.p(9)), 'envoyee', 'Moungali rattaché à une autre école : la proposition du mot reste ouverte');
select is((select status::text from public.school_memberships where id = current_setting('essai.m_paul')::uuid), 'actif',
  'Le mandat d''établissement de Paul reste actif');
select pg_temp.suite(pg_temp.e(1));
select is(pg_temp.decider(pg_temp.p(9), 'accepter'), 'acceptee:false', 'NTanova l''accepte pour l''établissement');
select is(pg_temp.site_accord(pg_temp.p(9)), pg_temp.s(11),
  'L''accord porte un site encore de l''établissement');
reset role;
select is(pg_temp.mot(pg_temp.e(1)), 'Le mot envoyé de Moungali. (' || (current_timestamp at time zone 'Africa/Brazzaville')::date || ')',
  'Le mot de l''établissement change');

-- 11. Une acceptée renvoyée en vérification (restauration) rend le mot d'avant ----------------------------------------------------

select pg_temp.suite(pg_temp.e(1));
update prive.page_proposals set status = 'a_reverifier', status_reason = 'restauration' where id = pg_temp.p(9);
select is(pg_temp.mot(pg_temp.e(1)), 'Le mot redit par NTanova. (2026-12-02)', 'Le mot d''avant revient, avec sa date');
select is(pg_temp.accord(pg_temp.e(1)), 'Le mot redit par NTanova.|2026-12-02|directeur|sur_place|retour|true',
  'Le retour est écrit, avec l''accord d''origine');
select is((select proposal_id from prive.revisions_mot where revision = pg_temp.rev(pg_temp.e(1))), null,
  'La révision du retour ne dépend d''aucune proposition');
set local role anon;
select is(pg_temp.servi(pg_temp.s(11)), 'Le mot redit par NTanova.|' || pg_temp.rev(pg_temp.e(1)),
  'La projection sert le mot d''avant');
reset role;

-- 12. La fusion d'établissements : le rattachement du dernier site ------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('M'));
select is(pg_temp.envoyer(pg_temp.p(10), pg_temp.s(41), 'Le mot de la Colline.'), 'envoyee:false', 'Marc propose un mot');
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.decider(pg_temp.p(10), 'accepter'), 'acceptee:false', 'NTanova l''accepte');
select public.attach_campus_to_institution(pg_temp.s(41), pg_temp.e(3));
select is(pg_temp.statut(pg_temp.p(10)), 'a_reverifier', 'L''établissement a disparu : la proposition est à revérifier');
reset role;
select is(pg_temp.mot(pg_temp.e(3)), 'Le mot de la Colline. (' || (current_timestamp at time zone 'Africa/Brazzaville')::date || ')',
  'Le rattachement a transporté le mot vers l''école qui reçoit le site (geste de NTanova)');
select is(pg_temp.servi(pg_temp.s(31)), 'Le mot de la Colline.|' || pg_temp.rev(pg_temp.e(3)),
  'Ses pages confirmées le servent, par une révision qui ne dépend d''aucune proposition');
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select throws_ok(format($$select pg_temp.decider(%L, 'accepter')$$, pg_temp.p(10)), 'PT409', null,
  'Une proposition d''un établissement disparu ne s''accepte plus');
select is(pg_temp.decider(pg_temp.p(10), 'refuser', 'L''école a été réunie à une autre.'), 'refusee:false', 'Elle se refuse');
reset role;

select * from finish();
rollback;
