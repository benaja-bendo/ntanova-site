-- Lot éditeur 1 (`20261210100000_editeur_identite_medias_localisation.sql`) :
-- Identité établissement (2 sites + anciens slugs + Facebook opt-in), identité site, logo commun,
-- couverture et galerie (≤ 12, alt_text, ordre, retrait + file de nettoyage), localisation (point au Congo,
-- texte seul sans inventer de coordonnées), lot groupé transactionnel avec décisions indépendantes,
-- retrait urgent prioritaire et constats de mise en ligne.
begin;
create extension if not exists pgtap with schema extensions;
select plan(47);

create function pg_temp.qui(p_id uuid) returns void language plpgsql as $$
begin
  perform set_config('request.jwt.claims', json_build_object('sub', p_id::text, 'role', 'authenticated')::text, true);
end;
$$;

-- Comptes : Admin, Rose (directrice établissement), Paul (mandat limité au site Plateau), Léa (suspendue)
select public.register_account(v.id::uuid, v.nom) from (values
  ('e1000000-0000-4000-8000-0000000000a1', 'Admin Ed1'),
  ('e1000000-0000-4000-8000-0000000000b1', 'Rose'),
  ('e1000000-0000-4000-8000-0000000000b2', 'Paul'),
  ('e1000000-0000-4000-8000-0000000000b3', 'Léa')
) v(id, nom);
insert into prive.admins (id) values ('e1000000-0000-4000-8000-0000000000a1');

-- École à 2 sites publiés + 1 site brouillon
insert into public.institutions (id, name, kind, website_url) values
  ('e1100000-0000-4000-8000-000000000001', '[Complexe Bicala]', 'privee', 'https://bicala.exemple.cg');

insert into public.campuses (id, institution_id, label, slug, division_id, neighbourhood, landmark, origin, publication, position, verification_state, verified_on)
select 'e1200000-0000-4000-8000-000000000001', 'e1100000-0000-4000-8000-000000000001', 'Site Plateau', 'complexe-bicala-plateau',
       d.id, 'Plateau', 'Près du rond-point', 'admin', 'publiee',
       extensions.st_setsrid(extensions.st_makepoint(15.2700, -4.2700), 4326), 'verifiee', current_date
from (select id from public.geo_divisions where level = 3 limit 1) d;

insert into public.campuses (id, institution_id, label, slug, division_id, neighbourhood, landmark, origin, publication, position, verification_state, verified_on)
select 'e1200000-0000-4000-8000-000000000002', 'e1100000-0000-4000-8000-000000000001', 'Site Moungali', 'complexe-bicala-moungali',
       d.id, 'Moungali', 'Avenue de la Paix', 'admin', 'publiee',
       extensions.st_setsrid(extensions.st_makepoint(15.2800, -4.2600), 4326), 'verifiee', current_date
from (select id from public.geo_divisions where level = 3 limit 1) d;

insert into public.campuses (id, institution_id, label, slug, division_id, neighbourhood, origin, publication, position)
select 'e1200000-0000-4000-8000-000000000003', 'e1100000-0000-4000-8000-000000000001', 'Site Kintélé', 'complexe-bicala-kintele',
       d.id, 'Kintélé', 'admin', 'brouillon', null
from (select id from public.geo_divisions where level = 3 limit 1) d;

-- Médias initiaux : logo commun + couverture sur chaque site publié
insert into public.campus_media (id, institution_id, campus_id, kind, subject, storage_path, source, child_free_checked_at, is_public, sort_order) values
  ('e1300000-0000-4000-8000-000000000001', 'e1100000-0000-4000-8000-000000000001', null, 'logo', 'logo', 'ecoles/bicala/logo-v1.webp', 'administration', now(), true, 0),
  ('e1300000-0000-4000-8000-000000000011', null, 'e1200000-0000-4000-8000-000000000001', 'cover', 'batiment', 'ecoles/bicala/plateau-cover-v1.webp', 'administration', now(), true, 0),
  ('e1300000-0000-4000-8000-000000000021', null, 'e1200000-0000-4000-8000-000000000002', 'cover', 'batiment', 'ecoles/bicala/moungali-cover-v1.webp', 'administration', now(), true, 0);

