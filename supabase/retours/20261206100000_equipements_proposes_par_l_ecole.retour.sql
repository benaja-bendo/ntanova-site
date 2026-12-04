-- Retour arrière de `20261206100000_equipements_proposes_par_l_ecole.sql` (lot 3 SaaS, équipements proposés par l'école).
-- Hors du dossier des migrations : à la main, sur ordre, après une sauvegarde, puis
--   pnpm exec supabase migration repair --status reverted 20261206100000 --linked
--
-- D'abord le code : la migration est compatible avec le code d'avant elle (`campus_facts` reste lisible, les fonctions
-- gardent leurs paramètres ; la file de l'administration a une colonne de plus en dernier). Revenir au code d'avant suffit
-- le plus souvent ; ce script ne sert que si la base elle-même pose problème.
--
-- Il retire la rubrique `equipements`, les révisions des équipements, les colonnes `facts_revision` et `facts` de
-- `public_campuses`, le retour au catalogue d'une acceptée à revérifier, le constat d'une révision plus récente qui
-- sert encore la correction, et `proposal_id`, `proposal_step` et l'index par site de l'historique, puis remet les
-- fonctions d'avant. Les équipements écrits par une acceptation restent au catalogue : ce sont des déclarations de
-- l'école, datées, avec leur historique.
-- Le script REFUSE dès qu'une proposition d'équipements existe (la rubrique ne peut pas disparaître sous elle) :
--   select id, status, campus_id, submitted_at from prive.page_proposals where rubric = 'equipements';
-- Dans ce cas, revenir au code d'avant seulement, et garder la base.

begin;

do $$
begin
  if not exists (select 1 from pg_class c join pg_namespace n on n.oid = c.relnamespace
                 where n.nspname = 'prive' and c.relname = 'revisions_equipements') then
    raise exception 'Les révisions des équipements sont introuvables : retour refusé. Vérifier l''état de la base avant tout retour.';
  end if;
  if exists (select 1 from prive.page_proposals where rubric = 'equipements') then
    raise exception 'Des propositions d''équipements existent : retour de la base refusé (revenir au code d''avant seulement).';
  end if;
end;
$$;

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
  h.revision as shifts_revision
from public.campuses c
join public.institutions i on i.id = c.institution_id
join public.geo_divisions d on d.id = c.division_id
left join public.campuses sp
  on sp.id = c.same_place_as_campus_id and sp.publication = 'publiee' and sp.trashed_at is null
left join public.institutions spi on spi.id = sp.institution_id
left join prive.horaires_a_publier h on h.campus_id = c.id
where c.publication = 'publiee';
revoke all on table public.public_campuses from public, anon, authenticated, service_role;
grant select on table public.public_campuses to anon, authenticated;
drop view prive.equipements_a_publier;

-- Les révisions -------------------------------------------------------------------------------------------------------------

drop trigger campus_facts_revision on public.campus_facts;
drop function prive.equipements_modifies();
drop function prive.tirer_revision_equipements(uuid);
drop function prive.revision_equipements_du_site(uuid);
drop trigger page_proposals_equipements_a_reverifier on prive.page_proposals;
drop function prive.retirer_equipements_a_reverifier();
drop function prive.lignes_servies(jsonb, prive.page_proposals);
drop function prive.ligne_ecrite_par(jsonb, jsonb, date);

-- Les fonctions d'avant (définitions de `20261202100000`, `20261202200000`, `20261204100000`) ---------------------------

create or replace function prive.base_de_rubrique(c public.campuses, p_rubric text) returns jsonb
language sql immutable set search_path = '' as $$
  select case p_rubric
    when 'horaires' then jsonb_build_object(
      'shifts', to_jsonb(coalesce((select array_agg(s order by s) from unnest(c.shifts::text[]) s), '{}'::text[])),
      'source', c.shifts_source, 'declared_on', c.shifts_declared_on)
  end;
$$;

create or replace function prive.normaliser_proposition(p_rubric text, p_proposed jsonb) returns jsonb
language plpgsql immutable set search_path = '' as $$
declare
  v text[];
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
  raise exception 'Cette rubrique ne se corrige pas encore depuis l''espace école.' using errcode = '22023';
end;
$$;

create or replace function public.my_campus_page(p_campus uuid, p_rubric text)
returns table (campus_id uuid, institution_name text, campus_name text, public_number text, published boolean,
               shifts text[], shifts_source text, shifts_declared_on date, base jsonb, entries_open boolean)
language plpgsql stable security definer set search_path = '' as $$
begin
  if p_rubric is null or p_rubric not in ('horaires') then
    raise exception 'Cette rubrique ne se corrige pas encore depuis l''espace école.' using errcode = '22023';
  end if;
  if not public.school_membership_allows(p_campus, 'proposer_site') then
    raise exception 'Votre accès ne permet pas de proposer une correction pour ce site.' using errcode = '42501';
  end if;
  return query
  select c.id, i.name, coalesce(nullif(btrim(c.label), ''), c.slug::text), c.public_number::text, c.publication = 'publiee',
         coalesce((select array_agg(s order by s) from unnest(c.shifts::text[]) s), '{}'::text[]),
         c.shifts_source, c.shifts_declared_on, prive.base_de_rubrique(c, p_rubric), prive.propositions_ouvertes()
  from public.campuses c join public.institutions i on i.id = c.institution_id
  where c.id = p_campus;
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
  if v_propose -> 'shifts' = v_base -> 'shifts' then
    raise exception 'Rien ne change : ces horaires sont déjà enregistrés dans le catalogue.' using errcode = '22023';
  end if;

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
$$;

create or replace function public.decide_page_proposal(p_id uuid, p_row_version integer, p_decision text, p_message text)
returns table (status public.statut_proposition, row_version integer, applied_revision uuid, replayed boolean)
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_admin uuid;
  v_texte text := nullif(btrim(coalesce(p_message, '')), '');
  v_vise public.statut_proposition;
  v_campus uuid;
  c public.campuses;
  v_p prive.page_proposals;
  v_actuels jsonb;
  v_revision uuid;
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
    v_actuels := prive.base_de_rubrique(c, v_p.rubric);
    if v_actuels -> 'shifts' = v_p.proposed -> 'shifts' then
      -- Déjà là (une acceptation d'avant une restauration, une saisie de l'administration) : rien à réécrire.
      v_revision := c.shifts_revision;
    elsif v_actuels -> 'shifts' = v_p.base -> 'shifts' then
      perform prive.appliquer_horaires(
        v_campus, (select array_agg(x::public.study_shift) from jsonb_array_elements_text(v_p.proposed -> 'shifts') x),
        'ecole', (v_p.submitted_at at time zone 'Africa/Brazzaville')::date, v_admin, v_p.id);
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
  v_resultat jsonb := '[]'::jsonb;
  v_p prive.page_proposals;
  v_vise public.statut_proposition;
begin
  perform public.exiger_admin_session();
  v_admin := public.current_user_id();
  if p_rubric is null or p_rubric not in ('horaires') then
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

  select r.ordre into v_ordre_vu from prive.revisions_horaires r
  where r.campus_id = c.id and r.revision = p_revision_seen;

  for v_p in
    select * from prive.page_proposals x
    where x.campus_id = p_campus and x.rubric = p_rubric and x.status = 'acceptee'
    order by x.accepted_at, x.id
    for update
  loop
    v_vise := case
      when v_ordre_vu is not null and p_revision_seen = v_p.applied_revision then 'en_ligne'
      when v_ordre_vu > (select r.ordre from prive.revisions_horaires r where r.revision = v_p.applied_revision)
        then 'remplacee'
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
  values (v_admin, p_campus, p_rubric, p_url, p_revision_seen, c.shifts_revision, v_resultat, p_built_at);
end;
$$;

drop function public.admin_page_proposals(text);
create function public.admin_page_proposals(p_view text)
returns table (proposal_id uuid, status public.statut_proposition, rubric public.rubrique_vitrine, institution_id uuid,
               institution_name text, campus_id uuid, campus_name text, campus_moved boolean, campus_published boolean,
               public_path text, author_name text, base jsonb, proposed jsonb, current_shifts text[],
               current_revision uuid, applied_revision uuid, submitted_at timestamptz, status_changed_at timestamptz,
               status_reason text, accepted_at timestamptz, due_at timestamptz, online_at timestamptz, online_url text,
               row_version integer, messages jsonb, online_built_at timestamptz)
language plpgsql stable security definer set search_path = '' as $$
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
         c.shifts_revision, p.applied_revision, p.submitted_at, p.status_changed_at, p.status_reason, p.accepted_at,
         prive.echeance_mise_en_ligne(p.accepted_at), p.online_at, p.online_url, p.row_version, prive.dialogue_de(p.id),
         p.online_built_at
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

-- Les écritures de l'administration, sans verrouiller le site d'abord.
CREATE OR REPLACE FUNCTION public.set_school_fact(p_campus uuid, p_fact uuid, p_key equipment_key, p_label text, p_value equipment_state, p_source fact_source, p_observed_on date, p_note text)
 RETURNS uuid
 LANGUAGE plpgsql
 SECURITY DEFINER
 SET search_path TO ''
AS $$
declare v_before jsonb;v_after jsonb;v_id uuid;
begin
  perform public.exiger_admin_session();
  if p_key is null or p_value is null or p_source is null or p_observed_on is null
    or p_observed_on>(current_timestamp at time zone 'Africa/Brazzaville')::date then
    raise exception 'Équipement, état, source et date réelle sont requis.' using errcode='22023';
  end if;
  if p_key='autre' and nullif(btrim(p_label),'') is null then
    raise exception 'Précise cet autre équipement.' using errcode='22023';
  end if;
  if p_source='terrain' and not (p_value='present' or (p_value='absent' and p_key='cloture')) then
    raise exception 'Le terrain dit seulement ce qu''il a vu : « il y en a ». Une absence se déclare par l’école (sauf la clôture, visible de la rue).' using errcode='22023';
  end if;
  if not exists (select 1 from public.campuses where id=p_campus) then raise exception 'École introuvable.' using errcode='P0002';end if;
  if p_fact is not null then
    select to_jsonb(f) into v_before from public.campus_facts f where id=p_fact and campus_id=p_campus for update;
    if not found then raise exception 'Équipement introuvable.' using errcode='P0002';end if;
    update public.campus_facts f set key=p_key,custom_label=case when p_key='autre' then nullif(btrim(p_label),'') else null end,
      value=p_value,source=p_source,observed_on=p_observed_on,note=nullif(btrim(p_note),'')
      where id=p_fact returning id,to_jsonb(f) into v_id,v_after;
  else
    insert into public.campus_facts(campus_id,key,custom_label,value,source,observed_on,note)
      values(p_campus,p_key,case when p_key='autre' then nullif(btrim(p_label),'') else null end,p_value,p_source,p_observed_on,nullif(btrim(p_note),''))
      returning id,to_jsonb(campus_facts) into v_id,v_after;
  end if;
  insert into prive.campus_fact_history(fact_id,campus_id,action,before_data,after_data,recorded_by)
    values(v_id,p_campus,case when p_fact is null then 'ajout' else 'modification' end,v_before,v_after,public.current_user_id());
  return v_id;
exception when unique_violation then
  raise exception 'Cet équipement existe déjà : modifie sa ligne.' using errcode='22023';
end;
$$
;

CREATE OR REPLACE FUNCTION public.withdraw_school_fact(p_campus uuid, p_fact uuid)
 RETURNS void
 LANGUAGE plpgsql
 SECURITY DEFINER
 SET search_path TO ''
AS $$
declare v_before jsonb;
begin
  perform public.exiger_admin_session();
  delete from public.campus_facts f where id=p_fact and campus_id=p_campus returning to_jsonb(f) into v_before;
  if not found then raise exception 'Équipement introuvable.' using errcode='P0002';end if;
  insert into prive.campus_fact_history(fact_id,campus_id,action,before_data,recorded_by)
    values(p_fact,p_campus,'retrait',v_before,public.current_user_id());
end;
$$
;

drop function prive.controler_changement(text, jsonb, jsonb);
drop function prive.equipements_apres(jsonb, jsonb, date);
drop function prive.appliquer_equipements(uuid, jsonb, date, uuid, uuid);
drop function prive.equipements_du_site(uuid, boolean);
drop table prive.revisions_equipements;
drop index prive.campus_fact_history_par_site;
alter table prive.campus_fact_history drop column proposal_step, drop column proposal_id;

alter domain public.rubrique_vitrine drop constraint rubrique_vitrine_check;
alter domain public.rubrique_vitrine add constraint rubrique_vitrine_check check (value in ('horaires'));

-- Les droits d'avant ------------------------------------------------------------------------------------------------------

revoke all on function
  prive.base_de_rubrique(public.campuses, text), prive.normaliser_proposition(text, jsonb),
  public.my_campus_page(uuid, text), public.submit_page_proposal(uuid, uuid, text, jsonb, jsonb),
  public.decide_page_proposal(uuid, integer, text, text),
  public.record_public_revision(uuid, text, text, uuid, timestamptz), public.admin_page_proposals(text),
  public.set_school_fact(uuid, uuid, public.equipment_key, text, public.equipment_state, public.fact_source, date, text),
  public.withdraw_school_fact(uuid, uuid)
from public, anon, authenticated, service_role;
grant execute on function
  public.my_campus_page(uuid, text), public.submit_page_proposal(uuid, uuid, text, jsonb, jsonb),
  public.decide_page_proposal(uuid, integer, text, text),
  public.record_public_revision(uuid, text, text, uuid, timestamptz), public.admin_page_proposals(text),
  public.set_school_fact(uuid, uuid, public.equipment_key, text, public.equipment_state, public.fact_source, date, text),
  public.withdraw_school_fact(uuid, uuid)
to authenticated;

commit;
