-- Retour arrière de `20261202200000_lot_2_relecture_publication.sql` (lot 2 SaaS, ticket 258). Hors du dossier des
-- migrations : à la main, sur ordre, après une sauvegarde, puis
--   pnpm exec supabase migration repair --status reverted 20261202200000 --linked
--
-- Il emporte le dialogue des propositions, les constats de publication et la révision des horaires. Les propositions
-- elles-mêmes restent (elles appartiennent à `20261202100000`). Le script REFUSE si une acceptation, une proposition
-- remplacée, un message ou un constat existe, sauf si on le dit après
-- avoir gardé la trace hors de la base :
--   select * from prive.page_proposal_messages order by at, id;
--   select * from prive.constats_publication order by at, id;
--   select * from prive.revisions_horaires order by ordre;
--   select id, status, accepted_at, applied_revision, online_at, online_url from prive.page_proposals;
-- puis, dans la même exécution que ce script, juste avant lui :
--   set ntanova.retour_relecture_avec_historique = 'oui';
-- Les propositions « remplacées » repassent alors « à revérifier » (motif « retour arrière »).
--
-- Le domaine `statut_proposition` garde la valeur « remplacée » (le journal des propositions, immuable, la cite).
--
-- Le retour garde les horaires encore publiables, avec leur provenance. Si la révision du catalogue est en
-- vérification, il remet sur le site la dernière révision publiable avant de retirer la protection de la projection.
-- Le code doit aussi revenir à la version d'avant cette migration, qui ne lit ni le marqueur ni les fonctions retirées.

begin;

do $$
begin
  if to_regclass('prive.page_proposal_messages') is null or to_regclass('prive.constats_publication') is null then
    raise exception 'La relecture est introuvable : retour refusé. Vérifier l''état de la base avant tout retour.';
  end if;
  if (exists (select 1 from prive.page_proposal_messages) or exists (select 1 from prive.constats_publication)
      or exists (select 1 from prive.page_proposals where accepted_at is not null)
      or exists (select 1 from prive.page_proposals where status = 'remplacee'))
     and coalesce(current_setting('ntanova.retour_relecture_avec_historique', true), '') <> 'oui' then
    raise exception 'Un historique de relecture ou de publication existe : le garder hors de la base, puis le dire (en-tête du script).';
  end if;
end;
$$;

update public.campuses c
set shifts = h.shifts, shifts_source = h.source, shifts_declared_on = h.declared_on
from prive.horaires_a_publier h
where h.campus_id = c.id and h.revision is distinct from c.shifts_revision;

drop function public.record_public_revision(uuid, text, text, uuid);
drop function public.decide_page_proposal(uuid, integer, text, text);
drop function public.admin_page_proposals(text);
drop function public.answer_page_proposal(uuid, integer, uuid, text);
drop function public.my_page_proposals(uuid);
drop function prive.dialogue_de(uuid);
drop function prive.echeance_mise_en_ligne(timestamptz);

-- `my_page_proposals` d'avant (`20261202100000`), mot pour mot.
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
revoke all on function public.my_page_proposals(uuid) from public, anon, authenticated, service_role;
grant execute on function public.my_page_proposals(uuid) to authenticated;
comment on function public.my_page_proposals(uuid) is
  'Les propositions d''un site, pour qui peut y proposer à cet instant.';

drop table prive.page_proposal_messages, prive.constats_publication;
alter table prive.reglages_vitrine drop column origine_publique;

-- Les « remplacées » (gardées hors de la base, voir l'en-tête) repassent par une vérification ; le déclencheur d'avant
-- ne connaît pas cet état : l'écriture passe sous la garde de maintenance de l'historique.
do $$
begin
  if exists (select 1 from prive.page_proposals where status = 'remplacee') then
    alter table prive.page_proposals disable trigger proposition_avant_ecriture;
    update prive.page_proposals set status = 'a_reverifier', status_reason = 'retour arrière', row_version = row_version + 1,
      status_changed_at = now()
    where status = 'remplacee';
    alter table prive.page_proposals enable trigger proposition_avant_ecriture;
  end if;
end;
$$;

-- `prive.proposition_avant_ecriture` d'avant (`20261202100000`), mot pour mot.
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

-- Le domaine des états GARDE « remplacée » : le journal, qui ne se réécrit pas, peut contenir ce passage. Le déclencheur
-- d'avant n'y mène plus aucune proposition.

-- La projection d'avant (`20261201100000`), sans la révision : `create or replace` ne retire pas une colonne.
drop view public.public_campuses;
create view public.public_campuses with (security_barrier = true) as
select
  c.id, c.institution_id, i.name as institution_name, c.label, i.kind, c.slug, c.division_id,
  d.path::text as division_path,
  (select array_agg(a.slug::text order by a.level)
     from public.geo_divisions a where d.path operator(extensions.<@) a.path) as division_slugs,
  (select array_agg(a.name order by a.level)
     from public.geo_divisions a where d.path operator(extensions.<@) a.path) as division_names,
  c.neighbourhood, c.landmark,
  extensions.st_y(c.position) as latitude,
  extensions.st_x(c.position) as longitude,
  c.verification_state, c.verified_on, c.curriculum_note, c.surveyed_at, c.located_at, c.origin, c.updated_at,
  c.public_phone, c.public_phone_agreed_on, c.school_declared_on, c.public_number,
  i.acronym as institution_acronym, i.founded_year, i.website_url,
  c.shifts::text[] as shifts,
  c.teaching_languages::text[] as teaching_languages,
  c.profile_declared_on, c.profile_source,
  sp.public_number as same_place_number,
  case when sp.id is not null then coalesce(spi.name || ' — ' || sp.label, spi.name) end as same_place_name,
  case when c.public_phone is null then c.sign_phone end as signboard_phone,
  (c.public_phone is not null and c.public_phone = c.sign_phone) as public_phone_on_signboard
from public.campuses c
join public.institutions i on i.id = c.institution_id
join public.geo_divisions d on d.id = c.division_id
left join public.campuses sp
  on sp.id = c.same_place_as_campus_id and sp.publication = 'publiee' and sp.trashed_at is null
left join public.institutions spi on spi.id = sp.institution_id
where c.publication = 'publiee';
revoke all on table public.public_campuses from public, anon, authenticated, service_role;
grant select on table public.public_campuses to anon, authenticated;

drop view prive.horaires_a_publier;
drop trigger campuses_enregistrer_revision_horaires on public.campuses;
drop function prive.enregistrer_revision_horaires();
drop table prive.revisions_horaires;

alter table prive.page_proposals
  drop column accepted_at,
  drop column accepted_by,
  drop column applied_revision,
  drop column online_at,
  drop column online_url;

drop trigger campuses_revision_des_horaires on public.campuses;
drop function prive.revision_des_horaires();
alter table public.campuses drop column shifts_revision;

commit;
