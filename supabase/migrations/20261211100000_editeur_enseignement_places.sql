-- Éditeur complet « Mon école → Ma page » — Lot 2 : Enseignement & vie scolaire (`enseignement`),
-- Places disponibles (expiration automatique à 30 jours) et Effectifs par classe (`places_effectifs`).
--
-- Ce que cette migration ajoute :
--   - `campuses.show_openings_public` et `campuses.show_class_sizes_public` (false par défaut : préserve
--     les données historiques saisies en admin jusqu'à accord explicite d'affichage public) ;
--   - les vues publiques `public_campus_openings` (opt-in + fenêtre 30 jours) et `public_campus_class_sizes` (opt-in) ;
--   - les deux rubriques `enseignement` et `places_effectifs` dans le circuit unifié (`page_proposals`,
--     `revisions_vitrine`, `my_campus_editor_state`, `submit_page_proposal`, `submit_page_proposal_batch`,
--     `decide_page_proposal`, `record_public_revision`) ;
--   - le contrôle des dépendances avant retrait d'un cycle (frais, formations supérieur, places, effectifs) ;
--   - des points d'extension propres (`prive.*_ext`) pour les lots 3 et 4 sans dupliquer les fonctions centrales.

-- 1. Opt-in public pour Places et Effectifs + vues publiques -----------------------------------------------------------------

alter table public.campuses
  add column show_openings_public boolean not null default false,
  add column show_class_sizes_public boolean not null default false;

comment on column public.campuses.show_openings_public is
  'Affiche publiquement les places disponibles annoncées depuis moins de 30 jours (désactivé par défaut).';
comment on column public.campuses.show_class_sizes_public is
  'Affiche publiquement les tranches d''effectifs par classe déclarées par l''école (désactivé par défaut).';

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
  c.show_class_sizes_public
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

create view public.public_campus_openings with (security_barrier = true) as
select
  o.id,
  o.campus_id,
  o.cycle,
  o.level_label,
  o.state,
  o.detail,
  o.said_on,
  o.expires_on
from public.campus_openings o
join public.campuses c on c.id = o.campus_id
where c.publication = 'publiee'
  and c.trashed_at is null
  and c.show_openings_public
  and o.expires_on >= (current_timestamp at time zone 'Africa/Brazzaville')::date;
comment on view public.public_campus_openings is
  'Places disponibles publiées : uniquement sur les fiches publiées avec affichage public activé et annoncées depuis moins de 30 jours.';
revoke all on table public.public_campus_openings from public, anon, authenticated, service_role;
grant select on table public.public_campus_openings to anon, authenticated;

create view public.public_campus_class_sizes with (security_barrier = true) as
select
  s.id,
  s.campus_id,
  s.cycle,
  s.level_label,
  s.band,
  s.detail,
  s.said_on
from public.campus_class_sizes s
join public.campuses c on c.id = s.campus_id
where c.publication = 'publiee'
  and c.trashed_at is null
  and c.show_class_sizes_public;
comment on view public.public_campus_class_sizes is
  'Tranches d''effectifs par classe publiées : uniquement sur les fiches publiées avec affichage public activé.';
revoke all on table public.public_campus_class_sizes from public, anon, authenticated, service_role;
grant select on table public.public_campus_class_sizes to anon, authenticated;

-- 2. Domaine des rubriques ---------------------------------------------------------------------------------------------------

alter domain public.rubrique_vitrine drop constraint rubrique_vitrine_check;
alter domain public.rubrique_vitrine add constraint rubrique_vitrine_check check (value in (
  'horaires', 'equipements', 'mot', 'contact',
  'identite_etablissement', 'identite_site', 'logo', 'medias_site', 'localisation',
  'enseignement', 'places_effectifs'
));

-- 3. Fonctions de lecture d'état (enseignement + places_effectifs) -----------------------------------------------------------

create function prive.enseignement_du_site(c public.campuses) returns jsonb
language sql stable set search_path = '' as $$
  select jsonb_build_object(
    'cycles', coalesce((
      select jsonb_agg(cc.cycle::text order by array_position(
        array['creche','maternelle','primaire','college','lycee','technique','superieur','autre_formation'], cc.cycle::text
      ))
      from public.campus_cycles cc
      where cc.campus_id = c.id
    ), '[]'::jsonb),
    'curriculum_note', c.curriculum_note,
    'teaching_languages', coalesce((
      select jsonb_agg(l::text order by l::text collate "C")
      from unnest(c.teaching_languages) l
    ), '[]'::jsonb),
    'series', coalesce((
      select jsonb_agg(jsonb_build_object(
        'cycle', cc.cycle::text,
        'title', p.title,
        'bac_track', p.bac_track::text,
        'diploma', p.diploma::text,
        'rhythms', coalesce((select jsonb_agg(r::text order by r::text collate "C") from unnest(p.rhythms) r), '[]'::jsonb)
      ) order by cc.cycle::text collate "C", coalesce(p.bac_track::text, '') collate "C", p.title collate "C")
      from public.campus_programs p
      join public.campus_cycles cc on cc.id = p.campus_cycle_id
      where cc.campus_id = c.id and cc.cycle in ('lycee', 'technique', 'autre_formation')
    ), '[]'::jsonb)
  );
