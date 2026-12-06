-- Éditeur complet « Mon école → Ma page » — Lot 4 :
--   - Délégation P10 explicite pour les frais (`can_authorize_fees`, distincte de `can_authorize_public_phone`,
--     désactivée par défaut, réservée au rôle `tient_la_page`, administrée via `set_school_membership_fee_delegation`
--     et journalisée dans `prive.journal_mandats`) ;
--   - `frais` : ajout, modification et retrait des lignes de frais (année, cycle, classe, formation du supérieur,
--     montant exact / fourchette / à partir de / 0 FCFA autorisé vs retrait, période, mois facturés, inscription,
--     réinscription, cantine + période, note) avec OUI daté lié aux montants soumis, réservé à `engager_frais` ;
--   - `nouvelles` : ajout, modification et retrait des nouvelles (titre, texte, genre, date, image optionnelle
--     contrôlée « sans enfant ») avec trace d'accord privée dans `prive.post_agreements` (canal `espace_ecole`).

-- 1. Délégation P10 explicite pour les frais ---------------------------------------------------------------------------------

alter table prive.school_invitations
  add column can_authorize_fees boolean not null default false,
  add constraint school_invitations_delegation_frais check (role = 'tient_la_page' or not can_authorize_fees);

alter table public.school_memberships
  add column can_authorize_fees boolean not null default false,
  add constraint school_memberships_delegation_frais check (role = 'tient_la_page' or not can_authorize_fees);

comment on column public.school_memberships.can_authorize_fees is
  'Délégation explicite (P10) permettant à un mandat « Tient la page » d''engager les frais publics du site (`engager_frais`). Distincte de la délégation numéro public, désactivée par défaut.';

alter table prive.journal_mandats drop constraint journal_mandats_action_check;
alter table prive.journal_mandats add constraint journal_mandats_action_check check (action in (
  'invitation_creee', 'invitation_acceptee', 'invitation_annulee', 'invitation_expiree', 'invitation_refusee',
  'mandat_ouvert', 'mandat_suspendu', 'mandat_retabli', 'mandat_retire', 'mandat_quitte',
  'delegation_contact_accordee', 'delegation_contact_retiree',
  'delegation_frais_accordee', 'delegation_frais_retiree',
  'ecole_a_reprendre', 'ecole_reprise'
));

create or replace function prive.mandat_avant_ecriture() returns trigger
language plpgsql security definer set search_path = '' as $$
declare
  v_noms record;
begin
  if tg_op = 'INSERT' then
    if new.status is distinct from 'actif' or new.revoked_at is not null then
      raise exception 'Un mandat s''ouvre actif.' using errcode = '22023';
    end if;
    select * into v_noms from prive.verrouiller_perimetre(new.institution_id, new.campus_id);
    new.institution_name := v_noms.institution_name;
    new.campus_name := v_noms.campus_name;
    new.granted_at := now();
    new.status_changed_at := now();
    return new;
  end if;
  if (new.id, new.account_id, new.institution_id, new.campus_id, new.role, new.institution_name, new.campus_name,
      new.invitation_id, new.reopened_from, new.granted_at)
     is distinct from
     (old.id, old.account_id, old.institution_id, old.campus_id, old.role, old.institution_name, old.campus_name,
      old.invitation_id, old.reopened_from, old.granted_at) then
    raise exception 'Un mandat ne change que d''état : son compte, son périmètre et son origine restent.' using errcode = '42501';
  end if;
  if new.can_authorize_public_phone is distinct from old.can_authorize_public_phone then
    if current_setting('ntanova.delegation_contact_admin', true) is distinct from 'oui' then
      raise exception 'La délégation du numéro public se règle par la fonction dédiée de l''administration.' using errcode = '42501';
    end if;
    if old.status = 'retire' then
      raise exception 'Un mandat retiré ne change plus de délégation.' using errcode = '42501';
    end if;
  end if;
  if new.can_authorize_fees is distinct from old.can_authorize_fees then
    if current_setting('ntanova.delegation_frais_admin', true) is distinct from 'oui' then
      raise exception 'La délégation des frais se règle par la fonction dédiée de l''administration.' using errcode = '42501';
    end if;
    if old.status = 'retire' then
      raise exception 'Un mandat retiré ne change plus de délégation.' using errcode = '42501';
    end if;
  end if;
  if new.status = old.status then
    new.status_changed_at := old.status_changed_at;
    new.revoked_at := old.revoked_at;
    return new;
  end if;
  if old.status = 'retire' then
    raise exception 'Un mandat retiré ne se rouvre pas : une nouvelle invitation, ou la reprise après restauration.'
      using errcode = '42501';
  end if;
  if new.status = 'actif' then
    perform prive.verrouiller_perimetre(new.institution_id, new.campus_id);
  end if;
  new.status_changed_at := now();
  new.revoked_at := case when new.status = 'retire' then now() end;
  return new;
