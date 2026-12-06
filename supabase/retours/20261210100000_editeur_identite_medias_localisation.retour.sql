-- Retour arrière de `20261210100000_editeur_identite_medias_localisation.sql` (Lot éditeur 1 : identité, logo, médias, localisation, lot groupé, retrait urgent).
-- Hors du dossier des migrations : à la main, sur ordre, après une sauvegarde, puis :
--   pnpm exec supabase migration repair --status reverted 20261210100000 --linked
--
-- D'abord le code : la migration reste compatible avec le code précédent (les colonnes ajoutées aux vues
-- `public_campuses` et `public_campus_media` sont en fin de ligne ; les 4 circuits existants gardent leurs
-- fonctions et tables intactes). Revenir au code d'avant suffit dans la grande majorité des cas.
--
-- Ce script REFUSE dès qu'une proposition de l'une des 5 nouvelles rubriques, un lot groupé ou un retrait urgent
-- existe, ou si des médias `propositions/` ont été publiés.

begin;

do $$
begin
  if to_regclass('prive.revisions_vitrine') is null then
    raise exception 'Table prive.revisions_vitrine introuvable : retour refusé.';
  end if;
  if exists (
    select 1 from prive.page_proposals
    where rubric in ('identite_etablissement', 'identite_site', 'logo', 'medias_site', 'localisation')
       or batch_id is not null
       or is_urgent
  ) then
    raise exception 'Des propositions du lot éditeur 1 existent : retour de la base refusé (revenir au code d''avant seulement).';
  end if;
  if exists (select 1 from public.campus_media where storage_path like 'propositions/%') then
    raise exception 'Des médias issus de propositions école existent : retour de la base refusé.';
  end if;
end;
$$;

-- Retirer les triggers ajoutés
drop trigger if exists institutions_identite_revision on public.institutions;
drop trigger if exists campuses_identite_lieu_revision on public.campuses;
drop trigger if exists campus_media_revision on public.campus_media;

-- Retirer les politiques de stockage privées de l'école
do $$ begin
  if to_regclass('storage.objects') is not null then
    drop policy if exists "L'école dépose ses images proposées" on storage.objects;
    drop policy if exists "L'école lit ses images proposées" on storage.objects;
    drop policy if exists "L'école nettoie ses brouillons non envoyés" on storage.objects;
  end if;
end $$;

-- Retirer les nouvelles fonctions publiques
drop function if exists public.my_campus_editor_state(uuid);
drop function if exists public.submit_page_proposal_batch(uuid, uuid, jsonb);
drop function if exists public.submit_page_proposal_urgent(uuid, uuid, text, jsonb, jsonb, text);
drop function if exists public.pop_media_cleanup_paths(integer);
drop function if exists public.mark_media_cleanup_done(bigint[]);

-- Restaurer les vues `public_campuses` et `public_campus_media` telles qu'en `20261209100000`
drop view if exists public.public_campuses;
drop view if exists public.public_campus_media;
drop view if exists prive.vitrine_revisions_a_publier;
drop table if exists prive.revisions_vitrine;
drop table if exists prive.media_cleanup_queue;

-- Pour une restauration complète des fonctions `submit_page_proposal`, `decide_page_proposal`,
-- `record_public_revision`, `admin_page_proposals`, `my_page_proposals`, `withdraw_page_proposal`,
-- `answer_page_proposal` et des vues `public_campuses` / `public_campus_media` à l'état `20261209100000`,
-- réappliquer le bloc de définitions de `supabase/migrations/20261209100000_contact_propose_par_l_ecole.sql`
-- après ce contrôle de sécurité.

rollback;
