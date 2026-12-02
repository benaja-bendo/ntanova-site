-- Retours d'essai du 02/12, session 3 : l'invitation part par courrier, et la personne la retrouve dans « Mon compte ».
--
-- Ce qui change, sans rien retirer :
-- 1. Chaque invitation créée met un courrier dans une file (`prive.school_invitation_mails`). Le courrier ne porte AUCUN jeton :
--    il dit l'établissement, le site, le rôle, la date limite et « connectez-vous avec <adresse invitée> sur <origine>/mon-compte/ ».
--    La preuve reste l'adresse confirmée par le serveur d'identité (`prive.adresse_confirmee`), comme pour le lien à jeton.
-- 2. Le compte connecté lit les invitations en attente à SON adresse confirmée (`my_school_invitations`) et en accepte une par son
--    identifiant (`accept_my_school_invitation`). Le corps de l'acceptation est partagé avec `accept_school_invitation` (jeton) :
--    mêmes refus, mêmes codes (PT404, PT409, PT410, 42501). Les anciens liens `/mon-ecole/#invitation=…` continuent de valoir.
-- 3. Avant d'accepter par un lien à jeton, l'écran montre l'établissement, le site et le rôle (`preview_school_invitation`), avec
--    les mêmes refus : un lien transféré n'apprend rien à une autre adresse.
-- 4. L'administration voit l'état du courrier (`school_invitations_of`) et relance un envoi sans toucher au mandat ni à
--    l'invitation (`resend_school_invitation`).
-- 5. Le service d'alerte existant (`supabase/functions/alerte-messages/`) réserve et marque ces courriers par deux fonctions
--    données au seul `service_role`, avec son propre plafond horaire. Aucun fournisseur ni secret nouveau.
--
-- Additive : une fonction dont la signature ou le type de retour change est supprimée puis recréée dans la même transaction, avec
-- ses droits. Le client d'avant (sans origine, sans colonnes de courrier) fonctionne encore : paramètres par défaut, colonnes en plus.

-- 1. La file des courriers d'invitation ---------------------------------------------------------------------------------------

create table prive.school_invitation_mails (
  invitation_id uuid primary key references prive.school_invitations (id),
  -- L'origine que le courrier cite (essai ou production : la base est commune), contrôlée à l'entrée.
  origin text not null check (origin ~ '^https?://[a-z0-9.:-]+$'),
  -- a_envoyer : pris en charge, en attente du passage ; en_cours : réservé par un passage (bail) ; envoyee : accepté par le
  -- serveur de courrier ; echec : abandonné (adresse refusée ou trois essais) ; sans_objet : l'invitation n'est plus en attente.
  state text not null default 'a_envoyer' check (state in ('a_envoyer', 'en_cours', 'envoyee', 'echec', 'sans_objet')),
  attempts integer not null default 0 check (attempts >= 0),
  message_id uuid not null default gen_random_uuid(),
  requested_at timestamptz not null default now(),
  requested_by uuid,
  resends integer not null default 0 check (resends >= 0),
  next_attempt_at timestamptz not null default now(),
  lease_token uuid unique,
  lease_until timestamptz,
  sent_at timestamptz,
  -- Un code de la liste fermée du service, jamais le texte du serveur de courrier.
  last_error text check (last_error in ('connexion', 'authentification', 'refus_temporaire', 'refus_definitif', 'delai', 'configuration')),
  constraint school_invitation_mails_bail check ((state = 'en_cours') = (lease_token is not null and lease_until is not null)),
  constraint school_invitation_mails_envoi check ((state = 'envoyee') = (sent_at is not null))
);
comment on table prive.school_invitation_mails is
  'Le courrier de chaque invitation (retours d''essai, 02/12) : état, essais, origine citée. Le courrier ne porte aucun jeton.';
