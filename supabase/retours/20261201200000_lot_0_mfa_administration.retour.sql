-- Retour arrière de `20261201200000_lot_0_mfa_administration.sql` (lot 0, volet 3, ticket 248). Hors du dossier des
-- migrations : à la main, sur ordre, après une sauvegarde, puis
--   pnpm exec supabase migration repair --status reverted 20261201200000 --linked
--
-- Il REFUSE tant que l'exigence `aal2` est active : un retour arrière ne rouvre jamais l'administration à un compte sans
-- second facteur. Si la récupération d'un administrateur échoue, l'accès reste fermé ; l'éteindre est une décision à
-- part, journalisée : `select prive.exiger_aal2_admin(false, 'motif');`, puis ce retour si on le veut toujours.
--
-- Le code du site n'a pas besoin de revenir en arrière : sans `mon_acces_admin`, l'adaptateur relit `est_admin()` comme
-- avant et lit le niveau dans le jeton de la session (`src/infra/supabase/double-verification.ts`) : un administrateur
-- déjà enrôlé vérifie son code et atteint le tableau de bord ; les autres peuvent ajouter un appareil.

begin;

-- Un réglage absent (table ou ligne) vaut une exigence active, comme dans `prive.aal2_exige()` : on ne sait pas ce qui
-- est en vigueur, donc on ne rouvre rien.
do $$
begin
  if to_regclass('prive.reglages_securite') is null then
    raise exception 'Le réglage de sécurité est introuvable : retour refusé. Vérifier l''état de la base avant tout retour.';
  end if;
  if coalesce((select admin_aal2_exige from prive.reglages_securite where ligne), true) then
    raise exception 'L''exigence aal2 est active ou illisible : retour refusé. L''éteindre d''abord, explicitement (prive.exiger_aal2_admin).';
  end if;
end;
$$;

create or replace function public.est_admin() returns boolean
language sql stable security definer set search_path = '' as $$
  select exists (select 1 from prive.admins a where a.id = (select public.current_user_id()));
$$;

drop function public.mon_acces_admin();
drop function prive.exiger_aal2_admin(boolean, text);
drop function prive.reinitialiser_double_verification(uuid, text);
drop function prive.session_ouverte();
drop function prive.niveau_du_jeton();
drop function prive.aal2_exige();
drop function supabase_layer.session_ouverte(uuid);
drop function supabase_layer.facteurs_totp_verifies(uuid);
drop function supabase_layer.effacer_facteurs_et_sessions(uuid);
-- Le journal est gardé hors de la base avant de partir, s'il a servi : `select * from prive.journal_securite;`.
drop table prive.journal_securite;
drop table prive.reglages_securite;

commit;
