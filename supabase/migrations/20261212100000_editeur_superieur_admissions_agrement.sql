-- Éditeur complet « Mon école → Ma page » — Lot 3 :
--   - `formations_superieur` : ajout, modification et retrait des formations du supérieur (diplôme, domaine, durée,
--     niveau d'entrée, séries du bac admises, sélection, rythmes, diplôme délivré par, frais de dossier avec OUI daté)
--     avec garde de dépendances avant suppression (frais ou agréments rattachés) ;
--   - `admission` : ajout, modification et retrait des campagnes d'admission par année scolaire (pièces, lieu de dépôt,
--     sur place uniquement, étapes et rentrées supplémentaires) ;
--   - `agrement` : ajout, modification et retrait des références officielles (établissement ou filière) avec justificatif
--     privé facultatif déposé sous `propositions/<site>/…` pour contrôle NTanova (jamais public).

-- 1. Domaine des rubriques et contrainte de preuve privée --------------------------------------------------------------------

alter domain public.rubrique_vitrine drop constraint rubrique_vitrine_check;
alter domain public.rubrique_vitrine add constraint rubrique_vitrine_check check (value in (
  'horaires', 'equipements', 'mot', 'contact',
  'identite_etablissement', 'identite_site', 'logo', 'medias_site', 'localisation',
  'enseignement', 'places_effectifs',
  'formations_superieur', 'admission', 'agrement'
));

alter table public.campus_accreditations drop constraint campus_accreditations_proof_path_check;
alter table public.campus_accreditations add constraint campus_accreditations_proof_path_check check (
  proof_path ~ '^(ecoles/[0-9a-f-]{36}/preuves/|propositions/[0-9a-f-]{36}/)[a-z0-9][a-z0-9_.-]{0,120}$'
);

-- 2. Lectures d'état par site ------------------------------------------------------------------------------------------------

create function prive.formations_superieur_du_site(c public.campuses) returns jsonb
language sql stable set search_path = '' as $$
  select jsonb_build_object(
    'programs', coalesce((
      select jsonb_agg(jsonb_build_object(
        'id', p.id::text,
        'title', p.title,
        'diploma', p.diploma::text,
        'domain_slug', ed.slug::text,
        'duration_years', p.duration_years,
        'admission_level', p.admission_level,
        'accepted_bac_tracks', coalesce((
          select jsonb_agg(t::text order by t::text collate "C") from unnest(p.accepted_bac_tracks) t
        ), '[]'::jsonb),
        'selection', p.selection::text,
        'rhythms', coalesce((
          select jsonb_agg(r::text order by r::text collate "C") from unnest(p.rhythms) r
        ), '[]'::jsonb),
        'application_fee_xaf', p.application_fee_xaf,
        'application_fee_confirmed', p.application_fee_confirmed_on is not null,
        'diploma_issuer', p.diploma_issuer
      ) order by p.title collate "C", p.id)
      from public.campus_programs p
      join public.campus_cycles cc on cc.id = p.campus_cycle_id
      left join public.education_domains ed on ed.id = p.domain_id
      where cc.campus_id = c.id and cc.cycle = 'superieur'
    ), '[]'::jsonb)
  );
$$;

create function prive.admission_du_site(c public.campuses) returns jsonb
language sql stable set search_path = '' as $$
  select jsonb_build_object(
    'admissions', coalesce((
      select jsonb_agg(jsonb_build_object(
        'school_year', a.school_year,
        'documents', to_jsonb(a.documents),
        'where_to_apply', a.where_to_apply,
        'on_site_only', a.on_site_only,
        'steps', coalesce((
          select jsonb_agg(jsonb_build_object(
            'step', s.step::text,
            'starts_on', s.starts_on::text,
            'ends_on', s.ends_on::text,
            'label', s.label
          ) order by s.starts_on, s.step::text collate "C", coalesce(s.label, '') collate "C")
          from public.campus_admission_steps s
          where s.campus_id = a.campus_id and s.school_year = a.school_year
        ), '[]'::jsonb)
      ) order by a.school_year desc)
      from public.campus_admissions a
      where a.campus_id = c.id
    ), '[]'::jsonb)
  );
$$;

create function prive.agrement_du_site(c public.campuses) returns jsonb
language sql stable set search_path = '' as $$
  select jsonb_build_object(
    'accreditations', coalesce((
      select jsonb_agg(jsonb_build_object(
        'id', a.id::text,
        'program_id', a.program_id::text,
        'kind', a.kind::text,
        'custom_kind', a.custom_kind,
        'reference', a.reference,
        'issued_on', a.issued_on::text,
        'source_label', a.source_label,
        'source_url', a.source_url,
        'evidence', a.evidence,
        'proof_path', a.proof_path
      ) order by (a.program_id is not null), coalesce(a.program_id::text, ''), a.reference collate "C")
      from public.campus_accreditations a
      where a.campus_id = c.id
    ), '[]'::jsonb)
  );
