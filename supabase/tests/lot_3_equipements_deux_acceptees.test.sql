-- Lot 3 SaaS (`20261206100000`), revue de la PR 274 (suite) : deux corrections acceptées et encore inédites sur le MÊME
-- équipement, la correction A écrit V1 sur V0, puis la correction B écrit V2 sur V1 ; ensuite, toutes deux repassent « à
-- revérifier ». Le catalogue (`campus_facts`) et la projection publique (`public_campuses.facts`, avec une nouvelle
-- `facts_revision`) reviennent à V0, quel que soit l'ordre de traitement : A puis B, B puis A (deux mises à jour séparées),
-- ou le vrai transfert du site (une seule instruction pour les deux). L'eau, changée par NTanova entre les deux corrections,
-- reste telle quelle ; une cantine réécrite par NTanova après B reste aussi. Établissements fictifs.
--
-- Tout le test est UNE transaction ; `pg_temp.suite(site)` efface le réglage local qui nomme la révision déjà tirée : c'est,
-- pour la base, le début d'une autre transaction.

begin;
create extension if not exists pgtap with schema extensions;
select plan(23);

-- Mise en place (propriétaire) ------------------------------------------------------------------------------------------

select public.register_account(v.id::uuid, v.nom) from (values
  ('00000000-0000-4000-8000-0000000007d1', 'Ada'), ('00000000-0000-4000-8000-0000000007a1', 'Rose')) v(id, nom);
insert into prive.admins (id) values ('00000000-0000-4000-8000-0000000007d1');

insert into public.institutions (id, name, kind) values
  ('a7000000-0000-4000-8000-000000000001', '[Exemple] École des Flamboyants', 'privee'),
  ('a7000000-0000-4000-8000-000000000002', '[Exemple] Collège du Fleuve', 'privee');
insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, 'publiee'
from (values
  ('b7000000-0000-4000-8000-000000000041', 'a7000000-0000-4000-8000-000000000001', 'essai7-a-puis-b', 'A puis B'),
  ('b7000000-0000-4000-8000-000000000042', 'a7000000-0000-4000-8000-000000000001', 'essai7-b-puis-a', 'B puis A'),
  ('b7000000-0000-4000-8000-000000000043', 'a7000000-0000-4000-8000-000000000001', 'essai7-transfert', 'Transfert'),
  ('b7000000-0000-4000-8000-000000000044', 'a7000000-0000-4000-8000-000000000001', 'essai7-reecrite', 'Réécrite'),
  ('b7000000-0000-4000-8000-000000000051', 'a7000000-0000-4000-8000-000000000002', 'essai7-fleuve', null)
) v(id, inst, slug, label)
cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;
insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name) values
  ('00000000-0000-4000-8000-0000000007a1', 'a7000000-0000-4000-8000-000000000001', null, 'responsable', '', null);

create function pg_temp.qui(p_sub text) returns void language sql as $$
  select set_config('request.jwt.claims',
    case when p_sub is null then '' else json_build_object('sub', p_sub, 'role', 'authenticated')::text end, true);
$$;
create function pg_temp.c(p text) returns text language sql immutable as $$
  select '00000000-0000-4000-8000-0000000007' || case p when 'A' then 'd1' when 'R' then 'a1' end;
$$;
create function pg_temp.s(p int) returns uuid language sql immutable as $$ select ('b7000000-0000-4000-8000-0000000000' || p)::uuid $$;
create function pg_temp.p(p int) returns uuid language sql immutable as $$ select ('c7000000-0000-4000-8000-0000000000' || lpad(p::text, 2, '0'))::uuid $$;
-- Lues avec les droits du propriétaire, appelées sous un compte.
create function pg_temp.base(p_campus uuid) returns jsonb language sql security definer as $$
  select prive.base_de_rubrique(c, 'equipements') from public.campuses c where c.id = p_campus;
$$;
create function pg_temp.version(p uuid) returns int language sql security definer as $$
  select row_version from prive.page_proposals where id = p;
$$;
create function pg_temp.statuts(a uuid, b uuid) returns text language sql security definer as $$
  select (select status::text from prive.page_proposals where id = a) || ':' || (select status::text from prive.page_proposals where id = b);
$$;
create function pg_temp.fait(p_campus uuid, p_cle text) returns uuid language sql security definer as $$
  select id from public.campus_facts where campus_id = p_campus and key = p_cle::public.equipment_key and key <> 'autre';
$$;
create function pg_temp.cantine(p_campus uuid) returns text language sql security definer as $$
  select note from public.campus_facts where id = pg_temp.fait(p_campus, 'cantine');
$$;
-- Le catalogue : ce que l'administration lit et que la prochaine saisie reprendra.
create function pg_temp.fiche(p_campus uuid) returns text language sql security definer as $$
  select coalesce(string_agg(concat_ws(':', key, custom_label, value, source, observed_on, note), ' | '
                             order by key::text collate "C", custom_label collate "C" nulls first), '')
  from public.campus_facts where campus_id = p_campus;
