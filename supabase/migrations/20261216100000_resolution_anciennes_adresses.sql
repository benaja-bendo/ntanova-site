-- Ticket 316 (lot 3b, V4) : résolution SQL durable et minimale des anciennes adresses d'écoles (F4, F5, B1, B2, B3).
--
-- Principes (sans nouvelle table, sans nouvelle RPC, sans chaîne de manifestes, sans inventer de date de publication) :
--   1. Droit de publication / renvoi : seules une école actuellement publiée (`publication = 'publiee'`) ou un doublon
--      fusionné (`retirement_reason = 'doublon'`) AVEC preuve de publication antérieure (`published_at is not null` ou
--      `trashed_from = 'publiee'` ou sa preuve conservée) vers une cible actuellement publiée (un seul saut) peuvent autoriser un renvoi public
--      (`public_campus_address_resolutions` et `public_campus_redirects`). Une fusion administrative interne d'un brouillon
--      ou d'une fiche prête jamais publiée reste autorisée en admin, mais ne crée aucune redirection ni exposition publique.
--   2. Interdiction de réattribution : toute école historiquement publiée ou retirée dont la publication antérieure est
--      incertaine (y compris un campus inséré directement `publiee` puis retiré avant migration avec `published_at is null`,
--      hors mise à la corbeille directement depuis `brouillon`/`prete`) bloque la réattribution de ses adresses géographiques
--      à une autre école, sans jamais exposer le campus retiré ni autoriser un renvoi.
--   3. Absence de droit de publication : les fiches `brouillon`/`prete` jamais publiées (et la corbeille issue directement
--      de `brouillon`/`prete`) ne publient rien et ne bloquent pas les écoles publiées.
--
-- Aucune mutation rétroactive de `campuses.published_at` n'est effectuée à la migration.
-- Retour arrière : `supabase/retours/20261216100000_resolution_anciennes_adresses.retour.sql`.

-- B3 : restore_campus efface trashed_from. Conserver la preuve, sans dater la publication
-- ni modifier updated_at. Ce témoin seul ne donne jamais droit à un renvoi.
alter table public.campuses add column if not exists was_published_before_trash boolean not null default false;
alter table public.campuses disable trigger campuses_avant_modification;
update public.campuses set was_published_before_trash = true
where trashed_from = 'publiee' and published_at is null and not was_published_before_trash;
alter table public.campuses enable trigger campuses_avant_modification;

-- 1. Index ciblés pour la résolution à la visite en O(1) par `lookup_slug` ------------------------------------------------

create index if not exists campuses_slug_idx on public.campuses (slug);
create index if not exists campus_former_addresses_slug_idx on public.campus_former_addresses (slug);

-- 2. Garantir `published_at` dès l'insertion `publiee` ou au départ de `publiee` (sans inventer de date rétroactive) ------

create function prive.horodatage_publication() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  if tg_op = 'INSERT' then
    if new.publication = 'publiee' and new.published_at is null then
      new.published_at := now();
    end if;
  elsif old.publication = 'publiee' and new.published_at is null then
    new.published_at := coalesce(old.published_at, now());
  end if;
  return new;
end;
$$;
revoke all on function prive.horodatage_publication() from public, anon, authenticated, service_role;

create trigger campuses_horodatage_publication
before insert or update of publication on public.campuses
for each row execute function prive.horodatage_publication();

-- 3. Ne pas polluer `campus_former_addresses` avec des renommages faits uniquement avant première publication -------------

create or replace function public.remember_campus_address() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  -- Une école « à situer » (sans division) ou jamais publiée (brouillon/prête sans `published_at`, ou corbeille issue
  -- directement de brouillon/prête) n'avait pas d'adresse publique à conserver. Une école publiée, déjà publiée ou retirée
  -- d'antécédent incertain conserve ses anciennes adresses (uniquement pour empêcher une réattribution si non prouvée).
  if old.division_id is not null
     and (old.publication = 'publiee'
          or old.published_at is not null
          or old.trashed_from = 'publiee' or old.was_published_before_trash
          or (old.publication = 'retiree'
              and coalesce(old.trashed_from, 'retiree') not in ('brouillon', 'prete')))
     and (new.slug is distinct from old.slug or new.division_id is distinct from old.division_id) then
    insert into public.campus_former_addresses (campus_id, slug, division_id)
    values (old.id, old.slug, old.division_id)
    on conflict do nothing;
  end if;
  return null;
end;
$$;
revoke all on function public.remember_campus_address() from public, anon, authenticated, service_role;

