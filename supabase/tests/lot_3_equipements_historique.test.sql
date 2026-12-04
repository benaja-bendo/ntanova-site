-- Lot 3 SaaS (`20261206100000`), revue de la PR 274 (suite) : le retour au catalogue d'une correction acceptée qui repasse
-- « à revérifier » se décide sur l'HISTORIQUE des écritures, jamais sur une ressemblance de valeurs.
--   1. L'école retire la cantine (« non précisé ») ; NTanova la remet, puis la retire de son côté ; le site est transféré :
--      la cantine reste absente du catalogue et de la fiche publique (le dernier geste est celui de NTanova).
--   2. NTanova réécrit la cantine exactement comme la correction l'avait écrite (même état, même source, même date, même
--      précision) ; le site est transféré : la valeur de NTanova reste.
--   3. Garde-fou : une ligne changée sans trace dans l'historique (maintenance en SQL) n'est jamais touchée.
--   4. Chaque écriture d'une correction porte son étape dans l'historique : `acceptation`, puis `retour`.
-- Établissements fictifs. Tout le test est UNE transaction ; `pg_temp.suite(site)` efface le réglage local qui nomme la
-- révision déjà tirée : c'est, pour la base, le début d'une autre transaction.

begin;
create extension if not exists pgtap with schema extensions;
select plan(16);

-- Mise en place (propriétaire) ------------------------------------------------------------------------------------------

select public.register_account(v.id::uuid, v.nom) from (values
  ('00000000-0000-4000-8000-0000000006d1', 'Ada'), ('00000000-0000-4000-8000-0000000006a1', 'Rose')) v(id, nom);
insert into prive.admins (id) values ('00000000-0000-4000-8000-0000000006d1');

insert into public.institutions (id, name, kind) values
  ('a6000000-0000-4000-8000-000000000001', '[Exemple] École des Baobabs', 'privee'),
  ('a6000000-0000-4000-8000-000000000002', '[Exemple] Collège de la Lagune', 'privee');
insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, 'publiee'
from (values
  ('b6000000-0000-4000-8000-000000000061', 'a6000000-0000-4000-8000-000000000001', 'essai6-retrait', 'Retrait'),
  ('b6000000-0000-4000-8000-000000000062', 'a6000000-0000-4000-8000-000000000001', 'essai6-identique', 'Identique'),
  ('b6000000-0000-4000-8000-000000000063', 'a6000000-0000-4000-8000-000000000001', 'essai6-sans-trace', 'Sans trace'),
  ('b6000000-0000-4000-8000-000000000064', 'a6000000-0000-4000-8000-000000000001', 'essai6-retour', 'Retour'),
  ('b6000000-0000-4000-8000-000000000071', 'a6000000-0000-4000-8000-000000000002', 'essai6-lagune', null)
) v(id, inst, slug, label)
cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;
insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name) values
  ('00000000-0000-4000-8000-0000000006a1', 'a6000000-0000-4000-8000-000000000001', null, 'responsable', '', null);

create function pg_temp.qui(p_sub text) returns void language sql as $$
  select set_config('request.jwt.claims',
    case when p_sub is null then '' else json_build_object('sub', p_sub, 'role', 'authenticated')::text end, true);
$$;
create function pg_temp.c(p text) returns text language sql immutable as $$
  select '00000000-0000-4000-8000-0000000006' || case p when 'A' then 'd1' when 'R' then 'a1' end;
$$;
create function pg_temp.s(p int) returns uuid language sql immutable as $$ select ('b6000000-0000-4000-8000-0000000000' || p)::uuid $$;
create function pg_temp.p(p int) returns uuid language sql immutable as $$ select ('c6000000-0000-4000-8000-0000000000' || lpad(p::text, 2, '0'))::uuid $$;
create function pg_temp.base(p_campus uuid) returns jsonb language sql security definer as $$
  select prive.base_de_rubrique(c, 'equipements') from public.campuses c where c.id = p_campus;
$$;
create function pg_temp.version(p uuid) returns int language sql security definer as $$
  select row_version from prive.page_proposals where id = p;
$$;
create function pg_temp.statut(p uuid) returns text language sql security definer as $$
  select status::text from prive.page_proposals where id = p;
$$;
create function pg_temp.fait(p_campus uuid, p_cle text) returns uuid language sql security definer as $$
  select id from public.campus_facts where campus_id = p_campus and key = p_cle::public.equipment_key and key <> 'autre';
