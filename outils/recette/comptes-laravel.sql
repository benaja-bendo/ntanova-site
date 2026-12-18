-- Adaptateur de la copie isolée uniquement. Le rôle web ne peut ni modifier
-- les comptes ni lire les tables métier directement, même après restauration sans ACL.
revoke all on schema public,prive from public;
revoke execute on all functions in schema public,prive from public;
create role ntanova_comptes login noinherit nobypassrls password :'mdp';
grant connect on database comptes_laravel to ntanova_comptes;
create role ntanova_laravel_lecture login noinherit nobypassrls password :'lecture' connection limit 10;
alter role ntanova_laravel_lecture set default_transaction_read_only = on;
alter role ntanova_laravel_lecture set statement_timeout = '5s';
grant connect on database comptes_laravel to ntanova_laravel_lecture;
grant temporary on database comptes_laravel to ntanova_proprietaire;
set role ntanova_proprietaire;
create schema identite;
grant usage on schema identite to ntanova_comptes;
alter default privileges revoke execute on functions from public;

create temporary table import_comptes(id uuid,courriel text,empreinte text,google text,creation timestamptz,derniere_connexion timestamptz,admissible boolean not null check(admissible)) on commit drop;
create temporary table import_facteurs(id uuid,compte uuid,nom text,genre text not null check(genre='totp'),
  secret text not null check(secret ~ '^[A-Z2-7]{16,128}$')) on commit drop;
create table identite.comptes(
  id uuid primary key, courriel text unique not null check(courriel like '%@recette.invalid'),
  empreinte text check(empreinte ~ '^\$2[aby]\$(0[4-9]|1[0-4])\$[./A-Za-z0-9]{53}$'),
  creation timestamptz, derniere_connexion timestamptz,
  google text unique check(length(google)>0), actif boolean not null default true,
  check(empreinte is not null or google is not null)
);
create table identite.facteurs(
  id uuid primary key, compte uuid not null references identite.comptes on delete cascade,
  nom text not null, secret bytea not null, dernier bigint not null default 0
);
create table identite.sessions(
  empreinte text primary key, compte uuid not null references identite.comptes on delete cascade,
  via_google boolean not null default false,
  facteur uuid references identite.facteurs on delete cascade,
  expiration timestamptz not null default now()+interval '2 hours'
);
grant select on identite.comptes to ntanova_comptes;
grant insert(empreinte,compte,via_google),delete,select on identite.sessions to ntanova_comptes;
grant select(id,compte,nom,dernier) on identite.facteurs to ntanova_comptes;
create view identite.ouvertes as
  select s.empreinte,s.compte,c.courriel,p.display_name,s.facteur,s.via_google
  from identite.sessions s join identite.comptes c on c.id=s.compte
  join public.profiles p on p.id=c.id where c.actif and s.expiration>now();
grant select on identite.ouvertes to ntanova_comptes;

create function identite.secret(p_session text,p_id uuid,p_cle text) returns text
language sql stable security definer set search_path='' as $$
 select extensions.pgp_sym_decrypt(f.secret,p_cle) from identite.facteurs f
 join identite.ouvertes s on s.compte=f.compte where s.empreinte=p_session and f.id=p_id
$$;

-- Consommer le pas de temps et remplacer le jeton ensemble, y compris entre deux navigateurs.
create function identite.confirmer(p_session text,p_id uuid,p_pas bigint,p_nouveau text) returns boolean
language plpgsql security definer set search_path='' as $$
begin
 update identite.facteurs f set dernier=p_pas from identite.ouvertes s
 where s.empreinte=p_session and s.compte=f.compte and f.id=p_id and f.dernier<p_pas;
 if not found then return false; end if;
 update identite.sessions set empreinte=p_nouveau,facteur=p_id where empreinte=p_session;
 if not found then raise exception 'Session fermée'; end if;
 return true;
end $$;

-- Le contexte local est une empreinte de session vivante, sans JWT.
create or replace function public.current_user_id() returns uuid language sql stable set search_path='' as $$
 select compte from identite.ouvertes where empreinte=current_setting('ntanova.session',true)
$$;
create or replace function prive.niveau_du_jeton() returns text language sql stable set search_path='' as $$
 select case when prive.session_ouverte() then 'aal2' else 'aal1' end
$$;
-- Aucun UUID ni niveau fourni par le navigateur ou par l'appelant SQL.
create or replace function prive.session_ouverte() returns boolean language sql stable set search_path='' as $$
 select exists(select from identite.ouvertes where empreinte=current_setting('ntanova.session',true)
  and facteur is not null)
$$;
create function identite.acces(p_session text) returns jsonb
language plpgsql security definer set search_path='' as $$
begin
 perform set_config('ntanova.session',p_session,true);
 if public.current_user_id() is null then return null; end if;
 return jsonb_build_object('admin',public.mon_acces_admin(),'relais',public.est_relais_actif(),
    'mandats',(select coalesce(jsonb_agg(m),'[]') from public.my_school_memberships() m));
end $$;
-- Une seule opération d'essai, contrôlée par le mandat existant.
create function identite.essayer_horaire(p_session text,p_site uuid) returns text
language plpgsql security definer set search_path='' as $$
declare depart jsonb;
begin
 if identite.acces(p_session) is null then raise insufficient_privilege; end if;
 select base into strict depart from public.my_campus_page(p_site,'horaires');
 return (select status::text from public.submit_page_proposal(gen_random_uuid(),p_site,'horaires',depart,'{"shifts":["matin"]}'));
end $$;
revoke all on all functions in schema identite from public;
grant execute on all functions in schema identite to ntanova_comptes;
