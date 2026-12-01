-- Lot 0, volet 2 sur 3 (ticket 248, 01/12/2026) : les droits SQL.
--
-- 1. RLS sur les six tables de `prive` qui n'en avaient pas. Aucune règle : seul leur propriétaire (les fonctions
--    `security definer`) y touche, comme avant ; un droit donné un jour par erreur à un rôle de l'API n'ouvrirait rien.
-- 2. `campuses` n'est plus lisible par l'API, sauf par l'administration (sa règle de ligne). Le public lit une projection
--    explicite, `public_campuses`, sans `located_by` ni le numéro d'enseigne brut. Les règles des tables publiques qui
--    regardaient `campuses` (cycles, formations, frais…) passent par deux fonctions qui ne disent que « publiée ou non ».
--    Le numéro d'enseigne reste un repli (décision du fondateur du 01/12/2026) : `signboard_phone`, seulement quand
--    l'école n'a pas de contact autorisé, exactement ce que la fiche montre déjà ; `public_phone_on_signboard` dit si le
--    contact autorisé est aussi celui de l'enseigne (la note « Également lu sur l'enseigne »). Le retrait du contact
--    retire aussi sa copie sur l'enseigne pour éviter que le même numéro réapparaisse aussitôt en repli.
-- 3. `contact_received` ne répond qu'à qui peut lire le relevé : l'administration et le relais qui l'a envoyé (la règle de
--    lecture de `field_submissions`), ou la maintenance du propriétaire.
-- 4. La maintenance SQL du propriétaire a un seul chemin, `prive.session_de_maintenance()`, qu'aucun rôle de l'API
--    n'exécute ; `exiger_admin()` rejoint `exiger_admin_session()` : une seule règle d'administration, qui ne dépend plus
--    du rôle courant (le propriétaire, dans une fonction `security definer`). Le MFA (`aal2`) viendra au volet 3, dans
--    `est_admin()`, que les règles de ligne, le stockage et ces gardes appellent tous.
--
-- Ordre de livraison : le code qui lit `signboard_phone` (et tolère encore `sign_phone`) d'abord, puis cette migration,
-- puis une construction. Retour arrière : `supabase/retours/20261201100000_lot_0_droits_sql.retour.sql`, à la main.

-- 1. RLS partout dans `prive` ------------------------------------------------------------------------------------------

alter table prive.campus_admission_history enable row level security;
alter table prive.campus_media_history enable row level security;
alter table prive.post_agreements enable row level security;
alter table prive.program_detail_history enable row level security;
alter table prive.relay_identity enable row level security;
alter table prive.school_profile_history enable row level security;

-- 2. `campuses` fermée au public -------------------------------------------------------------------------------------

-- « Publiée ou non », et rien d'autre : de quoi écrire les règles des tables publiques sans lire `campuses`.
create function public.campus_publie(p_campus uuid) returns boolean
language sql stable security definer set search_path = '' as $$
  select exists (select 1 from public.campuses c where c.id = p_campus and c.publication = 'publiee');
$$;
create function public.campus_cycle_publie(p_cycle uuid) returns boolean
language sql stable security definer set search_path = '' as $$
  select exists (
    select 1 from public.campus_cycles cc join public.campuses c on c.id = cc.campus_id
    where cc.id = p_cycle and c.publication = 'publiee'
  );
$$;
create function public.institution_publiee(p_institution uuid) returns boolean
language sql stable security definer set search_path = '' as $$
  select exists (select 1 from public.campuses c where c.institution_id = p_institution and c.publication = 'publiee');
$$;
revoke all on function public.campus_publie(uuid) from public, anon, authenticated, service_role;
revoke all on function public.campus_cycle_publie(uuid) from public, anon, authenticated, service_role;
revoke all on function public.institution_publiee(uuid) from public, anon, authenticated, service_role;
grant execute on function public.campus_publie(uuid) to anon, authenticated;
grant execute on function public.campus_cycle_publie(uuid) to anon, authenticated;
grant execute on function public.institution_publiee(uuid) to anon, authenticated;

-- Une école dans la corbeille est `retiree` (contrainte `campuses_corbeille_coherente`) : « publiée » suffit partout.
alter policy "Effectifs des écoles publiées" on public.campus_class_sizes
  using (public.campus_publie(campus_id));