-- Mandats
insert into public.school_memberships (id, account_id, institution_id, campus_id, role, institution_name, campus_name, can_authorize_public_phone) values
  ('e1400000-0000-4000-8000-000000000001', 'e1000000-0000-4000-8000-0000000000b1', 'e1100000-0000-4000-8000-000000000001', null, 'responsable', '', null, false),
  ('e1400000-0000-4000-8000-000000000002', 'e1000000-0000-4000-8000-0000000000b2', 'e1100000-0000-4000-8000-000000000001', 'e1200000-0000-4000-8000-000000000001', 'tient_la_page', '', '', false),
  ('e1400000-0000-4000-8000-000000000003', 'e1000000-0000-4000-8000-0000000000b3', 'e1100000-0000-4000-8000-000000000001', null, 'responsable', '', null, false);
update public.school_memberships set status = 'suspendu' where id = 'e1400000-0000-4000-8000-000000000003';

select set_config('ed1.num1', (select public_number::text from public.campuses where id = 'e1200000-0000-4000-8000-000000000001'), true);
select set_config('ed1.num2', (select public_number::text from public.campuses where id = 'e1200000-0000-4000-8000-000000000002'), true);

create function pg_temp.base(p_campus uuid, p_rubric text) returns jsonb language sql security definer as $$
  select prive.base_de_rubrique(c, p_rubric) from public.campuses c where c.id = p_campus;
$$;

-- 1. Lecture de l'état éditeur + contrôle des droits ---------------------------------------------------------------------

set local role authenticated;
select pg_temp.qui('e1000000-0000-4000-8000-0000000000b1');
select is(public.my_campus_editor_state('e1200000-0000-4000-8000-000000000001') #>> '{identite_etablissement,name}',
  '[Complexe Bicala]', 'Rose lit l''état éditeur du site Plateau');
select is(public.my_campus_editor_state('e1200000-0000-4000-8000-000000000003') ->> 'published',
  'false', 'Rose lit aussi son site brouillon (première page)');
select is(jsonb_array_length(public.my_campus_editor_state('e1200000-0000-4000-8000-000000000001') -> 'sites'),
  3, 'L''état liste les 3 sites de l''établissement');

select pg_temp.qui('e1000000-0000-4000-8000-0000000000b2');
select is(public.my_campus_editor_state('e1200000-0000-4000-8000-000000000001') ->> 'can_propose_common',
  'false', 'Paul (mandat site) sait qu''il ne modifie pas l''établissement');
select throws_ok($$select public.my_campus_editor_state('e1200000-0000-4000-8000-000000000002')$$, '42501', null,
  'Paul ne lit pas l''état éditeur de Moungali');
select throws_ok($$select * from public.submit_page_proposal(
    'e1500000-0000-4000-8000-000000000001', 'e1200000-0000-4000-8000-000000000001', 'identite_etablissement',
    pg_temp.base('e1200000-0000-4000-8000-000000000001', 'identite_etablissement'),
    '{"name":"[Autre Nom]","acronym":null,"kind":"privee","founded_year":null,"website_url":"https://bicala.exemple.cg","facebook_url":null,"facebook_public":false}'::jsonb
  )$$, '42501', null, 'Paul (mandat site) ne peut pas renommer l''établissement');
select throws_ok($$select * from public.submit_page_proposal(
    'e1500000-0000-4000-8000-000000000002', 'e1200000-0000-4000-8000-000000000001', 'logo',
    pg_temp.base('e1200000-0000-4000-8000-000000000001', 'logo'),
    '{"action":"remplacer","storage_path":"propositions/e1200000-0000-4000-8000-000000000001/logo-v2.webp","mime":"image/webp","alt_text":"Logo","no_children_confirmed":true}'::jsonb
  )$$, '42501', null, 'Paul (mandat site) ne peut pas changer le logo commun');

select pg_temp.qui('e1000000-0000-4000-8000-0000000000b3');
select throws_ok($$select public.my_campus_editor_state('e1200000-0000-4000-8000-000000000001')$$, '42501', null,
  'Un mandat suspendu est refusé');

-- 2. Scénario 2 sites : renommage + logo commun + couverture + position sur Plateau seul ----------------------------------

