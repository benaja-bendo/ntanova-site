-- Retour arrière de `20261212100000_editeur_superieur_admissions_agrement.sql`.
-- À exécuter uniquement si aucune proposition `formations_superieur`, `admission` ou `agrement` n'est présente.
begin;

drop function if exists
  prive.appliquer_agrement(uuid, jsonb, date),
  prive.appliquer_admission(uuid, jsonb, date),
  prive.appliquer_formations_superieur(uuid, jsonb, date),
  prive.normaliser_agrement(jsonb),
  prive.normaliser_admission(jsonb),
  prive.normaliser_formations_superieur(jsonb),
  prive.agrement_du_site(public.campuses),
  prive.admission_du_site(public.campuses),
  prive.formations_superieur_du_site(public.campuses);

alter domain public.rubrique_vitrine drop constraint rubrique_vitrine_check;
alter domain public.rubrique_vitrine add constraint rubrique_vitrine_check check (value in (
  'horaires', 'equipements', 'mot', 'contact',
  'identite_etablissement', 'identite_site', 'logo', 'medias_site', 'localisation',
  'enseignement', 'places_effectifs'
));

commit;
