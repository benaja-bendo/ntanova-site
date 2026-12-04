-- Lot 2 SaaS, suite de la revue de la PR 274 : une correction d'HORAIRES acceptée qui repasse « à revérifier » quitte
-- aussi le catalogue, comme celle des équipements (`20261206100000`), avec la même règle de provenance : le retour se
-- décide sur l'HISTORIQUE DES ÉCRITURES, jamais en comparant la valeur en place avec ce que la correction avait écrit.
--
-- LE DÉFAUT. Accepter une correction d'horaires écrit le catalogue (`campuses.shifts`, sa source et son jour) et tire une
-- révision liée à la proposition. Quand elle repasse « à revérifier » (transfert ou fusion du site : `fermer_perimetre` ;
-- restauration : `fermer-apres-restauration.sql`), la projection publique cesse de servir cette révision et revient à la
-- précédente, mais le catalogue garde les horaires acceptés. L'administration lit alors une valeur que la fiche ne sert pas,
-- l'école la reçoit comme version de départ, et la saisie suivante (ajouter un créneau à ce qu'on lit, par exemple) publie
-- une correction qui n'est plus validée, ou perd ce que NTanova avait redit.
--
-- L'HISTORIQUE. Deux chemins écrivent les horaires, et chacun laisse une ligne `site` dans `prive.school_profile_history`,
-- même quand le contenu ne change pas : la saisie de NTanova (`set_campus_profile`) et l'acceptation d'une correction
-- (`prive.appliquer_horaires`, qui note la proposition dans `after_data.proposition`). Une saisie de NTanova qui ne change
-- que les langues n'écrit pas les horaires (ni leur source ni leur jour) : elle ne compte pas (`prive.ecrit_les_horaires`).
-- Le retour fait ici est une troisième sorte d'écriture, marquée `after_data.retour_de` : la liste des corrections dont il
-- défait l'acceptation, de la plus ancienne à la plus récente.
--
-- 1. LE RETOUR (`prive.rendre_horaires_d_avant`, appelé par le déclencheur `page_proposals_horaires_a_reverifier`, dans la
--    même transaction). On remonte les écritures d'horaires du site, de la dernière à la première (ordre de leur `id`) :
--    - on saute l'acceptation d'une correction qui n'est plus validée (à revérifier ; ou, pour des données d'avant cette
--      migration, refusée, renvoyée ou retirée après coup) et un retour déjà fait ;
--    - on s'arrête à la première autre écriture : une saisie de NTanova, même identique à ce qu'avait écrit la correction,
--      ou l'acceptation d'une correction encore acceptée, en ligne ou remplacée ;
--    - le site reprend les horaires d'avant la plus ancienne acceptation sautée ; si aucune ne l'est, rien ne bouge.
--    Garde-fou : si la dernière écriture de l'historique ne dit pas les horaires en place (une écriture lui a échappé), rien
--    ne bouge. Deux corrections inédites (V0 → V1 → V2), toutes deux à revérifier, rendent V0 dans n'importe quel ordre, y
--    compris en une seule instruction (transfert) : la seconde passe y trouve le retour de la première et ne réécrit rien.
--    Les langues, leur source et leur jour ne bougent jamais. Une seule écriture, qui tire une révision ne dépendant d'aucune
--    proposition. L'acteur : le compte du geste, sinon (restauration en SQL) celui qui avait accepté.
-- 2. LA RÉVISION EN PLACE. Des horaires redits par NTanova sans changer de créneaux gardent la révision de la correction
--    (seules leur source et leur date y sont réécrites) : à revérifier, elle ne serait plus servie, et la fiche reviendrait à
--    une valeur plus ancienne que le catalogue. Le retour détache donc de sa proposition la révision en place quand cette
--    proposition n'est plus publiable : elle porte ce que dit le catalogue, la projection la sert.
-- 3. LE RATTRAPAGE. Les sites dont une correction d'horaires acceptée n'est plus validée (le défaut a pu jouer depuis la mise
--    en ligne du lot 2) reçoivent le même retour, une fois, sans toucher leur date de mise à jour : la fiche sert déjà ces
--    horaires-là, seul le catalogue change.
--
-- Après cette migration, pour chaque site publié, `campuses.shifts_revision` = `public_campuses.shifts_revision`.
-- Une nouvelle relecture d'une correction ainsi rendue la réécrit (la version de départ est de nouveau la fiche) ; le
-- « déjà là » de `decide_page_proposal` reste pour des horaires que NTanova a déjà saisis tels quels.
-- Additive : aucune signature ne change ; le code d'avant fonctionne sur cette base.
-- Retour arrière : `supabase/retours/20261206200000_horaires_a_reverifier.retour.sql`.