create index school_invitation_mails_dues on prive.school_invitation_mails (next_attempt_at) where state in ('a_envoyer', 'en_cours');
create index school_invitation_mails_envoyes on prive.school_invitation_mails (sent_at) where sent_at is not null;
alter table prive.school_invitation_mails enable row level security;
revoke all on table prive.school_invitation_mails from public, anon, authenticated, service_role;

-- L'origine que cite le courrier : celle d'où l'administration invite si elle est connue, sinon l'origine publique réglée.
create function prive.origine_du_courrier(p_origin text) returns text
language sql stable set search_path = '' as $$
  select case
    when lower(btrim(coalesce(p_origin, ''))) in (r.origine_publique, 'https://ntanova.com', 'https://essai.ntanova.com')
      then lower(btrim(p_origin))
    else r.origine_publique
  end
  from prive.reglages_vitrine r
  where r.seul;
$$;

-- Toute invitation créée met son courrier en file, dans la même transaction (l'origine vient du geste, sinon du réglage).
create function prive.invitation_vers_courrier() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  insert into prive.school_invitation_mails (invitation_id, origin, requested_by)
  values (new.id, coalesce(prive.origine_du_courrier(current_setting('ntanova.origine_invitation', true)), 'https://ntanova.com'),
          public.current_user_id());
  return null;
end;
$$;
create trigger invitation_vers_courrier after insert on prive.school_invitations
  for each row execute function prive.invitation_vers_courrier();

-- 2. Inviter : la même fonction, avec l'origine de l'écran (facultative) -------------------------------------------------------

drop function public.invite_school_member(uuid, uuid, text, public.role_ecole, text, public.canal_verification, timestamptz, text, text, integer);
create function public.invite_school_member(
  p_institution uuid,
  p_campus uuid,
  p_scope text,
  p_role public.role_ecole,
  p_email text,
  p_channel public.canal_verification,
  p_verified_at timestamptz,
  p_function text,
  p_note text default null,
  p_valid_days integer default 7,
  p_origin text default null
) returns table (invitation_id uuid, token text, expires_at timestamptz)
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_email text := lower(btrim(coalesce(p_email, '')));
  v_fonction text := btrim(coalesce(p_function, ''));
  v_note text := nullif(btrim(coalesce(p_note, '')), '');
  v_jeton text;
  v_id uuid;
  v_expire timestamptz;
begin
  perform public.exiger_admin_session();
  if p_scope is null or p_scope not in ('site', 'etablissement') or (p_scope = 'site') <> (p_campus is not null) then
    raise exception 'Dire la portée : « site » avec un site, « etablissement » sans site.' using errcode = '22023';
  end if;
  if p_institution is null or p_role is null or p_channel is null or p_verified_at is null then
    raise exception 'L''établissement, le rôle, le canal et la date de la vérification sont nécessaires.' using errcode = '22023';
  end if;
  if p_role = 'tient_la_page' and p_campus is null then
    raise exception 'Tenir la page se fait sur un site : dire lequel.' using errcode = '22023';
  end if;
  if char_length(v_email) > 254 or v_email !~ '^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$' then
    raise exception 'Adresse de connexion invalide.' using errcode = '22023';
  end if;
  if char_length(v_fonction) not between 2 and 80 then
    raise exception 'Noter la fonction de la personne (2 à 80 caractères).' using errcode = '22023';
  end if;
  if char_length(v_note) > 500 or (p_channel = 'autre' and char_length(coalesce(v_note, '')) < 3) then
    raise exception 'Une note de 500 caractères au plus ; elle décrit le canal quand il est « autre ».' using errcode = '22023';
  end if;
  if p_verified_at > now() + interval '5 minutes' then
    raise exception 'La vérification ne se date pas dans le futur.' using errcode = '22023';
  end if;
  if p_valid_days is null or p_valid_days not between 1 and 30 then
    raise exception 'Une invitation vaut de 1 à 30 jours.' using errcode = '22023';
  end if;
  perform prive.verrouiller_perimetre(p_institution, p_campus);
  update prive.school_invitations i
  set status = 'expiree', closed_at = now(), closed_by = public.current_user_id(), close_reason = 'échue'
  where i.status = 'en_attente' and i.expires_at <= now() and i.email = v_email and i.institution_id = p_institution
    and i.campus_id is not distinct from p_campus and i.role = p_role;
  v_jeton := encode(extensions.gen_random_bytes(32), 'hex');
  v_expire := now() + make_interval(days => p_valid_days);
  -- Le déclencheur du courrier lit l'origine du geste dans la transaction, puis l'oublie.
  perform set_config('ntanova.origine_invitation', coalesce(p_origin, ''), true);
  begin
    insert into prive.school_invitations as i (token_hash, email, institution_id, campus_id, role, institution_name,
      campus_name, verified_channel, verified_at, verified_function, verification_note, created_by, expires_at)
    values (sha256(convert_to(v_jeton, 'UTF8')), v_email, p_institution, p_campus, p_role, '',
      case when p_campus is not null then '' end, p_channel, p_verified_at, v_fonction, v_note,
      public.current_user_id(), v_expire)
    returning i.id into v_id;
  exception when unique_violation then
    perform set_config('ntanova.origine_invitation', '', true);
    raise exception 'Une invitation est déjà ouverte pour cette adresse, ce périmètre et ce rôle : l''annuler d''abord.'
      using errcode = '23505';
  end;
  perform set_config('ntanova.origine_invitation', '', true);
  return query select v_id, v_jeton, v_expire;
end;
$$;

-- 3. Accepter : un seul corps, par le jeton ou par l'identifiant ----------------------------------------------------------------

-- Les refus d'une invitation pour un compte, dans l'ordre de l'acceptation : son état, puis l'adresse confirmée. Rend
-- l'identité lue chez le serveur d'identité. Une invitation déjà acceptée par CE compte se traite avant (rejeu).
create function prive.controler_invitation(p_invitation prive.school_invitations, p_compte uuid,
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

-- Le corps de `accept_school_invitation` (lot 1), inchangé dans ses effets, pour une invitation désignée par son identifiant.
create function prive.accepter_invitation(p_id uuid, p_compte uuid)
returns table (membership_id uuid, institution_id uuid, campus_id uuid, role public.role_ecole, status public.statut_mandat)
language plpgsql volatile set search_path = '' as $$
declare
  v_invitation prive.school_invitations;
  v_identite record;
  v_mandat public.school_memberships;
begin
  select * into v_invitation from prive.school_invitations i where i.id = p_id;
  if not found then
    raise exception 'Ce lien d''invitation n''existe pas.' using errcode = 'PT404';
  end if;
  -- Le périmètre d'abord, puis l'invitation : l'ordre d'un rattachement, qui verrouille le site avant ses invitations.
  if v_invitation.status = 'en_attente' then
    begin
      perform prive.verrouiller_perimetre(v_invitation.institution_id, v_invitation.campus_id);
    exception when sqlstate '22023' or sqlstate 'PT404' then
      select * into v_invitation from prive.school_invitations i where i.id = v_invitation.id;
      if v_invitation.status = 'en_attente' then
        raise exception 'Ce site n''est plus actif : l''invitation ne vaut pas pour lui.' using errcode = 'PT410';
      end if;
    end;
  end if;
  select * into v_invitation from prive.school_invitations i where i.id = v_invitation.id for update;

  if v_invitation.status = 'acceptee' and v_invitation.accepted_by = p_compte then
    select * into v_mandat from public.school_memberships m where m.id = v_invitation.membership_id;
    if v_mandat.status = 'actif' then
      return query select v_mandat.id, v_mandat.institution_id, v_mandat.campus_id, v_mandat.role, v_mandat.status;
      return;
    end if;
  end if;
  select * into v_identite from prive.controler_invitation(v_invitation, p_compte);

  perform public.register_account(p_compte, null);
  begin
    insert into public.school_memberships as m (account_id, institution_id, campus_id, role, institution_name,
                                                campus_name, invitation_id)
    values (p_compte, v_invitation.institution_id, v_invitation.campus_id, v_invitation.role, '',
            case when v_invitation.campus_id is not null then '' end, v_invitation.id)
    returning m.* into v_mandat;
  exception when unique_violation then
    select * into v_mandat from public.school_memberships m
    where m.account_id = p_compte and m.institution_id = v_invitation.institution_id
      and m.campus_id is not distinct from v_invitation.campus_id and m.role = v_invitation.role
      and m.status in ('actif', 'suspendu');
    if v_mandat.status is distinct from 'actif' then
      raise exception 'Ce mandat est suspendu : l''administration le rétablit si besoin.' using errcode = 'PT409';
    end if;
  end;
  update prive.school_invitations i
  set status = 'acceptee', accepted_at = now(), accepted_by = p_compte, accepted_google_sub = v_identite.google_sub,
      membership_id = v_mandat.id
  where i.id = v_invitation.id;
  return query select v_mandat.id, v_mandat.institution_id, v_mandat.campus_id, v_mandat.role, v_mandat.status;
end;
$$;

-- Le lien à jeton (lot 1) : même signature, même résultat, le corps partagé.
create or replace function public.accept_school_invitation(p_token text)
returns table (membership_id uuid, institution_id uuid, campus_id uuid, role public.role_ecole, status public.statut_mandat)
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_compte uuid := public.current_user_id();
  v_id uuid;
begin
  if v_compte is null then
    raise exception 'Connectez-vous d''abord.' using errcode = '42501';
  end if;
  if p_token is null or p_token !~ '^[0-9a-f]{64}$' then
    raise exception 'Ce lien d''invitation n''existe pas.' using errcode = 'PT404';
  end if;
  select i.id into v_id from prive.school_invitations i where i.token_hash = sha256(convert_to(p_token, 'UTF8'));
  if v_id is null then
    raise exception 'Ce lien d''invitation n''existe pas.' using errcode = 'PT404';
  end if;
  return query select * from prive.accepter_invitation(v_id, v_compte);
end;
$$;

-- Par l'identifiant lu dans « Mon compte ». Une invitation qui n'est pas à l'adresse confirmée du compte (ni acceptée par lui)
-- n'existe pas pour lui : ni son état, ni son périmètre ne se disent.
create function public.accept_my_school_invitation(p_invitation uuid)
returns table (membership_id uuid, institution_id uuid, campus_id uuid, role public.role_ecole, status public.statut_mandat)
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_compte uuid := public.current_user_id();
  v_email text;
begin
  if v_compte is null then
    raise exception 'Connectez-vous d''abord.' using errcode = '42501';
  end if;
  select a.email into v_email from prive.adresse_confirmee(v_compte) a;
  if not exists (select 1 from prive.school_invitations i
                 where i.id = p_invitation and (i.email = v_email or i.accepted_by = v_compte)) then
    raise exception 'Cette invitation n''existe pas pour ce compte.' using errcode = 'PT404';
  end if;
  return query select * from prive.accepter_invitation(p_invitation, v_compte);
end;
$$;

-- Ce que montre l'écran avant « Accepter », pour un lien à jeton : les mêmes refus que l'acceptation, sans rien ouvrir.
create function public.preview_school_invitation(p_token text)
returns table (invitation_id uuid, institution_name text, campus_name text, role public.role_ecole,
               expires_at timestamptz, accepted boolean)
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
         v_invitation.role, v_invitation.expires_at, v_invitation.status = 'acceptee'
  from (select 1) x
  left join public.institutions i on i.id = v_invitation.institution_id
  left join public.campuses c on c.id = v_invitation.campus_id;
end;
$$;

-- Les invitations en attente, non échues, à l'adresse confirmée du compte connecté, aux noms d'aujourd'hui. Sans adresse
-- confirmée : aucune. Jamais l'empreinte du jeton, ni la vérification, ni qui a invité.
create function public.my_school_invitations()
returns table (invitation_id uuid, institution_id uuid, institution_name text, campus_id uuid, campus_name text,
               role public.role_ecole, created_at timestamptz, expires_at timestamptz)
language sql stable security definer set search_path = '' as $$
  select v.id, v.institution_id, coalesce(i.name, v.institution_name), v.campus_id,
         case when v.campus_id is not null then coalesce(nullif(btrim(c.label), ''), c.slug::text, v.campus_name) end,
         v.role, v.created_at, v.expires_at
  from prive.school_invitations v
  join (select a.email from prive.adresse_confirmee((select public.current_user_id())) a) moi on moi.email = v.email
  left join public.institutions i on i.id = v.institution_id
  left join public.campuses c on c.id = v.campus_id
  where v.status = 'en_attente' and v.expires_at > now()
    and (v.campus_id is null or (c.institution_id = v.institution_id and c.trashed_at is null and c.publication <> 'retiree'))
  order by v.created_at, v.id;
$$;

-- 4. L'administration : l'état du courrier, et la relance ---------------------------------------------------------------------

drop function public.school_invitations_of(uuid);
create function public.school_invitations_of(p_institution uuid)
returns table (invitation_id uuid, email text, campus_id uuid, campus_name text, role public.role_ecole,
               status public.statut_invitation, expired boolean, created_at timestamptz, expires_at timestamptz,
               verified_channel public.canal_verification, verified_at timestamptz, verified_function text,
               accepted_at timestamptz, membership_id uuid, closed_at timestamptz, close_reason text,
               mail_state text, mail_requested_at timestamptz, mail_sent_at timestamptz, mail_error text,
               mail_attempts integer, mail_origin text)
language plpgsql stable security definer set search_path = '' as $$
begin
  perform public.exiger_admin_session();
  return query
  select i.id, i.email, i.campus_id, i.campus_name, i.role, i.status, i.status = 'en_attente' and i.expires_at <= now(),
         i.created_at, i.expires_at, i.verified_channel, i.verified_at, i.verified_function, i.accepted_at,
         i.membership_id, i.closed_at, i.close_reason,
         m.state, m.requested_at, m.sent_at, m.last_error, m.attempts, m.origin
  from prive.school_invitations i
  left join prive.school_invitation_mails m on m.invitation_id = i.id
  where i.institution_id = p_institution
  order by i.created_at desc, i.id;
end;
$$;

-- Repart un courrier échoué (ou déjà parti, si la personne ne l'a pas reçu) : l'invitation et le mandat ne changent pas. Une
-- invitation d'avant cette file reçoit son premier courrier. Refusé pendant qu'un envoi est en cours ou attend son passage.
create function public.resend_school_invitation(p_invitation uuid, p_origin text default null)
returns text
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_invitation prive.school_invitations;
  v_etat text;
begin
  perform public.exiger_admin_session();
  select * into v_invitation from prive.school_invitations i where i.id = p_invitation for update;
  if not found then
    raise exception 'Invitation introuvable.' using errcode = 'PT404';
  end if;
  if v_invitation.status <> 'en_attente' then
    raise exception 'Cette invitation n''est plus en attente : rien à renvoyer.' using errcode = 'PT409';
  end if;
  if v_invitation.expires_at <= now() then
    raise exception 'Cette invitation a expiré : en créer une nouvelle.' using errcode = 'PT410';
  end if;
  select m.state into v_etat from prive.school_invitation_mails m where m.invitation_id = p_invitation for update;
  if v_etat in ('a_envoyer', 'en_cours') then
    raise exception 'Ce courrier attend déjà son envoi.' using errcode = 'PT409';
  end if;
  insert into prive.school_invitation_mails as m (invitation_id, origin, requested_by)
  values (p_invitation, coalesce(prive.origine_du_courrier(p_origin), 'https://ntanova.com'), public.current_user_id())
  on conflict (invitation_id) do update set
    state = 'a_envoyer', attempts = 0, message_id = gen_random_uuid(), requested_at = now(),
    requested_by = excluded.requested_by, resends = m.resends + 1, next_attempt_at = now(), lease_token = null,
    lease_until = null, sent_at = null, last_error = null,
    origin = case when p_origin is null then m.origin else excluded.origin end;
  return 'a_envoyer';
end;
$$;

-- 5. Le service : réserver, marquer -------------------------------------------------------------------------------------------

-- Au plus 30 courriers d'invitation par heure glissante, et 20 par passage : le reste attend le passage suivant, rien ne se perd.
create function prive.claim_school_invitation_mails_at(p_limit integer, p_now timestamptz) returns jsonb
language plpgsql set search_path = '' as $$
declare
  v_heure integer;
  v_place integer;
  v_reserves jsonb;
begin
  -- Une invitation qui n'attend plus (acceptée, annulée, échue) ne reçoit pas de courrier.
  update prive.school_invitation_mails m set state = 'sans_objet', lease_token = null, lease_until = null
  from prive.school_invitations i
  where i.id = m.invitation_id
    and (m.state = 'a_envoyer' or (m.state = 'en_cours' and m.lease_until <= p_now))
    and (i.status <> 'en_attente' or i.expires_at <= p_now);
  select count(*) into v_heure from prive.school_invitation_mails m where m.sent_at > p_now - interval '1 hour';
  v_place := least(greatest(coalesce(p_limit, 20), 1), 20, greatest(30 - v_heure, 0));
  with dues as (
    select m.invitation_id from prive.school_invitation_mails m
    where ((m.state = 'a_envoyer' and m.next_attempt_at <= p_now) or (m.state = 'en_cours' and m.lease_until <= p_now))
    order by m.next_attempt_at, m.invitation_id
    limit v_place
    for update skip locked
  ), prises as (
    update prive.school_invitation_mails m set
      state = 'en_cours', attempts = m.attempts + 1, lease_token = gen_random_uuid(), lease_until = p_now + interval '5 minutes'
    from dues where m.invitation_id = dues.invitation_id
    returning m.invitation_id, m.lease_token, m.message_id, m.origin
  )
  select coalesce(jsonb_agg(jsonb_build_object(
           'lease', p.lease_token, 'message_id', p.message_id, 'origin', p.origin, 'email', i.email,
           'institution', coalesce(e.name, i.institution_name),
           'campus', case when i.campus_id is not null then coalesce(nullif(btrim(c.label), ''), c.slug::text, i.campus_name) end,
           'role', i.role, 'expires_at', i.expires_at) order by i.created_at), '[]')
    into v_reserves
  from prises p
  join prive.school_invitations i on i.id = p.invitation_id
  left join public.institutions e on e.id = i.institution_id
  left join public.campuses c on c.id = i.campus_id;
  return jsonb_build_object('mails', v_reserves, 'sent_last_hour', v_heure);
end;
$$;

-- Le résultat d'un essai, avec le bail reçu. Une adresse refusée par le serveur est un échec tout de suite ; le reste se retente
-- à 5 puis 15 minutes, et devient un échec visible au troisième essai. Un bail périmé et repris ne marque plus rien.
create function prive.report_school_invitation_mail_at(p_lease uuid, p_result text, p_now timestamptz) returns boolean
language plpgsql set search_path = '' as $$
begin
  if p_result is null or p_result not in ('envoyee', 'connexion', 'authentification', 'refus_temporaire', 'refus_definitif', 'delai', 'configuration') then
    raise exception 'Ce résultat n''existe pas.' using errcode = '22023';
  end if;
  update prive.school_invitation_mails m set
    state = case when p_result = 'envoyee' then 'envoyee'
                 when p_result = 'refus_definitif' or m.attempts >= 3 then 'echec'
                 else 'a_envoyer' end,
    sent_at = case when p_result = 'envoyee' then p_now end,
    last_error = case when p_result <> 'envoyee' then p_result end,
    next_attempt_at = p_now + case when m.attempts <= 1 then interval '5 minutes' else interval '15 minutes' end,
    lease_token = null, lease_until = null
  where m.lease_token = p_lease and m.state = 'en_cours';
  return found;
end;
$$;

create function public.claim_school_invitation_mails(p_limit integer default 20) returns jsonb
language plpgsql security definer set search_path = '' as $$
begin
  return prive.claim_school_invitation_mails_at(p_limit, clock_timestamp());
end;
$$;
comment on function public.claim_school_invitation_mails(integer) is
  'Réserver des courriers d''invitation (service d''alerte seulement) : adresse invitée, établissement, site, rôle, échéance, origine. Jamais le jeton.';

create function public.report_school_invitation_mail(p_lease uuid, p_result text) returns boolean
language plpgsql security definer set search_path = '' as $$
begin
  return prive.report_school_invitation_mail_at(p_lease, p_result, clock_timestamp());
end;
$$;

-- 6. Les invitations d'avant cette file : aucun courrier rétroactif. Elles se lisent « créée » ; « Envoyer par courrier » en
-- envoie un sur ordre de l'administration.

-- 7. Les droits ---------------------------------------------------------------------------------------------------------------

revoke all on function
  prive.origine_du_courrier(text), prive.invitation_vers_courrier(), prive.controler_invitation(prive.school_invitations, uuid),
  prive.accepter_invitation(uuid, uuid), prive.claim_school_invitation_mails_at(integer, timestamptz),
  prive.report_school_invitation_mail_at(uuid, text, timestamptz),
  public.invite_school_member(uuid, uuid, text, public.role_ecole, text, public.canal_verification, timestamptz, text, text, integer, text),
  public.accept_school_invitation(text), public.accept_my_school_invitation(uuid), public.preview_school_invitation(text),
  public.my_school_invitations(), public.school_invitations_of(uuid), public.resend_school_invitation(uuid, text),
  public.claim_school_invitation_mails(integer), public.report_school_invitation_mail(uuid, text)
from public, anon, authenticated, service_role;
grant execute on function
  public.invite_school_member(uuid, uuid, text, public.role_ecole, text, public.canal_verification, timestamptz, text, text, integer, text),
  public.accept_school_invitation(text), public.accept_my_school_invitation(uuid), public.preview_school_invitation(text),
  public.my_school_invitations(), public.school_invitations_of(uuid), public.resend_school_invitation(uuid, text)
to authenticated;
grant execute on function public.claim_school_invitation_mails(integer), public.report_school_invitation_mail(uuid, text)
to service_role;

comment on function public.invite_school_member(uuid, uuid, text, public.role_ecole, text, public.canal_verification, timestamptz, text, text, integer, text) is
  'Administration : invitation nominative à un mandat, après vérification auprès de l''établissement. Rend le jeton une fois ; met le courrier (sans jeton) en file.';
comment on function public.accept_my_school_invitation(uuid) is
  'Le compte connecté accepte une invitation à son adresse confirmée, lue dans « Mon compte ». Mêmes refus que le lien à jeton.';
comment on function public.my_school_invitations() is
  'Les invitations en attente, non échues, à l''adresse confirmée du compte connecté.';
comment on function public.preview_school_invitation(text) is
  'Ce que l''écran montre avant d''accepter un lien à jeton : établissement, site, rôle. Mêmes refus que l''acceptation.';
comment on function public.resend_school_invitation(uuid, text) is
  'Administration : renvoie le courrier d''une invitation en attente, sans toucher à l''invitation ni au mandat.';
