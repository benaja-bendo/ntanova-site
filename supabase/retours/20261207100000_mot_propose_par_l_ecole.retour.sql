-- Retour arrière de `20261207100000_mot_propose_par_l_ecole.sql` (lot C2-a, le mot de la direction proposé par l'école).
-- Hors du dossier des migrations : à la main, sur ordre, après une sauvegarde, puis
--   pnpm exec supabase migration repair --status reverted 20261207100000 --linked
--
-- D'abord le code : la migration est compatible avec le code d'avant elle (`public_campus_statements` garde ses colonnes,
-- les fonctions gardent leurs paramètres, la file de l'administration a deux colonnes de plus en dernier). Revenir au code
-- d'avant suffit le plus souvent ; ce script ne sert que si la base elle-même pose problème.
--
-- Il retire la rubrique `mot`, les révisions du mot, les colonnes `statement_*` de `public_campuses`, le retour d'une
-- acceptée à revérifier, `my_institution_statement`, et les colonnes ajoutées aux accords du mot, puis remet les
-- définitions d'avant (copiées de la base à `20261206200000`). Les mots déjà écrits par l'administration restent.
-- Le script REFUSE dès qu'une proposition du mot existe, ou qu'un accord vient de l'espace école (la rubrique et ses
-- accords ne peuvent pas disparaître sous eux) :
--   select id, status, institution_id, submitted_at from prive.page_proposals where rubric = 'mot';
-- Dans ce cas, revenir au code d'avant seulement, et garder la base.

begin;

do $$
begin
  if to_regclass('prive.revisions_mot') is null then
    raise exception 'Les révisions du mot sont introuvables : retour refusé. Vérifier l''état de la base avant tout retour.';
  end if;
  if exists (select 1 from prive.page_proposals where rubric = 'mot') then
    raise exception 'Des propositions du mot existent : retour de la base refusé (revenir au code d''avant seulement).';
  end if;
  if exists (select 1 from prive.campus_statement_agreements where proposal_id is not null or channel = 'espace_ecole') then
    raise exception 'Des accords du mot viennent de l''espace école : retour de la base refusé.';
  end if;
end;
$$;

drop trigger page_proposals_mot_a_reverifier on prive.page_proposals;
drop trigger institution_statements_revision on public.institution_statements;

-- Les projections ---------------------------------------------------------------------------------------------------------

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
  coalesce(e.facts, '[]'::jsonb) as facts
from public.campuses c
join public.institutions i on i.id = c.institution_id
join public.geo_divisions d on d.id = c.division_id
left join public.campuses sp
  on sp.id = c.same_place_as_campus_id and sp.publication = 'publiee' and sp.trashed_at is null
left join public.institutions spi on spi.id = sp.institution_id
left join prive.horaires_a_publier h on h.campus_id = c.id
left join prive.equipements_a_publier e on e.campus_id = c.id
where c.publication = 'publiee';
revoke all on table public.public_campuses from public, anon, authenticated, service_role;
grant select on table public.public_campuses to anon, authenticated;

create or replace view public.public_campus_statements with (security_barrier = true) as
select c.id as campus_id, coalesce(st.body, s.body) as body, coalesce(st.stated_on, s.stated_on) as stated_on
from public.campuses c
left join public.institution_statements st on st.institution_id = c.institution_id
left join public.campus_statements s on s.campus_id = c.id
where c.publication = 'publiee' and c.trashed_at is null and c.verification_state = 'verifiee'
  and (st.institution_id is not null or s.campus_id is not null);
revoke all on public.public_campus_statements from public, anon, authenticated, service_role;
grant select on public.public_campus_statements to anon, authenticated;

drop view prive.mot_a_publier;

-- Les fonctions d'avant ---------------------------------------------------------------------------------------------------

create or replace function public.set_campus_statement(p_campus uuid, p_body text, p_stated_on date, p_role fonction_direction, p_channel text)
 RETURNS void
 LANGUAGE plpgsql
 SECURITY DEFINER
 SET search_path TO ''
AS $function$
declare
  v_texte text := nullif(btrim(p_body), '');
  v_institution uuid;
begin
  perform public.exiger_gestion_site(p_campus);
  if v_texte is null then
    if p_stated_on is not null or p_role is not null or p_channel is not null then
      raise exception 'Écris le mot de la direction, ou retire-le sans rien d’autre.' using errcode = '22023';
    end if;
  elsif length(v_texte) > 400 or p_stated_on is null
    or p_stated_on > (current_timestamp at time zone 'Africa/Brazzaville')::date
    or p_role is null or p_channel is null or p_channel not in ('whatsapp', 'appel', 'sur_place', 'autre', 'fondateur') then
    raise exception 'Le mot (400 caractères au plus), sa date réelle, la fonction et le canal de l’accord sont requis.' using errcode = '22023';
  end if;
  select c.institution_id into v_institution from public.campuses c where c.id = p_campus for update;
  if not found then raise exception 'École introuvable.' using errcode = 'P0002'; end if;
  if v_texte is null then
    delete from public.institution_statements where institution_id = v_institution;
    if not found and not exists (select 1 from public.campus_statements where campus_id = p_campus) then
      raise exception 'Cette école n’a pas de mot de la direction.' using errcode = 'P0002';
    end if;
  else
    insert into public.institution_statements (institution_id, body, stated_on) values (v_institution, v_texte, p_stated_on)
    on conflict (institution_id) do update set body = excluded.body, stated_on = excluded.stated_on;
  end if;
  -- Le mot d'avant, posé sur un seul site, laisse la place à celui de l'école.
  delete from public.campus_statements where campus_id in (select c.id from public.campuses c where c.institution_id = v_institution);
  update public.campuses set updated_at = now() where institution_id = v_institution;
  insert into prive.campus_statement_agreements (campus_id, institution_id, body, stated_on, agreed_role, channel, recorded_by)
  values (p_campus, v_institution, v_texte, p_stated_on, p_role, p_channel, public.current_user_id());
end;
$function$;

create or replace function prive.fermer_perimetre(p_institution uuid, p_campus uuid, p_motif text, p_details jsonb)
 RETURNS void
 LANGUAGE plpgsql
 SET search_path TO ''
AS $function$
begin
  perform prive.motif_mandat(p_motif, p_details);
  update public.school_memberships m set status = 'retire'
  where m.status <> 'retire'
    and case when p_campus is not null then m.campus_id = p_campus else m.institution_id = p_institution end;
  update prive.school_invitations i
  set status = 'annulee', closed_at = now(), closed_by = public.current_user_id(), close_reason = p_motif
  where i.status = 'en_attente'
    and case when p_campus is not null then i.campus_id = p_campus else i.institution_id = p_institution end;
  perform prive.motif_mandat(null, null);
  -- Lot 2 : envoyées, en attente de précision, ou acceptées sans être encore en ligne.
  update prive.page_proposals p set status = 'a_reverifier', status_reason = p_motif
  where p.status in ('envoyee', 'precision_demandee', 'acceptee')
    and case when p_campus is not null then p.campus_id = p_campus else p.institution_id = p_institution end;
end;
$function$;

create or replace function prive.base_de_rubrique(c campuses, p_rubric text)
 RETURNS jsonb
 LANGUAGE sql
 STABLE
 SET search_path TO ''
AS $function$
  select case p_rubric
    when 'horaires' then jsonb_build_object(
      'shifts', to_jsonb(coalesce((select array_agg(s order by s) from unnest(c.shifts::text[]) s), '{}'::text[])),
      'source', c.shifts_source, 'declared_on', c.shifts_declared_on)
    when 'equipements' then jsonb_build_object('facts', prive.equipements_du_site(c.id, false))
  end;
$function$;

create or replace function prive.normaliser_proposition(p_rubric text, p_proposed jsonb)
 RETURNS jsonb
 LANGUAGE plpgsql
 IMMUTABLE
 SET search_path TO ''
AS $function$
declare
  v text[];
  v_changements jsonb := '[]'::jsonb;
  v_ch jsonb;
  v_cle text;
  v_nom text;
  v_etat text;
  v_note text;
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
      -- Les listes de la base disent ce qui est connu (un équipement ajouté à la liste est accepté sans toucher ici).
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

  raise exception 'Cette rubrique ne se corrige pas encore depuis l''espace école.' using errcode = '22023';
end;
$function$;

create or replace function prive.controler_changement(p_rubric text, p_base jsonb, p_proposed jsonb)
 RETURNS void
 LANGUAGE plpgsql
 IMMUTABLE
 SET search_path TO ''
AS $function$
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
$function$;

create or replace function public.submit_page_proposal(p_id uuid, p_campus uuid, p_rubric text, p_base jsonb, p_proposed jsonb)
 RETURNS TABLE(proposal_id uuid, status statut_proposition, submitted_at timestamp with time zone, replayed boolean)
 LANGUAGE plpgsql
 SECURITY DEFINER
 SET search_path TO ''
AS $function$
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

  -- Un envoi rejoué (double appui, réponse perdue).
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
  select * into v_m from prive.mandat_pour_proposer(p_campus);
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
    -- Deux envois simultanés du même identifiant : l'un l'a écrit, l'autre le rejoue.
    select * into v_p from prive.page_proposals x where x.id = p_id;
    if found and v_p.author_id = v_compte and v_p.campus_id = p_campus and v_p.rubric = p_rubric and v_p.proposed = v_propose then
      return query select v_p.id, v_p.status, v_p.submitted_at, true;
      return;
    elsif found or v_contrainte = 'page_proposals_pkey' then
      raise exception 'Cet envoi existe déjà avec un autre contenu.' using errcode = 'PT409';
    end if;
    raise exception 'Une correction de cette rubrique attend déjà la relecture de NTanova.' using errcode = '23505';
  end;
  return query select v_p.id, v_p.status, v_p.submitted_at, false;
end;
$function$;

create or replace function public.withdraw_page_proposal(p_id uuid, p_row_version integer)
 RETURNS statut_proposition
 LANGUAGE plpgsql
 SECURITY DEFINER
 SET search_path TO ''
AS $function$
declare
  v_compte uuid := public.current_user_id();
  v_campus uuid;
  v_p prive.page_proposals;
begin
  if v_compte is null then
    raise exception 'Connectez-vous d''abord.' using errcode = '42501';
  end if;
  select x.campus_id into v_campus from prive.page_proposals x where x.id = p_id and x.author_id = v_compte;
  if v_campus is null then
    raise exception 'Proposition introuvable.' using errcode = 'PT404';
  end if;
  perform prive.mandat_pour_proposer(v_campus);
  select * into v_p from prive.page_proposals x where x.id = p_id for update;
  if v_p.status = 'retiree' then
    return v_p.status;
  end if;
  if v_p.status not in ('envoyee', 'precision_demandee') then
    raise exception 'NTanova a déjà traité cette proposition : elle ne se retire plus.' using errcode = 'PT409';
  end if;
  if p_row_version is distinct from v_p.row_version then
    raise exception 'La proposition a changé depuis votre lecture : relisez-la.' using errcode = 'PT409';
  end if;
  update prive.page_proposals x set status = 'retiree', status_reason = null where x.id = p_id;
  return 'retiree';
end;
$function$;

create or replace function public.answer_page_proposal(p_id uuid, p_row_version integer, p_reply_id uuid, p_message text)
 RETURNS TABLE(status statut_proposition, row_version integer, replayed boolean)
 LANGUAGE plpgsql
 SECURITY DEFINER
 SET search_path TO ''
AS $function$
declare
  v_compte uuid := public.current_user_id();
  v_texte text := btrim(coalesce(p_message, ''));
  v_campus uuid;
  v_p prive.page_proposals;
  v_m prive.page_proposal_messages;
  v_mandat record;
begin
  if v_compte is null then
    raise exception 'Connectez-vous d''abord.' using errcode = '42501';
  end if;
  if p_id is null or p_reply_id is null or char_length(v_texte) < 3 or char_length(v_texte) > 1000 then
    raise exception 'Écrivez votre réponse (3 à 1 000 caractères).' using errcode = '22023';
  end if;
  select x.campus_id into v_campus from prive.page_proposals x where x.id = p_id;
  if v_campus is null then
    raise exception 'Proposition introuvable.' using errcode = 'PT404';
  end if;
  -- Le site, puis le mandat (`mandat_pour_proposer`), puis la proposition.
  select * into v_mandat from prive.mandat_pour_proposer(v_campus);
  select * into v_p from prive.page_proposals x where x.id = p_id for update;
  if v_p.institution_id is distinct from v_mandat.institution_id then
    raise exception 'Votre accès ne permet pas de répondre pour ce site.' using errcode = '42501';
  end if;

  select * into v_m from prive.page_proposal_messages m where m.id = p_reply_id;
  if found then
    if v_m.proposal_id = p_id and v_m.author_id = v_compte and v_m.body = v_texte then
      return query select v_p.status, v_p.row_version, true;
      return;
    end if;
    raise exception 'Cette réponse existe déjà avec un autre contenu.' using errcode = 'PT409';
  end if;
  if v_p.status <> 'precision_demandee' then
    raise exception 'NTanova n''attend plus de réponse sur cette proposition : relisez-la.' using errcode = 'PT409';
  end if;
  if p_row_version is distinct from v_p.row_version then
    raise exception 'La proposition a changé depuis votre lecture : relisez-la.' using errcode = 'PT409';
  end if;

  insert into prive.page_proposal_messages (id, proposal_id, author_kind, author_id, kind, body)
  values (p_reply_id, p_id, 'ecole', v_compte, 'reponse', v_texte);
  update prive.page_proposals x set status = 'envoyee', status_reason = null where x.id = p_id
  returning x.* into v_p;
  return query select v_p.status, v_p.row_version, false;
end;
$function$;

create or replace function public.my_page_proposals(p_campus uuid)
 RETURNS TABLE(proposal_id uuid, rubric rubrique_vitrine, status statut_proposition, base jsonb, proposed jsonb, submitted_at timestamp with time zone, status_changed_at timestamp with time zone, status_reason text, mine boolean, row_version integer, accepted_at timestamp with time zone, online_at timestamp with time zone, messages jsonb)
 LANGUAGE plpgsql
 STABLE SECURITY DEFINER
 SET search_path TO ''
AS $function$
begin
  if not public.school_membership_allows(p_campus, 'proposer_site') then
    raise exception 'Votre accès ne permet pas de suivre les corrections de ce site.' using errcode = '42501';
  end if;
  return query
  select p.id, p.rubric, p.status, p.base, p.proposed, p.submitted_at, p.status_changed_at,
         -- Le motif d'un changement de périmètre est interne ; la phrase de NTanova (précision, refus) se lit.
         case when p.status in ('precision_demandee', 'refusee') then p.status_reason end,
         p.author_id = (select public.current_user_id()), p.row_version, p.accepted_at, p.online_at,
         prive.dialogue_de(p.id)
  from prive.page_proposals p
  where p.campus_id = p_campus and p.institution_id = (select c.institution_id from public.campuses c where c.id = p_campus)
  order by p.submitted_at desc, p.id
  limit 50;
end;
$function$;

create or replace function public.decide_page_proposal(p_id uuid, p_row_version integer, p_decision text, p_message text)
 RETURNS TABLE(status statut_proposition, row_version integer, applied_revision uuid, replayed boolean)
 LANGUAGE plpgsql
 SECURITY DEFINER
 SET search_path TO ''
AS $function$
declare
  v_admin uuid;
  v_texte text := nullif(btrim(coalesce(p_message, '')), '');
  v_vise public.statut_proposition;
  v_campus uuid;
  c public.campuses;
  v_p prive.page_proposals;
  v_actuels jsonb;
  v_revision uuid;
  v_jour date;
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

  select x.campus_id into v_campus from prive.page_proposals x where x.id = p_id;
  if v_campus is null then
    raise exception 'Proposition introuvable.' using errcode = 'PT404';
  end if;
  -- Le site d'abord, comme un rattachement ; puis la proposition.
  select x.* into c from public.campuses x where x.id = v_campus for update;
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

  if v_vise <> 'refusee'
     and (c.id is null or c.trashed_at is not null or c.institution_id is distinct from v_p.institution_id) then
    raise exception 'Le site n''appartient plus à l''établissement de cette proposition.'
      using errcode = 'PT409';
  end if;

  if v_vise = 'acceptee' then
    v_jour := (v_p.submitted_at at time zone 'Africa/Brazzaville')::date;
    v_actuels := prive.base_de_rubrique(c, v_p.rubric);
    if v_p.rubric = 'equipements' then
      if v_actuels -> 'facts' = prive.equipements_apres(v_p.base -> 'facts', v_p.proposed, v_jour) then
        -- Déjà là (une acceptation d'avant une restauration) : rien à réécrire, la révision en place est retenue.
        v_revision := prive.revision_equipements_du_site(v_campus);
      elsif v_actuels = v_p.base then
        perform prive.appliquer_equipements(v_campus, v_p.proposed, v_jour, v_admin, v_p.id);
        v_revision := prive.revision_equipements_du_site(v_campus);
        update prive.revisions_equipements r set proposal_id = v_p.id where r.revision = v_revision;
      else
        raise exception 'Les équipements de la fiche ont changé depuis l''envoi : demande une précision ou refuse.'
          using errcode = 'PT409';
      end if;
    elsif v_actuels -> 'shifts' = v_p.proposed -> 'shifts' then
      -- Déjà là (une acceptation d'avant une restauration, une saisie de l'administration) : rien à réécrire.
      v_revision := c.shifts_revision;
    elsif v_actuels -> 'shifts' = v_p.base -> 'shifts' then
      perform prive.appliquer_horaires(
        v_campus, (select array_agg(x::public.study_shift) from jsonb_array_elements_text(v_p.proposed -> 'shifts') x),
        'ecole', v_jour, v_admin, v_p.id);
      select x.shifts_revision into v_revision from public.campuses x where x.id = v_campus;
      update prive.revisions_horaires r set proposal_id = v_p.id where r.revision = v_revision;
    else
      raise exception 'Les horaires de la fiche ont changé depuis l''envoi : demande une précision ou refuse.'
        using errcode = 'PT409';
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
$function$;

create or replace function public.record_public_revision(p_campus uuid, p_rubric text, p_url text, p_revision_seen uuid, p_built_at timestamp with time zone DEFAULT NULL::timestamp with time zone)
 RETURNS TABLE(proposal_id uuid, status statut_proposition, online_at timestamp with time zone)
 LANGUAGE plpgsql
 SECURITY DEFINER
 SET search_path TO ''
AS $function$
declare
  v_admin uuid;
  c public.campuses;
  v_attendue text;
  v_ordre_vu bigint;
  v_ordre_accepte bigint;
  v_revision_site uuid;
  v_facts_vus jsonb;
  v_resultat jsonb := '[]'::jsonb;
  v_p prive.page_proposals;
  v_vise public.statut_proposition;
begin
  perform public.exiger_admin_session();
  v_admin := public.current_user_id();
  if p_rubric is null or p_rubric not in ('horaires', 'equipements') then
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
  if p_url is distinct from v_attendue then
    raise exception 'Le constat se lit à l''adresse publique de la fiche (%).', v_attendue using errcode = '22023';
  end if;

  if p_rubric = 'horaires' then
    select r.ordre into v_ordre_vu from prive.revisions_horaires r
    where r.campus_id = c.id and r.revision = p_revision_seen;
    v_revision_site := c.shifts_revision;
  else
    select r.ordre, r.facts into v_ordre_vu, v_facts_vus from prive.revisions_equipements r
    where r.campus_id = c.id and r.revision = p_revision_seen;
    v_revision_site := prive.revision_equipements_du_site(c.id);
  end if;

  for v_p in
    select * from prive.page_proposals x
    where x.campus_id = p_campus and x.rubric = p_rubric and x.status = 'acceptee'
    order by x.accepted_at, x.id
    for update
  loop
    v_ordre_accepte := case p_rubric
      when 'horaires' then (select r.ordre from prive.revisions_horaires r where r.revision = v_p.applied_revision)
      else (select r.ordre from prive.revisions_equipements r where r.revision = v_p.applied_revision)
    end;
    -- Horaires : une seule valeur, une révision plus récente la remplace. Équipements : une révision plus récente qui
    -- porte encore les lignes de la correction (un autre équipement a changé, un relevé est passé) la met en ligne.
    v_vise := case
      when v_ordre_vu is not null and p_revision_seen = v_p.applied_revision then 'en_ligne'
      when p_rubric = 'equipements' and v_ordre_vu > v_ordre_accepte and prive.lignes_servies(v_facts_vus, v_p) then 'en_ligne'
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
$function$;

drop function public.admin_page_proposals(text);
create or replace function public.admin_page_proposals(p_view text)
 RETURNS TABLE(proposal_id uuid, status statut_proposition, rubric rubrique_vitrine, institution_id uuid, institution_name text, campus_id uuid, campus_name text, campus_moved boolean, campus_published boolean, public_path text, author_name text, base jsonb, proposed jsonb, current_shifts text[], current_revision uuid, applied_revision uuid, submitted_at timestamp with time zone, status_changed_at timestamp with time zone, status_reason text, accepted_at timestamp with time zone, due_at timestamp with time zone, online_at timestamp with time zone, online_url text, row_version integer, messages jsonb, online_built_at timestamp with time zone, current_facts jsonb)
 LANGUAGE plpgsql
 STABLE SECURITY DEFINER
 SET search_path TO ''
AS $function$
begin
  perform public.exiger_admin_session();
  if p_view is null or p_view not in ('a_traiter', 'attente_ecole', 'a_publier', 'closes') then
    raise exception 'Dire la file : a_traiter, attente_ecole, a_publier ou closes.' using errcode = '22023';
  end if;
  return query
  select p.id, p.status, p.rubric, p.institution_id, p.institution_name, p.campus_id,
         coalesce(nullif(btrim(c.label), ''), c.slug::text, p.campus_name),
         c.id is null or c.institution_id is distinct from p.institution_id or c.trashed_at is not null,
         coalesce(c.publication = 'publiee', false),
         case when c.id is not null then '/ecoles/' || c.slug::text || '-' || c.public_number::text || '/' end,
         nullif(pr.display_name, ''), p.base, p.proposed,
         coalesce((select array_agg(s order by s) from unnest(c.shifts::text[]) s), '{}'::text[]),
         case when p.rubric = 'equipements' then prive.revision_equipements_du_site(c.id) else c.shifts_revision end,
         p.applied_revision, p.submitted_at, p.status_changed_at, p.status_reason, p.accepted_at,
         prive.echeance_mise_en_ligne(p.accepted_at), p.online_at, p.online_url, p.row_version, prive.dialogue_de(p.id),
         p.online_built_at,
         case when p.rubric = 'equipements' and c.id is not null then prive.equipements_du_site(c.id, false) end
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
$function$;

drop function public.my_institution_statement(uuid);
drop function prive.mandat_pour_le_mot(uuid, uuid);
drop function prive.pages_du_mot(uuid);
drop function prive.appliquer_mot(uuid, uuid, text, date, uuid, uuid, public.role_ecole, text);
drop function prive.verrouiller_le_mot(uuid);
drop function prive.rendre_mot_d_avant();
drop function prive.mot_modifie();
drop function prive.tirer_revision_mot(uuid);
drop function prive.revision_mot_de(uuid);
drop function prive.mot_de_l_etablissement(uuid);
drop table prive.revisions_mot;

-- Les accords, la rubrique et les index -----------------------------------------------------------------------------------

drop index prive.campus_statement_agreements_par_etablissement;
alter table prive.campus_statement_agreements drop constraint campus_statement_accord_complet,
  add constraint campus_statement_accord_complet check (
    (body is null and stated_on is null and agreed_role is null and channel is null)
    or (body is not null and stated_on is not null and agreed_role is not null and channel is not null));
alter table prive.campus_statement_agreements drop constraint campus_statement_agreements_channel_check,
  add constraint campus_statement_agreements_channel_check
    check (channel in ('whatsapp', 'appel', 'sur_place', 'autre', 'fondateur'));
alter table prive.campus_statement_agreements drop constraint campus_statement_agreements_proposition,
  drop column verified_function, drop column school_role, drop column proposal_step, drop column proposal_id;

drop index prive.page_proposals_mot_par_etablissement;
drop index prive.page_proposals_un_mot_ouvert;
alter domain public.rubrique_vitrine drop constraint rubrique_vitrine_check;
alter domain public.rubrique_vitrine add constraint rubrique_vitrine_check check (value in ('horaires', 'equipements'));

-- Les droits d'exécution (ceux d'avant) -------------------------------------------------------------------------------------

revoke all on function
  prive.fermer_perimetre(uuid, uuid, text, jsonb), prive.base_de_rubrique(public.campuses, text),
  prive.normaliser_proposition(text, jsonb), prive.controler_changement(text, jsonb, jsonb),
  public.set_campus_statement(uuid, text, date, public.fonction_direction, text),
  public.submit_page_proposal(uuid, uuid, text, jsonb, jsonb), public.my_page_proposals(uuid),
  public.withdraw_page_proposal(uuid, integer), public.answer_page_proposal(uuid, integer, uuid, text),
  public.decide_page_proposal(uuid, integer, text, text),
  public.record_public_revision(uuid, text, text, uuid, timestamptz), public.admin_page_proposals(text)
from public, anon, authenticated, service_role;
grant execute on function
  public.set_campus_statement(uuid, text, date, public.fonction_direction, text),
  public.submit_page_proposal(uuid, uuid, text, jsonb, jsonb), public.my_page_proposals(uuid),
  public.withdraw_page_proposal(uuid, integer), public.answer_page_proposal(uuid, integer, uuid, text),
  public.decide_page_proposal(uuid, integer, text, text),
  public.record_public_revision(uuid, text, text, uuid, timestamptz), public.admin_page_proposals(text)
to authenticated;
comment on function public.admin_page_proposals(text) is
  'Administration : la file de relecture des corrections de page (horaires, équipements), avec la fiche du catalogue à cet instant.';

commit;