$$;

-- 3. Normalisations ----------------------------------------------------------------------------------------------------------

create function prive.normaliser_formations_superieur(p_proposed jsonb) returns jsonb
language plpgsql immutable set search_path = '' as $$
declare
  v_items jsonb := '[]'::jsonb;
  v_item jsonb;
  v_id text;
  v_title text;
  v_diploma text;
  v_domain text;
  v_dur numeric(3,1);
  v_level text;
  v_tracks jsonb;
  v_sel text;
  v_rythmes jsonb;
  v_fee integer;
  v_fee_conf boolean;
  v_issuer text;
  v_txt text;
begin
  if p_proposed is null or jsonb_typeof(p_proposed) <> 'object'
     or exists (select 1 from jsonb_object_keys(p_proposed) k where k not in ('programs'))
     or jsonb_typeof(p_proposed -> 'programs') <> 'array' then
    raise exception 'La proposition de formations du supérieur est mal formée.' using errcode = '22023';
  end if;
  if jsonb_array_length(p_proposed -> 'programs') > 60 then
    raise exception 'Soixante formations du supérieur au plus par site.' using errcode = '22023';
  end if;

  for v_item in select e from jsonb_array_elements(p_proposed -> 'programs') e loop
    if jsonb_typeof(v_item) <> 'object' then
      raise exception 'Formation du supérieur mal formée.' using errcode = '22023';
    end if;
    v_id := nullif(btrim(coalesce(v_item ->> 'id', '')), '');
    if v_id is not null then
      begin perform v_id::uuid; exception when invalid_text_representation then
        raise exception 'Identifiant de formation invalide.' using errcode = '22023';
      end;
    end if;
    v_title := nullif(btrim(coalesce(v_item ->> 'title', '')), '');
    if v_title is null or char_length(v_title) > 160 then
      raise exception 'Indiquez l''intitulé de chaque formation (1 à 160 caractères).' using errcode = '22023';
    end if;
    v_diploma := nullif(btrim(coalesce(v_item ->> 'diploma', '')), '');
    if v_diploma is not null then
      begin perform v_diploma::public.diploma_kind; exception when check_violation then
        raise exception 'Diplôme inconnu : %.', v_diploma using errcode = '22023';
      end;
    end if;
    v_domain := nullif(btrim(coalesce(v_item ->> 'domain_slug', '')), '');
    v_dur := null;
    if v_item ? 'duration_years' and jsonb_typeof(v_item -> 'duration_years') <> 'null' then
      begin
        v_dur := (v_item ->> 'duration_years')::numeric(3,1);
      exception when others then
        raise exception 'Durée d''études invalide (entre 0.5 et 8 ans).' using errcode = '22023';
      end;
      if v_dur < 0.5 or v_dur > 8 then
        raise exception 'La durée d''études doit être comprise entre 0.5 et 8 ans.' using errcode = '22023';
      end if;
    end if;
    v_level := nullif(btrim(coalesce(v_item ->> 'admission_level', '')), '');
    if v_level is not null and char_length(v_level) > 80 then
      raise exception 'Le niveau d''entrée tient en 80 caractères au plus.' using errcode = '22023';
    end if;
    v_tracks := '[]'::jsonb;
    if jsonb_typeof(v_item -> 'accepted_bac_tracks') = 'array' then
      for v_txt in select jsonb_array_elements_text(v_item -> 'accepted_bac_tracks') loop
        begin perform v_txt::public.bac_track; exception when check_violation then
          raise exception 'Série du bac inconnue : %.', v_txt using errcode = '22023';
        end;
        v_tracks := v_tracks || to_jsonb(v_txt);
      end loop;
      select coalesce(jsonb_agg(x order by x collate "C"), '[]'::jsonb) into v_tracks
      from (select distinct x from jsonb_array_elements_text(v_tracks) x) s;
      if jsonb_array_length(v_tracks) > 20 then
        raise exception 'Vingt séries du bac au plus par formation.' using errcode = '22023';
      end if;
    end if;
    v_sel := nullif(btrim(coalesce(v_item ->> 'selection', '')), '');
    if v_sel is not null then
      begin perform v_sel::public.selection_kind; exception when check_violation then
        raise exception 'Mode de sélection inconnu : %.', v_sel using errcode = '22023';
      end;
    end if;
    v_rythmes := '[]'::jsonb;
    if jsonb_typeof(v_item -> 'rhythms') = 'array' then
      for v_txt in select jsonb_array_elements_text(v_item -> 'rhythms') loop
        begin perform v_txt::public.study_rhythm; exception when check_violation then
          raise exception 'Rythme inconnu : %.', v_txt using errcode = '22023';
        end;
        v_rythmes := v_rythmes || to_jsonb(v_txt);
      end loop;
      select coalesce(jsonb_agg(x order by x collate "C"), '[]'::jsonb) into v_rythmes
      from (select distinct x from jsonb_array_elements_text(v_rythmes) x) s;
    end if;
    v_fee := null;
    if v_item ? 'application_fee_xaf' and jsonb_typeof(v_item -> 'application_fee_xaf') <> 'null' then
      begin
        v_fee := (v_item ->> 'application_fee_xaf')::integer;
      exception when others then
        raise exception 'Montant de frais de dossier invalide.' using errcode = '22023';
      end;
      if v_fee < 0 or v_fee > 5000000 then
        raise exception 'Les frais de dossier doivent être compris entre 0 et 5 000 000 FCFA.' using errcode = '22023';
      end if;
    end if;
    v_fee_conf := coalesce((v_item ->> 'application_fee_confirmed')::boolean, false);
    if v_fee is null then
      v_fee_conf := false;
    end if;
    v_issuer := nullif(btrim(coalesce(v_item ->> 'diploma_issuer', '')), '');
    if v_issuer is not null and char_length(v_issuer) > 120 then
      raise exception 'L''organisme qui délivre le diplôme tient en 120 caractères au plus.' using errcode = '22023';
    end if;

    v_items := v_items || jsonb_build_object(
      'id', v_id,
      'title', v_title,
      'diploma', v_diploma,
      'domain_slug', v_domain,
      'duration_years', v_dur,
      'admission_level', v_level,
      'accepted_bac_tracks', v_tracks,
      'selection', v_sel,
      'rhythms', v_rythmes,
      'application_fee_xaf', v_fee,
      'application_fee_confirmed', v_fee_conf,
      'diploma_issuer', v_issuer
    );
  end loop;

  if jsonb_array_length(v_items) > 0 then
    if jsonb_array_length(v_items) <> (
      select count(distinct lower(e ->> 'title')) from jsonb_array_elements(v_items) e
    ) then
      raise exception 'Deux formations du supérieur portent le même intitulé.' using errcode = '22023';
    end if;
    select jsonb_agg(e order by e ->> 'title' collate "C", coalesce(e ->> 'id', ''))
    into v_items from jsonb_array_elements(v_items) e;
  end if;

  return jsonb_build_object('programs', v_items);
