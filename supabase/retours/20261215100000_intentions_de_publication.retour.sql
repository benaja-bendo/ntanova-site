-- Retour à la main de 20261215100000_intentions_de_publication.sql. Aucune donnée d'école n'est touchée : ces intentions
-- ne disent que ce que la publication ciblée devait refaire. Couper d'abord FICHES_GENEREES.
begin;
drop trigger campuses_intention_de_publication on public.campuses;
drop trigger campuses_intention_de_retrait on public.campuses;
drop function public.read_publication_intentions(text);
drop function public.close_publication_intention(text, uuid, text, text);
drop function prive.relancer_publication(integer);
drop function prive.intention_de_publication();
drop function prive.noter_publication(integer, text, uuid);
drop function prive.regler_releve_publication(text);
drop function prive.exiger_releve_publication(text);
drop table prive.publication_releve;
drop table prive.publication_intentions;
commit;
