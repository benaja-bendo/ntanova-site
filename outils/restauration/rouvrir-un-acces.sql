-- Rouvrir UN droit mis de côté par la restauration EN COURS (lot 0, ticket 248), sur une preuve positive et actuelle.
--
--   psql "$URL_PROPRIETAIRE_DE_LA_CIBLE" -X -v ON_ERROR_STOP=1 \
--     -v compte=<identifiant du compte> -v droit=admin|relais_actif|mandat \
--     [-v mandat=<identifiant du mandat de la copie>, pour un mandat d'école] \
--     -v adresse=<adresse de connexion, confirmée par la personne> \
--     -v preuve_le=<quand la confirmation a été obtenue, AAAA-MM-JJTHH:MM+01> \
--     -v source='<comment : rencontre, appel au numéro déjà connu, registre du fondateur…>' \
--     -f outils/restauration/rouvrir-un-acces.sql
--
-- La preuve doit être POSITIVE (une confirmation obtenue, dite par sa source) et ACTUELLE (postérieure à l'instantané de
-- la sauvegarde, jamais dans le futur) : une sauvegarde ne prouve pas qu'un droit vaut encore. Refusé, sans rien changer :
-- aucune restauration en cours ; droit qui n'est pas candidat de CETTE restauration (jamais eu, déjà rouvert, relais déjà
-- suspendu dans la copie, ou absent de la dernière archive restaurée) ; preuve sans source, antérieure à l'instantané ou
-- future ; compte absent, effacé ou banni ; adresse qui ne correspond pas ; lien Google qui ne correspond pas à celui que la
-- base a noté. Le propriétaire seul l'exécute : rien ici n'est donné aux rôles de l'API.
--
-- Un mandat d'école rouvert est un mandat NEUF, au même périmètre (`reopened_from` garde celui de la copie, retiré par la
-- restauration) : un retrait ne se défait jamais en place. Le lien Google noté est celui de l'acceptation de l'invitation.

\set ON_ERROR_STOP on
\set VERBOSITY terse
\if :{?mandat}
\else
\set mandat ''
\endif
select set_config('reprise.mandat', :'mandat', false) as m,
       set_config('reprise.compte', :'compte', false) as c,
       set_config('reprise.droit', :'droit', false) as d,
       set_config('reprise.adresse', lower(btrim(:'adresse')), false) as a,
       set_config('reprise.preuve_le', :'preuve_le', false) as p,
       set_config('reprise.source', :'source', false) as s \gset

begin;
select pg_advisory_xact_lock(248, 1);
do $$
declare
  v_compte uuid := current_setting('reprise.compte')::uuid;
  v_droit text := current_setting('reprise.droit');
  v_adresse text := current_setting('reprise.adresse');
  v_preuve_le timestamptz := current_setting('reprise.preuve_le')::timestamptz;
  v_source text := nullif(btrim(current_setting('reprise.source')), '');
  v_mandat uuid := nullif(btrim(current_setting('reprise.mandat')), '')::uuid;
  v_restauration uuid;
  v_instantane timestamptz;
  v_photos_pretes boolean;
  v_utilisateur auth.users%rowtype;
  v_sub text;
