-- Retour arrière de `20261203230000_refus_et_depart_ecole.sql` (lot B des retours du 03/12). Hors du dossier des migrations :
-- à la main, sur ordre, après une sauvegarde, puis
--   pnpm exec supabase migration repair --status reverted 20261203230000 --linked
--
-- Il retire les gestes du titulaire (refuser, quitter), les écoles à reprendre et leurs fonctions d'administration ; il remet
-- les corps d'avant (journal, contrôle d'une invitation). Le code doit revenir à la version d'avant cette migration, qui
-- n'appelle aucune de ces fonctions.
--
-- Le script REFUSE si une invitation refusée ou un signalement existe, sauf si on le dit après avoir gardé la trace hors de la
-- base :
--   select id, email, institution_id, campus_id, role, closed_at, closed_by from prive.school_invitations where status = 'refusee';
--   select * from prive.school_takeovers order by signaled_at;
-- puis, dans la même exécution que ce script, juste avant lui :
--   set ntanova.retour_refus_depart_avec_historique = 'oui';
-- Les invitations refusées deviennent alors « annulées » (motif « refusée par le destinataire ») : elles restent closes. Le
-- domaine `statut_invitation` et la contrainte du journal gardent les valeurs nouvelles (le journal, immuable, les cite). Les
-- mandats quittés restent retirés : un retrait ne se défait jamais.

begin;

do $$
begin
  if to_regclass('prive.school_takeovers') is null then
    raise exception 'Les écoles à reprendre sont introuvables : retour refusé. Vérifier l''état de la base avant tout retour.';
  end if;
  if (exists (select 1 from prive.school_invitations where status = 'refusee') or exists (select 1 from prive.school_takeovers))
     and coalesce(current_setting('ntanova.retour_refus_depart_avec_historique', true), '') <> 'oui' then
    raise exception 'Des refus ou des signalements existent : garder leur trace, puis dire ntanova.retour_refus_depart_avec_historique.';
  end if;
end;
$$;

drop function public.decline_my_school_invitation(uuid), public.decline_school_invitation(text), public.leave_school(uuid),
  public.school_takeovers(uuid), public.close_school_takeover(uuid, text), prive.refuser_invitation(uuid, uuid);

drop trigger reprise_par_un_responsable on public.school_memberships;
drop function prive.reprise_par_un_responsable();
set local ntanova.effacer_historique_des_mandats = 'oui';
drop table prive.school_takeovers;
drop function prive.journal_reprise(uuid, text, text, uuid, text);

-- Les refus deviennent des annulations : la contrainte d'avant les accepte. Le déclencheur ne permet pas de changer l'état
-- d'une invitation close : on le suspend le temps de cette écriture.
alter table prive.school_invitations disable trigger invitation_avant_ecriture;
alter table prive.school_invitations disable trigger invitation_au_journal;
update prive.school_invitations set status = 'annulee', close_reason = 'refusée par le destinataire' where status = 'refusee';
alter table prive.school_invitations enable trigger invitation_avant_ecriture;
alter table prive.school_invitations enable trigger invitation_au_journal;
alter table prive.school_invitations drop constraint school_invitations_refusee;
alter table prive.school_invitations drop constraint school_invitations_fermee;
alter table prive.school_invitations add constraint school_invitations_fermee
  check ((status in ('annulee', 'expiree')) = (closed_at is not null));
drop index prive.journal_mandats_departs;

create or replace function prive.controler_invitation(p_invitation prive.school_invitations, p_compte uuid,
                                                      out email text, out google_sub text)
language plpgsql stable set search_path = '' as $$
begin
  if p_invitation.status = 'acceptee' then
    raise exception 'Cette invitation a déjà servi.' using errcode = '42501';
  elsif p_invitation.status = 'annulee' then
    raise exception 'Cette invitation a été annulée.' using errcode = 'PT410';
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

revoke all on function prive.controler_invitation(prive.school_invitations, uuid), prive.invitation_au_journal(),
  prive.mandat_au_journal() from public, anon, authenticated, service_role;

commit;
