-- Lot 1 SaaS, première étape (ticket 254, 01/12/2026) : un compte n'est plus un relais d'office, et chaque compte a un
-- profil neutre.
--
-- 1. `public.profiles` : une ligne par compte, même sans école ni rôle. L'identifiant du compte, un nom d'affichage que
--    la personne peut changer, la date de création ; rien d'autre. Le profil ne porte ni rôle, ni droit, ni preuve : les
--    droits viennent de l'administration (relais aujourd'hui, mandats d'école ensuite) et se relisent en base à chaque
--    geste. Le serveur d'identité crée le profil (`register_account`, comme `register_relay`) ; chaque compte déjà connu
--    reçoit le sien ici. Un relais est désormais un compte qui a un profil (clé étrangère).
-- 2. Devenir relais se demande : `apply_as_relay()`, par la personne connectée. Rejouable ; un relais actif, en attente
--    ou suspendu garde son statut, son lot et sa date d'activation. L'adresse et l'identifiant Google viennent du serveur
--    d'identité au moment de la demande (jamais des métadonnées du compte, que la personne peut réécrire) ; l'adresse
--    rejoint `prive.relay_identity`, comme à la première connexion d'avant (ticket #78).
-- 3. La transition. Essai et production partagent cette base, pas toujours la version du client : le client d'avant
--    attend une ligne `relais` dès la première connexion. Tant que la candidature n'est pas exigée
--    (`prive.reglages_comptes`, LIVRÉ ÉTEINT), une première connexion inscrit donc encore le relais en attente, comme
--    avant. L'exigence s'active par une opération de maintenance distincte, une fois le nouveau client servi par essai
--    ET par la production :
--      select prive.exiger_candidature_relais(true, 'motif');
--    et se lève de même, sans migration. Activée, une première connexion ne crée que le profil.
-- 4. La couche Supabase : le déclencheur `creer_relais` sur `auth.users` garde son nom et appelle la même fonction,
--    dont le corps change : le profil, puis le relais tant que la candidature n'est pas exigée. Rien n'est supprimé ni
--    créé sur `auth.users` : supprimer ou renommer un déclencheur y demande d'être propriétaire de la table, ce que le
--    rôle des migrations n'est pas forcément sur le projet hébergé.
--
-- Rien ne change pour un relais existant : ni son statut, ni son lot, ni ses relevés, ni son adresse gardée.
-- Retour arrière : `supabase/retours/20261201220000_lot_1_comptes_et_entree_relais.retour.sql`, à la main.

-- 1. Le profil neutre --------------------------------------------------------------------------------------------------

create table public.profiles (
  id uuid primary key,
  -- Normalisé à l'écriture (`profiles_avant_ecriture`) : sans caractère de contrôle, un seul espace entre les mots.
  display_name text not null default ''
    constraint profiles_display_name check (
      char_length(display_name) <= 80 and display_name = btrim(display_name) and display_name !~ '[[:cntrl:]]'
    ),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now()
);
comment on table public.profiles is
  'Un compte NTanova, même sans école ni rôle : son nom d''affichage. Aucun droit n''en dépend. Lot 1 SaaS (ticket 254).';
comment on column public.profiles.display_name is
  'Le nom que la personne se donne. Modifiable par elle ; jamais une preuve ni un droit.';