begin
  select r.id, r.instantane_le, r.photos_pretes into v_restauration, v_instantane, v_photos_pretes
  from reprise.restaurations r where r.statut = 'en_cours';
  if v_restauration is null then
    raise exception 'Aucune restauration en cours : rien à rouvrir.' using errcode = '55000';
  end if;
  if not v_photos_pretes then
    raise exception 'Le stockage n''est pas encore rétabli.' using errcode = '55000';
  end if;
  if v_source is null then
    raise exception 'Preuve refusée : dire d''où elle vient (source).' using errcode = '22023';
  end if;
  if v_preuve_le <= v_instantane then
    raise exception 'Preuve refusée : obtenue avant l''instantané de la sauvegarde, elle ne dit pas que le droit vaut encore.'
      using errcode = '22023';
  end if;
  if v_preuve_le > now() then
    raise exception 'Preuve refusée : datée du futur.' using errcode = '22023';
  end if;
  if (v_droit = 'mandat') <> (v_mandat is not null) then
    raise exception 'Un mandat d''école se rouvre avec son identifiant (-v mandat=…), et lui seul.' using errcode = '22023';
  end if;
  perform 1 from reprise.droits_en_attente
  where restauration_id = v_restauration and account_id = v_compte and right_kind = v_droit
    and membership_id is not distinct from v_mandat
  for update;
  if not found then
    raise exception 'Ce droit n''est pas candidat de la restauration en cours : rien à rouvrir.' using errcode = '42501';
  end if;
  select * into v_utilisateur from auth.users u where u.id = v_compte;
  if not found or v_utilisateur.deleted_at is not null
     or coalesce(v_utilisateur.banned_until, '-infinity') > now() then
    raise exception 'Ce compte n''existe pas, ou plus, dans les identités restaurées.' using errcode = '42501';
  end if;
  if v_adresse = '' or lower(v_utilisateur.email) is distinct from v_adresse then
    raise exception 'L''adresse confirmée ne correspond pas à ce compte : identité non vérifiée.' using errcode = '42501';
  end if;
  if v_droit = 'mandat' and v_utilisateur.email_confirmed_at is null then
    raise exception 'L’adresse de connexion n’est pas confirmée par le serveur d’identité.' using errcode = '42501';
  end if;
  -- Le lien Google : celui que la base a noté pour ce compte doit être un lien de connexion du compte, et aucun autre
  -- lien Google ne doit s'y être substitué.
  select r.google_sub into v_sub from public.relais r where r.id = v_compte;
  if v_droit = 'mandat' then
    -- Le lien Google noté à l'acceptation de l'invitation qui a ouvert ce mandat (ou celui d'avant, s'il a déjà été rouvert).
    with recursive origine as (
      select m.id, m.invitation_id, m.reopened_from, 0 as rang from public.school_memberships m where m.id = v_mandat
      union all
      select p.id, p.invitation_id, p.reopened_from, o.rang + 1
      from public.school_memberships p join origine o on p.id = o.reopened_from
    )
    select coalesce(i.accepted_google_sub, v_sub) into v_sub
    from origine o left join prive.school_invitations i on i.id = o.invitation_id
    order by o.rang desc limit 1;
  end if;
  if v_sub is not null and not exists (
    select 1 from auth.identities i where i.user_id = v_compte and i.provider = 'google' and i.provider_id = v_sub
  ) then
    raise exception 'Le lien Google de ce compte ne correspond pas à celui que la base a noté.' using errcode = '42501';
  end if;
  if exists (
    select 1 from auth.identities i
    where i.user_id = v_compte and i.provider = 'google' and i.provider_id is distinct from v_sub
  ) then
    raise exception 'Ce compte porte un lien Google que la base n''a pas noté.' using errcode = '42501';
  end if;

  if v_droit = 'relais_actif' then
    update public.relais set statut = 'actif' where id = v_compte and statut = 'suspendu';
    if not found then
      raise exception 'Le relais n''est plus suspendu : statut à regarder à la main.' using errcode = '55000';
    end if;
  elsif v_droit = 'mandat' then
    perform prive.motif_mandat('rouvert après restauration',
      jsonb_build_object('source', v_source, 'preuve_le', v_preuve_le, 'restauration', v_restauration));
    insert into public.school_memberships (account_id, institution_id, campus_id, role, institution_name, campus_name,
                                           reopened_from)
    select m.account_id, m.institution_id, m.campus_id, m.role, '', case when m.campus_id is not null then '' end, m.id
    from public.school_memberships m where m.id = v_mandat and m.account_id = v_compte;
    if not found then
      raise exception 'Ce mandat n''est pas celui de ce compte.' using errcode = '42501';
    end if;
    perform prive.motif_mandat(null, null);
  else
    insert into prive.admins (id) values (v_compte) on conflict do nothing;
  end if;
  delete from reprise.droits_en_attente
  where restauration_id = v_restauration and account_id = v_compte and right_kind = v_droit
    and membership_id is not distinct from v_mandat;
  insert into reprise.journal (restauration_id, account_id, right_kind, membership_id, action, source, preuve_le)
  values (v_restauration, v_compte, v_droit, v_mandat, 'rouvert', v_source, v_preuve_le);
end;
$$;
commit;

select 'Rouvert : ' || :'droit' || ' pour ' || :'compte' as resultat;