$$;
create function pg_temp.fiche(p_campus uuid) returns text language sql security definer as $$
  select coalesce(string_agg(concat_ws(':', key, custom_label, value, source, observed_on, note), ' | '
                             order by key::text collate "C", custom_label collate "C" nulls first), '')
  from public.campus_facts where campus_id = p_campus;
$$;
create function pg_temp.publie(p_campus uuid) returns text language sql as $$
  select coalesce(string_agg(concat_ws(':', f ->> 'key', f ->> 'label', f ->> 'value', f ->> 'source', f ->> 'observed_on',
                                       f ->> 'note'), ' | '
                             order by f ->> 'key' collate "C", f ->> 'label' collate "C" nulls first), '')
  from public.public_campuses pc cross join lateral jsonb_array_elements(pc.facts) f
  where pc.id = p_campus;
$$;
create function pg_temp.ecritures(p_campus uuid, p_proposition uuid) returns int language sql security definer as $$
  select count(*)::int from prive.campus_fact_history where campus_id = p_campus and proposal_id = p_proposition;
$$;
create function pg_temp.suite(p_campus uuid) returns void language sql as $$
  select set_config('ntanova.revision_equipements_' || replace(p_campus::text, '-', ''), '', true);
$$;
create function pg_temp.ch(p_cle text, p_etat text, p_note text default null) returns jsonb language sql immutable as $$
  select jsonb_build_object('key', p_cle, 'value', p_etat)
    || case when p_note is null then '{}'::jsonb else jsonb_build_object('note', p_note) end;
$$;
create function pg_temp.acceptee(p_id uuid, p_campus uuid, variadic p jsonb[]) returns text language plpgsql as $$
declare v text;
begin
  perform pg_temp.qui(pg_temp.c('R'));
  perform public.submit_page_proposal(p_id, p_campus, 'equipements', pg_temp.base(p_campus),
                                      jsonb_build_object('changes', to_jsonb(p)));
  perform pg_temp.suite(p_campus);
  perform pg_temp.qui(pg_temp.c('A'));
  select status::text into v from public.decide_page_proposal(p_id, pg_temp.version(p_id), 'accepter', null);
  perform pg_temp.suite(p_campus);
  return v;
end;
$$;
create function pg_temp.transferer(p_campus uuid) returns void language plpgsql as $$
begin
  perform pg_temp.qui(pg_temp.c('A'));
  perform public.attach_campus_to_institution(p_campus, 'a6000000-0000-4000-8000-000000000002');
  perform pg_temp.suite(p_campus);
end;
$$;

-- Ce que NTanova sait déjà (une seule transaction pour les quatre sites).
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_school_fact(s, null, 'cantine', null, 'absent', 'ecole', '2026-11-12', 'Les élèves apportent leur repas'),
       public.set_school_fact(s, null, 'eau', null, 'present', 'terrain', '2026-11-10', null)
from unnest(array[pg_temp.s(61), pg_temp.s(62), pg_temp.s(63), pg_temp.s(64)]) s;
reset role;
select pg_temp.suite(pg_temp.s(n)) from generate_series(61, 64) n;
-- Le jour de l'envoi, à Brazzaville : la date qu'une acceptation écrit.
select set_config('essai.jour', ((now() at time zone 'Africa/Brazzaville')::date)::text, true);

-- 1. L'école retire la cantine ; NTanova la remet puis la retire ; transfert -------------------------------------------

set local role authenticated;
select is(pg_temp.acceptee(pg_temp.p(1), pg_temp.s(61), pg_temp.ch('cantine', 'non_precise')), 'acceptee',
  'Rose retire la cantine de la fiche ; NTanova accepte');
select pg_temp.qui(pg_temp.c('A'));
select public.set_school_fact(pg_temp.s(61), null, 'cantine', null, 'present', 'terrain', '2026-12-02', null);
select pg_temp.suite(pg_temp.s(61));
select public.withdraw_school_fact(pg_temp.s(61), pg_temp.fait(pg_temp.s(61), 'cantine'));
select pg_temp.suite(pg_temp.s(61));
select pg_temp.transferer(pg_temp.s(61));
reset role;
select is(pg_temp.statut(pg_temp.p(1)), 'a_reverifier', 'Retrait : la correction repasse à revérifier');
select is(pg_temp.fiche(pg_temp.s(61)), 'eau:present:terrain:2026-11-10',
  'Retrait : la cantine retirée par NTanova reste absente du catalogue');
