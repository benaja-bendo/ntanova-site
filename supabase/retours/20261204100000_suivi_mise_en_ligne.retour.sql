-- Retour arrière de `20261204100000_suivi_mise_en_ligne.sql` (lot D des retours du 03/12). Hors du dossier des migrations :
-- à la main, sur ordre, après une sauvegarde, puis
--   pnpm exec supabase migration repair --status reverted 20261204100000 --linked
--
-- Il retire le moment de construction lu au constat (`online_built_at`, `built_at`) et remet les fonctions d'avant. Les
-- états et les dates des propositions ne changent pas. Le script REFUSE si un moment de construction est gardé, sauf si on
-- le dit après en avoir gardé la trace hors de la base :
--   select id, online_at, online_built_at from prive.page_proposals where online_built_at is not null;
--   select id, at, campus_id, built_at from prive.constats_publication where built_at is not null;
-- puis, dans la même exécution que ce script, juste avant lui :
--   set ntanova.retour_suivi_avec_mesures = 'oui';
-- `constats_publication` est immuable (`historique_garde`) : la colonne est retirée sans réécrire de ligne.
-- Le code doit revenir à la version d'avant cette migration, qui n'envoie pas `p_built_at`.

begin;

do $$
begin
  if not exists (select 1 from information_schema.columns
                 where table_schema = 'prive' and table_name = 'page_proposals' and column_name = 'online_built_at') then
    raise exception 'Le moment de construction est introuvable : retour refusé. Vérifier l''état de la base avant tout retour.';
  end if;
  if (exists (select 1 from prive.page_proposals where online_built_at is not null)
      or exists (select 1 from prive.constats_publication where built_at is not null))
     and coalesce(current_setting('ntanova.retour_suivi_avec_mesures', true), '') <> 'oui' then
    raise exception 'Des moments de construction sont gardés : les garder hors de la base, puis le dire (en-tête du script).';
  end if;
end;
$$;

drop function public.record_public_revision(uuid, text, text, uuid, timestamptz);
drop function public.admin_page_proposals(text);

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

alter table prive.page_proposals drop column online_built_at;
alter table prive.constats_publication drop column built_at;

revoke all on function public.admin_page_proposals(text), public.record_public_revision(uuid, text, text, uuid)
from public, anon, authenticated, service_role;
grant execute on function public.admin_page_proposals(text), public.record_public_revision(uuid, text, text, uuid)
to authenticated;
comment on function public.record_public_revision(uuid, text, text, uuid) is
  'Administration : constater la révision servie à l''URL publique d''un site ; met en ligne ou dit remplacées les propositions acceptées.';

commit;
