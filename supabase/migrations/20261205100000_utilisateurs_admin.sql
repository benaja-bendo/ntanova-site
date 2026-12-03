-- Lot C des retours du 03/12/2026 : retrouver et gérer une personne dans l'administration (« Utilisateurs »).
--
-- Une ligne par profil (`public.profiles`), profil sans accès compris ; les droits se réunissent par identifiant de compte :
-- la qualité d'administrateur (`prive.admins`), le relais (`public.relais`) et les mandats d'école
-- (`public.school_memberships`). Une personne relais et mandatée par deux écoles est UNE ligne.
--
-- 1. `public.relais.applied_at` : le moment du geste volontaire « Devenir relais » (`apply_as_relay`), écrit par lui seul.
--    Avant la bascule G12 (la candidature exigée, le 02/12/2026 à 22 h 38 UTC), une première connexion pouvait créer un
--    relais en attente : sa date ne dit pas qui a voulu le rôle. Ces lignes restent sans `applied_at` et se lisent
--    « Origine à vérifier ». Un relais créé pendant que la candidature était exigée (`prive.journal_comptes`) ne l'a été
--    que par `apply_as_relay` : sa date de création est celle de sa candidature, reportée ici.
-- 2. `prive.exiger_admin_aal2()` : ces données sont nominatives. La garde exige un administrateur ET une session en `aal2`
--    encore ouverte, quel que soit le réglage global (`prive.reglages_securite`, qui peut être éteint). La maintenance SQL
--    passe, comme partout. Refus : `42501` (pas administrateur), `PT403` (administrateur sans second facteur vérifié).
-- 3. `public.admin_accounts(p_query, p_filter, p_limit, p_offset)` : la liste, recherche et pagination côté serveur. La
--    recherche porte sur le nom d'affichage, le prénom du relais et l'adresse de connexion (lue chez Supabase Auth par la
--    couche `supabase_layer`, jamais par l'API d'énumération Auth) ; elle part dans le corps d'un POST, jamais dans une
--    adresse. Les filtres se cumulent côté données : une personne peut être dans plusieurs ; les compteurs le disent.
-- 4. `public.admin_account(p_account)` : la fiche d'une personne : identité, dates dont la provenance est connue, relais et
--    origine, mandats ouverts puis anciens, invitations en attente à son adresse ; de quoi ouvrir l'accès de chaque école.
--
-- Aucune écriture nouvelle pour l'administration : les gestes restent ceux d'avant (`activer_relais`,
-- `change_school_membership`…), qui gardent leurs propres contrôles.
-- Additive : le code d'avant fonctionne sur cette base ; le code de ce lot l'exige (appliquer la migration d'abord).
-- Retour arrière : `supabase/retours/20261205100000_utilisateurs_admin.retour.sql`.

-- 1. La date de la candidature relais ---------------------------------------------------------------------------------

alter table public.relais add column applied_at timestamptz;
comment on column public.relais.applied_at is
  'Le moment où la personne a demandé à devenir relais (`apply_as_relay`). Nul : inscrit à la première connexion avant que la candidature soit exigée, origine à vérifier.';

-- Créé pendant que la candidature était exigée : seul `apply_as_relay` a pu créer la ligne, à ce moment-là.
update public.relais r set applied_at = r.cree_le
where r.applied_at is null
  and (
    select j.quoi from prive.journal_comptes j
    where j.le <= r.cree_le
    order by j.le desc, j.id desc
    limit 1
  ) = 'candidature_relais_exigee';

-- Même définition que le lot 1 (`20261201220000`), plus la date du geste quand c'est lui qui crée le relais.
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
  -- Le relais vient d'être créé par ce geste (aucune ligne avant lui) : sa candidature est datée.
  update public.relais r set applied_at = coalesce(r.applied_at, r.cree_le)
  where r.id = v_compte and r.applied_at is null;
  select r.statut into v_statut from public.relais r where r.id = v_compte;
  return v_statut;
end;
$$;
comment on function public.apply_as_relay() is
  'Le compte connecté demande à devenir relais (en attente), daté (`relais.applied_at`). Rejouable ; ne change jamais un statut existant.';
revoke all on function public.apply_as_relay() from public, anon, authenticated, service_role;
grant execute on function public.apply_as_relay() to authenticated;

-- 2. La garde des données nominatives ------------------------------------------------------------------------------------

create function prive.exiger_admin_aal2() returns void
language plpgsql stable security definer set search_path = '' as $$
begin
  if prive.session_de_maintenance() then
    return;
  end if;
  if not exists (select 1 from prive.admins a where a.id = (select public.current_user_id())) then
    raise exception 'Réservé à l''administration.' using errcode = '42501';
  end if;
  if prive.niveau_du_jeton() <> 'aal2' or not prive.session_ouverte() then
    raise exception 'Les comptes se lisent avec la double vérification.' using errcode = 'PT403';
  end if;
end;
$$;
comment on function prive.exiger_admin_aal2() is
  'Administration en aal2 (session ouverte), quel que soit le réglage global ; ou maintenance SQL. 42501 sinon, PT403 sans second facteur.';
revoke all on function prive.exiger_admin_aal2() from public, anon, authenticated, service_role;

-- 3. Les adresses et dates des comptes -----------------------------------------------------------------------------------

-- Ce que Supabase Auth sait de chaque compte non effacé : son adresse, sa création, sa dernière connexion. Aucun rôle de
-- l'API ne l'exécute ; l'administration n'y passe que par `admin_accounts` et `admin_account`.
create schema if not exists supabase_layer;
create or replace function supabase_layer.comptes_d_auth()
returns table (account_id uuid, email text, created_at timestamptz, last_sign_in_at timestamptz)
language plpgsql stable set search_path = '' as $$
begin
  return query
  select u.id, nullif(lower(btrim(coalesce(u.email, ''))), ''), u.created_at, u.last_sign_in_at
  from auth.users u
  where u.deleted_at is null;
end;
$$;
revoke all on function supabase_layer.comptes_d_auth() from public, anon, authenticated, service_role;

-- Sans serveur d'identité (un PostgreSQL ordinaire, la base restaurée sans Supabase) : rien ; l'adresse vient alors de
-- celle gardée pour les relais (`prive.relay_identity`).
create function prive.comptes_d_auth()
returns table (account_id uuid, email text, created_at timestamptz, last_sign_in_at timestamptz)
language plpgsql stable set search_path = '' as $$
begin
  if to_regprocedure('supabase_layer.comptes_d_auth()') is not null then
    return query select * from supabase_layer.comptes_d_auth();
  end if;
end;
$$;
revoke all on function prive.comptes_d_auth() from public, anon, authenticated, service_role;

-- Une ligne par profil, ses accès réunis par identifiant de compte.
create function prive.comptes_vus()
returns table (
  account_id uuid,
  display_name text,
  email text,
  profile_created_at timestamptz,
  account_created_at timestamptz,
  last_sign_in_at timestamptz,
  is_admin boolean,
  relay_status public.statut_relais,
  relay_first_name text,
  open_memberships integer,
  schools integer,
  -- Parmi ces établissements, ceux dont tous les accès ouverts sont suspendus : aucune école active là.
  suspended_schools integer
)
language sql stable set search_path = '' as $$
  select
    p.id,
    p.display_name,
    coalesce(a.email, ri.email),
    p.created_at,
    a.created_at,
    a.last_sign_in_at,
    exists (select 1 from prive.admins x where x.id = p.id),
    r.statut,
    r.prenom,
    (select count(*)::integer from public.school_memberships m
     where m.account_id = p.id and m.status in ('actif', 'suspendu')),
    (select count(distinct m.institution_id)::integer from public.school_memberships m
     where m.account_id = p.id and m.status in ('actif', 'suspendu')),
    (select count(*)::integer from (
       select m.institution_id from public.school_memberships m
       where m.account_id = p.id and m.status in ('actif', 'suspendu')
       group by m.institution_id
       having bool_and(m.status = 'suspendu')) s)
  from public.profiles p
  left join public.relais r on r.id = p.id
  left join prive.relay_identity ri on ri.relay_id = p.id
  left join prive.comptes_d_auth() a on a.account_id = p.id;
$$;
revoke all on function prive.comptes_vus() from public, anon, authenticated, service_role;

-- 4. La liste --------------------------------------------------------------------------------------------------------

-- Un motif `like` littéral : `\`, `%` et `_` n'y sont jamais des jokers.
create function prive.motif_litteral(p_texte text) returns text
language sql immutable set search_path = '' as $$
  select '%' || replace(replace(replace(p_texte, '\', '\\'), '%', '\%'), '_', '\_') || '%';
$$;
revoke all on function prive.motif_litteral(text) from public, anon, authenticated, service_role;

create function public.admin_accounts(
  p_query text default null,
  p_filter text default null,
  p_limit integer default 30,
  p_offset integer default 0
) returns jsonb
language plpgsql stable security definer set search_path = '' as $$
declare
  v_q text := nullif(btrim(coalesce(p_query, '')), '');
  v_filtre text := nullif(btrim(coalesce(p_filter, '')), '');
  v_nom text;
  v_adresse text;
  v_limite integer := least(greatest(coalesce(p_limit, 30), 1), 100);
  v_decalage integer := greatest(coalesce(p_offset, 0), 0);
  v_resultat jsonb;
begin
  perform prive.exiger_admin_aal2();
  if v_filtre is not null
     and v_filtre not in ('sans_acces', 'candidatures', 'relais_actifs', 'avec_ecole', 'administration') then
    raise exception 'Filtre inconnu.' using errcode = '22023';
  end if;
  if char_length(coalesce(v_q, '')) > 120 then
    raise exception 'Recherche trop longue (120 caractères au plus).' using errcode = '22023';
  end if;
  v_nom := prive.motif_litteral(public.norm_text(coalesce(v_q, '')));
  v_adresse := prive.motif_litteral(lower(coalesce(v_q, '')));

  with vus as (
    select * from prive.comptes_vus()
  ), trouves as (
    select v.*,
      (not v.is_admin and v.relay_status is null and v.open_memberships = 0) as sans_acces
    from vus v
    where v_q is null
      or public.norm_text(v.display_name) like v_nom
      or public.norm_text(coalesce(v.relay_first_name, '')) like v_nom
      or coalesce(v.email, '') like v_adresse
  ), filtres as (
    select t.* from trouves t
    where v_filtre is null
      or (v_filtre = 'sans_acces' and t.sans_acces)
      or (v_filtre = 'candidatures' and t.relay_status = 'en_attente')
      or (v_filtre = 'relais_actifs' and t.relay_status = 'actif')
      or (v_filtre = 'avec_ecole' and t.open_memberships > 0)
      or (v_filtre = 'administration' and t.is_admin)
  ), page as (
    select f.* from filtres f
    order by (f.display_name = ''), public.norm_text(f.display_name), f.email nulls last, f.account_id
    limit v_limite offset v_decalage
  )
  select jsonb_build_object(
    'total', (select count(*) from filtres),
    'counts', jsonb_build_object(
      'tous', (select count(*) from trouves),
      'sans_acces', (select count(*) from trouves where sans_acces),
      'candidatures', (select count(*) from trouves where relay_status = 'en_attente'),
      'relais_actifs', (select count(*) from trouves where relay_status = 'actif'),
      'avec_ecole', (select count(*) from trouves where open_memberships > 0),
      'administration', (select count(*) from trouves where is_admin)
    ),
    'rows', coalesce((
      select jsonb_agg(jsonb_build_object(
        'account_id', p.account_id,
        'display_name', p.display_name,
        'email', p.email,
        'is_admin', p.is_admin,
        'relay_status', p.relay_status,
        'relay_first_name', p.relay_first_name,
        'relay_applied', (select r.applied_at is not null from public.relais r where r.id = p.account_id),
        'schools', p.schools,
        'suspended_schools', p.suspended_schools,
        'open_memberships', p.open_memberships
      ) order by (p.display_name = ''), public.norm_text(p.display_name), p.email nulls last, p.account_id)
      from page p
    ), '[]'::jsonb)
  ) into v_resultat;
  return v_resultat;
end;
$$;
comment on function public.admin_accounts(text, text, integer, integer) is
  'Lot C : les profils, une ligne par compte, avec leurs accès réunis ; recherche (nom, adresse), filtre, page. Administration en aal2.';
revoke all on function public.admin_accounts(text, text, integer, integer) from public, anon, authenticated, service_role;
grant execute on function public.admin_accounts(text, text, integer, integer) to authenticated;

-- 5. La fiche d'une personne ------------------------------------------------------------------------------------------

-- Un site de l'établissement à ouvrir dans l'administration : celui du mandat s'il existe encore, sinon le premier site
-- de l'établissement hors corbeille. Nul s'il n'en reste aucun.
create function prive.site_a_ouvrir(p_institution uuid, p_campus uuid) returns uuid
language sql stable set search_path = '' as $$
  select coalesce(
    (select c.id from public.campuses c where c.id = p_campus and c.trashed_at is null),
    (select c.id from public.campuses c
     where c.institution_id = p_institution and c.trashed_at is null
     order by c.created_at, c.id limit 1)
  );
$$;
revoke all on function prive.site_a_ouvrir(uuid, uuid) from public, anon, authenticated, service_role;

create function public.admin_account(p_account uuid) returns jsonb
language plpgsql stable security definer set search_path = '' as $$
declare
  v jsonb;
  v_email text;
begin
  perform prive.exiger_admin_aal2();
  select to_jsonb(c) into v from prive.comptes_vus() c where c.account_id = p_account;
  if v is null then
    raise exception 'Ce compte est introuvable.' using errcode = 'PT404';
  end if;
  v_email := v ->> 'email';
  return v
    || jsonb_build_object(
      'relay', (
        select jsonb_build_object(
          'status', r.statut,
          'first_name', r.prenom,
          'lot_id', r.lot_id,
          'lot_name', (select l.nom from public.lots l where l.id = r.lot_id),
          'created_at', r.cree_le,
          'applied_at', r.applied_at,
          'activated_at', r.active_le,
          'submissions', (select count(*) from public.field_submissions s where s.relay_id = r.id)
        )
        from public.relais r where r.id = p_account
      ),
      'memberships', coalesce((
        select jsonb_agg(jsonb_build_object(
          'membership_id', m.id,
          'institution_id', m.institution_id,
          'institution_name', coalesce(i.name, m.institution_name),
          'campus_id', m.campus_id,
          'campus_name', m.campus_name,
          'role', m.role,
          'status', m.status,
          'granted_at', m.granted_at,
          'status_changed_at', m.status_changed_at,
          'revoked_at', m.revoked_at,
          'open_campus_id', prive.site_a_ouvrir(m.institution_id, m.campus_id)
        ) order by (m.status = 'retire'), m.granted_at, m.id)
        from public.school_memberships m
        left join public.institutions i on i.id = m.institution_id
        where m.account_id = p_account
      ), '[]'::jsonb),
      'invitations', coalesce((
        select jsonb_agg(jsonb_build_object(
          'invitation_id', s.id,
          'institution_id', s.institution_id,
          'institution_name', coalesce(i.name, s.institution_name),
          'campus_id', s.campus_id,
          'campus_name', s.campus_name,
          'role', s.role,
          'created_at', s.created_at,
          'expires_at', s.expires_at,
          'expired', s.expires_at <= now(),
          'open_campus_id', prive.site_a_ouvrir(s.institution_id, s.campus_id)
        ) order by s.created_at, s.id)
        from prive.school_invitations s
        left join public.institutions i on i.id = s.institution_id
        where v_email is not null and s.email = v_email and s.status = 'en_attente'
      ), '[]'::jsonb)
    );
end;
$$;
comment on function public.admin_account(uuid) is
  'Lot C : la fiche d''une personne (identité, relais et son origine, mandats, invitations en attente). Administration en aal2.';
revoke all on function public.admin_account(uuid) from public, anon, authenticated, service_role;
grant execute on function public.admin_account(uuid) to authenticated;
