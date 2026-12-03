-- Retour arrière de `20261205100000_utilisateurs_admin.sql` (lot C des retours du 03/12). Hors du dossier des migrations :
-- à la main, sur ordre, après une sauvegarde, puis
--   pnpm exec supabase migration repair --status reverted 20261205100000 --linked
--
-- Il retire les deux lectures « Utilisateurs » et leurs aides, remet `apply_as_relay` d'avant et retire la date de
-- candidature (`relais.applied_at`). Aucun statut, lot, mandat ni profil ne change. La date de candidature est une donnée
-- qu'on ne retrouve pas ailleurs pour les demandes faites après cette migration : le script REFUSE d'en perdre, sauf si on
-- le dit après en avoir gardé la trace hors de la base :
--   select id, applied_at from public.relais where applied_at is not null;
-- puis, dans la même exécution que ce script, juste avant lui :
--   set ntanova.retour_utilisateurs_avec_dates = 'oui';
-- Le code doit revenir à la version d'avant cette migration (sans l'écran « Utilisateurs »).

begin;

do $$
begin
  if exists (select 1 from public.relais where applied_at is not null)
     and coalesce(current_setting('ntanova.retour_utilisateurs_avec_dates', true), '') <> 'oui' then
    raise exception 'Des dates de candidature sont gardées : les noter hors de la base, puis le dire (voir l''en-tête).';
  end if;
end;
$$;

drop function public.admin_account(uuid);
drop function public.admin_accounts(text, text, integer, integer);
drop function prive.site_a_ouvrir(uuid, uuid);
drop function prive.motif_litteral(text);
drop function prive.comptes_vus();
drop function prive.comptes_d_auth();
drop function if exists supabase_layer.comptes_d_auth();
drop function prive.exiger_admin_aal2();

-- `apply_as_relay` du lot 1 (`20261201220000`), mot pour mot.
create or replace function public.apply_as_relay() returns public.statut_relais
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_compte uuid := public.current_user_id();
  v_statut public.statut_relais;
  v_email text;
  v_google_sub text;
  v_prenom text;
begin
  if v_compte is null then
    raise exception 'Connectez-vous d''abord.' using errcode = '42501';
  end if;
  select r.statut into v_statut from public.relais r where r.id = v_compte;
  if found then
    return v_statut;
  end if;
  if to_regprocedure('supabase_layer.identite_du_compte(uuid)') is not null then
    select i.email, i.google_sub, i.prenom into v_email, v_google_sub, v_prenom
    from supabase_layer.identite_du_compte(v_compte) i;
    if not found then
      raise exception 'Ce compte n''est plus ouvert.' using errcode = '42501';
    end if;
  end if;
  if v_google_sub is not null and exists (select 1 from public.relais r where r.google_sub = v_google_sub) then
    v_google_sub := null;
  end if;
  perform public.register_account(v_compte, v_prenom);
  v_prenom := coalesce(
    nullif(btrim(v_prenom), ''),
    split_part((select p.display_name from public.profiles p where p.id = v_compte), ' ', 1)
  );
  perform public.register_relay(v_compte, v_google_sub, v_prenom, v_email);
  select r.statut into v_statut from public.relais r where r.id = v_compte;
  return v_statut;
end;
$$;
comment on function public.apply_as_relay() is
  'Le compte connecté demande à devenir relais (en attente). Rejouable ; ne change jamais un statut existant.';
revoke all on function public.apply_as_relay() from public, anon, authenticated, service_role;
grant execute on function public.apply_as_relay() to authenticated;

alter table public.relais drop column applied_at;

commit;