$$;

create function prive.places_effectifs_du_site(c public.campuses) returns jsonb
language sql stable set search_path = '' as $$
  select jsonb_build_object(
    'show_openings_public', c.show_openings_public,
    'show_class_sizes_public', c.show_class_sizes_public,
    'openings', coalesce((
      select jsonb_agg(jsonb_build_object(
        'cycle', o.cycle::text,
        'level_label', o.level_label,
        'state', o.state::text,
        'detail', o.detail,
        'said_on', o.said_on::text,
        'expires_on', o.expires_on::text
      ) order by o.cycle::text collate "C", coalesce(o.level_label, '') collate "C")
      from public.campus_openings o
      where o.campus_id = c.id
    ), '[]'::jsonb),
    'class_sizes', coalesce((
      select jsonb_agg(jsonb_build_object(
        'cycle', s.cycle::text,
        'level_label', s.level_label,
        'band', s.band::text,
        'detail', s.detail,
        'said_on', s.said_on::text
      ) order by s.cycle::text collate "C", coalesce(s.level_label, '') collate "C")
      from public.campus_class_sizes s
      where s.campus_id = c.id
    ), '[]'::jsonb)
  );
$$;

-- 4. Normalisation, contrôle et application (enseignement + places_effectifs) ------------------------------------------------

create function prive.normaliser_enseignement(p_proposed jsonb) returns jsonb
language plpgsql immutable set search_path = '' as $$
declare
  v_cycles jsonb := '[]'::jsonb;
  v_langues jsonb := '[]'::jsonb;
  v_series jsonb := '[]'::jsonb;
  v_prog text;
  v_txt text;
  v_item jsonb;
  v_cycle text;
  v_titre text;
  v_track text;
  v_diplome text;
  v_rythmes jsonb;
  v_r text;
begin
  if p_proposed is null or jsonb_typeof(p_proposed) <> 'object'
     or exists (select 1 from jsonb_object_keys(p_proposed) k
                where k not in ('cycles', 'curriculum_note', 'teaching_languages', 'series')) then
    raise exception 'La proposition d''enseignement est mal formée.' using errcode = '22023';
  end if;

  if jsonb_typeof(p_proposed -> 'cycles') <> 'array' or jsonb_array_length(p_proposed -> 'cycles') = 0 then
    raise exception 'Choisissez au moins un niveau ou cycle enseigné.' using errcode = '22023';
  end if;
  for v_txt in select jsonb_array_elements_text(p_proposed -> 'cycles') loop
    begin
      perform v_txt::public.niveau;
    exception when check_violation then
      raise exception 'Cycle inconnu : %.', v_txt using errcode = '22023';
    end;
    v_cycles := v_cycles || to_jsonb(v_txt);
  end loop;
  select coalesce(jsonb_agg(x order by array_position(
    array['creche','maternelle','primaire','college','lycee','technique','superieur','autre_formation'], x
  )), '[]'::jsonb) into v_cycles
  from (select distinct x from jsonb_array_elements_text(v_cycles) x) s;

  v_prog := nullif(btrim(coalesce(p_proposed ->> 'curriculum_note', '')), '');
  if v_prog is not null and char_length(v_prog) > 200 then
    raise exception 'La précision de programme tient en 200 caractères au plus.' using errcode = '22023';
  end if;

  if coalesce(jsonb_typeof(p_proposed -> 'teaching_languages'), 'array') <> 'array' then
    raise exception 'Liste de langues invalide.' using errcode = '22023';
  end if;
  if jsonb_typeof(p_proposed -> 'teaching_languages') = 'array' then
    for v_txt in select jsonb_array_elements_text(p_proposed -> 'teaching_languages') loop
      begin
        perform v_txt::public.teaching_language;
      exception when check_violation then
        raise exception 'Langue inconnue : %.', v_txt using errcode = '22023';
      end;
      v_langues := v_langues || to_jsonb(v_txt);
    end loop;
    select coalesce(jsonb_agg(x order by x collate "C"), '[]'::jsonb) into v_langues
    from (select distinct x from jsonb_array_elements_text(v_langues) x) s;
  end if;

  if coalesce(jsonb_typeof(p_proposed -> 'series'), 'array') <> 'array' then
    raise exception 'Liste des séries invalide.' using errcode = '22023';
  end if;
  if jsonb_typeof(p_proposed -> 'series') = 'array' then
    if jsonb_array_length(p_proposed -> 'series') > 40 then
      raise exception 'Quarante séries au plus par site.' using errcode = '22023';
    end if;
    for v_item in select e from jsonb_array_elements(p_proposed -> 'series') e loop
      if jsonb_typeof(v_item) <> 'object' then
        raise exception 'Série mal formée.' using errcode = '22023';
      end if;
      v_cycle := btrim(coalesce(v_item ->> 'cycle', ''));
      if v_cycle not in ('lycee', 'technique', 'autre_formation') then
        raise exception 'Une série appartient au lycée, au technique ou à une autre formation.' using errcode = '22023';
      end if;
      if not (v_cycles ? v_cycle) then
        raise exception 'Ajoutez d''abord le cycle « % » pour déclarer une de ses séries.', v_cycle using errcode = '22023';
      end if;
      v_titre := nullif(btrim(coalesce(v_item ->> 'title', '')), '');
      if v_titre is null or char_length(v_titre) > 160 then
        raise exception 'Indiquez l''intitulé de chaque série (1 à 160 caractères).' using errcode = '22023';
      end if;
      v_track := nullif(btrim(coalesce(v_item ->> 'bac_track', '')), '');
      if v_track is not null then
        begin
          perform v_track::public.bac_track;
        exception when check_violation then
          raise exception 'Série du bac inconnue : %.', v_track using errcode = '22023';
        end;
      end if;
      v_diplome := nullif(btrim(coalesce(v_item ->> 'diploma', '')), '');
      if v_diplome is not null then
        begin
          perform v_diplome::public.diploma_kind;
        exception when check_violation then
          raise exception 'Diplôme inconnu : %.', v_diplome using errcode = '22023';
        end;
      end if;
      v_rythmes := '[]'::jsonb;
      if jsonb_typeof(v_item -> 'rhythms') = 'array' then
        for v_r in select jsonb_array_elements_text(v_item -> 'rhythms') loop
          begin
            perform v_r::public.study_rhythm;
          exception when check_violation then
            raise exception 'Rythme inconnu : %.', v_r using errcode = '22023';
          end;
          v_rythmes := v_rythmes || to_jsonb(v_r);
        end loop;
        select coalesce(jsonb_agg(x order by x collate "C"), '[]'::jsonb) into v_rythmes
        from (select distinct x from jsonb_array_elements_text(v_rythmes) x) s;
      end if;
      v_series := v_series || jsonb_build_object(
        'cycle', v_cycle,
        'title', v_titre,
        'bac_track', v_track,
        'diploma', v_diplome,
        'rhythms', v_rythmes
      );
    end loop;
    if jsonb_array_length(v_series) > 0 then
      if jsonb_array_length(v_series) <> (
        select count(distinct jsonb_build_array(e ->> 'cycle', lower(e ->> 'title')))
        from jsonb_array_elements(v_series) e
      ) then
        raise exception 'Une même série est proposée deux fois dans le même cycle.' using errcode = '22023';
      end if;
      select jsonb_agg(e order by e ->> 'cycle' collate "C", coalesce(e ->> 'bac_track', '') collate "C", e ->> 'title' collate "C")
      into v_series from jsonb_array_elements(v_series) e;
    end if;
  end if;

  return jsonb_build_object(
    'cycles', v_cycles,
    'curriculum_note', v_prog,
    'teaching_languages', v_langues,
    'series', v_series
  );
