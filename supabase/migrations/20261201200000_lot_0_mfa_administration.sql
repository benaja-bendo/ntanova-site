-- Lot 0, volet 3 sur 3 (ticket 248, 01/12/2026) : la double vérification (TOTP) de l'administration, contrôlée par la base.
--
-- `est_admin()` est le seul point par lequel passent les règles de ligne, le stockage (Storage), `peut_gerer_site` et les
-- gardes `exiger_admin*` (volet 2). Il exige désormais, QUAND L'EXIGENCE EST ACTIVE :
--   * le niveau `aal2` du jeton (le second facteur vérifié pour cette session) ;
--   * une session encore ouverte côté serveur d'identité : une session effacée (récupération, déconnexion partout)
--     ferme l'accès tout de suite, sans attendre l'expiration de son jeton.
-- Le rôle est relu à chaque appel (`prive.admins`) : un rôle retiré ferme l'accès pendant la session.
--
-- L'exigence est LIVRÉE ÉTEINTE. Elle s'active par une opération distincte, de maintenance SQL seulement :
--   select prive.exiger_aal2_admin(true, 'motif');
-- qui refuse tant qu'un administrateur n'a pas deux facteurs TOTP vérifiés (le sien et celui de secours). Aucun rôle de
-- l'API ne peut la changer. La récupération après perte des facteurs : `prive.reinitialiser_double_verification(compte,
-- motif)`, maintenance seulement : facteurs et sessions effacés, nouvel enrôlement à la connexion suivante.
--
-- Un administrateur en `aal1` ne voit que son propre statut : `mon_acces_admin()`.
-- Retour arrière : `supabase/retours/20261201200000_lot_0_mfa_administration.retour.sql` (refusé si l'exigence est active).

-- Le réglage et son journal ---------------------------------------------------------------------------------------------

create table prive.reglages_securite (
  ligne boolean primary key default true constraint reglages_securite_une_ligne check (ligne),
  admin_aal2_exige boolean not null default false,
  change_le timestamptz not null default now(),
  change_par text not null default session_user
);
insert into prive.reglages_securite default values;

-- Qui a activé, désactivé, réinitialisé, quand et pourquoi. Jamais un code ni un secret.
create table prive.journal_securite (
  id bigint generated always as identity primary key,
  le timestamptz not null default now(),
  quoi text not null constraint journal_securite_quoi check (quoi in ('aal2_active', 'aal2_desactive', 'facteurs_reinitialises')),
  compte uuid,
  motif text not null constraint journal_securite_motif check (length(btrim(motif)) between 3 and 500),
  detail jsonb not null default '{}'::jsonb,
  par text not null default session_user
);

alter table prive.reglages_securite enable row level security;
alter table prive.journal_securite enable row level security;
revoke all on table prive.reglages_securite, prive.journal_securite from public, anon, authenticated, service_role;
revoke all on sequence prive.journal_securite_id_seq from public, anon, authenticated, service_role;

-- Sans réglage lisible, l'exigence vaut : la base se ferme plutôt que de s'ouvrir.
create function prive.aal2_exige() returns boolean
language sql stable set search_path = '' as $$
  select coalesce((select r.admin_aal2_exige from prive.reglages_securite r where r.ligne), true);
$$;

-- Ce qui ne se lit que chez Supabase Auth vit dans la couche Supabase (`supabase_layer`, comme la création des relais) :
-- le cœur (`public`, `prive`) ne cite jamais `auth`, et se restaure ailleurs (`supabase/tests/portabilite.test.sql`).
create schema if not exists supabase_layer;

create or replace function supabase_layer.session_ouverte(p_session uuid) returns boolean
language plpgsql stable set search_path = '' as $$
begin
  return exists (select 1 from auth.sessions s where s.id = p_session and (s.not_after is null or s.not_after > now()));
end;
$$;
create or replace function supabase_layer.facteurs_totp_verifies(p_compte uuid) returns integer
language plpgsql stable set search_path = '' as $$
begin
  return (select count(*)::int from auth.mfa_factors m
          where m.user_id = p_compte and m.factor_type = 'totp' and m.status = 'verified');
end;
$$;
-- Les facteurs et TOUTES les sessions d'un compte (les jetons de renouvellement partent avec leur session).
create or replace function supabase_layer.effacer_facteurs_et_sessions(p_compte uuid) returns jsonb
language plpgsql volatile set search_path = '' as $$
declare
  v_facteurs int;
  v_sessions int;
begin
  delete from auth.mfa_factors where user_id = p_compte;
  get diagnostics v_facteurs = row_count;
  delete from auth.sessions where user_id = p_compte;
  get diagnostics v_sessions = row_count;
  return jsonb_build_object('facteurs', v_facteurs, 'sessions', v_sessions);
end;
$$;
revoke all on function supabase_layer.session_ouverte(uuid) from public, anon, authenticated, service_role;
revoke all on function supabase_layer.facteurs_totp_verifies(uuid) from public, anon, authenticated, service_role;
revoke all on function supabase_layer.effacer_facteurs_et_sessions(uuid) from public, anon, authenticated, service_role;

-- La session du jeton existe encore chez le serveur d'identité. Sans couche Supabase (un PostgreSQL ordinaire), il n'y a
-- rien à relire : vrai. Un jeton sans session (`session_id`) ne la prouve pas : faux.
create function prive.session_ouverte() returns boolean
language plpgsql stable set search_path = '' as $$
declare
  v_session uuid := nullif(coalesce(nullif(current_setting('request.jwt.claims', true), '')::jsonb, '{}'::jsonb) ->> 'session_id', '')::uuid;
begin
  if to_regprocedure('supabase_layer.session_ouverte(uuid)') is null then
    return true;
  end if;
  if v_session is null then
    return false;
  end if;
  return supabase_layer.session_ouverte(v_session);
end;
$$;

-- Le niveau d'authentification du jeton : `aal1` sans second facteur, `aal2` avec.
create function prive.niveau_du_jeton() returns text
language sql stable set search_path = '' as $$
  select coalesce(coalesce(nullif(current_setting('request.jwt.claims', true), '')::jsonb, '{}'::jsonb) ->> 'aal', 'aal1');
$$;

revoke all on function prive.aal2_exige() from public, anon, authenticated, service_role;
revoke all on function prive.session_ouverte() from public, anon, authenticated, service_role;
revoke all on function prive.niveau_du_jeton() from public, anon, authenticated, service_role;

-- La règle d'administration -------------------------------------------------------------------------------------------

create or replace function public.est_admin() returns boolean
language plpgsql stable security definer set search_path = '' as $$
begin
  if not exists (select 1 from prive.admins a where a.id = (select public.current_user_id())) then
    return false;
  end if;
  if not prive.aal2_exige() then
    return true;
  end if;
  return prive.niveau_du_jeton() = 'aal2' and prive.session_ouverte();
end;
$$;

-- Ce qu'un compte connecté peut savoir de lui-même, et rien d'autre : de quoi mener un administrateur en `aal1` vers la
-- vérification de son second facteur, sans rien ouvrir.
create function public.mon_acces_admin() returns jsonb
language sql stable security definer set search_path = '' as $$
  select jsonb_build_object(
    'administrateur', exists (select 1 from prive.admins a where a.id = (select public.current_user_id())),
    'niveau', prive.niveau_du_jeton(),
    'aal2_exige', prive.aal2_exige(),
    'acces', public.est_admin()
  );
$$;
revoke all on function public.mon_acces_admin() from public, anon, authenticated, service_role;
grant execute on function public.mon_acces_admin() to authenticated;

-- La maintenance (jamais par l'API) -------------------------------------------------------------------------------------

-- Activer ou désactiver l'exigence. Activer est refusé tant qu'un administrateur n'a pas DEUX facteurs TOTP vérifiés :
-- celui de tous les jours et celui de secours. Les connexions avec chacun se vérifient avant, à la main (`supabase/schema.md`).
create function prive.exiger_aal2_admin(p_exige boolean, p_motif text) returns jsonb
language plpgsql volatile set search_path = '' as $$
declare
  v_manque jsonb;
begin
  if not prive.session_de_maintenance() then
    raise exception 'Réservé à la maintenance SQL.' using errcode = '42501';
  end if;
  if p_exige is null or length(btrim(coalesce(p_motif, ''))) < 3 then
    raise exception 'Dire oui ou non, et pourquoi.' using errcode = '22023';
  end if;
  if p_exige then
    if to_regprocedure('supabase_layer.facteurs_totp_verifies(uuid)') is null then
      raise exception 'Aucun serveur d''identité avec double vérification : exigence refusée.' using errcode = '55000';
    end if;
    if not exists (select 1 from prive.admins) then
      raise exception 'Aucun administrateur inscrit.' using errcode = '55000';
    end if;
    select coalesce(jsonb_agg(jsonb_build_object('compte', a.id, 'facteurs', f.n)), '[]'::jsonb) into v_manque
    from prive.admins a
    cross join lateral (select supabase_layer.facteurs_totp_verifies(a.id) as n) f
    where f.n < 2;
    if jsonb_array_length(v_manque) > 0 then
      raise exception 'Deux facteurs vérifiés manquent encore : %', v_manque using errcode = '55000';
    end if;
  end if;
  update prive.reglages_securite set admin_aal2_exige = p_exige, change_le = now(), change_par = session_user where ligne;
  insert into prive.journal_securite (quoi, motif) values (case when p_exige then 'aal2_active' else 'aal2_desactive' end, btrim(p_motif));
  return jsonb_build_object('aal2_exige', p_exige);
end;
$$;

-- La récupération après perte des facteurs, une fois l'identité vérifiée hors de NTanova : les facteurs et TOUTES les
-- sessions du compte sont effacés (les jetons encore valides ne passent plus `est_admin()`, les jetons de
-- renouvellement partent avec leur session). À la connexion suivante (Google), le compte est en `aal1` sans facteur :
-- l'écran demande un nouvel enrôlement. Le rôle d'administration, lui, ne change pas.
create function prive.reinitialiser_double_verification(p_compte uuid, p_motif text) returns jsonb
language plpgsql volatile set search_path = '' as $$
declare
  v_efface jsonb := '{"facteurs": 0, "sessions": 0}'::jsonb;
begin
  if not prive.session_de_maintenance() then
    raise exception 'Réservé à la maintenance SQL.' using errcode = '42501';
  end if;
  if p_compte is null or length(btrim(coalesce(p_motif, ''))) < 3 then
    raise exception 'Dire quel compte, et pourquoi.' using errcode = '22023';
  end if;
  if to_regprocedure('supabase_layer.effacer_facteurs_et_sessions(uuid)') is not null then
    v_efface := supabase_layer.effacer_facteurs_et_sessions(p_compte);
  end if;
  insert into prive.journal_securite (quoi, compte, motif, detail)
  values ('facteurs_reinitialises', p_compte, btrim(p_motif), v_efface);
  return v_efface;
end;
$$;
revoke all on function prive.exiger_aal2_admin(boolean, text) from public, anon, authenticated, service_role;
revoke all on function prive.reinitialiser_double_verification(uuid, text) from public, anon, authenticated, service_role;

-- Sur Supabase, la base doit pouvoir relire les sessions et effacer facteurs et sessions : sinon la migration s'arrête
-- ici, avant qu'une exigence ne puisse fermer l'administration sans recours.
do $$
begin
  if to_regclass('auth.sessions') is not null and not (
    has_table_privilege(current_user, 'auth.sessions', 'select')
    and has_table_privilege(current_user, 'auth.sessions', 'delete')
    and has_table_privilege(current_user, 'auth.mfa_factors', 'select')
    and has_table_privilege(current_user, 'auth.mfa_factors', 'delete')
  ) then
    raise exception 'Le propriétaire ne lit pas ou n''efface pas auth.sessions et auth.mfa_factors : migration arrêtée.';
  end if;
end;
$$;
