-- Lot éditeur 3 (`20261212100000_editeur_superieur_admissions_agrement.sql`) :
-- Formations du supérieur (CRUD, frais de dossier avec OUI daté, garde de dépendances),
-- Admission (pièces, étapes, rentrées supplémentaires, lieu de dépôt) et Agrément (référence + justificatif privé).
begin;
create extension if not exists pgtap with schema extensions;
select plan(18);

create function pg_temp.qui(p_id uuid) returns void language plpgsql as $$
begin
  perform set_config('request.jwt.claims', json_build_object('sub', p_id::text, 'role', 'authenticated')::text, true);
end;
$$;

create function pg_temp.base(p_campus uuid, p_rubric text) returns jsonb language sql security definer as $$
  select prive.base_de_rubrique(c, p_rubric) from public.campuses c where c.id = p_campus;
$$;

select public.register_account(v.id::uuid, v.nom) from (values
  ('e3000000-0000-4000-8000-0000000000a1', 'Admin Ed3'),
  ('e3000000-0000-4000-8000-0000000000b1', 'Dir Sup Ed3')
) v(id, nom);
insert into prive.admins (id) values ('e3000000-0000-4000-8000-0000000000a1');

insert into public.institutions (id, name, kind) values
  ('e3100000-0000-4000-8000-000000000001', '[Institut Ed3]', 'privee');
insert into public.campuses (id, institution_id, label, slug, division_id, origin, publication, verification_state, verified_on)
select 'e3200000-0000-4000-8000-000000000001', 'e3100000-0000-4000-8000-000000000001', 'Campus Centre', 'institut-ed3-centre',
       d.id, 'admin', 'publiee', 'verifiee', current_date
from (select id from public.geo_divisions where level = 3 limit 1) d;

insert into public.campus_cycles (campus_id, cycle) values
  ('e3200000-0000-4000-8000-000000000001', 'superieur');

insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name) values
  ('e3000000-0000-4000-8000-0000000000b1', 'e3100000-0000-4000-8000-000000000001', null, 'responsable', '', null);

-- 1. Etat éditeur expose formations_superieur, admission, agrement et domaines
set local role authenticated;
select pg_temp.qui('e3000000-0000-4000-8000-0000000000b1');
select is((public.my_campus_editor_state('e3200000-0000-4000-8000-000000000001') -> 'formations_superieur' -> 'programs'),
  '[]'::jsonb, 'my_campus_editor_state expose formations_superieur');
select ok(jsonb_array_length(public.my_campus_editor_state('e3200000-0000-4000-8000-000000000001') -> 'domaines') > 0,
  'my_campus_editor_state expose la liste des domaines');

-- 2. Ajouter deux formations du supérieur (dont une avec frais de dossier et OUI daté)
select is((select status::text from public.submit_page_proposal(
    'e3500000-0000-4000-8000-000000000001',
    'e3200000-0000-4000-8000-000000000001',
    'formations_superieur',
    pg_temp.base('e3200000-0000-4000-8000-000000000001', 'formations_superieur'),
    '{"programs":[
      {"id":null,"title":"Licence Informatique","diploma":"licence","domain_slug":"informatique","duration_years":3,"admission_level":"Bac C ou D","accepted_bac_tracks":["c","d"],"selection":"dossier","rhythms":["jour","soir"],"application_fee_xaf":15000,"application_fee_confirmed":true,"diploma_issuer":"Université partenaire"},
      {"id":null,"title":"BTS Gestion","diploma":"bts","domain_slug":"gestion","duration_years":2,"admission_level":"Bac toutes séries","accepted_bac_tracks":["a","c","d","g2"],"selection":"dossier_entretien","rhythms":["jour"],"application_fee_xaf":null,"application_fee_confirmed":false,"diploma_issuer":null}
    ]}'::jsonb
  )), 'envoyee', 'Direction propose 2 formations du supérieur');

select pg_temp.qui('e3000000-0000-4000-8000-0000000000a1');
select is((select status::text from public.decide_page_proposal('e3500000-0000-4000-8000-000000000001', 1, 'accepter', null)),
  'acceptee', 'NTanova accepte les formations du supérieur');
reset role;

select is((select count(*)::int from public.public_campus_programs where campus_id = 'e3200000-0000-4000-8000-000000000001'),
  2, 'Les 2 formations paraissent dans public_campus_programs');
select is((select application_fee_xaf from public.public_campus_programs where campus_id = 'e3200000-0000-4000-8000-000000000001' and title = 'Licence Informatique'),
  15000, 'Les frais de dossier avec OUI daté paraissent dans public_campus_programs');

-- 3. Garde de dépendance : impossible de supprimer une formation qui porte des frais
insert into public.campus_fees (campus_id, cycle, program_id, minimum, maximum, period, declared_on)
select 'e3200000-0000-4000-8000-000000000001', 'superieur', p.id, 650000, 650000, 'annee', current_date
from public.campus_programs p
join public.campus_cycles cc on cc.id = p.campus_cycle_id
where cc.campus_id = 'e3200000-0000-4000-8000-000000000001' and p.title = 'Licence Informatique';

