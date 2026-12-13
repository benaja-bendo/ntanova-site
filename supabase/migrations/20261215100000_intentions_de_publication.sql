-- Ticket 311 (essai) : l'intention de publier s'écrit avec la décision, dans la même transaction. La publication ciblée la
-- relève ensuite jusqu'à l'avoir close : une coupure entre la décision et l'envoi, ou un accusé perdu, ne perd rien.
-- Additive. Sans jeton réglé, personne ne peut lire ni clore : la génération reste fermée et rien ne change pour le site.
-- Retour : supabase/retours/20261215100000_intentions_de_publication.retour.sql.

create table prive.publication_intentions (
  id uuid primary key default gen_random_uuid(),
  public_number integer not null,
  -- L'ordre de ce site à la source : pris sous le verrou de sa ligne, donc dans l'ordre des écritures.
  rang bigint not null,
  genre text not null check (genre in ('publication', 'retrait', 'retablissement')),
  shifts_revision uuid,
  created_at timestamptz not null default now(),
  state text not null default 'a_faire' check (state in ('a_faire', 'faite', 'depassee', 'abandonnee')),
  error_code text check (error_code in ('base', 'delai', 'ecriture', 'retiree_montree', 'calcul')),
  closed_at timestamptz,
  unique (public_number, rang)
);
comment on table prive.publication_intentions is
  'Ticket 311 : ce que la publication ciblée doit refaire. Une ligne ouverte au plus par fiche, la plus récente.';
create unique index publication_intentions_une_ouverte
  on prive.publication_intentions (public_number) where state = 'a_faire';
alter table prive.publication_intentions enable row level security;
revoke all on table prive.publication_intentions from public, anon, authenticated, service_role;

create table prive.publication_releve (
  unique_ligne boolean primary key default true check (unique_ligne),
  -- L'empreinte du jeton, jamais le jeton.
  empreinte bytea not null check (octet_length(empreinte) = 32),
  regle_le timestamptz not null default now()
);
alter table prive.publication_releve enable row level security;
revoke all on table prive.publication_releve from public, anon, authenticated, service_role;

-- La plus récente remplace l'ouverte : elle dit à elle seule l'état voulu. Un retrait ou un rétablissement pas encore
-- traité ne se réduit pas à une « publication » : elle reste un rétablissement, qui seul lève un retrait.
create function prive.noter_publication(p_numero integer, p_genre text, p_revision uuid) returns void
language plpgsql security definer set search_path = '' as $$
declare v_ouverte text;
begin
  update prive.publication_intentions set state = 'depassee', closed_at = now()
  where public_number = p_numero and state = 'a_faire'
  returning genre into v_ouverte;
  insert into prive.publication_intentions (public_number, rang, genre, shifts_revision)
  select p_numero, coalesce(max(i.rang), 0) + 1,
         case when p_genre = 'publication' and v_ouverte in ('retrait', 'retablissement') then 'retablissement' else p_genre end,
         p_revision
  from prive.publication_intentions i where i.public_number = p_numero;
end;
$$;
revoke all on function prive.noter_publication(integer, text, uuid) from public, anon, authenticated, service_role;

create function prive.intention_de_publication() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  if tg_op = 'DELETE' then
    if old.publication = 'publiee' or exists (
      select 1 from prive.publication_intentions where public_number = old.public_number) then
      perform prive.noter_publication(old.public_number, 'retrait', null);
    end if;
    return old;
  end if;
  if old.publication = 'publiee' and new.publication <> 'publiee' then
    perform prive.noter_publication(new.public_number, 'retrait', null);
  elsif old.publication <> 'publiee' and new.publication = 'publiee' then
    -- Une première publication attend la construction, comme aujourd'hui ; un retour après retrait doit le lever.
    if old.publication = 'retiree' or exists (
      select 1 from prive.publication_intentions where public_number = new.public_number) then
      perform prive.noter_publication(new.public_number, 'retablissement', new.shifts_revision);
    end if;
  elsif new.publication = 'publiee' and old.shifts_revision is distinct from new.shifts_revision then
    perform prive.noter_publication(new.public_number, 'publication', new.shifts_revision);
  end if;
  return new;
end;
$$;
revoke all on function prive.intention_de_publication() from public, anon, authenticated, service_role;

