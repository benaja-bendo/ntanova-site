-- À lancer en LECTURE SEULE sur la base partagée, juste avant d'appliquer `20261206200000` (horaires remis à revérifier) :
-- combien de sites son rattrapage modifierait. Refait la boucle de `prive.rendre_horaires_d_avant` sans rien écrire ni
-- créer : `prive.horaires_du_profil` et `prive.ecrit_les_horaires` n'existent pas encore, elles sont écrites en ligne. Ne
-- sort que des nombres.
--   catalogue_rendu          sites dont le catalogue reprend les horaires d'avant (la fiche sert déjà ceux-là) ;
--   revision_detachee_seule  sites où seule la révision en place est détachée d'une correction non publiable ;
--   sites_modifies           l'un ou l'autre ;
--   fiches_publiees_qui_changent  fiches publiées dont les horaires servis changeront à la construction suivante ;
--   desalignes_hors_rattrapage    sites publiés désalignés que le rattrapage ne touchera pas (attendu : 0).
-- Éprouvée le 04/12 sur une pile éphémère qui porte le défaut, contre le vrai rattrapage : prédiction = effet constaté.
with candidats as (
  select p.campus_id
  from prive.page_proposals p
  where p.rubric = 'horaires' and p.applied_revision is not null and p.status not in ('acceptee', 'en_ligne', 'remplacee')
  group by p.campus_id
),
ecritures as (
  select x.campus_id, x.id, x.after_data ? 'retour_de' as retour, pr.id as proposition, pr.status,
         ha.h as apres, hb.h as avant,
         row_number() over (partition by x.campus_id order by x.id desc) as rang
  from prive.school_profile_history x
  join candidats k on k.campus_id = x.campus_id
  left join prive.page_proposals pr on pr.id = (x.after_data ->> 'proposition')::uuid
  cross join lateral (
    select jsonb_build_object(
      'shifts', v.shifts,
      'source', case when jsonb_array_length(v.shifts) > 0
                     then coalesce(x.after_data ->> 'shifts_source', x.after_data ->> 'profile_source') end,
      'declared_on', case when jsonb_array_length(v.shifts) > 0
                          then coalesce(x.after_data ->> 'shifts_declared_on', x.after_data ->> 'profile_declared_on') end) as h
    from (select coalesce((select jsonb_agg(s order by s) from jsonb_array_elements_text(coalesce(x.after_data -> 'shifts', '[]')) s),
                          '[]'::jsonb) as shifts) v) ha
  cross join lateral (
    select jsonb_build_object(
      'shifts', v.shifts,
      'source', case when jsonb_array_length(v.shifts) > 0
                     then coalesce(x.before_data ->> 'shifts_source', x.before_data ->> 'profile_source') end,
      'declared_on', case when jsonb_array_length(v.shifts) > 0
                          then coalesce(x.before_data ->> 'shifts_declared_on', x.before_data ->> 'profile_declared_on') end) as h
    from (select coalesce((select jsonb_agg(s order by s) from jsonb_array_elements_text(coalesce(x.before_data -> 'shifts', '[]')) s),
                          '[]'::jsonb) as shifts) v) hb
  where x.action = 'site'
    and (x.after_data ? 'proposition' or x.after_data ? 'retour_de'
         or (select coalesce(jsonb_agg(s order by s), '[]') from jsonb_array_elements_text(coalesce(x.before_data -> 'shifts', '[]')) s)
            is distinct from
            (select coalesce(jsonb_agg(s order by s), '[]') from jsonb_array_elements_text(coalesce(x.after_data -> 'shifts', '[]')) s)
         or (select coalesce(jsonb_agg(s order by s), '[]') from jsonb_array_elements_text(coalesce(x.before_data -> 'teaching_languages', '[]')) s)
            is not distinct from
            (select coalesce(jsonb_agg(s order by s), '[]') from jsonb_array_elements_text(coalesce(x.after_data -> 'teaching_languages', '[]')) s))
),
sites as (
  select c.id as campus_id, c.institution_id, c.shifts_revision,
         (select coalesce(jsonb_agg(s order by s), '[]') from unnest(c.shifts) s) as shifts_tries,
         hp.h as en_place
  from public.campuses c
  join candidats k on k.campus_id = c.id
  cross join lateral (select prive.profil_du_site(c) as p) pf
  cross join lateral (
    select jsonb_build_object(
      'shifts', v.shifts,
      'source', case when jsonb_array_length(v.shifts) > 0
                     then coalesce(pf.p ->> 'shifts_source', pf.p ->> 'profile_source') end,
      'declared_on', case when jsonb_array_length(v.shifts) > 0
                          then coalesce(pf.p ->> 'shifts_declared_on', pf.p ->> 'profile_declared_on') end) as h
    from (select coalesce((select jsonb_agg(s order by s) from jsonb_array_elements_text(coalesce(pf.p -> 'shifts', '[]')) s),
                          '[]'::jsonb) as shifts) v) hp
),
arret as (
  select campus_id, min(rang) as rang
  from ecritures
  where not retour and not (proposition is not null and status not in ('acceptee', 'en_ligne', 'remplacee'))
  group by campus_id
),
depart as (
  select distinct on (e.campus_id) e.campus_id, e.avant as v_depart
  from ecritures e
  left join arret a on a.campus_id = e.campus_id
  where e.rang < coalesce(a.rang, 9223372036854775807)
    and not e.retour and e.proposition is not null and e.status not in ('acceptee', 'en_ligne', 'remplacee')
  order by e.campus_id, e.rang desc
),
verdict as (
  select s.*, d.v_depart,
         coalesce(e1.apres is not distinct from s.en_place, false)
           and d.v_depart is not null and d.v_depart is distinct from s.en_place as catalogue_rendu
  from sites s
  left join ecritures e1 on e1.campus_id = s.campus_id and e1.rang = 1
  left join depart d on d.campus_id = s.campus_id
),
detachee as (
  select v.campus_id
  from verdict v
  join prive.revisions_horaires r on r.revision = v.shifts_revision
  where r.proposal_id is not null
    and not exists (
      select 1 from prive.page_proposals p
      where p.id = r.proposal_id and p.applied_revision = r.revision
        and (p.status = 'en_ligne' or (p.status = 'acceptee' and p.institution_id = v.institution_id)))
),
apres as (
  select v.campus_id, v.catalogue_rendu, v.campus_id in (select campus_id from detachee) as revision_detachee,
         pc.id is not null as publie,
         (select coalesce(jsonb_agg(s order by s), '[]') from unnest(pc.shifts) s) as servis_avant,
         case when v.catalogue_rendu then v.v_depart -> 'shifts' else v.shifts_tries end as catalogue_apres
  from verdict v
  left join public.public_campuses pc on pc.id = v.campus_id
)
select
  (select count(*) from prive.page_proposals where rubric = 'horaires') as propositions_horaires,
  (select count(*) from prive.page_proposals where rubric = 'horaires' and applied_revision is not null) as horaires_appliques,
  (select count(*) from candidats) as sites_candidats,
  count(*) filter (where catalogue_rendu) as catalogue_rendu,
  count(*) filter (where revision_detachee and not catalogue_rendu) as revision_detachee_seule,
  count(*) filter (where catalogue_rendu or revision_detachee) as sites_modifies,
  count(*) filter (where publie and (catalogue_rendu or revision_detachee) and servis_avant is distinct from catalogue_apres)
    as fiches_publiees_qui_changent,
  (select count(*) from public.campuses c join public.public_campuses pc on pc.id = c.id
   where c.shifts_revision is distinct from pc.shifts_revision) as sites_publies_desalignes_aujourd_hui,
  (select count(*) from public.campuses c join public.public_campuses pc on pc.id = c.id
   where c.shifts_revision is distinct from pc.shifts_revision
     and c.id not in (select campus_id from candidats)) as desalignes_hors_rattrapage
from apres;
