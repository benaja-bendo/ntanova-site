-- Lot 2 SaaS, deuxième PR (ticket 258) : la relecture de NTanova et la mise en ligne constatée des corrections de page.
--
-- 1. LA RÉVISION DES HORAIRES. Chaque fois que les horaires d'un site changent (quel que soit le chemin : relecture,
--    administration, maintenance), la base tire une nouvelle révision (`campuses.shifts_revision`). La projection publique
--    donne la dernière révision publiable et la fiche construite la porte (`data-revision-horaires`). Les révisions
--    associées à des propositions à revérifier ne sont plus éligibles à la construction. Une restauration conserve
--    l'historique des révisions avec le catalogue.
-- 2. LES DÉCISIONS de NTanova (`decide_page_proposal`, administration, `exiger_admin_session`) : demander une précision,
--    refuser (phrase lue par l'école, obligatoire) ou accepter. Ordre des verrous : le site (`for update`), puis la
--    proposition, comme un rattachement (le site, puis ses mandats et ses propositions). Accepter relit la fiche : le
--    site doit appartenir encore à l'établissement de la proposition, et ses horaires être ceux du départ (sinon `PT409` :
--    la fiche a changé, demander une précision ou refuser). Les horaires déjà identiques à la proposition (une proposition
--    acceptée avant une restauration, par exemple) ne se réécrivent pas : la révision en place est retenue. Accepter
--    n'écrit QUE les horaires et leur provenance (`prive.appliquer_horaires`, source « école », dite le jour de l'envoi à
--    Brazzaville) : les langues, leur source et leur jour ne bougent pas.
-- 3. LE DIALOGUE. La question de NTanova, la réponse de l'école, le refus : `prive.page_proposal_messages`, qui ne
--    s'efface ni ne se réécrit. L'école répond (`answer_page_proposal`) avec un mandat actif sur le site à cet instant ;
--    la proposition repasse « envoyée », son contenu d'origine intact. Rejouable par l'identifiant de la réponse.
-- 4. EN LIGNE. Après la mise en ligne, l'administration constate ce que sert l'URL publique d'un site
--    (`record_public_revision`). L'adresse doit être celle de la fiche sur l'origine publique réglée (`https://ntanova.com`
--    par défaut ; une recette règle la sienne en SQL). Pour chaque proposition acceptée de ce site : la révision servie
--    est la sienne → « en ligne » ; une révision plus récente est servie à sa place → « remplacée » ; sinon
--    (construction échouée, pas encore lancée, ancienne page) rien ne change. Chaque constat s'écrit
--    (`prive.constats_publication`). La base ne lit pas l'URL elle-même : le constat est un geste de l'administration,
--    journalisé. Une proposition « à revérifier » (rattachement, fusion, restauration) n'est jamais mise en ligne par un
--    constat : il faut d'abord la relire et l'accepter.
-- 5. LE DÉLAI. `accepted_at` et `online_at` sont gardés ; l'échéance visée est la fin du prochain jour ouvré (lundi à
--    vendredi, heure de Brazzaville, jours fériés non comptés) après l'acceptation (`prive.echeance_mise_en_ligne`).
--
-- Codes de refus : `42501` (403), `22023` (400), `PT404`, `PT409` (l'état ou la fiche a changé : relire).
-- Retour arrière : `supabase/retours/20261202200000_lot_2_relecture_publication.retour.sql`.

-- 1. La révision des horaires ------------------------------------------------------------------------------------------------

alter table public.campuses add column shifts_revision uuid;
comment on column public.campuses.shifts_revision is
  'Révision des horaires du site, tirée par la base à chaque changement (`prive.revision_des_horaires`) ; publique, portée par la fiche construite.';

alter table public.campuses disable trigger campuses_avant_modification;
update public.campuses set shifts_revision = gen_random_uuid();
alter table public.campuses enable trigger campuses_avant_modification;
alter table public.campuses alter column shifts_revision set not null;

create table prive.revisions_horaires (
  revision uuid primary key,
  campus_id uuid not null references public.campuses(id) on delete cascade,
  ordre bigint generated always as identity,
  shifts public.study_shift[] not null,
  source text,
  declared_on date,
  proposal_id uuid
);
create index revisions_horaires_par_site on prive.revisions_horaires (campus_id, ordre desc);
alter table prive.revisions_horaires enable row level security;
revoke all on table prive.revisions_horaires from public, anon, authenticated, service_role;
revoke all on sequence prive.revisions_horaires_ordre_seq from public, anon, authenticated, service_role;

insert into prive.revisions_horaires (revision, campus_id, shifts, source, declared_on)
select shifts_revision, id, shifts, shifts_source, shifts_declared_on from public.campuses;

create function prive.revision_des_horaires() returns trigger
language plpgsql set search_path = '' as $$
begin
  if tg_op = 'INSERT' then
    new.shifts_revision := gen_random_uuid();
  elsif new.shifts is distinct from old.shifts then
    new.shifts_revision := gen_random_uuid();
  else
    new.shifts_revision := old.shifts_revision;
  end if;
  return new;
end;
$$;
create trigger campuses_revision_des_horaires
  before insert or update of shifts, shifts_revision on public.campuses
  for each row execute function prive.revision_des_horaires();

-- Seul ce déclencheur ajoute une révision, même quand l'écriture du site passe par les droits directs de l'admin.
-- La restauration d'une archive réimporte le site et ses révisions ensemble, déclencheurs désactivés.
create function prive.enregistrer_revision_horaires() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  if tg_op = 'INSERT' or new.shifts_revision is distinct from old.shifts_revision then
    insert into prive.revisions_horaires (revision, campus_id, shifts, source, declared_on)
    values (new.shifts_revision, new.id, new.shifts, new.shifts_source, new.shifts_declared_on);
  elsif (new.shifts_source, new.shifts_declared_on) is distinct from (old.shifts_source, old.shifts_declared_on) then
    update prive.revisions_horaires r set source = new.shifts_source, declared_on = new.shifts_declared_on
    where r.revision = new.shifts_revision;
  end if;
  return null;
end;
$$;
create trigger campuses_enregistrer_revision_horaires
  after insert or update of shifts, shifts_revision, shifts_source, shifts_declared_on on public.campuses
  for each row execute function prive.enregistrer_revision_horaires();

-- 2. Les états : « remplacée », et la précision demandée après une revérification --------------------------------------------

alter domain public.statut_proposition drop constraint statut_proposition_check;
alter domain public.statut_proposition add constraint statut_proposition_check check (value in (
  'envoyee', 'precision_demandee', 'refusee', 'acceptee', 'en_ligne', 'retiree', 'a_reverifier', 'remplacee'));

alter table prive.page_proposals
  add column accepted_at timestamptz,
  add column accepted_by uuid,
  add column applied_revision uuid,
  add column online_at timestamptz,
  add column online_url text check (char_length(online_url) <= 500);
comment on column prive.page_proposals.applied_revision is
  'La révision des horaires du site écrite (ou retenue) à l''acceptation : celle qu''on doit lire à l''URL publique.';
comment on column prive.page_proposals.online_at is
  'Le moment du constat : la révision acceptée était servie à l''URL publique (`online_url`).';

-- Une acceptation peut préparer la construction. Un transfert, une fusion ou une restauration peut ensuite la
-- renvoyer en vérification. La construction reprend alors la dernière révision encore publiable (écriture directe
-- du catalogue ou correction encore acceptée/déjà constatée), même si plusieurs acceptations ont été mises en attente.
create view prive.horaires_a_publier as
select c.id as campus_id, h.revision, h.shifts, h.source, h.declared_on
from public.campuses c
left join lateral (
  select r.* from prive.revisions_horaires r
  where r.campus_id = c.id
    and (r.proposal_id is null or exists (
      select 1 from prive.page_proposals p
      where p.campus_id = c.id and p.applied_revision = r.revision
        and (p.status = 'en_ligne' or (p.status = 'acceptee' and p.institution_id = c.institution_id))
    ))
  order by r.ordre desc limit 1
) h on true;
revoke all on table prive.horaires_a_publier from public, anon, authenticated, service_role;
create index page_proposals_par_revision on prive.page_proposals (applied_revision) where applied_revision is not null;

-- La projection publique, avec la révision en dernière colonne (même définition que `20261201100000` sinon).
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

create or replace function prive.proposition_avant_ecriture() returns trigger
language plpgsql set search_path = '' as $$
begin
  if tg_op = 'INSERT' then
    if new.status is distinct from 'envoyee' then
      raise exception 'Une proposition s''ouvre envoyée.' using errcode = '22023';
    end if;
    new.submitted_at := now();
    new.status_changed_at := now();
    new.row_version := 1;
    new.accepted_at := null;
    new.accepted_by := null;
    new.applied_revision := null;
    new.online_at := null;
    new.online_url := null;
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
    or (old.status = 'a_reverifier' and new.status in ('envoyee', 'precision_demandee', 'refusee', 'acceptee'))
    or (old.status = 'acceptee' and new.status in ('en_ligne', 'remplacee', 'a_reverifier'))
  ) then
    raise exception 'Cette proposition ne peut plus passer de « % » à « % ».', old.status, new.status using errcode = 'PT409';
  end if;
  -- L'acceptation porte sa révision ; la mise en ligne, son constat. Rien d'autre ne les écrit.
  if new.status = 'acceptee' then
    if new.applied_revision is null or new.accepted_at is null then
      raise exception 'Une acceptation dit la révision écrite.' using errcode = '22023';
    end if;
  elsif new.status = 'en_ligne' then
    if new.online_at is null or new.online_url is null or new.applied_revision is distinct from old.applied_revision then
      raise exception 'Une mise en ligne se constate sur la révision acceptée.' using errcode = '22023';
    end if;
  elsif (new.applied_revision, new.accepted_at, new.online_at) is distinct from (old.applied_revision, old.accepted_at, old.online_at)
        and not (old.status = 'acceptee' and new.status in ('remplacee', 'a_reverifier')) then
    raise exception 'L''acceptation et la mise en ligne ne s''écrivent qu''avec leur état.' using errcode = '42501';
  end if;
  new.status_changed_at := now();
  new.row_version := old.row_version + 1;
  return new;
