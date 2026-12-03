-- Lot D des retours du 03/12 : dire où en est une correction, et relever séparément les temps de sa mise en ligne.
--
-- Rien ne change pour l'école ni pour les états : `my_page_proposals` rend déjà ce que l'écran affiche. Cette migration
-- ajoute une seule donnée de mesure, interne : le moment de construction de la page servie, lu dans la fiche
-- (`data-construite-le`) par l'administration au moment du constat. Avec `submitted_at`, `accepted_at` et `online_at`, il
-- sépare trois temps : envoi → acceptation, acceptation → construction (l'attente du lancement), construction → constat.
-- Aucun délai n'est promis à l'école.
--
-- 1. `prive.page_proposals.online_built_at` : écrit avec « en ligne » seulement, comme `online_at`.
-- 2. `prive.constats_publication.built_at` : chaque constat garde ce qu'il a lu.
-- 3. `record_public_revision` reçoit `p_built_at` (facultatif : un appel d'avant ce lot, à quatre paramètres, reste valable).
--    Une date à plus de dix minutes dans l'avenir est refusée (`22023`).
-- 4. `admin_page_proposals` rend `online_built_at` en dernière colonne (même définition sinon).
--
-- Additive : le code d'avant fonctionne sur cette base. Le code de ce lot l'exige (paramètre `p_built_at`) : appliquer la
-- migration avant de mettre ce code en ligne.
-- Retour arrière : `supabase/retours/20261204100000_suivi_mise_en_ligne.retour.sql`.

alter table prive.page_proposals add column online_built_at timestamptz;
comment on column prive.page_proposals.online_built_at is
  'Le moment de construction de la page servie, lu dans la fiche au constat qui a mis la proposition en ligne ; mesure interne, nul s''il manquait.';

alter table prive.constats_publication add column built_at timestamptz;
comment on column prive.constats_publication.built_at is
  'Le moment de construction lu dans la page servie (`data-construite-le`) ; nul si la page n''en portait pas.';

-- 1. La garde des états : `online_built_at` s'écrit avec la mise en ligne, comme `online_at` (même définition sinon). ----------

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

-- 2. Le constat, avec le moment de construction lu (même définition sinon). -----------------------------------------------

drop function public.record_public_revision(uuid, text, text, uuid);
create function public.record_public_revision(p_campus uuid, p_rubric text, p_url text, p_revision_seen uuid,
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

-- 3. La file de l'administration, avec le moment de construction (même définition sinon). -----------------------------------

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

-- 4. Les droits d'exécution --------------------------------------------------------------------------------------------------

revoke all on function public.admin_page_proposals(text), public.record_public_revision(uuid, text, text, uuid, timestamptz)
from public, anon, authenticated, service_role;
grant execute on function public.admin_page_proposals(text), public.record_public_revision(uuid, text, text, uuid, timestamptz)
to authenticated;

comment on function public.record_public_revision(uuid, text, text, uuid, timestamptz) is
  'Administration : constater la révision servie à l''URL publique d''un site (et le moment de construction lu) ; met en ligne ou dit remplacées les propositions acceptées.';