$$;
-- Ce qu'une construction lit dans la ligne du site : le contenu servi et la révision annoncée.
create function pg_temp.publie(p_campus uuid) returns text language sql as $$
  select coalesce(string_agg(concat_ws(':', f ->> 'key', f ->> 'label', f ->> 'value', f ->> 'source', f ->> 'observed_on',
                                       f ->> 'note'), ' | '
                             order by f ->> 'key' collate "C", f ->> 'label' collate "C" nulls first), '')
  from public.public_campuses pc cross join lateral jsonb_array_elements(pc.facts) f
  where pc.id = p_campus;
$$;
create function pg_temp.rev(p_campus uuid) returns text language sql as $$
  select facts_revision::text from public.public_campuses where id = p_campus;
$$;
create function pg_temp.suite(p_campus uuid) returns void language sql as $$
  select set_config('ntanova.revision_equipements_' || replace(p_campus::text, '-', ''), '', true);
$$;
create function pg_temp.ch(p_cle text, p_etat text, p_note text default null) returns jsonb language sql immutable as $$
  select jsonb_build_object('key', p_cle, 'value', p_etat)
    || case when p_note is null then '{}'::jsonb else jsonb_build_object('note', p_note) end;
$$;
-- Une correction de Rose, envoyée puis acceptée par Ada, chacune dans sa transaction.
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
-- A : la cantine V0 → V1, et une bibliothèque qu'elle seule ajoute ; NTanova change l'eau ; B : la cantine V1 → V2.
create function pg_temp.deux_acceptees(p_campus uuid, p_a uuid, p_b uuid) returns text language plpgsql as $$
declare v text;
begin
  v := pg_temp.acceptee(p_a, p_campus, pg_temp.ch('cantine', 'present', 'Repas chauds'), pg_temp.ch('bibliotheque', 'present'));
  perform pg_temp.qui(pg_temp.c('A'));
  perform public.set_school_fact(p_campus, pg_temp.fait(p_campus, 'eau'), 'eau', null, 'absent', 'ecole', '2026-12-01',
                                 'Puits à sec');
  perform pg_temp.suite(p_campus);
  return v || ',' || pg_temp.acceptee(p_b, p_campus, pg_temp.ch('cantine', 'present', 'Repas le midi'));
end;
$$;

-- V0, saisi par l'administration sur les quatre sites (une seule transaction).
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_school_fact(s, null, 'cantine', null, 'absent', 'ecole', '2026-11-12', 'Les élèves apportent leur repas'),
       public.set_school_fact(s, null, 'eau', null, 'present', 'terrain', '2026-11-10', null),
       public.set_school_fact(s, null, 'electricite', null, 'present', 'ecole', '2026-11-12', null)
from unnest(array[pg_temp.s(41), pg_temp.s(42), pg_temp.s(43), pg_temp.s(44)]) s;
reset role;
select pg_temp.suite(pg_temp.s(n)) from generate_series(41, 44) n;

-- Ce que chaque site doit retrouver : V0 pour la cantine, pas de bibliothèque, l'eau de NTanova intacte.
select set_config('essai.v0',
  'cantine:absent:ecole:2026-11-12:Les élèves apportent leur repas | eau:absent:ecole:2026-12-01:Puits à sec | electricite:present:ecole:2026-11-12',
  true);

set local role authenticated;
select is(pg_temp.deux_acceptees(pg_temp.s(41), pg_temp.p(1), pg_temp.p(2)), 'acceptee,acceptee', 'A puis B acceptées (site 1)');
select is(pg_temp.deux_acceptees(pg_temp.s(42), pg_temp.p(3), pg_temp.p(4)), 'acceptee,acceptee', 'A puis B acceptées (site 2)');
select is(pg_temp.deux_acceptees(pg_temp.s(43), pg_temp.p(5), pg_temp.p(6)), 'acceptee,acceptee', 'A puis B acceptées (site 3)');
select is(pg_temp.deux_acceptees(pg_temp.s(44), pg_temp.p(7), pg_temp.p(8)), 'acceptee,acceptee', 'A puis B acceptées (site 4)');
reset role;
select is(pg_temp.cantine(pg_temp.s(41)), 'Repas le midi', 'Le catalogue porte V2, écrite par B');

-- 1. A puis B, en deux mises à jour séparées (une restauration à la main, par exemple) -----------------------------------

select set_config('essai.rev', pg_temp.rev(pg_temp.s(41)), true);
update prive.page_proposals set status = 'a_reverifier', status_reason = 'restauration' where id = pg_temp.p(1);
select pg_temp.suite(pg_temp.s(41));
update prive.page_proposals set status = 'a_reverifier', status_reason = 'restauration' where id = pg_temp.p(2);
select pg_temp.suite(pg_temp.s(41));
select is(pg_temp.statuts(pg_temp.p(1), pg_temp.p(2)), 'a_reverifier:a_reverifier', 'A puis B : les deux sont à revérifier');
select is(pg_temp.fiche(pg_temp.s(41)), current_setting('essai.v0'),
  'A puis B : le catalogue revient à V0, sans la bibliothèque de A, avec l''eau de NTanova');