end;
$$;

create or replace function public.school_membership_allows(p_campus uuid, p_action text) returns boolean
language plpgsql stable security definer set search_path = '' as $$
begin
  if p_action is null or p_action not in ('proposer_site', 'proposer_commun', 'autoriser_contact', 'engager_frais') then
    raise exception 'Geste inconnu.' using errcode = '22023';
  end if;
  return exists (
    select 1
    from public.campuses c
    join public.school_memberships m on m.institution_id = c.institution_id and (m.campus_id = c.id or m.campus_id is null)
    where c.id = p_campus and c.trashed_at is null and c.publication <> 'retiree'
      and m.account_id = (select public.current_user_id()) and m.status = 'actif'
      and case p_action
            when 'proposer_site' then true
            when 'proposer_commun' then m.campus_id is null
            when 'autoriser_contact' then (m.role = 'responsable' or m.can_authorize_public_phone)
            when 'engager_frais' then (m.role = 'responsable' or m.can_authorize_fees)
            else false
          end
  );
end;
$$;

create function public.set_school_membership_fee_delegation(p_membership uuid, p_allowed boolean, p_reason text) returns void
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_motif text := btrim(coalesce(p_reason, ''));
  v_m public.school_memberships;
begin
  perform public.exiger_admin_session();
  if p_membership is null or p_allowed is null then
    raise exception 'Désigne le mandat et la décision.' using errcode = '22023';
  end if;
  if char_length(v_motif) not between 3 and 500 then
    raise exception 'Dis pourquoi (3 à 500 caractères).' using errcode = '22023';
  end if;
  select * into v_m from public.school_memberships m where m.id = p_membership for update;
  if not found then
    raise exception 'Mandat introuvable.' using errcode = 'PT404';
  end if;
  if v_m.status = 'retire' then
    raise exception 'Ce mandat est retiré : crée une nouvelle invitation si besoin.' using errcode = 'PT409';
  end if;
  if v_m.role <> 'tient_la_page' then
    raise exception 'Un responsable est déjà autorisé sur les frais : la délégation P10 ne concerne que le rôle « Tient la page ».'
      using errcode = '22023';
  end if;
  if v_m.can_authorize_fees = p_allowed then
    return;
  end if;
  perform set_config('ntanova.delegation_frais_admin', 'oui', true);
  update public.school_memberships m set can_authorize_fees = p_allowed where m.id = p_membership;
  perform set_config('ntanova.delegation_frais_admin', '', true);
  insert into prive.journal_mandats (action, actor, account_id, membership_id, invitation_id, institution_id,
                                     institution_name, campus_id, campus_name, role, reason, details)
  values (
    case when p_allowed then 'delegation_frais_accordee' else 'delegation_frais_retiree' end,
    public.current_user_id(), v_m.account_id, v_m.id, v_m.invitation_id, v_m.institution_id,
    coalesce((select i.name from public.institutions i where i.id = v_m.institution_id), v_m.institution_name),
    v_m.campus_id,
    case when v_m.campus_id is not null then coalesce(
      (select coalesce(nullif(btrim(c.label), ''), c.slug::text) from public.campuses c where c.id = v_m.campus_id),
      v_m.campus_name) end,
    v_m.role, v_motif, '{}'::jsonb
  );
end;
$$;

-- 2. Domaine des rubriques et canal espace_ecole pour les nouvelles ----------------------------------------------------------

alter domain public.rubrique_vitrine drop constraint rubrique_vitrine_check;
alter domain public.rubrique_vitrine add constraint rubrique_vitrine_check check (value in (
  'horaires', 'equipements', 'mot', 'contact',
  'identite_etablissement', 'identite_site', 'logo', 'medias_site', 'localisation',
  'enseignement', 'places_effectifs',
  'formations_superieur', 'admission', 'agrement',
  'frais', 'nouvelles'
));

alter table prive.post_agreements drop constraint post_agreements_channel_check;
alter table prive.post_agreements add constraint post_agreements_channel_check check (
  channel in ('whatsapp', 'appel', 'sur_place', 'autre', 'fondateur', 'espace_ecole')
);

-- 3. Lectures d'état (`frais`, `nouvelles`) ----------------------------------------------------------------------------------

