-- Lot B des retours de production du 03/12 : refuser une invitation, quitter une école.
--
-- 1. REFUSER : le destinataire d'une invitation en attente (son adresse CONFIRMÉE, comme pour accepter) la clôt lui-même, sans
--    justification. Nouvel état `refusee` (`closed_by` = le compte qui refuse). Par l'identifiant lu dans « Mon compte »
--    (`decline_my_school_invitation`) ou par le lien de secours (`decline_school_invitation`). Rejouable : un double appui
--    rend `refusee` sans rien réécrire. Une invitation refusée ne s'accepte plus (PT410), ne se relance plus, ne reçoit plus
--    de courrier. Refuser et accepter en même temps : l'invitation est verrouillée, un seul geste gagne.
-- 2. QUITTER : le titulaire retire en une fois TOUS ses mandats ouverts (actifs ou suspendus) d'un établissement
--    (`leave_school`, décision du fondateur du 03/12). Un mandat retiré ne se rouvre jamais en place : revenir demande une
--    invitation valable et une nouvelle acceptation. Une invitation déjà acceptée ou refusée ne rouvre rien. Les propositions
--    déjà envoyées continuent leur relecture, comme après un retrait par l'administration (rien ne les touche ici). Rejouable :
--    une fois parti, le même appel rend le même résultat (`already_left`) ; sans aucun accès passé, PT404.
-- 3. LE DERNIER RESPONSABLE PEUT PARTIR (fondateur, 03/12) : s'il ne reste aucun mandat « responsable » actif dans
--    l'établissement, l'école est signalée à NTanova (`prive.school_takeovers`), visible dans l'administration, qui vérifie le
--    prochain contact. Le signalement se clôt quand un mandat « responsable » s'ouvre ou se rétablit (une invitation vérifiée,
--    acceptée) ou par une note de l'administration (`close_school_takeover`).
-- 4. LE JOURNAL : `invitation_refusee` (le compte qui refuse), `mandat_quitte` (un par mandat, avec son site), `ecole_a_reprendre`
--    et `ecole_reprise`. Auteur, moment et périmètre, comme les autres décisions.
--
-- Additive : aucune fonction ne change de signature ; les nouvelles sont données à `authenticated` seulement, gardées par
-- l'identité (et l'adresse confirmée pour l'invitation). La restauration (`outils/restauration/`) n'a rien à changer : elle retire
-- tous les mandats et n'annule que les invitations en attente ; une invitation refusée le reste.
-- Retour arrière : `supabase/retours/20261203230000_refus_et_depart_ecole.retour.sql`.

-- 1. Les états ----------------------------------------------------------------------------------------------------------------

alter domain public.statut_invitation drop constraint statut_invitation_check;
alter domain public.statut_invitation add constraint statut_invitation_check
  check (value in ('en_attente', 'acceptee', 'annulee', 'expiree', 'refusee')) not valid;

alter table prive.school_invitations drop constraint school_invitations_fermee;
alter table prive.school_invitations add constraint school_invitations_fermee
  check ((status in ('annulee', 'expiree', 'refusee')) = (closed_at is not null));
-- Un refus a toujours son auteur : le destinataire.
alter table prive.school_invitations add constraint school_invitations_refusee
  check (status <> 'refusee' or closed_by is not null);

alter table prive.journal_mandats drop constraint journal_mandats_action_check;
alter table prive.journal_mandats add constraint journal_mandats_action_check check (action in (
  'invitation_creee', 'invitation_acceptee', 'invitation_annulee', 'invitation_expiree', 'invitation_refusee',
  'mandat_ouvert', 'mandat_suspendu', 'mandat_retabli', 'mandat_retire', 'mandat_quitte',
  'ecole_a_reprendre', 'ecole_reprise'
));
create index journal_mandats_departs on prive.journal_mandats (account_id, institution_id) where action = 'mandat_quitte';

-- 2. Les écoles à reprendre ---------------------------------------------------------------------------------------------------

create table prive.school_takeovers (
  id uuid primary key default gen_random_uuid(),
  institution_id uuid not null,
  institution_name text not null,
  -- Le compte parti en dernier : un compte, jamais une adresse.
  left_by uuid not null,
  signaled_at timestamptz not null default now(),
  resolved_at timestamptz,
  resolved_by uuid,
  resolution text check (resolution in ('nouveau_responsable', 'note_administration')),
  resolution_note text check (char_length(resolution_note) <= 500),
  constraint school_takeovers_issue check ((resolved_at is null) = (resolution is null)),
  constraint school_takeovers_note check (resolution is distinct from 'note_administration' or resolution_note is not null)
);
comment on table prive.school_takeovers is
  'Les écoles dont le dernier responsable est parti de lui-même (lot B, 03/12) : NTanova reprend et vérifie le prochain contact. Une ligne ouverte par établissement.';
