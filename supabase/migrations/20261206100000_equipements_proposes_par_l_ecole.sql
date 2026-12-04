-- Lot 3 SaaS : l'école propose ses équipements et services depuis « Ma page » ; NTanova relit ; la fiche publique change.
--
-- 1. LA RUBRIQUE `equipements` rejoint `horaires` (`rubrique_vitrine`). Elle relève du site (`proposer_site`), comme les
--    horaires. Une proposition liste des changements : pour un équipement (et le nom d'un « autre »), « il y en a »,
--    « il n'y en a pas » (avec une précision facultative) ou « non précisé ». La version de départ est le contenu des
--    équipements du site au catalogue (`campus_facts`), sans identifiant : ce que la personne a vu, avec qui l'a dit et
--    quand. Chaque changement doit changer quelque chose ; le reste du circuit est celui des horaires (mandat relu,
--    envoi rejouable, une seule proposition ouverte par site et rubrique, dialogue, retrait, périmètre qui suit le site).
-- 2. ACCEPTER écrit, dans la même transaction et seulement pour les équipements nommés : « il y en a » et « il n'y en a
--    pas » deviennent une déclaration de l'école datée du jour de l'envoi à Brazzaville ; « non précisé » retire la ligne
--    (l'équipement redevient non précisé : une absence ne se déduit jamais). Les autres équipements, leur source et leur
--    date ne bougent pas. L'historique (`prive.campus_fact_history`) garde chaque ligne avec la proposition. Comme pour les
--    horaires, l'acceptation relit la fiche : contenu égal au départ (on écrit), déjà égal au résultat (rien à réécrire :
--    une acceptation d'avant une restauration), sinon `PT409`.
-- 3. LA RÉVISION DES ÉQUIPEMENTS. Chaque changement des équipements d'un site, quel que soit le chemin (relecture,
--    administration, acceptation d'un relevé, maintenance), tire une révision (`prive.revisions_equipements`) avec le
--    contenu servi : une seule par transaction et par site, aucune quand rien ne change. La construction sert la dernière
--    révision publiable : une révision liée à une proposition à revérifier (transfert, fusion, restauration) n'est plus
--    reprise. `public_campuses` donne, dans la même
--    ligne, la révision (`facts_revision`) et son contenu (`facts`) : une construction lit les deux d'un coup, jamais un
--    contenu d'un instant avec la révision d'un autre. La fiche porte la révision (`data-revision-equipements`) ; le
--    constat (`record_public_revision`, rubrique `equipements`) la lit. Une correction est « en ligne » quand la révision
--    servie, la sienne ou une plus récente, porte encore ses lignes ; « remplacée » quand une plus récente les a changées.
-- 3 bis. UNE CORRECTION ACCEPTÉE QUI REPASSE « À REVÉRIFIER » (transfert, fusion, restauration) quitte aussi le catalogue,
--    dans la même transaction. La décision se lit dans l'HISTORIQUE des écritures, où chaque écriture d'une proposition
--    porte son étape (`acceptation` ou `retour`) : pour chaque ligne nommée, on saute les retours déjà faits et les
--    acceptations des corrections à revérifier jusqu'à la première autre écriture (NTanova, relevé, correction encore
--    acceptée ou en ligne), et la ligne reprend l'état d'avant la plus ancienne acceptation sautée. Deux corrections
--    inédites sur la même ligne rendent la valeur d'avant la première, dans n'importe quel ordre ; une ligne que NTanova a
--    remise, retirée ou réécrite (même à l'identique) reste. Sans cela, la saisie suivante d'un autre équipement tirerait
--    une révision qui publierait la correction, ou en perdrait une ligne.
-- 4. LES ÉCRITURES DE L'ADMINISTRATION (`set_school_fact`, `withdraw_school_fact`) verrouillent d'abord le site, comme
--    l'acceptation : une saisie de l'administration et une acceptation ne se croisent plus sans se voir.
-- 5. COMPATIBLE avec le code d'avant : `campus_facts` reste lisible comme avant (le code d'avant la lit à la construction),
--    et ses fonctions gardent leur signature. Le code de ce lot lit `public_campuses.facts`. Retirer la lecture directe de
--    `campus_facts` sera une migration à part, après la mise en ligne de ce code.
--
-- Codes de refus : ceux des propositions de page (`42501`, `22023`, `23505`, `PT404`, `PT409`, `PT423`).
-- Retour arrière : `supabase/retours/20261206100000_equipements_proposes_par_l_ecole.retour.sql`.

-- 1. La rubrique ---------------------------------------------------------------------------------------------------------------

alter domain public.rubrique_vitrine drop constraint rubrique_vitrine_check;
alter domain public.rubrique_vitrine add constraint rubrique_vitrine_check check (value in ('horaires', 'equipements'));

-- 2. Le contenu des équipements d'un site et ses révisions ------------------------------------------------------------------

-- Les équipements d'un site, dans un ordre stable (clé, puis nom d'un « autre ») : ce que lit la personne (sans
-- identifiant, `p_avec_id` faux) ou ce que sert une révision (avec).
create function prive.equipements_du_site(p_campus uuid, p_avec_id boolean) returns jsonb
language sql stable set search_path = '' as $$
  select coalesce(jsonb_agg(
           case when p_avec_id then jsonb_build_object('id', f.id) else '{}'::jsonb end
           || jsonb_build_object('key', f.key, 'label', f.custom_label, 'value', f.value, 'source', f.source,
                                 'observed_on', f.observed_on, 'note', f.note)
           order by f.key::text collate "C", f.custom_label collate "C" nulls first), '[]'::jsonb)
  from public.campus_facts f where f.campus_id = p_campus;
$$;

create table prive.revisions_equipements (
  revision uuid primary key,
  campus_id uuid not null references public.campuses(id) on delete cascade,
  ordre bigint generated always as identity,
  facts jsonb not null check (jsonb_typeof(facts) = 'array'),
  proposal_id uuid
);
comment on table prive.revisions_equipements is
  'Les révisions des équipements d''un site (lot 3 SaaS) : une par transaction qui les change, avec le contenu servi. `proposal_id` : la proposition de l''école que cette révision a écrite.';
create index revisions_equipements_par_site on prive.revisions_equipements (campus_id, ordre desc);
create index revisions_equipements_par_proposition on prive.revisions_equipements (proposal_id) where proposal_id is not null;
alter table prive.revisions_equipements enable row level security;
revoke all on table prive.revisions_equipements from public, anon, authenticated, service_role;
revoke all on sequence prive.revisions_equipements_ordre_seq from public, anon, authenticated, service_role;

-- La révision en place des équipements d'un site (nulle : aucun changement depuis cette migration pour un site créé après).
create function prive.revision_equipements_du_site(p_campus uuid) returns uuid
language sql stable set search_path = '' as $$
  select r.revision from prive.revisions_equipements r where r.campus_id = p_campus order by r.ordre desc limit 1;
$$;

