-- Lot 2 SaaS, suite de la revue de la PR 274 : ce que le catalogue garde des HORAIRES quand une correction acceptée et
-- encore inédite repasse « à revérifier » (transfert du site, fusion, restauration), puis est refusée ou relue, et ce que
-- sert ensuite la projection publique. Même règle de provenance que les équipements (`20261206100000`) : le retour se
-- décide sur l'historique des écritures, pas sur les valeurs. On saute les acceptations qui ne sont plus validées et les
-- retours déjà faits ; on s'arrête à toute autre écriture ; le site reprend les horaires d'avant la plus ancienne
-- acceptation sautée, dans n'importe quel ordre. Une écriture de NTanova reste, même identique à ce qu'avait écrit la
-- correction ; une écriture qui échappe à l'historique aussi (garde-fou) ; les langues ne bougent jamais.
-- Établissements fictifs.
--
-- La règle éprouvée : le catalogue (`campuses`, ce que l'administration lit et que la saisie suivante reprend) et la
-- projection publique (`public_campuses.shifts` et `shifts_revision`) disent toujours la même chose ; une correction à
-- revérifier n'est jamais servie, ni directement, ni par la saisie qui suit.

begin;
create extension if not exists pgtap with schema extensions;
select plan(68);

-- Mise en place (propriétaire) ------------------------------------------------------------------------------------------

select public.register_account(v.id::uuid, v.nom) from (values
  ('00000000-0000-4000-8000-000000000bd1', 'Ada'), ('00000000-0000-4000-8000-000000000ba1', 'Rose'),
  ('00000000-0000-4000-8000-000000000ba2', 'Paul')) v(id, nom);
insert into prive.admins (id) values ('00000000-0000-4000-8000-000000000bd1');

insert into public.institutions (id, name, kind) values
  ('ab000000-0000-4000-8000-000000000001', '[Exemple] École des Baobabs', 'privee'),
  ('ab000000-0000-4000-8000-000000000002', '[Exemple] Collège de la Corniche', 'privee');
insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
select v.id::uuid, v.inst::uuid, v.slug, d.id, 'admin', v.label, 'publiee'
from (values
  ('bb000000-0000-4000-8000-000000000011', 'ab000000-0000-4000-8000-000000000001', 'essai11-transfert', 'Transfert'),
  ('bb000000-0000-4000-8000-000000000012', 'ab000000-0000-4000-8000-000000000001', 'essai11-refus', 'Refus'),
  ('bb000000-0000-4000-8000-000000000013', 'ab000000-0000-4000-8000-000000000001', 'essai11-restauration', 'Restauration'),
  ('bb000000-0000-4000-8000-000000000041', 'ab000000-0000-4000-8000-000000000001', 'essai11-a-puis-b', 'A puis B'),
  ('bb000000-0000-4000-8000-000000000042', 'ab000000-0000-4000-8000-000000000001', 'essai11-b-puis-a', 'B puis A'),
  ('bb000000-0000-4000-8000-000000000043', 'ab000000-0000-4000-8000-000000000001', 'essai11-deux-transfert', 'Deux, transfert'),
  ('bb000000-0000-4000-8000-000000000044', 'ab000000-0000-4000-8000-000000000001', 'essai11-changee', 'Changée'),
  ('bb000000-0000-4000-8000-000000000045', 'ab000000-0000-4000-8000-000000000001', 'essai11-redite', 'Redite'),
  ('bb000000-0000-4000-8000-000000000046', 'ab000000-0000-4000-8000-000000000001', 'essai11-doublon', 'Doublon'),
  ('bb000000-0000-4000-8000-000000000047', 'ab000000-0000-4000-8000-000000000001', 'essai11-garde', 'Gardé'),
  ('bb000000-0000-4000-8000-000000000048', 'ab000000-0000-4000-8000-000000000001', 'essai11-remis-retire', 'Remis puis retiré'),
  ('bb000000-0000-4000-8000-000000000049', 'ab000000-0000-4000-8000-000000000001', 'essai11-remis-efface', 'Remis puis effacé'),
  ('bb000000-0000-4000-8000-000000000050', 'ab000000-0000-4000-8000-000000000001', 'essai11-identique', 'Réécrit à l''identique'),
  ('bb000000-0000-4000-8000-000000000052', 'ab000000-0000-4000-8000-000000000001', 'essai11-hors-historique', 'Hors historique'),
  ('bb000000-0000-4000-8000-000000000051', 'ab000000-0000-4000-8000-000000000002', 'essai11-corniche', null)
) v(id, inst, slug, label)
cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;
insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name) values
  ('00000000-0000-4000-8000-000000000ba1', 'ab000000-0000-4000-8000-000000000001', null, 'responsable', '', null),
  ('00000000-0000-4000-8000-000000000ba2', 'ab000000-0000-4000-8000-000000000002', null, 'responsable', '', null);