create unique index school_takeovers_une_ouverte on prive.school_takeovers (institution_id) where resolved_at is null;
alter table prive.school_takeovers enable row level security;
revoke all on table prive.school_takeovers from public, anon, authenticated, service_role;
create trigger historique_garde before delete on prive.school_takeovers
  for each row execute function prive.historique_des_mandats_garde();
create trigger historique_garde_vidage before truncate on prive.school_takeovers
  for each statement execute function prive.historique_des_mandats_garde();

-- Une ligne du journal pour un signalement ou sa clôture : l'établissement, rôle « responsable » (celui qui manque).
create function prive.journal_reprise(p_institution uuid, p_nom text, p_action text, p_compte uuid, p_motif text)
returns void language sql volatile set search_path = '' as $$
  insert into prive.journal_mandats (action, actor, account_id, institution_id, institution_name, role, reason)
  values (p_action, public.current_user_id(), p_compte, p_institution,
          coalesce((select i.name from public.institutions i where i.id = p_institution), p_nom), 'responsable',
          left(p_motif, 500));
$$;

-- Un mandat « responsable » qui s'ouvre ou se rétablit clôt le signalement : NTanova a vérifié ce contact avant de l'inviter
-- (ou de le rétablir).
create function prive.reprise_par_un_responsable() returns trigger
language plpgsql security definer set search_path = '' as $$
declare
  v_reprise prive.school_takeovers;
begin
  if new.role <> 'responsable' or new.status <> 'actif' or (tg_op = 'UPDATE' and old.status = 'actif') then
    return null;
  end if;
  update prive.school_takeovers t
  set resolved_at = now(), resolved_by = public.current_user_id(), resolution = 'nouveau_responsable'
  where t.institution_id = new.institution_id and t.resolved_at is null
  returning t.* into v_reprise;
  if found then
    perform prive.journal_reprise(v_reprise.institution_id, v_reprise.institution_name, 'ecole_reprise', new.account_id,
                                  'nouveau responsable');
  end if;
  return null;
end;
$$;
create trigger reprise_par_un_responsable after insert or update of status on public.school_memberships
  for each row execute function prive.reprise_par_un_responsable();

-- 3. Le journal dit le refus et le départ ---------------------------------------------------------------------------------------

create or replace function prive.invitation_au_journal() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  if tg_op = 'UPDATE' and new.status = old.status then
    return null;
  end if;
  insert into prive.journal_mandats (action, actor, account_id, membership_id, invitation_id, institution_id,
                                     institution_name, campus_id, campus_name, role, reason, details)
  values (
    case when tg_op = 'INSERT' then 'invitation_creee'
         when new.status = 'acceptee' then 'invitation_acceptee'
         when new.status = 'annulee' then 'invitation_annulee'
         when new.status = 'refusee' then 'invitation_refusee'
         else 'invitation_expiree' end,
    public.current_user_id(),
    case when new.status = 'refusee' then new.closed_by else new.accepted_by end,
    new.membership_id, new.id, new.institution_id,
    coalesce((select i.name from public.institutions i where i.id = new.institution_id), new.institution_name),
    new.campus_id,
    case when new.campus_id is not null then coalesce(
      (select coalesce(nullif(btrim(c.label), ''), c.slug::text) from public.campuses c where c.id = new.campus_id),
      new.campus_name) end,
    new.role, new.close_reason,
    case when tg_op = 'INSERT' then jsonb_build_object(
      'canal', new.verified_channel, 'verifie_le', new.verified_at, 'fonction', new.verified_function,
      'expire_le', new.expires_at)
    else '{}'::jsonb end
  );
  return null;
end;
$$;

-- Le corps du lot 1, plus une action : un retrait posé par `leave_school` (détail `geste` = `depart`) s'écrit `mandat_quitte`.
create or replace function prive.mandat_au_journal() returns trigger
language plpgsql security definer set search_path = '' as $$
declare
  v_details jsonb := coalesce(nullif(current_setting('ntanova.details_mandat', true), '')::jsonb, '{}'::jsonb);
  v_invitation prive.school_invitations;