create function prive.frais_du_site(c public.campuses) returns jsonb
language sql stable set search_path = '' as $$
  select jsonb_build_object(
    'fees', coalesce((
      select jsonb_agg(jsonb_build_object(
        'cycle', f.cycle::text,
        'level_label', f.level_label,
        'program_id', f.program_id::text,
        'school_year', f.school_year,
        'minimum', f.minimum,
        'maximum', f.maximum,
        'period', f.period,
        'period_detail', f.period_detail,
        'billed_months', f.billed_months,
        'registration', f.registration,
        're_registration', f.re_registration,
        'canteen', f.canteen,
        'canteen_period', f.canteen_period,
        'note', f.note,
        'confirmed', f.confirmed_on is not null
      ) order by coalesce(f.school_year, '') desc, f.cycle::text collate "C",
                 coalesce(f.level_label, '') collate "C", coalesce(f.program_id::text, ''), f.period collate "C")
      from public.campus_fees f
      where f.campus_id = c.id
    ), '[]'::jsonb)
  );
$$;

create function prive.nouvelles_du_site(c public.campuses) returns jsonb
language sql stable set search_path = '' as $$
  select jsonb_build_object(
    'posts', coalesce((
      select jsonb_agg(jsonb_build_object(
        'id', p.id::text,
        'kind', p.kind::text,
        'title', p.title,
        'body', p.body,
        'published_on', p.published_on::text,
        'media_id', p.media_id::text,
        'media_path', m.storage_path,
        'media_caption', m.caption
      ) order by p.published_on desc, p.id)
      from public.campus_posts p
      left join public.campus_media m on m.id = p.media_id
      where p.campus_id = c.id and p.state = 'publiee'
    ), '[]'::jsonb)
  );
$$;

-- 4. Normalisations (`frais`, `nouvelles`) -----------------------------------------------------------------------------------

create function prive.normaliser_frais(p_proposed jsonb) returns jsonb
language plpgsql immutable set search_path = '' as $$
declare
  v_consent boolean;
  v_list jsonb := '[]'::jsonb;
  v_f jsonb;
  v_cycle text;
  v_label text;
  v_pid text;
  v_yr text;
  v_min integer;
  v_max integer;
  v_per text;
  v_pdet text;
  v_bm smallint;
  v_reg integer;
  v_rereg integer;
  v_cant integer;
  v_cper text;
  v_note text;
