-- Après une restauration, rien ne revient de soi-même (lot 0, ticket 248). Exécuté par `outils/restaurer-la-base.sh`,
-- dans la transaction de la restauration, par le propriétaire de la base. Attend le nom de l'archive, son empreinte,
-- l'heure de son instantané et le nombre de photos à replacer.
--
-- Une sauvegarde dit qui AVAIT un droit à son heure, jamais qui l'a encore, et ce qui ÉTAIT public, pas ce qui l'est encore :
--   * chaque administrateur et chaque relais actif de la copie est fermé et devient un CANDIDAT de CETTE restauration
--     (`reprise.droits_en_attente`) ; un relais déjà suspendu ou en attente le reste ; il ne se rouvre qu'avec une preuve
--     positive et postérieure à l'instantané (`rouvrir-un-acces.sql`). Une autre archive se restaure dans un projet neuf ;
--   * chaque mandat d'école de la copie est retiré (un retrait ne se défait pas) ; l'actif devient candidat, et se rouvre
--     sur preuve en un mandat NEUF ; le suspendu ne l'est pas. Les invitations en attente sont annulées : un lien remis
--     avant la perte ne vaut plus ;
--   * toutes les fiches publiées repassent « prêtes » : chacune se republie après comparaison avec ce qui a été retiré
--     depuis la sauvegarde (`supabase/schema.md`, « Restaurer sans faire réapparaître une information retirée ») ;
--   * les formulaires sont fermés (secret d'envoi effacé, messages purgés) jusqu'à la remise en service
--     (`remettre-en-service.sql`) ;
--   * toutes les sessions sont fermées.
-- Le schéma `reprise` n'est donné à aucun rôle de l'API. Son journal reste sur cette cible.

create schema reprise;
revoke all on schema reprise from public, anon, authenticated, service_role;

create table reprise.restaurations (
  id uuid primary key default gen_random_uuid(),
  archive text not null,
  empreinte text not null check (empreinte ~ '^[0-9a-f]{64}$'),
  instantane_le timestamptz not null,
  restauree_le timestamptz not null default now(),
  fiches_sorties integer not null default 0,
  photos_pretes boolean not null,
  statut text not null default 'en_cours' check (statut in ('en_cours', 'en_service')),
  remise_en_service_le timestamptz
);
create unique index une_restauration_en_cours on reprise.restaurations ((true)) where statut = 'en_cours';
create table reprise.droits_en_attente (
  restauration_id uuid not null references reprise.restaurations (id),
  account_id uuid not null,
  right_kind text not null check (right_kind in ('admin', 'relais_actif', 'mandat')),
  membership_id uuid,
  check ((right_kind = 'mandat') = (membership_id is not null))
);
create unique index droits_en_attente_un_seul on reprise.droits_en_attente (restauration_id, account_id, right_kind, membership_id)
  nulls not distinct;
-- Le journal : sans clé vers les restaurations, il survit à tout et ne s'efface qu'à la main.
create table reprise.journal (
  id bigint generated always as identity primary key,
  restauration_id uuid not null,
  account_id uuid,
  right_kind text,
  membership_id uuid,
  action text not null check (action in ('ferme', 'rouvert', 'non_rouvert', 'remise_en_service')),
  source text,
  preuve_le timestamptz,
  at timestamptz not null default now()
);
revoke all on all tables in schema reprise from public, anon, authenticated, service_role;
revoke all on all sequences in schema reprise from public, anon, authenticated, service_role;

with r as (
  insert into reprise.restaurations (archive, empreinte, instantane_le, photos_pretes)
  values (
    current_setting('reprise.archive'), current_setting('reprise.empreinte'),
    current_setting('reprise.instantane')::timestamptz, current_setting('reprise.photos_attendues')::integer = 0
  )
  returning id
)
select set_config('reprise.restauration', (select id::text from r), false);

-- Les droits : fermés, et candidats de cette restauration seulement.
with fermes as (
  delete from prive.admins returning id
), notes as (
  insert into reprise.droits_en_attente (restauration_id, account_id, right_kind)
  select current_setting('reprise.restauration')::uuid, id, 'admin' from fermes
  returning account_id
)
insert into reprise.journal (restauration_id, account_id, right_kind, action, source)
select current_setting('reprise.restauration')::uuid, account_id, 'admin', 'ferme', current_setting('reprise.archive') from notes;

with fermes as (
  update public.relais set statut = 'suspendu' where statut = 'actif' returning id
), notes as (
  insert into reprise.droits_en_attente (restauration_id, account_id, right_kind)
  select current_setting('reprise.restauration')::uuid, id, 'relais_actif' from fermes
  returning account_id
)
insert into reprise.journal (restauration_id, account_id, right_kind, action, source)
select current_setting('reprise.restauration')::uuid, account_id, 'relais_actif', 'ferme', current_setting('reprise.archive') from notes;

-- Les mandats d'école (lot 1 SaaS) : une copie d'avant leurs tables n'a rien à fermer.
do $$
begin
  if to_regclass('public.school_memberships') is null then
    return;
  end if;
  with notes as (
    insert into reprise.droits_en_attente (restauration_id, account_id, right_kind, membership_id)
    select current_setting('reprise.restauration')::uuid, m.account_id, 'mandat', m.id
    from public.school_memberships m where m.status = 'actif'
    returning account_id, membership_id
  )
  insert into reprise.journal (restauration_id, account_id, right_kind, membership_id, action, source)
  select current_setting('reprise.restauration')::uuid, account_id, 'mandat', membership_id, 'ferme', current_setting('reprise.archive')
  from notes;
  perform prive.motif_mandat('restauration', jsonb_build_object('archive', current_setting('reprise.archive')));
  update public.school_memberships set status = 'retire' where status <> 'retire';
  update prive.school_invitations set status = 'annulee', closed_at = now(), close_reason = 'restauration'
  where status = 'en_attente';
  perform prive.motif_mandat(null, null);
end;
$$;

-- Une restauration ne rend pas caduques des décisions prises après la sauvegarde. Toute proposition dont la
-- publication reste à faire repasse par NTanova, comme lors d'un changement de périmètre.
do $$
begin
  if to_regclass('prive.page_proposals') is not null then
    update prive.page_proposals set status = 'a_reverifier', status_reason = 'restauration'
    where status in ('envoyee', 'precision_demandee', 'acceptee');
  end if;
end;
$$;

-- Le public : plus aucune fiche publiée tant qu'elle n'a pas été comparée.
with sorties as (
  update public.campuses set publication = 'prete' where publication = 'publiee' returning id
)
update reprise.restaurations set fiches_sorties = (select count(*) from sorties)
where id = current_setting('reprise.restauration')::uuid;

-- Les formulaires : fermés, et les laissez-passer d'avant la perte cessent de valoir.
select prive.purge_public_requests();
delete from prive.public_request_secrets;

-- Le relevé de la publication ciblée (ticket 311) : fermé aussi, son jeton se règle de nouveau à la main.
do $$
begin
  if to_regclass('prive.publication_releve') is not null then
    delete from prive.publication_releve;
  end if;
end
$$;

-- Les sessions : aucune ne survit.
delete from auth.refresh_tokens;
delete from auth.sessions;