end;
$$;

create function prive.normaliser_places_effectifs(p_proposed jsonb) returns jsonb
language plpgsql immutable set search_path = '' as $$
declare
  v_show_o boolean;
  v_show_s boolean;
  v_openings jsonb := '[]'::jsonb;
  v_sizes jsonb := '[]'::jsonb;
  v_item jsonb;
  v_cycle text;
  v_label text;
  v_val text;
  v_detail text;
begin
  if p_proposed is null or jsonb_typeof(p_proposed) <> 'object'
     or exists (select 1 from jsonb_object_keys(p_proposed) k
                where k not in ('show_openings_public', 'show_class_sizes_public', 'openings', 'class_sizes')) then
    raise exception 'La proposition places et effectifs est mal formée.' using errcode = '22023';
  end if;
  v_show_o := coalesce((p_proposed ->> 'show_openings_public')::boolean, false);
  v_show_s := coalesce((p_proposed ->> 'show_class_sizes_public')::boolean, false);

  if coalesce(jsonb_typeof(p_proposed -> 'openings'), 'array') <> 'array' then
    raise exception 'Liste des places invalide.' using errcode = '22023';
  end if;
  if jsonb_typeof(p_proposed -> 'openings') = 'array' then
    if jsonb_array_length(p_proposed -> 'openings') > 30 then
      raise exception 'Trente lignes de places au plus par site.' using errcode = '22023';
    end if;
    for v_item in select e from jsonb_array_elements(p_proposed -> 'openings') e loop
      if jsonb_typeof(v_item) <> 'object' then
        raise exception 'Ligne de place mal formée.' using errcode = '22023';
      end if;
      v_cycle := btrim(coalesce(v_item ->> 'cycle', ''));
      begin perform v_cycle::public.niveau; exception when check_violation then
        raise exception 'Cycle inconnu : %.', v_cycle using errcode = '22023';
      end;
      v_label := nullif(btrim(coalesce(v_item ->> 'level_label', '')), '');
      if v_label is not null and char_length(v_label) > 40 then
        raise exception 'Le nom de classe tient en 40 caractères au plus.' using errcode = '22023';
      end if;
      v_val := btrim(coalesce(v_item ->> 'state', ''));
      begin perform v_val::public.opening_state; exception when check_violation then
        raise exception 'État de place inconnu : %.', v_val using errcode = '22023';
      end;
      v_detail := nullif(btrim(coalesce(v_item ->> 'detail', '')), '');
      if v_detail is not null and char_length(v_detail) > 120 then
        raise exception 'La précision sur les places tient en 120 caractères au plus.' using errcode = '22023';
      end if;
      if v_val = 'autre' and v_detail is null then
        raise exception 'Précisez la situation des places quand vous choisissez « autre ».' using errcode = '22023';
      end if;
      v_openings := v_openings || jsonb_build_object(
        'cycle', v_cycle, 'level_label', v_label, 'state', v_val, 'detail', v_detail
      );
    end loop;
    if jsonb_array_length(v_openings) > 0 then
      if jsonb_array_length(v_openings) <> (
        select count(distinct jsonb_build_array(e ->> 'cycle', coalesce(e ->> 'level_label', '')))
        from jsonb_array_elements(v_openings) e
      ) then
        raise exception 'Deux lignes de places visent la même classe.' using errcode = '22023';
      end if;
      select jsonb_agg(e order by e ->> 'cycle' collate "C", coalesce(e ->> 'level_label', '') collate "C")
      into v_openings from jsonb_array_elements(v_openings) e;
    end if;
  end if;

  if coalesce(jsonb_typeof(p_proposed -> 'class_sizes'), 'array') <> 'array' then
    raise exception 'Liste des effectifs invalide.' using errcode = '22023';
  end if;
  if jsonb_typeof(p_proposed -> 'class_sizes') = 'array' then
    if jsonb_array_length(p_proposed -> 'class_sizes') > 30 then
      raise exception 'Trente lignes d''effectifs au plus par site.' using errcode = '22023';
    end if;
    for v_item in select e from jsonb_array_elements(p_proposed -> 'class_sizes') e loop
      if jsonb_typeof(v_item) <> 'object' then
        raise exception 'Ligne d''effectif mal formée.' using errcode = '22023';
      end if;
      v_cycle := btrim(coalesce(v_item ->> 'cycle', ''));
      begin perform v_cycle::public.niveau; exception when check_violation then
        raise exception 'Cycle inconnu : %.', v_cycle using errcode = '22023';
      end;
      v_label := nullif(btrim(coalesce(v_item ->> 'level_label', '')), '');
      if v_label is not null and char_length(v_label) > 40 then
        raise exception 'Le nom de classe tient en 40 caractères au plus.' using errcode = '22023';
      end if;
      v_val := btrim(coalesce(v_item ->> 'band', ''));
      begin perform v_val::public.class_size_band; exception when check_violation then
        raise exception 'Tranche d''effectif inconnue : %.', v_val using errcode = '22023';
      end;
      v_detail := nullif(btrim(coalesce(v_item ->> 'detail', '')), '');
      if v_detail is not null and char_length(v_detail) > 120 then
        raise exception 'La précision sur l''effectif tient en 120 caractères au plus.' using errcode = '22023';
      end if;
      if v_val = 'autre' and v_detail is null then
        raise exception 'Précisez l''effectif quand vous choisissez « autre ».' using errcode = '22023';
      end if;
      v_sizes := v_sizes || jsonb_build_object(
        'cycle', v_cycle, 'level_label', v_label, 'band', v_val, 'detail', v_detail
      );
    end loop;
    if jsonb_array_length(v_sizes) > 0 then
      if jsonb_array_length(v_sizes) <> (
        select count(distinct jsonb_build_array(e ->> 'cycle', coalesce(e ->> 'level_label', '')))
        from jsonb_array_elements(v_sizes) e
      ) then
        raise exception 'Deux lignes d''effectifs visent la même classe.' using errcode = '22023';
      end if;
      select jsonb_agg(e order by e ->> 'cycle' collate "C", coalesce(e ->> 'level_label', '') collate "C")
      into v_sizes from jsonb_array_elements(v_sizes) e;
    end if;
  end if;

  return jsonb_build_object(
    'show_openings_public', v_show_o,
    'show_class_sizes_public', v_show_s,
    'openings', v_openings,
    'class_sizes', v_sizes
  );