begin
  if p_proposed is null or jsonb_typeof(p_proposed) <> 'object'
     or exists (select 1 from jsonb_object_keys(p_proposed) k where k not in ('fees', 'consent'))
     or jsonb_typeof(p_proposed -> 'fees') <> 'array' then
    raise exception 'La proposition de frais est mal formée.' using errcode = '22023';
  end if;
  v_consent := coalesce((p_proposed ->> 'consent')::boolean, false);
  if jsonb_array_length(p_proposed -> 'fees') > 60 then
    raise exception 'Soixante lignes de frais au plus par site.' using errcode = '22023';
  end if;
  if jsonb_array_length(p_proposed -> 'fees') > 0 and not v_consent then
    raise exception 'Confirmez explicitement votre accord daté pour publier ces frais.' using errcode = '22023';
  end if;

  for v_f in select e from jsonb_array_elements(p_proposed -> 'fees') e loop
    if jsonb_typeof(v_f) <> 'object' then
      raise exception 'Ligne de frais mal formée.' using errcode = '22023';
    end if;
    v_cycle := btrim(coalesce(v_f ->> 'cycle', ''));
    begin perform v_cycle::public.niveau; exception when check_violation then
      raise exception 'Cycle inconnu : %.', v_cycle using errcode = '22023';
    end;
    v_label := nullif(btrim(coalesce(v_f ->> 'level_label', '')), '');
    if v_label is not null and char_length(v_label) > 40 then
      raise exception 'Le nom de classe tient en 40 caractères au plus.' using errcode = '22023';
    end if;
    v_pid := nullif(btrim(coalesce(v_f ->> 'program_id', '')), '');
    if v_pid is not null then
      begin perform v_pid::uuid; exception when invalid_text_representation then
        raise exception 'Identifiant de formation invalide.' using errcode = '22023';
      end;
    end if;
    v_yr := nullif(btrim(coalesce(v_f ->> 'school_year', '')), '');
    if v_yr is not null and char_length(v_yr) > 30 then
      raise exception 'L''année scolaire tient en 30 caractères au plus.' using errcode = '22023';
    end if;
    begin
      v_min := (v_f ->> 'minimum')::integer;
    exception when others then
      raise exception 'Indiquez un montant minimum valide en FCFA.' using errcode = '22023';
    end;
    if v_min is null or v_min < 0 or v_min > 50000000 then
      raise exception 'Le montant minimum doit être compris entre 0 et 50 000 000 FCFA.' using errcode = '22023';
    end if;
    v_max := null;
    if v_f ? 'maximum' and jsonb_typeof(v_f -> 'maximum') <> 'null' then
      begin v_max := (v_f ->> 'maximum')::integer; exception when others then
        raise exception 'Montant maximum invalide.' using errcode = '22023';
      end;
      if v_max < v_min or v_max > 50000000 then
        raise exception 'Le montant maximum doit être supérieur ou égal au minimum.' using errcode = '22023';
      end if;
    end if;
    v_per := btrim(coalesce(v_f ->> 'period', ''));
    if v_per not in ('mois', 'trimestre', 'annee', 'autre') then
      raise exception 'Période inconnue : %.', v_per using errcode = '22023';
    end if;
    v_pdet := nullif(btrim(coalesce(v_f ->> 'period_detail', '')), '');
    if (v_per = 'autre') <> (v_pdet is not null) then
      raise exception 'Précisez la période uniquement lorsqu''elle est « autre ».' using errcode = '22023';
    end if;
    if v_pdet is not null and char_length(v_pdet) > 80 then
      raise exception 'La précision de période tient en 80 caractères au plus.' using errcode = '22023';
    end if;
    v_bm := null;
    if v_f ? 'billed_months' and jsonb_typeof(v_f -> 'billed_months') <> 'null' then
      v_bm := (v_f ->> 'billed_months')::smallint;
      if v_bm < 1 or v_bm > 12 then
        raise exception 'Les mois facturés doivent être compris entre 1 et 12.' using errcode = '22023';
      end if;
      if v_per <> 'mois' then
        raise exception 'Le nombre de mois facturés ne s''indique que pour un tarif au mois.' using errcode = '22023';
      end if;
    end if;
    v_reg := case when v_f ? 'registration' and jsonb_typeof(v_f -> 'registration') <> 'null'
      then (v_f ->> 'registration')::integer else null end;
    if v_reg is not null and (v_reg < 0 or v_reg > 50000000) then
      raise exception 'Montant d''inscription invalide.' using errcode = '22023';
    end if;
    v_rereg := case when v_f ? 're_registration' and jsonb_typeof(v_f -> 're_registration') <> 'null'
      then (v_f ->> 're_registration')::integer else null end;
    if v_rereg is not null and (v_rereg < 0 or v_rereg > 50000000) then
      raise exception 'Montant de réinscription invalide.' using errcode = '22023';
    end if;
    v_cant := case when v_f ? 'canteen' and jsonb_typeof(v_f -> 'canteen') <> 'null'
      then (v_f ->> 'canteen')::integer else null end;
    v_cper := nullif(btrim(coalesce(v_f ->> 'canteen_period', '')), '');
    if (v_cant is null) <> (v_cper is null) then
      raise exception 'Indiquez à la fois le montant et la période de la cantine.' using errcode = '22023';
    end if;
    if v_cant is not null and (v_cant < 0 or v_cant > 50000000 or v_cper not in ('jour', 'mois', 'trimestre', 'annee')) then
      raise exception 'Montant ou période de cantine invalide.' using errcode = '22023';
    end if;
    v_note := nullif(btrim(coalesce(v_f ->> 'note', '')), '');
    if v_note is not null and char_length(v_note) > 300 then
      raise exception 'La note sur les frais tient en 300 caractères au plus.' using errcode = '22023';
    end if;

    v_list := v_list || jsonb_build_object(
      'cycle', v_cycle,
      'level_label', v_label,
      'program_id', v_pid,
      'school_year', v_yr,
      'minimum', v_min,
      'maximum', v_max,
      'period', v_per,
      'period_detail', v_pdet,
      'billed_months', v_bm,
      'registration', v_reg,
      're_registration', v_rereg,
      'canteen', v_cant,
      'canteen_period', v_cper,
      'note', v_note
    );
  end loop;

  if jsonb_array_length(v_list) > 0 then
    if jsonb_array_length(v_list) <> (
      select count(distinct jsonb_build_array(
        e ->> 'cycle', coalesce(e ->> 'level_label', ''), coalesce(e ->> 'program_id', ''),
        e ->> 'period', coalesce(e ->> 'period_detail', ''), coalesce(e ->> 'school_year', '')
      ))
      from jsonb_array_elements(v_list) e
    ) then
      raise exception 'Deux lignes de frais visent exactement la même classe, formation, période et année.' using errcode = '22023';
    end if;
    select jsonb_agg(e order by coalesce(e ->> 'school_year', '') desc, e ->> 'cycle' collate "C",
      coalesce(e ->> 'level_label', '') collate "C", coalesce(e ->> 'program_id', ''), e ->> 'period' collate "C")
    into v_list from jsonb_array_elements(v_list) e;
  end if;

  return jsonb_build_object('consent', v_consent, 'fees', v_list);
end;
$$;

