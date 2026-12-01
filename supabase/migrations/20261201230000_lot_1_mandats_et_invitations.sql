-- Lot 1 SaaS, deuxième étape (ticket 254) : les mandats d'école et l'invitation nominative.
--
-- 1. Un MANDAT relie un compte (son profil), un rôle et un périmètre : un établissement, et un site quand le droit est
--    limité à ce site. Un site vide est une portée établissement, toujours demandée explicitement. La base vérifie que le
--    site appartient à l'établissement, qu'un rôle limité à un site (« tient la page ») en désigne un, et qu'un même
--    mandat n'est ouvert qu'une fois, portée établissement comprise (index unique `nulls not distinct`).
-- 2. Une INVITATION nominative : NTanova vérifie auprès de l'établissement qui la direction désigne (rappel par un canal
--    de l'école obtenu indépendamment, rencontre sur place, désignation écrite dont l'origine est vérifiée), puis remet un
--    lien à usage unique, lié à l'adresse de connexion vérifiée et au périmètre. Il expire et s'annule. Seul le compte dont
--    l'adresse CONFIRMÉE est celle invitée le consomme, une fois ; consommer et ouvrir le mandat sont une seule opération.
--    La base ne garde que l'empreinte du jeton.
-- 3. L'invitation et le retrait passent par la garde d'administration existante (`exiger_admin_session`, donc `aal2`
--    quand le MFA est exigé). Suspendre, rétablir et retirer agissent dès l'appel suivant, session ouverte comprise : rien
--    n'est inscrit dans un jeton, chaque contrôle relit la table (`school_membership_allows`, `my_school_memberships`).
-- 4. Le périmètre suit le site. Rattacher un site à un autre établissement, le fusionner dans un autre ou le supprimer
--    retire, dans la même transaction, les mandats de ce site et annule ses invitations ; supprimer un établissement fait
--    de même pour les siens. Des déclencheurs sur `campuses` et `institutions` couvrent tous les chemins : fonctions
--    (`attach_campus_to_institution`, `merge_campuses`, `purge_campus`) et écriture directe de l'administration. Les
--    verrous de ligne ordonnent ces gestes avec l'acceptation d'une invitation : le site, puis l'invitation.
-- 5. La trace : chaque décision s'écrit dans `prive.journal_mandats` (qui, quand, quoi, pourquoi, avec les noms du moment),
--    lisible même quand l'établissement a disparu. Mandats, invitations et journal ne s'effacent pas ; un mandat retiré ne
--    se rouvre jamais en place.
-- La gestion des sites par l'administration (`peut_gerer_site`) ne s'ouvre PAS aux mandats : l'école proposera par ses
-- propres fonctions, relues par NTanova (lot 2). Retour arrière : `supabase/retours/`.
-- Les refus que l'API rend portent un statut lisible : `42501` (403), `22023` (400), `23505` (409), et `PT404`, `PT409`,
-- `PT410` (introuvable, état qui ne le permet pas, invitation expirée ou annulée) ; `P0002` et `55000` sortiraient en 500
-- illisible.

-- 1. Les listes ----------------------------------------------------------------------------------------------------------

-- « Responsable » et « Tient la page » (P11, mots encore à confirmer : seuls les libellés changeraient).
create domain public.role_ecole as text check (value in ('responsable', 'tient_la_page'));
create domain public.statut_mandat as text check (value in ('actif', 'suspendu', 'retire'));
create domain public.statut_invitation as text check (value in ('en_attente', 'acceptee', 'annulee', 'expiree'));
-- Comment NTanova a vérifié la désignation (P12) : un rappel par un canal de l'établissement obtenu indépendamment de la
-- demande, une rencontre sur place, une désignation écrite dont l'origine est vérifiée ; « autre » se décrit en note.
create domain public.canal_verification as text check (value in ('appel', 'sur_place', 'ecrit', 'autre'));

-- 2. Les tables ----------------------------------------------------------------------------------------------------------

create table prive.school_invitations (
  id uuid primary key default gen_random_uuid(),
  token_hash bytea not null unique check (octet_length(token_hash) = 32),
  email text not null check (
    email = lower(btrim(email)) and char_length(email) <= 254 and email ~ '^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$'
  ),
  institution_id uuid not null,
  campus_id uuid,
  role public.role_ecole not null,
  institution_name text not null,
  campus_name text,
  status public.statut_invitation not null default 'en_attente',
  verified_channel public.canal_verification not null,
  verified_at timestamptz not null,
  verified_function text not null check (verified_function = btrim(verified_function) and char_length(verified_function) between 2 and 80),
  verification_note text check (char_length(verification_note) <= 500),
  created_by uuid,
  created_at timestamptz not null default now(),
  expires_at timestamptz not null,
  accepted_at timestamptz,
  accepted_by uuid,
  accepted_google_sub text,
  membership_id uuid,
  closed_at timestamptz,
  closed_by uuid,
  close_reason text check (char_length(close_reason) <= 500),
  constraint school_invitations_site check (role <> 'tient_la_page' or campus_id is not null),
  constraint school_invitations_noms check ((campus_id is null) = (campus_name is null)),
  constraint school_invitations_dates check (expires_at > created_at and verified_at <= created_at + interval '5 minutes'),
  constraint school_invitations_autre check (verified_channel <> 'autre' or char_length(btrim(coalesce(verification_note, ''))) >= 3),
  constraint school_invitations_acceptee check (
    (status = 'acceptee') = (accepted_at is not null and accepted_by is not null and membership_id is not null)
  ),
  constraint school_invitations_fermee check ((status in ('annulee', 'expiree')) = (closed_at is not null))
);
comment on table prive.school_invitations is
  'Invitations nominatives à un mandat d''école (lot 1 SaaS) : l''adresse vérifiée, le périmètre, la vérification (canal, date, fonction notée), l''empreinte du jeton à usage unique. Aucune pièce d''identité.';