set local role anon;
select is(pg_temp.publie(pg_temp.s(61)), 'eau:present:terrain:2026-11-10', 'Retrait : et de la fiche publique');
reset role;
select is(pg_temp.ecritures(pg_temp.s(61), pg_temp.p(1)), 1, 'Retrait : aucun retour écrit au nom de la correction');

-- 2. NTanova réécrit la cantine à l'identique de la correction ; transfert ---------------------------------------------

set local role authenticated;
select is(pg_temp.acceptee(pg_temp.p(2), pg_temp.s(62), pg_temp.ch('cantine', 'present', 'Repas chauds')), 'acceptee',
  'Rose dit la cantine présente ; NTanova accepte');
select pg_temp.qui(pg_temp.c('A'));
select public.set_school_fact(pg_temp.s(62), pg_temp.fait(pg_temp.s(62), 'cantine'), 'cantine', null, 'present', 'ecole',
                              current_setting('essai.jour')::date, 'Repas chauds');
select pg_temp.suite(pg_temp.s(62));
reset role;
select is((select proposal_id from prive.revisions_equipements where campus_id = pg_temp.s(62) order by ordre desc limit 1), null,
  'Identique : la réécriture de NTanova tire une révision à son nom, même au contenu inchangé');
set local role authenticated;
select pg_temp.transferer(pg_temp.s(62));
reset role;
select is(pg_temp.statut(pg_temp.p(2)), 'a_reverifier', 'Identique : la correction repasse à revérifier');
select is(pg_temp.fiche(pg_temp.s(62)),
  format('cantine:present:ecole:%s:Repas chauds | eau:present:terrain:2026-11-10', current_setting('essai.jour')),
  'Identique : la cantine réécrite par NTanova reste, même identique à la correction');
set local role anon;
select is(pg_temp.publie(pg_temp.s(62)),
  format('cantine:present:ecole:%s:Repas chauds | eau:present:terrain:2026-11-10', current_setting('essai.jour')),
  'Identique : la fiche publique la sert');
reset role;

-- 3. Garde-fou : une ligne changée sans trace dans l'historique ---------------------------------------------------------

set local role authenticated;
select is(pg_temp.acceptee(pg_temp.p(3), pg_temp.s(63), pg_temp.ch('cantine', 'present', 'Repas chauds')), 'acceptee',
  'Rose dit la cantine présente ; NTanova accepte');
reset role;
update public.campus_facts set note = 'Repas du soir' where id = pg_temp.fait(pg_temp.s(63), 'cantine');
select pg_temp.suite(pg_temp.s(63));
set local role authenticated;
select pg_temp.transferer(pg_temp.s(63));
reset role;
select is(pg_temp.statut(pg_temp.p(3)), 'a_reverifier', 'Sans trace : la correction repasse à revérifier');
select is(pg_temp.fiche(pg_temp.s(63)),
  format('cantine:present:ecole:%s:Repas du soir | eau:present:terrain:2026-11-10', current_setting('essai.jour')),
  'Sans trace : la ligne changée hors de l''historique n''est pas touchée');

-- 4. L'historique dit qui a écrit : l'acceptation, puis son retour ------------------------------------------------------

set local role authenticated;
select is(pg_temp.acceptee(pg_temp.p(4), pg_temp.s(64), pg_temp.ch('cantine', 'present', 'Repas chauds'),
                           pg_temp.ch('bibliotheque', 'present')), 'acceptee', 'Rose corrige deux équipements ; NTanova accepte');
select pg_temp.transferer(pg_temp.s(64));
reset role;
select is(pg_temp.fiche(pg_temp.s(64)),
  'cantine:absent:ecole:2026-11-12:Les élèves apportent leur repas | eau:present:terrain:2026-11-10',
  'Retour : la cantine reprend sa valeur d''avant, la bibliothèque ajoutée disparaît');
select is((select string_agg(x, ',' order by x) from (
             select proposal_step || ':' || count(*) as x from prive.campus_fact_history
             where campus_id = pg_temp.s(64) and proposal_id = pg_temp.p(4) group by proposal_step) t),
  'acceptation:2,retour:2', 'Retour : deux écritures d''acceptation, puis deux de retour, au nom de la correction');

select * from finish();
rollback;
