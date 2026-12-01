-- Retour arrière de `20261201220000_lot_1_comptes_et_entree_relais.sql` (lot 1 SaaS, ticket 254). Hors du dossier des
-- migrations : à la main, sur ordre, après une sauvegarde, puis
--   pnpm exec supabase migration repair --status reverted 20261201220000 --linked
--
-- Il REFUSE tant que la candidature relais est exigée (ou que son réglage est illisible) : la lever d'abord, explicitement
-- et journalisée, `select prive.exiger_candidature_relais(false, 'motif');`. Un retour ne change jamais en silence ce que
-- vit une première connexion. Lever l'exigence suffit souvent : c'est déjà le comportement d'avant, sans migration.
--
-- Le code du site n'a pas besoin de revenir en arrière : un compte qui a déjà sa ligne relais suit le chemin d'avant ;
-- un compte sans ligne relais verrait sa candidature refusée (la fonction n'existe plus).
--
-- Ce qu'il ne défait pas :
--   * un relais inscrit par sa candidature reste un relais (en attente, actif ou suspendu), avec son adresse gardée ;
--   * un compte ouvert pendant que la candidature était exigée, et qui ne l'a pas demandée, reste sans ligne relais. Le
--     client d'avant lui montrerait « Lecture impossible ». S'il le faut, l'inscrire à la main, un par un :
--       select public.register_relay('<compte>', null, '<prénom>');
-- Les profils partent avec leur table (aucun droit n'en dépend). Garder le journal hors de la base avant, s'il a servi :
-- `select * from prive.journal_comptes;`.

begin;

do $$
begin
  if to_regclass('prive.reglages_comptes') is null then
    raise exception 'Le réglage des comptes est introuvable : retour refusé. Vérifier l''état de la base avant tout retour.';
  end if;
  if coalesce((select candidature_relais_exigee from prive.reglages_comptes where ligne), true) then
    raise exception 'La candidature relais est exigée ou illisible : retour refusé. La lever d''abord, explicitement (prive.exiger_candidature_relais).';
  end if;
end;
$$;

-- La couche Supabase d'avant, mot pour mot (`20261103110300`) : le relais en attente à la première connexion. Le
-- déclencheur `creer_relais` sur `auth.users` n'a pas bougé : seule sa fonction revient.
create or replace function supabase_layer.register_relay_from_auth() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  perform public.register_relay(
    new.id,
    case when new.raw_app_meta_data ->> 'provider' = 'google' then
      coalesce(new.raw_user_meta_data ->> 'provider_id', new.raw_user_meta_data ->> 'sub')
    end,
    coalesce(
      new.raw_user_meta_data ->> 'given_name',
      split_part(coalesce(new.raw_user_meta_data ->> 'full_name', new.raw_user_meta_data ->> 'name', ''), ' ', 1)
    ),
    new.email
  );
  return new;
end;
$$;
comment on function supabase_layer.register_relay_from_auth() is null;
drop function supabase_layer.backfill_profiles();
drop function supabase_layer.identite_du_compte(uuid);

drop function public.apply_as_relay();

-- `register_relay` d'avant (`20261101200000`), sans le profil : avant que la table ne parte.
create or replace function public.register_relay(p_id uuid, p_google_sub text, p_first_name text) returns void
language sql security definer set search_path = '' as $$
  insert into public.relais (id, google_sub, prenom)
  values (p_id, nullif(p_google_sub, ''), left(coalesce(p_first_name, ''), 60))
  on conflict (id) do nothing;
$$;

alter table public.relais drop constraint relais_profil_fkey;
drop function public.register_account(uuid, text);
drop table public.profiles;
drop function public.profiles_avant_ecriture();

drop function prive.exiger_candidature_relais(boolean, text);
drop function prive.candidature_relais_exigee();
drop table prive.journal_comptes;
drop table prive.reglages_comptes;

commit;