end;
$$;

create function prive.normaliser_admission(p_proposed jsonb) returns jsonb
language plpgsql immutable set search_path = '' as $$
declare
  v_list jsonb := '[]'::jsonb;
  v_a jsonb;
  v_yr text;
  v_docs jsonb;
  v_doc text;
  v_where text;
  v_site_only boolean;
  v_steps jsonb;
  v_st jsonb;
  v_step text;
  v_d1 date;
  v_d2 date;
  v_lbl text;
begin
  if p_proposed is null or jsonb_typeof(p_proposed) <> 'object'
     or exists (select 1 from jsonb_object_keys(p_proposed) k where k not in ('admissions'))
     or jsonb_typeof(p_proposed -> 'admissions') <> 'array' then
    raise exception 'La proposition d''admission est mal formée.' using errcode = '22023';
  end if;
  if jsonb_array_length(p_proposed -> 'admissions') > 5 then
    raise exception 'Cinq années d''admission au plus.' using errcode = '22023';
  end if;

  for v_a in select e from jsonb_array_elements(p_proposed -> 'admissions') e loop
    if jsonb_typeof(v_a) <> 'object' then
      raise exception 'Campagne d''admission mal formée.' using errcode = '22023';
    end if;
    v_yr := nullif(btrim(coalesce(v_a ->> 'school_year', '')), '');
    if v_yr is null or char_length(v_yr) > 30 then
      raise exception 'Indiquez l''année scolaire (ex. 2026-2027).' using errcode = '22023';
    end if;
    v_docs := '[]'::jsonb;
    if jsonb_typeof(v_a -> 'documents') = 'array' then
      for v_doc in select btrim(x) from jsonb_array_elements_text(v_a -> 'documents') x loop
        if v_doc <> '' then
          if char_length(v_doc) > 160 then
            raise exception 'Chaque pièce du dossier tient en 160 caractères au plus.' using errcode = '22023';
          end if;
          v_docs := v_docs || to_jsonb(v_doc);
        end if;
      end loop;
      if jsonb_array_length(v_docs) > 10 then
        raise exception 'Dix pièces du dossier au plus par année.' using errcode = '22023';
      end if;
    end if;
    v_where := nullif(btrim(coalesce(v_a ->> 'where_to_apply', '')), '');
    if v_where is not null and char_length(v_where) > 300 then
      raise exception 'Le lieu de dépôt tient en 300 caractères au plus.' using errcode = '22023';
    end if;
    v_site_only := coalesce((v_a ->> 'on_site_only')::boolean, false);

    v_steps := '[]'::jsonb;
    if jsonb_typeof(v_a -> 'steps') = 'array' then
      if jsonb_array_length(v_a -> 'steps') > 12 then
        raise exception 'Douze étapes d''admission au plus par année.' using errcode = '22023';
      end if;
      for v_st in select e from jsonb_array_elements(v_a -> 'steps') e loop
        if jsonb_typeof(v_st) <> 'object' then
          raise exception 'Étape d''admission mal formée.' using errcode = '22023';
        end if;
        v_step := btrim(coalesce(v_st ->> 'step', ''));
        begin perform v_step::public.admission_step; exception when check_violation then
          raise exception 'Étape d''admission inconnue : %.', v_step using errcode = '22023';
        end;
        begin
          v_d1 := (v_st ->> 'starts_on')::date;
        exception when others then
          raise exception 'Indiquez une date de début valide pour chaque étape.' using errcode = '22023';
        end;
        if v_d1 is null then
          raise exception 'Indiquez une date de début pour chaque étape.' using errcode = '22023';
        end if;
        v_d2 := null;
        if nullif(btrim(coalesce(v_st ->> 'ends_on', '')), '') is not null then
          begin
            v_d2 := (v_st ->> 'ends_on')::date;
          exception when others then
            raise exception 'Date de fin invalide pour une étape d''admission.' using errcode = '22023';
          end;
          if v_d2 < v_d1 then
            raise exception 'La date de fin d''une étape ne peut pas précéder sa date de début.' using errcode = '22023';
          end if;
        end if;
        v_lbl := nullif(btrim(coalesce(v_st ->> 'label', '')), '');
        if v_lbl is not null and v_step <> 'rentree' then
          raise exception 'Seule une rentrée supplémentaire peut porter un libellé.' using errcode = '22023';
        end if;
        if v_lbl is not null and char_length(v_lbl) > 40 then
          raise exception 'Le libellé d''une rentrée tient en 40 caractères au plus.' using errcode = '22023';
        end if;
        v_steps := v_steps || jsonb_build_object(
          'step', v_step, 'starts_on', v_d1::text, 'ends_on', v_d2::text, 'label', v_lbl
        );
      end loop;
      if jsonb_array_length(v_steps) > 0 then
        if jsonb_array_length(v_steps) <> (
          select count(distinct jsonb_build_array(e ->> 'step', coalesce(e ->> 'label', '')))
          from jsonb_array_elements(v_steps) e
        ) then
          raise exception 'Deux étapes identiques sont proposées pour la même année.' using errcode = '22023';
        end if;
        select jsonb_agg(e order by e ->> 'starts_on', e ->> 'step' collate "C", coalesce(e ->> 'label', '') collate "C")
        into v_steps from jsonb_array_elements(v_steps) e;
      end if;
    end if;

    v_list := v_list || jsonb_build_object(
      'school_year', v_yr,
      'documents', v_docs,
      'where_to_apply', v_where,
      'on_site_only', v_site_only,
      'steps', v_steps
    );
  end loop;

  if jsonb_array_length(v_list) > 0 then
    if jsonb_array_length(v_list) <> (
      select count(distinct e ->> 'school_year') from jsonb_array_elements(v_list) e
    ) then
      raise exception 'Une même année scolaire d''admission apparaît deux fois.' using errcode = '22023';
    end if;
    select jsonb_agg(e order by e ->> 'school_year' desc) into v_list from jsonb_array_elements(v_list) e;
  end if;

  return jsonb_build_object('admissions', v_list);