end;
$$;

-- 3. Le dialogue et les constats ---------------------------------------------------------------------------------------------

create table prive.page_proposal_messages (
  id uuid primary key,
  proposal_id uuid not null,
  -- L'horloge réelle : deux messages d'une même transaction gardent leur ordre.
  at timestamptz not null default clock_timestamp(),
  author_kind text not null check (author_kind in ('ntanova', 'ecole')),
  author_id uuid,
  kind text not null check (kind in ('precision', 'reponse', 'refus')),
  body text not null check (char_length(body) between 3 and 1000),
  check ((author_kind = 'ecole') = (kind = 'reponse'))
);
comment on table prive.page_proposal_messages is
  'Le dialogue d''une proposition de page : la question ou le refus de NTanova, la réponse de l''école. Ne s''efface ni ne se réécrit ; sans clé étrangère, comme le journal.';
create index page_proposal_messages_par_proposition on prive.page_proposal_messages (proposal_id, at);

create table prive.constats_publication (
  id bigint generated always as identity primary key,
  at timestamptz not null default now(),
  actor uuid,
  campus_id uuid not null,
  rubric public.rubrique_vitrine not null,
  url text not null check (char_length(url) <= 500),
  revision_seen uuid,
  campus_revision uuid,
  result jsonb not null
);
comment on table prive.constats_publication is
  'Chaque lecture de l''URL publique d''un site par l''administration : la révision servie, celle du catalogue au même instant, et ce qu''il en est advenu des propositions acceptées.';
