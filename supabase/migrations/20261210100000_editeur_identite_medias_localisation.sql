-- Lot 1 éditeur complet « Mon école → Ma page » :
--   - identité de l'établissement (`identite_etablissement` : nom, sigle, type, année, site web, Facebook opt-in),
--   - identité du site (`identite_site` : nom du campus/annexe),
--   - logo commun (`logo`),
--   - couverture et galerie du site (`medias_site`, jusqu'à 12 photos, texte alternatif, ordre, retrait),
--   - adresse, repère et point candidat sur la carte (`localisation`, carte / coordonnées / GPS facultatif / texte seul),
--   - envoi groupé transactionnel (`batch_id`, `submit_page_proposal_batch`) avec décisions indépendantes par rubrique,
--   - retrait urgent prioritaire (`is_urgent`, `urgent_reason`, `submit_page_proposal_urgent`) pour téléphone ou photo,
--   - moteur unifié de révisions (`prive.revisions_vitrine`) exposé en fin de `public_campuses` (`vitrine_revisions`),
--   - stockage privé sous `propositions/<campus_id>/…` pour les fichiers envoyés par les écoles jusqu'à contrôle NTanova.
--
-- Préserve intégralement les quatre circuits existants (`horaires`, `equipements`, `mot`, `contact`), leurs tables de
-- révisions, leurs colonnes de `public_campuses` et toutes les signatures de fonctions existantes.
-- Retour arrière : `supabase/retours/20261210100000_editeur_identite_medias_localisation.retour.sql`.

-- 1. Colonnes additives et stockage ------------------------------------------------------------------------------------------

alter table public.institutions
  add column facebook_public boolean not null default false;
comment on column public.institutions.facebook_public is
  'Choix explicite de rendre `facebook_url` visible sur la fiche publique (faux par défaut : les valeurs administratives anciennes ne sont jamais publiées en masse).';

alter table public.campus_media
  add column alt_text text check (alt_text is null or char_length(btrim(alt_text)) between 1 and 160);
comment on column public.campus_media.alt_text is
  'Texte alternatif facultatif pour la lecture à voix haute quand l''image apporte une information (160 caractères au plus).';

-- `campus_media` accepte aussi les fichiers proposés par l'école (`propositions/<site>/…`) une fois acceptés et contrôlés.
create or replace function public.campus_media_avant_ecriture() returns trigger
language plpgsql set search_path = '' as $$
declare
  p public.field_submission_photos;
  v_campus uuid;
  v_status text;
begin
  if new.source_photo_id is not null then
    select x.* into p from public.field_submission_photos x where x.id = new.source_photo_id;
    select s.campus_id, s.status into v_campus, v_status from public.field_submissions s where s.id = p.submission_id;
    if not public.photo_role_is_public(p.role) then
      raise exception 'Une photo de travail (prospectus, programmes, affiche) ne devient jamais une image de l''école.' using errcode = '22023';
    end if;
    if v_status <> 'accepte' or v_campus is distinct from new.campus_id then
      raise exception 'La photo doit venir d''un relevé accepté de ce site.' using errcode = '22023';
    end if;
    if new.storage_path <> p.storage_path then
      raise exception 'Une image de relevé garde le chemin de sa photo.' using errcode = '22023';
    end if;
  elsif new.storage_path !~ '^(ecoles|propositions)/'
        or (new.thumb_path is not null and new.thumb_path !~ '^(ecoles|propositions)/') then
    raise exception 'Un fichier ajouté se range sous ecoles/ ou propositions/.' using errcode = '22023';
  end if;
  if new.kind = 'gallery' and (tg_op = 'INSERT' or old.kind <> 'gallery')
     and coalesce(current_setting('ntanova.echange_de_couverture', true), '') <> 'oui'
     and (select count(*) from public.campus_media m where m.campus_id = new.campus_id and m.kind = 'gallery' and m.id <> new.id) >= 12 then
    raise exception 'Douze images au plus dans la galerie d''un site.' using errcode = '22023';
  end if;
  return new;
end;
$$;

-- Stockage privé pour les images déposées par une école mandatée (`propositions/<campus_id>/…`).
-- Aucune lecture anonyme tant que l'image n'est pas contrôlée et publiée dans `public_campus_media`.
do $$ begin
  if to_regclass('storage.objects') is not null then
    if not exists (
      select 1 from pg_policies
      where schemaname = 'storage' and tablename = 'objects' and policyname = 'L''école dépose ses images proposées'
    ) then
      create policy "L'école dépose ses images proposées"
      on storage.objects for insert to authenticated
      with check (
        bucket_id = 'releves'
        and (storage.foldername(name))[1] = 'propositions'
        and (storage.foldername(name))[2] ~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'
        and public.school_membership_allows(((storage.foldername(name))[2])::uuid, 'proposer_site')
      );
    end if;
    if not exists (
      select 1 from pg_policies
      where schemaname = 'storage' and tablename = 'objects' and policyname = 'L''école lit ses images proposées'
    ) then
      create policy "L'école lit ses images proposées"
      on storage.objects for select to authenticated
      using (
        bucket_id = 'releves'
        and (storage.foldername(name))[1] = 'propositions'
        and (storage.foldername(name))[2] ~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'
        and (
          (select public.est_admin())
          or public.school_membership_allows(((storage.foldername(name))[2])::uuid, 'proposer_site')
        )
      );
    end if;
    if not exists (
      select 1 from pg_policies
      where schemaname = 'storage' and tablename = 'objects' and policyname = 'L''école nettoie ses brouillons non envoyés'
    ) then
      create policy "L'école nettoie ses brouillons non envoyés"
      on storage.objects for delete to authenticated
      using (
        bucket_id = 'releves'
        and (storage.foldername(name))[1] = 'propositions'
        and (storage.foldername(name))[2] ~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'
        and public.school_membership_allows(((storage.foldername(name))[2])::uuid, 'proposer_site')
        and not exists (select 1 from public.campus_media m where m.storage_path = name or m.thumb_path = name)
      );
    end if;
  end if;
end $$;

-- 2. Domaine des rubriques, lot groupé et urgence ----------------------------------------------------------------------------

alter domain public.rubrique_vitrine drop constraint rubrique_vitrine_check;
alter domain public.rubrique_vitrine add constraint rubrique_vitrine_check check (value in (
  'horaires', 'equipements', 'mot', 'contact',
  'identite_etablissement', 'identite_site', 'logo', 'medias_site', 'localisation'
));

create or replace function prive.rubrique_commune(p_rubric text) returns boolean
language sql immutable set search_path = '' as $$
  select p_rubric in ('mot', 'identite_etablissement', 'logo');
$$;

alter table prive.page_proposals
  add column batch_id uuid,
  add column is_urgent boolean not null default false,
  add column urgent_reason text check (urgent_reason is null or char_length(btrim(urgent_reason)) between 3 and 500),
  add constraint page_proposals_urgent_motif check (not is_urgent or urgent_reason is not null);
comment on column prive.page_proposals.batch_id is
  'Identifiant d''un envoi groupé multi-rubriques (nul pour un envoi isolé). Chaque ligne garde sa propre décision et son suivi.';
comment on column prive.page_proposals.is_urgent is
  'Retrait urgent (numéro erroné ou image à retirer en priorité) : remonte en tête de file dans Corrections.';
comment on column prive.page_proposals.urgent_reason is
  'Précision de l''école expliquant le retrait urgent (3 à 500 caractères).';

-- Une proposition ordinaire ouverte par (campus, rubrique) ; un retrait urgent n'est jamais bloqué par une proposition ordinaire.
drop index prive.page_proposals_une_ouverte;
create unique index page_proposals_une_ouverte on prive.page_proposals (campus_id, rubric, is_urgent)
  where status in ('envoyee', 'precision_demandee');

create unique index page_proposals_commun_ouvert on prive.page_proposals (institution_id, rubric)
  where rubric in ('identite_etablissement', 'logo') and status in ('envoyee', 'precision_demandee');

create index page_proposals_par_lot on prive.page_proposals (batch_id) where batch_id is not null;
create index page_proposals_urgentes on prive.page_proposals (is_urgent desc, submitted_at)
  where status in ('envoyee', 'precision_demandee', 'acceptee', 'a_reverifier');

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
    new.online_built_at := null;
    return new;
  end if;
  if (new.id, new.institution_id, new.institution_name, new.campus_id, new.campus_name, new.rubric, new.author_id,
      new.membership_id, new.base, new.proposed, new.submitted_at, new.batch_id, new.is_urgent, new.urgent_reason)
     is distinct from
     (old.id, old.institution_id, old.institution_name, old.campus_id, old.campus_name, old.rubric, old.author_id,
      old.membership_id, old.base, old.proposed, old.submitted_at, old.batch_id, old.is_urgent, old.urgent_reason) then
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
  -- L'acceptation porte sa révision ; la mise en ligne, son constat (et le moment de construction lu). Rien d'autre ne les écrit.
  if new.status = 'acceptee' then
    if new.applied_revision is null or new.accepted_at is null then
      raise exception 'Une acceptation dit la révision écrite.' using errcode = '22023';
    end if;
    if new.online_built_at is distinct from old.online_built_at then
      raise exception 'L''acceptation et la mise en ligne ne s''écrivent qu''avec leur état.' using errcode = '42501';
    end if;
  elsif new.status = 'en_ligne' then
    if new.online_at is null or new.online_url is null or new.applied_revision is distinct from old.applied_revision then
      raise exception 'Une mise en ligne se constate sur la révision acceptée.' using errcode = '22023';
    end if;
  elsif (new.applied_revision, new.accepted_at, new.online_at, new.online_built_at)
        is distinct from (old.applied_revision, old.accepted_at, old.online_at, old.online_built_at)
        and not (old.status = 'acceptee' and new.status in ('remplacee', 'a_reverifier')
                 and new.online_built_at is not distinct from old.online_built_at) then
    raise exception 'L''acceptation et la mise en ligne ne s''écrivent qu''avec leur état.' using errcode = '42501';
  end if;
  new.status_changed_at := now();
  new.row_version := old.row_version + 1;
  return new;
end;
$$;

-- Les rubriques communes suivent l'établissement ; les rubriques de site suivent le site.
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
  update prive.page_proposals p set status = 'a_reverifier', status_reason = p_motif
  where p.status in ('envoyee', 'precision_demandee', 'acceptee')
    and case when p_campus is not null then p.campus_id = p_campus and not prive.rubrique_commune(p.rubric)
             else p.institution_id = p_institution end;
end;
$$;

-- 3. File de nettoyage stockage (médias retirés / remplacés) -----------------------------------------------------------------

create table prive.media_cleanup_queue (
  id bigint generated always as identity primary key,
  storage_path text not null,
  campus_id uuid,
  institution_id uuid,
  proposal_id uuid,
  queued_at timestamptz not null default now(),
  deleted_at timestamptz
);
comment on table prive.media_cleanup_queue is
  'Chemins de stockage retirés ou remplacés à effacer du seau `releves` après acceptation ou retrait d''une proposition.';
create index media_cleanup_queue_en_attente on prive.media_cleanup_queue (queued_at) where deleted_at is null;
alter table prive.media_cleanup_queue enable row level security;
revoke all on table prive.media_cleanup_queue from public, anon, authenticated, service_role;
revoke all on sequence prive.media_cleanup_queue_id_seq from public, anon, authenticated, service_role;

-- 4. Moteur unifié de révisions (`prive.revisions_vitrine`) ------------------------------------------------------------------

create table prive.revisions_vitrine (
  revision uuid primary key,
  rubric public.rubrique_vitrine not null,
  institution_id uuid not null references public.institutions(id) on delete cascade,
  campus_id uuid references public.campuses(id) on delete cascade,
  ordre bigint generated always as identity,
  snapshot jsonb not null,
  proposal_id uuid,
  check (
    (rubric in ('identite_etablissement', 'logo') and campus_id is null)
    or (rubric not in ('identite_etablissement', 'logo') and campus_id is not null)
  )
);
comment on table prive.revisions_vitrine is
  'Révisions unifiées des rubriques de l''éditeur complet : une par transaction et par portée (établissement ou site).';
create index revisions_vitrine_etab on prive.revisions_vitrine (institution_id, rubric, ordre desc) where campus_id is null;
create index revisions_vitrine_site on prive.revisions_vitrine (campus_id, rubric, ordre desc) where campus_id is not null;
create index revisions_vitrine_prop on prive.revisions_vitrine (proposal_id) where proposal_id is not null;
alter table prive.revisions_vitrine enable row level security;
revoke all on table prive.revisions_vitrine from public, anon, authenticated, service_role;
revoke all on sequence prive.revisions_vitrine_ordre_seq from public, anon, authenticated, service_role;

create or replace function prive.revision_vitrine_de(
  p_rubric public.rubrique_vitrine, p_institution uuid, p_campus uuid
) returns uuid
language sql stable set search_path = '' as $$
  select r.revision
  from prive.revisions_vitrine r
  where r.rubric = p_rubric
    and r.institution_id = p_institution
    and (case when prive.rubrique_commune(p_rubric) then r.campus_id is null else r.campus_id = p_campus end)
  order by r.ordre desc
  limit 1;
$$;

create or replace function prive.tirer_revision_vitrine(
  p_rubric public.rubrique_vitrine, p_institution uuid, p_campus uuid, p_snapshot jsonb
) returns uuid
language plpgsql security definer set search_path = '' as $$
declare
  v_commun boolean := prive.rubrique_commune(p_rubric);
  v_cle text := case when v_commun then replace(p_institution::text, '-', '') else replace(p_campus::text, '-', '') end;
  v_garde text := 'ntanova.rev_' || p_rubric || '_' || v_cle;
  v_derniere prive.revisions_vitrine;
  v_revision uuid;
begin
  if p_institution is null or (not v_commun and p_campus is null) then
    return null;
  end if;
  if not exists (select 1 from public.institutions i where i.id = p_institution) then
    return null;
  end if;
  if not v_commun and not exists (select 1 from public.campuses c where c.id = p_campus) then
    return null;
  end if;
  select r.* into v_derniere
  from prive.revisions_vitrine r
  where r.rubric = p_rubric and r.institution_id = p_institution
    and (case when v_commun then r.campus_id is null else r.campus_id = p_campus end)
  order by r.ordre desc limit 1 for update;

  if found and v_derniere.revision::text = coalesce(current_setting(v_garde, true), '') then
    update prive.revisions_vitrine r set snapshot = p_snapshot where r.revision = v_derniere.revision;
    return v_derniere.revision;
  elsif found and v_derniere.snapshot = p_snapshot and v_derniere.proposal_id is null then
    return v_derniere.revision;
  else
    v_revision := gen_random_uuid();
    insert into prive.revisions_vitrine (revision, rubric, institution_id, campus_id, snapshot)
    values (v_revision, p_rubric, p_institution, case when v_commun then null else p_campus end, p_snapshot);
    perform set_config(v_garde, v_revision::text, true);
    return v_revision;
  end if;
end;
$$;

-- 5. Instantanés (`base`) des nouvelles rubriques ----------------------------------------------------------------------------

create function prive.identite_etablissement_de(p_institution uuid) returns jsonb
language sql stable set search_path = '' as $$
  select jsonb_build_object(
    'name', i.name,
    'acronym', i.acronym,
    'kind', i.kind::text,
    'founded_year', i.founded_year,
    'website_url', i.website_url,
    'facebook_url', i.facebook_url,
    'facebook_public', i.facebook_public
  )
  from public.institutions i
  where i.id = p_institution;
$$;

create function prive.identite_site_de(c public.campuses) returns jsonb
language sql immutable set search_path = '' as $$
  select jsonb_build_object('label', nullif(btrim(c.label), ''));
$$;

create function prive.logo_de_l_etablissement(p_institution uuid) returns jsonb
language sql stable set search_path = '' as $$
  select coalesce(
    (select jsonb_build_object(
      'media_id', m.id,
      'storage_path', m.storage_path,
      'thumb_path', m.thumb_path,
      'alt_text', m.alt_text,
      'is_public', m.is_public
    )
    from public.campus_media m
    where m.institution_id = p_institution and m.kind = 'logo'
    limit 1),
    jsonb_build_object('media_id', null, 'storage_path', null, 'thumb_path', null, 'alt_text', null, 'is_public', false)
  );
$$;

create function prive.medias_du_site(p_campus uuid) returns jsonb
language sql stable set search_path = '' as $$
  select jsonb_build_object(
    'cover',
    (select jsonb_build_object(
      'media_id', m.id,
      'storage_path', m.storage_path,
      'thumb_path', m.thumb_path,
      'subject', m.subject::text,
      'caption', m.caption,
      'alt_text', m.alt_text,
      'source', m.source::text,
      'is_public', m.is_public
    )
    from public.campus_media m
    where m.campus_id = p_campus and m.kind = 'cover'
    limit 1),
    'gallery',
    coalesce((
      select jsonb_agg(jsonb_build_object(
        'media_id', m.id,
        'storage_path', m.storage_path,
        'thumb_path', m.thumb_path,
        'subject', m.subject::text,
        'caption', m.caption,
        'alt_text', m.alt_text,
        'sort_order', m.sort_order,
        'source', m.source::text,
        'is_public', m.is_public
      ) order by m.sort_order, m.created_at, m.id)
      from public.campus_media m
      where m.campus_id = p_campus and m.kind = 'gallery'
    ), '[]'::jsonb)
  );
$$;

create function prive.localisation_du_site(c public.campuses) returns jsonb
language sql stable set search_path = '' as $$
  select jsonb_build_object(
    'division_id', c.division_id,
    'division_name', (select d.name from public.geo_divisions d where d.id = c.division_id),
    'neighbourhood', nullif(btrim(c.neighbourhood), ''),
    'landmark', nullif(btrim(c.landmark), ''),
    'latitude', case when c.position is not null then round(extensions.st_y(c.position)::numeric, 6)::double precision end,
    'longitude', case when c.position is not null then round(extensions.st_x(c.position)::numeric, 6)::double precision end,
    'position_source', c.position_source
  );
$$;

create or replace function prive.base_de_rubrique(c public.campuses, p_rubric text) returns jsonb
language sql stable set search_path = '' as $$
  select case p_rubric
    when 'horaires' then jsonb_build_object(
      'shifts', to_jsonb(coalesce((select array_agg(s order by s) from unnest(c.shifts::text[]) s), '{}'::text[])),
      'source', c.shifts_source, 'declared_on', c.shifts_declared_on)
    when 'equipements' then jsonb_build_object('facts', prive.equipements_du_site(c.id, false))
    when 'mot' then prive.mot_de_l_etablissement(c.institution_id)
    when 'contact' then prive.contact_du_site(c)
    when 'identite_etablissement' then prive.identite_etablissement_de(c.institution_id)
    when 'identite_site' then prive.identite_site_de(c)
    when 'logo' then prive.logo_de_l_etablissement(c.institution_id)
    when 'medias_site' then prive.medias_du_site(c.id)
    when 'localisation' then prive.localisation_du_site(c)
  end;
$$;

-- Déclencheurs de révision automatique pour garder les révisions à jour même sur écriture directe admin.
create function prive.institution_identite_modifiee() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  perform prive.tirer_revision_vitrine('identite_etablissement', new.id, null, prive.identite_etablissement_de(new.id));
  return null;
end;
$$;
create trigger institutions_identite_revision
  after insert or update of name, acronym, kind, founded_year, website_url, facebook_url, facebook_public on public.institutions
  for each row execute function prive.institution_identite_modifiee();

create function prive.campus_identite_ou_lieu_modifie() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  if tg_op = 'INSERT' or new.label is distinct from old.label then
    perform prive.tirer_revision_vitrine('identite_site', new.institution_id, new.id, prive.identite_site_de(new));
  end if;
  if tg_op = 'INSERT'
     or new.division_id is distinct from old.division_id
     or new.neighbourhood is distinct from old.neighbourhood
     or new.landmark is distinct from old.landmark
     or extensions.st_asewkt(new.position) is distinct from extensions.st_asewkt(old.position)
     or new.position_source is distinct from old.position_source then
    perform prive.tirer_revision_vitrine('localisation', new.institution_id, new.id, prive.localisation_du_site(new));
  end if;
  return null;
end;
$$;
create trigger campuses_identite_lieu_revision
  after insert or update of label, division_id, neighbourhood, landmark, position, position_source on public.campuses
  for each row execute function prive.campus_identite_ou_lieu_modifie();

create function prive.campus_media_modifie() returns trigger
language plpgsql security definer set search_path = '' as $$
declare
  v_kind public.media_kind := coalesce(new.kind, old.kind);
  v_inst uuid := coalesce(new.institution_id, old.institution_id);
  v_camp uuid := coalesce(new.campus_id, old.campus_id);
begin
  if v_kind = 'logo' and v_inst is not null then
    perform prive.tirer_revision_vitrine('logo', v_inst, null, prive.logo_de_l_etablissement(v_inst));
  elsif v_kind in ('cover', 'gallery') and v_camp is not null then
    select c.institution_id into v_inst from public.campuses c where c.id = v_camp;
    if v_inst is not null then
      perform prive.tirer_revision_vitrine('medias_site', v_inst, v_camp, prive.medias_du_site(v_camp));
    end if;
  end if;
  return null;
end;
$$;
create trigger campus_media_revision
  after insert or update or delete on public.campus_media
  for each row execute function prive.campus_media_modifie();

-- Point de départ des révisions pour les données déjà présentes.
insert into prive.revisions_vitrine (revision, rubric, institution_id, campus_id, snapshot)
select gen_random_uuid(), 'identite_etablissement', i.id, null, prive.identite_etablissement_de(i.id)
from public.institutions i order by i.id;

insert into prive.revisions_vitrine (revision, rubric, institution_id, campus_id, snapshot)
select gen_random_uuid(), 'logo', i.id, null, prive.logo_de_l_etablissement(i.id)
from public.institutions i order by i.id;

insert into prive.revisions_vitrine (revision, rubric, institution_id, campus_id, snapshot)
select gen_random_uuid(), 'identite_site', c.institution_id, c.id, prive.identite_site_de(c)
from public.campuses c order by c.id;

insert into prive.revisions_vitrine (revision, rubric, institution_id, campus_id, snapshot)
select gen_random_uuid(), 'medias_site', c.institution_id, c.id, prive.medias_du_site(c.id)
from public.campuses c order by c.id;

insert into prive.revisions_vitrine (revision, rubric, institution_id, campus_id, snapshot)
select gen_random_uuid(), 'localisation', c.institution_id, c.id, prive.localisation_du_site(c)
from public.campuses c order by c.id;

-- Vue des dernières révisions publiables (par campus, incluant les révisions communes de l'établissement).
create or replace view prive.vitrine_revisions_a_publier as
select
  c.id as campus_id,
  coalesce((
    select jsonb_object_agg(x.rubric, x.revision)
    from (
      select distinct on (r.rubric) r.rubric::text as rubric, r.revision
      from prive.revisions_vitrine r
      where (
        (r.campus_id is null and r.institution_id = c.institution_id)
        or r.campus_id = c.id
      )
      and (
        r.proposal_id is null
        or exists (
          select 1 from prive.page_proposals p
          where p.applied_revision = r.revision
            and (p.status = 'en_ligne' or (p.status = 'acceptee' and p.institution_id = c.institution_id))
        )
      )
      order by r.rubric, r.ordre desc
    ) x
  ), '{}'::jsonb) as revisions
from public.campuses c;
revoke all on table prive.vitrine_revisions_a_publier from public, anon, authenticated, service_role;

-- 6. Vues publiques (colonnes ajoutées strictement en fin de vue) -------------------------------------------------------------

create or replace view public.public_campus_media with (security_barrier = true) as
select m.id, m.campus_id, m.institution_id, m.kind::text as kind, m.subject::text as subject,
       m.storage_path, m.thumb_path, m.width, m.height, m.caption, m.sort_order, m.taken_at,
       m.alt_text, m.source::text as source
from public.campus_media m
where m.is_public
  and (
    (m.campus_id is not null and exists (
       select 1 from public.campuses c where c.id = m.campus_id and c.publication = 'publiee' and c.trashed_at is null))
    or (m.institution_id is not null and exists (
       select 1 from public.campuses c where c.institution_id = m.institution_id and c.publication = 'publiee' and c.trashed_at is null))
  );
revoke all on table public.public_campus_media from public, anon, authenticated, service_role;
grant select on table public.public_campus_media to anon, authenticated;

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
  coalesce(vr.revisions, '{}'::jsonb) as vitrine_revisions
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

-- 7. Normalisation et contrôle des changements -------------------------------------------------------------------------------

create function prive.valider_chemin_proposition(p_path text, p_obligatoire boolean) returns text
language plpgsql immutable set search_path = '' as $$
declare
  v text := nullif(btrim(coalesce(p_path, '')), '');
begin
  if v is null then
    if p_obligatoire then
      raise exception 'Le fichier image est requis.' using errcode = '22023';
    end if;
    return null;
  end if;
  if v !~ '^propositions/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/[a-z0-9][a-z0-9_./-]{0,140}$'
     or v ~ '(\.\.|//|supabase|https?)' then
    raise exception 'Chemin de fichier image refusé.' using errcode = '22023';
  end if;
  return v;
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
  v_tel_obj jsonb;
  v_tel text;
  v_consent boolean;
  v_phone_change jsonb := null;
  v_dates jsonb := '[]'::jsonb;
  v_annee text;
  v_limite_txt text;
  v_limite date;
  -- Lot 1 éditeur complet
  v_sigle text;
  v_kind text;
  v_fondee integer;
  v_web text;
  v_fb text;
  v_fb_pub boolean;
  v_label text;
  v_action text;
  v_path text;
  v_thumb text;
  v_mime text;
  v_w integer;
  v_h integer;
  v_alt text;
  v_cap text;
  v_sujet text;
  v_cover jsonb := null;
  v_gal jsonb := null;
  v_gal_arr jsonb := '[]'::jsonb;
  v_item jsonb;
  v_ord integer;
  v_urg_id text;
  v_mode text;
  v_div text;
  v_quartier text;
  v_repere text;
  v_indications text;
  v_lat double precision;
  v_lon double precision;
  v_gps boolean;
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

  if p_rubric = 'contact' then
    if p_proposed is null or jsonb_typeof(p_proposed) <> 'object'
       or not (p_proposed ? 'phone_change') or not (p_proposed ? 'deadline_changes')
       or exists (select 1 from jsonb_object_keys(p_proposed) k where k not in ('phone_change', 'deadline_changes'))
       or jsonb_typeof(p_proposed -> 'phone_change') not in ('object', 'null')
       or jsonb_typeof(p_proposed -> 'deadline_changes') <> 'array' then
      raise exception 'La proposition de contact et inscriptions est mal formée.' using errcode = '22023';
    end if;
    if jsonb_typeof(p_proposed -> 'phone_change') = 'object' then
      v_tel_obj := p_proposed -> 'phone_change';
      if not (v_tel_obj ? 'phone') or not (v_tel_obj ? 'consent')
         or exists (select 1 from jsonb_object_keys(v_tel_obj) k where k not in ('phone', 'consent'))
         or jsonb_typeof(v_tel_obj -> 'phone') not in ('string', 'null')
         or jsonb_typeof(v_tel_obj -> 'consent') <> 'boolean' then
        raise exception 'Le changement de numéro public est mal formé.' using errcode = '22023';
      end if;
      v_consent := (v_tel_obj ->> 'consent')::boolean;
      if jsonb_typeof(v_tel_obj -> 'phone') = 'null' then
        if v_consent then
          raise exception 'Le retrait du numéro ne demande pas d''accord de publication.' using errcode = '22023';
        end if;
        v_phone_change := jsonb_build_object('phone', null, 'consent', false);
      else
        v_tel := btrim(v_tel_obj ->> 'phone');
        begin
          perform v_tel::public.telephone;
        exception when check_violation then
          raise exception 'Vérifiez le numéro public proposé.' using errcode = '22023';
        end;
        if v_tel like '242%' and char_length(v_tel) <> 12 then
          raise exception 'Un numéro congolais compte 9 chiffres après l''indicatif 242.' using errcode = '22023';
        end if;
        if not v_consent then
          raise exception 'Confirmez que vous pouvez publier ce numéro au nom de l''école.' using errcode = '22023';
        end if;
        v_phone_change := jsonb_build_object('phone', v_tel, 'consent', true);
      end if;
    end if;
    if jsonb_array_length(p_proposed -> 'deadline_changes') > 10 then
      raise exception 'Trop de dates limites d''inscription à la fois (10 au plus).' using errcode = '22023';
    end if;
    for v_ch in select e from jsonb_array_elements(p_proposed -> 'deadline_changes') e loop
      if jsonb_typeof(v_ch) <> 'object'
         or not (v_ch ? 'school_year') or not (v_ch ? 'deadline')
         or exists (select 1 from jsonb_object_keys(v_ch) k where k not in ('school_year', 'deadline'))
         or jsonb_typeof(v_ch -> 'school_year') <> 'string'
         or jsonb_typeof(v_ch -> 'deadline') not in ('string', 'null') then
        raise exception 'Une date limite d''inscription proposée est mal formée.' using errcode = '22023';
      end if;
      v_annee := nullif(btrim(v_ch ->> 'school_year'), '');
      if v_annee is null or char_length(v_annee) > 30 then
        raise exception 'Indiquez l''année scolaire (30 caractères au plus).' using errcode = '22023';
      end if;
      if jsonb_typeof(v_ch -> 'deadline') = 'null' then
        v_limite_txt := null;
      else
        v_limite_txt := btrim(v_ch ->> 'deadline');
        if v_limite_txt !~ '^\d{4}-\d{2}-\d{2}$' then
          raise exception 'Indiquez une date limite valide (AAAA-MM-JJ).' using errcode = '22023';
        end if;
        begin
          v_limite := v_limite_txt::date;
        exception when others then
          raise exception 'Indiquez une date limite valide.' using errcode = '22023';
        end;
        if v_limite::text <> v_limite_txt then
          raise exception 'Indiquez une date limite valide.' using errcode = '22023';
        end if;
      end if;
      v_dates := v_dates || jsonb_build_object('school_year', v_annee, 'deadline', v_limite_txt);
    end loop;
    if jsonb_array_length(v_dates) <> (select count(distinct e ->> 'school_year') from jsonb_array_elements(v_dates) e) then
      raise exception 'Une même année scolaire est proposée deux fois.' using errcode = '22023';
    end if;
    if jsonb_array_length(v_dates) > 0 then
      select jsonb_agg(e order by e ->> 'school_year' collate "C") into v_dates
      from jsonb_array_elements(v_dates) e;
    end if;
    if v_phone_change is null and jsonb_array_length(v_dates) = 0 then
      raise exception 'Modifiez le numéro public ou une date limite d''inscription avant d''envoyer.' using errcode = '22023';
    end if;
    return jsonb_build_object('phone_change', v_phone_change, 'deadline_changes', v_dates);
  end if;

  if p_rubric = 'identite_etablissement' then
    if p_proposed is null or jsonb_typeof(p_proposed) <> 'object'
       or exists (select 1 from jsonb_object_keys(p_proposed) k
                  where k not in ('name', 'acronym', 'kind', 'founded_year', 'website_url', 'facebook_url', 'facebook_public')) then
      raise exception 'L''identité proposée est mal formée.' using errcode = '22023';
    end if;
    v_nom := nullif(btrim(coalesce(p_proposed ->> 'name', '')), '');
    if v_nom is null or char_length(v_nom) > 200 then
      raise exception 'Indiquez le nom de l''établissement (1 à 200 caractères).' using errcode = '22023';
    end if;
    v_sigle := nullif(btrim(coalesce(p_proposed ->> 'acronym', '')), '');
    if v_sigle is not null and char_length(v_sigle) > 20 then
      raise exception 'Le sigle tient en 20 caractères au plus.' using errcode = '22023';
    end if;
    v_kind := btrim(coalesce(p_proposed ->> 'kind', ''));
    begin
      perform v_kind::public.type_ecole;
    exception when check_violation then
      raise exception 'Choisissez un type d''établissement reconnu.' using errcode = '22023';
    end;
    if jsonb_typeof(p_proposed -> 'founded_year') = 'number' then
      v_fondee := (p_proposed ->> 'founded_year')::integer;
      if v_fondee < 1850 or v_fondee > 2100 then
        raise exception 'Vérifiez l''année de fondation (entre 1850 et aujourd''hui).' using errcode = '22023';
      end if;
    elsif coalesce(jsonb_typeof(p_proposed -> 'founded_year'), 'null') <> 'null' then
      raise exception 'L''année de fondation doit être un nombre.' using errcode = '22023';
    end if;
    v_web := nullif(btrim(coalesce(p_proposed ->> 'website_url', '')), '');
    if v_web is not null and (char_length(v_web) > 200 or v_web !~ '^https?://[^\s]{3,200}$') then
      raise exception 'Indiquez une adresse web valide commençant par https:// ou http://.' using errcode = '22023';
    end if;
    v_fb := nullif(btrim(coalesce(p_proposed ->> 'facebook_url', '')), '');
    if v_fb is not null and v_fb !~ '^https://([a-z]+\.)?facebook\.com/[^\s]{1,200}$' then
      raise exception 'Indiquez une page Facebook officielle commençant par https://facebook.com/.' using errcode = '22023';
    end if;
    v_fb_pub := coalesce((p_proposed ->> 'facebook_public')::boolean, false);
    if v_fb is null then
      v_fb_pub := false;
    end if;
    return jsonb_build_object(
      'name', v_nom,
      'acronym', v_sigle,
      'kind', v_kind,
      'founded_year', v_fondee,
      'website_url', v_web,
      'facebook_url', v_fb,
      'facebook_public', v_fb_pub
    );
  end if;

  if p_rubric = 'identite_site' then
    if p_proposed is null or jsonb_typeof(p_proposed) <> 'object' or not (p_proposed ? 'label')
       or exists (select 1 from jsonb_object_keys(p_proposed) k where k <> 'label')
       or jsonb_typeof(p_proposed -> 'label') not in ('string', 'null') then
      raise exception 'Le nom du site proposé est mal formé.' using errcode = '22023';
    end if;
    v_label := nullif(btrim(coalesce(p_proposed ->> 'label', '')), '');
    if v_label is not null and char_length(v_label) > 80 then
      raise exception 'Le nom du site tient en 80 caractères au plus.' using errcode = '22023';
    end if;
    return jsonb_build_object('label', v_label);
  end if;

  if p_rubric = 'logo' then
    if p_proposed is null or jsonb_typeof(p_proposed) <> 'object'
       or jsonb_typeof(p_proposed -> 'action') <> 'string' then
      raise exception 'La proposition de logo est mal formée.' using errcode = '22023';
    end if;
    v_action := p_proposed ->> 'action';
    if v_action = 'retirer' then
      if exists (select 1 from jsonb_object_keys(p_proposed) k where k <> 'action') then
        raise exception 'Le retrait du logo n''attend aucun autre champ.' using errcode = '22023';
      end if;
      return jsonb_build_object('action', 'retirer');
    elsif v_action = 'remplacer' then
      if exists (select 1 from jsonb_object_keys(p_proposed) k
                 where k not in ('action', 'storage_path', 'thumb_path', 'mime', 'width', 'height', 'alt_text', 'no_children_confirmed')) then
        raise exception 'La proposition de logo contient un champ inconnu.' using errcode = '22023';
      end if;
      v_path := prive.valider_chemin_proposition(p_proposed ->> 'storage_path', true);
      v_thumb := prive.valider_chemin_proposition(p_proposed ->> 'thumb_path', false);
      v_mime := btrim(coalesce(p_proposed ->> 'mime', 'image/webp'));
      if v_mime not in ('image/webp', 'image/jpeg', 'image/png') then
        raise exception 'Format de logo non pris en charge (WebP, JPEG ou PNG).' using errcode = '22023';
      end if;
      v_w := case when jsonb_typeof(p_proposed -> 'width') = 'number' then (p_proposed ->> 'width')::integer end;
      v_h := case when jsonb_typeof(p_proposed -> 'height') = 'number' then (p_proposed ->> 'height')::integer end;
      if (v_w is not null and v_w <= 0) or (v_h is not null and v_h <= 0) then
        raise exception 'Dimensions du logo invalides.' using errcode = '22023';
      end if;
      v_alt := nullif(btrim(coalesce(p_proposed ->> 'alt_text', '')), '');
      if v_alt is not null and char_length(v_alt) > 160 then
        raise exception 'Le texte alternatif tient en 160 caractères au plus.' using errcode = '22023';
      end if;
      if coalesce((p_proposed ->> 'no_children_confirmed')::boolean, false) is not true then
        raise exception 'Confirmez qu''aucun enfant ni aucune personne reconnaissable n''apparaît.' using errcode = '22023';
      end if;
      return jsonb_build_object(
        'action', 'remplacer',
        'storage_path', v_path,
        'thumb_path', v_thumb,
        'mime', v_mime,
        'width', v_w,
        'height', v_h,
        'alt_text', v_alt,
        'no_children_confirmed', true
      );
    else
      raise exception 'Action de logo inconnue.' using errcode = '22023';
    end if;
  end if;

  if p_rubric = 'medias_site' then
    if p_proposed is null or jsonb_typeof(p_proposed) <> 'object'
       or exists (select 1 from jsonb_object_keys(p_proposed) k
                  where k not in ('cover_change', 'gallery_items', 'urgent_remove_media_id')) then
      raise exception 'La proposition d''images du site est mal formée.' using errcode = '22023';
    end if;
    v_urg_id := nullif(btrim(coalesce(p_proposed ->> 'urgent_remove_media_id', '')), '');
    if v_urg_id is not null then
      if v_urg_id !~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$' then
        raise exception 'Identifiant d''image à retirer invalide.' using errcode = '22023';
      end if;
      return jsonb_build_object('cover_change', null, 'gallery_items', null, 'urgent_remove_media_id', v_urg_id);
    end if;
    if jsonb_typeof(p_proposed -> 'cover_change') = 'object' then
      v_ch := p_proposed -> 'cover_change';
      v_action := v_ch ->> 'action';
      if v_action = 'retirer' then
        v_cover := jsonb_build_object('action', 'retirer');
      elsif v_action = 'remplacer' then
        v_path := prive.valider_chemin_proposition(v_ch ->> 'storage_path', true);
        v_thumb := prive.valider_chemin_proposition(v_ch ->> 'thumb_path', false);
        v_mime := btrim(coalesce(v_ch ->> 'mime', 'image/webp'));
        if v_mime not in ('image/webp', 'image/jpeg', 'image/png') then
          raise exception 'Format de couverture non pris en charge.' using errcode = '22023';
        end if;
        v_sujet := coalesce(nullif(btrim(v_ch ->> 'subject'), ''), 'batiment');
        begin
          perform v_sujet::public.media_subject;
        exception when check_violation then
          raise exception 'Sujet de couverture inconnu.' using errcode = '22023';
        end;
        if v_sujet in ('logo', 'prospectus') then
          raise exception 'Une couverture montre un lieu du site.' using errcode = '22023';
        end if;
        v_cap := nullif(btrim(coalesce(v_ch ->> 'caption', '')), '');
        if v_cap is not null and char_length(v_cap) > 60 then
          raise exception 'La légende tient en 60 caractères au plus.' using errcode = '22023';
        end if;
        v_alt := nullif(btrim(coalesce(v_ch ->> 'alt_text', '')), '');
        if v_alt is not null and char_length(v_alt) > 160 then
          raise exception 'Le texte alternatif tient en 160 caractères au plus.' using errcode = '22023';
        end if;
        v_w := case when jsonb_typeof(v_ch -> 'width') = 'number' then (v_ch ->> 'width')::integer end;
        v_h := case when jsonb_typeof(v_ch -> 'height') = 'number' then (v_ch ->> 'height')::integer end;
        if coalesce((v_ch ->> 'no_children_confirmed')::boolean, false) is not true then
          raise exception 'Confirmez qu''aucun enfant ni aucune personne reconnaissable n''apparaît sur la couverture.' using errcode = '22023';
        end if;
        v_cover := jsonb_build_object(
          'action', 'remplacer', 'storage_path', v_path, 'thumb_path', v_thumb, 'mime', v_mime,
          'width', v_w, 'height', v_h, 'subject', v_sujet, 'caption', v_cap, 'alt_text', v_alt,
          'no_children_confirmed', true
        );
      else
        raise exception 'Action de couverture inconnue.' using errcode = '22023';
      end if;
    elsif coalesce(jsonb_typeof(p_proposed -> 'cover_change'), 'null') <> 'null' then
      raise exception 'Le changement de couverture est mal formé.' using errcode = '22023';
    end if;

    if jsonb_typeof(p_proposed -> 'gallery_items') = 'array' then
      if jsonb_array_length(p_proposed -> 'gallery_items') > 12 then
        raise exception 'Douze photos au plus dans la galerie d''un site.' using errcode = '22023';
      end if;
      v_ord := 0;
      for v_item in select e from jsonb_array_elements(p_proposed -> 'gallery_items') e loop
        if jsonb_typeof(v_item) <> 'object' then
          raise exception 'Une photo de galerie proposée est mal formée.' using errcode = '22023';
        end if;
        v_cap := nullif(btrim(coalesce(v_item ->> 'caption', '')), '');
        if v_cap is not null and char_length(v_cap) > 60 then
          raise exception 'Une légende dépasse 60 caractères.' using errcode = '22023';
        end if;
        v_alt := nullif(btrim(coalesce(v_item ->> 'alt_text', '')), '');
        if v_alt is not null and char_length(v_alt) > 160 then
          raise exception 'Un texte alternatif dépasse 160 caractères.' using errcode = '22023';
        end if;
        if v_item ->> 'kind' = 'existant' then
          if coalesce(v_item ->> 'media_id', '') !~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$' then
            raise exception 'Identifiant d''une photo existante invalide.' using errcode = '22023';
          end if;
          v_gal_arr := v_gal_arr || jsonb_build_object(
            'kind', 'existant', 'media_id', v_item ->> 'media_id',
            'caption', v_cap, 'alt_text', v_alt, 'sort_order', v_ord
          );
        elsif v_item ->> 'kind' = 'nouveau' then
          v_path := prive.valider_chemin_proposition(v_item ->> 'storage_path', true);
          v_thumb := prive.valider_chemin_proposition(v_item ->> 'thumb_path', false);
          v_mime := btrim(coalesce(v_item ->> 'mime', 'image/webp'));
          if v_mime not in ('image/webp', 'image/jpeg', 'image/png') then
            raise exception 'Format de photo non pris en charge.' using errcode = '22023';
          end if;
          v_sujet := coalesce(nullif(btrim(v_item ->> 'subject'), ''), 'cour');
          begin
            perform v_sujet::public.media_subject;
          exception when check_violation then
            raise exception 'Sujet de photo inconnu.' using errcode = '22023';
          end;
          if v_sujet in ('logo', 'prospectus') then
            raise exception 'Une photo de galerie montre un lieu du site.' using errcode = '22023';
          end if;
          v_w := case when jsonb_typeof(v_item -> 'width') = 'number' then (v_item ->> 'width')::integer end;
          v_h := case when jsonb_typeof(v_item -> 'height') = 'number' then (v_item ->> 'height')::integer end;
          if coalesce((v_item ->> 'no_children_confirmed')::boolean, false) is not true then
            raise exception 'Confirmez qu''aucun enfant ni aucune personne reconnaissable n''apparaît sur les photos ajoutées.' using errcode = '22023';
          end if;
          v_gal_arr := v_gal_arr || jsonb_build_object(
            'kind', 'nouveau', 'storage_path', v_path, 'thumb_path', v_thumb, 'mime', v_mime,
            'width', v_w, 'height', v_h, 'subject', v_sujet, 'caption', v_cap, 'alt_text', v_alt,
            'sort_order', v_ord, 'no_children_confirmed', true
          );
        else
          raise exception 'Type d''entrée de galerie inconnu.' using errcode = '22023';
        end if;
        v_ord := v_ord + 1;
      end loop;
      v_gal := v_gal_arr;
    elsif coalesce(jsonb_typeof(p_proposed -> 'gallery_items'), 'null') <> 'null' then
      raise exception 'La liste de galerie est mal formée.' using errcode = '22023';
    end if;

    if v_cover is null and v_gal is null then
      raise exception 'Modifiez la couverture ou la galerie avant d''envoyer.' using errcode = '22023';
    end if;
    return jsonb_build_object('cover_change', v_cover, 'gallery_items', v_gal, 'urgent_remove_media_id', null);
  end if;

  if p_rubric = 'localisation' then
    if p_proposed is null or jsonb_typeof(p_proposed) <> 'object'
       or exists (select 1 from jsonb_object_keys(p_proposed) k
                  where k not in ('mode', 'division_id', 'neighbourhood', 'landmark', 'directions_note', 'latitude', 'longitude', 'gps_used')) then
      raise exception 'La proposition de localisation est mal formée.' using errcode = '22023';
    end if;
    v_mode := coalesce(p_proposed ->> 'mode', 'texte_seul');
    if v_mode not in ('point', 'texte_seul') then
      raise exception 'Mode de localisation inconnu.' using errcode = '22023';
    end if;
    v_div := nullif(btrim(coalesce(p_proposed ->> 'division_id', '')), '');
    if v_div is not null and v_div !~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$' then
      raise exception 'Localité invalide.' using errcode = '22023';
    end if;
    v_quartier := nullif(btrim(coalesce(p_proposed ->> 'neighbourhood', '')), '');
    if v_quartier is not null and char_length(v_quartier) > 100 then
      raise exception 'Le quartier tient en 100 caractères au plus.' using errcode = '22023';
    end if;
    v_repere := nullif(btrim(coalesce(p_proposed ->> 'landmark', '')), '');
    if v_repere is not null and char_length(v_repere) > 200 then
      raise exception 'Le repère tient en 200 caractères au plus.' using errcode = '22023';
    end if;
    v_indications := nullif(btrim(coalesce(p_proposed ->> 'directions_note', '')), '');
    if v_indications is not null and char_length(v_indications) > 400 then
      raise exception 'Les indications d''accès tiennent en 400 caractères au plus.' using errcode = '22023';
    end if;
    v_gps := coalesce((p_proposed ->> 'gps_used')::boolean, false);
    if v_mode = 'point' then
      if jsonb_typeof(p_proposed -> 'latitude') <> 'number' or jsonb_typeof(p_proposed -> 'longitude') <> 'number' then
        raise exception 'Placez le point sur la carte ou saisissez latitude et longitude.' using errcode = '22023';
      end if;
      v_lat := round((p_proposed ->> 'latitude')::numeric, 6)::double precision;
      v_lon := round((p_proposed ->> 'longitude')::numeric, 6)::double precision;
      -- Bornes de la République du Congo (Congo-Brazzaville).
      if v_lat < -5.5 or v_lat > 4.0 or v_lon < 11.0 or v_lon > 19.0 then
        raise exception 'Ces coordonnées se trouvent hors de la République du Congo.' using errcode = '22023';
      end if;
    else
      if coalesce(jsonb_typeof(p_proposed -> 'latitude'), 'null') <> 'null'
         or coalesce(jsonb_typeof(p_proposed -> 'longitude'), 'null') <> 'null' then
        raise exception 'Sans carte ni GPS, aucune coordonnée n''est transmise.' using errcode = '22023';
      end if;
      v_lat := null;
      v_lon := null;
      v_gps := false;
    end if;
    return jsonb_build_object(
      'mode', v_mode,
      'division_id', v_div,
      'neighbourhood', v_quartier,
      'landmark', v_repere,
      'directions_note', v_indications,
      'latitude', v_lat,
      'longitude', v_lon,
      'gps_used', v_gps
    );
  end if;

  raise exception 'Cette rubrique ne se corrige pas encore depuis l''espace école.' using errcode = '22023';
end;
$$;

create or replace function prive.controler_changement(p_rubric text, p_base jsonb, p_proposed jsonb) returns void
language plpgsql immutable set search_path = '' as $$
declare
  v_ch jsonb;
  v_ligne jsonb;
  v_gal_base jsonb;
  v_gal_prop jsonb;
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
  if p_rubric = 'contact' then
    if jsonb_typeof(p_proposed -> 'phone_change') = 'object' then
      if (p_proposed -> 'phone_change' ->> 'phone') is null and (p_base ->> 'public_phone') is null then
        raise exception 'Rien ne change : aucun numéro public n''est enregistré à retirer.' using errcode = '22023';
      end if;
      if (p_proposed -> 'phone_change' ->> 'phone') is not distinct from (p_base ->> 'public_phone') then
        raise exception 'Rien ne change : ce numéro est déjà le numéro public du site.' using errcode = '22023';
      end if;
    end if;
    for v_ch in select e from jsonb_array_elements(p_proposed -> 'deadline_changes') e loop
      v_ligne := null;
      select d into v_ligne from jsonb_array_elements(coalesce(p_base -> 'deadlines', '[]'::jsonb)) d
      where d ->> 'school_year' = v_ch ->> 'school_year';
      if (v_ch ->> 'deadline') is null and v_ligne is null then
        raise exception 'Rien ne change : aucune date limite n''est enregistrée pour cette année scolaire.' using errcode = '22023';
      end if;
      if (v_ch ->> 'deadline') is not null and v_ligne is not null
         and (v_ligne ->> 'deadline') = (v_ch ->> 'deadline') then
        raise exception 'Rien ne change : cette date limite est déjà enregistrée pour cette année scolaire.' using errcode = '22023';
      end if;
    end loop;
    return;
  end if;
  if p_rubric = 'identite_etablissement' then
    if p_proposed = p_base then
      raise exception 'Rien ne change : l''identité de l''établissement est déjà celle-ci.' using errcode = '22023';
    end if;
    return;
  end if;
  if p_rubric = 'identite_site' then
    if (p_proposed ->> 'label') is not distinct from (p_base ->> 'label') then
      raise exception 'Rien ne change : le nom du site est déjà celui-ci.' using errcode = '22023';
    end if;
    return;
  end if;
  if p_rubric = 'logo' then
    if (p_proposed ->> 'action') = 'retirer' and (p_base ->> 'media_id') is null then
      raise exception 'Rien ne change : cet établissement n''a pas de logo à retirer.' using errcode = '22023';
    end if;
    return;
  end if;
  if p_rubric = 'medias_site' then
    if (p_proposed ->> 'urgent_remove_media_id') is not null then
      if (p_base -> 'cover' ->> 'media_id') is distinct from (p_proposed ->> 'urgent_remove_media_id')
         and not exists (
           select 1 from jsonb_array_elements(coalesce(p_base -> 'gallery', '[]'::jsonb)) g
           where g ->> 'media_id' = (p_proposed ->> 'urgent_remove_media_id')
         ) then
        raise exception 'Cette image n''est plus présente sur ce site.' using errcode = '22023';
      end if;
      return;
    end if;
    if jsonb_typeof(p_proposed -> 'cover_change') = 'object'
       and (p_proposed -> 'cover_change' ->> 'action') = 'retirer'
       and coalesce(jsonb_typeof(p_base -> 'cover'), 'null') = 'null' then
      raise exception 'Rien ne change : ce site n''a pas de couverture à retirer.' using errcode = '22023';
    end if;
    if coalesce(jsonb_typeof(p_proposed -> 'cover_change'), 'null') = 'null'
       and jsonb_typeof(p_proposed -> 'gallery_items') = 'array' then
      select coalesce(jsonb_agg(jsonb_build_object(
        'kind', 'existant', 'media_id', g ->> 'media_id',
        'caption', g ->> 'caption', 'alt_text', g ->> 'alt_text', 'sort_order', (row_number - 1)
      )), '[]'::jsonb) into v_gal_base
      from (select g, row_number() over () from jsonb_array_elements(coalesce(p_base -> 'gallery', '[]'::jsonb)) g) s;
      v_gal_prop := p_proposed -> 'gallery_items';
      if v_gal_base = v_gal_prop then
        raise exception 'Rien ne change dans la galerie du site.' using errcode = '22023';
      end if;
    end if;
    return;
  end if;
  if p_rubric = 'localisation' then
    if (coalesce(p_proposed ->> 'division_id', p_base ->> 'division_id')) is not distinct from (p_base ->> 'division_id')
       and (p_proposed ->> 'neighbourhood') is not distinct from (p_base ->> 'neighbourhood')
       and (p_proposed ->> 'landmark') is not distinct from (p_base ->> 'landmark')
       and (p_proposed ->> 'directions_note') is null
       and (
         (p_proposed ->> 'mode') = 'texte_seul'
         or (
           (p_proposed -> 'latitude') is not distinct from (p_base -> 'latitude')
           and (p_proposed -> 'longitude') is not distinct from (p_base -> 'longitude')
         )
       ) then
      raise exception 'Rien ne change : l''adresse et la position sont déjà enregistrées ainsi.' using errcode = '22023';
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

-- 8. Application lors de l'acceptation par NTanova ---------------------------------------------------------------------------

-- Slug unique pour un campus déjà existant (s'exclut lui-même pour éviter un suffixe `-2` inutile).
create function prive.slug_campus_renomme(p_campus uuid, p_division uuid, p_text text) returns text
language plpgsql stable set search_path = '' as $$
declare
  v_base text := public.slugifier(coalesce(p_text, ''));
  v_candidate text;
  n int := 1;
begin
  if v_base = '' then
    raise exception 'Le nom ne donne aucune adresse publique valide.' using errcode = '22023';
  end if;
  v_candidate := v_base;
  while exists (
    select 1 from public.campuses c
    where c.id <> p_campus and c.division_id is not distinct from p_division and c.slug = v_candidate
  ) or exists (
    select 1 from public.geo_divisions g where g.parent_id = p_division and g.slug = v_candidate
  ) loop
    n := n + 1;
    v_candidate := v_base || '-' || n;
  end loop;
  return v_candidate;
end;
$$;

create function prive.appliquer_identite_etablissement(
  p_institution uuid, p_proposed jsonb, p_actor uuid, p_proposal uuid
) returns void
language plpgsql set search_path = '' as $$
declare
  v_old_name text;
  v_new_name text := p_proposed ->> 'name';
  v_campus record;
  v_slug text;
begin
  select i.name into v_old_name from public.institutions i where i.id = p_institution for update;
  if not found then
    raise exception 'Établissement introuvable.' using errcode = 'PT404';
  end if;
  update public.institutions set
    name = v_new_name,
    acronym = p_proposed ->> 'acronym',
    kind = (p_proposed ->> 'kind')::public.type_ecole,
    founded_year = (p_proposed ->> 'founded_year')::integer,
    website_url = p_proposed ->> 'website_url',
    facebook_url = p_proposed ->> 'facebook_url',
    facebook_public = coalesce((p_proposed ->> 'facebook_public')::boolean, false),
    updated_at = now()
  where id = p_institution;

  -- Renommage : met à jour le slug de chaque site actif ; le déclencheur `campuses_former_address`
  -- enregistre automatiquement l'ancienne adresse pour les redirections et conserve `public_number`.
  if v_new_name is distinct from v_old_name then
    for v_campus in
      select c.id, c.division_id, c.label, c.slug
      from public.campuses c
      where c.institution_id = p_institution and c.trashed_at is null
      order by c.id for update
    loop
      if v_campus.division_id is not null then
        v_slug := prive.slug_campus_renomme(
          v_campus.id, v_campus.division_id,
          v_new_name || coalesce(' ' || nullif(btrim(v_campus.label), ''), '')
        );
        if v_slug is distinct from v_campus.slug then
          update public.campuses set slug = v_slug, updated_at = now() where id = v_campus.id;
        else
          update public.campuses set updated_at = now() where id = v_campus.id;
        end if;
      else
        update public.campuses set updated_at = now() where id = v_campus.id;
      end if;
    end loop;
  else
    update public.campuses set updated_at = now() where institution_id = p_institution;
  end if;
end;
$$;

create function prive.appliquer_identite_site(
  p_campus uuid, p_proposed jsonb, p_actor uuid, p_proposal uuid
) returns void
language plpgsql set search_path = '' as $$
declare
  c public.campuses;
  v_inst_name text;
  v_label text := p_proposed ->> 'label';
  v_slug text;
begin
  select x.* into c from public.campuses x where x.id = p_campus for update;
  if not found then raise exception 'Site introuvable.' using errcode = 'PT404'; end if;
  select i.name into v_inst_name from public.institutions i where i.id = c.institution_id;
  v_slug := c.slug;
  if c.division_id is not null and v_label is distinct from nullif(btrim(c.label), '') then
    v_slug := prive.slug_campus_renomme(
      c.id, c.division_id, v_inst_name || coalesce(' ' || v_label, '')
    );
  end if;
  update public.campuses set label = v_label, slug = v_slug, updated_at = now() where id = p_campus;
end;
$$;

create function prive.appliquer_logo(
  p_institution uuid, p_campus uuid, p_proposed jsonb, p_actor uuid, p_proposal uuid
) returns void
language plpgsql set search_path = '' as $$
declare
  v_old public.campus_media;
  v_new_id uuid;
  v_after jsonb;
begin
  select m.* into v_old from public.campus_media m
  where m.institution_id = p_institution and m.kind = 'logo' for update;
  if found then
    delete from public.campus_media where id = v_old.id;
    insert into prive.campus_media_history (media_id, campus_id, institution_id, action, before_data, recorded_by)
    values (v_old.id, null, p_institution, 'retrait', to_jsonb(v_old), p_actor);
    if v_old.source_photo_id is null then
      insert into prive.media_cleanup_queue (storage_path, institution_id, proposal_id)
      select p, p_institution, p_proposal from unnest(array_remove(array[v_old.storage_path, v_old.thumb_path], null)) p;
    end if;
  end if;

  if (p_proposed ->> 'action') = 'remplacer' then
    insert into public.campus_media (
      institution_id, campus_id, kind, subject, storage_path, thumb_path, mime, width, height, alt_text,
      sort_order, source, child_free_checked_at, checked_by, is_public, created_by
    ) values (
      p_institution, null, 'logo', 'logo',
      p_proposed ->> 'storage_path', p_proposed ->> 'thumb_path',
      coalesce(p_proposed ->> 'mime', 'image/webp'),
      (p_proposed ->> 'width')::smallint, (p_proposed ->> 'height')::smallint,
      p_proposed ->> 'alt_text',
      0, 'ecole', clock_timestamp(), p_actor, true, p_actor
    ) returning id, to_jsonb(campus_media) into v_new_id, v_after;
    insert into prive.campus_media_history (media_id, campus_id, institution_id, action, after_data, recorded_by)
    values (v_new_id, null, p_institution, 'ajout', v_after, p_actor);
  end if;
  update public.campuses set updated_at = now() where institution_id = p_institution;
end;
$$;

create function prive.appliquer_medias_site(
  p_campus uuid, p_proposed jsonb, p_actor uuid, p_proposal uuid
) returns void
language plpgsql set search_path = '' as $$
declare
  c public.campuses;
  v_old public.campus_media;
  v_urg_id uuid;
  v_cov jsonb := p_proposed -> 'cover_change';
  v_item jsonb;
  v_keep uuid[] := '{}';
  v_new_id uuid;
  v_after jsonb;
  v_before jsonb;
begin
  select x.* into c from public.campuses x where x.id = p_campus for update;
  if not found then raise exception 'Site introuvable.' using errcode = 'PT404'; end if;

  if (p_proposed ->> 'urgent_remove_media_id') is not null then
    v_urg_id := (p_proposed ->> 'urgent_remove_media_id')::uuid;
    select m.* into v_old from public.campus_media m where m.id = v_urg_id and m.campus_id = p_campus for update;
    if found then
      delete from public.campus_media where id = v_old.id;
      insert into prive.campus_media_history (media_id, campus_id, institution_id, action, before_data, recorded_by)
      values (v_old.id, p_campus, c.institution_id, 'retrait', to_jsonb(v_old), p_actor);
      if v_old.source_photo_id is null then
        insert into prive.media_cleanup_queue (storage_path, campus_id, institution_id, proposal_id)
        select p, p_campus, c.institution_id, p_proposal
        from unnest(array_remove(array[v_old.storage_path, v_old.thumb_path], null)) p;
      end if;
    end if;
    update public.campuses set updated_at = now() where id = p_campus;
    return;
  end if;

  if jsonb_typeof(v_cov) = 'object' then
    select m.* into v_old from public.campus_media m where m.campus_id = p_campus and m.kind = 'cover' for update;
    if found then
      delete from public.campus_media where id = v_old.id;
      insert into prive.campus_media_history (media_id, campus_id, institution_id, action, before_data, recorded_by)
      values (v_old.id, p_campus, c.institution_id, 'retrait', to_jsonb(v_old), p_actor);
      if v_old.source_photo_id is null then
        insert into prive.media_cleanup_queue (storage_path, campus_id, institution_id, proposal_id)
        select p, p_campus, c.institution_id, p_proposal
        from unnest(array_remove(array[v_old.storage_path, v_old.thumb_path], null)) p;
      end if;
    end if;
    if (v_cov ->> 'action') = 'remplacer' then
      insert into public.campus_media (
        institution_id, campus_id, kind, subject, storage_path, thumb_path, mime, width, height,
        caption, alt_text, sort_order, source, child_free_checked_at, checked_by, is_public, created_by
      ) values (
        null, p_campus, 'cover', (v_cov ->> 'subject')::public.media_subject,
        v_cov ->> 'storage_path', v_cov ->> 'thumb_path', coalesce(v_cov ->> 'mime', 'image/webp'),
        (v_cov ->> 'width')::smallint, (v_cov ->> 'height')::smallint,
        v_cov ->> 'caption', v_cov ->> 'alt_text', 0, 'ecole', clock_timestamp(), p_actor, true, p_actor
      ) returning id, to_jsonb(campus_media) into v_new_id, v_after;
      insert into prive.campus_media_history (media_id, campus_id, institution_id, action, after_data, recorded_by)
      values (v_new_id, p_campus, c.institution_id, 'ajout', v_after, p_actor);
    end if;
  end if;

  if jsonb_typeof(p_proposed -> 'gallery_items') = 'array' then
    select coalesce(array_agg((e ->> 'media_id')::uuid), '{}') into v_keep
    from jsonb_array_elements(p_proposed -> 'gallery_items') e
    where e ->> 'kind' = 'existant';

    for v_old in
      select m.* from public.campus_media m
      where m.campus_id = p_campus and m.kind = 'gallery' and not (m.id = any (v_keep))
      for update
    loop
      delete from public.campus_media where id = v_old.id;
      insert into prive.campus_media_history (media_id, campus_id, institution_id, action, before_data, recorded_by)
      values (v_old.id, p_campus, c.institution_id, 'retrait', to_jsonb(v_old), p_actor);
      if v_old.source_photo_id is null then
        insert into prive.media_cleanup_queue (storage_path, campus_id, institution_id, proposal_id)
        select p, p_campus, c.institution_id, p_proposal
        from unnest(array_remove(array[v_old.storage_path, v_old.thumb_path], null)) p;
      end if;
    end loop;

    for v_item in select e from jsonb_array_elements(p_proposed -> 'gallery_items') e loop
      if v_item ->> 'kind' = 'existant' then
        select to_jsonb(m) into v_before from public.campus_media m
        where m.id = (v_item ->> 'media_id')::uuid and m.campus_id = p_campus and m.kind = 'gallery' for update;
        if found then
          update public.campus_media set
            caption = v_item ->> 'caption',
            alt_text = v_item ->> 'alt_text',
            sort_order = (v_item ->> 'sort_order')::smallint
          where id = (v_item ->> 'media_id')::uuid
          returning to_jsonb(campus_media) into v_after;
          if v_after is distinct from v_before then
            insert into prive.campus_media_history (media_id, campus_id, institution_id, action, before_data, after_data, recorded_by)
            values ((v_item ->> 'media_id')::uuid, p_campus, c.institution_id, 'modification', v_before, v_after, p_actor);
          end if;
        end if;
      else
        insert into public.campus_media (
          institution_id, campus_id, kind, subject, storage_path, thumb_path, mime, width, height,
          caption, alt_text, sort_order, source, child_free_checked_at, checked_by, is_public, created_by
        ) values (
          null, p_campus, 'gallery', (v_item ->> 'subject')::public.media_subject,
          v_item ->> 'storage_path', v_item ->> 'thumb_path', coalesce(v_item ->> 'mime', 'image/webp'),
          (v_item ->> 'width')::smallint, (v_item ->> 'height')::smallint,
          v_item ->> 'caption', v_item ->> 'alt_text', (v_item ->> 'sort_order')::smallint,
          'ecole', clock_timestamp(), p_actor, true, p_actor
        ) returning id, to_jsonb(campus_media) into v_new_id, v_after;
        insert into prive.campus_media_history (media_id, campus_id, institution_id, action, after_data, recorded_by)
        values (v_new_id, p_campus, c.institution_id, 'ajout', v_after, p_actor);
      end if;
    end loop;
  end if;

  update public.campuses set updated_at = now() where id = p_campus;
end;
$$;

create function prive.appliquer_localisation(
  p_campus uuid, p_proposed jsonb, p_actor uuid, p_proposal uuid
) returns void
language plpgsql set search_path = '' as $$
declare
  c public.campuses;
  v_div uuid := coalesce((p_proposed ->> 'division_id')::uuid, null);
  v_inst_name text;
  v_slug text;
  v_mode text := p_proposed ->> 'mode';
  v_lat double precision := (p_proposed ->> 'latitude')::double precision;
  v_lon double precision := (p_proposed ->> 'longitude')::double precision;
begin
  select x.* into c from public.campuses x where x.id = p_campus for update;
  if not found then raise exception 'Site introuvable.' using errcode = 'PT404'; end if;

  if v_div is null then
    v_div := c.division_id;
  elsif not exists (select 1 from public.geo_divisions d where d.id = v_div) then
    raise exception 'Localité introuvable.' using errcode = '22023';
  end if;

  v_slug := c.slug;
  if v_div is distinct from c.division_id then
    select i.name into v_inst_name from public.institutions i where i.id = c.institution_id;
    v_slug := prive.slug_campus_renomme(
      c.id, v_div, v_inst_name || coalesce(' ' || nullif(btrim(c.label), ''), '')
    );
  end if;

  if v_mode = 'point' then
    perform set_config('ntanova.source_de_position', 'ecole', true);
    update public.campuses set
      division_id = v_div,
      slug = v_slug,
      neighbourhood = p_proposed ->> 'neighbourhood',
      landmark = p_proposed ->> 'landmark',
      position = extensions.st_setsrid(extensions.st_makepoint(v_lon, v_lat), 4326),
      position_source = 'ecole',
      located_at = now(),
      located_by = p_actor,
      updated_at = now()
    where id = p_campus;
    perform set_config('ntanova.source_de_position', '', true);
  else
    -- Texte seul : on ne fabrique jamais de coordonnées.
    update public.campuses set
      division_id = v_div,
      slug = v_slug,
      neighbourhood = p_proposed ->> 'neighbourhood',
      landmark = p_proposed ->> 'landmark',
      updated_at = now()
    where id = p_campus;
  end if;
end;
$$;

-- 9. Lecture école consolidée, soumission simple, groupée et urgente ---------------------------------------------------------

create function public.my_campus_editor_state(p_campus uuid)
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
  );
end;
$$;

-- Helper interne partagé par `submit_page_proposal`, `submit_page_proposal_batch` et `submit_page_proposal_urgent`.
create function prive.inserer_proposition(
  p_id uuid, p_campus uuid, p_rubric text, p_base jsonb, p_proposed jsonb,
  p_batch_id uuid default null, p_urgent boolean default false, p_urgent_reason text default null
) returns table (proposal_id uuid, status public.statut_proposition, submitted_at timestamptz, replayed boolean)
language plpgsql volatile set search_path = '' as $$
declare
  v_compte uuid := public.current_user_id();
  v_propose jsonb;
  v_p prive.page_proposals;
  v_m record;
  v_base jsonb;
  v_contrainte text;
  v_motif_urgent text := nullif(btrim(coalesce(p_urgent_reason, '')), '');
  v_prefixe text;
begin
  if v_compte is null then
    raise exception 'Connectez-vous d''abord.' using errcode = '42501';
  end if;
  if p_id is null or p_campus is null then
    raise exception 'Envoi incomplet.' using errcode = '22023';
  end if;
  if p_urgent then
    if p_rubric not in ('contact', 'medias_site') then
      raise exception 'Le retrait urgent porte sur le numéro public ou sur une image du site.' using errcode = '22023';
    end if;
    if v_motif_urgent is null or char_length(v_motif_urgent) < 3 or char_length(v_motif_urgent) > 500 then
      raise exception 'Indiquez la raison du retrait urgent (3 à 500 caractères).' using errcode = '22023';
    end if;
  end if;

  v_propose := prive.normaliser_proposition(p_rubric, p_proposed);

  -- Contrôle de portée des chemins d'image : tout fichier téléversé doit être dans le dossier du site d'envoi.
  v_prefixe := 'propositions/' || p_campus::text || '/';
  if p_rubric = 'logo' and (v_propose ->> 'action') = 'remplacer' then
    if left(v_propose ->> 'storage_path', length(v_prefixe)) <> v_prefixe
       or (v_propose ->> 'thumb_path' is not null and left(v_propose ->> 'thumb_path', length(v_prefixe)) <> v_prefixe) then
      raise exception 'Le fichier du logo doit être déposé pour ce site.' using errcode = '42501';
    end if;
  elsif p_rubric = 'medias_site' then
    if jsonb_typeof(v_propose -> 'cover_change') = 'object' and (v_propose -> 'cover_change' ->> 'action') = 'remplacer' then
      if left(v_propose -> 'cover_change' ->> 'storage_path', length(v_prefixe)) <> v_prefixe
         or (v_propose -> 'cover_change' ->> 'thumb_path' is not null
             and left(v_propose -> 'cover_change' ->> 'thumb_path', length(v_prefixe)) <> v_prefixe) then
        raise exception 'Le fichier de couverture doit être déposé pour ce site.' using errcode = '42501';
      end if;
    end if;
    if jsonb_typeof(v_propose -> 'gallery_items') = 'array' and exists (
      select 1 from jsonb_array_elements(v_propose -> 'gallery_items') e
      where e ->> 'kind' = 'nouveau'
        and (left(e ->> 'storage_path', length(v_prefixe)) <> v_prefixe
             or (e ->> 'thumb_path' is not null and left(e ->> 'thumb_path', length(v_prefixe)) <> v_prefixe))
    ) then
      raise exception 'Chaque photo ajoutée doit être déposée pour ce site.' using errcode = '42501';
    end if;
  end if;

  if p_urgent then
    if p_rubric = 'contact' and (
      jsonb_typeof(v_propose -> 'phone_change') <> 'object'
      or (v_propose -> 'phone_change' ->> 'phone') is not null
      or jsonb_array_length(v_propose -> 'deadline_changes') > 0
    ) then
      raise exception 'Un retrait urgent de contact ne peut que retirer le numéro public.' using errcode = '22023';
    end if;
    if p_rubric = 'medias_site' and (v_propose ->> 'urgent_remove_media_id') is null then
      raise exception 'Désignez l''image précise à retirer en urgence.' using errcode = '22023';
    end if;
  end if;

  select * into v_p from prive.page_proposals x where x.id = p_id;
  if found then
    if v_p.author_id = v_compte and v_p.campus_id = p_campus and v_p.rubric = p_rubric
       and v_p.proposed = v_propose and v_p.is_urgent = p_urgent then
      return query select v_p.id, v_p.status, v_p.submitted_at, true;
      return;
    end if;
    raise exception 'Cet envoi existe déjà avec un autre contenu.' using errcode = 'PT409';
  end if;

  if not prive.propositions_ouvertes() and not p_urgent then
    raise exception 'NTanova a suspendu les nouvelles corrections pour le moment. Réessayez plus tard.' using errcode = 'PT423';
  end if;

  if prive.rubrique_commune(p_rubric) then
    select * into v_m from prive.mandat_pour_le_mot((select c.institution_id from public.campuses c where c.id = p_campus), p_campus);
  elsif p_rubric = 'contact' then
    -- Retrait urgent d'un numéro : tout mandat actif du site peut protéger les familles (ou `autoriser_contact` pour ordinaire).
    if p_urgent then
      select * into v_m from prive.mandat_pour_proposer(p_campus);
    else
      select * into v_m from prive.mandat_pour_contact(p_campus, jsonb_typeof(v_propose -> 'phone_change') = 'object');
    end if;
  else
    select * into v_m from prive.mandat_pour_proposer(p_campus);
  end if;

  select prive.base_de_rubrique(c, p_rubric) into v_base from public.campuses c where c.id = p_campus;
  if p_base is distinct from v_base then
    raise exception 'La page a changé depuis votre lecture : relisez-la avant d''envoyer.' using errcode = 'PT409';
  end if;
  perform prive.controler_changement(p_rubric, v_base, v_propose);
  if p_rubric = 'contact' and exists (
    select 1 from jsonb_array_elements(v_propose -> 'deadline_changes') d
    where d ->> 'deadline' is not null
      and (d ->> 'deadline')::date < (current_timestamp at time zone 'Africa/Brazzaville')::date
  ) then
    raise exception 'La date limite d''inscription ne peut pas être déjà passée.' using errcode = '22023';
  end if;

  begin
    insert into prive.page_proposals as x (
      id, institution_id, institution_name, campus_id, campus_name, rubric, author_id,
      membership_id, base, proposed, batch_id, is_urgent, urgent_reason
    ) values (
      p_id, v_m.institution_id, v_m.institution_name, p_campus, v_m.campus_name, p_rubric, v_compte,
      v_m.membership_id, v_base, v_propose, p_batch_id, p_urgent, v_motif_urgent
    ) returning x.* into v_p;
  exception when unique_violation then
    get stacked diagnostics v_contrainte = constraint_name;
    select * into v_p from prive.page_proposals x where x.id = p_id;
    if found and v_p.author_id = v_compte and v_p.campus_id = p_campus and v_p.rubric = p_rubric
       and v_p.proposed = v_propose and v_p.is_urgent = p_urgent then
      return query select v_p.id, v_p.status, v_p.submitted_at, true;
      return;
    elsif found or v_contrainte = 'page_proposals_pkey' then
      raise exception 'Cet envoi existe déjà avec un autre contenu.' using errcode = 'PT409';
    elsif v_contrainte in ('page_proposals_un_mot_ouvert', 'page_proposals_commun_ouvert') then
      raise exception 'Une correction de cette rubrique commune attend déjà la relecture de NTanova.' using errcode = '23505';
    end if;
    raise exception 'Une correction de cette rubrique attend déjà la relecture de NTanova.' using errcode = '23505';
  end;
  return query select v_p.id, v_p.status, v_p.submitted_at, false;
end;
$$;

create or replace function public.submit_page_proposal(p_id uuid, p_campus uuid, p_rubric text, p_base jsonb, p_proposed jsonb)
returns table (proposal_id uuid, status public.statut_proposition, submitted_at timestamptz, replayed boolean)
language plpgsql volatile security definer set search_path = '' as $$
begin
  return query select * from prive.inserer_proposition(p_id, p_campus, p_rubric, p_base, p_proposed, null, false, null);
end;
$$;

create function public.submit_page_proposal_urgent(
  p_id uuid, p_campus uuid, p_rubric text, p_base jsonb, p_proposed jsonb, p_reason text
) returns table (proposal_id uuid, status public.statut_proposition, submitted_at timestamptz, replayed boolean)
language plpgsql volatile security definer set search_path = '' as $$
begin
  return query select * from prive.inserer_proposition(p_id, p_campus, p_rubric, p_base, p_proposed, null, true, p_reason);
end;
$$;

-- Envoi groupé transactionnel : toutes les parties sont vérifiées (droits, versions de départ, normalisation)
-- dans la même transaction avant insertion ; chaque rubrique reçoit ensuite sa propre décision dans Corrections.
create function public.submit_page_proposal_batch(p_batch_id uuid, p_campus uuid, p_items jsonb)
returns table (proposal_id uuid, rubric public.rubrique_vitrine, status public.statut_proposition, submitted_at timestamptz, replayed boolean)
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_item jsonb;
  v_res record;
  v_rubriques text[] := '{}';
  v_r text;
begin
  if p_batch_id is null or p_campus is null or p_items is null or jsonb_typeof(p_items) <> 'array' then
    raise exception 'Envoi groupé incomplet.' using errcode = '22023';
  end if;
  if jsonb_array_length(p_items) < 1 or jsonb_array_length(p_items) > 12 then
    raise exception 'Un envoi groupé compte entre 1 et 12 rubriques.' using errcode = '22023';
  end if;
  -- Vérifier l'unicité des rubriques dans le lot avant toute écriture.
  for v_item in select e from jsonb_array_elements(p_items) e loop
    if jsonb_typeof(v_item) <> 'object'
       or coalesce(v_item ->> 'id', '') !~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$'
       or jsonb_typeof(v_item -> 'rubric') <> 'string'
       or not (v_item ? 'base') or not (v_item ? 'proposed') then
      raise exception 'Un élément de l''envoi groupé est mal formé.' using errcode = '22023';
    end if;
    v_r := v_item ->> 'rubric';
    if v_r = any (v_rubriques) then
      raise exception 'Une même rubrique apparaît deux fois dans l''envoi groupé.' using errcode = '22023';
    end if;
    v_rubriques := array_append(v_rubriques, v_r);
  end loop;

  -- Tout s'exécute dans la même transaction : si une seule rubrique échoue (droit, version obsolète, doublon),
  -- PostgreSQL annule tout le lot atomiquement.
  for v_item in select e from jsonb_array_elements(p_items) e loop
    select * into v_res from prive.inserer_proposition(
      (v_item ->> 'id')::uuid,
      p_campus,
      v_item ->> 'rubric',
      v_item -> 'base',
      v_item -> 'proposed',
      p_batch_id,
      false,
      null
    );
    proposal_id := v_res.proposal_id;
    rubric := (v_item ->> 'rubric')::public.rubrique_vitrine;
    status := v_res.status;
    submitted_at := v_res.submitted_at;
    replayed := v_res.replayed;
    return next;
  end loop;
end;
$$;

-- 10. Suivi, retrait, réponse, décision et constat ---------------------------------------------------------------------------

drop function public.my_page_proposals(uuid);
create function public.my_page_proposals(p_campus uuid)
returns table (
  proposal_id uuid, rubric public.rubrique_vitrine, status public.statut_proposition, base jsonb,
  proposed jsonb, submitted_at timestamptz, status_changed_at timestamptz, status_reason text, mine boolean,
  row_version integer, accepted_at timestamptz, online_at timestamptz, messages jsonb,
  batch_id uuid, is_urgent boolean, urgent_reason text
)
language plpgsql stable security definer set search_path = '' as $$
declare
  v_commun boolean;
begin
  if not public.school_membership_allows(p_campus, 'proposer_site') then
    raise exception 'Votre accès ne permet pas de suivre les corrections de ce site.' using errcode = '42501';
  end if;
  v_commun := public.school_membership_allows(p_campus, 'proposer_commun');
  return query
  select p.id, p.rubric, p.status, p.base, p.proposed, p.submitted_at, p.status_changed_at,
         case when p.status in ('precision_demandee', 'refusee') then p.status_reason end,
         p.author_id = (select public.current_user_id()), p.row_version, p.accepted_at, p.online_at,
         prive.dialogue_de(p.id), p.batch_id, p.is_urgent, p.urgent_reason
  from prive.page_proposals p
  where p.institution_id = (select c.institution_id from public.campuses c where c.id = p_campus)
    and ((p.campus_id = p_campus and not prive.rubrique_commune(p.rubric))
         or (prive.rubrique_commune(p.rubric) and v_commun))
  order by p.submitted_at desc, p.id
  limit 80;
end;
$$;

create or replace function public.withdraw_page_proposal(p_id uuid, p_row_version integer)
returns public.statut_proposition
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_compte uuid := public.current_user_id();
  v_q record;
  v_p prive.page_proposals;
begin
  if v_compte is null then
    raise exception 'Connectez-vous d''abord.' using errcode = '42501';
  end if;
  select x.campus_id, x.institution_id, x.rubric into v_q from prive.page_proposals x where x.id = p_id and x.author_id = v_compte;
  if v_q.campus_id is null then
    raise exception 'Proposition introuvable.' using errcode = 'PT404';
  end if;
  if prive.rubrique_commune(v_q.rubric) then
    perform prive.mandat_pour_le_mot(v_q.institution_id, null);
  else
    perform prive.mandat_pour_proposer(v_q.campus_id);
  end if;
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

create or replace function public.answer_page_proposal(p_id uuid, p_row_version integer, p_reply_id uuid, p_message text)
returns table (status public.statut_proposition, row_version integer, replayed boolean)
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_compte uuid := public.current_user_id();
  v_texte text := btrim(coalesce(p_message, ''));
  v_q record;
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
  select x.campus_id, x.institution_id, x.rubric into v_q from prive.page_proposals x where x.id = p_id;
  if v_q.campus_id is null then
    raise exception 'Proposition introuvable.' using errcode = 'PT404';
  end if;
  if prive.rubrique_commune(v_q.rubric) then
    select * into v_mandat from prive.mandat_pour_le_mot(v_q.institution_id, null);
  else
    select * into v_mandat from prive.mandat_pour_proposer(v_q.campus_id);
  end if;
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
  v_commun boolean;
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
  v_commun := prive.rubrique_commune(v_q.rubric);
  if v_commun then
    v_etablissement_la := prive.verrouiller_le_mot(v_q.institution_id);
  end if;
  select x.* into c from public.campuses x where x.id = v_q.campus_id for update;
  if v_commun then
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

  if v_vise <> 'refusee' and v_commun and not v_etablissement_la then
    raise exception 'L''établissement de cette proposition n''existe plus, ou n''a plus de site actif.' using errcode = 'PT409';
  end if;
  if v_vise <> 'refusee' and not v_commun
     and (c.id is null or c.trashed_at is not null or c.institution_id is distinct from v_p.institution_id) then
    raise exception 'Le site n''appartient plus à l''établissement de cette proposition.' using errcode = 'PT409';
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
        raise exception 'Le mot de la direction a changé depuis l''envoi : demande une précision ou refuse.' using errcode = 'PT409';
      end if;
    elsif v_p.rubric = 'contact' then
      v_actuels := prive.base_de_rubrique(c, 'contact');
      if v_actuels = prive.contact_apres(v_p.base, v_p.proposed, v_jour) then
        v_revision := prive.revision_contact_du_site(v_q.campus_id);
        if v_revision is null then
          raise exception 'Le contact de ce site n''a pas de révision : demande une précision ou refuse.' using errcode = 'PT409';
        end if;
      elsif v_actuels = v_p.base then
        perform prive.appliquer_contact(
          v_q.campus_id, v_p.proposed, v_jour, v_admin, v_p.id,
          (select m.role from public.school_memberships m where m.id = v_p.membership_id),
          (select i.verified_function from prive.school_invitations i where i.membership_id = v_p.membership_id
           order by i.accepted_at desc nulls last limit 1));
        v_revision := prive.revision_contact_du_site(v_q.campus_id);
        update prive.revisions_contact r set proposal_id = v_p.id where r.revision = v_revision;
      else
        raise exception 'Le contact ou les inscriptions de la fiche ont changé depuis l''envoi : demande une précision ou refuse.' using errcode = 'PT409';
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
        raise exception 'Les équipements de la fiche ont changé depuis l''envoi : demande une précision ou refuse.' using errcode = 'PT409';
      end if;
    elsif v_p.rubric = 'horaires' then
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
        raise exception 'Les horaires de la fiche ont changé depuis l''envoi : demande une précision ou refuse.' using errcode = 'PT409';
      end if;
    elsif v_p.rubric = 'identite_etablissement' then
      v_actuels := prive.identite_etablissement_de(v_p.institution_id);
      if v_actuels is distinct from v_p.base and v_actuels is distinct from v_p.proposed then
        raise exception 'L''identité de l''établissement a changé depuis l''envoi : demande une précision ou refuse.' using errcode = 'PT409';
      end if;
      if v_actuels is distinct from v_p.proposed then
        perform prive.appliquer_identite_etablissement(v_p.institution_id, v_p.proposed, v_admin, v_p.id);
      end if;
      v_revision := prive.tirer_revision_vitrine('identite_etablissement', v_p.institution_id, null, prive.identite_etablissement_de(v_p.institution_id));
      update prive.revisions_vitrine r set proposal_id = v_p.id where r.revision = v_revision;
    elsif v_p.rubric = 'identite_site' then
      v_actuels := prive.identite_site_de(c);
      if v_actuels is distinct from v_p.base and v_actuels is distinct from v_p.proposed then
        raise exception 'Le nom du site a changé depuis l''envoi : demande une précision ou refuse.' using errcode = 'PT409';
      end if;
      if v_actuels is distinct from v_p.proposed then
        perform prive.appliquer_identite_site(v_q.campus_id, v_p.proposed, v_admin, v_p.id);
      end if;
      select x.* into c from public.campuses x where x.id = v_q.campus_id;
      v_revision := prive.tirer_revision_vitrine('identite_site', v_p.institution_id, v_q.campus_id, prive.identite_site_de(c));
      update prive.revisions_vitrine r set proposal_id = v_p.id where r.revision = v_revision;
    elsif v_p.rubric = 'logo' then
      v_actuels := prive.logo_de_l_etablissement(v_p.institution_id);
      if v_actuels is distinct from v_p.base then
        raise exception 'Le logo de l''établissement a changé depuis l''envoi : demande une précision ou refuse.' using errcode = 'PT409';
      end if;
      perform prive.appliquer_logo(v_p.institution_id, v_q.campus_id, v_p.proposed, v_admin, v_p.id);
      v_revision := prive.tirer_revision_vitrine('logo', v_p.institution_id, null, prive.logo_de_l_etablissement(v_p.institution_id));
      update prive.revisions_vitrine r set proposal_id = v_p.id where r.revision = v_revision;
    elsif v_p.rubric = 'medias_site' then
      v_actuels := prive.medias_du_site(v_q.campus_id);
      if not v_p.is_urgent and v_actuels is distinct from v_p.base then
        raise exception 'Les images du site ont changé depuis l''envoi : demande une précision ou refuse.' using errcode = 'PT409';
      end if;
      perform prive.appliquer_medias_site(v_q.campus_id, v_p.proposed, v_admin, v_p.id);
      v_revision := prive.tirer_revision_vitrine('medias_site', v_p.institution_id, v_q.campus_id, prive.medias_du_site(v_q.campus_id));
      update prive.revisions_vitrine r set proposal_id = v_p.id where r.revision = v_revision;
    elsif v_p.rubric = 'localisation' then
      v_actuels := prive.localisation_du_site(c);
      if v_actuels is distinct from v_p.base then
        raise exception 'L''adresse ou la position du site ont changé depuis l''envoi : demande une précision ou refuse.' using errcode = 'PT409';
      end if;
      perform prive.appliquer_localisation(v_q.campus_id, v_p.proposed, v_admin, v_p.id);
      select x.* into c from public.campuses x where x.id = v_q.campus_id;
      v_revision := prive.tirer_revision_vitrine('localisation', v_p.institution_id, v_q.campus_id, prive.localisation_du_site(c));
      update prive.revisions_vitrine r set proposal_id = v_p.id where r.revision = v_revision;
    else
      raise exception 'Rubrique non prise en charge à l''acceptation.' using errcode = '22023';
    end if;

    update prive.page_proposals x set status = 'acceptee', status_reason = null, accepted_at = now(), accepted_by = v_admin,
      applied_revision = v_revision
    where x.id = p_id returning x.* into v_p;
  else
    -- Refus d'une proposition avec médias proposés : mettre les fichiers provisoires en file de nettoyage.
    if v_vise = 'refusee' then
      if v_p.rubric = 'logo' and (v_p.proposed ->> 'action') = 'remplacer' then
        insert into prive.media_cleanup_queue (storage_path, institution_id, proposal_id)
        select p, v_p.institution_id, v_p.id
        from unnest(array_remove(array[v_p.proposed ->> 'storage_path', v_p.proposed ->> 'thumb_path'], null)) p;
      elsif v_p.rubric = 'medias_site' then
        if jsonb_typeof(v_p.proposed -> 'cover_change') = 'object' and (v_p.proposed -> 'cover_change' ->> 'action') = 'remplacer' then
          insert into prive.media_cleanup_queue (storage_path, campus_id, institution_id, proposal_id)
          select p, v_p.campus_id, v_p.institution_id, v_p.id
          from unnest(array_remove(array[v_p.proposed -> 'cover_change' ->> 'storage_path', v_p.proposed -> 'cover_change' ->> 'thumb_path'], null)) p;
        end if;
        if jsonb_typeof(v_p.proposed -> 'gallery_items') = 'array' then
          insert into prive.media_cleanup_queue (storage_path, campus_id, institution_id, proposal_id)
          select p, v_p.campus_id, v_p.institution_id, v_p.id
          from jsonb_array_elements(v_p.proposed -> 'gallery_items') e,
               unnest(array_remove(array[e ->> 'storage_path', e ->> 'thumb_path'], null)) p
          where e ->> 'kind' = 'nouveau';
        end if;
      end if;
    end if;
    insert into prive.page_proposal_messages (id, proposal_id, author_kind, author_id, kind, body)
    values (gen_random_uuid(), p_id, 'ntanova', v_admin, case when v_vise = 'refusee' then 'refus' else 'precision' end, v_texte);
    update prive.page_proposals x set status = v_vise, status_reason = v_texte where x.id = p_id returning x.* into v_p;
  end if;
  return query select v_p.status, v_p.row_version, v_p.applied_revision, false;
end;
$$;

-- Nettoyage des fichiers retirés/refusés par l'administration.
create function public.pop_media_cleanup_paths(p_limit integer default 50)
returns table (id bigint, storage_path text)
language plpgsql volatile security definer set search_path = '' as $$
begin
  perform public.exiger_admin_session();
  return query
  select q.id, q.storage_path
  from prive.media_cleanup_queue q
  where q.deleted_at is null
    and not exists (select 1 from public.campus_media m where m.storage_path = q.storage_path or m.thumb_path = q.storage_path)
  order by q.queued_at
  limit greatest(1, least(coalesce(p_limit, 50), 200));
end;
$$;

create function public.mark_media_cleanup_done(p_ids bigint[]) returns void
language plpgsql volatile security definer set search_path = '' as $$
begin
  perform public.exiger_admin_session();
  update prive.media_cleanup_queue set deleted_at = now() where id = any (coalesce(p_ids, '{}')) and deleted_at is null;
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
  v_contact_vu prive.revisions_contact;
  v_resultat jsonb := '[]'::jsonb;
  v_p prive.page_proposals;
  v_vise public.statut_proposition;
  v_commun boolean;
begin
  perform public.exiger_admin_session();
  v_admin := public.current_user_id();
  begin
    perform p_rubric::public.rubrique_vitrine;
  exception when check_violation then
    raise exception 'Cette rubrique ne se constate pas.' using errcode = '22023';
  end;
  if p_rubric is null then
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

  v_commun := prive.rubrique_commune(p_rubric);
  if p_rubric = 'horaires' then
    select r.ordre into v_ordre_vu from prive.revisions_horaires r
    where r.campus_id = c.id and r.revision = p_revision_seen;
    v_revision_site := c.shifts_revision;
  elsif p_rubric = 'equipements' then
    select r.ordre, r.facts into v_ordre_vu, v_facts_vus from prive.revisions_equipements r
    where r.campus_id = c.id and r.revision = p_revision_seen;
    v_revision_site := prive.revision_equipements_du_site(c.id);
  elsif p_rubric = 'mot' then
    select r.* into v_mot_vu from prive.revisions_mot r
    where r.institution_id = c.institution_id and r.revision = p_revision_seen;
    v_ordre_vu := v_mot_vu.ordre;
    v_revision_site := prive.revision_mot_de(c.institution_id);
  elsif p_rubric = 'contact' then
    select r.* into v_contact_vu from prive.revisions_contact r
    where r.campus_id = c.id and r.revision = p_revision_seen;
    v_ordre_vu := v_contact_vu.ordre;
    v_revision_site := prive.revision_contact_du_site(c.id);
  else
    select r.ordre into v_ordre_vu from prive.revisions_vitrine r
    where r.rubric = p_rubric::public.rubrique_vitrine
      and r.institution_id = c.institution_id
      and (case when v_commun then r.campus_id is null else r.campus_id = c.id end)
      and r.revision = p_revision_seen;
    v_revision_site := prive.revision_vitrine_de(p_rubric::public.rubrique_vitrine, c.institution_id, case when v_commun then null else c.id end);
  end if;

  for v_p in
    select * from prive.page_proposals x
    where x.rubric = p_rubric::public.rubrique_vitrine and x.status = 'acceptee'
      and case when v_commun then x.institution_id = c.institution_id else x.campus_id = p_campus end
    order by x.accepted_at, x.id
    for update
  loop
    v_ordre_accepte := case p_rubric
      when 'horaires' then (select r.ordre from prive.revisions_horaires r where r.revision = v_p.applied_revision)
      when 'equipements' then (select r.ordre from prive.revisions_equipements r where r.revision = v_p.applied_revision)
      when 'mot' then (select r.ordre from prive.revisions_mot r where r.revision = v_p.applied_revision)
      when 'contact' then (select r.ordre from prive.revisions_contact r where r.revision = v_p.applied_revision)
      else (select r.ordre from prive.revisions_vitrine r where r.revision = v_p.applied_revision)
    end;
    v_vise := case
      when v_ordre_vu is not null and p_revision_seen = v_p.applied_revision then 'en_ligne'
      when p_rubric = 'equipements' and v_ordre_vu > v_ordre_accepte and prive.lignes_servies(v_facts_vus, v_p) then 'en_ligne'
      when p_rubric = 'mot' and v_ordre_vu > v_ordre_accepte
           and v_mot_vu.body is not distinct from (v_p.proposed ->> 'body')
           and (v_mot_vu.body is null or v_mot_vu.stated_on = (v_p.submitted_at at time zone 'Africa/Brazzaville')::date)
        then 'en_ligne'
      when p_rubric = 'contact' and v_ordre_vu > v_ordre_accepte and prive.contact_encore_servi(v_contact_vu, v_p) then 'en_ligne'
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
  values (v_admin, p_campus, p_rubric::public.rubrique_vitrine, p_url, p_revision_seen, v_revision_site, v_resultat, p_built_at);
end;
$$;

drop function public.admin_page_proposals(text);
create function public.admin_page_proposals(p_view text)
returns table (
  proposal_id uuid, status public.statut_proposition, rubric public.rubrique_vitrine, institution_id uuid,
  institution_name text, campus_id uuid, campus_name text, campus_moved boolean, campus_published boolean,
  public_path text, author_name text, base jsonb, proposed jsonb, current_shifts text[],
  current_revision uuid, applied_revision uuid, submitted_at timestamptz, status_changed_at timestamptz,
  status_reason text, accepted_at timestamptz, due_at timestamptz, online_at timestamptz, online_url text,
  row_version integer, messages jsonb, online_built_at timestamptz, current_facts jsonb,
  current_statement jsonb, statement_pages jsonb,
  current_contact jsonb, campus_confirmed boolean, signboard_phone text,
  batch_id uuid, is_urgent boolean, urgent_reason text, current_snapshot jsonb, affected_sites jsonb
)
language plpgsql stable security definer set search_path = '' as $$
begin
  perform public.exiger_admin_session();
  if p_view is null or p_view not in ('a_traiter', 'attente_ecole', 'a_publier', 'closes') then
    raise exception 'Dire la file : a_traiter, attente_ecole, a_publier ou closes.' using errcode = '22023';
  end if;
  return query
  select p.id, p.status, p.rubric, p.institution_id,
         coalesce((select i.name from public.institutions i where i.id = p.institution_id), p.institution_name),
         p.campus_id,
         coalesce(nullif(btrim(c.label), ''), c.slug::text, p.campus_name),
         case when prive.rubrique_commune(p.rubric)
              then not exists (select 1 from public.campuses k where k.institution_id = p.institution_id
                               and k.trashed_at is null and k.publication <> 'retiree')
              else c.id is null or c.institution_id is distinct from p.institution_id or c.trashed_at is not null end,
         coalesce(c.publication = 'publiee', false),
         case when c.id is not null then '/ecoles/' || c.slug::text || '-' || c.public_number::text || '/' end,
         nullif(pr.display_name, ''), p.base, p.proposed,
         coalesce((select array_agg(s order by s) from unnest(c.shifts::text[]) s), '{}'::text[]),
         case p.rubric
           when 'equipements' then prive.revision_equipements_du_site(c.id)
           when 'mot' then prive.revision_mot_de(p.institution_id)
           when 'contact' then prive.revision_contact_du_site(c.id)
           when 'horaires' then c.shifts_revision
           else prive.revision_vitrine_de(p.rubric, p.institution_id, case when prive.rubrique_commune(p.rubric) then null else c.id end)
         end,
         p.applied_revision, p.submitted_at, p.status_changed_at, p.status_reason, p.accepted_at,
         prive.echeance_mise_en_ligne(p.accepted_at), p.online_at, p.online_url, p.row_version, prive.dialogue_de(p.id),
         p.online_built_at,
         case when p.rubric = 'equipements' and c.id is not null then prive.equipements_du_site(c.id, false) end,
         case when p.rubric = 'mot' then prive.mot_de_l_etablissement(p.institution_id) end,
         case when p.rubric = 'mot' then prive.pages_du_mot(p.institution_id) end,
         case when p.rubric = 'contact' and c.id is not null then prive.base_de_rubrique(c, 'contact') end,
         coalesce(c.verification_state = 'verifiee', false),
         case when p.rubric = 'contact' and c.id is not null then c.sign_phone::text end,
         p.batch_id, p.is_urgent, p.urgent_reason,
         case when c.id is not null and p.rubric not in ('horaires', 'equipements', 'mot', 'contact')
              then prive.base_de_rubrique(c, p.rubric) end,
         case when prive.rubrique_commune(p.rubric) then prive.pages_du_mot(p.institution_id) end
  from prive.page_proposals p
  left join public.campuses c on c.id = p.campus_id
  left join public.profiles pr on pr.id = p.author_id
  where case p_view
    when 'a_traiter' then p.status in ('envoyee', 'a_reverifier')
    when 'attente_ecole' then p.status = 'precision_demandee'
    when 'a_publier' then p.status = 'acceptee'
    else p.status in ('refusee', 'en_ligne', 'retiree', 'remplacee')
  end
  order by
    case when p_view in ('a_traiter', 'a_publier') then (case when p.is_urgent then 0 else 1 end) else 0 end,
    case when p_view = 'closes' then -extract(epoch from p.status_changed_at) else extract(epoch from p.submitted_at) end,
    p.id
  limit case when p_view = 'closes' then 50 else 200 end;
end;
$$;

-- 11. Droits d'exécution -----------------------------------------------------------------------------------------------------

revoke all on function
  prive.rubrique_commune(text),
  prive.revision_vitrine_de(public.rubrique_vitrine, uuid, uuid),
  prive.tirer_revision_vitrine(public.rubrique_vitrine, uuid, uuid, jsonb),
  prive.identite_etablissement_de(uuid),
  prive.identite_site_de(public.campuses),
  prive.logo_de_l_etablissement(uuid),
  prive.medias_du_site(uuid),
  prive.localisation_du_site(public.campuses),
  prive.institution_identite_modifiee(),
  prive.campus_identite_ou_lieu_modifie(),
  prive.campus_media_modifie(),
  prive.valider_chemin_proposition(text, boolean),
  prive.slug_campus_renomme(uuid, uuid, text),
  prive.appliquer_identite_etablissement(uuid, jsonb, uuid, uuid),
  prive.appliquer_identite_site(uuid, jsonb, uuid, uuid),
  prive.appliquer_logo(uuid, uuid, jsonb, uuid, uuid),
  prive.appliquer_medias_site(uuid, jsonb, uuid, uuid),
  prive.appliquer_localisation(uuid, jsonb, uuid, uuid),
  prive.inserer_proposition(uuid, uuid, text, jsonb, jsonb, uuid, boolean, text),
  prive.fermer_perimetre(uuid, uuid, text, jsonb),
  prive.base_de_rubrique(public.campuses, text),
  prive.normaliser_proposition(text, jsonb),
  prive.controler_changement(text, jsonb, jsonb),
  public.my_campus_editor_state(uuid),
  public.submit_page_proposal(uuid, uuid, text, jsonb, jsonb),
  public.submit_page_proposal_urgent(uuid, uuid, text, jsonb, jsonb, text),
  public.submit_page_proposal_batch(uuid, uuid, jsonb),
  public.my_page_proposals(uuid),
  public.withdraw_page_proposal(uuid, integer),
  public.answer_page_proposal(uuid, integer, uuid, text),
  public.decide_page_proposal(uuid, integer, text, text),
  public.pop_media_cleanup_paths(integer),
  public.mark_media_cleanup_done(bigint[]),
  public.record_public_revision(uuid, text, text, uuid, timestamptz),
  public.admin_page_proposals(text)
from public, anon, authenticated, service_role;

grant execute on function
  public.my_campus_editor_state(uuid),
  public.submit_page_proposal(uuid, uuid, text, jsonb, jsonb),
  public.submit_page_proposal_urgent(uuid, uuid, text, jsonb, jsonb, text),
  public.submit_page_proposal_batch(uuid, uuid, jsonb),
  public.my_page_proposals(uuid),
  public.withdraw_page_proposal(uuid, integer),
  public.answer_page_proposal(uuid, integer, uuid, text),
  public.decide_page_proposal(uuid, integer, text, text),
  public.pop_media_cleanup_paths(integer),
  public.mark_media_cleanup_done(bigint[]),
  public.record_public_revision(uuid, text, text, uuid, timestamptz),
  public.admin_page_proposals(text)
to authenticated;