alter policy "Tout le monde lit les cycles des campus publiés" on public.campus_cycles
  using (public.campus_publie(campus_id));
alter policy "Inscriptions des écoles publiées" on public.campus_enrollment_deadlines
  using (public.campus_publie(campus_id));
alter policy "Équipements des écoles publiées" on public.campus_facts
  using (public.campus_publie(campus_id));
alter policy "Frais confirmés des écoles publiées" on public.campus_fees
  using (confirmed_on is not null and public.campus_publie(campus_id));
alter policy "Places annoncées depuis moins de 30 jours, écoles publiées" on public.campus_openings
  using (expires_on >= (current_timestamp at time zone 'Africa/Brazzaville')::date and public.campus_publie(campus_id));
alter policy "Tout le monde lit les formations des campus publiés" on public.campus_programs
  using (public.campus_cycle_publie(campus_cycle_id));
alter policy "Tout le monde lit les institutions qui ont un campus publié" on public.institutions
  using (public.institution_publiee(id));

-- Plus personne ne lit la table par l'API, sauf l'administration (« L'administration gère les campus »).
drop policy "Tout le monde lit les campus publiés" on public.campuses;
revoke all on table public.campuses from anon;

-- La projection publique : ses lignes et ses colonnes sont choisies ici, et non plus par la règle de ligne de `campuses`
-- (vue du propriétaire, en `security_barrier`, comme les autres vues publiques). Mêmes colonnes et même ordre qu'avant,
-- sauf `sign_phone`, remplacé à la fin par le repli explicite.
drop view public.public_campuses;
create view public.public_campuses with (security_barrier = true) as
select
  c.id,
  c.institution_id,
  i.name as institution_name,
  c.label,
  i.kind,
  c.slug,
  c.division_id,
  d.path::text as division_path,
  (select array_agg(a.slug::text order by a.level)
     from public.geo_divisions a where d.path operator(extensions.<@) a.path) as division_slugs,
  (select array_agg(a.name order by a.level)
     from public.geo_divisions a where d.path operator(extensions.<@) a.path) as division_names,
  c.neighbourhood,
  c.landmark,
  extensions.st_y(c.position) as latitude,
  extensions.st_x(c.position) as longitude,
  c.verification_state,
  c.verified_on,
  c.curriculum_note,
  c.surveyed_at,
  c.located_at,
  c.origin,
  c.updated_at,
  c.public_phone,
  c.public_phone_agreed_on,
  c.school_declared_on,
  c.public_number,
  i.acronym as institution_acronym,
  i.founded_year,
  i.website_url,
  c.shifts::text[] as shifts,
  c.teaching_languages::text[] as teaching_languages,
  c.profile_declared_on,
  c.profile_source,
  sp.public_number as same_place_number,
  case when sp.id is not null then coalesce(spi.name || ' — ' || sp.label, spi.name) end as same_place_name,
  -- Le repli : le numéro de l'enseigne, contrôlé sur la photo, seulement quand l'école n'a pas donné le sien.
  case when c.public_phone is null then c.sign_phone end as signboard_phone,
  (c.public_phone is not null and c.public_phone = c.sign_phone) as public_phone_on_signboard
from public.campuses c
join public.institutions i on i.id = c.institution_id
join public.geo_divisions d on d.id = c.division_id
left join public.campuses sp
  on sp.id = c.same_place_as_campus_id and sp.publication = 'publiee' and sp.trashed_at is null
left join public.institutions spi on spi.id = sp.institution_id
where c.publication = 'publiee';
revoke all on table public.public_campuses from public, anon, authenticated, service_role;
grant select on table public.public_campuses to anon, authenticated;

-- Retirer le même numéro des deux champs publiables en une seule écriture. Un numéro d'enseigne différent reste un repli.
create or replace function public.set_school_public_contact(
  p_campus uuid, p_phone public.telephone, p_agreed_on date,
  p_role public.fonction_direction, p_channel text
) returns void language plpgsql security definer set search_path = '' as $$
begin
  perform public.exiger_admin_session();
  if p_phone is null then
    if p_agreed_on is not null or p_role is not null or p_channel is not null then
      raise exception 'Le retrait ne contient aucun nouvel accord.' using errcode = '22023';
    end if;
  elsif p_agreed_on is null or p_agreed_on > (current_timestamp at time zone 'Africa/Brazzaville')::date
    or p_role is null or p_channel is null or p_channel not in ('whatsapp', 'appel', 'sur_place', 'autre', 'fondateur')
    or (p_phone like '242%' and length(p_phone) <> 12) then
    raise exception 'Numéro, date réelle, fonction et canal de l’accord de publication sont requis.' using errcode = '22023';
  end if;
  update public.campuses
  set public_phone = p_phone,
      public_phone_agreed_on = p_agreed_on,
      sign_phone = case when p_phone is null and sign_phone = public_phone then null else sign_phone end,
      updated_at = now()
  where id = p_campus;
  if not found then raise exception 'École introuvable.' using errcode = 'P0002'; end if;
  insert into prive.public_contact_agreements(campus_id, phone, agreed_on, agreed_role, channel, recorded_by)
    values(p_campus, p_phone, p_agreed_on, p_role, p_channel, public.current_user_id());
end;
$$;

-- Les deux autres vues publiques qui lisaient `campuses` avec les droits du visiteur : même filtre, écrit dans la vue.
alter view public.public_campus_cycles reset (security_invoker);
alter view public.public_campus_cycles set (security_barrier = true);
alter view public.public_institution_sites reset (security_invoker);
alter view public.public_institution_sites set (security_barrier = true);

-- La recherche du catalogue : les écoles publiées, pour tout appelant (elle s'appuyait sur la règle de ligne).
create or replace function public.search_campuses(
  p_query text default null,
  p_cycle public.niveau default null,
  p_bac_track public.bac_track default null,
  p_diploma public.diploma_kind default null,
  p_domain text default null,
  p_rhythm public.study_rhythm default null,
  p_division_path text default null,
  p_near_latitude double precision default null,
  p_near_longitude double precision default null,
  p_radius_m integer default null,
  p_limit integer default 50
)
returns table (
  campus_id uuid, institution_id uuid, name text, label text, kind text, division_path text, neighbourhood text,
  landmark text, latitude double precision, longitude double precision, distance_m double precision, score real
)
language plpgsql stable security definer set search_path = '' as $$
declare
  v_query text := public.norm_text(nullif(btrim(p_query), ''));
  v_near extensions.geography;
  v_root extensions.ltree := nullif(btrim(p_division_path), '')::extensions.ltree;
  v_with_program boolean := (p_bac_track is not null or p_diploma is not null or p_domain is not null or p_rhythm is not null);
begin
  if (p_near_latitude is null) <> (p_near_longitude is null) then
    raise exception 'La latitude et la longitude vont ensemble.' using errcode = '22023';
  end if;
  if p_near_latitude is not null then
    v_near := extensions.st_setsrid(extensions.st_makepoint(p_near_longitude, p_near_latitude), 4326)::extensions.geography;
  end if;

  return query
  select c.id, i.id, i.name, c.label, i.kind::text, d.path::text, c.neighbourhood, c.landmark,
         extensions.st_y(c.position), extensions.st_x(c.position),
         case when v_near is not null and c.position is not null
              then extensions.st_distance(c.position::extensions.geography, v_near) end,
         case when v_query is not null then greatest(
           extensions.similarity(public.norm_text(i.name), v_query),
           extensions.similarity(public.norm_text(coalesce(c.landmark, '')), v_query),
           extensions.similarity(public.norm_text(coalesce(c.neighbourhood, '')), v_query)
         ) end
  from public.campuses c
  join public.institutions i on i.id = c.institution_id
  left join public.geo_divisions d on d.id = c.division_id
  where c.publication = 'publiee'
    and (v_query is null
         or public.norm_text(i.name) like '%' || v_query || '%'
         or public.norm_text(coalesce(c.landmark, '')) like '%' || v_query || '%'
         or public.norm_text(coalesce(c.neighbourhood, '')) like '%' || v_query || '%'
         or public.norm_text(i.name) operator(extensions.%) v_query)
    and (p_cycle is null or exists (
          select 1 from public.campus_cycles cc where cc.campus_id = c.id and cc.cycle = p_cycle))
    and (not v_with_program or exists (
          select 1
          from public.campus_cycles cc
          join public.campus_programs p on p.campus_cycle_id = cc.id
          left join public.education_domains ed on ed.id = p.domain_id
          where cc.campus_id = c.id
            and (p_cycle is null or cc.cycle = p_cycle)
            and (p_bac_track is null or p.bac_track = p_bac_track
                 or (length(p_bac_track) = 1 and p.bac_track like p_bac_track || '%'))
            and (p_diploma is null or p.diploma = p_diploma)
            and (p_domain is null or ed.slug = p_domain)
            and (p_rhythm is null or p_rhythm = any (p.rhythms))))
    and (v_root is null or d.path operator(extensions.<@) v_root)
    and (v_near is null or p_radius_m is null
         or (c.position is not null and extensions.st_dwithin(c.position::extensions.geography, v_near, p_radius_m)))
  order by
    case when v_near is not null and c.position is not null
         then extensions.st_distance(c.position::extensions.geography, v_near) end nulls last,
    case when v_query is not null then
      greatest(extensions.similarity(public.norm_text(i.name), v_query),
               extensions.similarity(public.norm_text(coalesce(c.landmark, '')), v_query)) end desc nulls last,
    i.name
  limit least(greatest(coalesce(p_limit, 50), 1), 500);
end;
$$;

-- 4. Un seul chemin pour la maintenance du propriétaire, une seule règle d'administration ------------------------------

-- La personne connectée à la base elle-même (`postgres`, l'éditeur SQL, une migration), sans rôle pris par `set role`,
-- et hors d'une requête de l'API (PostgREST pose `request.method` à chaque requête). Par l'API, `session_user` est
-- `authenticator` et le rôle est `anon`, `authenticated` ou `service_role` : jamais vrai. Dans `prive`, et exécutable par
-- aucun rôle de l'API.
create function prive.session_de_maintenance() returns boolean
language sql stable set search_path = '' as $$
  select (session_user = 'postgres' or pg_has_role(session_user, 'pg_database_owner', 'member'))
    and coalesce(nullif(current_setting('role', true), 'none'), session_user::text) = session_user::text
    and nullif(current_setting('request.method', true), '') is null;
$$;
revoke all on function prive.session_de_maintenance() from public, anon, authenticated, service_role;

-- `security definer` pour atteindre `prive` quel que soit l'appelant ; `session_user` et le réglage `role` ne changent
-- pas dans une telle fonction, seul `current_user` change, et il n'est plus regardé.
create or replace function public.exiger_admin_session() returns void
language plpgsql stable security definer set search_path = '' as $$
begin
  if not (public.est_admin() or prive.session_de_maintenance()) then
    raise exception 'Réservé à l''administration.' using errcode = '42501';
  end if;
end;
$$;

-- L'ancienne garde des fonctions « invoker » regardait `current_user = 'postgres'` : vrai pour tout appelant dès qu'une
-- fonction `security definer` l'aurait appelée. Elle rejoint la règle de la session.
create or replace function public.exiger_admin() returns void
language plpgsql stable set search_path = '' as $$
begin
  perform public.exiger_admin_session();
end;
$$;

-- 3. `contact_received` bornée --------------------------------------------------------------------------------------

-- Même périmètre que la lecture du relevé (`field_submissions`) : l'administration, le relais qui l'a envoyé ; sinon la
-- seule maintenance. Un relevé inconnu et le relevé d'un autre se refusent de la même façon (rien à deviner).
create or replace function public.contact_received(p_submission uuid) returns boolean
language plpgsql stable security definer set search_path = '' as $$
begin
  if not (
    public.est_admin()
    or exists (
      select 1 from public.field_submissions s
      where s.id = p_submission and s.relay_id = (select public.current_user_id())
    )
  ) then
    perform public.exiger_admin_session();
  end if;
  return exists (select 1 from prive.direction_contacts c where c.submission_id = p_submission);
end;
$$;

-- Deux fonctions de déclencheur de `prive` gardaient le droit d'exécution donné à tous par défaut. Un déclencheur ne vérifie
-- ce droit qu'à sa création : le retirer ne change rien aux écritures, et plus aucune fonction de `prive` n'est
-- exécutable par un rôle de l'API.
revoke all on function prive.garder_frais_formation() from public, anon, authenticated, service_role;
revoke all on function prive.source_de_la_position() from public, anon, authenticated, service_role;