end;
$$;

create function prive.normaliser_agrement(p_proposed jsonb) returns jsonb
language plpgsql immutable set search_path = '' as $$
declare
  v_list jsonb := '[]'::jsonb;
  v_a jsonb;
  v_pid text;
  v_kind text;
  v_custom text;
  v_ref text;
  v_issued date;
  v_src_lbl text;
  v_src_url text;
  v_proof text;
begin
  if p_proposed is null or jsonb_typeof(p_proposed) <> 'object'
     or exists (select 1 from jsonb_object_keys(p_proposed) k where k not in ('accreditations'))
     or jsonb_typeof(p_proposed -> 'accreditations') <> 'array' then
    raise exception 'La proposition d''agrément est mal formée.' using errcode = '22023';
  end if;
  if jsonb_array_length(p_proposed -> 'accreditations') > 30 then
    raise exception 'Trente références d''agrément au plus par site.' using errcode = '22023';
  end if;

  for v_a in select e from jsonb_array_elements(p_proposed -> 'accreditations') e loop
    if jsonb_typeof(v_a) <> 'object' then
      raise exception 'Référence d''agrément mal formée.' using errcode = '22023';
    end if;
    v_pid := nullif(btrim(coalesce(v_a ->> 'program_id', '')), '');
    if v_pid is not null then
      begin perform v_pid::uuid; exception when invalid_text_representation then
        raise exception 'Identifiant de formation invalide sur l''agrément.' using errcode = '22023';
      end;
    end if;
    v_kind := btrim(coalesce(v_a ->> 'kind', ''));
    begin perform v_kind::public.accreditation_kind; exception when check_violation then
      raise exception 'Intitulé d''agrément inconnu : %.', v_kind using errcode = '22023';
    end;
    v_custom := nullif(btrim(coalesce(v_a ->> 'custom_kind', '')), '');
    if (v_kind = 'autre') <> (v_custom is not null) then
      raise exception 'Précisez l''intitulé uniquement lorsque vous choisissez « autre ».' using errcode = '22023';
    end if;
    if v_custom is not null and char_length(v_custom) > 80 then
      raise exception 'L''intitulé personnalisé tient en 80 caractères au plus.' using errcode = '22023';
    end if;
    v_ref := nullif(btrim(coalesce(v_a ->> 'reference', '')), '');
    if v_ref is null or char_length(v_ref) > 160 then
      raise exception 'Indiquez la référence officielle (1 à 160 caractères).' using errcode = '22023';
    end if;
    v_issued := null;
    if nullif(btrim(coalesce(v_a ->> 'issued_on', '')), '') is not null then
      begin
        v_issued := (v_a ->> 'issued_on')::date;
      exception when others then
        raise exception 'Date de délivrance invalide.' using errcode = '22023';
      end;
    end if;
    v_src_lbl := coalesce(nullif(btrim(coalesce(v_a ->> 'source_label', '')), ''), 'Déclaré par l''école');
    if char_length(v_src_lbl) > 200 then
      raise exception 'La mention d''autorité tient en 200 caractères au plus.' using errcode = '22023';
    end if;
    v_src_url := nullif(btrim(coalesce(v_a ->> 'source_url', '')), '');
    if v_src_url is not null and (char_length(v_src_url) > 500 or v_src_url !~ '^https://[^[:space:]]+$') then
      raise exception 'Le lien officiel doit commencer par https://.' using errcode = '22023';
    end if;
    v_proof := nullif(btrim(coalesce(v_a ->> 'proof_path', '')), '');
    if v_proof is not null and v_proof !~ '^(ecoles/[0-9a-f-]{36}/preuves/|propositions/[0-9a-f-]{36}/)[a-z0-9][a-z0-9_.-]{0,120}$' then
      raise exception 'Chemin du justificatif privé invalide.' using errcode = '22023';
    end if;
    if v_proof is not null and v_issued is null then
      raise exception 'Indiquez la date du document lorsque vous joignez un justificatif.' using errcode = '22023';
    end if;

    v_list := v_list || jsonb_build_object(
      'program_id', v_pid,
      'kind', v_kind,
      'custom_kind', v_custom,
      'reference', v_ref,
      'issued_on', v_issued::text,
      'source_label', v_src_lbl,
      'source_url', v_src_url,
      'proof_path', v_proof
    );
  end loop;

  if jsonb_array_length(v_list) > 0 then
    if jsonb_array_length(v_list) <> (
      select count(distinct coalesce(e ->> 'program_id', '__etablissement__'))
      from jsonb_array_elements(v_list) e
    ) then
      raise exception 'Une seule référence d''agrément par établissement ou par filière.' using errcode = '22023';
    end if;
    select jsonb_agg(e order by (e ->> 'program_id' is not null), coalesce(e ->> 'program_id', ''), e ->> 'reference' collate "C")
    into v_list from jsonb_array_elements(v_list) e;
  end if;

  return jsonb_build_object('accreditations', v_list);