select pg_temp.qui('e1000000-0000-4000-8000-0000000000b1');
select is((select count(*)::int from public.submit_page_proposal_batch(
    'e1600000-0000-4000-8000-000000000001',
    'e1200000-0000-4000-8000-000000000001',
    jsonb_build_array(
      jsonb_build_object(
        'id', 'e1500000-0000-4000-8000-000000000011',
        'rubric', 'identite_etablissement',
        'base', pg_temp.base('e1200000-0000-4000-8000-000000000001', 'identite_etablissement'),
        'proposed', '{"name":"[Groupe Scolaire Bicala]","acronym":"GSB","kind":"privee","founded_year":2004,"website_url":"https://bicala.exemple.cg","facebook_url":"https://facebook.com/bicala","facebook_public":true}'::jsonb
      ),
      jsonb_build_object(
        'id', 'e1500000-0000-4000-8000-000000000012',
        'rubric', 'logo',
        'base', pg_temp.base('e1200000-0000-4000-8000-000000000001', 'logo'),
        'proposed', '{"action":"remplacer","storage_path":"propositions/e1200000-0000-4000-8000-000000000001/logo-v2.webp","mime":"image/webp","width":400,"height":400,"alt_text":"Blason Bicala","no_children_confirmed":true}'::jsonb
      ),
      jsonb_build_object(
        'id', 'e1500000-0000-4000-8000-000000000013',
        'rubric', 'medias_site',
        'base', pg_temp.base('e1200000-0000-4000-8000-000000000001', 'medias_site'),
        'proposed', '{"cover_change":{"action":"remplacer","storage_path":"propositions/e1200000-0000-4000-8000-000000000001/plateau-cover-v2.webp","mime":"image/webp","width":1200,"height":800,"subject":"batiment","caption":"Façade rénovée","alt_text":"Entrée principale du site Plateau","no_children_confirmed":true},"gallery_items":[{"kind":"nouveau","storage_path":"propositions/e1200000-0000-4000-8000-000000000001/cour-1.webp","mime":"image/webp","width":1200,"height":800,"subject":"cour","caption":"Cour intérieure","alt_text":"Cour ombragée","no_children_confirmed":true}]}'::jsonb
      ),
      jsonb_build_object(
        'id', 'e1500000-0000-4000-8000-000000000014',
        'rubric', 'localisation',
        'base', pg_temp.base('e1200000-0000-4000-8000-000000000001', 'localisation'),
        'proposed', jsonb_build_object('mode', 'point', 'division_id', (select division_id from public.campuses where id = 'e1200000-0000-4000-8000-000000000001'), 'neighbourhood', 'Plateau Centre', 'landmark', 'Face au jardin municipal', 'latitude', -4.2715, 'longitude', 15.2725, 'gps_used', false)
      )
    )
  )), 4, 'Rose envoie les 4 changements en un seul lot transactionnel');

-- Un lot avec une erreur annule tout (atomicité)
select throws_ok($$select * from public.submit_page_proposal_batch(
    'e1600000-0000-4000-8000-000000000002',
    'e1200000-0000-4000-8000-000000000002',
    jsonb_build_array(
      jsonb_build_object(
        'id', 'e1500000-0000-4000-8000-000000000091',
        'rubric', 'identite_site',
        'base', pg_temp.base('e1200000-0000-4000-8000-000000000002', 'identite_site'),
        'proposed', '{"label":"Campus Moungali"}'::jsonb
      ),
      jsonb_build_object(
        'id', 'e1500000-0000-4000-8000-000000000092',
        'rubric', 'localisation',
        'base', pg_temp.base('e1200000-0000-4000-8000-000000000002', 'localisation'),
        'proposed', jsonb_build_object('mode', 'point', 'division_id', (select division_id from public.campuses where id = 'e1200000-0000-4000-8000-000000000002'), 'neighbourhood', 'Moungali', 'landmark', 'Avenue de la Paix', 'latitude', 48.8566, 'longitude', 2.3522, 'gps_used', false)
      )
    )
  )$$, '22023', null, 'Un point hors du Congo fait échouer tout le lot');
reset role;
select is((select count(*)::int from prive.page_proposals where batch_id = 'e1600000-0000-4000-8000-000000000002'), 0,
  'Aucune ligne du lot invalide n''est enregistrée');

-- 3. Relecture NTanova : décisions indépendantes dans le lot --------------------------------------------------------------

set local role authenticated;
select pg_temp.qui('e1000000-0000-4000-8000-0000000000a1');
select is((select count(*)::int from public.admin_page_proposals('a_traiter') where batch_id = 'e1600000-0000-4000-8000-000000000001'), 4,
  'NTanova voit les 4 propositions du lot dans Corrections');
