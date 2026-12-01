-- Remettre en service une base restaurée (lot 0, ticket 248), en DERNIER : après le rapprochement des droits et la
-- republication, fiche par fiche, de ce qui a été comparé.
--
--   psql "$URL_PROPRIETAIRE_DE_LA_CIBLE" -X -v ON_ERROR_STOP=1 -f outils/restauration/remettre-en-service.sql
--
-- Les droits encore candidats restent FERMÉS pour de bon (journal « non_rouvert ») : on les redonne alors comme à un nouveau
-- compte. La restauration passe « en_service » : plus aucune restauration ne peut écraser cette base. Les formulaires
-- rouvrent avec un secret NEUF (les anciens laissez-passer ne valent rien). Puis, hors de la base : remettre les secrets,
-- variables et la mise en ligne (`supabase/schema.md`, « Les comptes et les droits »).

\set ON_ERROR_STOP on
\set VERBOSITY terse
begin;
select pg_advisory_xact_lock(248, 1);
do $$
declare
  v_restauration uuid;
  v_photos_pretes boolean;
begin
  select id, photos_pretes into v_restauration, v_photos_pretes from reprise.restaurations where statut = 'en_cours' for update;
  if v_restauration is null then
    raise exception 'Aucune restauration en cours.' using errcode = '55000';
  end if;
  if not v_photos_pretes then
    raise exception 'Le stockage n''est pas encore rétabli.' using errcode = '55000';
  end if;
  with restes as (
    delete from reprise.droits_en_attente where restauration_id = v_restauration
    returning account_id, right_kind, membership_id
  )
  insert into reprise.journal (restauration_id, account_id, right_kind, membership_id, action, source)
  select v_restauration, account_id, right_kind, membership_id, 'non_rouvert', 'aucune preuve avant la remise en service'
  from restes;
  update reprise.restaurations set statut = 'en_service', remise_en_service_le = now() where id = v_restauration;
  insert into reprise.journal (restauration_id, action) values (v_restauration, 'remise_en_service');
  perform prive.renew_public_request_secret(p_revoke => true);
end;
$$;
commit;

select 'Remise en service : ' || count(*) filter (where action = 'non_rouvert') || ' droit(s) laissé(s) fermé(s).' as resultat
from reprise.journal where restauration_id = (select id from reprise.restaurations where statut = 'en_service' order by remise_en_service_le desc limit 1);