end;
$$;

-- 4. Application à l'acceptation NTanova -------------------------------------------------------------------------------------

create function prive.appliquer_formations_superieur(p_campus uuid, p_proposed jsonb, p_jour date) returns void
language plpgsql volatile set search_path = '' as $$
declare
  v_cycle_id uuid;
  v_kept_ids uuid[] := '{}'::uuid[];
  v_item jsonb;
  v_id uuid;
  v_domain_id smallint;
  v_tracks public.bac_track[];
  v_rythmes public.study_rhythm[];
  v_fee integer;
  v_fee_conf boolean;
  v_retire record;
begin
  select cc.id into v_cycle_id
  from public.campus_cycles cc
  where cc.campus_id = p_campus and cc.cycle = 'superieur';
  if v_cycle_id is null then
    raise exception 'Le cycle « supérieur » doit d''abord être actif sur ce site.' using errcode = '22023';
  end if;

  -- Rassembler les identifiants conservés pour vérifier les dépendances avant toute suppression.
  for v_item in select e from jsonb_array_elements(p_proposed -> 'programs') e loop
    if nullif(v_item ->> 'id', '') is not null then
      v_kept_ids := array_append(v_kept_ids, (v_item ->> 'id')::uuid);
    end if;
  end loop;

  for v_retire in
    select p.id, p.title
    from public.campus_programs p
    where p.campus_cycle_id = v_cycle_id and not (p.id = any(v_kept_ids))
  loop
    if exists (select 1 from public.campus_fees f where f.program_id = v_retire.id) then
      raise exception 'Impossible de retirer la formation « % » : des frais y sont encore rattachés.', v_retire.title using errcode = '22023';
    end if;
    if exists (select 1 from public.campus_accreditations a where a.program_id = v_retire.id) then
      raise exception 'Impossible de retirer la formation « % » : un agrément y est encore rattaché.', v_retire.title using errcode = '22023';
    end if;
  end loop;

  delete from public.campus_programs p
  where p.campus_cycle_id = v_cycle_id and not (p.id = any(v_kept_ids));

  for v_item in select e from jsonb_array_elements(p_proposed -> 'programs') e loop
    v_domain_id := null;
    if nullif(v_item ->> 'domain_slug', '') is not null then
      select ed.id into v_domain_id from public.education_domains ed where ed.slug = v_item ->> 'domain_slug';
      if v_domain_id is null then
        raise exception 'Domaine de formation inconnu : %.', v_item ->> 'domain_slug' using errcode = '22023';
      end if;
    end if;
    select array_agg(x::public.bac_track) into v_tracks
    from jsonb_array_elements_text(coalesce(v_item -> 'accepted_bac_tracks', '[]'::jsonb)) x;
    select coalesce(array_agg(x::public.study_rhythm), '{}'::public.study_rhythm[]) into v_rythmes
    from jsonb_array_elements_text(coalesce(v_item -> 'rhythms', '[]'::jsonb)) x;
    v_fee := case when jsonb_typeof(v_item -> 'application_fee_xaf') = 'number'
      then (v_item ->> 'application_fee_xaf')::integer else null end;
    v_fee_conf := coalesce((v_item ->> 'application_fee_confirmed')::boolean, false);

    if nullif(v_item ->> 'id', '') is not null then
      v_id := (v_item ->> 'id')::uuid;
      update public.campus_programs set
        title = v_item ->> 'title',
        diploma = nullif(v_item ->> 'diploma', '')::public.diploma_kind,
        domain_id = v_domain_id,
        duration_years = case when jsonb_typeof(v_item -> 'duration_years') = 'number'
          then (v_item ->> 'duration_years')::numeric(3,1) else null end,
        admission_level = nullif(v_item ->> 'admission_level', ''),
        accepted_bac_tracks = case when coalesce(cardinality(v_tracks), 0) > 0 then v_tracks else null end,
        selection = nullif(v_item ->> 'selection', '')::public.selection_kind,
        rhythms = v_rythmes,
        application_fee_xaf = v_fee,
        application_fee_confirmed_on = case when v_fee is not null and v_fee_conf then p_jour else null end,
        diploma_issuer = nullif(v_item ->> 'diploma_issuer', ''),
        details_declared_on = p_jour
      where id = v_id and campus_cycle_id = v_cycle_id;
    else
      insert into public.campus_programs (
        campus_cycle_id, title, diploma, domain_id, duration_years, admission_level,
        accepted_bac_tracks, selection, rhythms, application_fee_xaf, application_fee_confirmed_on,
        diploma_issuer, details_declared_on, origin
      ) values (
        v_cycle_id,
        v_item ->> 'title',
        nullif(v_item ->> 'diploma', '')::public.diploma_kind,
        v_domain_id,
        case when jsonb_typeof(v_item -> 'duration_years') = 'number'
          then (v_item ->> 'duration_years')::numeric(3,1) else null end,
        nullif(v_item ->> 'admission_level', ''),
        case when coalesce(cardinality(v_tracks), 0) > 0 then v_tracks else null end,
        nullif(v_item ->> 'selection', '')::public.selection_kind,
        v_rythmes,
        v_fee,
        case when v_fee is not null and v_fee_conf then p_jour else null end,
        nullif(v_item ->> 'diploma_issuer', ''),
        p_jour,
        'school'
      );
    end if;
  end loop;
