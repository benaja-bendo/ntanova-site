-- #316. Présenter une intention la remet en queue, sans la clore ni changer son rang.
-- Les ouvertes avant migration passent d'abord, dans leur ordre historique.
alter table prive.publication_intentions add column tour bigint not null default 0;
create sequence prive.tour_publication owned by prive.publication_intentions.tour;
revoke all on sequence prive.tour_publication from public, anon, authenticated, service_role;
alter table prive.publication_intentions alter column tour set default nextval('prive.tour_publication');

create index publication_file on prive.publication_intentions (tour, created_at, id)
  where state = 'a_faire';
create index publication_retraits on prive.publication_intentions (tour, created_at, id)
  where state = 'a_faire' and genre = 'retrait';

create or replace function public.read_publication_intentions(p_jeton text)
returns table (id uuid, public_number integer, rang bigint, genre text, shifts_revision uuid)
language plpgsql security definer set search_path = '' as $$
begin
  perform prive.exiger_releve_publication(p_jeton);
  -- Dix retraits prioritaires au plus, puis les plus anciens toutes catégories
  -- confondues. Même un flux continu de retraits laisse avancer la file commune.
  return query
    with prioritaires as (
      select i.id, i.genre, i.tour, i.created_at from prive.publication_intentions i
      where i.state = 'a_faire' and i.genre = 'retrait'
      order by i.tour, i.created_at, i.id limit 10
    ), commun as (
      select i.id, i.genre, i.tour, i.created_at from prive.publication_intentions i
      where i.state = 'a_faire'
      order by i.tour, i.created_at, i.id limit 20
    ), lot as (
      select i.* from (select * from prioritaires union select * from commun) i
      order by (i.genre = 'retrait') desc, i.tour, i.created_at, i.id limit 20
    ), presentes as (
      update prive.publication_intentions i set tour = default
      from lot l where i.id = l.id and i.state = 'a_faire'
      returning i.id, i.public_number, i.rang, i.genre, i.shifts_revision
    )
    select p.* from presentes p join lot l on l.id = p.id
    order by (l.genre = 'retrait') desc, l.tour, l.created_at, l.id;
end;
$$;