create index constats_publication_par_site on prive.constats_publication (campus_id, at);

alter table prive.reglages_vitrine add column origine_publique text not null default 'https://ntanova.com'
  check (origine_publique ~ '^https?://[a-z0-9.:-]+$');
comment on column prive.reglages_vitrine.origine_publique is
  'L''origine dont l''URL de fiche fait foi pour dire « en ligne ». La recette isolée règle la sienne en SQL ; jamais par l''API.';

alter table prive.page_proposal_messages enable row level security;
alter table prive.constats_publication enable row level security;
revoke all on table prive.page_proposal_messages, prive.constats_publication from public, anon, authenticated, service_role;
revoke all on sequence prive.constats_publication_id_seq from public, anon, authenticated, service_role;

create trigger historique_garde before update or delete on prive.page_proposal_messages
  for each row execute function prive.historique_des_propositions_garde();
create trigger historique_garde_vidage before truncate on prive.page_proposal_messages
  for each statement execute function prive.historique_des_propositions_garde();
create trigger historique_garde before update or delete on prive.constats_publication
  for each row execute function prive.historique_des_propositions_garde();
create trigger historique_garde_vidage before truncate on prive.constats_publication
  for each statement execute function prive.historique_des_propositions_garde();

-- 4. Le délai ----------------------------------------------------------------------------------------------------------------

-- La fin du prochain jour ouvré après `p_at` (lundi à vendredi, à Brazzaville) : minuit qui le suit. Jours fériés non comptés.
create function prive.echeance_mise_en_ligne(p_at timestamptz) returns timestamptz
language plpgsql stable set search_path = '' as $$
declare
  d date := (p_at at time zone 'Africa/Brazzaville')::date + 1;
begin
  if p_at is null then return null; end if;
  while extract(isodow from d) in (6, 7) loop
    d := d + 1;
  end loop;
  return (d + 1)::timestamp at time zone 'Africa/Brazzaville';
end;
$$;

-- Le dialogue d'une proposition, tel que l'école peut le lire (sans identifiant de compte).
create function prive.dialogue_de(p_proposal uuid) returns jsonb
language sql stable set search_path = '' as $$
  select coalesce(jsonb_agg(jsonb_build_object('id', m.id, 'at', m.at, 'auteur', m.author_kind, 'genre', m.kind, 'texte', m.body)
                            order by m.at, m.id), '[]'::jsonb)
  from prive.page_proposal_messages m where m.proposal_id = p_proposal;
$$;

-- 5. L'école : lire le dialogue, répondre ----------------------------------------------------------------------------------