begin
  if tg_op = 'UPDATE' and new.status = old.status then
    return null;
  end if;
  if tg_op = 'INSERT' and new.invitation_id is not null then
    select * into v_invitation from prive.school_invitations i where i.id = new.invitation_id;
    v_details := v_details || jsonb_build_object(
      'canal', v_invitation.verified_channel, 'verifie_le', v_invitation.verified_at,
      'fonction', v_invitation.verified_function, 'invite_par', v_invitation.created_by);
  elsif tg_op = 'INSERT' and new.reopened_from is not null then
    v_details := v_details || jsonb_build_object('rouvert_de', new.reopened_from);
  end if;
  insert into prive.journal_mandats (action, actor, account_id, membership_id, invitation_id, institution_id,
                                     institution_name, campus_id, campus_name, role, reason, details)
  values (
    case when tg_op = 'INSERT' then 'mandat_ouvert'
         when new.status = 'suspendu' then 'mandat_suspendu'
         when new.status = 'actif' then 'mandat_retabli'
         when v_details ->> 'geste' = 'depart' and new.account_id = public.current_user_id() then 'mandat_quitte'
         else 'mandat_retire' end,
    public.current_user_id(), new.account_id, new.id, new.invitation_id, new.institution_id,
    coalesce((select i.name from public.institutions i where i.id = new.institution_id), new.institution_name),
    new.campus_id,
    case when new.campus_id is not null then coalesce(
      (select coalesce(nullif(btrim(c.label), ''), c.slug::text) from public.campuses c where c.id = new.campus_id),
      new.campus_name) end,
    new.role, left(nullif(current_setting('ntanova.motif_mandat', true), ''), 500), v_details
  );
  return null;
end;
$$;

-- 4. Accepter : une invitation refusée ne s'accepte plus ----------------------------------------------------------------------

create or replace function prive.controler_invitation(p_invitation prive.school_invitations, p_compte uuid,
                                                      out email text, out google_sub text)
language plpgsql stable set search_path = '' as $$
begin
  if p_invitation.status = 'acceptee' then
    raise exception 'Cette invitation a déjà servi.' using errcode = '42501';
  elsif p_invitation.status = 'annulee' then
    raise exception 'Cette invitation a été annulée.' using errcode = 'PT410';
  elsif p_invitation.status = 'refusee' then
    raise exception 'Cette invitation a été refusée : demandez-en une nouvelle à NTanova.' using errcode = 'PT410';
  elsif p_invitation.status = 'expiree' or p_invitation.expires_at <= now() then
    raise exception 'Cette invitation a expiré : demandez-en une nouvelle à NTanova.' using errcode = 'PT410';
  end if;
  select a.email, a.google_sub into email, google_sub from prive.adresse_confirmee(p_compte) a;
  if email is null then
    raise exception 'Votre adresse de connexion n''est pas confirmée : l''invitation ne peut pas être vérifiée.'
      using errcode = '42501';
  end if;
  if email <> p_invitation.email then
    raise exception 'Cette invitation est nominative : connectez-vous avec l''adresse qui l''a reçue.' using errcode = '42501';
  end if;
end;
$$;

-- 5. Refuser --------------------------------------------------------------------------------------------------------------------

-- Le corps commun aux deux chemins. L'invitation est verrouillée : une acceptation simultanée attend, puis lit `refusee`
-- (PT410) ; ou elle passe d'abord, et le refus lit `acceptee` (PT409 : on quitte l'école, on ne refuse plus).
create function prive.refuser_invitation(p_id uuid, p_compte uuid) returns public.statut_invitation
language plpgsql volatile set search_path = '' as $$
declare
  v_invitation prive.school_invitations;
begin
  select * into v_invitation from prive.school_invitations i where i.id = p_id for update;
  if not found then
    raise exception 'Ce lien d''invitation n''existe pas.' using errcode = 'PT404';
  end if;
  if v_invitation.status = 'refusee' and v_invitation.closed_by = p_compte then
    return 'refusee';
  end if;
  if v_invitation.status = 'acceptee' and v_invitation.accepted_by = p_compte then
    raise exception 'Vous avez déjà accepté cette invitation : pour rendre cet accès, quittez l''école.' using errcode = 'PT409';
  end if;
  -- L'état, l'échéance, puis l'adresse confirmée : les refus de l'acceptation.
  perform prive.controler_invitation(v_invitation, p_compte);
  update prive.school_invitations i
  set status = 'refusee', closed_at = now(), closed_by = p_compte, close_reason = null
  where i.id = p_id;
  -- Un courrier pas encore parti ne part plus (le service le ferait aussi à son passage).
  update prive.school_invitation_mails m set state = 'sans_objet'
  where m.invitation_id = p_id and m.state = 'a_envoyer';
  return 'refusee';
