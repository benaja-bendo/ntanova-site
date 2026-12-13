-- Ticket 311 : l'intention naît avec la décision, dans sa transaction ; une seule ouverte par fiche ; relevé fermé sans jeton.
begin;
select plan(18);

insert into public.institutions (id, name, kind) values ('e9000000-0000-4000-8000-000000000001', '[Exemple] Intentions', 'privee');
insert into public.campuses (id, institution_id, division_id, publication, slug, origin)
  values ('b9000000-0000-4000-8000-000000000001', 'e9000000-0000-4000-8000-000000000001',
          -- Un quartier du référentiel livré par les migrations.
          (select id from public.geo_divisions order by level desc, slug limit 1), 'brouillon', 'exemple-intentions-311', 'admin');
create temp view vues as
  select i.rang, i.genre, i.state from prive.publication_intentions i
  join public.campuses c on c.public_number = i.public_number
  where c.id = 'b9000000-0000-4000-8000-000000000001' order by i.rang;
create function pg_temp.publication(p text) returns void language sql as $$
  update public.campuses set publication = p::public.publication,
    retired_at = case when p = 'retiree' then now() end,
    retirement_reason = case when p = 'retiree' then 'demande_ecole'::public.motif_retrait end
  where id = 'b9000000-0000-4000-8000-000000000001' $$;

select pg_temp.publication('publiee');
select is((select count(*)::int from vues), 0, 'Une première publication attend la construction');
update public.campuses set shifts = '{matin}', shifts_source = 'ecole', shifts_declared_on = current_date where id = 'b9000000-0000-4000-8000-000000000001';
select results_eq('select rang, genre, state from vues', $$ values (1::bigint, 'publication', 'a_faire') $$,
  'Des horaires qui changent : une intention dans la même transaction');
update public.campuses set landmark = 'Près du test' where id = 'b9000000-0000-4000-8000-000000000001';
select is((select count(*)::int from vues), 1, 'Une autre rubrique n''en crée pas');
select pg_temp.publication('retiree');
select results_eq('select rang, genre, state from vues',
  $$ values (1::bigint, 'publication', 'depassee'), (2::bigint, 'retrait', 'a_faire') $$, 'Le retrait remplace l''ouverte');
select pg_temp.publication('publiee');
update public.campuses set shifts = '{soir}', shifts_source = 'ecole', shifts_declared_on = current_date where id = 'b9000000-0000-4000-8000-000000000001';
select is((select genre from vues where state = 'a_faire'), 'retablissement',
  'Un rétablissement pas encore traité ne devient pas une simple publication');

savepoint refus;
update public.campuses set shifts = '{journee}', shifts_source = 'ecole', shifts_declared_on = current_date where id = 'b9000000-0000-4000-8000-000000000001';
rollback to savepoint refus;
select is((select max(rang) from vues), 4::bigint, 'Une écriture annulée ne laisse aucune intention');

select throws_ok($$ select * from public.read_publication_intentions('x') $$, '42501', 'Relevé fermé.', 'Fermé sans jeton');
select throws_ok($$ select prive.regler_releve_publication('court') $$, '22023', null, 'Un jeton court est refusé');
select prive.regler_releve_publication('jeton-de-recette-0123456789-0123456789');
select throws_ok($$ select * from public.read_publication_intentions('un-autre-jeton') $$, '42501', 'Relevé fermé.', 'Mauvais jeton');
select results_eq(
  $$ select rang, genre from public.read_publication_intentions('jeton-de-recette-0123456789-0123456789') $$,
  $$ values (4::bigint, 'retablissement') $$, 'Le relevé ne rend que l''ouverte');
select is((select shifts_revision from public.read_publication_intentions('jeton-de-recette-0123456789-0123456789')),
  (select shifts_revision from public.campuses where id = 'b9000000-0000-4000-8000-000000000001'),
  'Le relevé transmet la révision exacte de la décision');
select public.close_publication_intention('jeton-de-recette-0123456789-0123456789',
  (select id from prive.publication_intentions where state = 'a_faire'), 'abandonnee', 'base');
select results_eq('select rang, genre, state from vues where rang = 4',
  $$ values (4::bigint, 'retablissement', 'abandonnee') $$, 'Un abandon reste visible');
select is((select error_code from prive.publication_intentions where state = 'abandonnee'), 'base', 'Avec son code, sans texte libre');
select prive.relancer_publication((select public_number from public.campuses where id = 'b9000000-0000-4000-8000-000000000001'));
select is((select rang from vues where state = 'a_faire'), 5::bigint, 'Relancée : une intention neuve');

select ok(not has_table_privilege('anon', 'prive.publication_intentions', 'select'), 'Table fermée au visiteur');
select ok(not has_function_privilege('authenticated', 'public.read_publication_intentions(text)', 'execute'),
  'Aucun compte ne lit le relevé');
delete from public.campuses where id = 'b9000000-0000-4000-8000-000000000001';
select is((select genre from prive.publication_intentions where state = 'a_faire'), 'retrait', 'Un site effacé est un retrait');
select is((select count(*)::int from prive.publication_intentions where state = 'a_faire'), 1, 'Une seule ouverte par fiche');

select * from finish();
rollback;
