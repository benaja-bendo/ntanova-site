-- Une question de NTanova qui attend la réponse de l'école, pour le parcours privé et la recette à la main seulement
-- (`postgres-laravel.sh essai-parcours`, copie jetable effacée ensuite). Ni les preuves SQL, ni les courses, ni les tests
-- HTTP ne la voient : ils partent du jeu fictif seul. Rien de réel, rien d'envoyé.
--
-- Le circuit existant, sans raccourci : Théo (mandat du site Centre des Manguiers) envoie une proposition d'horaires par
-- le rôle web ; Ada, administratrice au second facteur, pose la question par `decide_page_proposal`. Paul, au mandat
-- d'établissement, pourra y répondre au nom de l'école sans pouvoir la retirer.
set role ntanova_proprietaire;
do $$
declare
 ada uuid:='c7000000-0000-4000-8000-0000000000a1'; theo uuid:='c7000000-0000-4000-8000-0000000000a5';
 centre uuid:='b7000000-0000-4000-8000-000000000021'; p uuid:=gen_random_uuid();
 st text:=gen_random_uuid()::text; adm text:=gen_random_uuid()::text;
begin
 insert into identite.sessions(empreinte,compte) values(st,theo);
 insert into identite.sessions(empreinte,compte,facteur)
  values(adm,ada,(select f.id from identite.facteurs f where f.compte=ada order by f.nom limit 1));
 set local role ntanova_comptes;
 if identite.proposer_horaires(st,p,centre,identite.horaires_du_site(st,centre)->'base',array['matin','soir'])->>'etat'
    <>'envoyee' then
  raise exception 'Proposition de Théo refusée';
 end if;
 reset role;
 perform set_config('ntanova.session',adm,true);
 perform public.decide_page_proposal(p,1,'preciser',
  'Les cours du soir finissent-ils après 20 h ? Précisez pour les classes <terminale> & BTS.');
 perform set_config('ntanova.session','',true);
 delete from identite.sessions where empreinte in (st,adm);
end $$;
reset role;