end;
$$;

create function prive.appliquer_enseignement(p_campus uuid, p_proposed jsonb, p_jour date) returns void
language plpgsql volatile set search_path = '' as $$
declare
  v_cycles public.niveau[];
  v_langues public.teaching_language[];
  v_retire public.niveau;
  v_item jsonb;
  v_cycle_id uuid;
begin
  select array_agg(x::public.niveau) into v_cycles
  from jsonb_array_elements_text(p_proposed -> 'cycles') x;
  select coalesce(array_agg(x::public.teaching_language), '{}'::public.teaching_language[]) into v_langues
  from jsonb_array_elements_text(p_proposed -> 'teaching_languages') x;

  -- Contrôle des dépendances avant tout retrait d'un cycle existant.
  for v_retire in
    select cc.cycle from public.campus_cycles cc
    where cc.campus_id = p_campus and not (cc.cycle = any(v_cycles))
  loop
    if exists (select 1 from public.campus_fees f where f.campus_id = p_campus and f.cycle = v_retire) then
      raise exception 'Impossible de retirer le cycle « % » : des frais y sont encore rattachés.', v_retire using errcode = '22023';
    end if;
    if v_retire = 'superieur' and exists (
      select 1 from public.campus_programs p
      join public.campus_cycles cc on cc.id = p.campus_cycle_id
      where cc.campus_id = p_campus and cc.cycle = 'superieur'
    ) then
      raise exception 'Impossible de retirer le cycle « supérieur » : des formations du supérieur y sont encore rattachées.' using errcode = '22023';
    end if;
    if exists (select 1 from public.campus_openings o where o.campus_id = p_campus and o.cycle = v_retire) then
      raise exception 'Impossible de retirer le cycle « % » : des annonces de places y sont encore rattachées.', v_retire using errcode = '22023';
    end if;
    if exists (select 1 from public.campus_class_sizes s where s.campus_id = p_campus and s.cycle = v_retire) then
      raise exception 'Impossible de retirer le cycle « % » : des effectifs de classe y sont encore rattachés.', v_retire using errcode = '22023';
    end if;
  end loop;

  -- Ajouter les nouveaux cycles, retirer les cycles supprimés (sans dépendance).
  insert into public.campus_cycles (campus_id, cycle)
  select p_campus, x from unnest(v_cycles) x
  on conflict (campus_id, cycle) do nothing;

  delete from public.campus_cycles cc
  where cc.campus_id = p_campus and not (cc.cycle = any(v_cycles));

  -- Mettre à jour programme et langues sur le campus (provenance propre des langues).
  update public.campuses set
    curriculum_note = p_proposed ->> 'curriculum_note',
    teaching_languages = v_langues,
    languages_declared_on = case when cardinality(v_langues) > 0 then p_jour else null end,
    languages_source = case when cardinality(v_langues) > 0 then 'ecole' else null end,
    updated_at = now()
  where id = p_campus;

  -- Remplacer les séries lycée/technique/autre_formation (sans jamais toucher au cycle `superieur`).
  delete from public.campus_programs p
  using public.campus_cycles cc
  where p.campus_cycle_id = cc.id
    and cc.campus_id = p_campus
    and cc.cycle in ('lycee', 'technique', 'autre_formation');

  for v_item in select e from jsonb_array_elements(p_proposed -> 'series') e loop
    select cc.id into v_cycle_id
    from public.campus_cycles cc
    where cc.campus_id = p_campus and cc.cycle = (v_item ->> 'cycle')::public.niveau;
    if v_cycle_id is not null then
      insert into public.campus_programs (campus_cycle_id, title, bac_track, diploma, rhythms, origin)
      values (
        v_cycle_id,
        v_item ->> 'title',
        nullif(v_item ->> 'bac_track', '')::public.bac_track,
        nullif(v_item ->> 'diploma', '')::public.diploma_kind,
        coalesce((select array_agg(r::public.study_rhythm) from jsonb_array_elements_text(v_item -> 'rhythms') r), '{}'::public.study_rhythm[]),
        'school'
      );
    end if;
  end loop;
