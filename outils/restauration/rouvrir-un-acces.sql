-- Rouvrir UN droit mis de côté par une restauration (lot 0, ticket 248), après rapprochement.
--
--   psql "$URL_PROPRIETAIRE" -X -v ON_ERROR_STOP=1 \
--     -v compte=<identifiant du compte> -v droit=admin|relais_actif \
--     -v adresse=<adresse de connexion, obtenue par une source indépendante de la sauvegarde> \
--     -v source='<d''où vient la preuve : rencontre, appel au numéro connu, registre du fondateur…>' \
--     -f outils/restauration/rouvrir-un-acces.sql
--
-- Refuse, sans rien changer : un droit qui n'est pas en attente (jamais eu, déjà rouvert, ou relais déjà suspendu dans la
-- copie), un compte absent des identités, une adresse qui ne correspond pas au compte, un relais dont le lien Google ne
-- correspond plus à celui que la base a noté. Le propriétaire seul l'exécute : rien ici n'est donné aux rôles de l'API.

\set ON_ERROR_STOP on
select set_config('reprise.compte', :'compte', false),
       set_config('reprise.droit', :'droit', false),
       set_config('reprise.adresse', lower(btrim(:'adresse')), false),
       set_config('reprise.source', :'source', false) \gset reprise_

begin;
do $$
declare
  v_compte uuid := current_setting('reprise.compte')::uuid;
  v_droit text := current_setting('reprise.droit');
  v_adresse text := current_setting('reprise.adresse');
  v_source text := nullif(btrim(current_setting('reprise.source')), '');
  v_courriel text;
  v_sub text;
begin
  if v_source is null then
    raise exception 'Dire d''où vient la preuve (source).' using errcode = '22023';
  end if;
  perform 1 from reprise.droits_en_attente where account_id = v_compte and right_kind = v_droit for update;
  if not found then
    raise exception 'Aucun droit « % » en attente pour ce compte : rien à rouvrir.', v_droit using errcode = '42501';
  end if;
  select lower(u.email) into v_courriel from auth.users u where u.id = v_compte and u.deleted_at is null;
  if v_courriel is null then
    raise exception 'Ce compte n''existe pas dans les identités restaurées.' using errcode = '42501';
  end if;
  if v_courriel <> v_adresse then
    raise exception 'L''adresse donnée ne correspond pas à ce compte : identité non vérifiée.' using errcode = '42501';
  end if;
  if v_droit = 'relais_actif' then
    select r.google_sub into v_sub from public.relais r where r.id = v_compte;
    if v_sub is not null and not exists (
      select 1 from auth.identities i where i.user_id = v_compte and i.provider = 'google' and i.provider_id = v_sub
    ) then
      raise exception 'Le lien Google de ce compte ne correspond plus à celui du relais.' using errcode = '42501';
    end if;
    update public.relais set statut = 'actif' where id = v_compte and statut = 'suspendu';
    if not found then
      raise exception 'Le relais n''est plus suspendu : statut à regarder à la main.' using errcode = '55000';
    end if;
  else
    insert into prive.admins (id) values (v_compte) on conflict do nothing;
  end if;
  delete from reprise.droits_en_attente where account_id = v_compte and right_kind = v_droit;
  insert into reprise.journal (account_id, right_kind, action, source) values (v_compte, v_droit, 'rouvert', v_source);
end;
$$;
commit;

select 'Rouvert : ' || :'droit' || ' pour ' || :'compte' as resultat;