end;
$$;

create function prive.appliquer_admission(p_campus uuid, p_proposed jsonb, p_jour date) returns void
language plpgsql volatile set search_path = '' as $$
declare
  v_a jsonb;
  v_st jsonb;
  v_docs text[];
begin
  delete from public.campus_admissions where campus_id = p_campus;
  for v_a in select e from jsonb_array_elements(p_proposed -> 'admissions') e loop
    select coalesce(array_agg(x), '{}'::text[]) into v_docs
    from jsonb_array_elements_text(coalesce(v_a -> 'documents', '[]'::jsonb)) x;
    insert into public.campus_admissions (campus_id, school_year, documents, where_to_apply, on_site_only, declared_on)
    values (
      p_campus,
      v_a ->> 'school_year',
      v_docs,
      nullif(v_a ->> 'where_to_apply', ''),
      coalesce((v_a ->> 'on_site_only')::boolean, false),
      p_jour
    );
    for v_st in select e from jsonb_array_elements(coalesce(v_a -> 'steps', '[]'::jsonb)) e loop
      insert into public.campus_admission_steps (campus_id, school_year, step, starts_on, ends_on, label)
      values (
        p_campus,
        v_a ->> 'school_year',
        (v_st ->> 'step')::public.admission_step,
        (v_st ->> 'starts_on')::date,
        nullif(v_st ->> 'ends_on', '')::date,
        nullif(v_st ->> 'label', '')
      );
    end loop;
  end loop;