end;
$$;

create function prive.appliquer_places_effectifs(p_campus uuid, p_proposed jsonb, p_jour date) returns void
language plpgsql volatile set search_path = '' as $$
declare
  v_item jsonb;
  v_cycle public.niveau;
begin
  -- Vérifier que chaque cycle visé existe bien sur le site.
  for v_item in select e from jsonb_array_elements(p_proposed -> 'openings') e loop
    v_cycle := (v_item ->> 'cycle')::public.niveau;
    if not exists (select 1 from public.campus_cycles cc where cc.campus_id = p_campus and cc.cycle = v_cycle) then
      raise exception 'Le cycle « % » n''est pas actif sur ce site.', v_cycle using errcode = '22023';
    end if;
  end loop;
  for v_item in select e from jsonb_array_elements(p_proposed -> 'class_sizes') e loop
    v_cycle := (v_item ->> 'cycle')::public.niveau;
    if not exists (select 1 from public.campus_cycles cc where cc.campus_id = p_campus and cc.cycle = v_cycle) then
      raise exception 'Le cycle « % » n''est pas actif sur ce site.', v_cycle using errcode = '22023';
    end if;
  end loop;

  update public.campuses set
    show_openings_public = (p_proposed ->> 'show_openings_public')::boolean,
    show_class_sizes_public = (p_proposed ->> 'show_class_sizes_public')::boolean,
    updated_at = now()
  where id = p_campus;

  delete from public.campus_openings where campus_id = p_campus;
  for v_item in select e from jsonb_array_elements(p_proposed -> 'openings') e loop
    insert into public.campus_openings (campus_id, cycle, level_label, state, detail, said_on, source)
    values (
      p_campus,
      (v_item ->> 'cycle')::public.niveau,
      nullif(v_item ->> 'level_label', ''),
      (v_item ->> 'state')::public.opening_state,
      nullif(v_item ->> 'detail', ''),
      p_jour,
      'ecole'
    );
  end loop;

  delete from public.campus_class_sizes where campus_id = p_campus;
  for v_item in select e from jsonb_array_elements(p_proposed -> 'class_sizes') e loop
    insert into public.campus_class_sizes (campus_id, cycle, level_label, band, detail, said_on, source)
    values (
      p_campus,
      (v_item ->> 'cycle')::public.niveau,
      nullif(v_item ->> 'level_label', ''),
      (v_item ->> 'band')::public.class_size_band,
      nullif(v_item ->> 'detail', ''),
      p_jour,
      'ecole'
    );
  end loop;