-- Une invitation ouverte par personne, périmètre et rôle (la portée établissement comprise).
create unique index school_invitations_une_ouverte on prive.school_invitations (email, institution_id, campus_id, role)
  nulls not distinct where status = 'en_attente';
create index school_invitations_par_site on prive.school_invitations (campus_id) where status = 'en_attente';
create index school_invitations_par_etablissement on prive.school_invitations (institution_id, created_at);

create table public.school_memberships (
  id uuid primary key default gen_random_uuid(),
  account_id uuid not null references public.profiles (id),
  institution_id uuid not null,
  campus_id uuid,
  role public.role_ecole not null,
  status public.statut_mandat not null default 'actif',
  institution_name text not null,
  campus_name text,
  invitation_id uuid references prive.school_invitations (id),
  reopened_from uuid references public.school_memberships (id),
  granted_at timestamptz not null default now(),
  status_changed_at timestamptz not null default now(),
  revoked_at timestamptz,
  constraint school_memberships_site check (role <> 'tient_la_page' or campus_id is not null),
  constraint school_memberships_noms check ((campus_id is null) = (campus_name is null)),
  constraint school_memberships_retrait check ((status = 'retire') = (revoked_at is not null)),
  constraint school_memberships_origine check (invitation_id is null or reopened_from is null)
);
comment on table public.school_memberships is
  'Mandats d''école (lot 1 SaaS) : un compte, un rôle, un établissement et, si le droit y est limité, un site. Sans clé vers les établissements et les sites : l''historique survit à leur suppression, les déclencheurs retirent les mandats qu''un changement de périmètre rendrait faux. Les noms sont ceux du moment de l''octroi.';
comment on column public.school_memberships.campus_id is
  'Le site auquel le mandat est limité ; vide : portée établissement, accordée explicitement.';
comment on column public.school_memberships.reopened_from is
  'Le mandat d''avant une restauration, rouvert sur preuve (outils/restauration/rouvrir-un-acces.sql).';
-- Un même mandat n'est ouvert (actif ou suspendu) qu'une fois, portée établissement comprise.
create unique index school_memberships_un_seul_ouvert on public.school_memberships (account_id, institution_id, campus_id, role)
  nulls not distinct where status in ('actif', 'suspendu');
create unique index school_memberships_une_invitation on public.school_memberships (invitation_id) where invitation_id is not null;
create index school_memberships_par_compte on public.school_memberships (account_id);
create index school_memberships_par_site on public.school_memberships (campus_id) where status <> 'retire';
create index school_memberships_par_etablissement on public.school_memberships (institution_id) where status <> 'retire';

alter table prive.school_invitations
  add constraint school_invitations_mandat_fkey foreign key (membership_id) references public.school_memberships (id);

-- Sans clé étrangère : le journal survit à tout. Il ne garde ni l'adresse invitée ni le jeton.
create table prive.journal_mandats (
  id bigint generated always as identity primary key,
  at timestamptz not null default now(),
  action text not null check (action in (
    'invitation_creee', 'invitation_acceptee', 'invitation_annulee', 'invitation_expiree',
    'mandat_ouvert', 'mandat_suspendu', 'mandat_retabli', 'mandat_retire'
  )),
  actor uuid,
  account_id uuid,
  membership_id uuid,
  invitation_id uuid,
  institution_id uuid not null,
  institution_name text not null,
  campus_id uuid,
  campus_name text,
  role public.role_ecole not null,
  reason text check (char_length(reason) <= 500),
  details jsonb not null default '{}'::jsonb check (jsonb_typeof(details) = 'object')
);
comment on table prive.journal_mandats is
  'Les décisions sur les mandats d''école : qui (actor : l''administration, la personne qui accepte ; vide : maintenance SQL ou restauration), quand, quoi, pourquoi, et les noms du moment.';
create index journal_mandats_par_site on prive.journal_mandats (campus_id, at);
create index journal_mandats_par_etablissement on prive.journal_mandats (institution_id, at);
create index journal_mandats_par_compte on prive.journal_mandats (account_id, at);

alter table public.school_memberships enable row level security;
alter table prive.school_invitations enable row level security;
alter table prive.journal_mandats enable row level security;
create policy "Chacun lit ses mandats ; l'administration, tous" on public.school_memberships
  for select to authenticated
  using (account_id = (select public.current_user_id()) or (select public.est_admin()));
revoke all on table public.school_memberships, prive.school_invitations, prive.journal_mandats
  from public, anon, authenticated, service_role;
revoke all on sequence prive.journal_mandats_id_seq from public, anon, authenticated, service_role;
grant select on table public.school_memberships to authenticated;