-- 4. Empêcher `delete_division` d'effacer silencieusement `campus_former_addresses` par cascade --------------------------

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
  select count(*)::integer into n from public.campus_former_addresses f where f.division_id = p_division;
  if n > 0 then
    raise exception '« % » figure dans % ancienne(s) adresse(s) d''école : une zone liée à un historique public ne se supprime pas.', d.name, n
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
revoke all on function public.delete_division(uuid) from public, anon, authenticated, service_role;
grant execute on function public.delete_division(uuid) to authenticated;

-- 5. Durcir `public_campus_redirects` : une fusion sans publication antérieure prouvée ne crée jamais de redirection ------

create or replace view public.public_campus_redirects
  with (security_invoker = false, security_barrier = true) as
select dd.path::text as from_division_path, e.slug as from_slug,
       dg.path::text as to_division_path, g.slug as to_slug,
       e.public_number as from_number, g.public_number as to_number
from public.campuses e
join public.geo_divisions dd on dd.id = e.division_id
join public.campuses g on g.id = e.replaced_by_campus_id and g.publication = 'publiee'
join public.geo_divisions dg on dg.id = g.division_id
where e.publication = 'retiree'
  and e.retirement_reason = 'doublon'
  and (e.published_at is not null or e.trashed_from = 'publiee' or e.was_published_before_trash);

comment on view public.public_campus_redirects is
  'Doublons fusionnés ayant été effectivement publiés auparavant, vers une école actuellement publiée (un seul saut).';

-- 6. La vue publique des décisions de résolution --------------------------------------------------------------------------

create view public.public_campus_address_resolutions with (security_barrier = true) as
with divisions_addr as materialized (
  select
    d.id,
    a.base_addr,
    case
      when split_part(a.base_addr, '/', 1) = 'congo'
       and split_part(a.base_addr, '/', 2) = 'pointe-noire'
       and split_part(a.base_addr, '/', 3) in ('tie-tie', 'ngoyo')
      then split_part(a.base_addr, '/', 3)
    end as short_prefix
  from public.geo_divisions d
  cross join lateral (
    select regexp_replace(translate(d.path::text, '_.', '-/'), '(^|/)([^/]+)(/\2)+(?=/|$)', '\1\2', 'g') as base_addr
  ) a
)
-- Branche 1 : formes géographiques (longues `/ecoles/congo/.../<slug>/` et historiques `tie-tie/<slug>`, `ngoyo/<slug>`).
-- Un renvoi n'est émis que si :
--   (a) au moins une occurrence a le droit prouvé de publier/renvoyer (`authorized_target_id is not null`) ;
--   (b) AUCUNE occurrence historiquement publiée ou d'antécédent incertain ne bloque la réattribution (`blocker_target_id is not null`) ;
--   (c) toutes les occurrences convergent vers la MÊME école actuellement publiée (`count(distinct blocker_target_id) = 1`).
select
  fg.address_path,
  'geographique'::text as kind,
  fg.lookup_slug,
  min(fg.target_number) as target_number,
  min(fg.target_slug) as target_slug