end;
$$;

-- 5. Points d'extension réutilisables (Lots 2, 3 et 4) -----------------------------------------------------------------------

create or replace function prive.etat_editeur_ext(c public.campuses) returns jsonb
language sql stable set search_path = '' as $$
  select jsonb_build_object(
    'enseignement', prive.enseignement_du_site(c),
    'places_effectifs', prive.places_effectifs_du_site(c)
  );
$$;

create or replace function prive.base_de_rubrique_ext(c public.campuses, p_rubric text) returns jsonb
language plpgsql stable set search_path = '' as $$
begin
  if p_rubric = 'enseignement' then
    return prive.enseignement_du_site(c);
  elsif p_rubric = 'places_effectifs' then
    return prive.places_effectifs_du_site(c);
  end if;
  return null;
end;
$$;

create or replace function prive.normaliser_proposition_ext(p_rubric text, p_proposed jsonb) returns jsonb
language plpgsql immutable set search_path = '' as $$
begin
  if p_rubric = 'enseignement' then
    return prive.normaliser_enseignement(p_proposed);
  elsif p_rubric = 'places_effectifs' then
    return prive.normaliser_places_effectifs(p_proposed);
  end if;
  return null;
end;
$$;

create or replace function prive.controler_changement_ext(p_rubric text, p_base jsonb, p_proposed jsonb) returns boolean
language plpgsql immutable set search_path = '' as $$
declare
  v_base_sans_dates jsonb;
begin
  if p_rubric = 'enseignement' then
    if p_base = p_proposed then
      raise exception 'Rien ne change dans l''enseignement de ce site.' using errcode = '22023';
    end if;
    return true;
  elsif p_rubric = 'places_effectifs' then
    v_base_sans_dates := jsonb_build_object(
      'show_openings_public', p_base -> 'show_openings_public',
      'show_class_sizes_public', p_base -> 'show_class_sizes_public',
      'openings', coalesce((
        select jsonb_agg(jsonb_build_object('cycle', e -> 'cycle', 'level_label', e -> 'level_label', 'state', e -> 'state', 'detail', e -> 'detail'))
        from jsonb_array_elements(coalesce(p_base -> 'openings', '[]'::jsonb)) e
      ), '[]'::jsonb),
      'class_sizes', coalesce((
        select jsonb_agg(jsonb_build_object('cycle', e -> 'cycle', 'level_label', e -> 'level_label', 'band', e -> 'band', 'detail', e -> 'detail'))
        from jsonb_array_elements(coalesce(p_base -> 'class_sizes', '[]'::jsonb)) e
      ), '[]'::jsonb)
    );
    if v_base_sans_dates = p_proposed then
      raise exception 'Rien ne change dans les places et effectifs de ce site.' using errcode = '22023';
    end if;
    return true;
  end if;
  return false;
end;
$$;

create or replace function prive.appliquer_proposition_ext(
  v_p prive.page_proposals, c public.campuses, v_jour date, v_admin uuid
) returns uuid
language plpgsql volatile set search_path = '' as $$
declare
  v_actuels jsonb;
  v_revision uuid;
begin
  if v_p.rubric = 'enseignement' then
    v_actuels := prive.enseignement_du_site(c);
    if v_actuels is distinct from v_p.base and v_actuels is distinct from v_p.proposed then
      raise exception 'L''enseignement du site a changé depuis l''envoi : demande une précision ou refuse.' using errcode = 'PT409';
    end if;
    if v_actuels is distinct from v_p.proposed then
      perform prive.appliquer_enseignement(c.id, v_p.proposed, v_jour);
    end if;
    select x.* into c from public.campuses x where x.id = c.id;
    v_revision := prive.tirer_revision_vitrine('enseignement', v_p.institution_id, c.id, prive.enseignement_du_site(c));
    update prive.revisions_vitrine r set proposal_id = v_p.id where r.revision = v_revision;
    return v_revision;
  elsif v_p.rubric = 'places_effectifs' then
    v_actuels := prive.places_effectifs_du_site(c);
    if v_actuels is distinct from v_p.base then
      raise exception 'Les places ou effectifs du site ont changé depuis l''envoi : demande une précision ou refuse.' using errcode = 'PT409';
    end if;
    perform prive.appliquer_places_effectifs(c.id, v_p.proposed, v_jour);
    select x.* into c from public.campuses x where x.id = c.id;
    v_revision := prive.tirer_revision_vitrine('places_effectifs', v_p.institution_id, c.id, prive.places_effectifs_du_site(c));
    update prive.revisions_vitrine r set proposal_id = v_p.id where r.revision = v_revision;
    return v_revision;
  end if;
  return null;