select is((select jsonb_array_length(affected_sites) from public.admin_page_proposals('a_traiter') where proposal_id = 'e1500000-0000-4000-8000-000000000011'), 3,
  'Une rubrique commune liste les sites touchés');

select is((select status::text from public.decide_page_proposal('e1500000-0000-4000-8000-000000000011', 1, 'accepter', null)), 'acceptee',
  'NTanova accepte le renommage de l''établissement');
select is((select status::text from public.decide_page_proposal('e1500000-0000-4000-8000-000000000012', 1, 'accepter', null)), 'acceptee',
  'NTanova accepte le nouveau logo');
select is((select status::text from public.decide_page_proposal('e1500000-0000-4000-8000-000000000013', 1, 'accepter', null)), 'acceptee',
  'NTanova accepte couverture et galerie de Plateau');
select is((select status::text from public.decide_page_proposal('e1500000-0000-4000-8000-000000000014', 1, 'accepter', null)), 'acceptee',
  'NTanova accepte la nouvelle entrée de Plateau');
reset role;

-- 4. Vérification des effets sur les DEUX sites publics -------------------------------------------------------------------

set local role anon;
select is((select institution_name from public.public_campuses where id = 'e1200000-0000-4000-8000-000000000001'),
  '[Groupe Scolaire Bicala]', 'Plateau porte le nouveau nom');
select is((select institution_name from public.public_campuses where id = 'e1200000-0000-4000-8000-000000000002'),
  '[Groupe Scolaire Bicala]', 'Moungali porte aussi le nouveau nom');
select is((select facebook_url from public.public_campuses where id = 'e1200000-0000-4000-8000-000000000001'),
  'https://facebook.com/bicala', 'Facebook opt-in est publié');
select is((select storage_path || '|' || coalesce(alt_text, '') from public.public_campus_media where institution_id = 'e1100000-0000-4000-8000-000000000001' and kind = 'logo'),
  'propositions/e1200000-0000-4000-8000-000000000001/logo-v2.webp|Blason Bicala', 'Le nouveau logo est commun aux deux sites');
select is((select storage_path || '|' || coalesce(alt_text, '') from public.public_campus_media where campus_id = 'e1200000-0000-4000-8000-000000000001' and kind = 'cover'),
  'propositions/e1200000-0000-4000-8000-000000000001/plateau-cover-v2.webp|Entrée principale du site Plateau', 'La couverture de Plateau a changé');
select is((select storage_path from public.public_campus_media where campus_id = 'e1200000-0000-4000-8000-000000000002' and kind = 'cover'),
  'ecoles/bicala/moungali-cover-v1.webp', 'La couverture de Moungali n''a pas bougé');
select is((select count(*)::int from public.public_campus_media where campus_id = 'e1200000-0000-4000-8000-000000000001' and kind = 'gallery'),
  1, 'Plateau a sa photo de galerie');
select is((select round(latitude::numeric, 4)::text || ',' || round(longitude::numeric, 4)::text from public.public_campuses where id = 'e1200000-0000-4000-8000-000000000001'),
  '-4.2715,15.2725', 'L''entrée de Plateau a bougé');
select is((select round(latitude::numeric, 4)::text || ',' || round(longitude::numeric, 4)::text from public.public_campuses where id = 'e1200000-0000-4000-8000-000000000002'),
  '-4.2600,15.2800', 'L''entrée de Moungali n''a pas bougé');
reset role;

-- Anciennes URLs redirigées et numéros publics préservés
select is((select count(*)::int from public.campus_former_addresses where campus_id in ('e1200000-0000-4000-8000-000000000001', 'e1200000-0000-4000-8000-000000000002')
           and slug in ('complexe-bicala-plateau', 'complexe-bicala-moungali')), 2,
  'Les deux anciennes URLs sont gardées pour redirection');
select is((select public_number::text from public.campuses where id = 'e1200000-0000-4000-8000-000000000001'),
  current_setting('ed1.num1'), 'Le numéro public (lien court / QR) de Plateau reste inchangé');
select is((select public_number::text from public.campuses where id = 'e1200000-0000-4000-8000-000000000002'),
  current_setting('ed1.num2'), 'Le numéro public (lien court / QR) de Moungali reste inchangé');