from (
  select
    o.slug as lookup_slug,
    v.forme as address_path,
    o.authorized_target_id,
    o.blocker_target_id,
    o.target_number,
    o.target_slug
  from (
    select
      c.slug::text as slug,
      c.division_id,
      case
        when c.publication = 'publiee' then c.id
        when c.publication = 'retiree'
         and c.retirement_reason = 'doublon'
         and (c.published_at is not null or c.trashed_from = 'publiee' or c.was_published_before_trash)
         and g.id is not null
        then g.id
      end as authorized_target_id,
      case
        when c.publication = 'publiee' then c.id
        when c.publication = 'retiree' and c.retirement_reason = 'doublon' and g.id is not null then g.id
      end as blocker_target_id,
      case
        when c.publication = 'publiee' then c.public_number
        when c.publication = 'retiree'
         and c.retirement_reason = 'doublon'
         and (c.published_at is not null or c.trashed_from = 'publiee' or c.was_published_before_trash)
         and g.id is not null
        then g.public_number
      end as target_number,
      case
        when c.publication = 'publiee' then c.slug::text
        when c.publication = 'retiree'
         and c.retirement_reason = 'doublon'
         and (c.published_at is not null or c.trashed_from = 'publiee' or c.was_published_before_trash)
         and g.id is not null
        then g.slug::text
      end as target_slug
    from public.campuses c
    left join public.campuses g on g.id = c.replaced_by_campus_id and g.publication = 'publiee'
    where c.division_id is not null
      and (c.publication = 'publiee'
           or c.published_at is not null
           or c.trashed_from = 'publiee' or c.was_published_before_trash
           or (c.publication = 'retiree'
               and coalesce(c.trashed_from, 'retiree') not in ('brouillon', 'prete')))
    union all
    select
      f.slug,
      f.division_id,
      case
        when c.publication = 'publiee' then c.id
        when c.publication = 'retiree'
         and c.retirement_reason = 'doublon'
         and (c.published_at is not null or c.trashed_from = 'publiee' or c.was_published_before_trash)
         and g.id is not null
        then g.id
      end as authorized_target_id,
      case
        when c.publication = 'publiee' then c.id
        when c.publication = 'retiree' and c.retirement_reason = 'doublon' and g.id is not null then g.id
      end as blocker_target_id,
      case
        when c.publication = 'publiee' then c.public_number
        when c.publication = 'retiree'
         and c.retirement_reason = 'doublon'
         and (c.published_at is not null or c.trashed_from = 'publiee' or c.was_published_before_trash)
         and g.id is not null
        then g.public_number
      end as target_number,
      case
        when c.publication = 'publiee' then c.slug::text
        when c.publication = 'retiree'
         and c.retirement_reason = 'doublon'
         and (c.published_at is not null or c.trashed_from = 'publiee' or c.was_published_before_trash)
         and g.id is not null
        then g.slug::text
      end as target_slug
    from public.campus_former_addresses f
    join public.campuses c on c.id = f.campus_id
    left join public.campuses g on g.id = c.replaced_by_campus_id and g.publication = 'publiee'
    where c.publication = 'publiee'
       or c.published_at is not null
       or c.trashed_from = 'publiee' or c.was_published_before_trash
       or (c.publication = 'retiree'
           and coalesce(c.trashed_from, 'retiree') not in ('brouillon', 'prete'))
  ) o
  join divisions_addr da on da.id = o.division_id
  cross join lateral (
    values
      (da.base_addr || '/' || o.slug),
      (case when da.short_prefix is not null then da.short_prefix || '/' || o.slug end)
  ) v(forme)
  where v.forme is not null
) fg
group by fg.lookup_slug, fg.address_path
having bool_or(fg.authorized_target_id is not null)
   and bool_and(fg.blocker_target_id is not null)
   and count(distinct fg.blocker_target_id) = 1

union all

-- Branche 2 : formes numérotées (`<slug>-<numero>`) : anciens noms d'une école publiée (distincts de son nom courant) et
-- dernier nom + noms antérieurs d'un doublon fusionné directement vers une école actuellement publiée, uniquement avec preuve
-- de publication antérieure du doublon.
select distinct
  n.address_path,
  'numerotee'::text as kind,
  n.lookup_slug,
  n.target_number,
  n.target_slug
from (
  select
    c.slug::text || '-' || c.public_number::text as address_path,
    c.slug::text as lookup_slug,
    g.public_number as target_number,
    g.slug::text as target_slug
  from public.campuses c
  join public.campuses g on g.id = c.replaced_by_campus_id and g.publication = 'publiee'
  where c.division_id is not null
    and c.publication = 'retiree'
    and c.retirement_reason = 'doublon'
    and (c.published_at is not null or c.trashed_from = 'publiee' or c.was_published_before_trash)
  union all
  select
    f.slug || '-' || c.public_number::text as address_path,
    f.slug as lookup_slug,
    coalesce(g.public_number, c.public_number) as target_number,
    coalesce(g.slug::text, c.slug::text) as target_slug
  from public.campus_former_addresses f
  join public.campuses c on c.id = f.campus_id
  left join public.campuses g
    on c.publication = 'retiree'
   and c.retirement_reason = 'doublon'
   and (c.published_at is not null or c.trashed_from = 'publiee' or c.was_published_before_trash)
   and g.id = c.replaced_by_campus_id
   and g.publication = 'publiee'
  where (c.publication = 'publiee' and f.slug <> c.slug::text)
     or g.id is not null
) n;

comment on view public.public_campus_address_resolutions is
  'Ticket 316 (V4) : résolutions publiques non ambiguës des anciennes adresses d''écoles vers une cible actuellement publiée. Aucun campus retiré, aucun brouillon ni aucune fusion sans publication antérieure prouvée n''y figure.';

revoke all on table public.public_campus_address_resolutions from public, anon, authenticated, service_role;
grant select on table public.public_campus_address_resolutions to anon, authenticated;