-- Tire une révision pour les équipements d'un site, ou met à jour celle que la même transaction a déjà tirée (un réglage
-- local à la transaction la nomme). Rien quand le contenu servi ne change pas, sauf si la dernière révision est celle d'une
-- correction acceptée : une écriture d'une autre transaction (NTanova qui réécrit à l'identique, par exemple) en tire une
-- nouvelle, de même contenu, qui ne dépend plus de la correction. Sinon, la correction repassée « à revérifier »
-- emporterait avec elle, hors de la fiche publique, un contenu que NTanova a fait sien.
create function prive.tirer_revision_equipements(p_campus uuid) returns void
language plpgsql security definer set search_path = '' as $$
declare
  v_garde text := 'ntanova.revision_equipements_' || replace(p_campus::text, '-', '');
  v_contenu jsonb;
  v_derniere prive.revisions_equipements;
  v_revision uuid;
begin
  if p_campus is null or not exists (select 1 from public.campuses c where c.id = p_campus) then
    return;
  end if;
  v_contenu := prive.equipements_du_site(p_campus, true);
  select r.* into v_derniere from prive.revisions_equipements r
  where r.campus_id = p_campus order by r.ordre desc limit 1 for update;
  if found and v_derniere.revision::text = coalesce(current_setting(v_garde, true), '') then
    update prive.revisions_equipements r set facts = v_contenu where r.revision = v_derniere.revision;
  elsif found and v_derniere.facts = v_contenu and v_derniere.proposal_id is null then
    return;
  else
    v_revision := gen_random_uuid();
    insert into prive.revisions_equipements (revision, campus_id, facts) values (v_revision, p_campus, v_contenu);
    perform set_config(v_garde, v_revision::text, true);
  end if;
end;
$$;

create function prive.equipements_modifies() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  if tg_op <> 'INSERT' then
    perform prive.tirer_revision_equipements(old.campus_id);
  end if;
  if tg_op = 'INSERT' or (tg_op = 'UPDATE' and new.campus_id is distinct from old.campus_id) then
    perform prive.tirer_revision_equipements(new.campus_id);
  end if;
  return null;
end;
$$;
create trigger campus_facts_revision after insert or update or delete on public.campus_facts
  for each row execute function prive.equipements_modifies();

-- Le point de départ : une révision par site, avec ce qu'il a aujourd'hui (rien, pour la plupart).
insert into prive.revisions_equipements (revision, campus_id, facts)
select gen_random_uuid(), c.id, prive.equipements_du_site(c.id, true) from public.campuses c order by c.id;

-- La dernière révision publiable de chaque site : une écriture directe (administration, relevé, maintenance) ou une
-- correction de l'école encore acceptée sur le même établissement, ou déjà constatée en ligne. Même règle que les horaires.
create view prive.equipements_a_publier as
select c.id as campus_id, r.revision, r.facts
from public.campuses c
left join lateral (
  select x.* from prive.revisions_equipements x
  where x.campus_id = c.id
    and (x.proposal_id is null or exists (
      select 1 from prive.page_proposals p
      where p.campus_id = c.id and p.applied_revision = x.revision
        and (p.status = 'en_ligne' or (p.status = 'acceptee' and p.institution_id = c.institution_id))
    ))
  order by x.ordre desc limit 1
) r on true;
revoke all on table prive.equipements_a_publier from public, anon, authenticated, service_role;

-- La projection publique, avec la révision des équipements et son contenu en dernières colonnes (même définition que
-- `20261202200000` sinon) : une seule ligne, donc un seul instant, pour les deux.
create or replace view public.public_campuses with (security_barrier = true) as
select
  c.id,
  c.institution_id,
  i.name as institution_name,
  c.label,
  i.kind,
  c.slug,
  c.division_id,
  d.path::text as division_path,
  (select array_agg(a.slug::text order by a.level)
     from public.geo_divisions a where d.path operator(extensions.<@) a.path) as division_slugs,
  (select array_agg(a.name order by a.level)
     from public.geo_divisions a where d.path operator(extensions.<@) a.path) as division_names,
  c.neighbourhood,
  c.landmark,
  extensions.st_y(c.position) as latitude,
  extensions.st_x(c.position) as longitude,
  c.verification_state,
  c.verified_on,
  c.curriculum_note,
  c.surveyed_at,
  c.located_at,
  c.origin,
  c.updated_at,
  c.public_phone,
  c.public_phone_agreed_on,
  c.school_declared_on,
  c.public_number,
  i.acronym as institution_acronym,
  i.founded_year,
  i.website_url,
  coalesce(h.shifts::text[], '{}'::text[]) as shifts,
  c.teaching_languages::text[] as teaching_languages,
  c.profile_declared_on,
  c.profile_source,
  sp.public_number as same_place_number,
  case when sp.id is not null then coalesce(spi.name || ' — ' || sp.label, spi.name) end as same_place_name,
  case when c.public_phone is null then c.sign_phone end as signboard_phone,
  (c.public_phone is not null and c.public_phone = c.sign_phone) as public_phone_on_signboard,
  h.revision as shifts_revision,
  e.revision as facts_revision,
  coalesce(e.facts, '[]'::jsonb) as facts
from public.campuses c
join public.institutions i on i.id = c.institution_id
join public.geo_divisions d on d.id = c.division_id
left join public.campuses sp
  on sp.id = c.same_place_as_campus_id and sp.publication = 'publiee' and sp.trashed_at is null
left join public.institutions spi on spi.id = sp.institution_id
left join prive.horaires_a_publier h on h.campus_id = c.id
left join prive.equipements_a_publier e on e.campus_id = c.id
where c.publication = 'publiee';
revoke all on table public.public_campuses from public, anon, authenticated, service_role;
grant select on table public.public_campuses to anon, authenticated;

-- L'historique d'une ligne garde la proposition de l'école qui l'a écrite.
alter table prive.campus_fact_history add column proposal_id uuid,
  add column proposal_step text check (proposal_step in ('acceptation', 'retour')),
  add constraint campus_fact_history_proposal_step check ((proposal_id is null) = (proposal_step is null));
comment on column prive.campus_fact_history.proposal_id is
  'La proposition de l''école dont l''acceptation (ou le retour arrière) a écrit cette ligne (lot 3 SaaS) ; nulle pour une saisie de l''administration ou un relevé.';
comment on column prive.campus_fact_history.proposal_step is
  '`acceptation` : l''écriture de la proposition acceptée ; `retour` : le retour au catalogue quand elle repasse « à revérifier ». Nulle hors des propositions.';
-- Le retour au catalogue remonte l'historique d'une ligne, du plus récent au plus ancien.
create index campus_fact_history_par_site on prive.campus_fact_history (campus_id, id);

-- 3. La rubrique dans le circuit des propositions ----------------------------------------------------------------------------

-- La version de départ d'une rubrique : ce que la fiche dit et qui l'a dit. Elle lit désormais une table : `stable`.
create or replace function prive.base_de_rubrique(c public.campuses, p_rubric text) returns jsonb
language sql stable set search_path = '' as $$
  select case p_rubric
    when 'horaires' then jsonb_build_object(
      'shifts', to_jsonb(coalesce((select array_agg(s order by s) from unnest(c.shifts::text[]) s), '{}'::text[])),
      'source', c.shifts_source, 'declared_on', c.shifts_declared_on)
    when 'equipements' then jsonb_build_object('facts', prive.equipements_du_site(c.id, false))
  end;