end;
$$;

-- Par l'identifiant lu dans « Mon compte » : une invitation qui n'est pas à l'adresse confirmée du compte (ni refusée par lui)
-- n'existe pas pour lui.
create function public.decline_my_school_invitation(p_invitation uuid) returns public.statut_invitation
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_compte uuid := public.current_user_id();
  v_email text;
begin
  if v_compte is null then
    raise exception 'Connectez-vous d''abord.' using errcode = '42501';
  end if;
  select a.email into v_email from prive.adresse_confirmee(v_compte) a;
  if not exists (select 1 from prive.school_invitations i
                 where i.id = p_invitation
                   and (i.email = v_email or i.accepted_by = v_compte or (i.status = 'refusee' and i.closed_by = v_compte))) then
    raise exception 'Cette invitation n''existe pas pour ce compte.' using errcode = 'PT404';
  end if;
  return prive.refuser_invitation(p_invitation, v_compte);
end;
$$;

-- Par le lien de secours (jeton) : les mêmes refus que son aperçu et son acceptation.
create function public.decline_school_invitation(p_token text) returns public.statut_invitation
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_compte uuid := public.current_user_id();
  v_id uuid;
begin
  if v_compte is null then
    raise exception 'Connectez-vous d''abord.' using errcode = '42501';
  end if;
  if p_token is null or p_token !~ '^[0-9a-f]{64}$' then
    raise exception 'Ce lien d''invitation n''existe pas.' using errcode = 'PT404';
  end if;
  select i.id into v_id from prive.school_invitations i where i.token_hash = sha256(convert_to(p_token, 'UTF8'));
  if v_id is null then
    raise exception 'Ce lien d''invitation n''existe pas.' using errcode = 'PT404';
  end if;
  return prive.refuser_invitation(v_id, v_compte);
end;
$$;

-- 6. Quitter une école ----------------------------------------------------------------------------------------------------------

create function public.leave_school(p_institution uuid)
returns table (institution_id uuid, institution_name text, memberships_closed integer, already_left boolean,
               takeover boolean)
language plpgsql volatile security definer set search_path = '' as $$
#variable_conflict use_column
declare
  v_compte uuid := public.current_user_id();
  v_nom text;
  v_ouverts integer;
  v_responsable boolean;
  v_fermes integer := 0;
  v_reprise boolean := false;
begin
  if v_compte is null then
    raise exception 'Connectez-vous d''abord.' using errcode = '42501';
  end if;
  if p_institution is null then
    raise exception 'Dire l''établissement.' using errcode = '22023';
  end if;
  -- Deux départs de la même école passent l'un après l'autre : « dernier responsable » se décide sur l'état réel.
  perform pg_advisory_xact_lock(25402, hashtext(p_institution::text));
  select count(*)::integer, coalesce(bool_or(m.role = 'responsable'), false)
    into v_ouverts, v_responsable
  from public.school_memberships m
  where m.account_id = v_compte and m.institution_id = p_institution and m.status in ('actif', 'suspendu');

  if v_ouverts = 0 then
    -- Déjà parti (un double appui, une réponse perdue) : le même résultat. Jamais d'accès ici : introuvable.
    select j.institution_name into v_nom from prive.journal_mandats j
    where j.action = 'mandat_quitte' and j.account_id = v_compte and j.institution_id = p_institution
    order by j.at desc, j.id desc limit 1;
    if v_nom is null then
      raise exception 'Aucun accès à cette école pour ce compte.' using errcode = 'PT404';
    end if;
    return query
    select p_institution, coalesce((select i.name from public.institutions i where i.id = p_institution), v_nom), 0, true,
           exists (select 1 from prive.school_takeovers t
                   where t.institution_id = p_institution and t.resolved_at is null and t.left_by = v_compte);
    return;
  end if;

  perform prive.motif_mandat('quitté par le titulaire', jsonb_build_object('geste', 'depart'));
  update public.school_memberships m set status = 'retire'
  where m.account_id = v_compte and m.institution_id = p_institution and m.status in ('actif', 'suspendu');
  get diagnostics v_fermes = row_count;
  perform prive.motif_mandat(null, null);

  select coalesce(i.name, (select m.institution_name from public.school_memberships m
                           where m.account_id = v_compte and m.institution_id = p_institution
                           order by m.granted_at desc limit 1))
    into v_nom
  from (select 1) x left join public.institutions i on i.id = p_institution;

  -- Le dernier responsable est parti : l'école est signalée à NTanova (décision du fondateur, 03/12). Pas de blocage.
  if v_responsable and not exists (
    select 1 from public.school_memberships m
    where m.institution_id = p_institution and m.role = 'responsable' and m.status = 'actif'
  ) then
    v_reprise := true;
    insert into prive.school_takeovers (institution_id, institution_name, left_by)
    values (p_institution, v_nom, v_compte)
    on conflict (institution_id) where resolved_at is null do nothing;
    if found then
      perform prive.journal_reprise(p_institution, v_nom, 'ecole_a_reprendre', v_compte, 'dernier responsable parti');
    end if;
  end if;

  return query select p_institution, v_nom, v_fermes, false, v_reprise;
