-- Lot 3 SaaS (`20261206100000`), revue de la PR 274 : ce que la fiche publique sert des équipements quand une correction
-- acceptée repasse « à revérifier » (transfert du site, restauration), est ensuite refusée, puis qu'un AUTRE équipement
-- change ; qu'un brouillon repris après que NTanova a redit la même ligne ne s'écrit pas par-dessus ; et qu'un relevé de
-- relais accepté suit les règles de publication d'une saisie de l'administration (provenance,
-- « non précisé » contre « absent », une révision publiable, publication constatée). Établissements fictifs.
--
-- La règle éprouvée : les équipements qu'un geste ne touche pas ne reprennent jamais une ancienne valeur et n'en perdent
-- aucune ; une correction à revérifier n'est jamais servie, ni directement, ni par la révision d'une saisie suivante.
--
-- Tout le test est UNE transaction ; la base ne tire qu'une révision par transaction et par site. `pg_temp.suite(site)`
-- efface le réglage local qui nomme la révision déjà tirée : c'est, pour la base, le début d'une autre transaction.

begin;
create extension if not exists pgtap with schema extensions;
select plan(36);

-- Mise en place (propriétaire) ------------------------------------------------------------------------------------------

select public.register_account(v.id::uuid, v.nom) from (values
  ('00000000-0000-4000-8000-0000000008d1', 'Ada'), ('00000000-0000-4000-8000-0000000008a1', 'Rose'),
  ('00000000-0000-4000-8000-0000000008a2', 'Paul')) v(id, nom);
insert into prive.admins (id) values ('00000000-0000-4000-8000-0000000008d1');
select public.register_relay('00000000-0000-4000-8000-0000000008b1', 'google-revue-l', '[Luc]');
select public.activer_relais('00000000-0000-4000-8000-0000000008b1', (select id from public.lots where nom = 'Tié-Tié'));

insert into public.institutions (id, name, kind) values
  ('a8000000-0000-4000-8000-000000000001', '[Exemple] École des Cocotiers', 'privee'),
  ('a8000000-0000-4000-8000-000000000002', '[Exemple] Collège du Plateau', 'privee');
insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, 'publiee'
from (values
  ('b8000000-0000-4000-8000-000000000011', 'a8000000-0000-4000-8000-000000000001', 'essai8-transfert', 'Transfert'),
  ('b8000000-0000-4000-8000-000000000012', 'a8000000-0000-4000-8000-000000000001', 'essai8-refus', 'Refus'),
  ('b8000000-0000-4000-8000-000000000013', 'a8000000-0000-4000-8000-000000000001', 'essai8-restauration', 'Restauration'),
  ('b8000000-0000-4000-8000-000000000014', 'a8000000-0000-4000-8000-000000000001', 'essai8-reprise', 'Reprise'),
  ('b8000000-0000-4000-8000-000000000015', 'a8000000-0000-4000-8000-000000000001', 'essai8-brouillon', 'Brouillon'),
  ('b8000000-0000-4000-8000-000000000021', 'a8000000-0000-4000-8000-000000000001', 'essai8-releve', 'Relevé'),
  ('b8000000-0000-4000-8000-000000000022', 'a8000000-0000-4000-8000-000000000001', 'essai8-saisie', 'Saisie'),
  ('b8000000-0000-4000-8000-000000000031', 'a8000000-0000-4000-8000-000000000002', 'essai8-plateau', null)
) v(id, inst, slug, label)
cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;

create function pg_temp.qui(p_sub text) returns void language sql as $$
  select set_config('request.jwt.claims',
    case when p_sub is null then '' else json_build_object('sub', p_sub, 'role', 'authenticated')::text end, true);
$$;
create function pg_temp.c(p text) returns text language sql immutable as $$
  select '00000000-0000-4000-8000-0000000008' || case p when 'A' then 'd1' when 'R' then 'a1' when 'P' then 'a2'
    when 'L' then 'b1' end;
$$;
create function pg_temp.e(p int) returns uuid language sql immutable as $$ select ('a8000000-0000-4000-8000-00000000000' || p)::uuid $$;
create function pg_temp.s(p int) returns uuid language sql immutable as $$ select ('b8000000-0000-4000-8000-0000000000' || p)::uuid $$;
create function pg_temp.p(p int) returns uuid language sql immutable as $$ select ('c8000000-0000-4000-8000-0000000000' || lpad(p::text, 2, '0'))::uuid $$;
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
-- Le catalogue : ce que l'administration lit et que la prochaine saisie reprendra.
create function pg_temp.fiche(p_campus uuid) returns text language sql security definer as $$
  select coalesce(string_agg(concat_ws(':', key, custom_label, value, source, observed_on, note), ' | '
                             order by key::text collate "C", custom_label collate "C" nulls first), '')
  from public.campus_facts where campus_id = p_campus;