$$;

-- La proposition normalisée, ou un refus. Horaires : une liste triée, sans doublon, de 1 à 4 valeurs connues.
-- Équipements : de 1 à 40 changements, un par équipement (et nom d'un « autre »), triés.
create or replace function prive.normaliser_proposition(p_rubric text, p_proposed jsonb) returns jsonb
language plpgsql immutable set search_path = '' as $$
declare
  v text[];
  v_changements jsonb := '[]'::jsonb;
  v_ch jsonb;
  v_cle text;
  v_nom text;
  v_etat text;
  v_note text;
begin
  if p_rubric = 'horaires' then
    if p_proposed is null or jsonb_typeof(p_proposed) <> 'object' or jsonb_typeof(p_proposed -> 'shifts') <> 'array'
       or exists (select 1 from jsonb_object_keys(p_proposed) k where k <> 'shifts')
       or exists (select 1 from jsonb_array_elements(p_proposed -> 'shifts') e where jsonb_typeof(e) <> 'string') then
      raise exception 'Les horaires proposés sont mal formés.' using errcode = '22023';
    end if;
    select coalesce(array_agg(distinct x order by x), '{}') into v from jsonb_array_elements_text(p_proposed -> 'shifts') x;
    if cardinality(v) = 0 then
      raise exception 'Choisissez au moins un horaire.' using errcode = '22023';
    end if;
    if exists (select 1 from unnest(v) x where x not in ('matin', 'apres_midi', 'journee', 'soir')) then
      raise exception 'Un horaire proposé n''est pas connu.' using errcode = '22023';
    end if;
    return jsonb_build_object('shifts', to_jsonb(v));
  end if;

  if p_rubric = 'equipements' then
    if p_proposed is null or jsonb_typeof(p_proposed) <> 'object' or jsonb_typeof(p_proposed -> 'changes') <> 'array'
       or exists (select 1 from jsonb_object_keys(p_proposed) k where k <> 'changes') then
      raise exception 'Les équipements proposés sont mal formés.' using errcode = '22023';
    end if;
    if jsonb_array_length(p_proposed -> 'changes') = 0 then
      raise exception 'Changez au moins un équipement.' using errcode = '22023';
    end if;
    if jsonb_array_length(p_proposed -> 'changes') > 40 then
      raise exception 'Trop de changements à la fois (40 au plus).' using errcode = '22023';
    end if;
    for v_ch in select e from jsonb_array_elements(p_proposed -> 'changes') e loop
      if jsonb_typeof(v_ch) <> 'object'
         or exists (select 1 from jsonb_object_keys(v_ch) k where k not in ('key', 'label', 'value', 'note'))
         or jsonb_typeof(v_ch -> 'key') is distinct from 'string' or jsonb_typeof(v_ch -> 'value') is distinct from 'string'
         or coalesce(jsonb_typeof(v_ch -> 'label'), 'null') not in ('string', 'null')
         or coalesce(jsonb_typeof(v_ch -> 'note'), 'null') not in ('string', 'null') then
        raise exception 'Un équipement proposé est mal formé.' using errcode = '22023';
      end if;
      v_cle := v_ch ->> 'key';
      v_etat := v_ch ->> 'value';
      -- Les listes de la base disent ce qui est connu (un équipement ajouté à la liste est accepté sans toucher ici).
      begin
        perform v_cle::public.equipment_key, v_etat::public.equipment_state;
      exception when check_violation then
        raise exception 'Un équipement ou un état proposé n''est pas connu.' using errcode = '22023';
      end;
      v_nom := nullif(btrim(v_ch ->> 'label'), '');
      if (v_cle = 'autre') <> (v_nom is not null) or char_length(v_nom) > 80 then
        raise exception 'Nommez cet autre équipement (80 caractères au plus) ; les autres n''ont pas de nom à donner.'
          using errcode = '22023';
      end if;
      v_note := nullif(btrim(v_ch ->> 'note'), '');
      if v_note is not null and (char_length(v_note) > 300 or v_etat = 'non_precise') then
        raise exception 'Une précision accompagne « il y en a » ou « il n''y en a pas » (300 caractères au plus).'
          using errcode = '22023';
      end if;
      v_changements := v_changements || jsonb_build_object('key', v_cle, 'label', v_nom, 'value', v_etat, 'note', v_note);
    end loop;
    if jsonb_array_length(v_changements) <> (select count(distinct jsonb_build_array(e -> 'key', e -> 'label'))
                                            from jsonb_array_elements(v_changements) e) then
      raise exception 'Un même équipement est proposé deux fois.' using errcode = '22023';
    end if;
    select jsonb_agg(e order by e ->> 'key' collate "C", e ->> 'label' collate "C" nulls first) into v_changements
    from jsonb_array_elements(v_changements) e;
    return jsonb_build_object('changes', v_changements);
  end if;

  raise exception 'Cette rubrique ne se corrige pas encore depuis l''espace école.' using errcode = '22023';
end;
$$;

-- Une proposition doit changer quelque chose par rapport à sa version de départ. Équipements : chaque changement, un par
-- un. « Non précisé » ne change rien là où rien n'est noté (ou déjà « non précisé ») ; une déclaration de l'école déjà
-- identique (état et précision) non plus. Une ligne vue sur place que l'école déclare devient la sienne : c'est un
-- changement (la provenance change).
create function prive.controler_changement(p_rubric text, p_base jsonb, p_proposed jsonb) returns void
language plpgsql immutable set search_path = '' as $$
declare
  v_ch jsonb;
  v_ligne jsonb;
begin
  if p_rubric = 'horaires' then
    if p_proposed -> 'shifts' = p_base -> 'shifts' then
      raise exception 'Rien ne change : ces horaires sont déjà enregistrés dans le catalogue.' using errcode = '22023';
    end if;
    return;
  end if;
  for v_ch in select e from jsonb_array_elements(p_proposed -> 'changes') e loop
    v_ligne := null;
    select f into v_ligne from jsonb_array_elements(p_base -> 'facts') f
    where f ->> 'key' = v_ch ->> 'key' and (f ->> 'label') is not distinct from (v_ch ->> 'label');
    if (v_ch ->> 'value' = 'non_precise' and (v_ligne is null or v_ligne ->> 'value' = 'non_precise'))
       or (v_ch ->> 'value' <> 'non_precise' and v_ligne ->> 'source' = 'ecole' and v_ligne ->> 'value' = v_ch ->> 'value'
           and (v_ligne ->> 'note') is not distinct from (v_ch ->> 'note')) then
      raise exception 'Rien ne change pour un des équipements proposés : relisez votre proposition.' using errcode = '22023';
    end if;
  end loop;
end;
$$;

-- Le contenu des équipements après la proposition, sans identifiant, dans l'ordre de `prive.equipements_du_site` : ce
-- que l'acceptation écrirait le jour `p_jour`. Sert à reconnaître une proposition déjà appliquée.
create function prive.equipements_apres(p_facts jsonb, p_proposed jsonb, p_jour date) returns jsonb
language sql immutable set search_path = '' as $$
  with depart as (
    select * from jsonb_to_recordset(coalesce(p_facts, '[]'::jsonb))
      as b(key text, label text, value text, source text, observed_on date, note text)
  ), changements as (
    select * from jsonb_to_recordset(coalesce(p_proposed -> 'changes', '[]'::jsonb))
      as x(key text, label text, value text, note text)
  ), resultat as (
    select d.key, d.label, d.value, d.source, d.observed_on, d.note from depart d
    where not exists (select 1 from changements x where x.key = d.key and x.label is not distinct from d.label)
    union all
    select x.key, x.label, x.value, 'ecole', p_jour, x.note from changements x where x.value <> 'non_precise'
  )
  select coalesce(jsonb_agg(jsonb_build_object('key', r.key, 'label', r.label, 'value', r.value, 'source', r.source,
                                               'observed_on', r.observed_on, 'note', r.note)
                            order by r.key collate "C", r.label collate "C" nulls first), '[]'::jsonb)
  from resultat r;
$$;

-- Écrit les équipements proposés d'un site, et eux seuls : « il y en a » ou « il n'y en a pas » deviennent une
-- déclaration de l'école datée `p_declared_on` ; « non précisé » retire la ligne. L'historique garde chaque ligne avec la
-- proposition. Sans garde : jamais exécutable par l'API ; l'appelant (la relecture) contrôle l'acteur et le périmètre et
-- tient déjà le site verrouillé.
create function prive.appliquer_equipements(
  p_campus uuid, p_proposed jsonb, p_declared_on date, p_actor uuid, p_proposal uuid
) returns void
language plpgsql set search_path = '' as $$
declare
  v_ch jsonb;
  v_avant public.campus_facts;
  v_apres public.campus_facts;
begin
  if p_declared_on is null or p_declared_on > (current_timestamp at time zone 'Africa/Brazzaville')::date
     or p_actor is null or jsonb_typeof(p_proposed -> 'changes') is distinct from 'array' then
    raise exception 'Des équipements, qui les dit et quand (une date réelle).' using errcode = '22023';
  end if;
  perform 1 from public.campuses c where c.id = p_campus for update;
  if not found then
    raise exception 'Site introuvable.' using errcode = 'PT404';
  end if;
  for v_ch in select e from jsonb_array_elements(p_proposed -> 'changes') e loop
    select f.* into v_avant from public.campus_facts f
    where f.campus_id = p_campus and f.key = (v_ch ->> 'key') and f.custom_label is not distinct from (v_ch ->> 'label')
    for update;
    if v_ch ->> 'value' = 'non_precise' then
      if found then
        delete from public.campus_facts f where f.id = v_avant.id;
        insert into prive.campus_fact_history (fact_id, campus_id, action, before_data, recorded_by, proposal_id, proposal_step)
        values (v_avant.id, p_campus, 'retrait', to_jsonb(v_avant), p_actor, p_proposal, 'acceptation');
      end if;
    elsif found then
      update public.campus_facts f set value = v_ch ->> 'value', source = 'ecole', observed_on = p_declared_on,
        note = v_ch ->> 'note'
      where f.id = v_avant.id
      returning f.* into v_apres;
      insert into prive.campus_fact_history (fact_id, campus_id, action, before_data, after_data, recorded_by, proposal_id,
                                             proposal_step)
      values (v_apres.id, p_campus, 'modification', to_jsonb(v_avant), to_jsonb(v_apres), p_actor, p_proposal, 'acceptation');
    else
      insert into public.campus_facts (campus_id, key, custom_label, value, source, observed_on, note)
      values (p_campus, v_ch ->> 'key', v_ch ->> 'label', v_ch ->> 'value', 'ecole', p_declared_on, v_ch ->> 'note')
      returning * into v_apres;
      insert into prive.campus_fact_history (fact_id, campus_id, action, after_data, recorded_by, proposal_id, proposal_step)
      values (v_apres.id, p_campus, 'ajout', to_jsonb(v_apres), p_actor, p_proposal, 'acceptation');
    end if;
  end loop;
end;
$$;

-- Une ligne (`null` : pas de ligne) dit-elle ce qu'une correction a écrit ? Même état, déclarée par l'école le jour de
-- l'envoi (à Brazzaville), même précision ; « non précisé » : pas de ligne. Sert au constat seulement : il juge ce que la
-- fiche montre, pas qui l'a écrit (le retour au catalogue, lui, lit l'historique).
create function prive.ligne_ecrite_par(p_ligne jsonb, p_ch jsonb, p_jour date) returns boolean
language sql immutable set search_path = '' as $$
  select case when p_ch ->> 'value' = 'non_precise' then p_ligne is null
              else p_ligne is not null and p_ligne ->> 'value' = p_ch ->> 'value' and p_ligne ->> 'source' = 'ecole'
                   and (p_ligne ->> 'observed_on')::date = p_jour
                   and (p_ligne ->> 'note') is not distinct from (p_ch ->> 'note') end;