end;
$$;

-- 6. Branchement propre sur les fonctions centrales (sans duplication dans les lots suivants) --------------------------------

alter function prive.base_de_rubrique(public.campuses, text) rename to base_de_rubrique_lot1;
create function prive.base_de_rubrique(c public.campuses, p_rubric text) returns jsonb
language plpgsql stable set search_path = '' as $$
declare
  v_ext jsonb;
begin
  v_ext := prive.base_de_rubrique_ext(c, p_rubric);
  if v_ext is not null then
    return v_ext;
  end if;
  return prive.base_de_rubrique_lot1(c, p_rubric);
end;
$$;

alter function prive.normaliser_proposition(text, jsonb) rename to normaliser_proposition_lot1;
create function prive.normaliser_proposition(p_rubric text, p_proposed jsonb) returns jsonb
language plpgsql immutable set search_path = '' as $$
declare
  v_ext jsonb;
begin
  v_ext := prive.normaliser_proposition_ext(p_rubric, p_proposed);
  if v_ext is not null then
    return v_ext;
  end if;
  return prive.normaliser_proposition_lot1(p_rubric, p_proposed);
end;
$$;

alter function prive.controler_changement(text, jsonb, jsonb) rename to controler_changement_lot1;
create function prive.controler_changement(p_rubric text, p_base jsonb, p_proposed jsonb) returns void
language plpgsql immutable set search_path = '' as $$
begin
  if prive.controler_changement_ext(p_rubric, p_base, p_proposed) then
    return;
  end if;
  perform prive.controler_changement_lot1(p_rubric, p_base, p_proposed);
end;
$$;

create or replace function public.my_campus_editor_state(p_campus uuid)
returns jsonb
language plpgsql stable security definer set search_path = '' as $$
declare
  c public.campuses;
  v_commun boolean;
  v_contact boolean;
  v_frais boolean;
  v_sites jsonb;
begin
  if not public.school_membership_allows(p_campus, 'proposer_site') then
    raise exception 'Votre accès ne permet pas d''éditer la page de ce site.' using errcode = '42501';
  end if;
  select x.* into c from public.campuses x where x.id = p_campus;
  if not found then
    raise exception 'Site introuvable.' using errcode = 'PT404';
  end if;
  v_commun := public.school_membership_allows(p_campus, 'proposer_commun');
  v_contact := public.school_membership_allows(p_campus, 'autoriser_contact');
  v_frais := public.school_membership_allows(p_campus, 'engager_frais');

  select coalesce(jsonb_agg(jsonb_build_object(
    'campus_id', k.id,
    'campus_name', coalesce(nullif(btrim(k.label), ''), k.slug::text),
    'campus_label', nullif(btrim(k.label), ''),
    'public_number', k.public_number::text,
    'published', k.publication = 'publiee',
    'confirmed', k.verification_state = 'verifiee',
    'public_path', case when k.publication = 'publiee' then '/ecoles/' || k.slug::text || '-' || k.public_number::text || '/' end
  ) order by coalesce(nullif(btrim(k.label), ''), k.slug::text), k.id), '[]'::jsonb)
  into v_sites
  from public.campuses k
  where k.institution_id = c.institution_id and k.trashed_at is null and k.publication <> 'retiree'
    and (k.id = c.id or k.publication = 'publiee' or v_commun);

  return jsonb_build_object(
    'campus_id', c.id,
    'institution_id', c.institution_id,
    'public_number', c.public_number::text,
    'public_path', case when c.publication = 'publiee' then '/ecoles/' || c.slug::text || '-' || c.public_number::text || '/' end,
    'published', c.publication = 'publiee',
    'confirmed', c.verification_state = 'verifiee',
    'entries_open', prive.propositions_ouvertes(),
    'can_propose_common', v_commun,
    'can_authorize_public_phone', v_contact,
    'can_authorize_fees', v_frais,
    'sites', v_sites,
    'identite_etablissement', prive.identite_etablissement_de(c.institution_id),
    'identite_site', prive.identite_site_de(c),
    'logo', prive.logo_de_l_etablissement(c.institution_id),
    'medias_site', prive.medias_du_site(c.id),
    'localisation', prive.localisation_du_site(c),
    'signboard_phone', c.sign_phone::text
  ) || prive.etat_editeur_ext(c);
end;
$$;

-- Wrapper propre autour de `decide_page_proposal` : gère les rubriques d'extension (`prive.appliquer_proposition_ext`),
-- sinon délègue au corps existant du lot 1.
create or replace function prive.decide_page_proposal_ext_check(p_id uuid) returns boolean
language sql stable set search_path = '' as $$
  select exists (
    select 1 from prive.page_proposals
    where id = p_id
      and rubric not in ('horaires', 'equipements', 'mot', 'contact',
                         'identite_etablissement', 'identite_site', 'logo', 'medias_site', 'localisation')
  );
$$;

