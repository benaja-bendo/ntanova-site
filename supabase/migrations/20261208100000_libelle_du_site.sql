-- Ticket 291 (revue de la PR 293) : le libellé brut du site, à côté du nom affiché.
--
-- Quand un site n'a pas de libellé, les lectures de l'espace école rendent son identifiant (`slug`) dans `campus_name`
-- (`coalesce(nullif(btrim(label), ''), slug)`). L'écran ne peut pas distinguer un vrai nom (« annexe ») d'un identifiant
-- d'après sa forme. Chaque lecture rend désormais aussi `campus_label` : le libellé tel qu'il est écrit, nul quand il
-- manque. `campus_name` ne change pas : le code en ligne d'avant cette migration le lit.
--
-- Fonctions : `my_school_invitations`, `preview_school_invitation`, `my_school_memberships`, `my_proposable_sites`,
-- `my_campus_page` et `my_institution_statement` (pour le site et pour chaque site de la liste, clé `campus_label`).
-- Le type de retour change : `drop` puis `create`, même définition sinon (`security definer`, `search_path = ''`), puis les
-- mêmes droits (rien pour `anon`, exécution pour `authenticated`) et les mêmes commentaires.
--
-- Additive : le code d'avant fonctionne sur cette base (une colonne de plus en fin de ligne, une clé de plus dans `sites`).
-- Le code de ce lot la lit et retombe sur l'affichage d'avant si elle manque. Appliquer avant la mise en ligne de ce code.
-- Retour arrière : `supabase/retours/20261208100000_libelle_du_site.retour.sql`.

drop function public.my_school_invitations();
drop function public.preview_school_invitation(text);
drop function public.my_school_memberships();
drop function public.my_proposable_sites();
drop function public.my_campus_page(uuid, text);
drop function public.my_institution_statement(uuid);

create function public.my_school_invitations()
returns table (invitation_id uuid, institution_id uuid, institution_name text, campus_id uuid, campus_name text,
               role public.role_ecole, created_at timestamptz, expires_at timestamptz, campus_label text)
language sql stable security definer set search_path = '' as $$
  select v.id, v.institution_id, coalesce(i.name, v.institution_name), v.campus_id,
         case when v.campus_id is not null then coalesce(nullif(btrim(c.label), ''), c.slug::text, v.campus_name) end,
         v.role, v.created_at, v.expires_at,
         case when v.campus_id is not null then nullif(btrim(c.label), '') end
  from prive.school_invitations v
  join (select a.email from prive.adresse_confirmee((select public.current_user_id())) a) moi on moi.email = v.email
  left join public.institutions i on i.id = v.institution_id
  left join public.campuses c on c.id = v.campus_id
  where v.status = 'en_attente' and v.expires_at > now()
    and (v.campus_id is null or (c.institution_id = v.institution_id and c.trashed_at is null and c.publication <> 'retiree'))
  order by v.created_at, v.id;
$$;

create function public.preview_school_invitation(p_token text)
returns table (invitation_id uuid, institution_name text, campus_name text, role public.role_ecole,
               expires_at timestamptz, accepted boolean, campus_label text)
language plpgsql stable security definer set search_path = '' as $$
declare
  v_compte uuid := public.current_user_id();
  v_invitation prive.school_invitations;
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
  if not (v_invitation.status = 'acceptee' and v_invitation.accepted_by = v_compte) then
    perform prive.controler_invitation(v_invitation, v_compte);
    if v_invitation.campus_id is not null and not exists (
      select 1 from public.campuses c
      where c.id = v_invitation.campus_id and c.institution_id = v_invitation.institution_id and c.trashed_at is null
        and c.publication <> 'retiree') then
      raise exception 'Ce site n''est plus actif : l''invitation ne vaut pas pour lui.' using errcode = 'PT410';
    end if;
  end if;
  return query
  select v_invitation.id, coalesce(i.name, v_invitation.institution_name),
         case when v_invitation.campus_id is not null
              then coalesce(nullif(btrim(c.label), ''), c.slug::text, v_invitation.campus_name) end,
         v_invitation.role, v_invitation.expires_at, v_invitation.status = 'acceptee',
         case when v_invitation.campus_id is not null then nullif(btrim(c.label), '') end
  from (select 1) x
  left join public.institutions i on i.id = v_invitation.institution_id
  left join public.campuses c on c.id = v_invitation.campus_id;
end;
$$;

create function public.my_school_memberships()
returns table (membership_id uuid, institution_id uuid, institution_name text, campus_id uuid, campus_name text,
               role public.role_ecole, status public.statut_mandat, granted_at timestamptz, campus_label text)
language sql stable security definer set search_path = '' as $$
  select m.id, m.institution_id, coalesce(i.name, m.institution_name), m.campus_id,
         case when m.campus_id is not null then coalesce(nullif(btrim(c.label), ''), c.slug::text, m.campus_name) end,
         m.role, m.status, m.granted_at,
         case when m.campus_id is not null then nullif(btrim(c.label), '') end
  from public.school_memberships m
  left join public.institutions i on i.id = m.institution_id
  left join public.campuses c on c.id = m.campus_id
  where m.account_id = (select public.current_user_id()) and m.status in ('actif', 'suspendu')
  order by m.granted_at, m.id;
$$;

create function public.my_proposable_sites()
returns table (campus_id uuid, institution_id uuid, institution_name text, campus_name text, public_number text,
               published boolean, campus_label text)
