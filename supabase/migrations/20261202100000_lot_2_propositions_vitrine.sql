-- Lot 2 SaaS, première PR (ticket 258) : proposer une correction de la page d'un site, en commençant par les horaires.
--
-- 1. LA PROVENANCE PAR RUBRIQUE. Jusqu'ici, les horaires (`shifts`) et les langues (`teaching_languages`) d'un site
--    partageaient une seule source et un seul jour (`profile_source`, `profile_declared_on`) : appliquer une correction
--    d'horaires venue de l'école aurait réécrit la provenance des langues, qu'elle n'a pas dites. Chaque rubrique a
--    désormais la sienne (`shifts_source`, `shifts_declared_on`, `languages_source`, `languages_declared_on`), reprise de
--    l'ancienne. `set_campus_profile` garde sa signature : il date de nouveau la seule rubrique qui change (les deux quand
--    rien ne change et que l'administration redit le profil). `prive.appliquer_horaires` n'écrit que les horaires et leur
--    provenance : la relecture de NTanova (deuxième PR du lot) s'en servira. L'ancienne paire reste, tenue par la base
--    (la déclaration la plus récente des deux), pour ce qui la lit encore ; ne plus l'écrire ni la lire.
-- 2. UNE PROPOSITION (`prive.page_proposals`) vise un site et une rubrique. Elle garde l'établissement et les noms du
--    moment, l'auteur, le mandat qui l'a permise, la version de départ (ce que la personne a vu) et la version proposée.
--    Son identifiant est tiré par l'écran : un double appui ou une réponse perdue rejoue la même proposition, jamais une
--    deuxième. La base relit le mandat (`school_membership_allows`), verrouille le site puis le mandat, compare la version
--    de départ à la fiche (une fiche changée entre-temps demande de relire) et refuse une proposition qui ne change rien.
--    Une seule proposition par site et rubrique attend la relecture ; l'auteur peut retirer la sienne.
-- 3. LES ÉTATS : envoyée, précision demandée, refusée, acceptée (en attente de mise en ligne), en ligne, retirée, à
--    revérifier. Les transitions permises sont gardées par la base ; la relecture et la publication (deuxième PR) les
--    emprunteront. Chaque changement s'écrit dans `prive.journal_propositions` ; propositions et journal ne s'effacent ni
--    ne se réécrivent (sauf maintenance SQL qui le demande dans sa transaction).
-- 4. LE PÉRIMÈTRE SUIT LE SITE. Rattacher un site ailleurs, le fusionner ou le supprimer, ou supprimer son établissement,
--    renvoie dans la même transaction ses propositions non publiées (envoyées, en attente de précision, acceptées sans
--    être en ligne) à une vérification (`a_reverifier`), en plus de retirer les mandats (`prive.fermer_perimetre`).
--    Retirer le mandat de l'auteur ne touche pas ses propositions : NTanova les traite.
-- 5. LES NOUVELLES ENTRÉES se suspendent (`set_page_proposals_open`, administration, motif obligatoire, journalisé). Sans
--    réglage lisible, elles sont fermées. Livrées OUVERTES : aucun compte n'a de mandat tant que NTanova n'invite personne.
--
-- Codes de refus lisibles par l'API : `42501` (403, pas de mandat actif sur ce site), `22023` (400, saisie), `23505`
-- (409, une proposition attend déjà la relecture pour cette rubrique), `PT404`, `PT409` (la fiche a changé depuis la
-- lecture, ou l'état ne le permet plus), `PT423` (nouvelles corrections suspendues par NTanova).
-- Retour arrière : `supabase/retours/20261202100000_lot_2_propositions_vitrine.retour.sql`.

-- 1. La provenance par rubrique ---------------------------------------------------------------------------------------------

alter table public.campuses
  add column shifts_declared_on date,
  add column shifts_source text check (shifts_source in ('ecole', 'administration')),
  add column languages_declared_on date,
  add column languages_source text check (languages_source in ('ecole', 'administration'));
comment on column public.campuses.shifts_source is 'Qui a dit les horaires du site : l''école ou l''administration.';
comment on column public.campuses.shifts_declared_on is 'Le jour où les horaires du site ont été dits.';
comment on column public.campuses.languages_source is 'Qui a dit les langues d''enseignement du site.';
comment on column public.campuses.languages_declared_on is 'Le jour où les langues d''enseignement ont été dites.';
comment on column public.campuses.profile_source is
  'Ancienne source commune des horaires et des langues, tenue par la base (la plus récente des deux) : lire shifts_source et languages_source.';
comment on column public.campuses.profile_declared_on is
  'Ancien jour commun des horaires et des langues, tenu par la base (le plus récent des deux) : lire shifts_declared_on et languages_declared_on.';

-- La reprise ne touche pas la date de mise à jour du site : rien de ce que lisent les familles ne change.
alter table public.campuses disable trigger campuses_avant_modification;
update public.campuses c set
  shifts_declared_on = case when cardinality(c.shifts) > 0 then c.profile_declared_on end,
  shifts_source = case when cardinality(c.shifts) > 0 then c.profile_source end,
  languages_declared_on = case when cardinality(c.teaching_languages) > 0 then c.profile_declared_on end,
  languages_source = case when cardinality(c.teaching_languages) > 0 then c.profile_source end
where cardinality(c.shifts) > 0 or cardinality(c.teaching_languages) > 0;
alter table public.campuses enable trigger campuses_avant_modification;

alter table public.campuses
  add constraint campuses_horaires_provenance check (
    (cardinality(shifts) = 0 and shifts_declared_on is null and shifts_source is null)
    or (cardinality(shifts) > 0 and shifts_declared_on is not null and shifts_source is not null)),
  add constraint campuses_langues_provenance check (
    (cardinality(teaching_languages) = 0 and languages_declared_on is null and languages_source is null)
    or (cardinality(teaching_languages) > 0 and languages_declared_on is not null and languages_source is not null));

-- L'ancienne paire, tenue par la base : la déclaration la plus récente des deux (les horaires à égalité).
create function prive.provenance_commune() returns trigger
language plpgsql set search_path = '' as $$
begin
  if new.shifts_declared_on is null and new.languages_declared_on is null then
    new.profile_declared_on := null;
    new.profile_source := null;
  elsif new.languages_declared_on is null
        or (new.shifts_declared_on is not null and new.shifts_declared_on >= new.languages_declared_on) then
    new.profile_declared_on := new.shifts_declared_on;
    new.profile_source := new.shifts_source;
  else
    new.profile_declared_on := new.languages_declared_on;
    new.profile_source := new.languages_source;
  end if;
  return new;
end;
$$;
create trigger campuses_provenance_commune
  before insert or update of shifts, teaching_languages, shifts_declared_on, shifts_source, languages_declared_on,
    languages_source, profile_declared_on, profile_source on public.campuses
  for each row execute function prive.provenance_commune();

-- Même signature, même contrôle. Une rubrique dont la liste change prend la source et le jour donnés ; l'autre garde les
-- siens. Si rien ne change, l'administration redit le profil : les deux rubriques non vides sont datées de nouveau.
create or replace function public.set_campus_profile(
  p_campus uuid, p_shifts public.study_shift[], p_languages public.teaching_language[], p_declared_on date, p_source text
) returns void
language plpgsql security definer set search_path = '' as $$
declare
  c public.campuses;
  v_after public.campuses;
  v_shifts public.study_shift[] :=
    (select coalesce(array_agg(distinct s order by s), '{}') from unnest(coalesce(p_shifts, '{}')) s);
  v_langues public.teaching_language[] :=
    (select coalesce(array_agg(distinct l order by l), '{}') from unnest(coalesce(p_languages, '{}')) l);
  v_vide boolean := cardinality(coalesce(p_shifts, '{}')) = 0 and cardinality(coalesce(p_languages, '{}')) = 0;
  v_horaires_changent boolean;
  v_langues_changent boolean;
  v_redit boolean;
begin
  perform public.exiger_gestion_site(p_campus);
  select x.* into c from public.campuses x where x.id = p_campus for update;
  if not found then raise exception 'École introuvable.' using errcode = 'P0002'; end if;
  if not v_vide and (p_declared_on is null or p_declared_on > (current_timestamp at time zone 'Africa/Brazzaville')::date
                     or p_source is null or p_source not in ('ecole', 'administration')) then
    raise exception 'Dis qui le donne (l''école ou l''administration) et quand (une date réelle).' using errcode = '22023';
  end if;
  v_horaires_changent := v_shifts::text[] is distinct from
    (select coalesce(array_agg(distinct s order by s), '{}') from unnest(c.shifts) s)::text[];
  v_langues_changent := v_langues::text[] is distinct from
    (select coalesce(array_agg(distinct l order by l), '{}') from unnest(c.teaching_languages) l)::text[];
  v_redit := not v_horaires_changent and not v_langues_changent;
  update public.campuses x set
    shifts = v_shifts,
    teaching_languages = v_langues,
    shifts_declared_on = case when cardinality(v_shifts) = 0 then null
                              when v_horaires_changent or v_redit then p_declared_on else x.shifts_declared_on end,
    shifts_source = case when cardinality(v_shifts) = 0 then null
                         when v_horaires_changent or v_redit then p_source else x.shifts_source end,
    languages_declared_on = case when cardinality(v_langues) = 0 then null
                                 when v_langues_changent or v_redit then p_declared_on else x.languages_declared_on end,
    languages_source = case when cardinality(v_langues) = 0 then null
                            when v_langues_changent or v_redit then p_source else x.languages_source end,
    updated_at = now()
  where x.id = p_campus
  returning x.* into v_after;
  insert into prive.school_profile_history (institution_id, campus_id, action, before_data, after_data, recorded_by)
  values (c.institution_id, p_campus, 'site', prive.profil_du_site(c), prive.profil_du_site(v_after), public.current_user_id());
end;
$$;

-- Ce que l'historique garde d'un profil de site (les deux rubriques et leur provenance).
create function prive.profil_du_site(c public.campuses) returns jsonb
language sql immutable set search_path = '' as $$
  select jsonb_build_object(
    'shifts', c.shifts, 'shifts_source', c.shifts_source, 'shifts_declared_on', c.shifts_declared_on,
    'teaching_languages', c.teaching_languages, 'languages_source', c.languages_source,
    'languages_declared_on', c.languages_declared_on,
    'profile_declared_on', c.profile_declared_on, 'profile_source', c.profile_source);
$$;

-- Écrit les horaires d'un site et leur seule provenance : les langues, leur source et leur jour ne bougent pas. Sans
-- garde : jamais exécutable par l'API ; l'appelant (la relecture de NTanova) contrôle l'acteur et le périmètre.
create function prive.appliquer_horaires(
  p_campus uuid, p_shifts public.study_shift[], p_source text, p_declared_on date, p_actor uuid, p_proposal uuid
) returns void
language plpgsql set search_path = '' as $$
declare
  c public.campuses;
  v_after public.campuses;
  v_shifts public.study_shift[] :=
    (select coalesce(array_agg(distinct s order by s), '{}') from unnest(coalesce(p_shifts, '{}')) s);
begin
  if cardinality(v_shifts) = 0 or p_source is null or p_source not in ('ecole', 'administration') or p_declared_on is null
     or p_declared_on > (current_timestamp at time zone 'Africa/Brazzaville')::date then
    raise exception 'Des horaires, qui les dit et quand (une date réelle).' using errcode = '22023';
  end if;
  select x.* into c from public.campuses x where x.id = p_campus for update;
  if not found then raise exception 'Site introuvable.' using errcode = 'PT404'; end if;
  update public.campuses x set shifts = v_shifts, shifts_source = p_source, shifts_declared_on = p_declared_on, updated_at = now()
  where x.id = p_campus
  returning x.* into v_after;
  insert into prive.school_profile_history (institution_id, campus_id, action, before_data, after_data, recorded_by)
  values (c.institution_id, p_campus, 'site', prive.profil_du_site(c),
          prive.profil_du_site(v_after) || jsonb_build_object('proposition', p_proposal), p_actor);
end;
$$;

-- 2. Les listes et les tables -----------------------------------------------------------------------------------------------

-- Les rubriques qu'une école peut proposer de corriger : les horaires d'abord ; les suivantes s'ajoutent ici.
create domain public.rubrique_vitrine as text check (value in ('horaires'));
create domain public.statut_proposition as text check (value in (
  'envoyee', 'precision_demandee', 'refusee', 'acceptee', 'en_ligne', 'retiree', 'a_reverifier'));

create table prive.page_proposals (
  id uuid primary key,
  institution_id uuid not null,
  institution_name text not null,
  campus_id uuid not null,
  campus_name text not null,
  rubric public.rubrique_vitrine not null,
  author_id uuid not null,
  membership_id uuid not null,
  base jsonb not null check (jsonb_typeof(base) = 'object'),
  proposed jsonb not null check (jsonb_typeof(proposed) = 'object'),
  status public.statut_proposition not null default 'envoyee',
  submitted_at timestamptz not null default now(),
  status_changed_at timestamptz not null default now(),
  status_reason text check (char_length(status_reason) <= 500),
  row_version integer not null default 1
);
comment on table prive.page_proposals is
  'Corrections de page proposées par une école (lot 2 SaaS) : un site, une rubrique, la version de départ et la version proposée, l''auteur et le mandat qui l''a permise. Sans clé vers les sites, les établissements et les mandats : l''historique survit à leur disparition.';
comment on column prive.page_proposals.id is 'Tiré par l''écran avant l''envoi : un double appui ou une réponse perdue rejoue la même proposition.';
comment on column prive.page_proposals.base is 'Ce que la personne a vu au départ (la rubrique et sa provenance), comparé à la fiche à l''envoi.';
-- Une seule proposition par site et rubrique attend la relecture (envoyée, ou en attente de précision).
create unique index page_proposals_une_ouverte on prive.page_proposals (campus_id, rubric)
  where status in ('envoyee', 'precision_demandee');
create index page_proposals_par_site on prive.page_proposals (campus_id, submitted_at);
create index page_proposals_par_auteur on prive.page_proposals (author_id, submitted_at);
create index page_proposals_a_traiter on prive.page_proposals (status, submitted_at)
  where status in ('envoyee', 'precision_demandee', 'acceptee', 'a_reverifier');

-- Sans clé étrangère : le journal survit à tout.
create table prive.journal_propositions (
  id bigint generated always as identity primary key,
  at timestamptz not null default now(),
  action text not null check (action in ('proposition_envoyee', 'proposition_etat', 'entrees_suspendues', 'entrees_rouvertes')),
  actor uuid,
  proposal_id uuid,
  institution_id uuid,
  campus_id uuid,
  rubric public.rubrique_vitrine,
  from_status public.statut_proposition,
  to_status public.statut_proposition,
  reason text check (char_length(reason) <= 500),
  constraint journal_propositions_cible check ((action like 'entrees_%') = (proposal_id is null))
);
comment on table prive.journal_propositions is
  'Les gestes sur les propositions de page : envoi, chaque changement d''état (qui : l''auteur, l''administration ; vide : un changement de périmètre ou la maintenance SQL), et la suspension des nouvelles entrées.';
create index journal_propositions_par_proposition on prive.journal_propositions (proposal_id, at);

create table prive.reglages_vitrine (
  seul boolean primary key default true check (seul),
  propositions_ouvertes boolean not null,
  changed_at timestamptz not null default now(),
  changed_by uuid,
  reason text not null check (char_length(reason) between 3 and 500)
);
insert into prive.reglages_vitrine (propositions_ouvertes, reason)
values (true, 'livré ouvert : aucun mandat n''existe tant que NTanova n''invite personne');

alter table prive.page_proposals enable row level security;
alter table prive.journal_propositions enable row level security;
alter table prive.reglages_vitrine enable row level security;
revoke all on table prive.page_proposals, prive.journal_propositions, prive.reglages_vitrine
  from public, anon, authenticated, service_role;
revoke all on sequence prive.journal_propositions_id_seq from public, anon, authenticated, service_role;

-- 3. Les états, le journal et l'historique, gardés par la base --------------------------------------------------------------

create function prive.proposition_avant_ecriture() returns trigger
language plpgsql set search_path = '' as $$
begin
  if tg_op = 'INSERT' then
    if new.status is distinct from 'envoyee' then
      raise exception 'Une proposition s''ouvre envoyée.' using errcode = '22023';
    end if;
    new.submitted_at := now();
    new.status_changed_at := now();
    new.row_version := 1;
    return new;
  end if;
  if (new.id, new.institution_id, new.institution_name, new.campus_id, new.campus_name, new.rubric, new.author_id,
      new.membership_id, new.base, new.proposed, new.submitted_at)
     is distinct from
     (old.id, old.institution_id, old.institution_name, old.campus_id, old.campus_name, old.rubric, old.author_id,
      old.membership_id, old.base, old.proposed, old.submitted_at) then
    raise exception 'Une proposition ne change que d''état : son site, son auteur et son contenu restent.' using errcode = '42501';
  end if;
  if new.status = old.status then
    raise exception 'La proposition est déjà dans cet état.' using errcode = 'PT409';
  end if;
  if not (
    (old.status = 'envoyee' and new.status in ('precision_demandee', 'refusee', 'acceptee', 'retiree', 'a_reverifier'))
    or (old.status = 'precision_demandee' and new.status in ('envoyee', 'refusee', 'acceptee', 'retiree', 'a_reverifier'))
    or (old.status = 'a_reverifier' and new.status in ('envoyee', 'refusee', 'acceptee'))
    or (old.status = 'acceptee' and new.status in ('en_ligne', 'a_reverifier'))
  ) then
    raise exception 'Cette proposition ne peut plus passer de « % » à « % ».', old.status, new.status using errcode = 'PT409';
  end if;
  new.status_changed_at := now();
  new.row_version := old.row_version + 1;
  return new;
end;
$$;
create trigger proposition_avant_ecriture before insert or update on prive.page_proposals
  for each row execute function prive.proposition_avant_ecriture();

create function prive.proposition_au_journal() returns trigger
language plpgsql set search_path = '' as $$
begin
  insert into prive.journal_propositions (action, actor, proposal_id, institution_id, campus_id, rubric, from_status, to_status, reason)
  values (case when tg_op = 'INSERT' then 'proposition_envoyee' else 'proposition_etat' end, public.current_user_id(),
          new.id, new.institution_id, new.campus_id, new.rubric,
          case when tg_op = 'UPDATE' then old.status end, new.status, new.status_reason);
  return new;
end;
$$;
create trigger proposition_au_journal after insert or update of status on prive.page_proposals
  for each row execute function prive.proposition_au_journal();

create function prive.historique_des_propositions_garde() returns trigger
language plpgsql set search_path = '' as $$
begin
  if coalesce(current_setting('ntanova.effacer_historique_des_propositions', true), '') = 'oui' then
    return case when tg_op = 'DELETE' then old else new end;
  end if;
  raise exception 'L''historique des propositions ne s''efface ni ne se réécrit.' using errcode = '42501';
end;
$$;
create trigger historique_garde before delete on prive.page_proposals
  for each row execute function prive.historique_des_propositions_garde();
create trigger historique_garde_vidage before truncate on prive.page_proposals
  for each statement execute function prive.historique_des_propositions_garde();
create trigger historique_garde before update or delete on prive.journal_propositions
  for each row execute function prive.historique_des_propositions_garde();
create trigger historique_garde_vidage before truncate on prive.journal_propositions
  for each statement execute function prive.historique_des_propositions_garde();

-- 4. Le périmètre suit le site : les propositions non publiées repassent par une vérification ------------------------------

create or replace function prive.fermer_perimetre(p_institution uuid, p_campus uuid, p_motif text, p_details jsonb) returns void
language plpgsql volatile set search_path = '' as $$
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
$$;

-- 5. Les gardes et lectures communes ---------------------------------------------------------------------------------------

create function prive.propositions_ouvertes() returns boolean
language sql stable set search_path = '' as $$
  select coalesce((select r.propositions_ouvertes from prive.reglages_vitrine r where r.seul), false);
$$;

-- La version de départ d'une rubrique : ce que la fiche dit et qui l'a dit.
create function prive.base_de_rubrique(c public.campuses, p_rubric text) returns jsonb
language sql immutable set search_path = '' as $$
  select case p_rubric
    when 'horaires' then jsonb_build_object(
      'shifts', to_jsonb(coalesce((select array_agg(s order by s) from unnest(c.shifts::text[]) s), '{}'::text[])),
      'source', c.shifts_source, 'declared_on', c.shifts_declared_on)
  end;
$$;

-- La proposition d'horaires, normalisée (une liste triée, sans doublon, de 1 à 4 valeurs connues), ou un refus.
create function prive.normaliser_proposition(p_rubric text, p_proposed jsonb) returns jsonb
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

-- Le mandat actif qui permet au compte connecté de proposer sur ce site, À CET INSTANT, verrouillé jusqu'à la fin de la
-- transaction : le site d'abord (`prive.verrouiller_perimetre`, `for share`), puis le mandat (`for share`). Un
-- rattachement, une fusion, une suspension ou un retrait du même site ou mandat attend, ou a déjà eu lieu et se voit.
-- Le mandat de site passe avant celui de l'établissement. Refus `42501` sinon, sans dire si le site existe.
create function prive.mandat_pour_proposer(
  p_campus uuid, out membership_id uuid, out institution_id uuid, out institution_name text, out campus_name text
)
language plpgsql volatile set search_path = '' as $$
declare
  v_compte uuid := public.current_user_id();
  v_noms record;
begin
  if v_compte is null then
    raise exception 'Connectez-vous d''abord.' using errcode = '42501';
  end if;
  select c.institution_id into institution_id from public.campuses c where c.id = p_campus;
  if institution_id is not null then
    begin
      select * into v_noms from prive.verrouiller_perimetre(institution_id, p_campus);
    exception when sqlstate '22023' or sqlstate 'PT404' then
      institution_id := null;
    end;
  end if;
  if institution_id is not null then
    select m.id into membership_id
    from public.school_memberships m
    where m.account_id = v_compte and m.status = 'actif' and m.institution_id = mandat_pour_proposer.institution_id
      and (m.campus_id = p_campus or m.campus_id is null)
    order by m.campus_id is null, m.granted_at, m.id
    limit 1
    for share;
  end if;
  if membership_id is null then
    raise exception 'Votre accès ne permet pas de proposer une correction pour ce site.' using errcode = '42501';
  end if;
  institution_name := v_noms.institution_name;
  campus_name := v_noms.campus_name;
end;
$$;

-- 6. L'école : lire sa page, proposer, suivre, retirer -------------------------------------------------------------------

-- Les sites où le compte connecté peut proposer une correction, à cet instant (un mandat d'établissement couvre ses
-- sites actifs). Pour choisir le site quand on a plusieurs accès.
create function public.my_proposable_sites()
returns table (campus_id uuid, institution_id uuid, institution_name text, campus_name text, public_number text,
               published boolean)
language sql stable security definer set search_path = '' as $$
  select distinct on (c.id) c.id, c.institution_id, i.name, coalesce(nullif(btrim(c.label), ''), c.slug::text),
         c.public_number::text, c.publication = 'publiee'
  from public.school_memberships m
  join public.campuses c on c.institution_id = m.institution_id and (m.campus_id = c.id or m.campus_id is null)
  join public.institutions i on i.id = c.institution_id
  where m.account_id = (select public.current_user_id()) and m.status = 'actif'
    and c.trashed_at is null and c.publication <> 'retiree'
  order by c.id;
$$;

-- La rubrique d'un site telle que la fiche la dit, et sa version de départ, pour qui peut y proposer une correction.
create function public.my_campus_page(p_campus uuid, p_rubric text)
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

-- Envoie une proposition. Rejouable : le même identifiant, par le même compte, pour le même contenu, rend la même
-- proposition (`replayed`), même si les entrées ont été suspendues ou la fiche changée depuis.
create function public.submit_page_proposal(p_id uuid, p_campus uuid, p_rubric text, p_base jsonb, p_proposed jsonb)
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

-- Les propositions d'un site, pour qui peut y proposer à cet instant : celles de son établissement d'aujourd'hui (pas
-- celles d'un ancien rattachement), les plus récentes d'abord. `mine` : envoyée par le compte connecté.
create function public.my_page_proposals(p_campus uuid)
returns table (proposal_id uuid, rubric public.rubrique_vitrine, status public.statut_proposition, base jsonb,
               proposed jsonb, submitted_at timestamptz, status_changed_at timestamptz, status_reason text, mine boolean,
               row_version integer)
language plpgsql stable security definer set search_path = '' as $$
begin
  if not public.school_membership_allows(p_campus, 'proposer_site') then
    raise exception 'Votre accès ne permet pas de suivre les corrections de ce site.' using errcode = '42501';
  end if;
  return query
  select p.id, p.rubric, p.status, p.base, p.proposed, p.submitted_at, p.status_changed_at,
         -- Le motif d'un changement de périmètre est interne ; la phrase de NTanova (précision, refus) se lit.
         case when p.status in ('precision_demandee', 'refusee') then p.status_reason end,
         p.author_id = (select public.current_user_id()), p.row_version
  from prive.page_proposals p
  where p.campus_id = p_campus and p.institution_id = (select c.institution_id from public.campuses c where c.id = p_campus)
  order by p.submitted_at desc, p.id
  limit 50;
end;
$$;

-- L'auteur retire sa proposition tant que NTanova ne l'a pas tranchée (envoyée, ou en attente de précision), avec un
-- mandat encore actif sur le site. `p_row_version` : la version lue ; une proposition changée entre-temps demande de relire.
create function public.withdraw_page_proposal(p_id uuid, p_row_version integer)
returns public.statut_proposition
language plpgsql volatile security definer set search_path = '' as $$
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
$$;

-- Les nouvelles entrées sont-elles ouvertes ? (L'écran le dit avant qu'on remplisse.)
create function public.page_proposals_open() returns boolean
language sql stable security definer set search_path = '' as $$
  select prive.propositions_ouvertes();
$$;

-- 7. L'administration : suspendre ou rouvrir les nouvelles entrées ------------------------------------------------------

create function public.set_page_proposals_open(p_open boolean, p_reason text) returns boolean
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_motif text := btrim(coalesce(p_reason, ''));
begin
  perform public.exiger_admin_session();
  if p_open is null or char_length(v_motif) < 3 or char_length(v_motif) > 500 then
    raise exception 'Dis si les entrées s''ouvrent ou se ferment, et pourquoi (3 à 500 caractères).' using errcode = '22023';
  end if;
  insert into prive.reglages_vitrine as r (seul, propositions_ouvertes, changed_at, changed_by, reason)
  values (true, p_open, now(), public.current_user_id(), v_motif)
  on conflict (seul) do update set propositions_ouvertes = excluded.propositions_ouvertes, changed_at = excluded.changed_at,
    changed_by = excluded.changed_by, reason = excluded.reason;
  insert into prive.journal_propositions (action, actor, reason)
  values (case when p_open then 'entrees_rouvertes' else 'entrees_suspendues' end, public.current_user_id(), v_motif);
  return p_open;
end;
$$;

-- 8. Les droits d'exécution ------------------------------------------------------------------------------------------------

revoke all on function
  prive.provenance_commune(), prive.profil_du_site(public.campuses),
  prive.appliquer_horaires(uuid, public.study_shift[], text, date, uuid, uuid),
  prive.proposition_avant_ecriture(), prive.proposition_au_journal(), prive.historique_des_propositions_garde(),
  prive.propositions_ouvertes(), prive.base_de_rubrique(public.campuses, text), prive.normaliser_proposition(text, jsonb),
  prive.mandat_pour_proposer(uuid),
  public.my_proposable_sites(), public.my_campus_page(uuid, text),
  public.submit_page_proposal(uuid, uuid, text, jsonb, jsonb), public.my_page_proposals(uuid),
  public.withdraw_page_proposal(uuid, integer), public.page_proposals_open(), public.set_page_proposals_open(boolean, text)
from public, anon, authenticated, service_role;
grant execute on function
  public.my_proposable_sites(), public.my_campus_page(uuid, text),
  public.submit_page_proposal(uuid, uuid, text, jsonb, jsonb), public.my_page_proposals(uuid),
  public.withdraw_page_proposal(uuid, integer), public.page_proposals_open(), public.set_page_proposals_open(boolean, text)
to authenticated;

comment on function public.submit_page_proposal(uuid, uuid, text, jsonb, jsonb) is
  'Le compte connecté, mandaté sur le site, propose une correction d''une rubrique ; rejouable par le même identifiant.';
comment on function public.my_page_proposals(uuid) is
  'Les propositions d''un site, pour qui peut y proposer à cet instant.';
comment on function public.set_page_proposals_open(boolean, text) is
  'Administration : suspendre ou rouvrir les nouvelles corrections proposées par les écoles (motif obligatoire, journalisé).';