create function pg_temp.qui(p_sub text) returns void language sql as $$
  select set_config('request.jwt.claims',
    case when p_sub is null then '' else json_build_object('sub', p_sub, 'role', 'authenticated')::text end, true);
$$;
create function pg_temp.c(p text) returns text language sql immutable as $$
  select '00000000-0000-4000-8000-000000000b' || case p when 'A' then 'd1' when 'R' then 'a1' when 'P' then 'a2' end;
$$;
create function pg_temp.e(p int) returns uuid language sql immutable as $$ select ('ab000000-0000-4000-8000-00000000000' || p)::uuid $$;
create function pg_temp.s(p int) returns uuid language sql immutable as $$ select ('bb000000-0000-4000-8000-0000000000' || p)::uuid $$;
create function pg_temp.p(p int) returns uuid language sql immutable as $$ select ('cb000000-0000-4000-8000-0000000000' || lpad(p::text, 2, '0'))::uuid $$;
-- Lues avec les droits du propriétaire, appelées sous un compte.
create function pg_temp.base(p_campus uuid) returns jsonb language sql security definer as $$
  select prive.base_de_rubrique(c, 'horaires') from public.campuses c where c.id = p_campus;
$$;
create function pg_temp.version(p uuid) returns int language sql security definer as $$
  select row_version from prive.page_proposals where id = p;
$$;
create function pg_temp.statuts(variadic p uuid[]) returns text language sql security definer as $$
  select string_agg(x.status::text, ':' order by u.n) from unnest(p) with ordinality u(id, n)
  join prive.page_proposals x on x.id = u.id;
$$;
create function pg_temp.jour(p uuid) returns date language sql security definer as $$
  select (submitted_at at time zone 'Africa/Brazzaville')::date from prive.page_proposals where id = p;
$$;
-- Les horaires du catalogue, tels que l'écran de l'administration les relit avant d'enregistrer le profil.
create function pg_temp.horaires(p_campus uuid) returns public.study_shift[] language sql security definer as $$
  select shifts from public.campuses where id = p_campus;
$$;
create function pg_temp.langues(p_campus uuid) returns public.teaching_language[] language sql security definer as $$
  select teaching_languages from public.campuses where id = p_campus;
$$;
-- Le catalogue : les horaires, leur provenance, puis les langues et la leur (que rien ici ne doit toucher).
create function pg_temp.fiche(p_campus uuid) returns text language sql security definer as $$
  select concat_ws(' | ', c.shifts::text, c.shifts_source, c.shifts_declared_on, c.teaching_languages::text,
                   c.languages_source, c.languages_declared_on)
  from public.campuses c where c.id = p_campus;
$$;
-- Ce qu'une construction lit dans la ligne du site : les horaires servis.
create function pg_temp.publie(p_campus uuid) returns text language sql as $$
  select shifts::text from public.public_campuses where id = p_campus;