$$;
-- Ce que sert la révision annoncée par la projection publique : le contenu qu'une construction publie avec ce marqueur.
create function pg_temp.publie(p_campus uuid) returns text language sql security definer as $$
  select coalesce(string_agg(concat_ws(':', f ->> 'key', f ->> 'label', f ->> 'value', f ->> 'source', f ->> 'observed_on',
                                       f ->> 'note'), ' | '
                             order by f ->> 'key' collate "C", f ->> 'label' collate "C" nulls first), '')
  from public.public_campuses pc
  join prive.revisions_equipements r on r.revision = pc.facts_revision
  cross join lateral jsonb_array_elements(r.facts) f
  where pc.id = p_campus;
$$;
create function pg_temp.suite(p_campus uuid) returns void language sql as $$
  select set_config('ntanova.revision_equipements_' || replace(p_campus::text, '-', ''), '', true);
$$;
create function pg_temp.ch(p_cle text, p_etat text, p_note text default null) returns jsonb language sql immutable as $$
  select jsonb_build_object('key', p_cle, 'value', p_etat)
    || case when p_note is null then '{}'::jsonb else jsonb_build_object('note', p_note) end;
$$;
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
-- Une correction de Rose (responsable des Cocotiers), envoyée puis acceptée, chacune dans sa transaction.
create function pg_temp.acceptee(p_id uuid, p_campus uuid, variadic p jsonb[]) returns text language plpgsql as $$
declare v text;
begin
  perform pg_temp.qui(pg_temp.c('R'));
  perform public.submit_page_proposal(p_id, p_campus, 'equipements', pg_temp.base(p_campus),
                                      jsonb_build_object('changes', to_jsonb(p)));
  perform pg_temp.suite(p_campus);
  perform pg_temp.qui(pg_temp.c('A'));
  select pg_temp.decider(p_id, 'accepter') into v;
  perform pg_temp.suite(p_campus);
  return v;
end;
$$;

insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name) values
  (pg_temp.c('R')::uuid, pg_temp.e(1), null, 'responsable', '', null),
  (pg_temp.c('P')::uuid, pg_temp.e(2), null, 'responsable', '', null);

-- Ce que NTanova sait déjà, saisi par l'administration (une seule transaction pour tous les sites).
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_school_fact(s, null, 'cantine', null, 'absent', 'ecole', '2026-11-12', 'Les élèves apportent leur repas')
from unnest(array[pg_temp.s(11), pg_temp.s(12), pg_temp.s(13), pg_temp.s(14), pg_temp.s(15), pg_temp.s(21), pg_temp.s(22)]) s;
select public.set_school_fact(pg_temp.s(11), null, 'cloture', null, 'present', 'terrain', '2026-11-10', null);
select public.set_school_fact(pg_temp.s(11), null, 'electricite', null, 'present', 'ecole', '2026-11-12', null);
select public.set_school_fact(pg_temp.s(12), null, 'bibliotheque', null, 'present', 'ecole', '2026-11-12', null);
select public.set_school_fact(pg_temp.s(13), null, 'toilettes', null, 'present', 'ecole', '2026-11-12', null);
select public.set_school_fact(pg_temp.s(14), null, 'cloture', null, 'present', 'terrain', '2026-11-10', null);
select public.set_school_fact(s, null, 'terrain_sport', null, 'present', 'terrain', '2026-11-01', null)
from unnest(array[pg_temp.s(21), pg_temp.s(22)]) s;
reset role;
select pg_temp.suite(s) from generate_series(11, 15) n, lateral (select pg_temp.s(n) s) x;
select pg_temp.suite(pg_temp.s(21)), pg_temp.suite(pg_temp.s(22));

-- 1. Acceptée, puis transférée ; NTanova note ensuite un autre équipement ---------------------------------------------------

set local role authenticated;
select is(pg_temp.acceptee(pg_temp.p(1), pg_temp.s(11), pg_temp.ch('cantine', 'present', 'Repas chauds'),
                           pg_temp.ch('electricite', 'non_precise')),
  'acceptee:false', 'Rose corrige la cantine et retire l''électricité ; NTanova accepte');