$$;

-- Une correction acceptée qui repasse « à revérifier » (transfert, fusion, restauration) quitte aussi le catalogue. La
-- décision se prend sur l'HISTORIQUE des écritures (`prive.campus_fact_history`), jamais sur une ressemblance de valeurs :
-- pour chaque ligne que la correction a nommée (suivie par site, clé et libellé, car une ligne retirée puis remise change
-- d'identifiant), on remonte ses écritures de la plus récente à la plus ancienne. On saute les retours déjà faits et les
-- acceptations des corrections à revérifier ; on s'arrête à la première autre écriture : NTanova, un relevé, ou une
-- correction encore acceptée ou en ligne. Si une acceptation a été sautée, la ligne reprend l'état d'avant la plus ancienne
-- d'entre elles (`before_data`, ou pas de ligne si elle l'avait ajoutée) ; sinon, rien ne bouge. Garde-fou : si la dernière
-- écriture connue n'est pas la ligne en place (changement hors de l'historique), rien ne bouge.
-- Ainsi deux corrections inédites sur la même ligne (V0 → V1 → V2), toutes deux à revérifier, rendent V0 dans n'importe
-- quel ordre, y compris en une seule instruction (transfert) ; une ligne que NTanova a remise, retirée ou réécrite après la
-- correction reste telle quelle, même si elle ressemble à ce que la correction avait écrit. Une écriture par ligne, gardée
-- par l'historique (`retour`) avec la correction dont l'état d'avant est rendu ; la révision qu'elle tire ne dépend d'aucune
-- proposition. L'acteur : le compte du geste, sinon (restauration en SQL) celui qui avait accepté.
create function prive.retirer_equipements_a_reverifier() returns trigger
language plpgsql security definer set search_path = '' as $$
declare
  v_acteur uuid := coalesce(public.current_user_id(), new.accepted_by);
  v_ch jsonb;
  v_ligne public.campus_facts;
  v_existe boolean;
  v_h prive.campus_fact_history;
  v_derniere boolean;
  v_rendue prive.campus_fact_history;
  v_vise jsonb;
  v_apres public.campus_facts;