end;
$$;

create function prive.appliquer_agrement(p_campus uuid, p_proposed jsonb, p_jour date) returns void
language plpgsql volatile set search_path = '' as $$
declare
  v_a jsonb;
  v_pid uuid;
  v_proof text;
  v_issued date;
begin
  delete from public.campus_accreditations where campus_id = p_campus;
  for v_a in select e from jsonb_array_elements(p_proposed -> 'accreditations') e loop
    v_pid := nullif(v_a ->> 'program_id', '')::uuid;
    if v_pid is not null and not exists (
      select 1 from public.campus_programs p
      join public.campus_cycles cc on cc.id = p.campus_cycle_id
      where p.id = v_pid and cc.campus_id = p_campus
    ) then
      raise exception 'La formation visée par cet agrément n''appartient pas à ce site.' using errcode = '22023';
    end if;
    v_proof := nullif(v_a ->> 'proof_path', '');
    if v_proof is not null and v_proof like 'propositions/%'
       and v_proof not like ('propositions/' || p_campus::text || '/%') then
      raise exception 'Le justificatif doit provenir de ce site.' using errcode = '22023';
    end if;
    v_issued := nullif(v_a ->> 'issued_on', '')::date;
    insert into public.campus_accreditations (
      campus_id, program_id, kind, custom_kind, reference, issued_on,
      source_label, source_url, checked_on, evidence, proof_path
    ) values (
      p_campus,
      v_pid,
      (v_a ->> 'kind')::public.accreditation_kind,
      nullif(v_a ->> 'custom_kind', ''),
      v_a ->> 'reference',
      v_issued,
      v_a ->> 'source_label',
      nullif(v_a ->> 'source_url', ''),
      greatest(p_jour, coalesce(v_issued, p_jour)),
      case when v_proof is not null then 'photo' else 'dit_ecole' end,
      v_proof
    );
  end loop;
end;
$$;

-- 5. Extension des hooks `prive.*_ext` (Lots 2 + 3) --------------------------------------------------------------------------

create or replace function prive.etat_editeur_ext(c public.campuses) returns jsonb
language sql stable set search_path = '' as $$
  select jsonb_build_object(
    'enseignement', prive.enseignement_du_site(c),
    'places_effectifs', prive.places_effectifs_du_site(c),
    'formations_superieur', prive.formations_superieur_du_site(c),
    'admission', prive.admission_du_site(c),
    'agrement', prive.agrement_du_site(c),
    'domaines', coalesce((
      select jsonb_agg(jsonb_build_object('slug', ed.slug::text, 'nom', ed.name) order by ed.sort_order, ed.id)
      from public.education_domains ed
    ), '[]'::jsonb)
  );
$$;

create or replace function prive.base_de_rubrique_ext(c public.campuses, p_rubric text) returns jsonb
language plpgsql stable set search_path = '' as $$
begin
  if p_rubric = 'enseignement' then
    return prive.enseignement_du_site(c);
  elsif p_rubric = 'places_effectifs' then
    return prive.places_effectifs_du_site(c);
  elsif p_rubric = 'formations_superieur' then
    return prive.formations_superieur_du_site(c);
  elsif p_rubric = 'admission' then
    return prive.admission_du_site(c);
  elsif p_rubric = 'agrement' then
    return prive.agrement_du_site(c);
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
  elsif p_rubric = 'formations_superieur' then
    return prive.normaliser_formations_superieur(p_proposed);
  elsif p_rubric = 'admission' then
    return prive.normaliser_admission(p_proposed);
  elsif p_rubric = 'agrement' then
    return prive.normaliser_agrement(p_proposed);
  end if;
  return null;
end;
$$;