$$;
-- Le catalogue et la projection vont ensemble : mêmes horaires (dans l'ordre de la projection), même révision.
create function pg_temp.ensemble(p_campus uuid) returns boolean language sql security definer as $$
  select (select (select coalesce(array_agg(s order by s), '{}') from unnest(c.shifts::text[]) s)::text from public.campuses c where c.id = p_campus)
           = (select (select coalesce(array_agg(s order by s), '{}') from unnest(pc.shifts) s)::text from public.public_campuses pc where pc.id = p_campus)
     and (select shifts_revision from public.campuses where id = p_campus)
           = (select shifts_revision from public.public_campuses where id = p_campus);
$$;
create function pg_temp.rev(p_campus uuid) returns uuid language sql as $$
  select shifts_revision from public.public_campuses where id = p_campus;
$$;
create function pg_temp.h(variadic p text[]) returns jsonb language sql immutable as $$ select jsonb_build_object('shifts', to_jsonb(p)) $$;
create function pg_temp.envoyer(p_id uuid, p_campus uuid, variadic p text[]) returns text language sql as $$
  select status::text from public.submit_page_proposal(p_id, p_campus, 'horaires', pg_temp.base(p_campus), pg_temp.h(variadic p));
$$;
create function pg_temp.decider(p_id uuid, p_decision text, p_message text default null) returns text language sql as $$
  select status::text || ':' || replayed from public.decide_page_proposal(p_id, pg_temp.version(p_id), p_decision, p_message);
$$;
-- Une correction de Rose (responsable des Baobabs), envoyée puis acceptée par Ada.
create function pg_temp.acceptee(p_id uuid, p_campus uuid, variadic p text[]) returns text language plpgsql as $$
declare v text;
begin
  perform pg_temp.qui(pg_temp.c('R'));
  perform pg_temp.envoyer(p_id, p_campus, variadic p);
  perform pg_temp.qui(pg_temp.c('A'));
  select pg_temp.decider(p_id, 'accepter') into v;
  return v;
end;
$$;
-- A : le matin devient la journée ; B, sur la page relue : la journée et le soir.
create function pg_temp.deux_acceptees(p_campus uuid, p_a uuid, p_b uuid) returns text language plpgsql as $$
begin
  return pg_temp.acceptee(p_a, p_campus, 'journee') || ',' || pg_temp.acceptee(p_b, p_campus, 'journee', 'soir');
end;
$$;

-- V0, saisi par l'administration : le matin, en français, dit le 18/11 (une seule transaction pour tous les sites).
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(s, '{matin}', '{francais}', '2026-11-18', 'administration')
from unnest(array[pg_temp.s(11), pg_temp.s(12), pg_temp.s(13), pg_temp.s(41), pg_temp.s(42), pg_temp.s(43), pg_temp.s(44),
                  pg_temp.s(45), pg_temp.s(46), pg_temp.s(47), pg_temp.s(49), pg_temp.s(50), pg_temp.s(52)]) s;
reset role;
select set_config('essai.v0', '{matin} | administration | 2026-11-18 | {francais} | administration | 2026-11-18', true);

-- 1. Acceptée, puis transférée ; NTanova change ensuite les langues, puis ajoute le soir ---------------------------------------

set local role authenticated;
select is(pg_temp.acceptee(pg_temp.p(1), pg_temp.s(11), 'journee'), 'acceptee:false', 'Rose dit la journée ; NTanova accepte');
select set_config('essai.rev1', pg_temp.rev(pg_temp.s(11))::text, true);
select pg_temp.qui(pg_temp.c('A'));
select public.attach_campus_to_institution(pg_temp.s(11), pg_temp.e(2));
reset role;
select is(pg_temp.statuts(pg_temp.p(1)), 'a_reverifier', 'Le site change d''établissement : l''acceptée repasse à revérifier');
select is(pg_temp.fiche(pg_temp.s(11)), current_setting('essai.v0'),
  'Le catalogue reprend les horaires d''avant la correction, avec leur provenance ; les langues ne bougent pas');
set local role anon;
select is(pg_temp.publie(pg_temp.s(11)), '{matin}', 'La fiche publique sert le matin');
select isnt(pg_temp.rev(pg_temp.s(11)), current_setting('essai.rev1')::uuid, 'Avec une révision qui n''est pas celle de la correction');
reset role;
select ok(pg_temp.ensemble(pg_temp.s(11)), 'Le catalogue et la projection vont ensemble');
-- L'écran de l'administration relit le catalogue et renvoie ses horaires avec les nouvelles langues.
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(pg_temp.s(11), pg_temp.horaires(pg_temp.s(11)), '{anglais,francais}', '2026-12-01', 'administration');
reset role;
set local role anon;
select is(pg_temp.publie(pg_temp.s(11)), '{matin}', 'Changer les langues ne publie pas la journée à revérifier');
reset role;
select ok(pg_temp.ensemble(pg_temp.s(11)), 'Et l''administration lit les mêmes horaires que la fiche');
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(pg_temp.s(11), pg_temp.horaires(pg_temp.s(11)) || '{soir}'::public.study_shift[],
                                 pg_temp.langues(pg_temp.s(11)), '2026-12-02', 'administration');
reset role;
set local role anon;
select is(pg_temp.publie(pg_temp.s(11)), '{matin,soir}',
  'Ajouter le soir à ce que lit l''administration publie le matin et le soir, jamais la journée à revérifier');
reset role;
select ok(pg_temp.ensemble(pg_temp.s(11)), 'Le catalogue dit la même chose');
select is((select string_agg((h.after_data -> 'shifts')::text || ':' || h.recorded_by, ' | ' order by h.id)
           from prive.school_profile_history h
           where h.after_data ->> 'proposition' = pg_temp.p(1)::text or h.after_data -> 'retour_de' ? pg_temp.p(1)::text),
  '["journee"]:' || pg_temp.c('A') || ' | ["matin"]:' || pg_temp.c('A'),
  'L''historique garde l''acceptation, puis un seul retour qui la nomme, au compte du transfert');

-- 2. Acceptée, transférée puis refusée ; l'école du nouvel établissement relit la page --------------------------------------

set local role authenticated;
select is(pg_temp.acceptee(pg_temp.p(2), pg_temp.s(12), 'apres_midi'), 'acceptee:false', 'Rose dit l''après-midi ; NTanova accepte');
select pg_temp.qui(pg_temp.c('A'));
select public.attach_campus_to_institution(pg_temp.s(12), pg_temp.e(2));
select is(pg_temp.decider(pg_temp.p(2), 'refuser', 'Le site a changé d''établissement.'), 'refusee:false', 'NTanova la refuse');
reset role;
select is(pg_temp.fiche(pg_temp.s(12)), current_setting('essai.v0'), 'Refusée : le catalogue garde les horaires d''avant elle');
set local role authenticated;
select pg_temp.qui(pg_temp.c('P'));
select is(pg_temp.base(pg_temp.s(12)) -> 'shifts', '["matin"]'::jsonb,
  'Paul, responsable de la Corniche, lit le matin : ce que sert la fiche, pas l''après-midi refusé');
select is(pg_temp.envoyer(pg_temp.p(3), pg_temp.s(12), 'matin', 'soir'), 'envoyee', 'Il propose le matin et le soir depuis cette page');
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.decider(pg_temp.p(3), 'accepter'), 'acceptee:false', 'NTanova accepte');
reset role;
set local role anon;
select is(pg_temp.publie(pg_temp.s(12)), '{matin,soir}', 'La fiche publie ce que Paul a proposé');
reset role;
select ok(pg_temp.ensemble(pg_temp.s(12)), 'Le catalogue dit la même chose');