select pg_temp.qui(pg_temp.c('A'));
select public.attach_campus_to_institution(pg_temp.s(11), pg_temp.e(2));
reset role;
select is(pg_temp.statut(pg_temp.p(1)), 'a_reverifier', 'Le site change d''établissement : l''acceptée repasse à revérifier');
select is(pg_temp.fiche(pg_temp.s(11)),
  'cantine:absent:ecole:2026-11-12:Les élèves apportent leur repas | cloture:present:terrain:2026-11-10 | electricite:present:ecole:2026-11-12',
  'Le catalogue revient à ce que la fiche sert : la correction à revérifier n''y reste pas');
select is(pg_temp.publie(pg_temp.s(11)), pg_temp.fiche(pg_temp.s(11)), 'La fiche sert la même chose');
select pg_temp.suite(pg_temp.s(11));
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_school_fact(pg_temp.s(11), null, 'eau', null, 'present', 'terrain', '2026-11-20', null);
reset role;
select is(pg_temp.publie(pg_temp.s(11)),
  'cantine:absent:ecole:2026-11-12:Les élèves apportent leur repas | cloture:present:terrain:2026-11-10 | eau:present:terrain:2026-11-20 | electricite:present:ecole:2026-11-12',
  'Une saisie de l''eau ne publie que l''eau : la cantine ne reprend pas la valeur à revérifier, l''électricité n''est pas perdue');
select is((select string_agg(action || ':' || coalesce(after_data ->> 'key', before_data ->> 'key'), ' | ' order by id)
           from prive.campus_fact_history where proposal_id = pg_temp.p(1)),
  'modification:cantine | retrait:electricite | modification:cantine | ajout:electricite',
  'L''historique garde l''acceptation et son retour, avec la proposition');

-- 2. Acceptée, transférée puis refusée ; l'école du nouvel établissement corrige un autre équipement --------------------------

set local role authenticated;
select is(pg_temp.acceptee(pg_temp.p(2), pg_temp.s(12), pg_temp.ch('bibliotheque', 'absent', 'Fermée')),
  'acceptee:false', 'Rose dit la bibliothèque fermée ; NTanova accepte');
select pg_temp.qui(pg_temp.c('A'));
select public.attach_campus_to_institution(pg_temp.s(12), pg_temp.e(2));
reset role;
select pg_temp.suite(pg_temp.s(12));
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.decider(pg_temp.p(2), 'refuser', 'Le site a changé d''établissement.'), 'refusee:false', 'NTanova la refuse');
select pg_temp.qui(pg_temp.c('P'));
select is(pg_temp.envoyer(pg_temp.p(3), pg_temp.s(12), pg_temp.ch('eau', 'present', 'Un puits')), 'envoyee',
  'Paul, responsable du Plateau, propose l''eau depuis la fiche qu''il lit');
reset role;
select pg_temp.suite(pg_temp.s(12));
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.decider(pg_temp.p(3), 'accepter'), 'acceptee:false', 'NTanova accepte l''eau');
reset role;
select is(pg_temp.publie(pg_temp.s(12)),
  'bibliotheque:present:ecole:2026-11-12 | cantine:absent:ecole:2026-11-12:Les élèves apportent leur repas | eau:present:ecole:'
  || pg_temp.jour(pg_temp.p(3)) || ':Un puits',
  'La fiche publie l''eau ; la bibliothèque refusée n''est jamais publiée par la correction suivante');
select is(pg_temp.fiche(pg_temp.s(12)), pg_temp.publie(pg_temp.s(12)), 'Le catalogue dit la même chose');

-- 3. Acceptée, puis à revérifier après une restauration ; NTanova note un autre équipement -----------------------------------

set local role authenticated;
select is(pg_temp.acceptee(pg_temp.p(4), pg_temp.s(13), pg_temp.ch('toilettes', 'absent', 'En travaux')),
  'acceptee:false', 'Rose dit les toilettes en travaux ; NTanova accepte');
