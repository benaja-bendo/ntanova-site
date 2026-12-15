-- #316. Laisser les intentions ouvertes simule aussi une réponse perdue après le commit.
begin;
select plan(8);
select prive.regler_releve_publication(repeat('x', 40));
delete from prive.publication_intentions;
insert into prive.publication_intentions(public_number, rang, genre)
select n, 1, case when n = 41 then 'publication' else 'retablissement' end
from generate_series(1, 41) n order by n;

create function pg_temp.lire() returns integer[] language sql as $$
  select array(select public_number from public.read_publication_intentions(repeat('x', 40)))
$$;
select is(pg_temp.lire(), array(select generate_series(1, 20)), 'Premier lot borné');
select is(pg_temp.lire(), array(select generate_series(21, 40)), 'Vingt pannes ne bloquent pas le lot suivant');
select is((pg_temp.lire())[1], 41, 'La page d’école saine passe après quarante pannes');
select is((select count(*) from prive.publication_intentions where state = 'a_faire'), 41::bigint,
  'La présentation ne vaut jamais accusé');

select prive.noter_publication(41, 'retrait', null);
select is((pg_temp.lire())[1], 41, 'Le retrait passe devant les reprises');
select public.close_publication_intention(repeat('x', 40),
  (select id from prive.publication_intentions where public_number = 41 and rang = 1), 'faite');
select is((select state from prive.publication_intentions where public_number = 41 and rang = 2),
  'a_faire', 'Un ancien accusé laisse intacte la nouvelle décision');

delete from prive.publication_intentions;
select prive.noter_publication(1, 'publication', null);
insert into prive.publication_intentions(public_number, rang, genre)
select n, 1, 'retrait' from generate_series(2, 31) n order by n;
select is((pg_temp.lire())[20], 1, 'Les retraits passent en premier sans affamer une publication');
select ok(not has_sequence_privilege('anon', 'prive.tour_publication', 'usage'),
  'Le visiteur ne peut pas faire avancer directement le tour');
select * from finish();
rollback;
