-- Marquer une base comme CIBLE DE RESTAURATION (lot 0, ticket 248), avant d'y restaurer quoi que ce soit.
--
--   psql "$URL_PROPRIETAIRE_DE_LA_CIBLE" -X -v ON_ERROR_STOP=1 -v jeton=<uuid tiré au hasard> -v nom=<nom de la cible> \
--     -f outils/restauration/preparer-la-cible.sql
--
-- `outils/restaurer-la-base.sh` n'écrit que dans une base qui porte ce marqueur, avec le jeton qu'on lui donne : ni la base
-- de développement, ni la base en ligne (essai et production) ne l'ont, et un jeton se tire à chaque préparation. Les piles
-- de recette le posent elles-mêmes (`outils/recette/pile-ephemere.sh`) ; pour un projet Supabase hébergé ISOLÉ, créé pour
-- la reprise, le fondateur le pose une fois, à la main. Le schéma `cible` n'est donné à aucun rôle de l'API.

\set ON_ERROR_STOP on
begin;
select pg_advisory_xact_lock(248, 1);
create schema cible;
revoke all on schema cible from public, anon, authenticated, service_role;
create table cible.identite (
  nom text not null,
  jeton uuid not null,
  preparee_le timestamptz not null default now()
);
revoke all on cible.identite from public, anon, authenticated, service_role;
insert into cible.identite (nom, jeton) values (:'nom', :'jeton');
commit;