reset role;
update prive.page_proposals set status = 'a_reverifier', status_reason = 'restauration' where id = pg_temp.p(4);
select pg_temp.suite(pg_temp.s(13));
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_school_fact(pg_temp.s(13), null, 'eau', null, 'present', 'terrain', '2026-11-20', null);
reset role;
select is(pg_temp.publie(pg_temp.s(13)),
  'cantine:absent:ecole:2026-11-12:Les élèves apportent leur repas | eau:present:terrain:2026-11-20 | toilettes:present:ecole:2026-11-12',
  'Après une restauration, une saisie de l''eau ne publie pas des toilettes à revérifier');
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select throws_ok(format($$select pg_temp.decider(%L, 'accepter')$$, pg_temp.p(4)), 'PT409', null,
  'Revérifiée après la saisie de l''eau : la fiche a changé depuis l''envoi, NTanova demande une précision ou refuse');
reset role;
select is(pg_temp.fiche(pg_temp.s(13)), pg_temp.publie(pg_temp.s(13)), 'Le catalogue dit ce que la fiche sert');

-- 4. Acceptée, une ligne changée depuis par NTanova, puis transférée : rien n'est perdu ---------------------------------------

set local role authenticated;
select is(pg_temp.acceptee(pg_temp.p(5), pg_temp.s(14), pg_temp.ch('cantine', 'present'), pg_temp.ch('cloture', 'non_precise')),
  'acceptee:false', 'Rose ouvre une cantine et retire la clôture ; NTanova accepte');
select pg_temp.qui(pg_temp.c('A'));
select public.set_school_fact(pg_temp.s(14), pg_temp.fait(pg_temp.s(14), 'cantine'), 'cantine', null, 'present', 'ecole',
                              '2026-11-30', 'Le midi seulement');
reset role;
select pg_temp.suite(pg_temp.s(14));
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.attach_campus_to_institution(pg_temp.s(14), pg_temp.e(2));
reset role;
select is(pg_temp.publie(pg_temp.s(14)),
  'cantine:present:ecole:2026-11-30:Le midi seulement | cloture:present:terrain:2026-11-10',
  'La cantine redite par NTanova reste ; la clôture retirée par la correction à revérifier revient');
select is(pg_temp.fiche(pg_temp.s(14)), pg_temp.publie(pg_temp.s(14)), 'Le catalogue dit la même chose');

-- 5. Un relevé accepté suit les règles d'une saisie de l'administration ------------------------------------------------------

-- Une correction de l'école acceptée sur chacun des deux sites jumeaux, pas encore en ligne.
set local role authenticated;
select is(pg_temp.acceptee(pg_temp.p(6), pg_temp.s(21), pg_temp.ch('informatique', 'present', 'Douze postes')),
  'acceptee:false', 'Rose déclare une salle informatique au site du relevé');
select is(pg_temp.acceptee(pg_temp.p(7), pg_temp.s(22), pg_temp.ch('informatique', 'present', 'Douze postes')),
  'acceptee:false', 'Et la même au site jumeau');
select set_config('essai.rev6', pg_temp.rev(pg_temp.s(21))::text, true);
select set_config('essai.nb21', pg_temp.nb_rev(pg_temp.s(21))::text, true);

-- Le relais passe au premier site : il voit la cantine, le terrain de sport et des toilettes ; la clôture, non.
select pg_temp.qui(pg_temp.c('L'));
insert into public.field_submissions (id, taken_at, sign_name, seen_equipment, fence)
values ('e8000000-0000-4000-8000-000000000001', '2026-12-01 09:00+01', '[Exemple] École des Cocotiers',
        '{cantine,terrain_sport,toilettes}', 'non');
select pg_temp.qui(pg_temp.c('A'));
select lives_ok($$select public.accept_reviewed_submission('e8000000-0000-4000-8000-000000000001', 'update_campus',
    p_campus => 'b8000000-0000-4000-8000-000000000021',
    p_facts => '[{"key":"cantine","value":"present"},{"key":"terrain_sport","value":"present"},{"key":"toilettes","value":"present"},{"key":"cloture","value":"absent"}]')$$,
  'NTanova accepte le relevé et garde ce que le relais a vu');
reset role;
select is(pg_temp.fiche(pg_temp.s(21)),
  'cantine:absent:ecole:2026-11-12:Les élèves apportent leur repas | cloture:absent:terrain:2026-12-01 | informatique:present:ecole:'
  || pg_temp.jour(pg_temp.p(6)) || ':Douze postes | terrain_sport:present:terrain:2026-12-01 | toilettes:present:terrain:2026-12-01',
  'Provenance : faits du terrain datés de la photo ; la déclaration de l''école sur la cantine reste ; rien n''est déduit absent');