-- 3. Le périmètre et l'historique, gardés par la base --------------------------------------------------------------------

-- Le périmètre d'un mandat ou d'une invitation, verrouillé jusqu'à la fin de la transaction (`for share`) : un
-- rattachement, une fusion ou une suppression du même site ou établissement attend, ou a déjà eu lieu et se voit. Rend
-- les noms du moment. Refuse un site d'un autre établissement, à la corbeille ou retiré.
create function prive.verrouiller_perimetre(p_institution uuid, p_campus uuid, out institution_name text, out campus_name text)
language plpgsql volatile set search_path = '' as $$
begin
  if p_campus is not null then
    select i.name, coalesce(nullif(btrim(c.label), ''), c.slug::text) into institution_name, campus_name
    from public.campuses c join public.institutions i on i.id = c.institution_id
    where c.id = p_campus and c.institution_id = p_institution and c.trashed_at is null and c.publication <> 'retiree'
    for share of c;
    if not found then
      raise exception 'Ce site n''est pas, ou plus, un site actif de cet établissement.' using errcode = '22023';
    end if;
  else
    select i.name into institution_name from public.institutions i where i.id = p_institution for share;
    if not found then
      raise exception 'Établissement introuvable.' using errcode = 'PT404';
    end if;
  end if;
end;
$$;

-- Le motif et le détail du prochain changement d'état, pour le journal (valables jusqu'à la fin de la transaction ;
-- chaque geste les pose, puis les efface).
create function prive.motif_mandat(p_motif text, p_details jsonb) returns void
language plpgsql volatile set search_path = '' as $$
begin
  perform set_config('ntanova.motif_mandat', coalesce(p_motif, ''), true);
  perform set_config('ntanova.details_mandat', coalesce(p_details, '{}'::jsonb)::text, true);
end;
$$;

create function prive.mandat_avant_ecriture() returns trigger
language plpgsql security definer set search_path = '' as $$
declare
  v_noms record;
begin
  if tg_op = 'INSERT' then
    if new.status is distinct from 'actif' or new.revoked_at is not null then
      raise exception 'Un mandat s''ouvre actif.' using errcode = '22023';
    end if;
    select * into v_noms from prive.verrouiller_perimetre(new.institution_id, new.campus_id);
    new.institution_name := v_noms.institution_name;
    new.campus_name := v_noms.campus_name;
    new.granted_at := now();
    new.status_changed_at := now();
    return new;
  end if;
  -- Seul l'état change, dans un sens permis : le reste est l'historique.
  if (new.id, new.account_id, new.institution_id, new.campus_id, new.role, new.institution_name, new.campus_name,
      new.invitation_id, new.reopened_from, new.granted_at)
     is distinct from
     (old.id, old.account_id, old.institution_id, old.campus_id, old.role, old.institution_name, old.campus_name,
      old.invitation_id, old.reopened_from, old.granted_at) then
    raise exception 'Un mandat ne change que d''état : son compte, son périmètre et son origine restent.' using errcode = '42501';
  end if;
  if new.status = old.status then
    new.status_changed_at := old.status_changed_at;
    new.revoked_at := old.revoked_at;
    return new;
  end if;
  if old.status = 'retire' then
    raise exception 'Un mandat retiré ne se rouvre pas : une nouvelle invitation, ou la reprise après restauration.'
      using errcode = '42501';
  end if;
  if new.status = 'actif' then
    perform prive.verrouiller_perimetre(new.institution_id, new.campus_id);
  end if;
  new.status_changed_at := now();
  new.revoked_at := case when new.status = 'retire' then now() end;
  return new;
end;
$$;
create trigger mandat_avant_ecriture before insert or update on public.school_memberships
  for each row execute function prive.mandat_avant_ecriture();

create function prive.mandat_au_journal() returns trigger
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
create trigger mandat_au_journal after insert or update of status on public.school_memberships
  for each row execute function prive.mandat_au_journal();

create function prive.invitation_avant_ecriture() returns trigger
language plpgsql security definer set search_path = '' as $$
declare
  v_noms record;
begin
  if tg_op = 'INSERT' then
    if new.status is distinct from 'en_attente' or new.accepted_at is not null or new.membership_id is not null
       or new.closed_at is not null then
      raise exception 'Une invitation naît en attente.' using errcode = '22023';
    end if;
    select * into v_noms from prive.verrouiller_perimetre(new.institution_id, new.campus_id);
    new.institution_name := v_noms.institution_name;
    new.campus_name := v_noms.campus_name;
    return new;
  end if;
  if (new.id, new.token_hash, new.email, new.institution_id, new.campus_id, new.role, new.institution_name,
      new.campus_name, new.verified_channel, new.verified_at, new.verified_function, new.verification_note,
      new.created_by, new.created_at, new.expires_at)
     is distinct from
     (old.id, old.token_hash, old.email, old.institution_id, old.campus_id, old.role, old.institution_name,
      old.campus_name, old.verified_channel, old.verified_at, old.verified_function, old.verification_note,
      old.created_by, old.created_at, old.expires_at) then
    raise exception 'Une invitation ne change que d''état : sa personne, son périmètre et sa vérification restent.'
      using errcode = '42501';
  end if;
  if new.status = old.status then
    if (new.accepted_at, new.accepted_by, new.accepted_google_sub, new.membership_id, new.closed_at, new.closed_by,
        new.close_reason)
       is distinct from
       (old.accepted_at, old.accepted_by, old.accepted_google_sub, old.membership_id, old.closed_at, old.closed_by,
        old.close_reason) then
      raise exception 'Une invitation close ne se réécrit pas.' using errcode = '42501';
    end if;
    return new;
  end if;
  if old.status <> 'en_attente' then
    raise exception 'Cette invitation n''est plus en attente.' using errcode = '55000';
  end if;
  return new;