-- File de nettoyage des anciens médias remplacés
set local role authenticated;
select pg_temp.qui('e1000000-0000-4000-8000-0000000000b1');
select throws_ok($$select * from public.pop_media_cleanup_paths()$$, '42501', null, 'Une école ne lit pas la file de nettoyage');
select pg_temp.qui('e1000000-0000-4000-8000-0000000000a1');
select is((select count(*)::int from public.pop_media_cleanup_paths() where storage_path in ('ecoles/bicala/logo-v1.webp', 'ecoles/bicala/plateau-cover-v1.webp')), 2,
  'L''ancien logo et l''ancienne couverture sont en file de nettoyage');
select lives_ok($$select public.mark_media_cleanup_done(array(select id from public.pop_media_cleanup_paths()))$$,
  'L''admin marque les fichiers nettoyés');
select is((select count(*)::int from public.pop_media_cleanup_paths()), 0, 'La file de nettoyage est vide');
reset role;

-- 5. Constats de mise en ligne sur les nouvelles rubriques ----------------------------------------------------------------

set local role authenticated;
select pg_temp.qui('e1000000-0000-4000-8000-0000000000a1');
select is((select status::text from public.record_public_revision(
    'e1200000-0000-4000-8000-000000000001',
    'identite_etablissement',
    'https://ntanova.com/ecoles/' || (select slug || '-' || public_number from public.public_campuses where id = 'e1200000-0000-4000-8000-000000000001') || '/',
    ((select vitrine_revisions ->> 'identite_etablissement' from public.public_campuses where id = 'e1200000-0000-4000-8000-000000000001'))::uuid
  )), 'en_ligne', 'Le constat passe identite_etablissement en ligne');
select is((select status::text from public.record_public_revision(
    'e1200000-0000-4000-8000-000000000001',
    'localisation',
    'https://ntanova.com/ecoles/' || (select slug || '-' || public_number from public.public_campuses where id = 'e1200000-0000-4000-8000-000000000001') || '/',
    ((select vitrine_revisions ->> 'localisation' from public.public_campuses where id = 'e1200000-0000-4000-8000-000000000001'))::uuid
  )), 'en_ligne', 'Le constat passe localisation en ligne');