create function prive.normaliser_nouvelles(p_proposed jsonb) returns jsonb
language plpgsql immutable set search_path = '' as $$
declare
  v_list jsonb := '[]'::jsonb;
  v_p jsonb;
  v_id text;
  v_kind text;
  v_title text;
  v_body text;
  v_pub date;
  v_mid text;
  v_mpath text;
  v_mthumb text;
  v_mcap text;
  v_nc boolean;
begin
  if p_proposed is null or jsonb_typeof(p_proposed) <> 'object'
     or exists (select 1 from jsonb_object_keys(p_proposed) k where k not in ('posts'))
     or jsonb_typeof(p_proposed -> 'posts') <> 'array' then
    raise exception 'La proposition de nouvelles est mal formée.' using errcode = '22023';
  end if;
  if jsonb_array_length(p_proposed -> 'posts') > 20 then
    raise exception 'Vingt nouvelles publiées au plus par site.' using errcode = '22023';
  end if;

  for v_p in select e from jsonb_array_elements(p_proposed -> 'posts') e loop
    if jsonb_typeof(v_p) <> 'object' then
      raise exception 'Nouvelle mal formée.' using errcode = '22023';
    end if;
    v_id := nullif(btrim(coalesce(v_p ->> 'id', '')), '');
    if v_id is not null then
      begin perform v_id::uuid; exception when invalid_text_representation then
        raise exception 'Identifiant de nouvelle invalide.' using errcode = '22023';
      end;
    end if;
    v_kind := btrim(coalesce(v_p ->> 'kind', ''));
    begin perform v_kind::public.post_kind; exception when check_violation then
      raise exception 'Genre de nouvelle inconnu : %.', v_kind using errcode = '22023';
    end;
    v_title := nullif(btrim(coalesce(v_p ->> 'title', '')), '');
    if v_title is null or char_length(v_title) > 80 then
      raise exception 'Indiquez un titre court pour chaque nouvelle (1 à 80 caractères).' using errcode = '22023';
    end if;
    v_body := nullif(btrim(coalesce(v_p ->> 'body', '')), '');
    if v_body is null or char_length(v_body) > 400 then
      raise exception 'Rédigez le texte de chaque nouvelle (1 à 400 caractères).' using errcode = '22023';
    end if;
    begin
      v_pub := (v_p ->> 'published_on')::date;
    exception when others then
      raise exception 'Indiquez une date de publication valide pour chaque nouvelle.' using errcode = '22023';
    end;
    if v_pub is null then
      raise exception 'Indiquez une date de publication pour chaque nouvelle.' using errcode = '22023';
    end if;
    v_mid := nullif(btrim(coalesce(v_p ->> 'media_id', '')), '');
    if v_mid is not null then
      begin perform v_mid::uuid; exception when invalid_text_representation then
        raise exception 'Identifiant d''image invalide.' using errcode = '22023';
      end;
    end if;
    v_mpath := nullif(btrim(coalesce(v_p ->> 'new_media_path', '')), '');
    v_mthumb := nullif(btrim(coalesce(v_p ->> 'new_media_thumb_path', '')), '');
    v_mcap := nullif(btrim(coalesce(v_p ->> 'media_caption', '')), '');
    if v_mcap is not null and char_length(v_mcap) > 60 then
      raise exception 'La légende d''image tient en 60 caractères au plus.' using errcode = '22023';
    end if;
    v_nc := coalesce((v_p ->> 'no_children_confirmed')::boolean, false);
    if v_mpath is not null then
      if v_mpath !~ '^propositions/[0-9a-f-]{36}/[a-z0-9][a-z0-9_.-]{0,120}$' then
        raise exception 'Chemin d''image de nouvelle invalide.' using errcode = '22023';
      end if;
      if not v_nc then
        raise exception 'Confirmez qu''aucun enfant n''est reconnaissable sur la photo.' using errcode = '22023';
      end if;
    end if;

    v_list := v_list || jsonb_build_object(
      'id', v_id,
      'kind', v_kind,
      'title', v_title,
      'body', v_body,
      'published_on', v_pub::text,
      'media_id', v_mid,
      'new_media_path', v_mpath,
      'new_media_thumb_path', v_mthumb,
      'media_caption', v_mcap,
      'no_children_confirmed', case when v_mpath is not null then true else false end
    );
  end loop;

  if jsonb_array_length(v_list) > 0 then
    select jsonb_agg(e order by e ->> 'published_on' desc, e ->> 'title' collate "C", coalesce(e ->> 'id', ''))
    into v_list from jsonb_array_elements(v_list) e;
  end if;

  return jsonb_build_object('posts', v_list);
end;
$$;

-- 5. Application (`frais`, `nouvelles`) --------------------------------------------------------------------------------------