end;
$$;
create trigger invitation_avant_ecriture before insert or update on prive.school_invitations
  for each row execute function prive.invitation_avant_ecriture();

create function prive.invitation_au_journal() returns trigger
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
         else 'invitation_expiree' end,
    public.current_user_id(),
    new.accepted_by, new.membership_id, new.id, new.institution_id,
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
create trigger invitation_au_journal after insert or update of status on prive.school_invitations
  for each row execute function prive.invitation_au_journal();

-- L'historique ne s'efface ni ne se réécrit. Seule exception : la maintenance SQL qui le demande explicitement, dans sa
-- transaction (`set local ntanova.effacer_historique_des_mandats = 'oui'`), pour un effacement décidé et noté ailleurs
-- (ou le ménage d'un test sur la base locale).
create function prive.historique_des_mandats_garde() returns trigger
language plpgsql set search_path = '' as $$
begin
  if tg_op in ('DELETE', 'TRUNCATE') and prive.session_de_maintenance()
     and current_setting('ntanova.effacer_historique_des_mandats', true) = 'oui' then
    return old;
  end if;
  raise exception 'L''historique des mandats ne s''efface ni ne se réécrit.' using errcode = '42501';
end;
$$;
create trigger historique_garde before delete on public.school_memberships
  for each row execute function prive.historique_des_mandats_garde();
create trigger historique_garde_vidage before truncate on public.school_memberships
  for each statement execute function prive.historique_des_mandats_garde();
create trigger historique_garde before delete on prive.school_invitations
  for each row execute function prive.historique_des_mandats_garde();
create trigger historique_garde_vidage before truncate on prive.school_invitations
  for each statement execute function prive.historique_des_mandats_garde();
create trigger historique_garde before update or delete on prive.journal_mandats
  for each row execute function prive.historique_des_mandats_garde();
create trigger historique_garde_vidage before truncate on prive.journal_mandats
  for each statement execute function prive.historique_des_mandats_garde();

-- 4. Le périmètre suit le site ---------------------------------------------------------------------------------------------

-- Retire les mandats encore ouverts d'un site (ou, sans site, d'un établissement) et annule ses invitations en attente,
-- dans la transaction du geste qui change le périmètre.
create function prive.fermer_perimetre(p_institution uuid, p_campus uuid, p_motif text, p_details jsonb) returns void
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
end;
$$;

create function prive.perimetre_du_site() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  if tg_op = 'DELETE' then
    perform prive.fermer_perimetre(old.institution_id, old.id, 'site_supprime', '{}'::jsonb);
    return old;
  end if;
  if new.institution_id is distinct from old.institution_id then
    perform prive.fermer_perimetre(old.institution_id, old.id, 'site_rattache_ailleurs', jsonb_build_object(
      'de_etablissement', old.institution_id, 'vers_etablissement', new.institution_id,
      'vers_nom', (select i.name from public.institutions i where i.id = new.institution_id)));
  elsif old.replaced_by_campus_id is null and new.replaced_by_campus_id is not null then
    perform prive.fermer_perimetre(old.institution_id, old.id, 'site_fusionne',
      jsonb_build_object('dans_le_site', new.replaced_by_campus_id));
  end if;
  return new;
end;
$$;
create trigger mandats_du_site after update of institution_id, replaced_by_campus_id or delete on public.campuses
  for each row execute function prive.perimetre_du_site();

create function prive.perimetre_de_l_etablissement() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  perform prive.fermer_perimetre(old.id, null, 'etablissement_supprime', jsonb_build_object('nom', old.name));
  return old;
end;
$$;
create trigger mandats_de_l_etablissement after delete on public.institutions
  for each row execute function prive.perimetre_de_l_etablissement();

-- 5. L'adresse confirmée du compte connecté ------------------------------------------------------------------------------

-- Ce que le serveur d'identité confirme : l'adresse de connexion (vérifiée par Google, par un code, ou à la création
-- d'une identité d'essai) et le lien Google, lus chez lui au moment de l'acceptation. Sans serveur d'identité branché (un
-- PostgreSQL ordinaire) : aucune adresse vérifiable, et l'invitation est refusée.
create function prive.adresse_confirmee(p_compte uuid, out email text, out google_sub text)
language plpgsql stable set search_path = '' as $$
begin
  if to_regprocedure('supabase_layer.adresse_confirmee(uuid)') is null then
    return;
  end if;
  email := supabase_layer.adresse_confirmee(p_compte);
  if email is not null and to_regprocedure('supabase_layer.identite_du_compte(uuid)') is not null then
    select i.google_sub into google_sub from supabase_layer.identite_du_compte(p_compte) i;
  end if;
