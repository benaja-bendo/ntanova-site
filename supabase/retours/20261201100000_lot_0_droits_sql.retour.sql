-- Retour arrière de `20261201100000_lot_0_droits_sql.sql` (lot 0, volet 2, ticket 248). Hors du dossier des migrations :
-- il ne s'applique qu'à la main, sur ordre, après une sauvegarde, puis
--   pnpm exec supabase migration repair --status reverted 20261201100000 --linked
-- pour que la migration puisse être rejouée plus tard.
--
-- Il rend la lecture publique de `campuses`, la vue d'avant (avec `sign_phone`), les règles d'avant, la recherche sans
-- filtre écrit, les gardes et `contact_received` d'avant. Le code du site n'a pas à revenir en arrière : l'adaptateur lit
-- `signboard_phone` et, à défaut, `sign_phone`.
--
-- Il GARDE, volontairement : la RLS sur les six tables de `prive` et le retrait du droit d'exécution des deux fonctions de
-- déclencheur. Aucun rôle de l'API n'avait accès à ces objets ; le propriétaire passe outre la RLS : rien ne peut en
-- dépendre.

begin;

-- Les gardes et `contact_received` d'avant.
create or replace function public.contact_received(p_submission uuid) returns boolean
language sql stable security definer set search_path = '' as $$
  select exists (select 1 from prive.direction_contacts c where c.submission_id = p_submission);
$$;
create or replace function public.exiger_admin() returns void
language plpgsql stable set search_path = '' as $$
begin
  if not (
    public.est_admin()
    or current_user = 'postgres'
    or pg_has_role(current_user, 'pg_database_owner', 'member')
  ) then
    raise exception 'Réservé à l''administration.' using errcode = '42501';
  end if;
end;
$$;
create or replace function public.exiger_admin_session() returns void
language plpgsql stable security invoker set search_path = '' as $$
begin
  if not (
    public.est_admin()
    or (
      (session_user = 'postgres' or pg_has_role(session_user, 'pg_database_owner', 'member'))
      and coalesce(nullif(current_setting('role', true), 'none'), session_user) = session_user
    )
  ) then
    raise exception 'Réservé à l''administration.' using errcode = '42501';
  end if;
end;
$$;
drop function prive.session_de_maintenance();

-- `campuses` relue par tous, pour ses lignes publiées.
grant select on table public.campuses to anon;
create policy "Tout le monde lit les campus publiés" on public.campuses
  for select to anon, authenticated using (publication = 'publiee');

alter policy "Effectifs des écoles publiées" on public.campus_class_sizes
  using (exists (select 1 from public.campuses c where c.id = campus_class_sizes.campus_id and c.publication = 'publiee'));
alter policy "Tout le monde lit les cycles des campus publiés" on public.campus_cycles
  using (exists (select 1 from public.campuses c where c.id = campus_cycles.campus_id and c.publication = 'publiee'));
alter policy "Inscriptions des écoles publiées" on public.campus_enrollment_deadlines
  using (exists (select 1 from public.campuses c
                 where c.id = campus_enrollment_deadlines.campus_id and c.publication = 'publiee' and c.trashed_at is null));
alter policy "Équipements des écoles publiées" on public.campus_facts
  using (exists (select 1 from public.campuses c where c.id = campus_facts.campus_id and c.publication = 'publiee'));
alter policy "Frais confirmés des écoles publiées" on public.campus_fees
  using (confirmed_on is not null
         and exists (select 1 from public.campuses c where c.id = campus_fees.campus_id and c.publication = 'publiee'));
alter policy "Places annoncées depuis moins de 30 jours, écoles publiées" on public.campus_openings
  using (expires_on >= (current_timestamp at time zone 'Africa/Brazzaville')::date
         and exists (select 1 from public.campuses c where c.id = campus_openings.campus_id and c.publication = 'publiee'));
alter policy "Tout le monde lit les formations des campus publiés" on public.campus_programs
  using (exists (select 1 from public.campus_cycles cc join public.campuses c on c.id = cc.campus_id
                 where cc.id = campus_programs.campus_cycle_id and c.publication = 'publiee'));
alter policy "Tout le monde lit les institutions qui ont un campus publié" on public.institutions
  using (exists (select 1 from public.campuses c where c.institution_id = institutions.id and c.publication = 'publiee'));
drop function public.campus_publie(uuid);
drop function public.campus_cycle_publie(uuid);
drop function public.institution_publiee(uuid);

-- Les vues d'avant, avec les droits du visiteur.
alter view public.public_campus_cycles reset (security_barrier);
alter view public.public_campus_cycles set (security_invoker = true);
alter view public.public_institution_sites reset (security_barrier);
alter view public.public_institution_sites set (security_invoker = true);

drop view public.public_campuses;
create view public.public_campuses with (security_invoker = true) as
select
  c.id, c.institution_id, i.name as institution_name, c.label, i.kind, c.slug, c.division_id, d.path::text as division_path,
  (select array_agg(a.slug::text order by a.level) from public.geo_divisions a where d.path operator(extensions.<@) a.path) as division_slugs,
  (select array_agg(a.name order by a.level) from public.geo_divisions a where d.path operator(extensions.<@) a.path) as division_names,
  c.neighbourhood, c.landmark, c.sign_phone,
  extensions.st_y(c.position) as latitude, extensions.st_x(c.position) as longitude,
  c.verification_state, c.verified_on, c.curriculum_note, c.surveyed_at, c.located_at, c.origin, c.updated_at,
  c.public_phone, c.public_phone_agreed_on, c.school_declared_on, c.public_number,
  i.acronym as institution_acronym, i.founded_year, i.website_url,
  c.shifts::text[] as shifts, c.teaching_languages::text[] as teaching_languages, c.profile_declared_on, c.profile_source,
  sp.public_number as same_place_number,
  case when sp.id is not null then coalesce(spi.name || ' — ' || sp.label, spi.name) end as same_place_name
from public.campuses c
join public.institutions i on i.id = c.institution_id
join public.geo_divisions d on d.id = c.division_id
left join public.campuses sp on sp.id = c.same_place_as_campus_id and sp.publication = 'publiee' and sp.trashed_at is null
left join public.institutions spi on spi.id = sp.institution_id
where c.publication = 'publiee';
revoke all on table public.public_campuses from public, anon, authenticated, service_role;
grant select on table public.public_campuses to anon, authenticated;

-- La recherche d'avant : invocateur, filtrée par la règle de ligne (sans `c.publication = 'publiee'` écrit).
alter function public.search_campuses(text, public.niveau, public.bac_track, public.diploma_kind, text, public.study_rhythm,
  text, double precision, double precision, integer, integer) security invoker;
-- Le filtre écrit reste dans le corps : il ne rend que le publié, ce que la règle de ligne rendait au public. Seule
-- l'administration y voyait aussi le reste ; aucun écran ne l'appelle.

commit;
