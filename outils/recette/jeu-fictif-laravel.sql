-- Données fictives de la copie autonome, séparées des fonctions réutilisables (invitations-laravel.sql,
-- horaires-laravel.sql). Chargées en dernier, à chaque restauration ; rien de réel, rien d'envoyé.
set role ntanova_proprietaire;

-- Deux invitations fictives en attente pour Nina, créées par le circuit existant : Ada, administratrice au second
-- facteur, appelle `invite_school_member`. Rien n'est envoyé : le courrier reste dans sa file.
do $$
declare ada uuid:='c7000000-0000-4000-8000-0000000000a1'; jeton text:=gen_random_uuid()::text;
begin
 insert into identite.sessions(empreinte,compte,facteur)
  values(jeton,ada,(select f.id from identite.facteurs f where f.compte=ada order by f.nom limit 1));
 perform set_config('ntanova.session',jeton,true);
 perform public.invite_school_member('a7000000-0000-4000-8000-000000000001','b7000000-0000-4000-8000-000000000011',
  'site','tient_la_page','nina@recette.invalid','appel',now()-interval '1 hour','Secrétaire',null,30,null,true);
 perform public.invite_school_member('a7000000-0000-4000-8000-000000000002',null,
  'etablissement','responsable','nina@recette.invalid','sur_place',now()-interval '1 hour','Directrice adjointe',null,30);
 delete from identite.sessions where empreinte=jeton;
 perform set_config('ntanova.session','',true);
end $$;
reset role;