-- Le nom d'affichage, tel qu'il s'écrit : contrôles et espaces ramenés à un espace, bords retirés. À la création
-- (serveur d'identité), un nom trop long est coupé : une première connexion n'échoue jamais pour un nom. Ensuite, la
-- personne qui en donne un trop long reçoit le refus de la contrainte (23514).
create function public.profiles_avant_ecriture() returns trigger
language plpgsql set search_path = '' as $$
begin
  new.display_name := btrim(regexp_replace(coalesce(new.display_name, ''), '[[:cntrl:][:space:]]+', ' ', 'g'));
  if tg_op = 'INSERT' then
    new.display_name := btrim(left(new.display_name, 80));
  else
    new.updated_at := now();
  end if;
  return new;
end;
$$;
revoke all on function public.profiles_avant_ecriture() from public, anon, authenticated, service_role;
create trigger profiles_avant_ecriture before insert or update on public.profiles
  for each row execute function public.profiles_avant_ecriture();

-- Chacun lit son profil et change son nom d'affichage ; personne ne crée, n'efface ni ne lit le profil d'un autre par
-- l'API. L'identifiant et les dates ne se réécrivent pas (droit par colonne).
alter table public.profiles enable row level security;
revoke all on table public.profiles from public, anon, authenticated, service_role;
grant select on table public.profiles to authenticated;
grant update (display_name) on table public.profiles to authenticated;
create policy "Chacun lit son profil" on public.profiles
  for select to authenticated using (id = (select public.current_user_id()));
create policy "Chacun change son nom d'affichage" on public.profiles
  for update to authenticated
  using (id = (select public.current_user_id()))
  with check (id = (select public.current_user_id()));

-- Créer le profil d'un compte : le serveur d'identité l'appelle, comme `register_relay` ; aucun rôle de l'API.
-- Rejouable : un profil existant n'est jamais réécrit.
create function public.register_account(p_id uuid, p_display_name text) returns void
language sql set search_path = '' as $$
  insert into public.profiles (id, display_name)
  values (p_id, left(coalesce(p_display_name, ''), 400))
  on conflict (id) do nothing;
$$;
comment on function public.register_account(uuid, text) is
  'Crée le profil neutre d''un compte, sans rien d''autre. Aucun rôle de l''API ne l''appelle.';
revoke all on function public.register_account(uuid, text) from public, anon, authenticated, service_role;

-- Un relais est un compte : son inscription crée aussi le profil, s'il manque (même nom que son prénom).
create or replace function public.register_relay(p_id uuid, p_google_sub text, p_first_name text) returns void
language sql security definer set search_path = '' as $$
  insert into public.profiles (id, display_name)
  values (p_id, left(coalesce(p_first_name, ''), 400))
  on conflict (id) do nothing;
  insert into public.relais (id, google_sub, prenom)
  values (p_id, nullif(p_google_sub, ''), left(coalesce(p_first_name, ''), 60))
  on conflict (id) do nothing;
$$;

-- Les relais déjà inscrits : leur profil prend le prénom que l'administration connaît. Les autres comptes suivent dans la
-- couche Supabase, puis les administrateurs.
insert into public.profiles (id, display_name)
select r.id, r.prenom from public.relais r
on conflict (id) do nothing;

-- 2. La transition : la candidature relais exigée, ou pas encore ---------------------------------------------------------

create table prive.reglages_comptes (
  ligne boolean primary key default true constraint reglages_comptes_une_ligne check (ligne),
  candidature_relais_exigee boolean not null default false,
  change_le timestamptz not null default now(),
  change_par text not null default session_user
);
insert into prive.reglages_comptes default values;

-- Qui a exigé ou levé la candidature, quand et pourquoi.
create table prive.journal_comptes (
  id bigint generated always as identity primary key,
  le timestamptz not null default now(),
  quoi text not null
    constraint journal_comptes_quoi check (quoi in ('candidature_relais_exigee', 'candidature_relais_levee')),
  motif text not null constraint journal_comptes_motif check (length(btrim(motif)) between 3 and 500),
  par text not null default session_user
);

alter table prive.reglages_comptes enable row level security;
alter table prive.journal_comptes enable row level security;
revoke all on table prive.reglages_comptes, prive.journal_comptes from public, anon, authenticated, service_role;
revoke all on sequence prive.journal_comptes_id_seq from public, anon, authenticated, service_role;

-- Sans réglage lisible, la candidature est exigée : aucun compte ne devient relais d'office, et la candidature marche.
create function prive.candidature_relais_exigee() returns boolean
language sql stable set search_path = '' as $$
  select coalesce((select r.candidature_relais_exigee from prive.reglages_comptes r where r.ligne), true);
$$;
revoke all on function prive.candidature_relais_exigee() from public, anon, authenticated, service_role;

-- Exiger ou lever la candidature : la maintenance SQL seulement, jamais l'API ; chaque geste est journalisé.
create function prive.exiger_candidature_relais(p_exigee boolean, p_motif text) returns jsonb
language plpgsql volatile set search_path = '' as $$
begin
  if not prive.session_de_maintenance() then
    raise exception 'Réservé à la maintenance SQL.' using errcode = '42501';
  end if;
  if p_exigee is null or length(btrim(coalesce(p_motif, ''))) < 3 then
    raise exception 'Dire oui ou non, et pourquoi.' using errcode = '22023';
  end if;
  update prive.reglages_comptes
  set candidature_relais_exigee = p_exigee, change_le = now(), change_par = session_user
  where ligne;
  if not found then
    raise exception 'Le réglage des comptes est introuvable.' using errcode = '55000';
  end if;
  insert into prive.journal_comptes (quoi, motif)
  values (case when p_exigee then 'candidature_relais_exigee' else 'candidature_relais_levee' end, btrim(p_motif));
  return jsonb_build_object('candidature_relais_exigee', p_exigee);
end;
$$;
revoke all on function prive.exiger_candidature_relais(boolean, text) from public, anon, authenticated, service_role;

-- 3. Devenir relais se demande -----------------------------------------------------------------------------------------

-- La personne connectée demande à devenir relais : en attente, jusqu'à l'activation par l'administration
-- (`activer_relais`). Rejouable (un double appui, une réponse perdue) ; ne change jamais le statut d'un relais existant.
-- Ce que le serveur d'identité sait du compte (adresse, identifiant Google, prénom) est lu chez lui, au moment de la
-- demande ; sans serveur d'identité branché (un PostgreSQL ordinaire), le prénom vient du profil.
create function public.apply_as_relay() returns public.statut_relais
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
  -- Un identifiant Google déjà porté par un autre relais (un compte effacé puis recréé) : la demande part sans lui ;
  -- l'administration reconnaît la personne à son adresse.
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

-- 4. La couche Supabase -------------------------------------------------------------------------------------------------

create schema if not exists supabase_layer;

-- La candidature lit le compte et son lien Google avec les droits du propriétaire : sans eux, la migration s'arrête ici
-- (rien n'est appliqué) plutôt que de livrer une candidature qui échouerait.
do $$
begin
  if to_regclass('auth.users') is not null and not (
    has_table_privilege(current_user, 'auth.users', 'select')
    and to_regclass('auth.identities') is not null
    and has_table_privilege(current_user, 'auth.identities', 'select')
  ) then
    raise exception 'Le propriétaire ne lit pas auth.users et auth.identities : migration arrêtée.';
  end if;
end;
$$;

-- Ce que Supabase Auth sait d'un compte ouvert : son adresse, son identifiant Google (le lien qu'Auth tient,
-- `auth.identities`, et non les métadonnées que la personne peut réécrire) et le prénom que Google donne. Aucune ligne
-- pour un compte effacé ou bloqué.
create or replace function supabase_layer.identite_du_compte(p_compte uuid)
returns table (email text, google_sub text, prenom text)
language plpgsql stable set search_path = '' as $$
begin
  return query
  select
    nullif(lower(btrim(coalesce(u.email, ''))), ''),
    g.provider_id,
    nullif(btrim(coalesce(g.identity_data ->> 'given_name', '')), '')
  from auth.users u
  left join lateral (
    select i.provider_id, i.identity_data from auth.identities i
    where i.user_id = u.id and i.provider = 'google'
    order by i.created_at
    limit 1
  ) g on true
  where u.id = p_compte
    and u.deleted_at is null
    and (u.banned_until is null or u.banned_until <= now());
end;
$$;
revoke all on function supabase_layer.identite_du_compte(uuid) from public, anon, authenticated, service_role;

-- La première connexion (déclencheur `creer_relais`, nom gardé) : le profil ; le relais en attente seulement tant que
-- la candidature n'est pas exigée (le comportement d'avant, mot pour mot).
create or replace function supabase_layer.register_relay_from_auth() returns trigger
language plpgsql security definer set search_path = '' as $$
declare
  v_prenom text := coalesce(
    new.raw_user_meta_data ->> 'given_name',
    split_part(coalesce(new.raw_user_meta_data ->> 'full_name', new.raw_user_meta_data ->> 'name', ''), ' ', 1)
  );
