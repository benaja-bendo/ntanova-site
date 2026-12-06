-- Lot éditeur 4 (`20261213100000_editeur_frais_nouvelles.sql`) :
-- Délégation P10 `can_authorize_fees` distincte du téléphone et désactivée par défaut,
-- Frais (CRUD + OUI daté + refus sans P10 + 0 FCFA autorisé vs retrait) et
-- Nouvelles (CRUD + photo contrôlée sans enfant + trace `prive.post_agreements` canal `espace_ecole`).
begin;
create extension if not exists pgtap with schema extensions;
select plan(20);

create function pg_temp.qui(p_id uuid) returns void language plpgsql as $$
begin
  perform set_config('request.jwt.claims', json_build_object('sub', p_id::text, 'role', 'authenticated')::text, true);
end;
$$;

create function pg_temp.base(p_campus uuid, p_rubric text) returns jsonb language sql security definer as $$
  select prive.base_de_rubrique(c, p_rubric) from public.campuses c where c.id = p_campus;
$$;

select public.register_account(v.id::uuid, v.nom) from (values
  ('e4000000-0000-4000-8000-0000000000a1', 'Admin Ed4'),
  ('e4000000-0000-4000-8000-0000000000b1', 'Dir Ed4'),
  ('e4000000-0000-4000-8000-0000000000b2', 'Sec Ed4')
) v(id, nom);
insert into prive.admins (id) values ('e4000000-0000-4000-8000-0000000000a1');

insert into public.institutions (id, name, kind) values
  ('e4100000-0000-4000-8000-000000000001', '[Complexe Ed4]', 'privee');
insert into public.campuses (id, institution_id, label, slug, division_id, origin, publication, verification_state, verified_on)
select 'e4200000-0000-4000-8000-000000000001', 'e4100000-0000-4000-8000-000000000001', 'Centre', 'complexe-ed4-centre',
       d.id, 'admin', 'publiee', 'verifiee', current_date
from (select id from public.geo_divisions where level = 3 limit 1) d;

insert into public.campus_cycles (campus_id, cycle) values
  ('e4200000-0000-4000-8000-000000000001', 'primaire'),
  ('e4200000-0000-4000-8000-000000000001', 'college');

insert into public.school_memberships (id, account_id, institution_id, campus_id, role, institution_name, campus_name, can_authorize_public_phone) values
  ('e4300000-0000-4000-8000-000000000001', 'e4000000-0000-4000-8000-0000000000b1', 'e4100000-0000-4000-8000-000000000001', null, 'responsable', '', null, false),
  ('e4300000-0000-4000-8000-000000000002', 'e4000000-0000-4000-8000-0000000000b2', 'e4100000-0000-4000-8000-000000000001', 'e4200000-0000-4000-8000-000000000001', 'tient_la_page', '', '', true);

-- 1. P10 : tient_la_page avec délégation téléphone MAIS sans délégation frais NE PEUT PAS engager les frais !
set local role authenticated;
select pg_temp.qui('e4000000-0000-4000-8000-0000000000b2');
select is(public.school_membership_allows('e4200000-0000-4000-8000-000000000001', 'autoriser_contact'),
  true, 'Sec Ed4 a la délégation téléphone');
select is(public.school_membership_allows('e4200000-0000-4000-8000-000000000001', 'engager_frais'),
  false, 'P10 : la délégation téléphone n''ouvre PAS la délégation frais');
select throws_ok($$select * from public.submit_page_proposal(
    'e4500000-0000-4000-8000-000000000001',
    'e4200000-0000-4000-8000-000000000001',
    'frais',
    pg_temp.base('e4200000-0000-4000-8000-000000000001', 'frais'),
    '{"consent":true,"fees":[{"cycle":"primaire","level_label":"CP1 à CM2","program_id":null,"school_year":"2026-2027","minimum":15000,"maximum":15000,"period":"mois","period_detail":null,"billed_months":9,"registration":10000,"re_registration":5000,"canteen":null,"canteen_period":null,"note":null}]}'::jsonb
  )$$, '42501', null, 'P10 : tient_la_page sans délégation frais est refusé sur la rubrique frais');

-- 2. NTanova active explicitement la délégation frais (P10) -> journalisée et fonctionnelle
select pg_temp.qui('e4000000-0000-4000-8000-0000000000a1');
select lives_ok($$select public.set_school_membership_fee_delegation('e4300000-0000-4000-8000-000000000002', true, 'Direction a confirmé par écrit pour la gestion des frais.')$$,
  'Admin accorde la délégation P10 frais');
reset role;
select is((select count(*)::int from prive.journal_mandats where membership_id = 'e4300000-0000-4000-8000-000000000002' and action = 'delegation_frais_accordee'),
  1, 'La délégation P10 est journalisée dans prive.journal_mandats');

set local role authenticated;
select pg_temp.qui('e4000000-0000-4000-8000-0000000000b2');
select is(public.school_membership_allows('e4200000-0000-4000-8000-000000000001', 'engager_frais'),
  true, 'Sec Ed4 peut maintenant engager les frais');

-- Refus si consentement daté absent
select throws_ok($$select * from public.submit_page_proposal(
    'e4500000-0000-4000-8000-000000000002',
    'e4200000-0000-4000-8000-000000000001',
    'frais',
    pg_temp.base('e4200000-0000-4000-8000-000000000001', 'frais'),
    '{"consent":false,"fees":[{"cycle":"primaire","level_label":"CP1 à CM2","program_id":null,"school_year":"2026-2027","minimum":15000,"maximum":15000,"period":"mois","period_detail":null,"billed_months":9,"registration":10000,"re_registration":5000,"canteen":null,"canteen_period":null,"note":null}]}'::jsonb
  )$$, '22023', null, 'Frais sans accord explicite (consent=false) refusés');

