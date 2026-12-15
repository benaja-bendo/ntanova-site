-- Retour arrière à la main de `20261216100000_resolution_anciennes_adresses.sql` (V4).
-- Garder campuses.was_published_before_trash : après restauration, c'est parfois la seule preuve.
-- La réapplication réutilise la colonne sans effacer les preuves déjà recueillies.
-- Aucune donnée d'école n'est supprimée : seuls la vue de résolution, les deux index, le déclencheur d'horodatage,
-- le durcissement de `public_campus_redirects` et les deux gardes ajoutées sont retirés. Revenir d'abord au code qui ne lit
-- pas `public_campus_address_resolutions`.
begin;

drop view if exists public.public_campus_address_resolutions;

-- Rétablissement exact de `public_campus_redirects` (`20261108120000_identifiant_des_ecoles.sql`).
create or replace view public.public_campus_redirects with (security_invoker = false) as
select dd.path::text as from_division_path, e.slug as from_slug,
       dg.path::text as to_division_path, g.slug as to_slug,
       e.public_number as from_number, g.public_number as to_number
from public.campuses e
join public.geo_divisions dd on dd.id = e.division_id
join public.campuses g on g.id = e.replaced_by_campus_id and g.publication = 'publiee'
join public.geo_divisions dg on dg.id = g.division_id
where e.publication = 'retiree' and e.retirement_reason = 'doublon';
alter view public.public_campus_redirects reset (security_barrier);

drop trigger if exists campuses_horodatage_publication on public.campuses;
drop function if exists prive.horodatage_publication();

drop index if exists public.campus_former_addresses_slug_idx;
drop index if exists public.campuses_slug_idx;

-- Rétablissement exact de `remember_campus_address()` (`20261108120000_identifiant_des_ecoles.sql`).
create or replace function public.remember_campus_address() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  -- Une école « à situer » n'avait pas encore d'adresse publique (pas de division) : rien à garder.
  if old.division_id is not null
     and (new.slug is distinct from old.slug or new.division_id is distinct from old.division_id) then
    insert into public.campus_former_addresses (campus_id, slug, division_id)
    values (old.id, old.slug, old.division_id)
    on conflict do nothing;
  end if;
  return null;
end;
$$;
revoke all on function public.remember_campus_address() from public, anon, authenticated;

-- Rétablissement exact de `delete_division(uuid)` (`20261107130100_renommer_et_supprimer_une_zone.sql`).
create or replace function public.delete_division(p_division uuid) returns void
language plpgsql security definer set search_path = '' as $$
declare
  d public.geo_divisions;
  n integer;
begin
  perform public.exiger_admin_session();

  select x.* into d from public.geo_divisions x where x.id = p_division for update;
  if not found then
    raise exception 'Zone introuvable.' using errcode = 'P0002';
  end if;
  if d.level = 0 then
    raise exception 'Un pays ne se supprime pas.' using errcode = '22023';
  end if;

  select count(*)::integer into n from public.geo_divisions c where c.parent_id = p_division;
  if n > 0 then
    raise exception '« % » contient encore % zone(s) : supprime ou garde-les d''abord.', d.name, n using errcode = '22023';
  end if;
  select count(*)::integer into n from public.campuses c where c.division_id = p_division;
  if n > 0 then
    raise exception '« % » contient % école(s), à la corbeille comprise : une zone qui a des écoles ne se supprime pas.', d.name, n
      using errcode = '22023';
  end if;
  select count(*)::integer into n from public.field_submissions s where s.division_id = p_division;
  if n > 0 then
    raise exception '« % » a % relevé(s) de relais : une zone qui en a ne se supprime pas.', d.name, n using errcode = '22023';
  end if;
  select count(*)::integer into n from public.lots l where l.geo_division_id = p_division;
  if n > 0 then
    raise exception '« % » a % lot(s) : une zone qui a un lot ne se supprime pas.', d.name, n using errcode = '22023';
  end if;
  if d.boundary is not null then
    raise exception '« % » a un contour dessiné : ce n''est pas une zone saisie par erreur, elle ne se supprime pas ici.', d.name
      using errcode = '22023';
  end if;
  if d.public_status is not null then
    raise exception '« % » est sur la carte du site : retire-la de la carte d''abord (« Aucun »).', d.name using errcode = '22023';
  end if;
  if d.open_for_fieldwork then
    raise exception '« % » est ouverte aux relais : ferme-la d''abord.', d.name using errcode = '22023';
  end if;

  delete from public.geo_divisions where id = p_division;
  insert into prive.erasures (what, by_user, note)
  values ('zone', (select public.current_user_id()), left(format('Zone supprimée : %s (%s).', d.name, d.path::text), 500));
end;
$$;
revoke all on function public.delete_division(uuid) from public, anon, authenticated;
grant execute on function public.delete_division(uuid) to authenticated;

commit;