-- 3. Acceptée, à revérifier après une restauration, refusée ; NTanova change les langues --------------------------------------

set local role authenticated;
select is(pg_temp.acceptee(pg_temp.p(4), pg_temp.s(13), 'soir'), 'acceptee:false', 'Rose dit le soir ; NTanova accepte');
reset role;
-- Ce que fait `outils/restauration/fermer-apres-restauration.sql`, sans compte connecté.
update prive.page_proposals set status = 'a_reverifier', status_reason = 'restauration' where id = pg_temp.p(4);
select is(pg_temp.fiche(pg_temp.s(13)), current_setting('essai.v0'), 'Après la restauration, le catalogue reprend le matin');
select is((select string_agg((h.after_data -> 'shifts')::text || ':' || h.recorded_by, ' | ' order by h.id)
           from prive.school_profile_history h
           where h.after_data ->> 'proposition' = pg_temp.p(4)::text or h.after_data -> 'retour_de' ? pg_temp.p(4)::text),
  '["soir"]:' || pg_temp.c('A') || ' | ["matin"]:' || pg_temp.c('A'),
  'Sans compte connecté, le retour est noté au nom de qui avait accepté');
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.decider(pg_temp.p(4), 'refuser', 'Horaires à confirmer avec la direction.'), 'refusee:false', 'NTanova la refuse');
select public.set_campus_profile(pg_temp.s(13), pg_temp.horaires(pg_temp.s(13)), '{francais,lingala}', '2026-12-01', 'administration');
reset role;
set local role anon;
select is(pg_temp.publie(pg_temp.s(13)), '{matin}', 'Une saisie des langues ne publie pas le soir refusé');
reset role;
select ok(pg_temp.ensemble(pg_temp.s(13)), 'Le catalogue et la projection vont ensemble');