-- Soumission avec accord daté + 0 FCFA autorisé sur collège
select is((select status::text from public.submit_page_proposal(
    'e4500000-0000-4000-8000-000000000003',
    'e4200000-0000-4000-8000-000000000001',
    'frais',
    pg_temp.base('e4200000-0000-4000-8000-000000000001', 'frais'),
    '{"consent":true,"fees":[
      {"cycle":"primaire","level_label":"CP1 à CM2","program_id":null,"school_year":"2026-2027","minimum":15000,"maximum":20000,"period":"mois","period_detail":null,"billed_months":9,"registration":10000,"re_registration":5000,"canteen":25000,"canteen_period":"mois","note":"Tenue non comprise"},
      {"cycle":"college","level_label":null,"program_id":null,"school_year":"2026-2027","minimum":0,"maximum":0,"period":"annee","period_detail":null,"billed_months":null,"registration":null,"re_registration":null,"canteen":null,"canteen_period":null,"note":"Scolarité prise en charge"}
    ]}'::jsonb
  )), 'envoyee', 'Sec Ed4 habilitée soumet deux lignes de frais (dont fourchette et 0 FCFA autorisé)');

select pg_temp.qui('e4000000-0000-4000-8000-0000000000a1');
select is((select status::text from public.decide_page_proposal('e4500000-0000-4000-8000-000000000003', 1, 'accepter', null)),
  'acceptee', 'NTanova accepte les frais');
reset role;

set local role anon;
select is((select count(*)::int from public.campus_fees where campus_id = 'e4200000-0000-4000-8000-000000000001'),
  2, 'Les 2 lignes de frais avec OUI daté sont visibles publiquement');
select is((select canteen from public.campus_fees where campus_id = 'e4200000-0000-4000-8000-000000000001' and cycle = 'primaire'),
  25000, 'La cantine est bien enregistrée');
select is((select minimum from public.campus_fees where campus_id = 'e4200000-0000-4000-8000-000000000001' and cycle = 'college'),
  0, '0 FCFA autorisé est distinct de inconnu/retiré');
reset role;

-- Retrait des frais (liste vide) fonctionne
set local role authenticated;
select pg_temp.qui('e4000000-0000-4000-8000-0000000000b1');
select is((select status::text from public.submit_page_proposal(
    'e4500000-0000-4000-8000-000000000004',
    'e4200000-0000-4000-8000-000000000001',
    'frais',
    pg_temp.base('e4200000-0000-4000-8000-000000000001', 'frais'),
    '{"consent":false,"fees":[]}'::jsonb
  )), 'envoyee', 'Direction peut retirer tous les frais');
select pg_temp.qui('e4000000-0000-4000-8000-0000000000a1');
select is((select status::text from public.decide_page_proposal('e4500000-0000-4000-8000-000000000004', 1, 'accepter', null)),
  'acceptee', 'Acceptation du retrait des frais');
reset role;
select is((select count(*)::int from public.campus_fees where campus_id = 'e4200000-0000-4000-8000-000000000001'),
  0, 'Plus aucun frais après retrait');

-- 3. Nouvelles : ajout avec image contrôlée sans enfant + trace d'accord privée espace_ecole
set local role authenticated;
select pg_temp.qui('e4000000-0000-4000-8000-0000000000b2');
select is((select status::text from public.submit_page_proposal(
    'e4500000-0000-4000-8000-000000000010',
    'e4200000-0000-4000-8000-000000000001',
    'nouvelles',
    pg_temp.base('e4200000-0000-4000-8000-000000000001', 'nouvelles'),
    '{"posts":[{"id":null,"kind":"inscriptions","title":"Rentrée 2026-2027 ouverte","body":"Les réinscriptions et nouveaux dossiers sont reçus au secrétariat du lundi au vendredi.","published_on":"2026-12-06","media_id":null,"new_media_path":"propositions/e4200000-0000-4000-8000-000000000001/affiche-rentree.webp","new_media_thumb_path":null,"media_caption":"Portail du complexe","no_children_confirmed":true}]}'::jsonb
  )), 'envoyee', 'Sec Ed4 propose une nouvelle avec photo sans enfant');
select pg_temp.qui('e4000000-0000-4000-8000-0000000000a1');
select is((select status::text from public.decide_page_proposal('e4500000-0000-4000-8000-000000000010', 1, 'accepter', null)),
  'acceptee', 'NTanova accepte la nouvelle');
reset role;

select is((select title from public.public_campus_posts where campus_id = 'e4200000-0000-4000-8000-000000000001'),
  'Rentrée 2026-2027 ouverte', 'La nouvelle paraît dans public_campus_posts');
select is((select channel from prive.post_agreements where campus_id = 'e4200000-0000-4000-8000-000000000001' limit 1),
  'espace_ecole', 'La trace d''accord privée est enregistrée avec canal espace_ecole');

-- 4. Constat de mise en ligne sur nouvelles
set local role authenticated;
select pg_temp.qui('e4000000-0000-4000-8000-0000000000a1');
select is((select status::text from public.record_public_revision(
    'e4200000-0000-4000-8000-000000000001',
    'nouvelles',
    'https://ntanova.com/ecoles/' || (select slug || '-' || public_number from public.public_campuses where id = 'e4200000-0000-4000-8000-000000000001') || '/',
    ((select vitrine_revisions ->> 'nouvelles' from public.public_campuses where id = 'e4200000-0000-4000-8000-000000000001'))::uuid
  )), 'en_ligne', 'Constat nouvelles -> en_ligne');

select * from finish();
rollback;