-- Les horaires d'un profil gardé par l'historique (`prive.profil_du_site`), au même format à toutes ses époques : les
-- créneaux triés, puis qui les dit et quand (rien sans créneau). Avant le lot 2, une seule provenance (`profile_*`).
create function prive.horaires_du_profil(p jsonb) returns jsonb
language sql immutable set search_path = '' as $$
  select jsonb_build_object(
    'shifts', v.shifts,
    'source', case when jsonb_array_length(v.shifts) > 0 then coalesce(p ->> 'shifts_source', p ->> 'profile_source') end,
    'declared_on', case when jsonb_array_length(v.shifts) > 0
                        then coalesce(p ->> 'shifts_declared_on', p ->> 'profile_declared_on') end)
  from (select coalesce((select jsonb_agg(s order by s) from jsonb_array_elements_text(coalesce(p -> 'shifts', '[]')) s),
                        '[]'::jsonb) as shifts) v;
$$;

-- Cette ligne de l'historique d'un site écrit-elle ses horaires ? Une acceptation et un retour, toujours. Une saisie de
-- NTanova (`set_campus_profile`), quand elle change les créneaux, ou quand elle ne change pas les langues (elle redit alors
-- les deux rubriques, horaires compris, même identiques) ; pas quand elle ne change que les langues.
create function prive.ecrit_les_horaires(p_avant jsonb, p_apres jsonb) returns boolean
language sql immutable set search_path = '' as $$
  select p_apres ? 'proposition' or p_apres ? 'retour_de'
      or (select coalesce(jsonb_agg(s order by s), '[]') from jsonb_array_elements_text(coalesce(p_avant -> 'shifts', '[]')) s)
         is distinct from
         (select coalesce(jsonb_agg(s order by s), '[]') from jsonb_array_elements_text(coalesce(p_apres -> 'shifts', '[]')) s)
      or (select coalesce(jsonb_agg(s order by s), '[]') from jsonb_array_elements_text(coalesce(p_avant -> 'teaching_languages', '[]')) s)
         is not distinct from
         (select coalesce(jsonb_agg(s order by s), '[]') from jsonb_array_elements_text(coalesce(p_apres -> 'teaching_languages', '[]')) s);
$$;

-- Rend au site les horaires d'avant les acceptations qui ne sont plus validées, lues dans l'historique des écritures, puis
-- rend publiable la révision en place. Sans garde : jamais exécutable par l'API ; l'appelant (le déclencheur, le
-- rattrapage) donne l'acteur.
create function prive.rendre_horaires_d_avant(p_campus uuid, p_acteur uuid) returns void
language plpgsql security definer set search_path = '' as $$
declare
  c public.campuses;
  v_apres public.campuses;
  v_en_place jsonb;
  h record;
  v_derniere boolean := true;
  v_depart jsonb;
  v_defaites uuid[] := '{}';