begin
  perform 1 from public.campuses c where c.id = new.campus_id for update;
  if not found or v_acteur is null then
    return null;
  end if;
  for v_ch in select e from jsonb_array_elements(coalesce(new.proposed -> 'changes', '[]'::jsonb)) e loop
    select f.* into v_ligne from public.campus_facts f
    where f.campus_id = new.campus_id and f.key = (v_ch ->> 'key')
      and f.custom_label is not distinct from (v_ch ->> 'label')
    for update;
    v_existe := found;
    v_derniere := true;
    v_rendue := null;
    for v_h in
      select h.* from prive.campus_fact_history h
      where h.campus_id = new.campus_id
        and coalesce(h.after_data, h.before_data) ->> 'key' = v_ch ->> 'key'
        and (coalesce(h.after_data, h.before_data) ->> 'custom_label') is not distinct from (v_ch ->> 'label')
      order by h.id desc
    loop
      if v_derniere then
        v_derniere := false;
        exit when case when v_existe
                       then v_h.after_data is null or (v_h.after_data ->> 'id')::uuid <> v_ligne.id
                            or (v_h.after_data ->> 'value', v_h.after_data ->> 'source',
                                (v_h.after_data ->> 'observed_on')::date, v_h.after_data ->> 'note')
                               is distinct from (v_ligne.value::text, v_ligne.source::text, v_ligne.observed_on, v_ligne.note)
                       else v_h.after_data is not null end;
      end if;
      continue when v_h.proposal_step = 'retour';
      exit when v_h.proposal_step is distinct from 'acceptation'
             or not exists (select 1 from prive.page_proposals p
                            where p.id = v_h.proposal_id and p.status = 'a_reverifier');
      v_rendue := v_h;
    end loop;
    continue when v_rendue.id is null;
    v_vise := v_rendue.before_data;
    if v_vise is null then
      if v_existe then
        delete from public.campus_facts f where f.id = v_ligne.id;
        insert into prive.campus_fact_history (fact_id, campus_id, action, before_data, recorded_by, proposal_id, proposal_step)
        values (v_ligne.id, new.campus_id, 'retrait', to_jsonb(v_ligne), v_acteur, v_rendue.proposal_id, 'retour');
      end if;
    elsif v_existe then
      continue when (v_ligne.value::text, v_ligne.source::text, v_ligne.observed_on, v_ligne.note)
                    is not distinct from (v_vise ->> 'value', v_vise ->> 'source', (v_vise ->> 'observed_on')::date,
                                          v_vise ->> 'note');
      update public.campus_facts f set value = (v_vise ->> 'value')::public.equipment_state,
        source = (v_vise ->> 'source')::public.fact_source, observed_on = (v_vise ->> 'observed_on')::date,
        note = v_vise ->> 'note'
      where f.id = v_ligne.id
      returning f.* into v_apres;
      insert into prive.campus_fact_history (fact_id, campus_id, action, before_data, after_data, recorded_by, proposal_id,
                                             proposal_step)
      values (v_apres.id, new.campus_id, 'modification', to_jsonb(v_ligne), to_jsonb(v_apres), v_acteur,
              v_rendue.proposal_id, 'retour');
    else
      insert into public.campus_facts (campus_id, key, custom_label, value, source, observed_on, note)
      values (new.campus_id, (v_vise ->> 'key')::public.equipment_key, v_vise ->> 'custom_label',
              (v_vise ->> 'value')::public.equipment_state, (v_vise ->> 'source')::public.fact_source,
              (v_vise ->> 'observed_on')::date, v_vise ->> 'note')
      returning * into v_apres;
      insert into prive.campus_fact_history (fact_id, campus_id, action, after_data, recorded_by, proposal_id, proposal_step)
      values (v_apres.id, new.campus_id, 'ajout', to_jsonb(v_apres), v_acteur, v_rendue.proposal_id, 'retour');
    end if;
  end loop;
  return null;
end;
$$;
create trigger page_proposals_equipements_a_reverifier after update of status on prive.page_proposals
  for each row when (old.status = 'acceptee' and new.status = 'a_reverifier' and new.rubric = 'equipements')
  execute function prive.retirer_equipements_a_reverifier();

-- Une révision servie porte-t-elle encore les lignes d'une correction acceptée, telles que l'acceptation les a écrites
-- (« non précisé » : pas de ligne) ? Sert au constat : « en ligne » si oui, même dans une révision plus récente.
create function prive.lignes_servies(p_facts jsonb, p_p prive.page_proposals) returns boolean
language sql stable set search_path = '' as $$
  select coalesce(bool_and(prive.ligne_ecrite_par(l.f, x, (p_p.submitted_at at time zone 'Africa/Brazzaville')::date)), false)
  from jsonb_array_elements(coalesce(p_p.proposed -> 'changes', '[]'::jsonb)) x
  left join lateral (
    select y as f from jsonb_array_elements(coalesce(p_facts, '[]'::jsonb)) y
    where y ->> 'key' = x ->> 'key' and (y ->> 'label') is not distinct from (x ->> 'label')
    limit 1
  ) l on true;
$$;

-- 4. L'école : lire sa rubrique, proposer ----------------------------------------------------------------------------------

-- Même définition que `20261202100000`, avec la rubrique des équipements (leur contenu est dans `base`).
create or replace function public.my_campus_page(p_campus uuid, p_rubric text)
returns table (campus_id uuid, institution_name text, campus_name text, public_number text, published boolean,
               shifts text[], shifts_source text, shifts_declared_on date, base jsonb, entries_open boolean)
language plpgsql stable security definer set search_path = '' as $$
begin
  if p_rubric is null or p_rubric not in ('horaires', 'equipements') then
    raise exception 'Cette rubrique ne se corrige pas encore depuis l''espace école.' using errcode = '22023';
  end if;
  if not public.school_membership_allows(p_campus, 'proposer_site') then
    raise exception 'Votre accès ne permet pas de proposer une correction pour ce site.' using errcode = '42501';
  end if;
  return query
  select c.id, i.name, coalesce(nullif(btrim(c.label), ''), c.slug::text), c.public_number::text, c.publication = 'publiee',
         coalesce((select array_agg(s order by s) from unnest(c.shifts::text[]) s), '{}'::text[]),
         c.shifts_source, c.shifts_declared_on, prive.base_de_rubrique(c, p_rubric), prive.propositions_ouvertes()
  from public.campuses c join public.institutions i on i.id = c.institution_id
  where c.id = p_campus;
end;
$$;