create function prive.appliquer_frais(p_campus uuid, p_proposed jsonb, p_jour date) returns void
language plpgsql volatile set search_path = '' as $$
declare
  v_f jsonb;
  v_cycle public.niveau;
  v_pid uuid;
  v_consent boolean := coalesce((p_proposed ->> 'consent')::boolean, false);
begin
  delete from public.campus_fees where campus_id = p_campus;
  for v_f in select e from jsonb_array_elements(p_proposed -> 'fees') e loop
    v_cycle := (v_f ->> 'cycle')::public.niveau;
    if not exists (select 1 from public.campus_cycles cc where cc.campus_id = p_campus and cc.cycle = v_cycle) then
      raise exception 'Le cycle « % » n''est pas actif sur ce site.', v_cycle using errcode = '22023';
    end if;
    v_pid := nullif(v_f ->> 'program_id', '')::uuid;
    if v_pid is not null and not exists (
      select 1 from public.campus_programs p
      join public.campus_cycles cc on cc.id = p.campus_cycle_id
      where p.id = v_pid and cc.campus_id = p_campus
    ) then
      raise exception 'La formation visée par ces frais n''appartient pas à ce site.' using errcode = '22023';
    end if;
    insert into public.campus_fees (
      campus_id, cycle, level_label, program_id, school_year, minimum, maximum, period, period_detail,
      billed_months, registration, re_registration, canteen, canteen_period, note,
      declared_on, confirmed_on, source, evidence
    ) values (
      p_campus,
      v_cycle,
      nullif(v_f ->> 'level_label', ''),
      v_pid,
      nullif(v_f ->> 'school_year', ''),
      (v_f ->> 'minimum')::integer,
      case when jsonb_typeof(v_f -> 'maximum') = 'number' then (v_f ->> 'maximum')::integer else null end,
      v_f ->> 'period',
      nullif(v_f ->> 'period_detail', ''),
      case when jsonb_typeof(v_f -> 'billed_months') = 'number' then (v_f ->> 'billed_months')::smallint else null end,
      case when jsonb_typeof(v_f -> 'registration') = 'number' then (v_f ->> 'registration')::integer else null end,
      case when jsonb_typeof(v_f -> 're_registration') = 'number' then (v_f ->> 're_registration')::integer else null end,
      case when jsonb_typeof(v_f -> 'canteen') = 'number' then (v_f ->> 'canteen')::integer else null end,
      nullif(v_f ->> 'canteen_period', ''),
      nullif(v_f ->> 'note', ''),
      p_jour,
      case when v_consent then p_jour else null end,
      'ecole',
      'declaration'
    );
  end loop;
end;
$$;

create function prive.appliquer_nouvelles(p_campus uuid, p_proposed jsonb, p_jour date, p_admin uuid) returns void
language plpgsql volatile set search_path = '' as $$
declare
  v_kept_ids uuid[] := '{}'::uuid[];
  v_p jsonb;
  v_id uuid;
  v_mid uuid;
  v_mpath text;
  v_old record;