create or replace function prive.controler_changement_ext(p_rubric text, p_base jsonb, p_proposed jsonb) returns boolean
language plpgsql immutable set search_path = '' as $$
declare
  v_base_cmp jsonb;
begin
  if p_rubric = 'enseignement' then
    if p_base = p_proposed then
      raise exception 'Rien ne change dans l''enseignement de ce site.' using errcode = '22023';
    end if;
    return true;
  elsif p_rubric = 'places_effectifs' then
    v_base_cmp := jsonb_build_object(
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
    if v_base_cmp = p_proposed then
      raise exception 'Rien ne change dans les places et effectifs de ce site.' using errcode = '22023';
    end if;
    return true;
  elsif p_rubric = 'formations_superieur' then
    if p_base = p_proposed then
      raise exception 'Rien ne change dans les formations du supérieur.' using errcode = '22023';
    end if;
    return true;
  elsif p_rubric = 'admission' then
    if p_base = p_proposed then
      raise exception 'Rien ne change dans le calendrier ou les pièces d''admission.' using errcode = '22023';
    end if;
    return true;
  elsif p_rubric = 'agrement' then
    v_base_cmp := jsonb_build_object(
      'accreditations', coalesce((
        select jsonb_agg(jsonb_build_object(
          'program_id', e -> 'program_id',
          'kind', e -> 'kind',
          'custom_kind', e -> 'custom_kind',
          'reference', e -> 'reference',
          'issued_on', e -> 'issued_on',
          'source_label', e -> 'source_label',
          'source_url', e -> 'source_url',
          'proof_path', e -> 'proof_path'
        ))
        from jsonb_array_elements(coalesce(p_base -> 'accreditations', '[]'::jsonb)) e
      ), '[]'::jsonb)
    );
    if v_base_cmp = p_proposed then
      raise exception 'Rien ne change dans les références d''agrément.' using errcode = '22023';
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
  elsif v_p.rubric = 'formations_superieur' then
    v_actuels := prive.formations_superieur_du_site(c);
    if v_actuels is distinct from v_p.base and v_actuels is distinct from v_p.proposed then
      raise exception 'Les formations du supérieur ont changé depuis l''envoi : demande une précision ou refuse.' using errcode = 'PT409';
    end if;
    if v_actuels is distinct from v_p.proposed then
      perform prive.appliquer_formations_superieur(c.id, v_p.proposed, v_jour);
    end if;
    select x.* into c from public.campuses x where x.id = c.id;
    v_revision := prive.tirer_revision_vitrine('formations_superieur', v_p.institution_id, c.id, prive.formations_superieur_du_site(c));
    update prive.revisions_vitrine r set proposal_id = v_p.id where r.revision = v_revision;
    return v_revision;
  elsif v_p.rubric = 'admission' then
    v_actuels := prive.admission_du_site(c);
    if v_actuels is distinct from v_p.base and v_actuels is distinct from v_p.proposed then
      raise exception 'L''admission du site a changé depuis l''envoi : demande une précision ou refuse.' using errcode = 'PT409';
    end if;
    if v_actuels is distinct from v_p.proposed then
      perform prive.appliquer_admission(c.id, v_p.proposed, v_jour);
    end if;
    select x.* into c from public.campuses x where x.id = c.id;
    v_revision := prive.tirer_revision_vitrine('admission', v_p.institution_id, c.id, prive.admission_du_site(c));
    update prive.revisions_vitrine r set proposal_id = v_p.id where r.revision = v_revision;
    return v_revision;
  elsif v_p.rubric = 'agrement' then
    v_actuels := prive.agrement_du_site(c);
    if v_actuels is distinct from v_p.base then
      raise exception 'Les agréments du site ont changé depuis l''envoi : demande une précision ou refuse.' using errcode = 'PT409';
    end if;
    perform prive.appliquer_agrement(c.id, v_p.proposed, v_jour);
    select x.* into c from public.campuses x where x.id = c.id;
    v_revision := prive.tirer_revision_vitrine('agrement', v_p.institution_id, c.id, prive.agrement_du_site(c));
    update prive.revisions_vitrine r set proposal_id = v_p.id where r.revision = v_revision;
    return v_revision;
  end if;
  return null;
end;
$$;

-- 6. Droits ------------------------------------------------------------------------------------------------------------------

revoke all on function
  prive.formations_superieur_du_site(public.campuses),
  prive.admission_du_site(public.campuses),
  prive.agrement_du_site(public.campuses),
  prive.normaliser_formations_superieur(jsonb),
  prive.normaliser_admission(jsonb),
  prive.normaliser_agrement(jsonb),
  prive.appliquer_formations_superieur(uuid, jsonb, date),
  prive.appliquer_admission(uuid, jsonb, date),
  prive.appliquer_agrement(uuid, jsonb, date)
from public, anon, authenticated, service_role;
