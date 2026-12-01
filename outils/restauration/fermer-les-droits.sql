-- Après une restauration, aucun droit ne revient de lui-même (lot 0, ticket 248).
--
-- Une sauvegarde dit qui AVAIT un droit à son heure, jamais qui l'a encore : un accès retiré après la sauvegarde y figure
-- toujours. On ferme donc chaque droit privilégié de la copie, on le met de côté, et on ne le rouvre qu'un par un, après
-- rapprochement avec une source indépendante de la sauvegarde (ou une nouvelle validation) et vérification de l'identité :
-- `outils/restauration/rouvrir-un-acces.sql`.
--
--   * administration : chaque ligne de `prive.admins` part dans `reprise.droits_en_attente` ;
--   * relais actifs : passent « suspendu » (lot et historique gardés), notés de même. Un relais déjà suspendu ou en attente
--     dans la copie le reste : il n'a rien à rouvrir. Les fiches de son téléphone attendent, la file ne perd rien ;
--   * sessions : toutes fermées (les jetons de rafraîchissement ne servent plus). Un jeton d'accès déjà délivré reste
--     valable jusqu'à son expiration (`jwt_expiry`) si les clés de signature n'ont pas changé : sans droit rouvert, il ne
--     donne que ce qu'a un compte sans rôle.
--
-- Exécuté par le propriétaire de la base (`postgres`), dans la transaction de `outils/restaurer-la-base.sh`. Le schéma
-- `reprise` n'est donné à aucun rôle de l'API : ni lisible ni appelable depuis le site. Rejouer ce fichier ne rouvre rien.

create schema if not exists reprise;
revoke all on schema reprise from public, anon, authenticated, service_role;

create table if not exists reprise.droits_en_attente (
  account_id uuid not null,
  right_kind text not null check (right_kind in ('admin', 'relais_actif')),
  archive text not null,
  held_at timestamptz not null default now(),
  primary key (account_id, right_kind)
);
create table if not exists reprise.journal (
  id bigint generated always as identity primary key,
  account_id uuid not null,
  right_kind text not null,
  action text not null check (action in ('ferme', 'rouvert')),
  source text,
  at timestamptz not null default now()
);
revoke all on all tables in schema reprise from public, anon, authenticated, service_role;
revoke all on all sequences in schema reprise from public, anon, authenticated, service_role;

with fermes as (
  delete from prive.admins returning id
), notes as (
  insert into reprise.droits_en_attente (account_id, right_kind, archive)
  select id, 'admin', current_setting('reprise.archive') from fermes
  on conflict do nothing
  returning account_id
)
insert into reprise.journal (account_id, right_kind, action, source)
select account_id, 'admin', 'ferme', current_setting('reprise.archive') from notes;

with fermes as (
  update public.relais set statut = 'suspendu' where statut = 'actif' returning id
), notes as (
  insert into reprise.droits_en_attente (account_id, right_kind, archive)
  select id, 'relais_actif', current_setting('reprise.archive') from fermes
  on conflict do nothing
  returning account_id
)
insert into reprise.journal (account_id, right_kind, action, source)
select account_id, 'relais_actif', 'ferme', current_setting('reprise.archive') from notes;

-- Les sessions : aucune ne survit à une restauration.
delete from auth.refresh_tokens;
delete from auth.sessions;