set local role authenticated;
select pg_temp.qui('e3000000-0000-4000-8000-0000000000b1');
select is((select status::text from public.submit_page_proposal(
    'e3500000-0000-4000-8000-000000000002',
    'e3200000-0000-4000-8000-000000000001',
    'formations_superieur',
    pg_temp.base('e3200000-0000-4000-8000-000000000001', 'formations_superieur'),
    '{"programs":[]}'::jsonb
  )), 'envoyee', 'Soumission tentant de supprimer une formation avec frais');
select pg_temp.qui('e3000000-0000-4000-8000-0000000000a1');
select throws_ok($$select * from public.decide_page_proposal('e3500000-0000-4000-8000-000000000002', 1, 'accepter', null)$$,
  '22023', null, 'Acceptation refuse de supprimer une formation rattachée à des frais');
select is((select status::text from public.decide_page_proposal('e3500000-0000-4000-8000-000000000002', 1, 'refuser', 'Retirez d''abord les frais de Licence Informatique.')),
  'refusee', 'NTanova refuse proprement');

-- 4. Admission : pièces, lieu de dépôt, étapes et 2e rentrée
select pg_temp.qui('e3000000-0000-4000-8000-0000000000b1');
select is((select status::text from public.submit_page_proposal(
    'e3500000-0000-4000-8000-000000000010',
    'e3200000-0000-4000-8000-000000000001',
    'admission',
    pg_temp.base('e3200000-0000-4000-8000-000000000001', 'admission'),
    '{"admissions":[{"school_year":"2026-2027","documents":["Copie du bac","Acte de naissance"],"where_to_apply":"Scolarité bâtiment A","on_site_only":true,"steps":[
      {"step":"dossiers","starts_on":"2026-07-01","ends_on":"2026-09-30","label":null},
      {"step":"rentree","starts_on":"2026-10-15","ends_on":null,"label":null},
      {"step":"rentree","starts_on":"2027-02-01","ends_on":null,"label":"2e rentrée"}
    ]}]}'::jsonb
  )), 'envoyee', 'Direction propose le calendrier d''admission');
select pg_temp.qui('e3000000-0000-4000-8000-0000000000a1');
select is((select status::text from public.decide_page_proposal('e3500000-0000-4000-8000-000000000010', 1, 'accepter', null)),
  'acceptee', 'NTanova accepte l''admission');
reset role;

select is((select count(*)::int from public.public_campus_admissions where campus_id = 'e3200000-0000-4000-8000-000000000001'),
  1, 'L''admission paraît dans public_campus_admissions');
select is((select jsonb_array_length(steps) from public.public_campus_admissions where campus_id = 'e3200000-0000-4000-8000-000000000001'),
  3, 'Les 3 étapes (dont 2e rentrée) paraissent dans public_campus_admissions');

-- 5. Agrément avec justificatif privé (jamais dans les vues publiques)
set local role authenticated;
select pg_temp.qui('e3000000-0000-4000-8000-0000000000b1');
select is((select status::text from public.submit_page_proposal(
    'e3500000-0000-4000-8000-000000000020',
    'e3200000-0000-4000-8000-000000000001',
    'agrement',
    pg_temp.base('e3200000-0000-4000-8000-000000000001', 'agrement'),
    '{"accreditations":[{"program_id":null,"kind":"agrement","custom_kind":null,"reference":"Arrêté n° 2024-118 MESRS","issued_on":"2024-05-10","source_label":"MESRS","source_url":null,"proof_path":"propositions/e3200000-0000-4000-8000-000000000001/arrete-2024.webp"}]}'::jsonb
  )), 'envoyee', 'Direction propose un agrément avec justificatif privé');
select pg_temp.qui('e3000000-0000-4000-8000-0000000000a1');
select is((select status::text from public.decide_page_proposal('e3500000-0000-4000-8000-000000000020', 1, 'accepter', null)),
  'acceptee', 'NTanova accepte l''agrément');
reset role;

select is((select reference from public.public_campus_accreditations where campus_id = 'e3200000-0000-4000-8000-000000000001'),
  'Arrêté n° 2024-118 MESRS', 'La référence officielle paraît dans public_campus_accreditations');
select is((select evidence from public.public_campus_accreditations where campus_id = 'e3200000-0000-4000-8000-000000000001'),
  'photo', 'Le justificatif privé passe la preuve à « photo » sans exposer le fichier');

-- 6. Constat de mise en ligne
set local role authenticated;
select pg_temp.qui('e3000000-0000-4000-8000-0000000000a1');
select is((select status::text from public.record_public_revision(
    'e3200000-0000-4000-8000-000000000001',
    'admission',
    'https://ntanova.com/ecoles/' || (select slug || '-' || public_number from public.public_campuses where id = 'e3200000-0000-4000-8000-000000000001') || '/',
    ((select vitrine_revisions ->> 'admission' from public.public_campuses where id = 'e3200000-0000-4000-8000-000000000001'))::uuid
  )), 'en_ligne', 'Constat admission -> en_ligne');

select * from finish();
rollback;
