-- Retour arrière de `20261209100000_contact_propose_par_l_ecole.sql` (lot C2-b, contact et inscriptions proposés par l'école).
-- Hors du dossier des migrations : à la main, sur ordre, après une sauvegarde, puis
--   pnpm exec supabase migration repair --status reverted 20261209100000 --linked
--
-- D'abord le code : la migration est compatible avec le code d'avant elle (`campus_enrollment_deadlines` reste lisible,
-- les fonctions gardent leurs paramètres, `public_campuses` et `admin_page_proposals` ajoutent leurs colonnes en fin de
-- ligne). Revenir au code d'avant suffit le plus souvent ; ce script ne sert que si la base elle-même pose problème.
--
-- Le script REFUSE dès qu'une proposition `contact` existe, ou qu'un accord/historique vient de l'espace école :
--   select id, status, campus_id, submitted_at from prive.page_proposals where rubric = 'contact';
-- Dans ce cas, revenir au code d'avant seulement, et garder la base.

begin;

do $$
begin
  if to_regclass('prive.revisions_contact') is null then
    raise exception 'Les révisions du contact sont introuvables : retour refusé. Vérifier l''état de la base avant tout retour.';
  end if;
  if exists (select 1 from prive.page_proposals where rubric = 'contact') then
    raise exception 'Des propositions de contact existent : retour de la base refusé (revenir au code d''avant seulement).';
  end if;
  if exists (select 1 from prive.public_contact_agreements where proposal_id is not null or channel = 'espace_ecole') then
    raise exception 'Des accords de contact viennent de l''espace école : retour de la base refusé.';
  end if;
  if exists (select 1 from prive.campus_enrollment_history where proposal_id is not null) then
    raise exception 'Des écritures d''inscriptions viennent de l''espace école : retour de la base refusé.';
  end if;
end;
$$;

drop trigger page_proposals_contact_a_reverifier on prive.page_proposals;
drop trigger campus_enrollment_deadlines_revision on public.campus_enrollment_deadlines;
drop trigger campuses_contact_revision on public.campuses;

-- La projection publique d'avant (`20261207100000`) -----------------------------------------------------------------------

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
  coalesce(h.shifts::text[], '{}'::text[]) as shifts,
  c.teaching_languages::text[] as teaching_languages,
  c.profile_declared_on,
  c.profile_source,
  sp.public_number as same_place_number,
  case when sp.id is not null then coalesce(spi.name || ' — ' || sp.label, spi.name) end as same_place_name,
  case when c.public_phone is null then c.sign_phone end as signboard_phone,
  (c.public_phone is not null and c.public_phone = c.sign_phone) as public_phone_on_signboard,
  h.revision as shifts_revision,
  e.revision as facts_revision,
  coalesce(e.facts, '[]'::jsonb) as facts,
  case when c.verification_state = 'verifiee' and c.trashed_at is null then m.revision end as statement_revision,
  case when c.verification_state = 'verifiee' and c.trashed_at is null then m.body end as statement_body,
  case when c.verification_state = 'verifiee' and c.trashed_at is null then m.stated_on end as statement_stated_on
from public.campuses c
join public.institutions i on i.id = c.institution_id
join public.geo_divisions d on d.id = c.division_id
left join public.campuses sp
  on sp.id = c.same_place_as_campus_id and sp.publication = 'publiee' and sp.trashed_at is null
left join public.institutions spi on spi.id = sp.institution_id
left join prive.horaires_a_publier h on h.campus_id = c.id
left join prive.equipements_a_publier e on e.campus_id = c.id
left join prive.mot_a_publier m on m.institution_id = c.institution_id
where c.publication = 'publiee';
revoke all on table public.public_campuses from public, anon, authenticated, service_role;
grant select on table public.public_campuses to anon, authenticated;

drop view prive.contact_a_publier;

-- Les fonctions d'avant (`20261207100000` et `20261108190100`) ------------------------------------------------------------

create or replace function public.remove_campus_enrollment_deadline(p_campus uuid, p_deadline_id uuid) returns void
language plpgsql security definer set search_path = '' as $$
declare v_avant jsonb;
begin
  perform public.exiger_admin_session();
  delete from public.campus_enrollment_deadlines d where d.id = p_deadline_id and d.campus_id = p_campus returning to_jsonb(d) into v_avant;
  if not found then raise exception 'Date d’inscription introuvable.' using errcode = 'P0002'; end if;
  update public.campuses set updated_at = now() where id = p_campus;
  insert into prive.campus_enrollment_history (deadline_id, campus_id, action, before_data, recorded_by)
  values (p_deadline_id, p_campus, 'retrait', v_avant, public.current_user_id());
end;
$$;

create or replace function prive.base_de_rubrique(c public.campuses, p_rubric text) returns jsonb
language sql stable set search_path = '' as $$
  select case p_rubric
    when 'horaires' then jsonb_build_object(
      'shifts', to_jsonb(coalesce((select array_agg(s order by s) from unnest(c.shifts::text[]) s), '{}'::text[])),
      'source', c.shifts_source, 'declared_on', c.shifts_declared_on)
    when 'equipements' then jsonb_build_object('facts', prive.equipements_du_site(c.id, false))
    when 'mot' then prive.mot_de_l_etablissement(c.institution_id)
  end;
$$;

create or replace function prive.normaliser_proposition(p_rubric text, p_proposed jsonb) returns jsonb
language plpgsql immutable set search_path = '' as $$
declare
  v text[];
  v_changements jsonb := '[]'::jsonb;
  v_ch jsonb;
  v_cle text;
  v_nom text;
  v_etat text;
  v_note text;
  v_texte text;
begin
  if p_rubric = 'horaires' then
    if p_proposed is null or jsonb_typeof(p_proposed) <> 'object' or jsonb_typeof(p_proposed -> 'shifts') <> 'array'
       or exists (select 1 from jsonb_object_keys(p_proposed) k where k <> 'shifts')
       or exists (select 1 from jsonb_array_elements(p_proposed -> 'shifts') e where jsonb_typeof(e) <> 'string') then
      raise exception 'Les horaires proposés sont mal formés.' using errcode = '22023';
    end if;
    select coalesce(array_agg(distinct x order by x), '{}') into v from jsonb_array_elements_text(p_proposed -> 'shifts') x;
    if cardinality(v) = 0 then
      raise exception 'Choisissez au moins un horaire.' using errcode = '22023';
    end if;
    if exists (select 1 from unnest(v) x where x not in ('matin', 'apres_midi', 'journee', 'soir')) then
      raise exception 'Un horaire proposé n''est pas connu.' using errcode = '22023';
    end if;
    return jsonb_build_object('shifts', to_jsonb(v));
  end if;

  if p_rubric = 'equipements' then
    if p_proposed is null or jsonb_typeof(p_proposed) <> 'object' or jsonb_typeof(p_proposed -> 'changes') <> 'array'
       or exists (select 1 from jsonb_object_keys(p_proposed) k where k <> 'changes') then
      raise exception 'Les équipements proposés sont mal formés.' using errcode = '22023';
    end if;
    if jsonb_array_length(p_proposed -> 'changes') = 0 then
      raise exception 'Changez au moins un équipement.' using errcode = '22023';
    end if;
    if jsonb_array_length(p_proposed -> 'changes') > 40 then
      raise exception 'Trop de changements à la fois (40 au plus).' using errcode = '22023';
    end if;
    for v_ch in select e from jsonb_array_elements(p_proposed -> 'changes') e loop
      if jsonb_typeof(v_ch) <> 'object'
         or exists (select 1 from jsonb_object_keys(v_ch) k where k not in ('key', 'label', 'value', 'note'))
         or jsonb_typeof(v_ch -> 'key') is distinct from 'string' or jsonb_typeof(v_ch -> 'value') is distinct from 'string'
         or coalesce(jsonb_typeof(v_ch -> 'label'), 'null') not in ('string', 'null')
         or coalesce(jsonb_typeof(v_ch -> 'note'), 'null') not in ('string', 'null') then
        raise exception 'Un équipement proposé est mal formé.' using errcode = '22023';
      end if;
      v_cle := v_ch ->> 'key';
      v_etat := v_ch ->> 'value';
      begin
        perform v_cle::public.equipment_key, v_etat::public.equipment_state;
      exception when check_violation then
        raise exception 'Un équipement ou un état proposé n''est pas connu.' using errcode = '22023';
      end;
      v_nom := nullif(btrim(v_ch ->> 'label'), '');
      if (v_cle = 'autre') <> (v_nom is not null) or char_length(v_nom) > 80 then
        raise exception 'Nommez cet autre équipement (80 caractères au plus) ; les autres n''ont pas de nom à donner.'
          using errcode = '22023';
      end if;
      v_note := nullif(btrim(v_ch ->> 'note'), '');
      if v_note is not null and (char_length(v_note) > 300 or v_etat = 'non_precise') then
        raise exception 'Une précision accompagne « il y en a » ou « il n''y en a pas » (300 caractères au plus).'
          using errcode = '22023';
      end if;
      v_changements := v_changements || jsonb_build_object('key', v_cle, 'label', v_nom, 'value', v_etat, 'note', v_note);
    end loop;
    if jsonb_array_length(v_changements) <> (select count(distinct jsonb_build_array(e -> 'key', e -> 'label'))
                                            from jsonb_array_elements(v_changements) e) then
      raise exception 'Un même équipement est proposé deux fois.' using errcode = '22023';
    end if;
    select jsonb_agg(e order by e ->> 'key' collate "C", e ->> 'label' collate "C" nulls first) into v_changements
    from jsonb_array_elements(v_changements) e;
    return jsonb_build_object('changes', v_changements);
  end if;

  if p_rubric = 'mot' then
    if p_proposed is null or jsonb_typeof(p_proposed) <> 'object' or not (p_proposed ? 'body')
       or exists (select 1 from jsonb_object_keys(p_proposed) k where k <> 'body')
       or jsonb_typeof(p_proposed -> 'body') not in ('string', 'null') then
      raise exception 'Le mot proposé est mal formé.' using errcode = '22023';
    end if;
    v_texte := nullif(btrim(p_proposed ->> 'body'), '');
    if jsonb_typeof(p_proposed -> 'body') = 'string' and v_texte is null then
      raise exception 'Écrivez le mot de la direction, ou proposez son retrait.' using errcode = '22023';
    end if;
    if char_length(v_texte) > 400 then
      raise exception 'Le mot de la direction tient en 400 caractères au plus.' using errcode = '22023';
    end if;
    return jsonb_build_object('body', v_texte);
  end if;

  raise exception 'Cette rubrique ne se corrige pas encore depuis l''espace école.' using errcode = '22023';
end;
$$;

create or replace function prive.controler_changement(p_rubric text, p_base jsonb, p_proposed jsonb) returns void
language plpgsql immutable set search_path = '' as $$
declare
  v_ch jsonb;
  v_ligne jsonb;
begin
  if p_rubric = 'horaires' then
    if p_proposed -> 'shifts' = p_base -> 'shifts' then
      raise exception 'Rien ne change : ces horaires sont déjà enregistrés dans le catalogue.' using errcode = '22023';
    end if;
    return;
  end if;
  if p_rubric = 'mot' then
    if (p_proposed ->> 'body') is null and (p_base ->> 'body') is null then
      raise exception 'Rien ne change : l''établissement n''a pas de mot de la direction à retirer.' using errcode = '22023';
    end if;
    if (p_proposed ->> 'body') is not distinct from (p_base ->> 'body') then
      raise exception 'Rien ne change : ce mot est déjà celui de l''établissement.' using errcode = '22023';
    end if;
    return;
  end if;
  for v_ch in select e from jsonb_array_elements(p_proposed -> 'changes') e loop
    v_ligne := null;
    select f into v_ligne from jsonb_array_elements(p_base -> 'facts') f
    where f ->> 'key' = v_ch ->> 'key' and (f ->> 'label') is not distinct from (v_ch ->> 'label');
    if (v_ch ->> 'value' = 'non_precise' and (v_ligne is null or v_ligne ->> 'value' = 'non_precise'))
       or (v_ch ->> 'value' <> 'non_precise' and v_ligne ->> 'source' = 'ecole' and v_ligne ->> 'value' = v_ch ->> 'value'
           and (v_ligne ->> 'note') is not distinct from (v_ch ->> 'note')) then
      raise exception 'Rien ne change pour un des équipements proposés : relisez votre proposition.' using errcode = '22023';
    end if;
  end loop;
end;
$$;

create or replace function public.submit_page_proposal(p_id uuid, p_campus uuid, p_rubric text, p_base jsonb, p_proposed jsonb)
returns table (proposal_id uuid, status public.statut_proposition, submitted_at timestamptz, replayed boolean)
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_compte uuid := public.current_user_id();
  v_propose jsonb;
  v_p prive.page_proposals;
  v_m record;
  v_base jsonb;
  v_contrainte text;
begin
  if v_compte is null then
    raise exception 'Connectez-vous d''abord.' using errcode = '42501';
  end if;
  if p_id is null or p_campus is null then
    raise exception 'Envoi incomplet.' using errcode = '22023';
  end if;
  v_propose := prive.normaliser_proposition(p_rubric, p_proposed);

  select * into v_p from prive.page_proposals x where x.id = p_id;
  if found then
    if v_p.author_id = v_compte and v_p.campus_id = p_campus and v_p.rubric = p_rubric and v_p.proposed = v_propose then
      return query select v_p.id, v_p.status, v_p.submitted_at, true;
      return;
    end if;
    raise exception 'Cet envoi existe déjà avec un autre contenu.' using errcode = 'PT409';
  end if;

  if not prive.propositions_ouvertes() then
    raise exception 'NTanova a suspendu les nouvelles corrections pour le moment. Réessayez plus tard.' using errcode = 'PT423';
  end if;
  if p_rubric = 'mot' then
    select * into v_m from prive.mandat_pour_le_mot((select c.institution_id from public.campuses c where c.id = p_campus), p_campus);
  else
    select * into v_m from prive.mandat_pour_proposer(p_campus);
  end if;
  select prive.base_de_rubrique(c, p_rubric) into v_base from public.campuses c where c.id = p_campus;
  if p_base is distinct from v_base then
    raise exception 'La page a changé depuis votre lecture : relisez-la avant d''envoyer.' using errcode = 'PT409';
  end if;
  perform prive.controler_changement(p_rubric, v_base, v_propose);

  begin
    insert into prive.page_proposals as x (id, institution_id, institution_name, campus_id, campus_name, rubric, author_id,
                                           membership_id, base, proposed)
    values (p_id, v_m.institution_id, v_m.institution_name, p_campus, v_m.campus_name, p_rubric, v_compte,
            v_m.membership_id, v_base, v_propose)
    returning x.* into v_p;
  exception when unique_violation then
    get stacked diagnostics v_contrainte = constraint_name;
    select * into v_p from prive.page_proposals x where x.id = p_id;
    if found and v_p.author_id = v_compte and v_p.campus_id = p_campus and v_p.rubric = p_rubric and v_p.proposed = v_propose then
      return query select v_p.id, v_p.status, v_p.submitted_at, true;
      return;
    elsif found or v_contrainte = 'page_proposals_pkey' then
      raise exception 'Cet envoi existe déjà avec un autre contenu.' using errcode = 'PT409';
    elsif v_contrainte = 'page_proposals_un_mot_ouvert' then
      raise exception 'Une correction du mot de la direction attend déjà la relecture de NTanova (il est commun à vos sites).'
        using errcode = '23505';
    end if;
    raise exception 'Une correction de cette rubrique attend déjà la relecture de NTanova.' using errcode = '23505';
  end;
  return query select v_p.id, v_p.status, v_p.submitted_at, false;
end;
$$;

create or replace function public.decide_page_proposal(p_id uuid, p_row_version integer, p_decision text, p_message text)
returns table (status public.statut_proposition, row_version integer, applied_revision uuid, replayed boolean)
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_admin uuid;
  v_texte text := nullif(btrim(coalesce(p_message, '')), '');
  v_vise public.statut_proposition;
  v_q record;
  c public.campuses;
  v_p prive.page_proposals;
  v_actuels jsonb;
  v_revision uuid;
  v_jour date;
  v_etablissement_la boolean;
  v_site_accord uuid;
begin
  perform public.exiger_admin_session();
  v_admin := public.current_user_id();
  v_vise := case p_decision when 'preciser' then 'precision_demandee' when 'refuser' then 'refusee'
                            when 'accepter' then 'acceptee' end;
  if p_id is null or v_vise is null then
    raise exception 'Dire la décision : preciser, refuser ou accepter.' using errcode = '22023';
  end if;
  if p_decision in ('preciser', 'refuser') and (v_texte is null or char_length(v_texte) < 3 or char_length(v_texte) > 500) then
    raise exception 'Écris la phrase que l''école lira (3 à 500 caractères).' using errcode = '22023';
  end if;

  select x.campus_id, x.institution_id, x.rubric into v_q from prive.page_proposals x where x.id = p_id;
  if v_q.campus_id is null then
    raise exception 'Proposition introuvable.' using errcode = 'PT404';
  end if;
  if v_q.rubric = 'mot' then
    v_etablissement_la := prive.verrouiller_le_mot(v_q.institution_id);
  end if;
  select x.* into c from public.campuses x where x.id = v_q.campus_id for update;
  if v_q.rubric = 'mot' then
    v_etablissement_la := v_etablissement_la and exists (
      select 1 from public.campuses k
      where k.institution_id = v_q.institution_id and k.trashed_at is null and k.publication <> 'retiree');
  end if;
  select * into v_p from prive.page_proposals x where x.id = p_id for update;

  if v_p.status = v_vise and p_row_version = v_p.row_version - 1
     and (v_vise = 'acceptee' or v_texte = v_p.status_reason) then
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

  if v_vise <> 'refusee' and v_p.rubric = 'mot' and not v_etablissement_la then
    raise exception 'L''établissement de cette proposition n''existe plus, ou n''a plus de site actif.' using errcode = 'PT409';
  end if;
  if v_vise <> 'refusee' and v_p.rubric <> 'mot'
     and (c.id is null or c.trashed_at is not null or c.institution_id is distinct from v_p.institution_id) then
    raise exception 'Le site n''appartient plus à l''établissement de cette proposition.'
      using errcode = 'PT409';
  end if;

  if v_vise = 'acceptee' then
    v_jour := (v_p.submitted_at at time zone 'Africa/Brazzaville')::date;
    if v_p.rubric = 'mot' then
      v_actuels := prive.mot_de_l_etablissement(v_p.institution_id);
      if (v_actuels ->> 'body') is not distinct from (v_p.proposed ->> 'body') then
        v_revision := prive.revision_mot_de(v_p.institution_id);
        if v_revision is null then
          raise exception 'Le mot de cet établissement n''a pas de révision : demande une précision ou refuse.' using errcode = 'PT409';
        end if;
      elsif v_actuels = v_p.base then
        select k.id into v_site_accord from public.campuses k
        where k.institution_id = v_p.institution_id and k.trashed_at is null and k.publication <> 'retiree'
        order by k.id = v_p.campus_id desc, k.id limit 1;
        perform prive.appliquer_mot(
          v_p.institution_id, v_site_accord, v_p.proposed ->> 'body', v_jour, v_admin, v_p.id,
          (select m.role from public.school_memberships m where m.id = v_p.membership_id),
          (select i.verified_function from prive.school_invitations i where i.membership_id = v_p.membership_id
           order by i.accepted_at desc nulls last limit 1));
        v_revision := prive.revision_mot_de(v_p.institution_id);
        update prive.revisions_mot r set proposal_id = v_p.id where r.revision = v_revision;
      else
        raise exception 'Le mot de la direction a changé depuis l''envoi : demande une précision ou refuse.'
          using errcode = 'PT409';
      end if;
    elsif v_p.rubric = 'equipements' then
      v_actuels := prive.base_de_rubrique(c, v_p.rubric);
      if v_actuels -> 'facts' = prive.equipements_apres(v_p.base -> 'facts', v_p.proposed, v_jour) then
        v_revision := prive.revision_equipements_du_site(v_q.campus_id);
      elsif v_actuels = v_p.base then
        perform prive.appliquer_equipements(v_q.campus_id, v_p.proposed, v_jour, v_admin, v_p.id);
        v_revision := prive.revision_equipements_du_site(v_q.campus_id);
        update prive.revisions_equipements r set proposal_id = v_p.id where r.revision = v_revision;
      else
        raise exception 'Les équipements de la fiche ont changé depuis l''envoi : demande une précision ou refuse.'
          using errcode = 'PT409';
      end if;
    else
      v_actuels := prive.base_de_rubrique(c, v_p.rubric);
      if v_actuels -> 'shifts' = v_p.proposed -> 'shifts' then
        v_revision := c.shifts_revision;
      elsif v_actuels -> 'shifts' = v_p.base -> 'shifts' then
        perform prive.appliquer_horaires(
          v_q.campus_id, (select array_agg(x::public.study_shift) from jsonb_array_elements_text(v_p.proposed -> 'shifts') x),
          'ecole', v_jour, v_admin, v_p.id);
        select x.shifts_revision into v_revision from public.campuses x where x.id = v_q.campus_id;
        update prive.revisions_horaires r set proposal_id = v_p.id where r.revision = v_revision;
      else
        raise exception 'Les horaires de la fiche ont changé depuis l''envoi : demande une précision ou refuse.'
          using errcode = 'PT409';
      end if;
    end if;
    update prive.page_proposals x set status = 'acceptee', status_reason = null, accepted_at = now(), accepted_by = v_admin,
      applied_revision = v_revision
    where x.id = p_id returning x.* into v_p;
  else
    insert into prive.page_proposal_messages (id, proposal_id, author_kind, author_id, kind, body)
    values (gen_random_uuid(), p_id, 'ntanova', v_admin, case when v_vise = 'refusee' then 'refus' else 'precision' end, v_texte);
    update prive.page_proposals x set status = v_vise, status_reason = v_texte where x.id = p_id returning x.* into v_p;
  end if;
  return query select v_p.status, v_p.row_version, v_p.applied_revision, false;
end;
$$;

create or replace function public.record_public_revision(p_campus uuid, p_rubric text, p_url text, p_revision_seen uuid,
                                                         p_built_at timestamptz default null)
returns table (proposal_id uuid, status public.statut_proposition, online_at timestamptz)
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_admin uuid;
  c public.campuses;
  v_attendue text;
  v_ordre_vu bigint;
  v_ordre_accepte bigint;
  v_revision_site uuid;
  v_facts_vus jsonb;
  v_mot_vu prive.revisions_mot;
  v_resultat jsonb := '[]'::jsonb;
  v_p prive.page_proposals;
  v_vise public.statut_proposition;
begin
  perform public.exiger_admin_session();
  v_admin := public.current_user_id();
  if p_rubric is null or p_rubric not in ('horaires', 'equipements', 'mot') then
    raise exception 'Cette rubrique ne se constate pas.' using errcode = '22023';
  end if;
  if p_built_at > now() + interval '10 minutes' then
    raise exception 'Le moment de construction lu est dans l''avenir.' using errcode = '22023';
  end if;
  select x.* into c from public.campuses x where x.id = p_campus for update;
  if not found then
    raise exception 'Site introuvable.' using errcode = 'PT404';
  end if;
  v_attendue := (select r.origine_publique from prive.reglages_vitrine r where r.seul)
                || '/ecoles/' || c.slug::text || '-' || c.public_number::text || '/';
  if c.publication <> 'publiee' or c.trashed_at is not null then
    raise exception 'Ce site n''est plus publié.' using errcode = 'PT409';
  end if;
  if p_rubric = 'mot' and c.verification_state is distinct from 'verifiee' then
    raise exception 'Le mot de la direction ne paraît que sur une page confirmée : constate-le sur une page confirmée de l''établissement.'
      using errcode = 'PT409';
  end if;
  if p_url is distinct from v_attendue then
    raise exception 'Le constat se lit à l''adresse publique de la fiche (%).', v_attendue using errcode = '22023';
  end if;

  if p_rubric = 'horaires' then
    select r.ordre into v_ordre_vu from prive.revisions_horaires r
    where r.campus_id = c.id and r.revision = p_revision_seen;
    v_revision_site := c.shifts_revision;
  elsif p_rubric = 'equipements' then
    select r.ordre, r.facts into v_ordre_vu, v_facts_vus from prive.revisions_equipements r
    where r.campus_id = c.id and r.revision = p_revision_seen;
    v_revision_site := prive.revision_equipements_du_site(c.id);
  else
    select r.* into v_mot_vu from prive.revisions_mot r
    where r.institution_id = c.institution_id and r.revision = p_revision_seen;
    v_ordre_vu := v_mot_vu.ordre;
    v_revision_site := prive.revision_mot_de(c.institution_id);
  end if;

  for v_p in
    select * from prive.page_proposals x
    where x.rubric = p_rubric and x.status = 'acceptee'
      and case when p_rubric = 'mot' then x.institution_id = c.institution_id else x.campus_id = p_campus end
    order by x.accepted_at, x.id
    for update
  loop
    v_ordre_accepte := case p_rubric
      when 'horaires' then (select r.ordre from prive.revisions_horaires r where r.revision = v_p.applied_revision)
      when 'equipements' then (select r.ordre from prive.revisions_equipements r where r.revision = v_p.applied_revision)
      else (select r.ordre from prive.revisions_mot r where r.revision = v_p.applied_revision)
    end;
    v_vise := case
      when v_ordre_vu is not null and p_revision_seen = v_p.applied_revision then 'en_ligne'
      when p_rubric = 'equipements' and v_ordre_vu > v_ordre_accepte and prive.lignes_servies(v_facts_vus, v_p) then 'en_ligne'
      when p_rubric = 'mot' and v_ordre_vu > v_ordre_accepte
           and v_mot_vu.body is not distinct from (v_p.proposed ->> 'body')
           and (v_mot_vu.body is null or v_mot_vu.stated_on = (v_p.submitted_at at time zone 'Africa/Brazzaville')::date)
        then 'en_ligne'
      when v_ordre_vu > v_ordre_accepte then 'remplacee'
      else 'acceptee'
    end;
    if v_vise = 'en_ligne' then
      update prive.page_proposals x set status = 'en_ligne', status_reason = null, online_at = now(), online_url = p_url,
        online_built_at = p_built_at
      where x.id = v_p.id returning x.* into v_p;
    elsif v_vise = 'remplacee' then
      update prive.page_proposals x set status = 'remplacee',
        status_reason = 'Une révision plus récente du catalogue est en ligne à sa place.'
      where x.id = v_p.id returning x.* into v_p;
    end if;
    v_resultat := v_resultat || jsonb_build_object('proposition', v_p.id, 'etat', v_p.status);
    proposal_id := v_p.id;
    status := v_p.status;
    online_at := v_p.online_at;
    return next;
  end loop;

  insert into prive.constats_publication (actor, campus_id, rubric, url, revision_seen, campus_revision, result, built_at)
  values (v_admin, p_campus, p_rubric, p_url, p_revision_seen, v_revision_site, v_resultat, p_built_at);
end;
$$;

drop function public.admin_page_proposals(text);
create function public.admin_page_proposals(p_view text)
returns table (proposal_id uuid, status public.statut_proposition, rubric public.rubrique_vitrine, institution_id uuid,
               institution_name text, campus_id uuid, campus_name text, campus_moved boolean, campus_published boolean,
               public_path text, author_name text, base jsonb, proposed jsonb, current_shifts text[],
               current_revision uuid, applied_revision uuid, submitted_at timestamptz, status_changed_at timestamptz,
               status_reason text, accepted_at timestamptz, due_at timestamptz, online_at timestamptz, online_url text,
               row_version integer, messages jsonb, online_built_at timestamptz, current_facts jsonb,
               current_statement jsonb, statement_pages jsonb)
language plpgsql stable security definer set search_path = '' as $$
begin
  perform public.exiger_admin_session();
  if p_view is null or p_view not in ('a_traiter', 'attente_ecole', 'a_publier', 'closes') then
    raise exception 'Dire la file : a_traiter, attente_ecole, a_publier ou closes.' using errcode = '22023';
  end if;
  return query
  select p.id, p.status, p.rubric, p.institution_id, p.institution_name, p.campus_id,
         coalesce(nullif(btrim(c.label), ''), c.slug::text, p.campus_name),
         case when p.rubric = 'mot'
              then not exists (select 1 from public.campuses k where k.institution_id = p.institution_id
                               and k.trashed_at is null and k.publication <> 'retiree')
              else c.id is null or c.institution_id is distinct from p.institution_id or c.trashed_at is not null end,
         coalesce(c.publication = 'publiee', false),
         case when c.id is not null then '/ecoles/' || c.slug::text || '-' || c.public_number::text || '/' end,
         nullif(pr.display_name, ''), p.base, p.proposed,
         coalesce((select array_agg(s order by s) from unnest(c.shifts::text[]) s), '{}'::text[]),
         case p.rubric when 'equipements' then prive.revision_equipements_du_site(c.id)
                       when 'mot' then prive.revision_mot_de(p.institution_id)
                       else c.shifts_revision end,
         p.applied_revision, p.submitted_at, p.status_changed_at, p.status_reason, p.accepted_at,
         prive.echeance_mise_en_ligne(p.accepted_at), p.online_at, p.online_url, p.row_version, prive.dialogue_de(p.id),
         p.online_built_at,
         case when p.rubric = 'equipements' and c.id is not null then prive.equipements_du_site(c.id, false) end,
         case when p.rubric = 'mot' then prive.mot_de_l_etablissement(p.institution_id) end,
         case when p.rubric = 'mot' then prive.pages_du_mot(p.institution_id) end
  from prive.page_proposals p
  left join public.campuses c on c.id = p.campus_id
  left join public.profiles pr on pr.id = p.author_id
  where case p_view
    when 'a_traiter' then p.status in ('envoyee', 'a_reverifier')
    when 'attente_ecole' then p.status = 'precision_demandee'
    when 'a_publier' then p.status = 'acceptee'
    else p.status in ('refusee', 'en_ligne', 'retiree', 'remplacee')
  end
  order by case when p_view = 'closes' then -extract(epoch from p.status_changed_at) else extract(epoch from p.submitted_at) end,
           p.id
  limit case when p_view = 'closes' then 50 else 200 end;
end;
$$;

drop function public.my_campus_contact(uuid);
drop function prive.rendre_contact_d_avant();
drop function prive.appliquer_contact(uuid, jsonb, date, uuid, uuid, public.role_ecole, text);
drop function prive.contact_encore_servi(prive.revisions_contact, prive.page_proposals);
drop function prive.contact_apres(jsonb, jsonb, date);
drop function prive.inscriptions_modifiees();
drop function prive.contact_modifie();
drop function prive.tirer_revision_contact(uuid);
drop function prive.revision_contact_du_site(uuid);
drop function prive.contact_du_site(public.campuses);
drop function prive.inscriptions_du_site(uuid, boolean);
drop table prive.revisions_contact;

drop index prive.campus_enrollment_history_par_site;
alter table prive.campus_enrollment_history drop constraint campus_enrollment_history_proposal_step,
  drop column proposal_step, drop column proposal_id;

drop index prive.public_contact_agreements_par_site;
alter table prive.public_contact_agreements drop constraint public_contact_accord_complet,
  add constraint public_contact_accord_complet check (
    (phone is null and agreed_on is null and agreed_role is null and channel is null)
    or (phone is not null and agreed_on is not null and agreed_role is not null and channel is not null));
alter table prive.public_contact_agreements drop constraint public_contact_agreements_channel_check,
  add constraint public_contact_agreements_channel_check
    check (channel in ('whatsapp', 'appel', 'sur_place', 'autre', 'fondateur'));
alter table prive.public_contact_agreements drop constraint public_contact_agreements_proposition,
  drop column verified_function, drop column school_role, drop column proposal_step, drop column proposal_id;

alter domain public.rubrique_vitrine drop constraint rubrique_vitrine_check;
alter domain public.rubrique_vitrine add constraint rubrique_vitrine_check
  check (value in ('horaires', 'equipements', 'mot'));

revoke all on function
  prive.base_de_rubrique(public.campuses, text), prive.normaliser_proposition(text, jsonb),
  prive.controler_changement(text, jsonb, jsonb),
  public.remove_campus_enrollment_deadline(uuid, uuid),
  public.submit_page_proposal(uuid, uuid, text, jsonb, jsonb),
  public.decide_page_proposal(uuid, integer, text, text),
  public.record_public_revision(uuid, text, text, uuid, timestamptz),
  public.admin_page_proposals(text)
from public, anon, authenticated, service_role;
grant execute on function
  public.remove_campus_enrollment_deadline(uuid, uuid),
  public.submit_page_proposal(uuid, uuid, text, jsonb, jsonb),
  public.decide_page_proposal(uuid, integer, text, text),
  public.record_public_revision(uuid, text, text, uuid, timestamptz),
  public.admin_page_proposals(text)
to authenticated;
comment on function public.admin_page_proposals(text) is
  'Administration : la file de relecture des corrections de page (horaires, équipements, mot de la direction), avec la fiche du catalogue à cet instant.';

commit;
