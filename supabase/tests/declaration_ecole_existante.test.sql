begin;
create extension if not exists pgtap with schema extensions;
select plan(26);
select public.register_relay('00000000-0000-4000-8000-0000000000e1','google-declaration-existante-admin','[Admin]');
select public.register_relay('00000000-0000-4000-8000-0000000000e2','google-declaration-existante-relais','[Relais]');
insert into prive.admins(id) values('00000000-0000-4000-8000-0000000000e1');
create temporary table resultat (nom text, id uuid);grant all on resultat to authenticated, anon;
create function pg_temp.entree(p_name text) returns jsonb language sql as $$
select jsonb_build_object('name',p_name,'campuses',jsonb_build_array(jsonb_build_object('division',null,'cycles',jsonb_build_array('superieur'))));
$$;
-- Trois fiches ajoutées par NTanova (origine « admin »), que le test fait passer à « import » et « field » en propriétaire.
set local role authenticated;
select set_config('request.jwt.claims','{"sub":"00000000-0000-4000-8000-0000000000e1","role":"authenticated"}',true);
insert into resultat select '[Ajoutée]', (public.create_catalog_entry(pg_temp.entree('[Ajoutée par NTanova]'),'admin')->'campus_ids'->>0)::uuid;
insert into resultat select '[Importée]', (public.create_catalog_entry(pg_temp.entree('[Importée]'),'admin')->'campus_ids'->>0)::uuid;
insert into resultat select '[Relevée]', (public.create_catalog_entry(pg_temp.entree('[Relevée par un relais]'),'admin')->'campus_ids'->>0)::uuid;
reset role;
update public.campuses set origin='import' where id=(select id from resultat where nom='[Importée]');
update public.campuses set origin='field' where id=(select id from resultat where nom='[Relevée]');

set local role anon;
select throws_ok($$select public.record_school_declaration((select id from resultat where nom='[Ajoutée]'),current_date,true)$$,'42501',null,'Un visiteur ne déclare pas au nom d’une école');
reset role;
set local role authenticated;
select set_config('request.jwt.claims','{"sub":"00000000-0000-4000-8000-0000000000e2","role":"authenticated"}',true);
select throws_ok($$select public.record_school_declaration((select id from resultat where nom='[Ajoutée]'),current_date,true)$$,'42501',null,'Un relais ne déclare pas au nom d’une école');
select set_config('request.jwt.claims','{"sub":"00000000-0000-4000-8000-0000000000e1","role":"authenticated"}',true);
select throws_ok($$select public.record_school_declaration((select id from resultat where nom='[Ajoutée]'),null,true)$$,'22023',null,'Date obligatoire');
select throws_ok($$select public.record_school_declaration((select id from resultat where nom='[Ajoutée]'),current_date+2,true)$$,'22023',null,'Date future refusée');
select throws_ok($$select public.record_school_declaration((select id from resultat where nom='[Ajoutée]'),current_date,false)$$,'22023',null,'Transmission explicite obligatoire');
select throws_ok($$select public.record_school_declaration((select id from resultat where nom='[Ajoutée]'),current_date,null)$$,'22023',null,'Confirmation nulle refusée');
select throws_ok($$select public.record_school_declaration('00000000-0000-4000-8000-0000000000ff',current_date,true)$$,'P0002',null,'Fiche inconnue refusée');
select throws_ok($$select public.record_school_declaration((select id from resultat where nom='[Relevée]'),current_date,true)$$,'22023',null,'Une fiche relevée par un relais n’est pas convertie');
reset role;
select is((select origin::text from public.campuses where id=(select id from resultat where nom='[Relevée]')),'field','Origine terrain intacte après le refus');
select is((select count(*)::int from prive.school_declarations),0,'Aucune trace avant un geste valide');

set local role authenticated;
select set_config('request.jwt.claims','{"sub":"00000000-0000-4000-8000-0000000000e1","role":"authenticated"}',true);
select lives_ok($$select public.record_school_declaration((select id from resultat where nom='[Ajoutée]'),current_date-3,true)$$,'L’administration déclare une fiche ajoutée par NTanova');
select lives_ok($$select public.record_school_declaration((select id from resultat where nom='[Importée]'),current_date,true)$$,'… et une fiche importée');
select throws_ok($$select public.record_school_declaration((select id from resultat where nom='[Ajoutée]'),current_date,true)$$,'22023',null,'Une fiche déjà déclarée ne se déclare pas deux fois');
select throws_ok($$update public.campuses set school_declared_on=current_date where id=(select id from resultat where nom='[Relevée]')$$,'42501',null,'Pas de déclaration par écriture directe');
select throws_ok($$select * from prive.school_declarations$$,'42501',null,'Historique privé même pour les lectures API admin');
reset role;

select is((select origin::text from public.campuses where id=(select id from resultat where nom='[Ajoutée]')),'school','Origine école posée');
select is((select school_declared_on from public.campuses where id=(select id from resultat where nom='[Ajoutée]')),current_date-3,'Date de déclaration conservée, non réécrite par le second appel');
select is((select origin::text from public.campuses where id=(select id from resultat where nom='[Importée]')),'school','Une fiche importée devient déclarée');
select is((select publication::text from public.campuses where id=(select id from resultat where nom='[Ajoutée]')),'brouillon','Aucune publication automatique');
select ok((select surveyed_at is null and verified_on is null and verification_state::text <> 'verifiee' from public.campuses where id=(select id from resultat where nom='[Ajoutée]')),'Aucun passage ni badge « Confirmée » inventé');
select is((select count(*)::int from prive.school_declarations),2,'Deux déclarations tracées, aucune pour le refus');
select is((select recorded_by from prive.school_declarations where campus_id=(select id from resultat where nom='[Ajoutée]')),'00000000-0000-4000-8000-0000000000e1'::uuid,'Auteur privé enregistré');
select is((select declared_on from prive.school_declarations where campus_id=(select id from resultat where nom='[Ajoutée]')),current_date-3,'Date de la preuve conservée');
select is((select count(*)::int from public.campuses where origin='field' and id=(select id from resultat where nom='[Relevée]')),1,'La fiche relevée reste relevée');

-- Publique seulement après publication, comme à la création.
set local role anon;
select is((select count(*)::int from public.public_campuses where origin='school'),0,'Une déclaration non publiée reste privée');
reset role;
update public.campuses set division_id=(select id from public.geo_divisions where level=3 limit 1),publication='publiee' where id=(select id from resultat where nom='[Ajoutée]');
set local role anon;
select is((select school_declared_on from public.public_campuses where origin='school'),current_date-3,'Date accessible après publication seulement');
reset role;
select * from finish();rollback;
