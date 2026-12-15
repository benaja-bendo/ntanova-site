create or replace function public.read_publication_intentions(p_jeton text)
returns table (id uuid, public_number integer, rang bigint, genre text, shifts_revision uuid)
language plpgsql security definer set search_path = '' as $$
begin
  perform prive.exiger_releve_publication(p_jeton);
  return query select i.id, i.public_number, i.rang, i.genre, i.shifts_revision from prive.publication_intentions i
    where i.state = 'a_faire' order by i.created_at, i.id limit 20;
end;
$$;
alter table prive.publication_intentions drop column tour;
