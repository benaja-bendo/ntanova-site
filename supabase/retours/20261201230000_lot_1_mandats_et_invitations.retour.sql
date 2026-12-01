-- Retour arrière de `20261201230000_lot_1_mandats_et_invitations.sql` (lot 1 SaaS, ticket 254). Hors du dossier des
-- migrations : à la main, sur ordre, après une sauvegarde, puis
--   pnpm exec supabase migration repair --status reverted 20261201230000 --linked
--
-- Il emporte les mandats, les invitations et leur journal : sans eux, aucun droit d'école ne reste ouvert. Il REFUSE tant
-- qu'il en existe une ligne. Garder d'abord la trace hors de la base :
--   select * from prive.journal_mandats order by at, id;
--   select * from public.school_memberships order by granted_at;
--   select id, email, institution_id, campus_id, role, status, created_at, expires_at from prive.school_invitations;
-- puis le dire, dans la même exécution que ce script, juste avant lui :
--   set ntanova.retour_mandats_avec_historique = 'oui';
--
-- Le code du site n'a pas besoin de revenir en arrière : aucun écran ne s'en sert encore. Les outils de restauration
-- (`outils/restauration/`) sautent les mandats quand leur table n'existe pas.

begin;

do $$
begin
  if to_regclass('public.school_memberships') is null or to_regclass('prive.journal_mandats') is null then
    raise exception 'Les mandats sont introuvables : retour refusé. Vérifier l''état de la base avant tout retour.';
  end if;
  if (exists (select 1 from public.school_memberships) or exists (select 1 from prive.school_invitations)
      or exists (select 1 from prive.journal_mandats))
     and coalesce(current_setting('ntanova.retour_mandats_avec_historique', true), '') <> 'oui' then
    raise exception 'Des mandats, des invitations ou leur journal existent : les garder hors de la base, puis le dire (en-tête du script).';
  end if;
end;
$$;

drop trigger mandats_du_site on public.campuses;
drop trigger mandats_de_l_etablissement on public.institutions;

-- `peut_gerer_site` d'avant (`20261113100200`), mot pour mot.
create or replace function public.peut_gerer_site(p_campus uuid) returns boolean
language sql stable security definer set search_path = '' as $$
  -- Étape C : ajouter ici les comptes de la direction (accord vérifié), sans toucher aux fonctions qui l'appellent.
  select public.est_admin() and p_campus is not null
$$;
comment on function public.peut_gerer_site(uuid) is
  'Qui peut modifier la fiche d''un site : l''administration aujourd''hui. Les comptes d''école (étape C) s''ajouteront ici.';

drop function public.accept_school_invitation(text);
drop function public.my_school_memberships();
drop function public.school_membership_allows(uuid, text);
drop function public.school_membership_history(uuid, uuid);
drop function public.school_invitations_of(uuid);
drop function public.suspend_school_membership(uuid, text);
drop function public.reinstate_school_membership(uuid, text);
drop function public.revoke_school_membership(uuid, text);
drop function public.cancel_school_invitation(uuid, text);
drop function public.invite_school_member(uuid, uuid, text, public.role_ecole, text, public.canal_verification, timestamptz, text, text, integer);
drop function prive.changer_etat_mandat(uuid, public.statut_mandat, text);
drop function prive.adresse_confirmee(uuid);
drop function supabase_layer.adresse_confirmee(uuid);

-- Les tables partent avec leurs déclencheurs (la garde de l'historique ne retient pas un `drop`).
drop table public.school_memberships, prive.school_invitations, prive.journal_mandats;

drop function prive.perimetre_du_site();
drop function prive.perimetre_de_l_etablissement();
drop function prive.fermer_perimetre(uuid, uuid, text, jsonb);
drop function prive.historique_des_mandats_garde();
drop function prive.invitation_au_journal();
drop function prive.invitation_avant_ecriture();
drop function prive.mandat_au_journal();
drop function prive.mandat_avant_ecriture();
drop function prive.motif_mandat(text, jsonb);
drop function prive.verrouiller_perimetre(uuid, uuid);

drop domain public.canal_verification;
drop domain public.statut_invitation;
drop domain public.statut_mandat;
drop domain public.role_ecole;

commit;
