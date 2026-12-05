-- Lot C2-a de « Mon école » (ticket 288, décision K6 du fondateur) : la direction propose le MOT DE LA DIRECTION depuis
-- « Ma page » ; NTanova relit ; la fiche publique change. Première PR : le contrat et les droits, sans écran.
--
-- 1. LA PORTÉE. Le mot appartient à l'établissement (`institution_statements`, commun à tous ses sites, visible sur les
--    seules pages confirmées) ; une proposition vise un site. La rubrique `mot` garde le site d'ENVOI (le contexte de
--    l'écran, la trace, le chemin public) mais vit à l'échelle de l'ÉTABLISSEMENT :
--    - le droit est `proposer_commun` (un mandat actif de portée établissement), relu par la base sous verrou ; un mandat
--      limité à un site est refusé (`42501`), pour proposer, répondre ou retirer ;
--    - une seule proposition du mot ouverte (envoyée ou en attente de précision) par établissement, quel que soit le site
--      d'envoi (`page_proposals_un_mot_ouvert`) ;
--    - la version de départ est le mot de l'établissement et sa date (`prive.mot_de_l_etablissement`) ;
--    - la révision, le constat et l'acceptation se lisent sur l'établissement, pas sur le site d'envoi.
--    Le sort des propositions du mot quand le périmètre change : elles SUIVENT L'ÉTABLISSEMENT. Le transfert, la fusion
--    ou la suppression du site d'envoi ne les touchent pas (le mandat d'établissement qui les a permises reste, et le mot
--    reste celui de l'établissement) ; elles passent « à revérifier » quand l'établissement disparaît (suppression, ou
--    rattachement de son dernier site à une autre école : le rattachement refuse déjà deux mots et transporte celui qui
--    reste, geste de NTanova). Une acceptation exige que l'établissement ait encore un site actif.
-- 2. PROPOSER : un texte de 1 à 400 signes (règles de `set_campus_statement`) ou le retrait explicite (`body` nul) ;
--    quelque chose doit changer. Le reste du circuit est celui des horaires : envoi rejouable par son identifiant,
--    dialogue, retrait par l'auteur, entrées suspendables.
-- 3. ACCEPTER (`prive.appliquer_mot`) écrit le mot de l'établissement, ou le retire, dans la même transaction, avec
--    l'accord en privé (`prive.campus_statement_agreements`) : daté du jour de l'envoi à Brazzaville, canal
--    `espace_ecole`, fonction `autre` (la liste `fonction_direction` est celle du relevé ; la fonction réelle, notée par
--    NTanova à l'invitation, est recopiée dans `verified_function`, avec le rôle du mandat), la proposition et son étape.
--    L'auteur reste tracé par la proposition, l'acteur par `recorded_by`. Contenu égal au départ : on écrit ; déjà égal
--    au résultat : rien à réécrire ; sinon `PT409`.
-- 4. LA RÉVISION DU MOT (`prive.revisions_mot`), une par établissement et par transaction qui change
--    `institution_statements`, quel que soit le chemin (relecture, `set_campus_statement`, rattachement, maintenance),
--    retrait compris. `public_campuses` sert, dans la même ligne, la dernière révision publiable et son texte
--    (`statement_revision`, `statement_body`, `statement_stated_on`), sur les seules pages confirmées ; la fiche porte la
--    révision (`data-revision-mot`) ; le constat (`record_public_revision`, rubrique `mot`) la lit sur une page confirmée
--    de l'établissement, et refuse une page non confirmée : un établissement sans page confirmée a un mot accepté qui ne
--    paraît nulle part, et ne passe jamais « en ligne ». `public_campus_statements` lit la même révision (code d'avant).
-- 4 bis. UNE ACCEPTÉE QUI REPASSE « À REVÉRIFIER » (restauration ; disparition de l'établissement) rend le mot d'avant,
--    décidé sur l'historique des accords, jamais sur une ressemblance de textes (même règle que les horaires).
-- 5. LIRE : `my_institution_statement(site)` (le mot, sa date, sa provenance, la version de départ, les entrées ouvertes,
--    le droit de proposer, les sites de l'établissement et s'ils montrent le mot) ; `my_page_proposals` ajoute les
--    propositions du mot de l'établissement pour qui a le droit `proposer_commun`. La file de l'administration ajoute le
--    mot du catalogue à cet instant et les pages où il paraît.
-- 6. `set_campus_statement` garde sa signature et son corps ; il verrouille les sites de l'établissement puis
--    l'établissement, dans le même ordre que l'acceptation (`prive.verrouiller_le_mot`).
--
-- Le mot posé sur un seul site (`campus_statements`, d'avant le 13/11) n'est plus lu : la migration refuse de s'appliquer
-- s'il en reste un (`set_campus_statement` le reprend à l'échelle de l'établissement).
-- Codes de refus : ceux des propositions de page (`42501`, `22023`, `23505`, `PT404`, `PT409`, `PT423`).
-- Compatible avec le code d'avant : `public_campus_statements` garde ses colonnes ; les fonctions gardent leurs
-- paramètres ; la file de l'administration a deux colonnes de plus, en dernier.
-- Retour arrière : `supabase/retours/20261207100000_mot_propose_par_l_ecole.retour.sql`.

do $$
begin
  if exists (select 1 from public.campus_statements) then
    raise exception 'Un mot de la direction est encore posé sur un seul site (campus_statements) : le reprendre par set_campus_statement avant cette migration.';
  end if;
end;
$$;

-- 1. La rubrique et la portée ----------------------------------------------------------------------------------------------

alter domain public.rubrique_vitrine drop constraint rubrique_vitrine_check;
alter domain public.rubrique_vitrine add constraint rubrique_vitrine_check check (value in ('horaires', 'equipements', 'mot'));

-- Une seule proposition du mot attend la relecture par établissement, quel que soit le site d'envoi.
create unique index page_proposals_un_mot_ouvert on prive.page_proposals (institution_id)
  where rubric = 'mot' and status in ('envoyee', 'precision_demandee');
create index page_proposals_mot_par_etablissement on prive.page_proposals (institution_id, submitted_at) where rubric = 'mot';

-- 2. L'accord : l'espace école, la proposition, le rôle et la fonction --------------------------------------------------------

alter table prive.campus_statement_agreements
  add column proposal_id uuid,
  add column proposal_step text check (proposal_step in ('acceptation', 'retour')),
  add column school_role public.role_ecole,
  add column verified_function text check (char_length(verified_function) <= 80),
  add constraint campus_statement_agreements_proposition check ((proposal_id is null) = (proposal_step is null));
comment on column prive.campus_statement_agreements.proposal_id is
  'La proposition de l''école dont l''acceptation (ou le retour arrière) a écrit ce mot (lot C2-a) ; nulle pour une saisie de l''administration.';
comment on column prive.campus_statement_agreements.verified_function is
  'La fonction de la personne, notée par NTanova à l''invitation (`school_invitations.verified_function`) : `agreed_role` vaut alors `autre`.';
alter table prive.campus_statement_agreements drop constraint campus_statement_agreements_channel_check,
  add constraint campus_statement_agreements_channel_check
    check (channel in ('whatsapp', 'appel', 'sur_place', 'autre', 'fondateur', 'espace_ecole'));
-- Un retrait venu de l'école garde son canal et sa fonction ; un retrait de l'administration n'en a pas.
alter table prive.campus_statement_agreements drop constraint campus_statement_accord_complet,
  add constraint campus_statement_accord_complet check (
    (body is null and stated_on is null and ((agreed_role is null and channel is null) or proposal_id is not null))
    or (body is not null and stated_on is not null and agreed_role is not null and channel is not null)
  );
create index campus_statement_agreements_par_etablissement on prive.campus_statement_agreements (institution_id, id);

-- 3. Le mot d'un établissement et ses révisions ---------------------------------------------------------------------------

-- Le mot de l'établissement tel que le catalogue le dit : `{ body, stated_on }`, nuls sans mot.
create function prive.mot_de_l_etablissement(p_institution uuid) returns jsonb
language sql stable set search_path = '' as $$
  select jsonb_build_object('body', s.body, 'stated_on', s.stated_on)
  from (select 1) x left join public.institution_statements s on s.institution_id = p_institution;
$$;

create table prive.revisions_mot (
  revision uuid primary key,
  institution_id uuid not null references public.institutions(id) on delete cascade,
  ordre bigint generated always as identity,
  body text,
  stated_on date,
  proposal_id uuid,
  check ((body is null) = (stated_on is null))
);
comment on table prive.revisions_mot is
  'Les révisions du mot de la direction d''un établissement (lot C2-a) : une par transaction qui le change, retrait compris (texte nul), avec le texte servi. `proposal_id` : la proposition de l''école que cette révision a écrite.';
create index revisions_mot_par_etablissement on prive.revisions_mot (institution_id, ordre desc);
create index revisions_mot_par_proposition on prive.revisions_mot (proposal_id) where proposal_id is not null;
alter table prive.revisions_mot enable row level security;
revoke all on table prive.revisions_mot from public, anon, authenticated, service_role;
revoke all on sequence prive.revisions_mot_ordre_seq from public, anon, authenticated, service_role;

create function prive.revision_mot_de(p_institution uuid) returns uuid
language sql stable set search_path = '' as $$
  select r.revision from prive.revisions_mot r where r.institution_id = p_institution order by r.ordre desc limit 1;
$$;

-- Tire une révision du mot d'un établissement, ou met à jour celle que la même transaction a déjà tirée. Rien quand le
-- texte et sa date ne changent pas, sauf si la dernière révision est celle d'une correction acceptée : une écriture d'une
-- autre transaction (NTanova qui redit le même mot) en tire une nouvelle, qui ne dépend plus de la correction.
create function prive.tirer_revision_mot(p_institution uuid) returns void
language plpgsql security definer set search_path = '' as $$
declare
  v_garde text := 'ntanova.revision_mot_' || replace(p_institution::text, '-', '');
  v_body text;
  v_jour date;
  v_derniere prive.revisions_mot;
  v_revision uuid;
begin
  if p_institution is null or not exists (select 1 from public.institutions i where i.id = p_institution) then
    return;
  end if;
  select s.body, s.stated_on into v_body, v_jour from public.institution_statements s where s.institution_id = p_institution;
  select r.* into v_derniere from prive.revisions_mot r
  where r.institution_id = p_institution order by r.ordre desc limit 1 for update;
  if found and v_derniere.revision::text = coalesce(current_setting(v_garde, true), '') then
    update prive.revisions_mot r set body = v_body, stated_on = v_jour where r.revision = v_derniere.revision;
  elsif found and (v_derniere.body, v_derniere.stated_on) is not distinct from (v_body, v_jour)
        and v_derniere.proposal_id is null then
    return;
  elsif not found and v_body is null then
    return;
  else
    v_revision := gen_random_uuid();
    insert into prive.revisions_mot (revision, institution_id, body, stated_on) values (v_revision, p_institution, v_body, v_jour);
    perform set_config(v_garde, v_revision::text, true);
  end if;
end;
$$;

create function prive.mot_modifie() returns trigger
language plpgsql security definer set search_path = '' as $$
begin
  if tg_op <> 'INSERT' then
    perform prive.tirer_revision_mot(old.institution_id);
  end if;
  if tg_op = 'INSERT' or (tg_op = 'UPDATE' and new.institution_id is distinct from old.institution_id) then
    perform prive.tirer_revision_mot(new.institution_id);
  end if;
  return null;
end;
$$;
create trigger institution_statements_revision after insert or update or delete on public.institution_statements
  for each row execute function prive.mot_modifie();

-- Le point de départ : une révision par établissement qui a un mot.
insert into prive.revisions_mot (revision, institution_id, body, stated_on)
select gen_random_uuid(), s.institution_id, s.body, s.stated_on from public.institution_statements s order by s.institution_id;

-- La dernière révision publiable du mot de chaque établissement : une écriture directe (administration, rattachement,
-- maintenance), ou une correction de l'école encore acceptée sur cet établissement, ou déjà constatée en ligne.
create view prive.mot_a_publier as
select i.id as institution_id, r.revision, r.body, r.stated_on
from public.institutions i
left join lateral (
  select x.* from prive.revisions_mot x
  where x.institution_id = i.id
    and (x.proposal_id is null or exists (
      select 1 from prive.page_proposals p
      where p.rubric = 'mot' and p.applied_revision = x.revision
        and (p.status = 'en_ligne' or (p.status = 'acceptee' and p.institution_id = i.id))
    ))
  order by x.ordre desc limit 1
) r on true;
revoke all on table prive.mot_a_publier from public, anon, authenticated, service_role;

-- La projection publique, avec la révision du mot et son texte en dernières colonnes (même définition que
-- `20261206100000` sinon) : sur une page confirmée seulement, une seule ligne, donc un seul instant, pour les deux.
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
  coalesce(e.facts, '[]'::jsonb) as facts,
  case when c.verification_state = 'verifiee' and c.trashed_at is null then m.revision end as statement_revision,
  case when c.verification_state = 'verifiee' and c.trashed_at is null then m.body end as statement_body,
  case when c.verification_state = 'verifiee' and c.trashed_at is null then m.stated_on end as statement_stated_on
from public.campuses c
join public.institutions i on i.id = c.institution_id
join public.geo_divisions d on d.id = c.division_id
left join public.campuses sp
  on sp.id = c.same_place_as_campus_id and sp.publication = 'publiee' and sp.trashed_at is null
left join public.institutions spi on spi.id = sp.institution_id
left join prive.horaires_a_publier h on h.campus_id = c.id
left join prive.equipements_a_publier e on e.campus_id = c.id
left join prive.mot_a_publier m on m.institution_id = c.institution_id
where c.publication = 'publiee';
revoke all on table public.public_campuses from public, anon, authenticated, service_role;
grant select on table public.public_campuses to anon, authenticated;

-- La vue d'avant garde ses colonnes et sa règle (sites publiés et confirmés) ; elle lit la même révision.
create or replace view public.public_campus_statements with (security_barrier = true) as
select c.id as campus_id, m.body, m.stated_on
from public.campuses c
join prive.mot_a_publier m on m.institution_id = c.institution_id
where c.publication = 'publiee' and c.trashed_at is null and c.verification_state = 'verifiee' and m.body is not null;
revoke all on public.public_campus_statements from public, anon, authenticated, service_role;
grant select on public.public_campus_statements to anon, authenticated;

-- 4. Écrire le mot : l'acceptation, la saisie de l'administration, le retour --------------------------------------------------

-- L'ordre des verrous de qui ÉCRIT le mot (acceptation, saisie de l'administration) : tous les sites de l'établissement,
-- par identifiant, puis l'établissement. Écrire le mot redate chaque site (`updated_at`) : sans cet ordre, une saisie
-- depuis un site et une acceptation envoyée d'un autre s'attendraient l'une l'autre. Un rattachement (le site, puis les
-- établissements) suit le même sens. Rend faux si l'établissement n'existe pas.
create function prive.verrouiller_le_mot(p_institution uuid) returns boolean
language plpgsql volatile set search_path = '' as $$
begin
  perform 1 from public.campuses c where c.institution_id = p_institution order by c.id for update;
  perform 1 from public.institutions i where i.id = p_institution for update;
  return found;
end;
$$;

-- Écrit le mot de l'établissement (ou le retire, `p_body` nul) avec l'accord de l'espace école. Sans garde : jamais
-- exécutable par l'API ; l'appelant (la relecture) contrôle l'acteur et le périmètre et tient l'établissement verrouillé.
create function prive.appliquer_mot(
  p_institution uuid, p_campus uuid, p_body text, p_declared_on date, p_actor uuid, p_proposal uuid,
  p_role public.role_ecole, p_function text
) returns void
language plpgsql set search_path = '' as $$
declare
  v_texte text := nullif(btrim(p_body), '');
begin
  if (p_body is not null and (v_texte is null or char_length(v_texte) > 400)) or p_declared_on is null
     or p_declared_on > (current_timestamp at time zone 'Africa/Brazzaville')::date or p_actor is null or p_proposal is null then
    raise exception 'Le mot (400 caractères au plus) ou son retrait, qui le dit et quand (une date réelle).' using errcode = '22023';
  end if;
  perform 1 from public.institutions i where i.id = p_institution for update;
  if not found then
    raise exception 'Établissement introuvable.' using errcode = 'PT404';
  end if;
  if v_texte is null then
    delete from public.institution_statements where institution_id = p_institution;
  else
    insert into public.institution_statements (institution_id, body, stated_on) values (p_institution, v_texte, p_declared_on)
    on conflict (institution_id) do update set body = excluded.body, stated_on = excluded.stated_on;
  end if;
  update public.campuses set updated_at = now() where institution_id = p_institution;
  insert into prive.campus_statement_agreements (campus_id, institution_id, body, stated_on, agreed_role, channel, recorded_by,
                                                 proposal_id, proposal_step, school_role, verified_function)
  values (p_campus, p_institution, v_texte, case when v_texte is not null then p_declared_on end, 'autre', 'espace_ecole',
          p_actor, p_proposal, 'acceptation', p_role, nullif(btrim(p_function), ''));
end;
$$;

-- Même corps que `20261120230000` (canaux compris) ; les verrous suivent `prive.verrouiller_le_mot`, comme l'acceptation
-- d'une proposition du mot : une saisie de l'administration et une acceptation ne se croisent plus sans se voir.
create or replace function public.set_campus_statement(p_campus uuid, p_body text, p_stated_on date, p_role public.fonction_direction, p_channel text)
returns void
language plpgsql security definer set search_path = '' as $$
declare
  v_texte text := nullif(btrim(p_body), '');
  v_institution uuid;
begin
  perform public.exiger_gestion_site(p_campus);
  if v_texte is null then
    if p_stated_on is not null or p_role is not null or p_channel is not null then
      raise exception 'Écris le mot de la direction, ou retire-le sans rien d’autre.' using errcode = '22023';
    end if;
  elsif length(v_texte) > 400 or p_stated_on is null
    or p_stated_on > (current_timestamp at time zone 'Africa/Brazzaville')::date
    or p_role is null or p_channel is null or p_channel not in ('whatsapp', 'appel', 'sur_place', 'autre', 'fondateur') then
    raise exception 'Le mot (400 caractères au plus), sa date réelle, la fonction et le canal de l’accord sont requis.' using errcode = '22023';
  end if;
  -- Lot C2-a : les sites de l'établissement puis l'établissement (`prive.verrouiller_le_mot`), comme l'acceptation d'une
  -- proposition du mot ; le site relu ensuite, sous verrou.
  select c.institution_id into v_institution from public.campuses c where c.id = p_campus;
  if not found then raise exception 'École introuvable.' using errcode = 'P0002'; end if;
  perform prive.verrouiller_le_mot(v_institution);
  if not exists (select 1 from public.campuses c where c.id = p_campus and c.institution_id = v_institution) then
    raise exception 'Le site vient de changer d''école : relis la fiche.' using errcode = 'PT409';
  end if;
  if v_texte is null then
    delete from public.institution_statements where institution_id = v_institution;
    if not found and not exists (select 1 from public.campus_statements where campus_id = p_campus) then
      raise exception 'Cette école n’a pas de mot de la direction.' using errcode = 'P0002';
    end if;
  else
    insert into public.institution_statements (institution_id, body, stated_on) values (v_institution, v_texte, p_stated_on)
    on conflict (institution_id) do update set body = excluded.body, stated_on = excluded.stated_on;
  end if;
  -- Le mot d'avant, posé sur un seul site, laisse la place à celui de l'école.
  delete from public.campus_statements where campus_id in (select c.id from public.campuses c where c.institution_id = v_institution);
  update public.campuses set updated_at = now() where institution_id = v_institution;
  insert into prive.campus_statement_agreements (campus_id, institution_id, body, stated_on, agreed_role, channel, recorded_by)
  values (p_campus, v_institution, v_texte, p_stated_on, p_role, p_channel, public.current_user_id());
end;
$$;

-- Une correction du mot acceptée qui repasse « à revérifier » (restauration, disparition de l'établissement) rend le mot
-- d'avant. La décision se lit dans l'HISTORIQUE des accords de l'établissement, jamais dans une ressemblance de textes : on
-- remonte les écritures, de la plus récente à la plus ancienne ; on saute les retours déjà faits et les acceptations des
-- corrections à revérifier ; on s'arrête à la première autre écriture (NTanova, une correction encore acceptée ou en
-- ligne). Le mot reprend l'état qu'avait écrit l'écriture qui précède la plus ancienne acceptation sautée (aucun mot s'il
-- n'y en a pas). Garde-fou : si la dernière écriture connue ne dit pas le mot en place (un rattachement l'a transporté,
-- une écriture a échappé à l'historique), rien ne bouge. L'acteur : le compte du geste, sinon celui qui avait accepté.
create function prive.rendre_mot_d_avant() returns trigger
language plpgsql security definer set search_path = '' as $$
declare
  v_acteur uuid := coalesce(public.current_user_id(), new.accepted_by);
  v_en_place public.institution_statements;
  v_existe boolean;
  v_h prive.campus_statement_agreements;
  v_derniere boolean := true;
  v_rendue prive.campus_statement_agreements;
  v_avant prive.campus_statement_agreements;
begin
  perform 1 from public.institutions i where i.id = new.institution_id for update;
  if not found or v_acteur is null then
    return null;
  end if;
  select s.* into v_en_place from public.institution_statements s where s.institution_id = new.institution_id for update;
  v_existe := found;
  for v_h in
    select h.* from prive.campus_statement_agreements h where h.institution_id = new.institution_id order by h.id desc
  loop
    if v_derniere then
      v_derniere := false;
      exit when (v_h.body, v_h.stated_on) is distinct from
                (case when v_existe then v_en_place.body end, case when v_existe then v_en_place.stated_on end);
    end if;
    continue when v_h.proposal_step = 'retour';
    exit when v_h.proposal_step is distinct from 'acceptation'
           or not exists (select 1 from prive.page_proposals p where p.id = v_h.proposal_id and p.status = 'a_reverifier');
    v_rendue := v_h;
  end loop;
  if v_rendue.id is null then
    return null;
  end if;
  select h.* into v_avant from prive.campus_statement_agreements h
  where h.institution_id = new.institution_id and h.id < v_rendue.id order by h.id desc limit 1;
  if v_avant.body is null then
    if not v_existe then
      return null;
    end if;
    delete from public.institution_statements s where s.institution_id = new.institution_id;
  else
    if v_existe and (v_en_place.body, v_en_place.stated_on) is not distinct from (v_avant.body, v_avant.stated_on) then
      return null;
    end if;
    insert into public.institution_statements (institution_id, body, stated_on)
    values (new.institution_id, v_avant.body, v_avant.stated_on)
    on conflict (institution_id) do update set body = excluded.body, stated_on = excluded.stated_on;
  end if;
  insert into prive.campus_statement_agreements (campus_id, institution_id, body, stated_on, agreed_role, channel, recorded_by,
                                                 proposal_id, proposal_step, school_role, verified_function)
  values (v_rendue.campus_id, new.institution_id, v_avant.body, v_avant.stated_on,
          case when v_avant.body is not null then v_avant.agreed_role end,
          case when v_avant.body is not null then v_avant.channel end,
          v_acteur, v_rendue.proposal_id, 'retour',
          case when v_avant.body is not null then v_avant.school_role end,
          case when v_avant.body is not null then v_avant.verified_function end);
  return null;
end;
$$;
create trigger page_proposals_mot_a_reverifier after update of status on prive.page_proposals
  for each row when (old.status = 'acceptee' and new.status = 'a_reverifier' and new.rubric = 'mot')
  execute function prive.rendre_mot_d_avant();

-- 5. Le périmètre : les propositions du mot suivent l'établissement -------------------------------------------------------

-- Même définition que `20261202100000` ; le transfert, la fusion ou la suppression d'un site laisse les propositions du
-- mot envoyées depuis lui (elles relèvent de l'établissement) ; la disparition de l'établissement les renvoie toutes.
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
  -- Lot 2 : envoyées, en attente de précision, ou acceptées sans être encore en ligne. Lot C2-a : le mot suit
  -- l'établissement.
  update prive.page_proposals p set status = 'a_reverifier', status_reason = p_motif
  where p.status in ('envoyee', 'precision_demandee', 'acceptee')
    and case when p_campus is not null then p.campus_id = p_campus and p.rubric <> 'mot'
             else p.institution_id = p_institution end;
end;
$$;

-- 6. La rubrique dans le circuit des propositions ----------------------------------------------------------------------------

-- Même définition que `20261206100000`, avec le mot : celui de l'établissement du site et sa date.
create or replace function prive.base_de_rubrique(c public.campuses, p_rubric text) returns jsonb
language sql stable set search_path = '' as $$
  select case p_rubric
    when 'horaires' then jsonb_build_object(
      'shifts', to_jsonb(coalesce((select array_agg(s order by s) from unnest(c.shifts::text[]) s), '{}'::text[])),
      'source', c.shifts_source, 'declared_on', c.shifts_declared_on)
    when 'equipements' then jsonb_build_object('facts', prive.equipements_du_site(c.id, false))
    when 'mot' then prive.mot_de_l_etablissement(c.institution_id)
  end;
$$;

-- Même définition que `20261206100000`, avec le mot : `{ body: texte }` (1 à 400 signes, sans espaces au bord) ou
-- `{ body: null }`, le retrait explicite.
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
  v_texte text;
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

  if p_rubric = 'mot' then
    if p_proposed is null or jsonb_typeof(p_proposed) <> 'object' or not (p_proposed ? 'body')
       or exists (select 1 from jsonb_object_keys(p_proposed) k where k <> 'body')
       or jsonb_typeof(p_proposed -> 'body') not in ('string', 'null') then
      raise exception 'Le mot proposé est mal formé.' using errcode = '22023';
    end if;
    v_texte := nullif(btrim(p_proposed ->> 'body'), '');
    if jsonb_typeof(p_proposed -> 'body') = 'string' and v_texte is null then
      raise exception 'Écrivez le mot de la direction, ou proposez son retrait.' using errcode = '22023';
    end if;
    if char_length(v_texte) > 400 then
      raise exception 'Le mot de la direction tient en 400 caractères au plus.' using errcode = '22023';
    end if;
    return jsonb_build_object('body', v_texte);
  end if;

  raise exception 'Cette rubrique ne se corrige pas encore depuis l''espace école.' using errcode = '22023';
end;
$$;

-- Même définition que `20261206100000`, avec le mot : un texte identique, ou le retrait d'un mot absent, ne change rien.
create or replace function prive.controler_changement(p_rubric text, p_base jsonb, p_proposed jsonb) returns void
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
  if p_rubric = 'mot' then
    if (p_proposed ->> 'body') is null and (p_base ->> 'body') is null then
      raise exception 'Rien ne change : l''établissement n''a pas de mot de la direction à retirer.' using errcode = '22023';
    end if;
    if (p_proposed ->> 'body') is not distinct from (p_base ->> 'body') then
      raise exception 'Rien ne change : ce mot est déjà celui de l''établissement.' using errcode = '22023';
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

-- Le mandat actif de portée ÉTABLISSEMENT qui permet au compte connecté de proposer le mot, À CET INSTANT, verrouillé
-- jusqu'à la fin de la transaction : le site d'envoi (`prive.verrouiller_perimetre`, `for share`) s'il est donné, sinon
-- l'établissement (`for share`, avec au moins un site actif), puis le mandat (`for share`). Le droit est relu par
-- `school_membership_allows(…, 'proposer_commun')`. Un mandat limité à un site ne suffit pas. Refus `42501` sinon.
create function prive.mandat_pour_le_mot(
  p_institution uuid, p_campus uuid,
  out membership_id uuid, out institution_id uuid, out institution_name text, out campus_name text
)
language plpgsql volatile set search_path = '' as $$
declare
  v_compte uuid := public.current_user_id();
  v_noms record;
  v_permis boolean := false;
begin
  if v_compte is null then
    raise exception 'Connectez-vous d''abord.' using errcode = '42501';
  end if;
  if p_institution is not null then
    begin
      select * into v_noms from prive.verrouiller_perimetre(p_institution, p_campus);
      if p_campus is not null then
        -- Le site, puis l'établissement (comme `set_campus_statement` et l'acceptation) : une saisie du mot attend.
        perform 1 from public.institutions i where i.id = p_institution for share;
        v_permis := public.school_membership_allows(p_campus, 'proposer_commun');
      else
        v_permis := exists (
          select 1 from public.campuses c
          where c.institution_id = p_institution and c.trashed_at is null and c.publication <> 'retiree'
            and public.school_membership_allows(c.id, 'proposer_commun'));
      end if;
    exception when sqlstate '22023' or sqlstate 'PT404' then
      v_permis := false;
    end;
  end if;
  if v_permis then
    select m.id into membership_id
    from public.school_memberships m
    where m.account_id = v_compte and m.status = 'actif' and m.institution_id = p_institution and m.campus_id is null
    order by m.granted_at, m.id
    limit 1
    for share;
  end if;
  if membership_id is null then
    raise exception 'Le mot de la direction est commun à tout l''établissement : votre accès ne permet pas de le proposer.'
      using errcode = '42501';
  end if;
  institution_id := p_institution;
  institution_name := v_noms.institution_name;
  campus_name := v_noms.campus_name;
end;
$$;

-- 7. L'école : lire le mot, proposer, suivre, répondre, retirer ------------------------------------------------------------

-- Le mot de l'établissement d'un site, tel que le catalogue le dit, pour qui a un accès à ce site : le texte, sa date,
-- sa provenance (`ecole` : proposé depuis l'espace école ; `administration` : recueilli par NTanova), la version de départ,
-- les entrées ouvertes, le droit de proposer (`proposer_commun`) et les sites actifs de l'établissement avec, pour chacun,
-- s'il montre le mot (publié et confirmé). Un mandat de site ne voit, des autres sites, que les publiés. Ni la fonction ni
-- le canal de l'accord : ils restent en privé.
create function public.my_institution_statement(p_campus uuid)
returns table (campus_id uuid, institution_id uuid, institution_name text, campus_name text, public_number text,
               published boolean, body text, stated_on date, source text, base jsonb, entries_open boolean,
               can_propose boolean, sites jsonb)
language plpgsql stable security definer set search_path = '' as $$
begin
  if not public.school_membership_allows(p_campus, 'proposer_site') then
    raise exception 'Votre accès ne permet pas de lire la page de ce site.' using errcode = '42501';
  end if;
  return query
  select c.id, c.institution_id, i.name, coalesce(nullif(btrim(c.label), ''), c.slug::text), c.public_number::text,
         c.publication = 'publiee', s.body, s.stated_on,
         case when s.institution_id is null then null
              when (select h.channel from prive.campus_statement_agreements h
                    where h.institution_id = c.institution_id order by h.id desc limit 1) = 'espace_ecole' then 'ecole'
              else 'administration' end,
         prive.base_de_rubrique(c, 'mot'), prive.propositions_ouvertes(),
         public.school_membership_allows(p_campus, 'proposer_commun'),
         (select coalesce(jsonb_agg(jsonb_build_object(
                    'campus_id', k.id, 'campus_name', coalesce(nullif(btrim(k.label), ''), k.slug::text),
                    'public_number', k.public_number::text, 'published', k.publication = 'publiee',
                    'confirmed', k.verification_state = 'verifiee',
                    'shows_statement', k.publication = 'publiee' and k.verification_state = 'verifiee')
                  order by coalesce(nullif(btrim(k.label), ''), k.slug::text), k.id), '[]'::jsonb)
          from public.campuses k
          where k.institution_id = c.institution_id and k.trashed_at is null and k.publication <> 'retiree'
            -- Un mandat de site ne lit des autres sites que ceux qui sont publiés : leur nom est déjà public, celui d'un
            -- site en préparation ne l'est pas (relecture de la PR 289).
            and (k.id = c.id or k.publication = 'publiee'
                 or public.school_membership_allows(p_campus, 'proposer_commun')))
  from public.campuses c
  join public.institutions i on i.id = c.institution_id
  left join public.institution_statements s on s.institution_id = c.institution_id
  where c.id = p_campus;
end;
$$;

-- Même définition que `20261206100000`, le mandat selon la rubrique : le mot demande une portée établissement.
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
  if p_rubric = 'mot' then
    select * into v_m from prive.mandat_pour_le_mot((select c.institution_id from public.campuses c where c.id = p_campus), p_campus);
  else
    select * into v_m from prive.mandat_pour_proposer(p_campus);
  end if;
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
    elsif v_contrainte = 'page_proposals_un_mot_ouvert' then
      raise exception 'Une correction du mot de la direction attend déjà la relecture de NTanova (il est commun à vos sites).'
        using errcode = '23505';
    end if;
    raise exception 'Une correction de cette rubrique attend déjà la relecture de NTanova.' using errcode = '23505';
  end;
  return query select v_p.id, v_p.status, v_p.submitted_at, false;
end;
$$;

-- Même définition que `20261202200000`, avec les propositions du mot de l'établissement pour qui peut les proposer.
create or replace function public.my_page_proposals(p_campus uuid)
returns table (proposal_id uuid, rubric public.rubrique_vitrine, status public.statut_proposition, base jsonb,
               proposed jsonb, submitted_at timestamptz, status_changed_at timestamptz, status_reason text, mine boolean,
               row_version integer, accepted_at timestamptz, online_at timestamptz, messages jsonb)
language plpgsql stable security definer set search_path = '' as $$
declare
  v_commun boolean;
begin
  if not public.school_membership_allows(p_campus, 'proposer_site') then
    raise exception 'Votre accès ne permet pas de suivre les corrections de ce site.' using errcode = '42501';
  end if;
  v_commun := public.school_membership_allows(p_campus, 'proposer_commun');
  return query
  select p.id, p.rubric, p.status, p.base, p.proposed, p.submitted_at, p.status_changed_at,
         -- Le motif d'un changement de périmètre est interne ; la phrase de NTanova (précision, refus) se lit.
         case when p.status in ('precision_demandee', 'refusee') then p.status_reason end,
         p.author_id = (select public.current_user_id()), p.row_version, p.accepted_at, p.online_at,
         prive.dialogue_de(p.id)
  from prive.page_proposals p
  where p.institution_id = (select c.institution_id from public.campuses c where c.id = p_campus)
    and ((p.campus_id = p_campus and p.rubric <> 'mot') or (p.rubric = 'mot' and v_commun))
  order by p.submitted_at desc, p.id
  limit 50;
end;
$$;

-- Même définition que `20261202100000`, le mandat selon la rubrique.
create or replace function public.withdraw_page_proposal(p_id uuid, p_row_version integer)
returns public.statut_proposition
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_compte uuid := public.current_user_id();
  v_q record;
  v_p prive.page_proposals;
begin
  if v_compte is null then
    raise exception 'Connectez-vous d''abord.' using errcode = '42501';
  end if;
  select x.campus_id, x.institution_id, x.rubric into v_q from prive.page_proposals x where x.id = p_id and x.author_id = v_compte;
  if v_q.campus_id is null then
    raise exception 'Proposition introuvable.' using errcode = 'PT404';
  end if;
  if v_q.rubric = 'mot' then
    perform prive.mandat_pour_le_mot(v_q.institution_id, null);
  else
    perform prive.mandat_pour_proposer(v_q.campus_id);
  end if;
  select * into v_p from prive.page_proposals x where x.id = p_id for update;
  if v_p.status = 'retiree' then
    return v_p.status;
  end if;
  if v_p.status not in ('envoyee', 'precision_demandee') then
    raise exception 'NTanova a déjà traité cette proposition : elle ne se retire plus.' using errcode = 'PT409';
  end if;
  if p_row_version is distinct from v_p.row_version then
    raise exception 'La proposition a changé depuis votre lecture : relisez-la.' using errcode = 'PT409';
  end if;
  update prive.page_proposals x set status = 'retiree', status_reason = null where x.id = p_id;
  return 'retiree';
end;
$$;

-- Même définition que `20261202200000`, le mandat selon la rubrique : le mot demande une portée établissement.
create or replace function public.answer_page_proposal(p_id uuid, p_row_version integer, p_reply_id uuid, p_message text)
returns table (status public.statut_proposition, row_version integer, replayed boolean)
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_compte uuid := public.current_user_id();
  v_texte text := btrim(coalesce(p_message, ''));
  v_q record;
  v_p prive.page_proposals;
  v_m prive.page_proposal_messages;
  v_mandat record;
begin
  if v_compte is null then
    raise exception 'Connectez-vous d''abord.' using errcode = '42501';
  end if;
  if p_id is null or p_reply_id is null or char_length(v_texte) < 3 or char_length(v_texte) > 1000 then
    raise exception 'Écrivez votre réponse (3 à 1 000 caractères).' using errcode = '22023';
  end if;
  select x.campus_id, x.institution_id, x.rubric into v_q from prive.page_proposals x where x.id = p_id;
  if v_q.campus_id is null then
    raise exception 'Proposition introuvable.' using errcode = 'PT404';
  end if;
  -- Le site (ou l'établissement, pour le mot), puis le mandat, puis la proposition.
  if v_q.rubric = 'mot' then
    select * into v_mandat from prive.mandat_pour_le_mot(v_q.institution_id, null);
  else
    select * into v_mandat from prive.mandat_pour_proposer(v_q.campus_id);
  end if;
  select * into v_p from prive.page_proposals x where x.id = p_id for update;
  if v_p.institution_id is distinct from v_mandat.institution_id then
    raise exception 'Votre accès ne permet pas de répondre pour ce site.' using errcode = '42501';
  end if;
  select * into v_m from prive.page_proposal_messages m where m.id = p_reply_id;
  if found then
    if v_m.proposal_id = p_id and v_m.author_id = v_compte and v_m.body = v_texte then
      return query select v_p.status, v_p.row_version, true;
      return;
    end if;
    raise exception 'Cette réponse existe déjà avec un autre contenu.' using errcode = 'PT409';
  end if;
  if v_p.status <> 'precision_demandee' then
    raise exception 'NTanova n''attend plus de réponse sur cette proposition : relisez-la.' using errcode = 'PT409';
  end if;
  if p_row_version is distinct from v_p.row_version then
    raise exception 'La proposition a changé depuis votre lecture : relisez-la.' using errcode = 'PT409';
  end if;
  insert into prive.page_proposal_messages (id, proposal_id, author_kind, author_id, kind, body)
  values (p_reply_id, p_id, 'ecole', v_compte, 'reponse', v_texte);
  update prive.page_proposals x set status = 'envoyee', status_reason = null where x.id = p_id
  returning x.* into v_p;
  return query select v_p.status, v_p.row_version, false;
end;
$$;

-- 8. L'administration : décider, constater, lire la file ---------------------------------------------------------------------

-- Même définition que `20261206100000`, avec l'acceptation du mot : les sites de l'établissement puis l'établissement
-- sont verrouillés (comme `set_campus_statement`), avant la proposition ; il doit exister et avoir un site actif.
create or replace function public.decide_page_proposal(p_id uuid, p_row_version integer, p_decision text, p_message text)
returns table (status public.statut_proposition, row_version integer, applied_revision uuid, replayed boolean)
language plpgsql volatile security definer set search_path = '' as $$
declare
  v_admin uuid;
  v_texte text := nullif(btrim(coalesce(p_message, '')), '');
  v_vise public.statut_proposition;
  v_q record;
  c public.campuses;
  v_p prive.page_proposals;
  v_actuels jsonb;
  v_revision uuid;
  v_jour date;
  v_etablissement_la boolean;
  v_site_accord uuid;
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

  select x.campus_id, x.institution_id, x.rubric into v_q from prive.page_proposals x where x.id = p_id;
  if v_q.campus_id is null then
    raise exception 'Proposition introuvable.' using errcode = 'PT404';
  end if;
  -- Le site d'abord, comme un rattachement ; pour le mot, les sites de l'établissement puis l'établissement
  -- (`prive.verrouiller_le_mot`, comme une saisie de l'administration) ; puis la proposition.
  if v_q.rubric = 'mot' then
    v_etablissement_la := prive.verrouiller_le_mot(v_q.institution_id);
  end if;
  select x.* into c from public.campuses x where x.id = v_q.campus_id for update;
  if v_q.rubric = 'mot' then
    v_etablissement_la := v_etablissement_la and exists (
      select 1 from public.campuses k
      where k.institution_id = v_q.institution_id and k.trashed_at is null and k.publication <> 'retiree');
  end if;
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

  if v_vise <> 'refusee' and v_p.rubric = 'mot' and not v_etablissement_la then
    raise exception 'L''établissement de cette proposition n''existe plus, ou n''a plus de site actif.' using errcode = 'PT409';
  end if;
  if v_vise <> 'refusee' and v_p.rubric <> 'mot'
     and (c.id is null or c.trashed_at is not null or c.institution_id is distinct from v_p.institution_id) then
    raise exception 'Le site n''appartient plus à l''établissement de cette proposition.'
      using errcode = 'PT409';
  end if;

  if v_vise = 'acceptee' then
    v_jour := (v_p.submitted_at at time zone 'Africa/Brazzaville')::date;
    if v_p.rubric = 'mot' then
      v_actuels := prive.mot_de_l_etablissement(v_p.institution_id);
      if (v_actuels ->> 'body') is not distinct from (v_p.proposed ->> 'body') then
        -- Déjà là (une acceptation d'avant une restauration, une saisie de NTanova identique) : rien à réécrire.
        v_revision := prive.revision_mot_de(v_p.institution_id);
        if v_revision is null then
          raise exception 'Le mot de cet établissement n''a pas de révision : demande une précision ou refuse.' using errcode = 'PT409';
        end if;
      elsif v_actuels = v_p.base then
        -- L'accord porte le site d'envoi s'il est encore de l'établissement, sinon un de ses sites actifs.
        select k.id into v_site_accord from public.campuses k
        where k.institution_id = v_p.institution_id and k.trashed_at is null and k.publication <> 'retiree'
        order by k.id = v_p.campus_id desc, k.id limit 1;
        perform prive.appliquer_mot(
          v_p.institution_id, v_site_accord, v_p.proposed ->> 'body', v_jour, v_admin, v_p.id,
          (select m.role from public.school_memberships m where m.id = v_p.membership_id),
          (select i.verified_function from prive.school_invitations i where i.membership_id = v_p.membership_id
           order by i.accepted_at desc nulls last limit 1));
        v_revision := prive.revision_mot_de(v_p.institution_id);
        update prive.revisions_mot r set proposal_id = v_p.id where r.revision = v_revision;
      else
        raise exception 'Le mot de la direction a changé depuis l''envoi : demande une précision ou refuse.'
          using errcode = 'PT409';
      end if;
    elsif v_p.rubric = 'equipements' then
      v_actuels := prive.base_de_rubrique(c, v_p.rubric);
      if v_actuels -> 'facts' = prive.equipements_apres(v_p.base -> 'facts', v_p.proposed, v_jour) then
        v_revision := prive.revision_equipements_du_site(v_q.campus_id);
      elsif v_actuels = v_p.base then
        perform prive.appliquer_equipements(v_q.campus_id, v_p.proposed, v_jour, v_admin, v_p.id);
        v_revision := prive.revision_equipements_du_site(v_q.campus_id);
        update prive.revisions_equipements r set proposal_id = v_p.id where r.revision = v_revision;
      else
        raise exception 'Les équipements de la fiche ont changé depuis l''envoi : demande une précision ou refuse.'
          using errcode = 'PT409';
      end if;
    else
      v_actuels := prive.base_de_rubrique(c, v_p.rubric);
      if v_actuels -> 'shifts' = v_p.proposed -> 'shifts' then
        v_revision := c.shifts_revision;
      elsif v_actuels -> 'shifts' = v_p.base -> 'shifts' then
        perform prive.appliquer_horaires(
          v_q.campus_id, (select array_agg(x::public.study_shift) from jsonb_array_elements_text(v_p.proposed -> 'shifts') x),
          'ecole', v_jour, v_admin, v_p.id);
        select x.shifts_revision into v_revision from public.campuses x where x.id = v_q.campus_id;
        update prive.revisions_horaires r set proposal_id = v_p.id where r.revision = v_revision;
      else
        raise exception 'Les horaires de la fiche ont changé depuis l''envoi : demande une précision ou refuse.'
          using errcode = 'PT409';
      end if;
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

-- Même définition que `20261206100000`, avec le mot : il se constate sur une page CONFIRMÉE de l'établissement (sinon
-- `PT409` : il n'y paraît pas), pour les propositions acceptées de l'établissement ; une révision plus récente qui sert
-- encore exactement le texte accepté (et sa date) la met en ligne, comme pour les équipements.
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
  v_mot_vu prive.revisions_mot;
  v_resultat jsonb := '[]'::jsonb;
  v_p prive.page_proposals;
  v_vise public.statut_proposition;
begin
  perform public.exiger_admin_session();
  v_admin := public.current_user_id();
  if p_rubric is null or p_rubric not in ('horaires', 'equipements', 'mot') then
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
  if p_rubric = 'mot' and c.verification_state is distinct from 'verifiee' then
    raise exception 'Le mot de la direction ne paraît que sur une page confirmée : constate-le sur une page confirmée de l''établissement.'
      using errcode = 'PT409';
  end if;
  if p_url is distinct from v_attendue then
    raise exception 'Le constat se lit à l''adresse publique de la fiche (%).', v_attendue using errcode = '22023';
  end if;

  if p_rubric = 'horaires' then
    select r.ordre into v_ordre_vu from prive.revisions_horaires r
    where r.campus_id = c.id and r.revision = p_revision_seen;
    v_revision_site := c.shifts_revision;
  elsif p_rubric = 'equipements' then
    select r.ordre, r.facts into v_ordre_vu, v_facts_vus from prive.revisions_equipements r
    where r.campus_id = c.id and r.revision = p_revision_seen;
    v_revision_site := prive.revision_equipements_du_site(c.id);
  else
    select r.* into v_mot_vu from prive.revisions_mot r
    where r.institution_id = c.institution_id and r.revision = p_revision_seen;
    v_ordre_vu := v_mot_vu.ordre;
    v_revision_site := prive.revision_mot_de(c.institution_id);
  end if;

  for v_p in
    select * from prive.page_proposals x
    where x.rubric = p_rubric and x.status = 'acceptee'
      and case when p_rubric = 'mot' then x.institution_id = c.institution_id else x.campus_id = p_campus end
    order by x.accepted_at, x.id
    for update
  loop
    v_ordre_accepte := case p_rubric
      when 'horaires' then (select r.ordre from prive.revisions_horaires r where r.revision = v_p.applied_revision)
      when 'equipements' then (select r.ordre from prive.revisions_equipements r where r.revision = v_p.applied_revision)
      else (select r.ordre from prive.revisions_mot r where r.revision = v_p.applied_revision)
    end;
    v_vise := case
      when v_ordre_vu is not null and p_revision_seen = v_p.applied_revision then 'en_ligne'
      when p_rubric = 'equipements' and v_ordre_vu > v_ordre_accepte and prive.lignes_servies(v_facts_vus, v_p) then 'en_ligne'
      when p_rubric = 'mot' and v_ordre_vu > v_ordre_accepte
           and v_mot_vu.body is not distinct from (v_p.proposed ->> 'body')
           and (v_mot_vu.body is null or v_mot_vu.stated_on = (v_p.submitted_at at time zone 'Africa/Brazzaville')::date)
        then 'en_ligne'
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

-- Les sites actifs d'un établissement et s'ils montrent le mot (publiés et confirmés) : où un mot accepté paraîtra.
create function prive.pages_du_mot(p_institution uuid) returns jsonb
language sql stable set search_path = '' as $$
  select coalesce(jsonb_agg(jsonb_build_object(
           'campus_id', k.id, 'campus_name', coalesce(nullif(btrim(k.label), ''), k.slug::text),
           'public_path', case when k.publication = 'publiee' then '/ecoles/' || k.slug::text || '-' || k.public_number::text || '/' end,
           'published', k.publication = 'publiee', 'confirmed', k.verification_state = 'verifiee',
           'shows_statement', k.publication = 'publiee' and k.verification_state = 'verifiee')
         order by coalesce(nullif(btrim(k.label), ''), k.slug::text), k.id), '[]'::jsonb)
  from public.campuses k
  where k.institution_id = p_institution and k.trashed_at is null and k.publication <> 'retiree';
$$;

-- La file de l'administration (même définition que `20261206100000`), avec, pour le mot, le mot du catalogue à cet instant
-- et les pages de l'établissement (`current_statement`, `statement_pages`) en dernières colonnes. Pour le mot,
-- `current_revision` est celle de l'établissement et `campus_moved` dit que l'établissement n'a plus de site actif.
drop function public.admin_page_proposals(text);
create function public.admin_page_proposals(p_view text)
returns table (proposal_id uuid, status public.statut_proposition, rubric public.rubrique_vitrine, institution_id uuid,
               institution_name text, campus_id uuid, campus_name text, campus_moved boolean, campus_published boolean,
               public_path text, author_name text, base jsonb, proposed jsonb, current_shifts text[],
               current_revision uuid, applied_revision uuid, submitted_at timestamptz, status_changed_at timestamptz,
               status_reason text, accepted_at timestamptz, due_at timestamptz, online_at timestamptz, online_url text,
               row_version integer, messages jsonb, online_built_at timestamptz, current_facts jsonb,
               current_statement jsonb, statement_pages jsonb)
language plpgsql stable security definer set search_path = '' as $$
begin
  perform public.exiger_admin_session();
  if p_view is null or p_view not in ('a_traiter', 'attente_ecole', 'a_publier', 'closes') then
    raise exception 'Dire la file : a_traiter, attente_ecole, a_publier ou closes.' using errcode = '22023';
  end if;
  return query
  select p.id, p.status, p.rubric, p.institution_id, p.institution_name, p.campus_id,
         coalesce(nullif(btrim(c.label), ''), c.slug::text, p.campus_name),
         case when p.rubric = 'mot'
              then not exists (select 1 from public.campuses k where k.institution_id = p.institution_id
                               and k.trashed_at is null and k.publication <> 'retiree')
              else c.id is null or c.institution_id is distinct from p.institution_id or c.trashed_at is not null end,
         coalesce(c.publication = 'publiee', false),
         case when c.id is not null then '/ecoles/' || c.slug::text || '-' || c.public_number::text || '/' end,
         nullif(pr.display_name, ''), p.base, p.proposed,
         coalesce((select array_agg(s order by s) from unnest(c.shifts::text[]) s), '{}'::text[]),
         case p.rubric when 'equipements' then prive.revision_equipements_du_site(c.id)
                       when 'mot' then prive.revision_mot_de(p.institution_id)
                       else c.shifts_revision end,
         p.applied_revision, p.submitted_at, p.status_changed_at, p.status_reason, p.accepted_at,
         prive.echeance_mise_en_ligne(p.accepted_at), p.online_at, p.online_url, p.row_version, prive.dialogue_de(p.id),
         p.online_built_at,
         case when p.rubric = 'equipements' and c.id is not null then prive.equipements_du_site(c.id, false) end,
         case when p.rubric = 'mot' then prive.mot_de_l_etablissement(p.institution_id) end,
         case when p.rubric = 'mot' then prive.pages_du_mot(p.institution_id) end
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

-- 9. Les droits d'exécution --------------------------------------------------------------------------------------------------

revoke all on function
  prive.mot_de_l_etablissement(uuid), prive.revision_mot_de(uuid), prive.tirer_revision_mot(uuid), prive.mot_modifie(),
  prive.appliquer_mot(uuid, uuid, text, date, uuid, uuid, public.role_ecole, text), prive.rendre_mot_d_avant(),
  prive.fermer_perimetre(uuid, uuid, text, jsonb), prive.base_de_rubrique(public.campuses, text),
  prive.normaliser_proposition(text, jsonb), prive.controler_changement(text, jsonb, jsonb),
  prive.mandat_pour_le_mot(uuid, uuid), prive.pages_du_mot(uuid), prive.verrouiller_le_mot(uuid),
  public.set_campus_statement(uuid, text, date, public.fonction_direction, text),
  public.my_institution_statement(uuid), public.submit_page_proposal(uuid, uuid, text, jsonb, jsonb),
  public.my_page_proposals(uuid), public.withdraw_page_proposal(uuid, integer),
  public.answer_page_proposal(uuid, integer, uuid, text), public.decide_page_proposal(uuid, integer, text, text),
  public.record_public_revision(uuid, text, text, uuid, timestamptz), public.admin_page_proposals(text)
from public, anon, authenticated, service_role;
grant execute on function
  public.set_campus_statement(uuid, text, date, public.fonction_direction, text),
  public.my_institution_statement(uuid), public.submit_page_proposal(uuid, uuid, text, jsonb, jsonb),
  public.my_page_proposals(uuid), public.withdraw_page_proposal(uuid, integer),
  public.answer_page_proposal(uuid, integer, uuid, text), public.decide_page_proposal(uuid, integer, text, text),
  public.record_public_revision(uuid, text, text, uuid, timestamptz), public.admin_page_proposals(text)
to authenticated;

comment on function public.my_institution_statement(uuid) is
  'Le mot de la direction de l''établissement d''un site, sa provenance et sa version de départ, le droit de le proposer (`proposer_commun`) et les pages où il paraît.';
comment on function public.admin_page_proposals(text) is
  'Administration : la file de relecture des corrections de page (horaires, équipements, mot de la direction), avec la fiche du catalogue à cet instant.';