set local role anon;
select is(pg_temp.publie(pg_temp.s(41)), current_setting('essai.v0'), 'A puis B : la fiche publique sert V0');
select isnt(pg_temp.rev(pg_temp.s(41)), current_setting('essai.rev'), 'A puis B : avec une nouvelle révision');
reset role;

-- 2. B puis A, en deux mises à jour séparées ------------------------------------------------------------------------------

select set_config('essai.rev', pg_temp.rev(pg_temp.s(42)), true);
update prive.page_proposals set status = 'a_reverifier', status_reason = 'restauration' where id = pg_temp.p(4);
select pg_temp.suite(pg_temp.s(42));
update prive.page_proposals set status = 'a_reverifier', status_reason = 'restauration' where id = pg_temp.p(3);
select pg_temp.suite(pg_temp.s(42));
select is(pg_temp.statuts(pg_temp.p(3), pg_temp.p(4)), 'a_reverifier:a_reverifier', 'B puis A : les deux sont à revérifier');
select is(pg_temp.fiche(pg_temp.s(42)), current_setting('essai.v0'), 'B puis A : le catalogue revient à V0');
set local role anon;
select is(pg_temp.publie(pg_temp.s(42)), current_setting('essai.v0'), 'B puis A : la fiche publique sert V0');
select isnt(pg_temp.rev(pg_temp.s(42)), current_setting('essai.rev'), 'B puis A : avec une nouvelle révision');
reset role;

-- 3. Le vrai transfert : le site change d'établissement, les deux passent à revérifier dans une seule instruction ----------

select set_config('essai.rev', pg_temp.rev(pg_temp.s(43)), true);
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.attach_campus_to_institution(pg_temp.s(43), 'a7000000-0000-4000-8000-000000000002');
reset role;
select pg_temp.suite(pg_temp.s(43));
select is(pg_temp.statuts(pg_temp.p(5), pg_temp.p(6)), 'a_reverifier:a_reverifier', 'Transfert : les deux sont à revérifier');
select is(pg_temp.fiche(pg_temp.s(43)), current_setting('essai.v0'), 'Transfert : le catalogue revient à V0');
set local role anon;
select is(pg_temp.publie(pg_temp.s(43)), current_setting('essai.v0'), 'Transfert : la fiche publique sert V0');
select isnt(pg_temp.rev(pg_temp.s(43)), current_setting('essai.rev'), 'Transfert : avec une nouvelle révision');
reset role;
select is((select count(*)::int from prive.campus_fact_history h
           where h.campus_id = pg_temp.s(43) and h.proposal_id in (pg_temp.p(5), pg_temp.p(6))
             and coalesce(h.after_data, h.before_data) ->> 'key' = 'cantine'
             and h.after_data ->> 'note' = 'Les élèves apportent leur repas'), 1,
  'Transfert : la cantine revient à V0 en une seule écriture, gardée par l''historique');

-- 4. NTanova réécrit la cantine après B, puis le transfert ---------------------------------------------------------------

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_school_fact(pg_temp.s(44), pg_temp.fait(pg_temp.s(44), 'cantine'), 'cantine', null, 'absent', 'ecole',
                              '2026-12-03', 'Fermée pour travaux');
reset role;
select pg_temp.suite(pg_temp.s(44));
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.attach_campus_to_institution(pg_temp.s(44), 'a7000000-0000-4000-8000-000000000002');
reset role;
select pg_temp.suite(pg_temp.s(44));
select is(pg_temp.statuts(pg_temp.p(7), pg_temp.p(8)), 'a_reverifier:a_reverifier', 'Réécrite : les deux sont à revérifier');
select is(pg_temp.fiche(pg_temp.s(44)),
  'cantine:absent:ecole:2026-12-03:Fermée pour travaux | eau:absent:ecole:2026-12-01:Puits à sec | electricite:present:ecole:2026-11-12',
  'Réécrite : la cantine de NTanova reste ; seule la bibliothèque de A quitte le catalogue');
set local role anon;
select is(pg_temp.publie(pg_temp.s(44)), pg_temp.fiche(pg_temp.s(44)), 'Réécrite : la fiche publique sert la même chose');
reset role;

-- La projection et le catalogue de chaque site vont ensemble.
set local role anon;
select is(pg_temp.publie(pg_temp.s(41)) = current_setting('essai.v0') and pg_temp.publie(pg_temp.s(42)) = current_setting('essai.v0')
          and pg_temp.publie(pg_temp.s(43)) = current_setting('essai.v0'), true, 'Les trois ordres finissent au même endroit');
select is((select count(*)::int from public.public_campuses where id in (pg_temp.s(41), pg_temp.s(42), pg_temp.s(43), pg_temp.s(44))
           and facts_revision is null), 0, 'Aucun site avec des équipements sans révision');
reset role;

select * from finish();
rollback;