begin
  perform public.register_account(new.id, v_prenom);
  if not prive.candidature_relais_exigee() then
    perform public.register_relay(
      new.id,
      case when new.raw_app_meta_data ->> 'provider' = 'google' then
        coalesce(new.raw_user_meta_data ->> 'provider_id', new.raw_user_meta_data ->> 'sub')
      end,
      v_prenom,
      new.email
    );
  end if;
  return new;
end;
$$;
revoke all on function supabase_layer.register_relay_from_auth() from public, anon, authenticated, service_role;
comment on function supabase_layer.register_relay_from_auth() is
  'Première connexion : le profil ; le relais en attente tant que la candidature n''est pas exigée. Nom d''avant le lot 1.';

-- Le déclencheur est en place depuis le 01/11 (`20261101200900`) ; sur une base où il manquerait, il est posé (le droit
-- TRIGGER suffit, aucune suppression).
do $$
begin
  if to_regclass('auth.users') is not null
     and not exists (select 1 from pg_trigger where tgname = 'creer_relais' and tgrelid = 'auth.users'::regclass) then
    create trigger creer_relais
      after insert on auth.users
      for each row execute function supabase_layer.register_relay_from_auth();
  end if;
end
$$;

-- Les comptes déjà ouverts qui n'ont pas encore de profil (ni relais) : le prénom que Google a donné. Rejouable.
create or replace function supabase_layer.backfill_profiles() returns integer
language plpgsql security definer set search_path = '' as $$
declare
  v_ajoutes integer := 0;
begin
  if to_regclass('auth.users') is null then
    return 0;
  end if;
  execute $q$
    insert into public.profiles (id, display_name)
    select u.id, left(coalesce(
      u.raw_user_meta_data ->> 'given_name',
      split_part(coalesce(u.raw_user_meta_data ->> 'full_name', u.raw_user_meta_data ->> 'name', ''), ' ', 1)
    ), 400)
    from auth.users u
    where u.deleted_at is null
    on conflict (id) do nothing
  $q$;
  get diagnostics v_ajoutes = row_count;
  return v_ajoutes;
end;
$$;
revoke all on function supabase_layer.backfill_profiles() from public, anon, authenticated, service_role;
select supabase_layer.backfill_profiles();

-- 5. Les administrateurs sans profil encore (un compte d'administration seul), puis le lien relais → profil -------------

insert into public.profiles (id)
select a.id from prive.admins a
on conflict (id) do nothing;

alter table public.relais
  add constraint relais_profil_fkey foreign key (id) references public.profiles (id);
