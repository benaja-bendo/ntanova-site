-- Lot éditeur 2 (`20261211100000_editeur_enseignement_places.sql`) :
-- Enseignement (cycles avec garde de dépendances, programme, langues, séries lycée/tech) +
-- Places & Effectifs (opt-in public false par défaut, expiration 30 jours, ajout/modif/retrait, constats).
begin;
create extension if not exists pgtap with schema extensions;
select plan(21);

create function pg_temp.qui(p_id uuid) returns void language plpgsql as $$
begin
  perform set_config('request.jwt.claims', json_build_object('sub', p_id::text, 'role', 'authenticated')::text, true);
end;
$$;

create function pg_temp.base(p_campus uuid, p_rubric text) returns jsonb language sql security definer as $$
  select prive.base_de_rubrique(c, p_rubric) from public.campuses c where c.id = p_campus;
$$;

select public.register_account(v.id::uuid, v.nom) from (values
  ('e2000000-0000-4000-8000-0000000000a1', 'Admin Ed2'),
  ('e2000000-0000-4000-8000-0000000000b1', 'Rose Ed2')
) v(id, nom);
insert into prive.admins (id) values ('e2000000-0000-4000-8000-0000000000a1');

insert into public.institutions (id, name, kind) values
  ('e2100000-0000-4000-8000-000000000001', '[Lycée Ed2]', 'privee');
insert into public.campuses (id, institution_id, label, slug, division_id, origin, publication, verification_state, verified_on)
select 'e2200000-0000-4000-8000-000000000001', 'e2100000-0000-4000-8000-000000000001', 'Centre', 'lycee-ed2-centre',
       d.id, 'admin', 'publiee', 'verifiee', current_date
from (select id from public.geo_divisions where level = 3 limit 1) d;

insert into public.campus_cycles (campus_id, cycle) values
  ('e2200000-0000-4000-8000-000000000001', 'college'),
  ('e2200000-0000-4000-8000-000000000001', 'lycee');

-- Frais attaché au collège (empêchera de retirer `college`)
insert into public.campus_fees (campus_id, cycle, minimum, maximum, period, declared_on) values
  ('e2200000-0000-4000-8000-000000000001', 'college', 15000, 15000, 'mois', current_date);

-- Donnée historique d'effectif (doit rester masquée tant que show_class_sizes_public = false)
insert into public.campus_class_sizes (campus_id, cycle, level_label, band, said_on) values
  ('e2200000-0000-4000-8000-000000000001', 'college', '6e', '35_a_49', current_date);

insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name) values
  ('e2000000-0000-4000-8000-0000000000b1', 'e2100000-0000-4000-8000-000000000001', null, 'responsable', '', null);

-- 1. Opt-in par défaut = false (préserve les données historiques admin) ---------------------------------------------------

set local role anon;
select is((select show_openings_public::text || '|' || show_class_sizes_public::text from public.public_campuses where id = 'e2200000-0000-4000-8000-000000000001'),
  'false|false', 'Affichage public des places et effectifs désactivé par défaut');
select is((select count(*)::int from public.public_campus_class_sizes where campus_id = 'e2200000-0000-4000-8000-000000000001'),
  0, 'Donnée historique d''effectif masquée tant que l''école n''active pas l''opt-in');
reset role;

-- 2. Lecture de l'état éditeur + proposition enseignement (cycles, programme, langues, séries) ----------------------------