end;
$$;

-- 6. L'administration : inviter, annuler, suspendre, rétablir, retirer, relire --------------------------------------------

-- Invite une personne vérifiée auprès de l'établissement. Rend le jeton UNE fois (le lien qui le porte vient avec l'espace
-- école) ; la base n'en garde que l'empreinte. `p_scope` dit la portée : « site » avec un site, « etablissement » sans
-- site (jamais par défaut).
create function public.invite_school_member(
  p_institution uuid,
  p_campus uuid,
  p_scope text,
  p_role public.role_ecole,
  p_email text,
  p_channel public.canal_verification,
  p_verified_at timestamptz,
  p_function text,
  p_note text default null,
  p_valid_days integer default 7
) returns table (invitation_id uuid, token text, expires_at timestamptz)
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_email text := lower(btrim(coalesce(p_email, '')));
  v_fonction text := btrim(coalesce(p_function, ''));
  v_note text := nullif(btrim(coalesce(p_note, '')), '');
  v_jeton text;
  v_id uuid;
  v_expire timestamptz;
begin
  perform public.exiger_admin_session();
  if p_scope is null or p_scope not in ('site', 'etablissement') or (p_scope = 'site') <> (p_campus is not null) then
    raise exception 'Dire la portée : « site » avec un site, « etablissement » sans site.' using errcode = '22023';
  end if;
  if p_institution is null or p_role is null or p_channel is null or p_verified_at is null then
    raise exception 'L''établissement, le rôle, le canal et la date de la vérification sont nécessaires.' using errcode = '22023';
  end if;
  if p_role = 'tient_la_page' and p_campus is null then
    raise exception 'Tenir la page se fait sur un site : dire lequel.' using errcode = '22023';
  end if;
  if char_length(v_email) > 254 or v_email !~ '^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$' then
    raise exception 'Adresse de connexion invalide.' using errcode = '22023';
  end if;
  if char_length(v_fonction) not between 2 and 80 then
    raise exception 'Noter la fonction de la personne (2 à 80 caractères).' using errcode = '22023';
  end if;
  if char_length(v_note) > 500 or (p_channel = 'autre' and char_length(coalesce(v_note, '')) < 3) then
    raise exception 'Une note de 500 caractères au plus ; elle décrit le canal quand il est « autre ».' using errcode = '22023';
  end if;
  if p_verified_at > now() + interval '5 minutes' then
    raise exception 'La vérification ne se date pas dans le futur.' using errcode = '22023';
  end if;
  if p_valid_days is null or p_valid_days not between 1 and 30 then
    raise exception 'Une invitation vaut de 1 à 30 jours.' using errcode = '22023';
  end if;
  -- Comme lors d'un rattachement, verrouiller le périmètre avant de toucher aux invitations.
  perform prive.verrouiller_perimetre(p_institution, p_campus);
  -- Une invitation échue de la même personne, pour le même périmètre et le même rôle, ne bloque plus : elle expire.
  update prive.school_invitations i
  set status = 'expiree', closed_at = now(), closed_by = public.current_user_id(), close_reason = 'échue'
  where i.status = 'en_attente' and i.expires_at <= now() and i.email = v_email and i.institution_id = p_institution
    and i.campus_id is not distinct from p_campus and i.role = p_role;
  v_jeton := encode(extensions.gen_random_bytes(32), 'hex');
  v_expire := now() + make_interval(days => p_valid_days);
  begin
    insert into prive.school_invitations as i (token_hash, email, institution_id, campus_id, role, institution_name,
      campus_name, verified_channel, verified_at, verified_function, verification_note, created_by, expires_at)
    values (sha256(convert_to(v_jeton, 'UTF8')), v_email, p_institution, p_campus, p_role, '',
      case when p_campus is not null then '' end, p_channel, p_verified_at, v_fonction, v_note,
      public.current_user_id(), v_expire)
    returning i.id into v_id;
  exception when unique_violation then
    raise exception 'Une invitation est déjà ouverte pour cette adresse, ce périmètre et ce rôle : l''annuler d''abord.'
      using errcode = '23505';
  end;
  return query select v_id, v_jeton, v_expire;
end;
$$;

create function public.cancel_school_invitation(p_invitation uuid, p_reason text) returns void
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_motif text := btrim(coalesce(p_reason, ''));
begin
  perform public.exiger_admin_session();
  if char_length(v_motif) not between 3 and 500 then
    raise exception 'Dire pourquoi (3 à 500 caractères).' using errcode = '22023';
  end if;
  update prive.school_invitations i
  set status = 'annulee', closed_at = now(), closed_by = public.current_user_id(), close_reason = v_motif
  where i.id = p_invitation and i.status = 'en_attente';
  if not found then
    if exists (select 1 from prive.school_invitations i where i.id = p_invitation) then
      raise exception 'Cette invitation n''est plus en attente.' using errcode = 'PT409';
    end if;
    raise exception 'Invitation introuvable.' using errcode = 'PT404';
  end if;
end;
$$;

