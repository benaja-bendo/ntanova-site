-- Retour arrière de `20261202100000_lot_2_propositions_vitrine.sql` (lot 2 SaaS, ticket 258). Hors du dossier des
-- migrations : à la main, sur ordre, après une sauvegarde, puis
--   pnpm exec supabase migration repair --status reverted 20261202100000 --linked
--
-- Il emporte les propositions de page, leur journal et le réglage des entrées. Il REFUSE tant qu'il en existe une ligne
-- (le réglage mis à part). Garder d'abord la trace hors de la base :
--   select * from prive.journal_propositions order by at, id;
--   select * from prive.page_proposals order by submitted_at;
-- puis le dire, dans la même exécution que ce script, juste avant lui :
--   set ntanova.retour_propositions_avec_historique = 'oui';
--
-- La provenance par rubrique disparaît : l'ancienne paire (`profile_source`, `profile_declared_on`), tenue par la base
-- jusqu'ici, reste telle qu'elle est (la déclaration la plus récente des deux) et redevient la seule. `set_campus_profile`
-- et `prive.fermer_perimetre` reprennent leur version d'avant, mot pour mot. Le code du site d'avant le lot 2 n'appelle
-- aucune de ces fonctions ; celui du lot 2 lit les colonnes par rubrique : revenir aussi au code d'avant.

begin;

do $$
begin
  if to_regclass('prive.page_proposals') is null or to_regclass('prive.journal_propositions') is null then
    raise exception 'Les propositions sont introuvables : retour refusé. Vérifier l''état de la base avant tout retour.';
  end if;
  if (exists (select 1 from prive.page_proposals) or exists (select 1 from prive.journal_propositions))
     and coalesce(current_setting('ntanova.retour_propositions_avec_historique', true), '') <> 'oui' then
    raise exception 'Des propositions ou leur journal existent : les garder hors de la base, puis le dire (en-tête du script).';
  end if;
end;
$$;

-- `prive.fermer_perimetre` d'avant (`20261201230000`), mot pour mot.
create or replace function prive.fermer_perimetre(p_institution uuid, p_campus uuid, p_motif text, p_details jsonb) returns void
language plpgsql volatile set search_path = '' as $$
begin
  perform prive.motif_mandat(p_motif, p_details);
  update public.school_memberships m set status = 'retire'
  where m.status <> 'retire'
    and case when p_campus is not null then m.campus_id = p_campus else m.institution_id = p_institution end;
  update prive.school_invitations i
  set status = 'annulee', closed_at = now(), closed_by = public.current_user_id(), close_reason = p_motif
  where i.status = 'en_attente'
    and case when p_campus is not null then i.campus_id = p_campus else i.institution_id = p_institution end;
  perform prive.motif_mandat(null, null);
end;
$$;

-- `set_campus_profile` d'avant (`20261113100300`), mot pour mot.
create or replace function public.set_campus_profile(
  p_campus uuid, p_shifts public.study_shift[], p_languages public.teaching_language[], p_declared_on date, p_source text
) returns void
language plpgsql security definer set search_path = '' as $$
declare
  c public.campuses;
  v_after jsonb;
  v_vide boolean := cardinality(coalesce(p_shifts, '{}')) = 0 and cardinality(coalesce(p_languages, '{}')) = 0;
begin
  perform public.exiger_gestion_site(p_campus);
  select x.* into c from public.campuses x where x.id = p_campus for update;
  if not found then raise exception 'École introuvable.' using errcode = 'P0002'; end if;
  if not v_vide and (p_declared_on is null or p_declared_on > (current_timestamp at time zone 'Africa/Brazzaville')::date
                     or p_source is null or p_source not in ('ecole', 'administration')) then
    raise exception 'Dis qui le donne (l''école ou l''administration) et quand (une date réelle).' using errcode = '22023';
  end if;
  update public.campuses x set
    shifts = (select coalesce(array_agg(distinct s order by s), '{}') from unnest(coalesce(p_shifts, '{}')) s),
    teaching_languages = (select coalesce(array_agg(distinct l order by l), '{}') from unnest(coalesce(p_languages, '{}')) l),
    profile_declared_on = case when v_vide then null else p_declared_on end,
    profile_source = case when v_vide then null else p_source end,
    updated_at = now()
  where x.id = p_campus
  returning to_jsonb(x) into v_after;
  insert into prive.school_profile_history (institution_id, campus_id, action, before_data, after_data, recorded_by)
  values (c.institution_id, p_campus, 'site',
          jsonb_build_object('shifts', c.shifts, 'teaching_languages', c.teaching_languages, 'profile_declared_on', c.profile_declared_on, 'profile_source', c.profile_source),
          jsonb_build_object('shifts', v_after -> 'shifts', 'teaching_languages', v_after -> 'teaching_languages', 'profile_declared_on', v_after -> 'profile_declared_on', 'profile_source', v_after -> 'profile_source'),
          public.current_user_id());
end;
$$;

drop function public.set_page_proposals_open(boolean, text);
drop function public.page_proposals_open();
drop function public.withdraw_page_proposal(uuid, integer);
drop function public.my_page_proposals(uuid);
drop function public.submit_page_proposal(uuid, uuid, text, jsonb, jsonb);
drop function public.my_campus_page(uuid, text);
drop function public.my_proposable_sites();
drop function prive.mandat_pour_proposer(uuid);
drop function prive.normaliser_proposition(text, jsonb);
drop function prive.base_de_rubrique(public.campuses, text);
drop function prive.propositions_ouvertes();

-- Les tables partent avec leurs déclencheurs (la garde de l'historique ne retient pas un `drop`).
drop table prive.page_proposals, prive.journal_propositions, prive.reglages_vitrine;
drop function prive.historique_des_propositions_garde();
drop function prive.proposition_au_journal();
drop function prive.proposition_avant_ecriture();
drop domain public.statut_proposition;
drop domain public.rubrique_vitrine;

drop function prive.appliquer_horaires(uuid, public.study_shift[], text, date, uuid, uuid);
drop function prive.profil_du_site(public.campuses);
drop trigger campuses_provenance_commune on public.campuses;
drop function prive.provenance_commune();
alter table public.campuses
  drop constraint campuses_horaires_provenance,
  drop constraint campuses_langues_provenance,
  drop column shifts_declared_on,
  drop column shifts_source,
  drop column languages_declared_on,
  drop column languages_source;
comment on column public.campuses.profile_source is null;
comment on column public.campuses.profile_declared_on is null;

commit;