-- `shifts_revision` est posée par un déclencheur « avant » : on compare les lignes, sans « update of ».
create trigger campuses_intention_de_publication after update on public.campuses
  for each row when (old.publication is distinct from new.publication
                     or old.shifts_revision is distinct from new.shifts_revision)
  execute function prive.intention_de_publication();
create trigger campuses_intention_de_retrait after delete on public.campuses
  for each row execute function prive.intention_de_publication();

-- Le relevé. Appelé avec la clé publique, ouvert par le seul jeton ; ne rend que le numéro public, l'ordre, le genre et la
-- révision. Le jeton se règle par la maintenance : select prive.regler_releve_publication('<jeton long tiré au hasard>').
create function prive.regler_releve_publication(p_jeton text) returns void
language plpgsql security definer set search_path = '' as $$
begin
  if p_jeton is null then delete from prive.publication_releve; return; end if;
  if length(p_jeton) < 32 then raise exception 'Jeton trop court (32 signes au moins).' using errcode = '22023'; end if;
  insert into prive.publication_releve (empreinte) values (sha256(convert_to(p_jeton, 'UTF8')))
  on conflict (unique_ligne) do update set empreinte = excluded.empreinte, regle_le = now();
end;
$$;
revoke all on function prive.regler_releve_publication(text) from public, anon, authenticated, service_role;

create function prive.exiger_releve_publication(p_jeton text) returns void
language plpgsql stable security definer set search_path = '' as $$
begin
  if not exists (select 1 from prive.publication_releve r
                 where r.empreinte = sha256(convert_to(coalesce(p_jeton, ''), 'UTF8'))) then
    raise exception 'Relevé fermé.' using errcode = '42501';
  end if;
end;
$$;
revoke all on function prive.exiger_releve_publication(text) from public, anon, authenticated, service_role;

create function public.read_publication_intentions(p_jeton text)
returns table (id uuid, public_number integer, rang bigint, genre text, shifts_revision uuid)
language plpgsql security definer set search_path = '' as $$
begin
  perform prive.exiger_releve_publication(p_jeton);
  return query select i.id, i.public_number, i.rang, i.genre, i.shifts_revision from prive.publication_intentions i
    where i.state = 'a_faire' order by i.created_at, i.id limit 20;
end;
$$;

-- L'accusé. Rejouable ; sans effet sur une intention déjà close ou remplacée.
create function public.close_publication_intention(p_jeton text, p_id uuid, p_outcome text, p_error text default null)
returns void language plpgsql security definer set search_path = '' as $$
begin
  perform prive.exiger_releve_publication(p_jeton);
  if p_outcome is null or p_outcome not in ('faite', 'abandonnee') then
    raise exception 'Issue inconnue.' using errcode = '22023';
  end if;
  update prive.publication_intentions i
  set state = p_outcome, error_code = case when p_outcome = 'abandonnee' then p_error end, closed_at = now()
  where i.id = p_id and i.state = 'a_faire';
end;
$$;

revoke all on function public.read_publication_intentions(text) from public, anon, authenticated, service_role;
revoke all on function public.close_publication_intention(text, uuid, text, text) from public, anon, authenticated, service_role;
grant execute on function public.read_publication_intentions(text) to anon;
grant execute on function public.close_publication_intention(text, uuid, text, text) to anon;

-- Après un abandon (visible : state = 'abandonnee' et son code), la maintenance relance avec une intention neuve.
create function prive.relancer_publication(p_numero integer) returns void
language plpgsql security definer set search_path = '' as $$
declare v_genre text;
begin
  -- Même ordre de verrouillage que la décision : lire son état seulement après avoir pris la ligne.
  perform 1 from public.campuses where public_number = p_numero for update;
  select i.genre into v_genre from prive.publication_intentions i
  where i.public_number = p_numero order by i.rang desc limit 1;
  if not found then raise exception 'Aucune intention pour ce numéro.' using errcode = 'P0002'; end if;
  if not exists (select 1 from public.campuses c where c.public_number = p_numero and c.publication = 'publiee') then
    v_genre := 'retrait';
  elsif v_genre = 'retrait' then
    v_genre := 'retablissement';
  end if;
  perform prive.noter_publication(p_numero, v_genre,
    (select c.shifts_revision from public.campuses c where c.public_number = p_numero));
end;
$$;
revoke all on function prive.relancer_publication(integer) from public, anon, authenticated, service_role;
