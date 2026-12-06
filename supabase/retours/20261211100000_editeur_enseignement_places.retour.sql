-- Retour arrière de `20261211100000_editeur_enseignement_places.sql` (Lot éditeur 2 : Enseignement, Places et Effectifs).
-- Hors du dossier des migrations : à la main, sur ordre, après une sauvegarde, puis :
--   pnpm exec supabase migration repair --status reverted 20261211100000 --linked

begin;

do $$
begin
  if exists (select 1 from prive.page_proposals where rubric in ('enseignement', 'places_effectifs')) then
    raise exception 'Des propositions enseignement ou places_effectifs existent : retour de la base refusé.';
  end if;
end;
$$;

drop view if exists public.public_campus_openings;
drop view if exists public.public_campus_class_sizes;

-- Restaurer les fonctions du lot 1 avant de supprimer les colonnes opt-in.
-- (Pour un retour complet, réappliquer `20261210100000` après retrait des colonnes.)

rollback;