-- Même définition que `20261202100000`, le contrôle « rien ne change » par rubrique (`prive.controler_changement`).
create or replace function public.submit_page_proposal(p_id uuid, p_campus uuid, p_rubric text, p_base jsonb, p_proposed jsonb)
returns table (proposal_id uuid, status public.statut_proposition, submitted_at timestamptz, replayed boolean)
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_compte uuid := public.current_user_id();
  v_propose jsonb;
  v_p prive.page_proposals;
  v_m record;
  v_base jsonb;
  v_contrainte text;
begin
  if v_compte is null then
    raise exception 'Connectez-vous d''abord.' using errcode = '42501';
  end if;
  if p_id is null or p_campus is null then
    raise exception 'Envoi incomplet.' using errcode = '22023';
  end if;
  v_propose := prive.normaliser_proposition(p_rubric, p_proposed);

  -- Un envoi rejoué (double appui, réponse perdue).
  select * into v_p from prive.page_proposals x where x.id = p_id;
  if found then
    if v_p.author_id = v_compte and v_p.campus_id = p_campus and v_p.rubric = p_rubric and v_p.proposed = v_propose then
      return query select v_p.id, v_p.status, v_p.submitted_at, true;
      return;
    end if;
    raise exception 'Cet envoi existe déjà avec un autre contenu.' using errcode = 'PT409';
  end if;

  if not prive.propositions_ouvertes() then
    raise exception 'NTanova a suspendu les nouvelles corrections pour le moment. Réessayez plus tard.' using errcode = 'PT423';
  end if;
  select * into v_m from prive.mandat_pour_proposer(p_campus);
  select prive.base_de_rubrique(c, p_rubric) into v_base from public.campuses c where c.id = p_campus;
  if p_base is distinct from v_base then
    raise exception 'La page a changé depuis votre lecture : relisez-la avant d''envoyer.' using errcode = 'PT409';
  end if;
  perform prive.controler_changement(p_rubric, v_base, v_propose);

  begin
    insert into prive.page_proposals as x (id, institution_id, institution_name, campus_id, campus_name, rubric, author_id,
                                           membership_id, base, proposed)
    values (p_id, v_m.institution_id, v_m.institution_name, p_campus, v_m.campus_name, p_rubric, v_compte,
            v_m.membership_id, v_base, v_propose)
    returning x.* into v_p;
  exception when unique_violation then
    get stacked diagnostics v_contrainte = constraint_name;
    -- Deux envois simultanés du même identifiant : l'un l'a écrit, l'autre le rejoue.
    select * into v_p from prive.page_proposals x where x.id = p_id;
    if found and v_p.author_id = v_compte and v_p.campus_id = p_campus and v_p.rubric = p_rubric and v_p.proposed = v_propose then
      return query select v_p.id, v_p.status, v_p.submitted_at, true;
      return;
    elsif found or v_contrainte = 'page_proposals_pkey' then
      raise exception 'Cet envoi existe déjà avec un autre contenu.' using errcode = 'PT409';
    end if;
    raise exception 'Une correction de cette rubrique attend déjà la relecture de NTanova.' using errcode = '23505';
  end;
  return query select v_p.id, v_p.status, v_p.submitted_at, false;
end;
$$;

-- 5. L'administration : décider, constater, lire la file ---------------------------------------------------------------------

-- Même définition que `20261202200000`, avec l'acceptation des équipements.
create or replace function public.decide_page_proposal(p_id uuid, p_row_version integer, p_decision text, p_message text)
returns table (status public.statut_proposition, row_version integer, applied_revision uuid, replayed boolean)
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_admin uuid;
  v_texte text := nullif(btrim(coalesce(p_message, '')), '');
  v_vise public.statut_proposition;
  v_campus uuid;
  c public.campuses;
  v_p prive.page_proposals;
  v_actuels jsonb;
  v_revision uuid;
  v_jour date;