-- 6. Texte seul sur un site sans point (n'invente jamais de coordonnées) --------------------------------------------------

select pg_temp.qui('e1000000-0000-4000-8000-0000000000b1');
select is((select status::text from public.submit_page_proposal(
    'e1500000-0000-4000-8000-000000000021',
    'e1200000-0000-4000-8000-000000000003',
    'localisation',
    pg_temp.base('e1200000-0000-4000-8000-000000000003', 'localisation'),
    jsonb_build_object('mode', 'texte_seul', 'division_id', (select division_id from public.campuses where id = 'e1200000-0000-4000-8000-000000000003'), 'neighbourhood', 'Kintélé', 'landmark', 'À 200 m du stade')
  )), 'envoyee', 'Un repère texte seul est accepté sans coordonnées');
select pg_temp.qui('e1000000-0000-4000-8000-0000000000a1');
select is((select status::text from public.decide_page_proposal('e1500000-0000-4000-8000-000000000021', 1, 'accepter', null)), 'acceptee',
  'NTanova accepte le repère texte seul');
reset role;
select is((select position is null and landmark = 'À 200 m du stade' from public.campuses where id = 'e1200000-0000-4000-8000-000000000003'),
  true, 'Le repère texte seul n''invente aucune coordonnée');

-- 7. Validation galerie (> 12 photos et chemin hors périmètre) -------------------------------------------------------------

set local role authenticated;
select pg_temp.qui('e1000000-0000-4000-8000-0000000000b2');
select throws_ok($$select * from public.submit_page_proposal(
    'e1500000-0000-4000-8000-000000000031',
    'e1200000-0000-4000-8000-000000000001',
    'medias_site',
    pg_temp.base('e1200000-0000-4000-8000-000000000001', 'medias_site'),
    '{"cover_change":{"action":"remplacer","storage_path":"propositions/e1200000-0000-4000-8000-000000000002/volee.webp","mime":"image/webp","subject":"batiment","no_children_confirmed":true}}'::jsonb
  )$$, '42501', null, 'Une image déposée pour un autre site est refusée');

select throws_ok($$select * from public.submit_page_proposal(
    'e1500000-0000-4000-8000-000000000032',
    'e1200000-0000-4000-8000-000000000001',
    'medias_site',
    pg_temp.base('e1200000-0000-4000-8000-000000000001', 'medias_site'),
    jsonb_build_object('gallery_items', (select jsonb_agg(jsonb_build_object('kind', 'nouveau', 'storage_path', 'propositions/e1200000-0000-4000-8000-000000000001/g' || n || '.webp', 'mime', 'image/webp', 'subject', 'cour', 'no_children_confirmed', true)) from generate_series(1, 13) n))
  )$$, '22023', null, 'Plus de 12 photos en galerie sont refusées');

-- 8. Retrait urgent prioritaire (même avec proposition ordinaire ouverte) -------------------------------------------------

reset role;
select set_config('ed1.gal_id', (select id::text from public.campus_media where campus_id = 'e1200000-0000-4000-8000-000000000001' and kind = 'gallery' limit 1), true);
set local role authenticated;
select pg_temp.qui('e1000000-0000-4000-8000-0000000000b1');
select is((select status::text from public.submit_page_proposal(
    'e1500000-0000-4000-8000-000000000041',
    'e1200000-0000-4000-8000-000000000001',
    'medias_site',
    pg_temp.base('e1200000-0000-4000-8000-000000000001', 'medias_site'),
    '{"cover_change":{"action":"retirer"}}'::jsonb
  )), 'envoyee', 'Proposition ordinaire ouverte sur les photos');

-- Puis un retrait urgent sur la même rubrique : passe en priorité !
select is((select status::text from public.submit_page_proposal_urgent(
    'e1500000-0000-4000-8000-000000000042',
    'e1200000-0000-4000-8000-000000000001',
    'medias_site',
    pg_temp.base('e1200000-0000-4000-8000-000000000001', 'medias_site'),
    jsonb_build_object('urgent_remove_media_id', current_setting('ed1.gal_id')),
    'Retirer cette photo de la cour suite à la demande d''un parent.'
  )), 'envoyee', 'Le retrait urgent passe même si une proposition ordinaire est ouverte');

-- Un faux retrait urgent (qui ajoute une image au lieu d'en retirer) est refusé
select throws_ok($$select * from public.submit_page_proposal_urgent(
    'e1500000-0000-4000-8000-000000000043',
    'e1200000-0000-4000-8000-000000000002',
    'medias_site',
    pg_temp.base('e1200000-0000-4000-8000-000000000002', 'medias_site'),
    '{"cover_change":{"action":"remplacer","storage_path":"propositions/e1200000-0000-4000-8000-000000000002/new.webp","mime":"image/webp","subject":"batiment","no_children_confirmed":true}}'::jsonb,
    'Ajout déguisé'
  )$$, '22023', null, 'Le retrait urgent refuse tout ajout déguisé');

-- NTanova voit le retrait urgent EN PREMIER dans la file à relire
select pg_temp.qui('e1000000-0000-4000-8000-0000000000a1');
select is((select proposal_id::text || '|' || is_urgent::text from public.admin_page_proposals('a_traiter') limit 1),
  'e1500000-0000-4000-8000-000000000042|true', 'Le retrait urgent remonte en tête de file dans Corrections');

-- Retrait du logo commun (action = retirer)
select pg_temp.qui('e1000000-0000-4000-8000-0000000000b1');
select is((select status::text from public.submit_page_proposal(
    'e1500000-0000-4000-8000-000000000051',
    'e1200000-0000-4000-8000-000000000001',
    'logo',
    pg_temp.base('e1200000-0000-4000-8000-000000000001', 'logo'),
    '{"action":"retirer"}'::jsonb
  )), 'envoyee', 'Rose peut aussi proposer le retrait complet du logo');
select pg_temp.qui('e1000000-0000-4000-8000-0000000000a1');
select is((select status::text from public.decide_page_proposal('e1500000-0000-4000-8000-000000000051', 1, 'accepter', null)), 'acceptee',
  'NTanova accepte le retrait du logo');
reset role;
select is((select count(*)::int from public.campus_media where institution_id = 'e1100000-0000-4000-8000-000000000001' and kind = 'logo'), 0,
  'Le logo commun a bien été retiré');

select * from finish();
rollback;