drop function public.my_page_proposals(uuid);
create function public.my_page_proposals(p_campus uuid)
returns table (proposal_id uuid, rubric public.rubrique_vitrine, status public.statut_proposition, base jsonb,
               proposed jsonb, submitted_at timestamptz, status_changed_at timestamptz, status_reason text, mine boolean,
               row_version integer, accepted_at timestamptz, online_at timestamptz, messages jsonb)
language plpgsql stable security definer set search_path = '' as $$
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
$$;

-- L'école répond à une précision demandée. Toute personne qui peut proposer sur le site à cet instant (pas seulement
-- l'auteur : une collègue peut répondre) ; la proposition repasse « envoyée », son contenu intact. Rejouable par
-- `p_reply_id` (la même réponse, du même compte, rend l'état courant).
create function public.answer_page_proposal(p_id uuid, p_row_version integer, p_reply_id uuid, p_message text)
returns table (status public.statut_proposition, row_version integer, replayed boolean)
language plpgsql volatile security definer set search_path = '' as $$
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
$$;

-- 6. L'administration : la file, les décisions, le constat -----------------------------------------------------------------

-- La file de relecture. `p_view` : `a_traiter` (envoyées, à revérifier), `attente_ecole` (précision demandée),
-- `a_publier` (acceptées, en attente de mise en ligne), `closes` (les 50 dernières tranchées).
create function public.admin_page_proposals(p_view text)
returns table (proposal_id uuid, status public.statut_proposition, rubric public.rubrique_vitrine, institution_id uuid,
               institution_name text, campus_id uuid, campus_name text, campus_moved boolean, campus_published boolean,
               public_path text, author_name text, base jsonb, proposed jsonb, current_shifts text[],
               current_revision uuid, applied_revision uuid, submitted_at timestamptz, status_changed_at timestamptz,
               status_reason text, accepted_at timestamptz, due_at timestamptz, online_at timestamptz, online_url text,
               row_version integer, messages jsonb)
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
         prive.echeance_mise_en_ligne(p.accepted_at), p.online_at, p.online_url, p.row_version, prive.dialogue_de(p.id)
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

-- Une décision de NTanova : `preciser` (question lue par l'école), `refuser` (phrase lue par l'école) ou `accepter`.
-- `p_row_version` : la version lue ; une proposition changée entre-temps (réponse, retrait, rattachement) demande de relire.
-- La même décision, le même texte et la même version de départ se rejouent sans rien écrire.
create function public.decide_page_proposal(p_id uuid, p_row_version integer, p_decision text, p_message text)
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

-- Le constat : ce que sert l'URL publique d'un site, lu par l'administration après la mise en ligne. `p_revision_seen`
-- nul : la page servie ne porte aucune révision (ancienne construction). Rend chaque proposition acceptée
-- de ce site et ce qu'elle devient (`en_ligne`, `remplacee`, ou `acceptee` : toujours en attente).
create function public.record_public_revision(p_campus uuid, p_rubric text, p_url text, p_revision_seen uuid)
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
      update prive.page_proposals x set status = 'en_ligne', status_reason = null, online_at = now(), online_url = p_url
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

  insert into prive.constats_publication (actor, campus_id, rubric, url, revision_seen, campus_revision, result)
  values (v_admin, p_campus, p_rubric, p_url, p_revision_seen, c.shifts_revision, v_resultat);
end;
$$;

-- 7. Les droits d'exécution --------------------------------------------------------------------------------------------------

revoke all on function
  prive.revision_des_horaires(), prive.enregistrer_revision_horaires(), prive.echeance_mise_en_ligne(timestamptz), prive.dialogue_de(uuid),
  public.my_page_proposals(uuid), public.answer_page_proposal(uuid, integer, uuid, text),
  public.admin_page_proposals(text), public.decide_page_proposal(uuid, integer, text, text),
  public.record_public_revision(uuid, text, text, uuid)
from public, anon, authenticated, service_role;
grant execute on function
  public.my_page_proposals(uuid), public.answer_page_proposal(uuid, integer, uuid, text),
  public.admin_page_proposals(text), public.decide_page_proposal(uuid, integer, text, text),
  public.record_public_revision(uuid, text, text, uuid)
to authenticated;

comment on function public.answer_page_proposal(uuid, integer, uuid, text) is
  'L''école répond à la précision demandée par NTanova ; la proposition repasse envoyée, son contenu intact.';
comment on function public.decide_page_proposal(uuid, integer, text, text) is
  'Administration : demander une précision, refuser ou accepter une proposition de page (accepter n''écrit que la rubrique).';
comment on function public.record_public_revision(uuid, text, text, uuid) is
  'Administration : constater la révision servie à l''URL publique d''un site ; met en ligne ou dit remplacées les propositions acceptées.';