begin
  perform public.exiger_admin_session();
  v_admin := public.current_user_id();
  v_vise := case p_decision when 'preciser' then 'precision_demandee' when 'refuser' then 'refusee'
                            when 'accepter' then 'acceptee' end;
  if p_id is null or v_vise is null then
    raise exception 'Dire la décision : preciser, refuser ou accepter.' using errcode = '22023';
  end if;
  if p_decision in ('preciser', 'refuser') and (v_texte is null or char_length(v_texte) < 3 or char_length(v_texte) > 500) then
    raise exception 'Écris la phrase que l''école lira (3 à 500 caractères).' using errcode = '22023';
  end if;

  select x.campus_id into v_campus from prive.page_proposals x where x.id = p_id;
  if v_campus is null then
    raise exception 'Proposition introuvable.' using errcode = 'PT404';
  end if;
  -- Le site d'abord, comme un rattachement ; puis la proposition.
  select x.* into c from public.campuses x where x.id = v_campus for update;
  select * into v_p from prive.page_proposals x where x.id = p_id for update;

  if v_p.status = v_vise and p_row_version = v_p.row_version - 1
     and (v_vise = 'acceptee' or v_texte = v_p.status_reason) then
    return query select v_p.status, v_p.row_version, v_p.applied_revision, true;
    return;
  end if;
  if v_p.status not in ('envoyee', 'precision_demandee', 'a_reverifier') then
    raise exception 'Cette proposition est déjà tranchée (« % »).', v_p.status using errcode = 'PT409';
  end if;
  if p_row_version is distinct from v_p.row_version then
    raise exception 'La proposition a changé depuis ta lecture : relis-la.' using errcode = 'PT409';
  end if;
  if v_vise = 'precision_demandee' and v_p.status = 'precision_demandee' then
    raise exception 'Une question attend déjà la réponse de l''école.' using errcode = 'PT409';
  end if;

  if v_vise <> 'refusee'
     and (c.id is null or c.trashed_at is not null or c.institution_id is distinct from v_p.institution_id) then
    raise exception 'Le site n''appartient plus à l''établissement de cette proposition.'
      using errcode = 'PT409';
  end if;

  if v_vise = 'acceptee' then
    v_jour := (v_p.submitted_at at time zone 'Africa/Brazzaville')::date;
    v_actuels := prive.base_de_rubrique(c, v_p.rubric);
    if v_p.rubric = 'equipements' then
      if v_actuels -> 'facts' = prive.equipements_apres(v_p.base -> 'facts', v_p.proposed, v_jour) then
        -- Déjà là (une acceptation d'avant une restauration) : rien à réécrire, la révision en place est retenue.
        v_revision := prive.revision_equipements_du_site(v_campus);
      elsif v_actuels = v_p.base then
        perform prive.appliquer_equipements(v_campus, v_p.proposed, v_jour, v_admin, v_p.id);
        v_revision := prive.revision_equipements_du_site(v_campus);
        update prive.revisions_equipements r set proposal_id = v_p.id where r.revision = v_revision;
      else
        raise exception 'Les équipements de la fiche ont changé depuis l''envoi : demande une précision ou refuse.'
          using errcode = 'PT409';
      end if;
    elsif v_actuels -> 'shifts' = v_p.proposed -> 'shifts' then
      -- Déjà là (une acceptation d'avant une restauration, une saisie de l'administration) : rien à réécrire.
      v_revision := c.shifts_revision;
    elsif v_actuels -> 'shifts' = v_p.base -> 'shifts' then
      perform prive.appliquer_horaires(
        v_campus, (select array_agg(x::public.study_shift) from jsonb_array_elements_text(v_p.proposed -> 'shifts') x),
        'ecole', v_jour, v_admin, v_p.id);
      select x.shifts_revision into v_revision from public.campuses x where x.id = v_campus;
      update prive.revisions_horaires r set proposal_id = v_p.id where r.revision = v_revision;
    else
      raise exception 'Les horaires de la fiche ont changé depuis l''envoi : demande une précision ou refuse.'
        using errcode = 'PT409';
    end if;
    update prive.page_proposals x set status = 'acceptee', status_reason = null, accepted_at = now(), accepted_by = v_admin,
      applied_revision = v_revision
    where x.id = p_id returning x.* into v_p;
  else
    insert into prive.page_proposal_messages (id, proposal_id, author_kind, author_id, kind, body)
    values (gen_random_uuid(), p_id, 'ntanova', v_admin, case when v_vise = 'refusee' then 'refus' else 'precision' end, v_texte);
    update prive.page_proposals x set status = v_vise, status_reason = v_texte where x.id = p_id returning x.* into v_p;
  end if;
  return query select v_p.status, v_p.row_version, v_p.applied_revision, false;
end;
$$;

-- Même définition que `20261204100000`, la révision lue dans la table de la rubrique constatée ; une correction des
-- équipements est aussi en ligne dans une révision plus récente qui porte encore ses lignes.
create or replace function public.record_public_revision(p_campus uuid, p_rubric text, p_url text, p_revision_seen uuid,
                                                         p_built_at timestamptz default null)
returns table (proposal_id uuid, status public.statut_proposition, online_at timestamptz)
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_admin uuid;
  c public.campuses;
  v_attendue text;
  v_ordre_vu bigint;
  v_ordre_accepte bigint;
  v_revision_site uuid;
  v_facts_vus jsonb;
  v_resultat jsonb := '[]'::jsonb;
  v_p prive.page_proposals;
  v_vise public.statut_proposition;
begin
  perform public.exiger_admin_session();
  v_admin := public.current_user_id();
  if p_rubric is null or p_rubric not in ('horaires', 'equipements') then
    raise exception 'Cette rubrique ne se constate pas.' using errcode = '22023';
  end if;
  if p_built_at > now() + interval '10 minutes' then
    raise exception 'Le moment de construction lu est dans l''avenir.' using errcode = '22023';
  end if;
  select x.* into c from public.campuses x where x.id = p_campus for update;
  if not found then
    raise exception 'Site introuvable.' using errcode = 'PT404';
  end if;
  v_attendue := (select r.origine_publique from prive.reglages_vitrine r where r.seul)
                || '/ecoles/' || c.slug::text || '-' || c.public_number::text || '/';
  if c.publication <> 'publiee' or c.trashed_at is not null then
    raise exception 'Ce site n''est plus publié.' using errcode = 'PT409';
  end if;
  if p_url is distinct from v_attendue then
    raise exception 'Le constat se lit à l''adresse publique de la fiche (%).', v_attendue using errcode = '22023';
  end if;

  if p_rubric = 'horaires' then
    select r.ordre into v_ordre_vu from prive.revisions_horaires r
    where r.campus_id = c.id and r.revision = p_revision_seen;
    v_revision_site := c.shifts_revision;
  else
    select r.ordre, r.facts into v_ordre_vu, v_facts_vus from prive.revisions_equipements r
    where r.campus_id = c.id and r.revision = p_revision_seen;
    v_revision_site := prive.revision_equipements_du_site(c.id);
  end if;

  for v_p in
    select * from prive.page_proposals x
    where x.campus_id = p_campus and x.rubric = p_rubric and x.status = 'acceptee'
    order by x.accepted_at, x.id
    for update
  loop
    v_ordre_accepte := case p_rubric
      when 'horaires' then (select r.ordre from prive.revisions_horaires r where r.revision = v_p.applied_revision)
      else (select r.ordre from prive.revisions_equipements r where r.revision = v_p.applied_revision)
    end;
    -- Horaires : une seule valeur, une révision plus récente la remplace. Équipements : une révision plus récente qui
    -- porte encore les lignes de la correction (un autre équipement a changé, un relevé est passé) la met en ligne.
    v_vise := case
      when v_ordre_vu is not null and p_revision_seen = v_p.applied_revision then 'en_ligne'
      when p_rubric = 'equipements' and v_ordre_vu > v_ordre_accepte and prive.lignes_servies(v_facts_vus, v_p) then 'en_ligne'
      when v_ordre_vu > v_ordre_accepte then 'remplacee'
      else 'acceptee'
    end;
    if v_vise = 'en_ligne' then
      update prive.page_proposals x set status = 'en_ligne', status_reason = null, online_at = now(), online_url = p_url,
        online_built_at = p_built_at
      where x.id = v_p.id returning x.* into v_p;
    elsif v_vise = 'remplacee' then
      update prive.page_proposals x set status = 'remplacee',
        status_reason = 'Une révision plus récente du catalogue est en ligne à sa place.'
      where x.id = v_p.id returning x.* into v_p;
    end if;
    v_resultat := v_resultat || jsonb_build_object('proposition', v_p.id, 'etat', v_p.status);
    proposal_id := v_p.id;
    status := v_p.status;
    online_at := v_p.online_at;
    return next;
  end loop;

  insert into prive.constats_publication (actor, campus_id, rubric, url, revision_seen, campus_revision, result, built_at)
  values (v_admin, p_campus, p_rubric, p_url, p_revision_seen, v_revision_site, v_resultat, p_built_at);
end;
$$;

-- La file de l'administration (même définition que `20261204100000`), avec les équipements du catalogue à cet instant en
-- dernière colonne ; `current_revision` est celle de la rubrique de la proposition.
drop function public.admin_page_proposals(text);
create function public.admin_page_proposals(p_view text)
returns table (proposal_id uuid, status public.statut_proposition, rubric public.rubrique_vitrine, institution_id uuid,
               institution_name text, campus_id uuid, campus_name text, campus_moved boolean, campus_published boolean,
               public_path text, author_name text, base jsonb, proposed jsonb, current_shifts text[],
               current_revision uuid, applied_revision uuid, submitted_at timestamptz, status_changed_at timestamptz,
               status_reason text, accepted_at timestamptz, due_at timestamptz, online_at timestamptz, online_url text,
               row_version integer, messages jsonb, online_built_at timestamptz, current_facts jsonb)
language plpgsql stable security definer set search_path = '' as $$
begin
  perform public.exiger_admin_session();
  if p_view is null or p_view not in ('a_traiter', 'attente_ecole', 'a_publier', 'closes') then
    raise exception 'Dire la file : a_traiter, attente_ecole, a_publier ou closes.' using errcode = '22023';
  end if;
  return query
  select p.id, p.status, p.rubric, p.institution_id, p.institution_name, p.campus_id,
         coalesce(nullif(btrim(c.label), ''), c.slug::text, p.campus_name),
         c.id is null or c.institution_id is distinct from p.institution_id or c.trashed_at is not null,
         coalesce(c.publication = 'publiee', false),
         case when c.id is not null then '/ecoles/' || c.slug::text || '-' || c.public_number::text || '/' end,
         nullif(pr.display_name, ''), p.base, p.proposed,
         coalesce((select array_agg(s order by s) from unnest(c.shifts::text[]) s), '{}'::text[]),
         case when p.rubric = 'equipements' then prive.revision_equipements_du_site(c.id) else c.shifts_revision end,
         p.applied_revision, p.submitted_at, p.status_changed_at, p.status_reason, p.accepted_at,
         prive.echeance_mise_en_ligne(p.accepted_at), p.online_at, p.online_url, p.row_version, prive.dialogue_de(p.id),
         p.online_built_at,
         case when p.rubric = 'equipements' and c.id is not null then prive.equipements_du_site(c.id, false) end
  from prive.page_proposals p
  left join public.campuses c on c.id = p.campus_id
  left join public.profiles pr on pr.id = p.author_id
  where case p_view
    when 'a_traiter' then p.status in ('envoyee', 'a_reverifier')
    when 'attente_ecole' then p.status = 'precision_demandee'
    when 'a_publier' then p.status = 'acceptee'
    else p.status in ('refusee', 'en_ligne', 'retiree', 'remplacee')
  end
  order by case when p_view = 'closes' then -extract(epoch from p.status_changed_at) else extract(epoch from p.submitted_at) end,
           p.id
  limit case when p_view = 'closes' then 50 else 200 end;
end;
$$;

-- 6. Les écritures de l'administration verrouillent le site d'abord (même définition sinon) ----------------------------------

create or replace function public.set_school_fact(p_campus uuid, p_fact uuid, p_key public.equipment_key, p_label text,
                                                  p_value public.equipment_state, p_source public.fact_source,
                                                  p_observed_on date, p_note text)
returns uuid
language plpgsql security definer set search_path = '' as $$
declare v_before jsonb;v_after jsonb;v_id uuid;
begin
  perform public.exiger_admin_session();
  if p_key is null or p_value is null or p_source is null or p_observed_on is null
    or p_observed_on>(current_timestamp at time zone 'Africa/Brazzaville')::date then
    raise exception 'Équipement, état, source et date réelle sont requis.' using errcode='22023';
  end if;
  if p_key='autre' and nullif(btrim(p_label),'') is null then
    raise exception 'Précise cet autre équipement.' using errcode='22023';
  end if;
  if p_source='terrain' and not (p_value='present' or (p_value='absent' and p_key='cloture')) then
    raise exception 'Le terrain dit seulement ce qu''il a vu : « il y en a ». Une absence se déclare par l’école (sauf la clôture, visible de la rue).' using errcode='22023';
  end if;
  -- Lot 3 SaaS : le site d'abord, comme l'acceptation d'une proposition d'équipements.
  perform 1 from public.campuses x where x.id = p_campus for update;
  if not found then raise exception 'École introuvable.' using errcode='P0002';end if;
  if p_fact is not null then
    select to_jsonb(f) into v_before from public.campus_facts f where id=p_fact and campus_id=p_campus for update;
    if not found then raise exception 'Équipement introuvable.' using errcode='P0002';end if;
    update public.campus_facts f set key=p_key,custom_label=case when p_key='autre' then nullif(btrim(p_label),'') else null end,
      value=p_value,source=p_source,observed_on=p_observed_on,note=nullif(btrim(p_note),'')
      where id=p_fact returning id,to_jsonb(f) into v_id,v_after;
  else
    insert into public.campus_facts(campus_id,key,custom_label,value,source,observed_on,note)
      values(p_campus,p_key,case when p_key='autre' then nullif(btrim(p_label),'') else null end,p_value,p_source,p_observed_on,nullif(btrim(p_note),''))
      returning id,to_jsonb(campus_facts) into v_id,v_after;
  end if;
  insert into prive.campus_fact_history(fact_id,campus_id,action,before_data,after_data,recorded_by)
    values(v_id,p_campus,case when p_fact is null then 'ajout' else 'modification' end,v_before,v_after,public.current_user_id());
  return v_id;
exception when unique_violation then
  raise exception 'Cet équipement existe déjà : modifie sa ligne.' using errcode='22023';
end;
$$;

create or replace function public.withdraw_school_fact(p_campus uuid,p_fact uuid) returns void
language plpgsql security definer set search_path='' as $$
declare v_before jsonb;
begin
  perform public.exiger_admin_session();
  -- Lot 3 SaaS : le site d'abord, comme l'acceptation d'une proposition d'équipements.
  perform 1 from public.campuses x where x.id = p_campus for update;
  delete from public.campus_facts f where id=p_fact and campus_id=p_campus returning to_jsonb(f) into v_before;
  if not found then raise exception 'Équipement introuvable.' using errcode='P0002';end if;
  insert into prive.campus_fact_history(fact_id,campus_id,action,before_data,recorded_by)
    values(p_fact,p_campus,'retrait',v_before,public.current_user_id());
end;
$$;

-- 7. Les droits d'exécution --------------------------------------------------------------------------------------------------

revoke all on function
  prive.equipements_du_site(uuid, boolean), prive.revision_equipements_du_site(uuid),
  prive.tirer_revision_equipements(uuid), prive.equipements_modifies(),
  prive.base_de_rubrique(public.campuses, text), prive.normaliser_proposition(text, jsonb),
  prive.controler_changement(text, jsonb, jsonb), prive.equipements_apres(jsonb, jsonb, date),
  prive.appliquer_equipements(uuid, jsonb, date, uuid, uuid), prive.retirer_equipements_a_reverifier(),
  prive.ligne_ecrite_par(jsonb, jsonb, date),
  prive.lignes_servies(jsonb, prive.page_proposals),
  public.my_campus_page(uuid, text), public.submit_page_proposal(uuid, uuid, text, jsonb, jsonb),
  public.decide_page_proposal(uuid, integer, text, text),
  public.record_public_revision(uuid, text, text, uuid, timestamptz), public.admin_page_proposals(text),
  public.set_school_fact(uuid, uuid, public.equipment_key, text, public.equipment_state, public.fact_source, date, text),
  public.withdraw_school_fact(uuid, uuid)
from public, anon, authenticated, service_role;
grant execute on function
  public.my_campus_page(uuid, text), public.submit_page_proposal(uuid, uuid, text, jsonb, jsonb),
  public.decide_page_proposal(uuid, integer, text, text),
  public.record_public_revision(uuid, text, text, uuid, timestamptz), public.admin_page_proposals(text),
  public.set_school_fact(uuid, uuid, public.equipment_key, text, public.equipment_state, public.fact_source, date, text),
  public.withdraw_school_fact(uuid, uuid)
to authenticated;

comment on function public.admin_page_proposals(text) is
  'Administration : la file de relecture des corrections de page (horaires, équipements), avec la fiche du catalogue à cet instant.';