set local role authenticated;
select pg_temp.qui('e2000000-0000-4000-8000-0000000000b1');
select is(jsonb_array_length(public.my_campus_editor_state('e2200000-0000-4000-8000-000000000001') #> '{enseignement,cycles}'),
  2, 'Rose lit les cycles actuels dans l''état éditeur');

-- Ajouter `technique`, programme, langues et 2 séries (Série C et Série F2)
select is((select status::text from public.submit_page_proposal(
    'e2500000-0000-4000-8000-000000000001',
    'e2200000-0000-4000-8000-000000000001',
    'enseignement',
    pg_temp.base('e2200000-0000-4000-8000-000000000001', 'enseignement'),
    '{"cycles":["college","lycee","technique"],"curriculum_note":"Programme congolais renforcé en sciences","teaching_languages":["francais","anglais"],"series":[{"cycle":"lycee","title":"Série C","bac_track":"c","diploma":"bac","rhythms":["jour"]},{"cycle":"technique","title":"Série F2 Électronique","bac_track":"f2","diploma":"bac","rhythms":["jour","soir"]}]}'::jsonb
  )), 'envoyee', 'Rose propose cycles, programme, langues et séries');

select pg_temp.qui('e2000000-0000-4000-8000-0000000000a1');
select is((select status::text from public.decide_page_proposal('e2500000-0000-4000-8000-000000000001', 1, 'accepter', null)),
  'acceptee', 'NTanova accepte la proposition d''enseignement');
reset role;

set local role anon;
select is((select curriculum_note from public.public_campuses where id = 'e2200000-0000-4000-8000-000000000001'),
  'Programme congolais renforcé en sciences', 'Le programme est mis à jour dans public_campuses');
select is((select array_to_string(teaching_languages, ',') from public.public_campuses where id = 'e2200000-0000-4000-8000-000000000001'),
  'anglais,francais', 'Les langues d''enseignement sont publiées');
reset role;
select is((select count(*)::int from public.campus_programs p join public.campus_cycles cc on cc.id = p.campus_cycle_id where cc.campus_id = 'e2200000-0000-4000-8000-000000000001'),
  2, 'Les 2 séries lycée/technique sont enregistrées dans campus_programs');

-- 3. Garde de dépendance : impossible de retirer `college` qui porte des frais --------------------------------------------

set local role authenticated;
select pg_temp.qui('e2000000-0000-4000-8000-0000000000b1');
select is((select status::text from public.submit_page_proposal(
    'e2500000-0000-4000-8000-000000000002',
    'e2200000-0000-4000-8000-000000000001',
    'enseignement',
    pg_temp.base('e2200000-0000-4000-8000-000000000001', 'enseignement'),
    '{"cycles":["lycee"],"curriculum_note":null,"teaching_languages":["francais"],"series":[]}'::jsonb
  )), 'envoyee', 'Rose tente de retirer le cycle collège');
select pg_temp.qui('e2000000-0000-4000-8000-0000000000a1');
select throws_ok($$select * from public.decide_page_proposal('e2500000-0000-4000-8000-000000000002', 1, 'accepter', null)$$,
  '22023', null, 'L''acceptation refuse de retirer un cycle lié à des frais existants');
select is((select status::text from public.decide_page_proposal('e2500000-0000-4000-8000-000000000002', 1, 'refuser', 'Retirez d''abord les frais du collège.')),
  'refusee', 'NTanova refuse proprement avec explication');

-- Retirer `technique` (sans dépendance) fonctionne !
select pg_temp.qui('e2000000-0000-4000-8000-0000000000b1');
select is((select status::text from public.submit_page_proposal(
    'e2500000-0000-4000-8000-000000000003',
    'e2200000-0000-4000-8000-000000000001',
    'enseignement',
    pg_temp.base('e2200000-0000-4000-8000-000000000001', 'enseignement'),
    '{"cycles":["college","lycee"],"curriculum_note":"Programme congolais renforcé en sciences","teaching_languages":["francais","anglais"],"series":[{"cycle":"lycee","title":"Série C","bac_track":"c","diploma":"bac","rhythms":["jour"]}]}'::jsonb
  )), 'envoyee', 'Rose retire le cycle technique sans dépendance');
select pg_temp.qui('e2000000-0000-4000-8000-0000000000a1');
select is((select status::text from public.decide_page_proposal('e2500000-0000-4000-8000-000000000003', 1, 'accepter', null)),
  'acceptee', 'NTanova accepte le retrait du cycle sans dépendance');

-- 4. Places et Effectifs : activation opt-in + expiration à 30 jours ------------------------------------------------------

select pg_temp.qui('e2000000-0000-4000-8000-0000000000b1');
select is((select status::text from public.submit_page_proposal(
    'e2500000-0000-4000-8000-000000000011',
    'e2200000-0000-4000-8000-000000000001',
    'places_effectifs',
    pg_temp.base('e2200000-0000-4000-8000-000000000001', 'places_effectifs'),
    '{"show_openings_public":true,"show_class_sizes_public":true,"openings":[{"cycle":"lycee","level_label":"Seconde C","state":"disponibles","detail":"Jusqu''à fin octobre"}],"class_sizes":[{"cycle":"college","level_label":"6e","band":"20_a_34","detail":null}]}'::jsonb
  )), 'envoyee', 'Rose active l''affichage public et déclare places + effectifs');
select pg_temp.qui('e2000000-0000-4000-8000-0000000000a1');
select is((select status::text from public.decide_page_proposal('e2500000-0000-4000-8000-000000000011', 1, 'accepter', null)),
  'acceptee', 'NTanova accepte places et effectifs');
reset role;

set local role anon;
select is((select count(*)::int from public.public_campus_openings where campus_id = 'e2200000-0000-4000-8000-000000000001'),
  1, 'Une place annoncée aujourd''hui est visible dans public_campus_openings');
select is((select band::text from public.public_campus_class_sizes where campus_id = 'e2200000-0000-4000-8000-000000000001'),
  '20_a_34', 'La tranche d''effectif est visible dans public_campus_class_sizes');
reset role;

-- Simuler une annonce de places vieille de 31 jours : disparaît automatiquement de la vue publique !
update public.campus_openings set said_on = current_date - 31 where campus_id = 'e2200000-0000-4000-8000-000000000001';
set local role anon;
select is((select count(*)::int from public.public_campus_openings where campus_id = 'e2200000-0000-4000-8000-000000000001'),
  0, 'Une annonce de places de plus de 30 jours disparaît automatiquement de public_campus_openings');
reset role;

-- 5. Constat de mise en ligne sur enseignement et places_effectifs --------------------------------------------------------

set local role authenticated;
select pg_temp.qui('e2000000-0000-4000-8000-0000000000a1');
select is((select status::text from public.record_public_revision(
    'e2200000-0000-4000-8000-000000000001',
    'enseignement',
    'https://ntanova.com/ecoles/' || (select slug || '-' || public_number from public.public_campuses where id = 'e2200000-0000-4000-8000-000000000001') || '/',
    ((select vitrine_revisions ->> 'enseignement' from public.public_campuses where id = 'e2200000-0000-4000-8000-000000000001'))::uuid
  ) where proposal_id = 'e2500000-0000-4000-8000-000000000003'), 'en_ligne', 'Constat enseignement -> en_ligne');
select is((select status::text from public.record_public_revision(
    'e2200000-0000-4000-8000-000000000001',
    'places_effectifs',
    'https://ntanova.com/ecoles/' || (select slug || '-' || public_number from public.public_campuses where id = 'e2200000-0000-4000-8000-000000000001') || '/',
    ((select vitrine_revisions ->> 'places_effectifs' from public.public_campuses where id = 'e2200000-0000-4000-8000-000000000001'))::uuid
  )), 'en_ligne', 'Constat places_effectifs -> en_ligne');

-- Validation : etat 'autre' sans précision est refusé
select pg_temp.qui('e2000000-0000-4000-8000-0000000000b1');
select throws_ok($$select * from public.submit_page_proposal(
    'e2500000-0000-4000-8000-000000000099',
    'e2200000-0000-4000-8000-000000000001',
    'places_effectifs',
    pg_temp.base('e2200000-0000-4000-8000-000000000001', 'places_effectifs'),
    '{"show_openings_public":true,"show_class_sizes_public":false,"openings":[{"cycle":"lycee","level_label":"1re","state":"autre","detail":null}],"class_sizes":[]}'::jsonb
  )$$, '22023', null, 'Un état de place « autre » sans précision est refusé');

select * from finish();
rollback;