-- 4. Deux corrections acceptées et inédites (V0 → V1 → V2), à revérifier dans les deux ordres, puis par le vrai transfert -------

set local role authenticated;
select is(pg_temp.deux_acceptees(pg_temp.s(41), pg_temp.p(11), pg_temp.p(12)), 'acceptee:false,acceptee:false', 'A puis B acceptées (site 1)');
select is(pg_temp.deux_acceptees(pg_temp.s(42), pg_temp.p(13), pg_temp.p(14)), 'acceptee:false,acceptee:false', 'A puis B acceptées (site 2)');
select is(pg_temp.deux_acceptees(pg_temp.s(43), pg_temp.p(15), pg_temp.p(16)), 'acceptee:false,acceptee:false', 'A puis B acceptées (site 3)');
reset role;
select is(pg_temp.horaires(pg_temp.s(41))::text, '{journee,soir}', 'Le catalogue porte V2, écrite par B');

update prive.page_proposals set status = 'a_reverifier', status_reason = 'restauration' where id = pg_temp.p(11);
update prive.page_proposals set status = 'a_reverifier', status_reason = 'restauration' where id = pg_temp.p(12);
select is(pg_temp.statuts(pg_temp.p(11), pg_temp.p(12)), 'a_reverifier:a_reverifier', 'A puis B : les deux sont à revérifier');
select is(pg_temp.fiche(pg_temp.s(41)), current_setting('essai.v0'), 'A puis B : le catalogue revient à V0');
set local role anon;
select is(pg_temp.publie(pg_temp.s(41)), '{matin}', 'A puis B : la fiche publique sert V0');
reset role;
select ok(pg_temp.ensemble(pg_temp.s(41)), 'A puis B : le catalogue et la projection vont ensemble');

update prive.page_proposals set status = 'a_reverifier', status_reason = 'restauration' where id = pg_temp.p(14);
update prive.page_proposals set status = 'a_reverifier', status_reason = 'restauration' where id = pg_temp.p(13);
select is(pg_temp.fiche(pg_temp.s(42)), current_setting('essai.v0'), 'B puis A : le catalogue revient à V0');
set local role anon;
select is(pg_temp.publie(pg_temp.s(42)), '{matin}', 'B puis A : la fiche publique sert V0');
reset role;
select ok(pg_temp.ensemble(pg_temp.s(42)), 'B puis A : le catalogue et la projection vont ensemble');

set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.attach_campus_to_institution(pg_temp.s(43), pg_temp.e(2));
reset role;
select is(pg_temp.statuts(pg_temp.p(15), pg_temp.p(16)), 'a_reverifier:a_reverifier', 'Transfert : les deux en une seule instruction');
select is(pg_temp.fiche(pg_temp.s(43)), current_setting('essai.v0'), 'Transfert : le catalogue revient à V0');
set local role anon;
select is(pg_temp.publie(pg_temp.s(43)), '{matin}', 'Transfert : la fiche publique sert V0');
reset role;
select ok(pg_temp.ensemble(pg_temp.s(43)), 'Transfert : le catalogue et la projection vont ensemble');
select is((select jsonb_agg(h.after_data -> 'retour_de') from prive.school_profile_history h
           where h.campus_id = pg_temp.s(43) and h.after_data ? 'retour_de'),
  jsonb_build_array(jsonb_build_array(pg_temp.p(15), pg_temp.p(16))),
  'Transfert : une seule écriture rend V0 ; l''historique la marque comme un retour qui défait A puis B');

-- 5. Des horaires changés ou redits par NTanova après B restent -----------------------------------------------------------