-- Le changement d'état d'un mandat, par l'administration : suspendre (actif → suspendu), rétablir (suspendu → actif),
-- retirer (pour de bon). Un motif, toujours. Rétablir verrouille d'abord le périmètre (le même ordre qu'un rattachement).
create function prive.changer_etat_mandat(p_membership uuid, p_vers public.statut_mandat, p_reason text)
returns public.statut_mandat
language plpgsql volatile set search_path = '' as $$
declare
  v_motif text := btrim(coalesce(p_reason, ''));
  v_mandat public.school_memberships;
begin
  if char_length(v_motif) not between 3 and 500 then
    raise exception 'Dire pourquoi (3 à 500 caractères).' using errcode = '22023';
  end if;
  select * into v_mandat from public.school_memberships m where m.id = p_membership;
  if not found then
    raise exception 'Mandat introuvable.' using errcode = 'PT404';
  end if;
  if p_vers = 'actif' then
    perform prive.verrouiller_perimetre(v_mandat.institution_id, v_mandat.campus_id);
  end if;
  perform prive.motif_mandat(v_motif, '{}'::jsonb);
  update public.school_memberships m set status = p_vers
  where m.id = p_membership
    and ((p_vers = 'suspendu' and m.status = 'actif')
      or (p_vers = 'actif' and m.status = 'suspendu')
      or (p_vers = 'retire' and m.status in ('actif', 'suspendu')));
  if not found then
    raise exception 'Ce mandat n''est pas dans un état qui le permet.' using errcode = 'PT409';
  end if;
  perform prive.motif_mandat(null, null);
  return p_vers;
end;
$$;

create function public.suspend_school_membership(p_membership uuid, p_reason text) returns public.statut_mandat
language plpgsql volatile security definer set search_path = '' as $$
begin
  perform public.exiger_admin_session();
  return prive.changer_etat_mandat(p_membership, 'suspendu', p_reason);
end;
$$;
create function public.reinstate_school_membership(p_membership uuid, p_reason text) returns public.statut_mandat
language plpgsql volatile security definer set search_path = '' as $$
begin
  perform public.exiger_admin_session();
  return prive.changer_etat_mandat(p_membership, 'actif', p_reason);
end;
$$;
create function public.revoke_school_membership(p_membership uuid, p_reason text) returns public.statut_mandat
language plpgsql volatile security definer set search_path = '' as $$
begin
  perform public.exiger_admin_session();
  return prive.changer_etat_mandat(p_membership, 'retire', p_reason);
end;
$$;

-- Les invitations d'un établissement (sans l'empreinte du jeton), pour l'administration.
create function public.school_invitations_of(p_institution uuid)
returns table (invitation_id uuid, email text, campus_id uuid, campus_name text, role public.role_ecole,
               status public.statut_invitation, expired boolean, created_at timestamptz, expires_at timestamptz,
               verified_channel public.canal_verification, verified_at timestamptz, verified_function text,
               accepted_at timestamptz, membership_id uuid, closed_at timestamptz, close_reason text)
language plpgsql stable security definer set search_path = '' as $$
begin
  perform public.exiger_admin_session();
  return query
  select i.id, i.email, i.campus_id, i.campus_name, i.role, i.status, i.status = 'en_attente' and i.expires_at <= now(),
         i.created_at, i.expires_at, i.verified_channel, i.verified_at, i.verified_function, i.accepted_at,
         i.membership_id, i.closed_at, i.close_reason
  from prive.school_invitations i
  where i.institution_id = p_institution
  order by i.created_at desc, i.id;
end;
$$;

-- L'historique d'un site ou d'un établissement, lisible même après sa disparition (les noms du moment).
create function public.school_membership_history(p_institution uuid, p_campus uuid)
returns table (at timestamptz, action text, actor uuid, account_id uuid, account_name text, membership_id uuid,
               invitation_id uuid, institution_id uuid, institution_name text, campus_id uuid, campus_name text,
               role public.role_ecole, reason text, details jsonb)
language plpgsql stable security definer set search_path = '' as $$
begin
  perform public.exiger_admin_session();
  if p_institution is null and p_campus is null then
    raise exception 'Dire l''établissement ou le site.' using errcode = '22023';
  end if;
  return query
  select j.at, j.action, j.actor, j.account_id, p.display_name, j.membership_id, j.invitation_id, j.institution_id,
         j.institution_name, j.campus_id, j.campus_name, j.role, j.reason, j.details
  from prive.journal_mandats j
  left join public.profiles p on p.id = j.account_id
  where (p_campus is not null and j.campus_id = p_campus) or (p_institution is not null and j.institution_id = p_institution)
  order by j.at, j.id;
end;
$$;

-- 7. Le compte : accepter son invitation, lire ses mandats, savoir ce qu'ils permettent -------------------------------------

-- Consomme une invitation et ouvre le mandat, en une opération. Rejouable par la même personne tant que le mandat est
-- actif (un double appui, une réponse perdue) ; refusée à toute autre identité, et une fois close (expirée, annulée,
-- déjà servie).
create function public.accept_school_invitation(p_token text)
returns table (membership_id uuid, institution_id uuid, campus_id uuid, role public.role_ecole, status public.statut_mandat)
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_compte uuid := public.current_user_id();
  v_invitation prive.school_invitations;
  v_identite record;
  v_mandat public.school_memberships;