begin
  for v_p in select e from jsonb_array_elements(p_proposed -> 'posts') e loop
    if nullif(v_p ->> 'id', '') is not null then
      v_kept_ids := array_append(v_kept_ids, (v_p ->> 'id')::uuid);
    end if;
  end loop;

  -- Retirer (état 'retiree' + trace d'accord) les nouvelles supprimées par l'école.
  for v_old in
    select id, title from public.campus_posts
    where campus_id = p_campus and state = 'publiee' and not (id = any(v_kept_ids))
  loop
    update public.campus_posts set state = 'retiree', withdrawn_at = now() where id = v_old.id;
    insert into prive.post_agreements (post_id, campus_id, action, agreed_role, channel, agreed_on, snapshot, recorded_by)
    values (v_old.id, p_campus, 'retrait', 'autre', 'espace_ecole', p_jour, jsonb_build_object('title', v_old.title), p_admin);
  end loop;

  for v_p in select e from jsonb_array_elements(p_proposed -> 'posts') e loop
    v_mid := nullif(v_p ->> 'media_id', '')::uuid;
    v_mpath := nullif(v_p ->> 'new_media_path', '');
    if v_mpath is not null then
      if v_mpath not like ('propositions/' || p_campus::text || '/%') then
        raise exception 'L''image d''une nouvelle doit provenir de ce site.' using errcode = '42501';
      end if;
      insert into public.campus_media (
        campus_id, kind, subject, storage_path, thumb_path, caption, source,
        is_public, child_free_checked_at, checked_by, created_by
      ) values (
        p_campus, 'gallery', 'activite', v_mpath, nullif(v_p ->> 'new_media_thumb_path', ''),
        nullif(v_p ->> 'media_caption', ''), 'ecole', true, now(), p_admin, p_admin
      ) returning id into v_mid;
    end if;

    if nullif(v_p ->> 'id', '') is not null then
      v_id := (v_p ->> 'id')::uuid;
      update public.campus_posts set
        kind = (v_p ->> 'kind')::public.post_kind,
        title = v_p ->> 'title',
        body = v_p ->> 'body',
        published_on = (v_p ->> 'published_on')::date,
        media_id = v_mid,
        provided_by_school = true
      where id = v_id and campus_id = p_campus;
      insert into prive.post_agreements (post_id, campus_id, action, agreed_role, channel, agreed_on, snapshot, recorded_by)
      values (v_id, p_campus, 'modification', 'autre', 'espace_ecole', p_jour, v_p, p_admin);
    else
      insert into public.campus_posts (
        campus_id, kind, title, body, published_on, media_id, provided_by_school, state, created_by
      ) values (
        p_campus,
        (v_p ->> 'kind')::public.post_kind,
        v_p ->> 'title',
        v_p ->> 'body',
        (v_p ->> 'published_on')::date,
        v_mid,
        true,
        'publiee',
        p_admin
      ) returning id into v_id;
      insert into prive.post_agreements (post_id, campus_id, action, agreed_role, channel, agreed_on, snapshot, recorded_by)
      values (v_id, p_campus, 'publication', 'autre', 'espace_ecole', p_jour, v_p, p_admin);
    end if;
  end loop;
end;
$$;

-- 6. Garde P10 à la soumission (`frais` exige `engager_frais`) ---------------------------------------------------------------

alter function prive.inserer_proposition(uuid, uuid, text, jsonb, jsonb, uuid, boolean, text)
  rename to inserer_proposition_avant_lot4;

create function prive.inserer_proposition(
  p_id uuid, p_campus uuid, p_rubric text, p_base jsonb, p_proposed jsonb,
  p_batch_id uuid default null, p_urgent boolean default false, p_urgent_reason text default null
) returns table (proposal_id uuid, status public.statut_proposition, submitted_at timestamptz, replayed boolean)
language plpgsql volatile set search_path = '' as $$
begin
  if p_rubric = 'frais' and not public.school_membership_allows(p_campus, 'engager_frais') then
    raise exception 'Votre accès ne permet pas d''engager les frais publics de ce site (délégation P10 requise).'
      using errcode = '42501';
  end if;
  return query select * from prive.inserer_proposition_avant_lot4(
    p_id, p_campus, p_rubric, p_base, p_proposed, p_batch_id, p_urgent, p_urgent_reason
  );
end;
$$;

-- 7. Extension des hooks `prive.*_ext` (Lots 2 + 3 + 4) ----------------------------------------------------------------------

create or replace function prive.etat_editeur_ext(c public.campuses) returns jsonb
language sql stable set search_path = '' as $$
  select jsonb_build_object(
    'enseignement', prive.enseignement_du_site(c),
    'places_effectifs', prive.places_effectifs_du_site(c),
    'formations_superieur', prive.formations_superieur_du_site(c),
    'admission', prive.admission_du_site(c),
    'agrement', prive.agrement_du_site(c),
    'frais', prive.frais_du_site(c),
    'nouvelles', prive.nouvelles_du_site(c),
    'domaines', coalesce((
      select jsonb_agg(jsonb_build_object('slug', ed.slug::text, 'nom', ed.name) order by ed.sort_order, ed.id)
      from public.education_domains ed
    ), '[]'::jsonb)
  );
$$;

create or replace function prive.base_de_rubrique_ext(c public.campuses, p_rubric text) returns jsonb
language plpgsql stable set search_path = '' as $$
begin
  if p_rubric = 'enseignement' then return prive.enseignement_du_site(c);
  elsif p_rubric = 'places_effectifs' then return prive.places_effectifs_du_site(c);
  elsif p_rubric = 'formations_superieur' then return prive.formations_superieur_du_site(c);
  elsif p_rubric = 'admission' then return prive.admission_du_site(c);
  elsif p_rubric = 'agrement' then return prive.agrement_du_site(c);
  elsif p_rubric = 'frais' then return prive.frais_du_site(c);
  elsif p_rubric = 'nouvelles' then return prive.nouvelles_du_site(c);
  end if;
  return null;
end;
$$;

create or replace function prive.normaliser_proposition_ext(p_rubric text, p_proposed jsonb) returns jsonb
language plpgsql immutable set search_path = '' as $$
begin
  if p_rubric = 'enseignement' then return prive.normaliser_enseignement(p_proposed);
  elsif p_rubric = 'places_effectifs' then return prive.normaliser_places_effectifs(p_proposed);
  elsif p_rubric = 'formations_superieur' then return prive.normaliser_formations_superieur(p_proposed);
  elsif p_rubric = 'admission' then return prive.normaliser_admission(p_proposed);
  elsif p_rubric = 'agrement' then return prive.normaliser_agrement(p_proposed);
  elsif p_rubric = 'frais' then return prive.normaliser_frais(p_proposed);
  elsif p_rubric = 'nouvelles' then return prive.normaliser_nouvelles(p_proposed);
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
          'program_id', e -> 'program_id', 'kind', e -> 'kind', 'custom_kind', e -> 'custom_kind',
          'reference', e -> 'reference', 'issued_on', e -> 'issued_on',
          'source_label', e -> 'source_label', 'source_url', e -> 'source_url', 'proof_path', e -> 'proof_path'
        ))
        from jsonb_array_elements(coalesce(p_base -> 'accreditations', '[]'::jsonb)) e
      ), '[]'::jsonb)
    );
    if v_base_cmp = p_proposed then
      raise exception 'Rien ne change dans les références d''agrément.' using errcode = '22023';
    end if;
    return true;
  elsif p_rubric = 'frais' then
    v_base_cmp := coalesce((
      select jsonb_agg(e - 'confirmed')
      from jsonb_array_elements(coalesce(p_base -> 'fees', '[]'::jsonb)) e
    ), '[]'::jsonb);
    if v_base_cmp = (p_proposed -> 'fees')
       and not exists (
         select 1 from jsonb_array_elements(coalesce(p_base -> 'fees', '[]'::jsonb)) e
         where coalesce((e ->> 'confirmed')::boolean, false) = false
       ) then
      raise exception 'Rien ne change dans les frais de ce site.' using errcode = '22023';
    end if;
    return true;
  elsif p_rubric = 'nouvelles' then
    v_base_cmp := coalesce((
      select jsonb_agg(jsonb_build_object(
        'id', e -> 'id', 'kind', e -> 'kind', 'title', e -> 'title', 'body', e -> 'body',
        'published_on', e -> 'published_on', 'media_id', e -> 'media_id',
        'new_media_path', null, 'new_media_thumb_path', null,
        'media_caption', e -> 'media_caption', 'no_children_confirmed', false
      ))
      from jsonb_array_elements(coalesce(p_base -> 'posts', '[]'::jsonb)) e
    ), '[]'::jsonb);
    if v_base_cmp = (p_proposed -> 'posts') then
      raise exception 'Rien ne change dans les nouvelles de ce site.' using errcode = '22023';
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
  elsif v_p.rubric = 'frais' then
    v_actuels := prive.frais_du_site(c);
    if v_actuels is distinct from v_p.base then
      raise exception 'Les frais du site ont changé depuis l''envoi : demande une précision ou refuse.' using errcode = 'PT409';
    end if;
    perform prive.appliquer_frais(c.id, v_p.proposed, v_jour);
    select x.* into c from public.campuses x where x.id = c.id;
    v_revision := prive.tirer_revision_vitrine('frais', v_p.institution_id, c.id, prive.frais_du_site(c));
    update prive.revisions_vitrine r set proposal_id = v_p.id where r.revision = v_revision;
    return v_revision;
  elsif v_p.rubric = 'nouvelles' then
    v_actuels := prive.nouvelles_du_site(c);
    if v_actuels is distinct from v_p.base then
      raise exception 'Les nouvelles du site ont changé depuis l''envoi : demande une précision ou refuse.' using errcode = 'PT409';
    end if;
    perform prive.appliquer_nouvelles(c.id, v_p.proposed, v_jour, v_admin);
    select x.* into c from public.campuses x where x.id = c.id;
    v_revision := prive.tirer_revision_vitrine('nouvelles', v_p.institution_id, c.id, prive.nouvelles_du_site(c));
    update prive.revisions_vitrine r set proposal_id = v_p.id where r.revision = v_revision;
    return v_revision;
  end if;
  return null;
end;
$$;

-- 8. Droits ------------------------------------------------------------------------------------------------------------------

revoke all on function
  prive.frais_du_site(public.campuses),
  prive.nouvelles_du_site(public.campuses),
  prive.normaliser_frais(jsonb),
  prive.normaliser_nouvelles(jsonb),
  prive.appliquer_frais(uuid, jsonb, date),
  prive.appliquer_nouvelles(uuid, jsonb, date, uuid),
  prive.inserer_proposition_avant_lot4(uuid, uuid, text, jsonb, jsonb, uuid, boolean, text),
  prive.inserer_proposition(uuid, uuid, text, jsonb, jsonb, uuid, boolean, text),
  public.set_school_membership_fee_delegation(uuid, boolean, text)
from public, anon, authenticated, service_role;

grant execute on function
  public.set_school_membership_fee_delegation(uuid, boolean, text)
to authenticated;