begin
  select x.* into c from public.campuses x where x.id = p_campus for update;
  if not found or p_acteur is null then
    return;
  end if;
  v_en_place := prive.horaires_du_profil(prive.profil_du_site(c));

  for h in
    select x.before_data, x.after_data, p.id as proposition, p.status
    from prive.school_profile_history x
    left join prive.page_proposals p on p.id = (x.after_data ->> 'proposition')::uuid
    where x.campus_id = p_campus and x.action = 'site' and prive.ecrit_les_horaires(x.before_data, x.after_data)
    order by x.id desc
  loop
    -- Garde-fou : la dernière écriture dit-elle les horaires en place ? Sinon une écriture a échappé à l'historique.
    exit when v_derniere and prive.horaires_du_profil(h.after_data) is distinct from v_en_place;
    v_derniere := false;
    if h.after_data ? 'retour_de' then
      continue;
    elsif h.proposition is not null and h.status not in ('acceptee', 'en_ligne', 'remplacee') then
      v_depart := prive.horaires_du_profil(h.before_data);
      if not h.proposition = any (v_defaites) then
        v_defaites := h.proposition || v_defaites;
      end if;
    else
      exit;
    end if;
  end loop;

  if v_depart is not null and v_depart is distinct from v_en_place then
    update public.campuses x set
      shifts = (select coalesce(array_agg(s::public.study_shift order by s), '{}')
                from jsonb_array_elements_text(v_depart -> 'shifts') s),
      shifts_source = v_depart ->> 'source',
      shifts_declared_on = (v_depart ->> 'declared_on')::date
    where x.id = p_campus
    returning x.* into v_apres;
    insert into prive.school_profile_history (institution_id, campus_id, action, before_data, after_data, recorded_by)
    values (c.institution_id, p_campus, 'site', prive.profil_du_site(c),
            prive.profil_du_site(v_apres) || jsonb_build_object('retour_de', to_jsonb(v_defaites)), p_acteur);
  end if;

  -- La révision en place (inchangée si les créneaux n'ont pas changé) ne dépend plus d'une proposition non publiable.
  update prive.revisions_horaires r set proposal_id = null
  from public.campuses x
  where x.id = p_campus and r.revision = x.shifts_revision and r.proposal_id is not null
    and not exists (
      select 1 from prive.page_proposals p
      where p.id = r.proposal_id and p.applied_revision = r.revision
        and (p.status = 'en_ligne' or (p.status = 'acceptee' and p.institution_id = x.institution_id)));
end;
$$;

create function prive.retirer_horaires_a_reverifier() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  perform prive.rendre_horaires_d_avant(new.campus_id, coalesce(public.current_user_id(), new.accepted_by));
  return null;
end;
$$;
create trigger page_proposals_horaires_a_reverifier after update of status on prive.page_proposals
  for each row when (old.status = 'acceptee' and new.status = 'a_reverifier' and new.rubric = 'horaires')
  execute function prive.retirer_horaires_a_reverifier();

revoke all on function
  prive.horaires_du_profil(jsonb), prive.ecrit_les_horaires(jsonb, jsonb), prive.rendre_horaires_d_avant(uuid, uuid),
  prive.retirer_horaires_a_reverifier()
from public, anon, authenticated, service_role;

-- Le rattrapage : la fiche sert déjà ces horaires, la date de mise à jour du site ne change pas.
alter table public.campuses disable trigger campuses_avant_modification;
do $$
declare
  r record;
begin
  for r in
    select p.campus_id, (array_agg(p.accepted_by order by p.accepted_at desc nulls last, p.id))[1] as acteur
    from prive.page_proposals p
    where p.rubric = 'horaires' and p.applied_revision is not null and p.status not in ('acceptee', 'en_ligne', 'remplacee')
    group by p.campus_id
    order by p.campus_id
  loop
    perform prive.rendre_horaires_d_avant(r.campus_id, r.acteur);
  end loop;
end;
$$;
alter table public.campuses enable trigger campuses_avant_modification;

comment on function prive.rendre_horaires_d_avant(uuid, uuid) is
  'Lot 2 SaaS : rend au site les horaires d''avant les acceptations qui ne sont plus validées, lues dans l''historique des écritures (retour marqué after_data.retour_de), et rend publiable la révision en place.';
