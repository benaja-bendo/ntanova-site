-- Retour arrière de `20261213100000_editeur_frais_nouvelles.sql`.
-- À exécuter uniquement si aucune proposition `frais` ou `nouvelles` n'est présente.
begin;

drop function if exists public.set_school_membership_fee_delegation(uuid, boolean, text);
drop function if exists prive.inserer_proposition(uuid, uuid, text, jsonb, jsonb, uuid, boolean, text);
alter function prive.inserer_proposition_avant_lot4(uuid, uuid, text, jsonb, jsonb, uuid, boolean, text)
  rename to inserer_proposition;

drop function if exists
  prive.appliquer_nouvelles(uuid, jsonb, date, uuid),
  prive.appliquer_frais(uuid, jsonb, date),
  prive.normaliser_nouvelles(jsonb),
  prive.normaliser_frais(jsonb),
  prive.nouvelles_du_site(public.campuses),
  prive.frais_du_site(public.campuses);

alter table public.school_memberships drop column if exists can_authorize_fees;
alter table prive.school_invitations drop column if exists can_authorize_fees;

commit;