select is(pg_temp.nb_rev(pg_temp.s(21)), current_setting('essai.nb21')::int + 1, 'Un relevé, une révision');
select is((select proposal_id from prive.revisions_equipements where revision = pg_temp.rev(pg_temp.s(21))), null,
  'La révision du relevé ne dépend d''aucune proposition : elle est publiable');
select is(pg_temp.publie(pg_temp.s(21)), pg_temp.fiche(pg_temp.s(21)), 'La fiche sert le relevé et la correction acceptée');
select is((select facts_revision from public.public_campuses where id = pg_temp.s(21)), pg_temp.rev(pg_temp.s(21)),
  'Et annonce sa révision');

-- Le même geste par l'administration, au site jumeau.
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_school_fact(pg_temp.s(22), null, 'toilettes', null, 'present', 'terrain', '2026-12-01', null);
reset role;

-- Publication constatée : la révision servie, plus récente, contient la correction de l'école.
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.constater(pg_temp.s(21), pg_temp.rev(pg_temp.s(21))), 'en_ligne',
  'Après un relevé sur d''autres équipements, la correction acceptée est constatée en ligne, pas « remplacée »');
select is(pg_temp.constater(pg_temp.s(22), pg_temp.rev(pg_temp.s(22))), 'en_ligne',
  'De même après une saisie de l''administration');
reset role;
select is(pg_temp.statut(pg_temp.p(6)) || ':' || pg_temp.statut(pg_temp.p(7)), 'en_ligne:en_ligne', 'Les deux sont en ligne');

-- Une ligne de la correction changée ensuite : là, elle est remplacée.
set local role authenticated;
select is(pg_temp.acceptee(pg_temp.p(8), pg_temp.s(22), pg_temp.ch('bibliotheque', 'present')), 'acceptee:false',
  'Rose déclare une bibliothèque au site jumeau');
select pg_temp.qui(pg_temp.c('A'));
select public.set_school_fact(pg_temp.s(22), pg_temp.fait(pg_temp.s(22), 'bibliotheque'), 'bibliotheque', null, 'absent', 'ecole',
                              '2026-12-02', 'Fermée pour travaux');
select is(pg_temp.constater(pg_temp.s(22), pg_temp.rev(pg_temp.s(22))), 'remplacee',
  'NTanova a redit la bibliothèque autrement : la correction est remplacée, jamais dite en ligne');
reset role;

-- 6. Un brouillon commencé, la même ligne redite par NTanova entre-temps, puis repris -----------------------------------------
-- La base contrôle la version de départ du brouillon : rien ne s'écrit par-dessus la ligne redite sans l'avoir relue.

set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select set_config('essai.depart', pg_temp.base(pg_temp.s(15))::text, true);
select pg_temp.qui(pg_temp.c('A'));
select public.set_school_fact(pg_temp.s(15), pg_temp.fait(pg_temp.s(15), 'cantine'), 'cantine', null, 'absent', 'ecole',
                              '2026-12-02', 'Repas le mercredi');
select pg_temp.suite(pg_temp.s(15));
select pg_temp.qui(pg_temp.c('R'));
select throws_ok(format($$select * from public.submit_page_proposal(%L, %L, 'equipements', %L, %L)$$,
                        pg_temp.p(9), pg_temp.s(15), current_setting('essai.depart'),
                        jsonb_build_object('changes', jsonb_build_array(pg_temp.ch('cantine', 'present', 'Repas chauds'),
                                                                        pg_temp.ch('eau', 'present')))),
  'PT409', null, 'Le brouillon repris, posé sur la cantine d''avant, est refusé : relire d''abord');
reset role;
select is(pg_temp.fiche(pg_temp.s(15)), 'cantine:absent:ecole:2026-12-02:Repas le mercredi',
  'La ligne redite par NTanova reste, rien d''autre n''est écrit');
set local role authenticated;
select pg_temp.qui(pg_temp.c('R'));
select is(pg_temp.envoyer(pg_temp.p(10), pg_temp.s(15), pg_temp.ch('cantine', 'present', 'Repas chauds'), pg_temp.ch('eau', 'present')),
  'envoyee', 'Relu, le même brouillon part, posé sur la page relue');
reset role;
select is((select f ->> 'note' from prive.page_proposals pp cross join lateral jsonb_array_elements(pp.base -> 'facts') f
           where pp.id = pg_temp.p(10) and f ->> 'key' = 'cantine'), 'Repas le mercredi',
  'Sa version de départ est la cantine redite : NTanova verra ce que l''école corrige');

select * from finish();
rollback;