begin
  if v_compte is null then
    raise exception 'Connectez-vous d''abord.' using errcode = '42501';
  end if;
  if p_token is null or p_token !~ '^[0-9a-f]{64}$' then
    raise exception 'Ce lien d''invitation n''existe pas.' using errcode = 'PT404';
  end if;
  select * into v_invitation from prive.school_invitations i where i.token_hash = sha256(convert_to(p_token, 'UTF8'));
  if not found then
    raise exception 'Ce lien d''invitation n''existe pas.' using errcode = 'PT404';
  end if;
  -- Le périmètre d'abord, puis l'invitation : l'ordre d'un rattachement, qui verrouille le site avant ses invitations.
  if v_invitation.status = 'en_attente' then
    begin
      perform prive.verrouiller_perimetre(v_invitation.institution_id, v_invitation.campus_id);
    exception when sqlstate '22023' or sqlstate 'PT404' then
      -- Le périmètre a changé (pendant l'attente du verrou, peut-être) : l'invitation est tombée avec lui, et son état le
      -- dit plus bas ; ou elle désigne un site qui n'est plus actif (corbeille, retrait).
      select * into v_invitation from prive.school_invitations i where i.id = v_invitation.id;
      if v_invitation.status = 'en_attente' then
        raise exception 'Ce site n''est plus actif : l''invitation ne vaut pas pour lui.' using errcode = 'PT410';
      end if;
    end;
  end if;
  select * into v_invitation from prive.school_invitations i where i.id = v_invitation.id for update;

  if v_invitation.status = 'acceptee' then
    select * into v_mandat from public.school_memberships m where m.id = v_invitation.membership_id;
    if v_invitation.accepted_by = v_compte and v_mandat.status = 'actif' then
      return query select v_mandat.id, v_mandat.institution_id, v_mandat.campus_id, v_mandat.role, v_mandat.status;
      return;
    end if;
    raise exception 'Cette invitation a déjà servi.' using errcode = '42501';
  elsif v_invitation.status = 'annulee' then
    raise exception 'Cette invitation a été annulée.' using errcode = 'PT410';
  elsif v_invitation.status = 'expiree' or v_invitation.expires_at <= now() then
    raise exception 'Cette invitation a expiré : demandez-en une nouvelle à NTanova.' using errcode = 'PT410';
  end if;

  select * into v_identite from prive.adresse_confirmee(v_compte);
  if v_identite.email is null then
    raise exception 'Votre adresse de connexion n''est pas confirmée : l''invitation ne peut pas être vérifiée.'
      using errcode = '42501';
  end if;
  if v_identite.email <> v_invitation.email then
    raise exception 'Cette invitation est nominative : connectez-vous avec l''adresse qui l''a reçue.' using errcode = '42501';
  end if;

  perform public.register_account(v_compte, null);
  begin
    insert into public.school_memberships as m (account_id, institution_id, campus_id, role, institution_name,
                                                campus_name, invitation_id)
    values (v_compte, v_invitation.institution_id, v_invitation.campus_id, v_invitation.role, '',
            case when v_invitation.campus_id is not null then '' end, v_invitation.id)
    returning m.* into v_mandat;
  exception when unique_violation then
    -- Le même mandat est déjà ouvert pour ce compte (une autre invitation) : aucun droit de plus. Actif, l'invitation
    -- s'y rattache ; suspendu, l'administration le rétablit si elle le veut.
    select * into v_mandat from public.school_memberships m
    where m.account_id = v_compte and m.institution_id = v_invitation.institution_id
      and m.campus_id is not distinct from v_invitation.campus_id and m.role = v_invitation.role
      and m.status in ('actif', 'suspendu');
    if v_mandat.status is distinct from 'actif' then
      raise exception 'Ce mandat est suspendu : l''administration le rétablit si besoin.' using errcode = 'PT409';
    end if;
  end;
  update prive.school_invitations i
  set status = 'acceptee', accepted_at = now(), accepted_by = v_compte, accepted_google_sub = v_identite.google_sub,
      membership_id = v_mandat.id
  where i.id = v_invitation.id;
  return query select v_mandat.id, v_mandat.institution_id, v_mandat.campus_id, v_mandat.role, v_mandat.status;
end;
$$;

-- Les mandats ouverts (actifs ou suspendus) du compte connecté, avec les noms d'aujourd'hui (ceux de l'octroi sinon).
create function public.my_school_memberships()
returns table (membership_id uuid, institution_id uuid, institution_name text, campus_id uuid, campus_name text,
               role public.role_ecole, status public.statut_mandat, granted_at timestamptz)
language sql stable security definer set search_path = '' as $$
  select m.id, m.institution_id, coalesce(i.name, m.institution_name), m.campus_id,
         case when m.campus_id is not null then coalesce(nullif(btrim(c.label), ''), c.slug::text, m.campus_name) end,
         m.role, m.status, m.granted_at
  from public.school_memberships m
  left join public.institutions i on i.id = m.institution_id
  left join public.campuses c on c.id = m.campus_id
  where m.account_id = (select public.current_user_id()) and m.status in ('actif', 'suspendu')
  order by m.granted_at, m.id;
$$;

-- Ce que le compte connecté peut faire, À CET INSTANT, sur un site : relu à chaque appel (un retrait vaut dès l'appel
-- suivant). `proposer_site` : un mandat actif sur ce site ou sur son établissement ; `proposer_commun` (une rubrique de
-- l'établissement, comme un logo partagé) : un mandat actif de portée établissement ; `engager_frais` : désactivé dans
-- cette première version (P10). Un site à la corbeille ou retiré ne permet rien.
create function public.school_membership_allows(p_campus uuid, p_action text) returns boolean
language plpgsql stable security definer set search_path = '' as $$
begin
  if p_action is null or p_action not in ('proposer_site', 'proposer_commun', 'engager_frais') then
    raise exception 'Geste inconnu.' using errcode = '22023';
  end if;
  return exists (
    select 1
    from public.campuses c
    join public.school_memberships m on m.institution_id = c.institution_id and (m.campus_id = c.id or m.campus_id is null)
    where c.id = p_campus and c.trashed_at is null and c.publication <> 'retiree'
      and m.account_id = (select public.current_user_id()) and m.status = 'actif'
      and case p_action
            when 'proposer_site' then true
            when 'proposer_commun' then m.campus_id is null
            else false
          end
  );
end;
$$;

-- 8. La gestion des sites reste à l'administration ----------------------------------------------------------------------

create or replace function public.peut_gerer_site(p_campus uuid) returns boolean
language sql stable security definer set search_path = '' as $$
  -- L'administration seule. Un mandat d'école n'ouvre JAMAIS ces écritures : l'école propose par ses propres fonctions
  -- (`school_membership_allows`, lot 1 SaaS), et NTanova relit avant de publier.
  select public.est_admin() and p_campus is not null
$$;
comment on function public.peut_gerer_site(uuid) is
  'Qui peut modifier la fiche d''un site : l''administration seule. Un mandat d''école n''y entre pas : l''école propose par ses propres fonctions, NTanova relit (lot 1 SaaS).';

-- 9. La couche Supabase : l'adresse confirmée ------------------------------------------------------------------------------

create schema if not exists supabase_layer;

do $$
begin
  if to_regclass('auth.users') is not null and not has_table_privilege(current_user, 'auth.users', 'select') then
    raise exception 'Le propriétaire ne lit pas auth.users : migration arrêtée.';
  end if;
end;
$$;

-- L'adresse de connexion d'un compte ouvert, seulement si Supabase Auth l'a confirmée (Google, un code, ou une identité
-- d'essai créée confirmée). Rien pour un compte effacé, bloqué ou à l'adresse non confirmée.
create or replace function supabase_layer.adresse_confirmee(p_compte uuid) returns text
language sql stable set search_path = '' as $$
  select nullif(lower(btrim(coalesce(u.email, ''))), '')
  from auth.users u
  where u.id = p_compte
    and u.deleted_at is null
    and (u.banned_until is null or u.banned_until <= now())
    and u.email_confirmed_at is not null;
$$;

-- 10. Les droits d'exécution ----------------------------------------------------------------------------------------------

revoke all on function
  prive.verrouiller_perimetre(uuid, uuid), prive.motif_mandat(text, jsonb), prive.mandat_avant_ecriture(),
  prive.mandat_au_journal(), prive.invitation_avant_ecriture(), prive.invitation_au_journal(),
  prive.historique_des_mandats_garde(), prive.fermer_perimetre(uuid, uuid, text, jsonb), prive.perimetre_du_site(),
  prive.perimetre_de_l_etablissement(), prive.adresse_confirmee(uuid),
  prive.changer_etat_mandat(uuid, public.statut_mandat, text),
  supabase_layer.adresse_confirmee(uuid),
  public.invite_school_member(uuid, uuid, text, public.role_ecole, text, public.canal_verification, timestamptz, text, text, integer),
  public.cancel_school_invitation(uuid, text), public.suspend_school_membership(uuid, text),
  public.reinstate_school_membership(uuid, text), public.revoke_school_membership(uuid, text),
  public.school_invitations_of(uuid), public.school_membership_history(uuid, uuid),
  public.accept_school_invitation(text), public.my_school_memberships(), public.school_membership_allows(uuid, text)
from public, anon, authenticated, service_role;
grant execute on function
  public.invite_school_member(uuid, uuid, text, public.role_ecole, text, public.canal_verification, timestamptz, text, text, integer),
  public.cancel_school_invitation(uuid, text), public.suspend_school_membership(uuid, text),
  public.reinstate_school_membership(uuid, text), public.revoke_school_membership(uuid, text),
  public.school_invitations_of(uuid), public.school_membership_history(uuid, uuid),
  public.accept_school_invitation(text), public.my_school_memberships(), public.school_membership_allows(uuid, text)
to authenticated;

comment on function public.invite_school_member(uuid, uuid, text, public.role_ecole, text, public.canal_verification, timestamptz, text, text, integer) is
  'Administration : invitation nominative à un mandat, après vérification auprès de l''établissement. Rend le jeton une fois.';
comment on function public.accept_school_invitation(text) is
  'Le compte connecté, à l''adresse confirmée invitée, consomme l''invitation et ouvre le mandat, en une opération.';
comment on function public.school_membership_allows(uuid, text) is
  'Ce que le compte connecté peut faire sur un site, relu à chaque appel. Les frais restent désactivés (P10).';
