-- Après une restauration, rien ne revient de soi-même (lot 0, ticket 248). Exécuté par `outils/restaurer-la-base.sh`,
-- dans la transaction de la restauration, par le propriétaire de la base. Attend trois réglages de la session :
-- `reprise.archive` (nom du fichier), `reprise.empreinte` (son SHA-256) et `reprise.instantane` (l'heure de l'instantané).
--
-- Une sauvegarde dit qui AVAIT un droit à son heure, jamais qui l'a encore, et ce qui ÉTAIT public, pas ce qui l'est encore :
--   * chaque administrateur et chaque relais actif de la copie est fermé et devient un CANDIDAT de CETTE restauration
--     (`reprise.droits_en_attente`) ; un relais déjà suspendu ou en attente le reste ; il ne se rouvre qu'avec une preuve
--     positive et postérieure à l'instantané (`rouvrir-un-acces.sql`). Une restauration suivante écarte les candidats de la
--     précédente : un droit absent de la nouvelle archive ne peut plus être rouvert ;
--   * toutes les fiches publiées repassent « prêtes » : chacune se republie après comparaison avec ce qui a été retiré
--     depuis la sauvegarde (`supabase/schema.md`, « Restaurer sans faire réapparaître une information retirée ») ;
--   * les formulaires sont fermés (secret d'envoi effacé, messages purgés) jusqu'à la remise en service
--     (`remettre-en-service.sql`) ;
--   * toutes les sessions sont fermées.
-- Le schéma `reprise` n'est donné à aucun rôle de l'API. Son journal (`reprise.journal`) n'est jamais effacé par une
-- restauration suivante.

create schema if not exists reprise;
revoke all on schema reprise from public, anon, authenticated, service_role;

create table if not exists reprise.restaurations (
  id uuid primary key default gen_random_uuid(),
  archive text not null,
  empreinte text not null check (empreinte ~ '^[0-9a-f]{64}$'),
  instantane_le timestamptz not null,
  restauree_le timestamptz not null default now(),
  fiches_sorties integer not null default 0,
  statut text not null default 'en_cours' check (statut in ('en_cours', 'remplacee', 'en_service')),
  remise_en_service_le timestamptz
);
create unique index if not exists une_restauration_en_cours on reprise.restaurations ((true)) where statut = 'en_cours';
create table if not exists reprise.droits_en_attente (
  restauration_id uuid not null references reprise.restaurations (id),
  account_id uuid not null,
  right_kind text not null check (right_kind in ('admin', 'relais_actif')),
  primary key (restauration_id, account_id, right_kind)
);
-- Le journal : sans clé vers les restaurations, il survit à tout et ne s'efface qu'à la main.
create table if not exists reprise.journal (
  id bigint generated always as identity primary key,
  restauration_id uuid not null,
  account_id uuid,
  right_kind text,
  action text not null check (action in ('ferme', 'rouvert', 'ecarte', 'non_rouvert', 'remise_en_service')),
  source text,
  preuve_le timestamptz,
  at timestamptz not null default now()
);
revoke all on all tables in schema reprise from public, anon, authenticated, service_role;
revoke all on all sequences in schema reprise from public, anon, authenticated, service_role;

-- La restauration précédente, si elle n'a pas été remise en service, est remplacée : ses candidats sont écartés.
with ecartes as (
  delete from reprise.droits_en_attente d using reprise.restaurations r
  where r.id = d.restauration_id and r.statut = 'en_cours'
  returning d.restauration_id, d.account_id, d.right_kind
)
insert into reprise.journal (restauration_id, account_id, right_kind, action, source)
select restauration_id, account_id, right_kind, 'ecarte', 'remplacée par ' || current_setting('reprise.archive') from ecartes;
update reprise.restaurations set statut = 'remplacee' where statut = 'en_cours';

with r as (
  insert into reprise.restaurations (archive, empreinte, instantane_le)
  values (current_setting('reprise.archive'), current_setting('reprise.empreinte'), current_setting('reprise.instantane')::timestamptz)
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

-- Le public : plus aucune fiche publiée tant qu'elle n'a pas été comparée.
with sorties as (
  update public.campuses set publication = 'prete' where publication = 'publiee' returning id
)
update reprise.restaurations set fiches_sorties = (select count(*) from sorties)
where id = current_setting('reprise.restauration')::uuid;

-- Les formulaires : fermés, et les laissez-passer d'avant la perte cessent de valoir.
select prive.purge_public_requests();
delete from prive.public_request_secrets;

-- Les sessions : aucune ne survit.
delete from auth.refresh_tokens;
delete from auth.sessions;