language sql stable security definer set search_path = '' as $$
  select distinct on (c.id) c.id, c.institution_id, i.name, coalesce(nullif(btrim(c.label), ''), c.slug::text),
         c.public_number::text, c.publication = 'publiee', nullif(btrim(c.label), '')
  from public.school_memberships m
  join public.campuses c on c.institution_id = m.institution_id and (m.campus_id = c.id or m.campus_id is null)
  join public.institutions i on i.id = c.institution_id
  where m.account_id = (select public.current_user_id()) and m.status = 'actif'
    and c.trashed_at is null and c.publication <> 'retiree'
  order by c.id;
$$;

create function public.my_campus_page(p_campus uuid, p_rubric text)
returns table (campus_id uuid, institution_name text, campus_name text, public_number text, published boolean,
               shifts text[], shifts_source text, shifts_declared_on date, base jsonb, entries_open boolean,
               campus_label text)
language plpgsql stable security definer set search_path = '' as $$
begin
  if p_rubric is null or p_rubric not in ('horaires', 'equipements') then
    raise exception 'Cette rubrique ne se corrige pas encore depuis l''espace école.' using errcode = '22023';
  end if;
  if not public.school_membership_allows(p_campus, 'proposer_site') then
    raise exception 'Votre accès ne permet pas de proposer une correction pour ce site.' using errcode = '42501';
  end if;
  return query
  select c.id, i.name, coalesce(nullif(btrim(c.label), ''), c.slug::text), c.public_number::text, c.publication = 'publiee',
         coalesce((select array_agg(s order by s) from unnest(c.shifts::text[]) s), '{}'::text[]),
         c.shifts_source, c.shifts_declared_on, prive.base_de_rubrique(c, p_rubric), prive.propositions_ouvertes(),
         nullif(btrim(c.label), '')
  from public.campuses c join public.institutions i on i.id = c.institution_id
  where c.id = p_campus;
end;
$$;

create function public.my_institution_statement(p_campus uuid)
returns table (campus_id uuid, institution_id uuid, institution_name text, campus_name text, public_number text,
               published boolean, body text, stated_on date, source text, base jsonb, entries_open boolean,
               can_propose boolean, sites jsonb, campus_label text)
language plpgsql stable security definer set search_path = '' as $$
begin
  if not public.school_membership_allows(p_campus, 'proposer_site') then
    raise exception 'Votre accès ne permet pas de lire la page de ce site.' using errcode = '42501';
  end if;
  return query
  select c.id, c.institution_id, i.name, coalesce(nullif(btrim(c.label), ''), c.slug::text), c.public_number::text,
         c.publication = 'publiee', s.body, s.stated_on,
         case when s.institution_id is null then null
              when (select h.channel from prive.campus_statement_agreements h
                    where h.institution_id = c.institution_id order by h.id desc limit 1) = 'espace_ecole' then 'ecole'
              else 'administration' end,
         prive.base_de_rubrique(c, 'mot'), prive.propositions_ouvertes(),
         public.school_membership_allows(p_campus, 'proposer_commun'),
         (select coalesce(jsonb_agg(jsonb_build_object(
                    'campus_id', k.id, 'campus_name', coalesce(nullif(btrim(k.label), ''), k.slug::text),
                    'campus_label', nullif(btrim(k.label), ''),
                    'public_number', k.public_number::text, 'published', k.publication = 'publiee',
                    'confirmed', k.verification_state = 'verifiee',
                    'shows_statement', k.publication = 'publiee' and k.verification_state = 'verifiee')
                  order by coalesce(nullif(btrim(k.label), ''), k.slug::text), k.id), '[]'::jsonb)
          from public.campuses k
          where k.institution_id = c.institution_id and k.trashed_at is null and k.publication <> 'retiree'
            -- Un mandat de site ne lit des autres sites que ceux qui sont publiés : leur nom est déjà public, celui d'un
            -- site en préparation ne l'est pas (relecture de la PR 289).
            and (k.id = c.id or k.publication = 'publiee'
                 or public.school_membership_allows(p_campus, 'proposer_commun'))),
         nullif(btrim(c.label), '')
  from public.campuses c
  join public.institutions i on i.id = c.institution_id
  left join public.institution_statements s on s.institution_id = c.institution_id
  where c.id = p_campus;
end;
$$;

revoke all on function
  public.my_school_invitations(), public.preview_school_invitation(text), public.my_school_memberships(),
  public.my_proposable_sites(), public.my_campus_page(uuid, text), public.my_institution_statement(uuid)
from public, anon, authenticated, service_role;
grant execute on function
  public.my_school_invitations(), public.preview_school_invitation(text), public.my_school_memberships(),
  public.my_proposable_sites(), public.my_campus_page(uuid, text), public.my_institution_statement(uuid)
to authenticated;

comment on function public.my_school_invitations() is
  'Les invitations en attente, non échues, à l''adresse confirmée du compte connecté.';
comment on function public.preview_school_invitation(text) is
  'Ce que l''écran montre avant d''accepter un lien à jeton : établissement, site, rôle. Mêmes refus que l''acceptation.';
comment on function public.my_institution_statement(uuid) is
  'Le mot de la direction de l''établissement d''un site, sa provenance et sa version de départ, le droit de le proposer (`proposer_commun`) et les pages où il paraît.';