set local role authenticated;
select is(pg_temp.deux_acceptees(pg_temp.s(44), pg_temp.p(17), pg_temp.p(18)), 'acceptee:false,acceptee:false', 'A puis B acceptées (site 4)');
select is(pg_temp.deux_acceptees(pg_temp.s(45), pg_temp.p(19), pg_temp.p(20)), 'acceptee:false,acceptee:false', 'A puis B acceptées (site 5)');
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(pg_temp.s(44), '{apres_midi}', '{francais}', '2026-12-03', 'administration');
-- Même liste, même langues : l'administration redit le profil, il prend sa provenance et sa date.
select public.set_campus_profile(pg_temp.s(45), '{journee,soir}', '{francais}', '2026-12-03', 'administration');
select public.attach_campus_to_institution(pg_temp.s(44), pg_temp.e(2));
select public.attach_campus_to_institution(pg_temp.s(45), pg_temp.e(2));
reset role;
select is(pg_temp.statuts(pg_temp.p(17), pg_temp.p(18), pg_temp.p(19), pg_temp.p(20)), 'a_reverifier:a_reverifier:a_reverifier:a_reverifier',
  'Les quatre sont à revérifier');
select is(pg_temp.fiche(pg_temp.s(44)), '{apres_midi} | administration | 2026-12-03 | {francais} | administration | 2026-11-18',
  'Changés par NTanova : ses horaires restent');
select is(pg_temp.fiche(pg_temp.s(45)), '{journee,soir} | administration | 2026-12-03 | {francais} | administration | 2026-12-03',
  'Redits par NTanova : ses horaires restent, avec sa provenance');
set local role anon;
select is(pg_temp.publie(pg_temp.s(44)) || ' ' || pg_temp.publie(pg_temp.s(45)), '{apres_midi} {journee,soir}',
  'La fiche publique sert ce que NTanova a dit');
reset role;
select ok(pg_temp.ensemble(pg_temp.s(44)) and pg_temp.ensemble(pg_temp.s(45)), 'Le catalogue et la projection vont ensemble');

-- 6. La fusion d'un doublon, et une nouvelle relecture après le retour --------------------------------------------------------

set local role authenticated;
select is(pg_temp.acceptee(pg_temp.p(21), pg_temp.s(46), 'journee'), 'acceptee:false', 'Une correction acceptée sur le doublon');
select pg_temp.qui(pg_temp.c('A'));
select public.merge_campuses(pg_temp.s(46), pg_temp.s(47));
reset role;
select is(pg_temp.statuts(pg_temp.p(21)) || ' ' || pg_temp.fiche(pg_temp.s(46)), 'a_reverifier ' || current_setting('essai.v0'),
  'Fusionné : la correction est à revérifier et le doublon reprend ses horaires d''avant elle');

set local role authenticated;
select is(pg_temp.acceptee(pg_temp.p(22), pg_temp.s(47), 'soir'), 'acceptee:false', 'Rose dit le soir au site gardé ; NTanova accepte');
reset role;
update prive.page_proposals set status = 'a_reverifier', status_reason = 'restauration' where id = pg_temp.p(22);
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select is(pg_temp.decider(pg_temp.p(22), 'accepter'), 'acceptee:false', 'Relue, elle est acceptée de nouveau');
reset role;
select is(pg_temp.fiche(pg_temp.s(47)),
  '{soir} | ecole | ' || pg_temp.jour(pg_temp.p(22)) || ' | {francais} | administration | 2026-11-18',
  'Elle réécrit ses horaires, dits par l''école le jour de l''envoi');
select ok(pg_temp.ensemble(pg_temp.s(47)), 'Et la projection peut les servir');
-- Le site gardé change ensuite d'établissement : on saute la nouvelle acceptation, le retour déjà fait, la première.
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.attach_campus_to_institution(pg_temp.s(47), pg_temp.e(2));
reset role;
select is(pg_temp.statuts(pg_temp.p(22)) || ' ' || pg_temp.fiche(pg_temp.s(47)), 'a_reverifier ' || current_setting('essai.v0'),
  'Transféré après la nouvelle relecture : le retour déjà fait est sauté, le catalogue revient à V0');
select ok(pg_temp.ensemble(pg_temp.s(47)), 'Le catalogue et la projection vont ensemble');

-- 7. La provenance se lit dans l'historique des écritures, pas dans les valeurs ------------------------------------------------