alter function public.decide_page_proposal(uuid, integer, text, text) rename to decide_page_proposal_lot1;
alter function public.decide_page_proposal_lot1(uuid, integer, text, text) set schema prive;

create function public.decide_page_proposal(p_id uuid, p_row_version integer, p_decision text, p_message text)
returns table (status public.statut_proposition, row_version integer, applied_revision uuid, replayed boolean)
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_admin uuid;
  v_p prive.page_proposals;
  c public.campuses;
  v_vise public.statut_proposition;
  v_texte text;
  v_jour date;
  v_revision uuid;
begin
  perform public.exiger_admin_session();
  if not prive.decide_page_proposal_ext_check(p_id) then
    return query select * from prive.decide_page_proposal_lot1(p_id, p_row_version, p_decision, p_message);
    return;
  end if;

  v_admin := public.current_user_id();
  if p_decision not in ('accepter', 'preciser', 'refuser') then
    raise exception 'Choisis une décision : accepter, preciser ou refuser.' using errcode = '22023';
  end if;
  v_vise := case p_decision when 'accepter' then 'acceptee' when 'preciser' then 'precision_demandee' else 'refusee' end;
  v_texte := nullif(btrim(coalesce(p_message, '')), '');
  if p_decision <> 'accepter' and (v_texte is null or char_length(v_texte) < 3 or char_length(v_texte) > 500) then
    raise exception 'Écris la phrase que l''école lira (3 à 500 caractères).' using errcode = '22023';
  end if;

  select * into v_p from prive.page_proposals x where x.id = p_id for update;
  if not found then
    raise exception 'Proposition introuvable.' using errcode = 'PT404';
  end if;
  select x.* into c from public.campuses x where x.id = v_p.campus_id for update;

  if v_p.status = v_vise and p_row_version = v_p.row_version - 1
     and (v_vise = 'acceptee' or v_texte is not distinct from v_p.status_reason) then
    return query select v_p.status, v_p.row_version, v_p.applied_revision, true;
    return;
  end if;
  if v_p.status not in ('envoyee', 'precision_demandee', 'a_reverifier') then
    raise exception 'Cette proposition est déjà tranchée (« % »).', v_p.status using errcode = 'PT409';
  end if;
  if p_row_version is distinct from v_p.row_version then
    raise exception 'La proposition a changé depuis ta lecture : relis-la.' using errcode = 'PT409';
  end if;
  if v_vise = 'precision_demandee' and v_p.status = 'precision_demandee' then
    raise exception 'Une question attend déjà la réponse de l''école.' using errcode = 'PT409';
  end if;
  if v_vise <> 'refusee' and (c.id is null or c.trashed_at is not null or c.institution_id is distinct from v_p.institution_id) then
    raise exception 'Le site n''appartient plus à l''établissement de cette proposition.' using errcode = 'PT409';
  end if;

  if v_vise = 'acceptee' then
    v_jour := (v_p.submitted_at at time zone 'Africa/Brazzaville')::date;
    v_revision := prive.appliquer_proposition_ext(v_p, c, v_jour, v_admin);
    if v_revision is null then
      raise exception 'Rubrique non prise en charge à l''acceptation.' using errcode = '22023';
    end if;
    update prive.page_proposals x set status = 'acceptee', status_reason = null, accepted_at = now(), accepted_by = v_admin,
      applied_revision = v_revision
    where x.id = p_id returning x.* into v_p;
  else
    insert into prive.page_proposal_messages (id, proposal_id, author_kind, author_id, kind, body)
    values (gen_random_uuid(), p_id, 'ntanova', v_admin, case when v_vise = 'refusee' then 'refus' else 'precision' end, v_texte);
    update prive.page_proposals x set status = v_vise, status_reason = v_texte
    where x.id = p_id returning x.* into v_p;
  end if;

  return query select v_p.status, v_p.row_version, v_p.applied_revision, false;
end;
$$;

-- 7. Droits ------------------------------------------------------------------------------------------------------------------

revoke all on function
  prive.enseignement_du_site(public.campuses),
  prive.places_effectifs_du_site(public.campuses),
  prive.normaliser_enseignement(jsonb),
  prive.normaliser_places_effectifs(jsonb),
  prive.appliquer_enseignement(uuid, jsonb, date),
  prive.appliquer_places_effectifs(uuid, jsonb, date),
  prive.etat_editeur_ext(public.campuses),
  prive.base_de_rubrique_ext(public.campuses, text),
  prive.normaliser_proposition_ext(text, jsonb),
  prive.controler_changement_ext(text, jsonb, jsonb),
  prive.appliquer_proposition_ext(prive.page_proposals, public.campuses, date, uuid),
  prive.base_de_rubrique(public.campuses, text),
  prive.normaliser_proposition(text, jsonb),
  prive.controler_changement(text, jsonb, jsonb),
  prive.decide_page_proposal_ext_check(uuid),
  prive.decide_page_proposal_lot1(uuid, integer, text, text),
  public.decide_page_proposal(uuid, integer, text, text)
from public, anon, authenticated, service_role;

grant execute on function
  public.decide_page_proposal(uuid, integer, text, text)
to authenticated;
