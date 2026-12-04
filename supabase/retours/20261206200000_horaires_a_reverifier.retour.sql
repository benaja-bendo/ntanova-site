-- Retour arrière de `20261206200000_horaires_a_reverifier.sql` (lot 2 SaaS, horaires à revérifier). Hors du dossier des
-- migrations : à la main, sur ordre, après une sauvegarde, puis
--   pnpm exec supabase migration repair --status reverted 20261206200000 --linked
--
-- Aucun code ne dépend de cette migration : le code d'avant et celui d'après fonctionnent avec ou sans elle.
--
-- Il retire le déclencheur qui rend au catalogue les horaires d'avant une correction acceptée repassée « à revérifier »,
-- et ses fonctions. Il ne remet PAS dans le catalogue les horaires que ce retour (ou le rattrapage de la migration) a
-- rendus : ce sont les horaires que la fiche publique servait déjà, gardés par l'historique (`school_profile_history`,
-- ligne marquée `after_data.retour_de`, qui reste) ; une nouvelle relecture de la correction les réécrit. Les révisions
-- détachées de leur proposition (des horaires redits par NTanova) le restent : elles portent ce que NTanova a dit.
-- Après ce retour, une acceptée qui repasse à revérifier laisse de nouveau ses horaires au catalogue (le défaut revient).

begin;

do $$
begin
  if to_regprocedure('prive.rendre_horaires_d_avant(uuid, uuid)') is null then
    raise exception 'Le retour des horaires à revérifier est introuvable : retour refusé. Vérifier l''état de la base avant tout retour.';
  end if;
end;
$$;

drop trigger page_proposals_horaires_a_reverifier on prive.page_proposals;
drop function prive.retirer_horaires_a_reverifier();
drop function prive.rendre_horaires_d_avant(uuid, uuid);
drop function prive.ecrit_les_horaires(jsonb, jsonb);
drop function prive.horaires_du_profil(jsonb);

commit;