-- Rose retire le soir. NTanova le remet, puis le retire à son tour : la direction le lui a confirmé, ce jour-là.
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(pg_temp.s(48), '{matin,soir}', '{francais}', '2026-11-18', 'administration');
select is(pg_temp.acceptee(pg_temp.p(23), pg_temp.s(48), 'matin'), 'acceptee:false', 'Rose retire le soir ; NTanova accepte');
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(pg_temp.s(48), '{matin,soir}', '{francais}', '2026-12-03', 'administration');
select public.set_campus_profile(pg_temp.s(48), '{matin}', '{francais}', pg_temp.jour(pg_temp.p(23)), 'ecole');
-- Rose change le matin en journée. NTanova remet le matin, puis efface les horaires.
select is(pg_temp.acceptee(pg_temp.p(24), pg_temp.s(49), 'journee'), 'acceptee:false', 'Rose dit la journée ; NTanova accepte');
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(pg_temp.s(49), '{matin}', '{francais}', '2026-12-03', 'administration');
select public.set_campus_profile(pg_temp.s(49), '{}', '{francais}', '2026-12-03', 'administration');
-- Rose dit la journée. NTanova réécrit la même chose, dite par l'école le jour de l'envoi, avec les mêmes langues.
select is(pg_temp.acceptee(pg_temp.p(25), pg_temp.s(50), 'journee'), 'acceptee:false', 'Rose dit la journée ; NTanova accepte');
select pg_temp.qui(pg_temp.c('A'));
select public.set_campus_profile(pg_temp.s(50), '{journee}', '{francais}', pg_temp.jour(pg_temp.p(25)), 'ecole');
-- Rose dit la journée. Une écriture échappe ensuite à l'historique (une reprise en SQL, par exemple).
select is(pg_temp.acceptee(pg_temp.p(26), pg_temp.s(52), 'journee'), 'acceptee:false', 'Rose dit la journée ; NTanova accepte');
reset role;
update public.campuses set shifts = '{soir}', shifts_source = 'administration', shifts_declared_on = '2026-12-01'
where id = pg_temp.s(52);
-- Les quatre sites changent d'établissement en une seule instruction.
set local role authenticated;
select pg_temp.qui(pg_temp.c('A'));
select public.attach_campus_to_institution(s, pg_temp.e(2))
from unnest(array[pg_temp.s(48), pg_temp.s(49), pg_temp.s(50), pg_temp.s(52)]) s;
reset role;
select is(pg_temp.statuts(pg_temp.p(23), pg_temp.p(24), pg_temp.p(25), pg_temp.p(26)),
  'a_reverifier:a_reverifier:a_reverifier:a_reverifier', 'Les quatre corrections sont à revérifier');

select is(pg_temp.fiche(pg_temp.s(48)),
  '{matin} | ecole | ' || pg_temp.jour(pg_temp.p(23)) || ' | {francais} | administration | 2026-11-18',
  'Remis puis retiré par NTanova : le matin seul reste, même si la correction avait écrit la même chose le même jour');
select is(pg_temp.fiche(pg_temp.s(49)), '{} | {francais} | administration | 2026-11-18',
  'Remis puis effacé par NTanova : le site reste sans horaires');
select is(pg_temp.fiche(pg_temp.s(50)),
  '{journee} | ecole | ' || pg_temp.jour(pg_temp.p(25)) || ' | {francais} | ecole | ' || pg_temp.jour(pg_temp.p(25)),
  'Réécrit à l''identique par NTanova : c''est son écriture, elle reste');
select is(pg_temp.fiche(pg_temp.s(52)), '{soir} | administration | 2026-12-01 | {francais} | administration | 2026-11-18',
  'Garde-fou : une écriture que l''historique ne connaît pas n''est pas défaite');
set local role anon;
select is(pg_temp.publie(pg_temp.s(48)) || ' ' || pg_temp.publie(pg_temp.s(49)) || ' ' || pg_temp.publie(pg_temp.s(50))
          || ' ' || pg_temp.publie(pg_temp.s(52)),
  '{matin} {} {journee} {soir}', 'La fiche publique sert ce que dit le catalogue');
reset role;
select ok(pg_temp.ensemble(pg_temp.s(48)) and pg_temp.ensemble(pg_temp.s(49)) and pg_temp.ensemble(pg_temp.s(50))
          and pg_temp.ensemble(pg_temp.s(52)), 'Le catalogue et la projection vont ensemble, sur les quatre sites');
select is((select count(*)::int from prive.school_profile_history h
           where h.campus_id in (pg_temp.s(48), pg_temp.s(49), pg_temp.s(50), pg_temp.s(52)) and h.after_data ? 'retour_de'), 0,
  'Aucun retour n''est écrit sur ces quatre sites');

select * from finish();
rollback;