end;
$$;

-- 7. L'administration : les écoles à reprendre ---------------------------------------------------------------------------------

-- Les signalements ouverts, avec un site actif de l'établissement (pour ouvrir sa fiche) et le nom du compte parti.
create function public.school_takeovers(p_institution uuid default null)
returns table (institution_id uuid, institution_name text, campus_id uuid, signaled_at timestamptz, left_by uuid,
               left_by_name text)
language plpgsql stable security definer set search_path = '' as $$
#variable_conflict use_column
begin
  perform public.exiger_admin_session();
  return query
  select t.institution_id, coalesce(i.name, t.institution_name),
         (select c.id from public.campuses c
          where c.institution_id = t.institution_id and c.trashed_at is null and c.publication <> 'retiree'
          order by c.created_at, c.id limit 1),
         t.signaled_at, t.left_by, p.display_name
  from prive.school_takeovers t
  left join public.institutions i on i.id = t.institution_id
  left join public.profiles p on p.id = t.left_by
  where t.resolved_at is null and (p_institution is null or t.institution_id = p_institution)
  order by t.signaled_at, t.id;
end;
$$;

-- NTanova a repris l'école autrement qu'en invitant un responsable (l'école a fermé, un autre canal) : une note, toujours.
-- Rend vrai si un signalement était ouvert ; rejouable.
create function public.close_school_takeover(p_institution uuid, p_note text) returns boolean
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_note text := btrim(coalesce(p_note, ''));
  v_reprise prive.school_takeovers;
begin
  perform public.exiger_admin_session();
  if char_length(v_note) not between 3 and 500 then
    raise exception 'Dire comment l''école a été reprise (3 à 500 caractères).' using errcode = '22023';
  end if;
  update prive.school_takeovers t
  set resolved_at = now(), resolved_by = public.current_user_id(), resolution = 'note_administration', resolution_note = v_note
  where t.institution_id = p_institution and t.resolved_at is null
  returning t.* into v_reprise;
  if not found then
    return false;
  end if;
  perform prive.journal_reprise(v_reprise.institution_id, v_reprise.institution_name, 'ecole_reprise', null, v_note);
  return true;
end;
$$;

-- 8. Les droits -----------------------------------------------------------------------------------------------------------------

revoke all on function
  prive.journal_reprise(uuid, text, text, uuid, text), prive.reprise_par_un_responsable(),
  prive.refuser_invitation(uuid, uuid), prive.invitation_au_journal(), prive.mandat_au_journal(),
  prive.controler_invitation(prive.school_invitations, uuid),
  public.decline_my_school_invitation(uuid), public.decline_school_invitation(text), public.leave_school(uuid),
  public.school_takeovers(uuid), public.close_school_takeover(uuid, text)
from public, anon, authenticated, service_role;
grant execute on function
  public.decline_my_school_invitation(uuid), public.decline_school_invitation(text), public.leave_school(uuid),
  public.school_takeovers(uuid), public.close_school_takeover(uuid, text)
to authenticated;

comment on function public.decline_my_school_invitation(uuid) is
  'Le destinataire (adresse confirmée) refuse une invitation lue dans « Mon compte ». Rejouable ; refusée, elle ne s''accepte plus.';
comment on function public.decline_school_invitation(text) is
  'Le destinataire refuse une invitation par le lien de secours. Mêmes refus que l''aperçu et l''acceptation.';
comment on function public.leave_school(uuid) is
  'Le titulaire retire tous ses mandats ouverts d''un établissement (suspendus compris). Rejouable. Dernier responsable parti : l''école est signalée à NTanova.';
comment on function public.school_takeovers(uuid) is
  'Administration : les écoles dont le dernier responsable est parti, à reprendre.';
comment on function public.close_school_takeover(uuid, text) is
  'Administration : clôt le signalement d''une école reprise autrement qu''en invitant un responsable, avec une note.';
