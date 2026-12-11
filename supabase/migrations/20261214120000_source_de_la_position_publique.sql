-- La fiche publique dit d'où vient la position et de quand elle date (décision du fondateur du 11/12/2026, piste B).
--
-- Ce que cette migration fait : une colonne de plus à la fin de `public.public_campuses` (`position_source` : `relais`, `ecole`,
-- `carte_en_ligne`, ou nulle quand la source n'a jamais été dite). Rien d'autre : aucune donnée n'est touchée, la date de la
-- position (`located_at`) est déjà dans la vue, et la définition ci-dessous reprend celle de `20261211100000` à l'identique.
--
-- Elle abroge et remplace, pour la fiche publique seulement, la décision du 20/11/2026 (« Le site public n'en montre rien »,
-- `20261120180000`). La position garde sa règle : jamais inventée, et sans position, pas d'épingle.

create or replace view public.public_campuses with (security_barrier = true) as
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
  ct.public_phone,
  ct.public_phone_agreed_on,
  c.school_declared_on,
  c.public_number,
  i.acronym as institution_acronym,
  i.founded_year,
  i.website_url,
  coalesce(h.shifts::text[], '{}'::text[]) as shifts,
  c.teaching_languages::text[] as teaching_languages,
  c.profile_declared_on,
  c.profile_source,
  sp.public_number as same_place_number,
  case when sp.id is not null then coalesce(spi.name || ' — ' || sp.label, spi.name) end as same_place_name,
  case when ct.public_phone is null then c.sign_phone end as signboard_phone,
  (ct.public_phone is not null and ct.public_phone = c.sign_phone) as public_phone_on_signboard,
  h.revision as shifts_revision,
  e.revision as facts_revision,
  coalesce(e.facts, '[]'::jsonb) as facts,
  case when c.verification_state = 'verifiee' and c.trashed_at is null then m.revision end as statement_revision,
  case when c.verification_state = 'verifiee' and c.trashed_at is null then m.body end as statement_body,
  case when c.verification_state = 'verifiee' and c.trashed_at is null then m.stated_on end as statement_stated_on,
  ct.revision as contact_revision,
  coalesce(ct.deadlines, '[]'::jsonb) as contact_deadlines,
  case when i.facebook_public then i.facebook_url end as facebook_url,
  coalesce(vr.revisions, '{}'::jsonb) as vitrine_revisions,
  c.show_openings_public,
  c.show_class_sizes_public,
  c.position_source
from public.campuses c
join public.institutions i on i.id = c.institution_id
join public.geo_divisions d on d.id = c.division_id
left join public.campuses sp
  on sp.id = c.same_place_as_campus_id and sp.publication = 'publiee' and sp.trashed_at is null
left join public.institutions spi on spi.id = sp.institution_id
left join prive.horaires_a_publier h on h.campus_id = c.id
left join prive.equipements_a_publier e on e.campus_id = c.id
left join prive.mot_a_publier m on m.institution_id = c.institution_id
left join prive.contact_a_publier ct on ct.campus_id = c.id
left join prive.vitrine_revisions_a_publier vr on vr.campus_id = c.id
where c.publication = 'publiee';

revoke all on table public.public_campuses from public, anon, authenticated, service_role;
grant select on table public.public_campuses to anon, authenticated;

comment on column public.campuses.position_source is
  'D''où vient la position : un relais (avec son relevé), l''école, une carte en ligne ; nulle : pas dit. Lue par l''administration et, depuis le 11/12/2026, par la fiche publique (`public_campuses`), avec la date `located_at`.';
