-- Répondre à la question de NTanova sur une proposition d'horaires (lot 19) : preuve SQL sur la copie restaurée, annulée
-- à la fin. Les gestes de l'école passent par le rôle web ; l'administration (Ada au second facteur) pose les questions,
-- refuse ou suspend un mandat par les fonctions existantes. Répondre est ouvert à toute personne au mandat actif pour
-- proposer sur le site ; retirer reste à l'auteur.
begin;
do $$
declare
 ada uuid:='c7000000-0000-4000-8000-0000000000a1'; rose uuid:='c7000000-0000-4000-8000-0000000000a3';
 nina uuid:='c7000000-0000-4000-8000-0000000000a6';
 s_palmiers uuid:='b7000000-0000-4000-8000-000000000011'; s_centre uuid:='b7000000-0000-4000-8000-000000000021';
 s_mpita uuid:='b7000000-0000-4000-8000-000000000022'; s_quartier uuid:='b7000000-0000-4000-8000-000000000031';
 adm text:=gen_random_uuid()::text; sn text:=gen_random_uuid()::text; sr text:=gen_random_uuid()::text;
 st text:=gen_random_uuid()::text; sp text:=gen_random_uuid()::text; sm text:=gen_random_uuid()::text;
 sa text:=gen_random_uuid()::text;
 e1 uuid:=gen_random_uuid(); e2 uuid:=gen_random_uuid(); e3 uuid:=gen_random_uuid();
 r1 uuid:=gen_random_uuid(); r2 uuid:=gen_random_uuid(); r3 uuid:=gen_random_uuid(); r4 uuid:=gen_random_uuid();
 autre_rubrique uuid:=gen_random_uuid(); urgente uuid:=gen_random_uuid();
 question text:='Recette : « le soir » commence à quelle heure ? <b>Précisez</b> & merci.';
 reponse text:='Dès 17 h 30, été comme hiver. <script>alert(1)</script> & « à bientôt »';
 longue text:=repeat('é',999)||'!';
 base jsonb; r jsonb; e jsonb; public_avant jsonb; campus_avant jsonb; journal int; m uuid;
 introuvable jsonb:='{"etat":"introuvable"}'; sans_mandat jsonb:='{"etat":"sans_mandat"}';
 saisie jsonb:='{"etat":"saisie"}'; session_ jsonb:='{"etat":"session"}';
begin
 -- Droits : une seule entrée de plus pour le rôle web ; ni la fonction historique, ni rien pour le lecteur.
 if not has_function_privilege('ntanova_comptes','identite.repondre_horaires(text,uuid,uuid,integer,uuid,text)','execute')
  or has_function_privilege('ntanova_laravel_lecture','identite.repondre_horaires(text,uuid,uuid,integer,uuid,text)','execute')
  or has_function_privilege('ntanova_comptes','public.answer_page_proposal(uuid,integer,uuid,text)','execute')
  or has_function_privilege('ntanova_laravel_lecture','public.answer_page_proposal(uuid,integer,uuid,text)','execute')
  or has_function_privilege('ntanova_comptes','prive.dialogue_de(uuid)','execute')
  or has_table_privilege('ntanova_comptes','prive.page_proposal_messages','select,insert,update,delete')
  or has_table_privilege('ntanova_laravel_lecture','prive.page_proposal_messages','select,insert,update,delete')
 then raise exception 'Droits de la réponse incorrects'; end if;

 insert into identite.sessions(empreinte,compte,facteur)
  values(adm,ada,(select f.id from identite.facteurs f where f.compte=ada order by f.nom limit 1));
 insert into identite.sessions(empreinte,compte) values(sn,nina),(sr,rose),(st,'c7000000-0000-4000-8000-0000000000a5'),
  (sp,'c7000000-0000-4000-8000-0000000000a4'),(sm,'c7000000-0000-4000-8000-0000000000a2'),(sa,ada);
 public_avant:=(select jsonb_object_agg(x.id,to_jsonb(x)) from public.public_campuses x
                where x.id in (s_palmiers,s_centre,s_quartier));
 campus_avant:=(select jsonb_object_agg(c.id,jsonb_build_array(c.shifts,c.shifts_source,c.shifts_declared_on,c.updated_at))
                from public.campuses c where c.id in (s_palmiers,s_centre,s_quartier));
 select id into strict m from prive.school_invitations where email='nina@recette.invalid' and campus_id=s_palmiers;

 -- Nina, au mandat accepté, envoie e1 ; NTanova pose une question (accents et balises compris).
 set local role ntanova_comptes;
 if identite.repondre_invitation(sn,m,true)<>'acceptee' then raise exception 'Invitation non acceptée'; end if;
 base:=identite.horaires_du_site(sn,s_palmiers)->'base';
 if identite.proposer_horaires(sn,e1,s_palmiers,base,array['matin','soir'])->>'etat'<>'envoyee' then
  raise exception 'Envoi refusé'; end if;
 reset role;
 perform set_config('ntanova.session',adm,true);
 perform public.decide_page_proposal(e1,1,'preciser',question);
 -- Une autre rubrique et une urgence de Nina sur ce site (écrites par la maintenance), elles aussi en attente d'une réponse
 -- après une question d'Ada : jamais visées par la réponse aux horaires.
 insert into prive.page_proposals(id,institution_id,institution_name,campus_id,campus_name,rubric,author_id,membership_id,
   base,proposed,is_urgent,urgent_reason,status)
  select x.id_,p.institution_id,p.institution_name,p.campus_id,p.campus_name,x.rubrique::public.rubrique_vitrine,p.author_id,
   p.membership_id,'{}'::jsonb,'{}'::jsonb,x.urgent,x.motif,'envoyee'
  from prive.page_proposals p,(values(autre_rubrique,'equipements',false,null::text),(urgente,'contact',true,'Recette : urgence'))
   as x(id_,rubrique,urgent,motif)
  where p.id=e1;
 perform public.decide_page_proposal(autre_rubrique,1,'preciser','Recette : question');
 perform public.decide_page_proposal(urgente,1,'preciser','Recette : question');
 journal:=(select count(*) from prive.journal_propositions);

 -- La lecture : l'auteur et le collègue lisent la même question, entière, sans identifiant de message ni de personne,
 -- et sans motif qui la répète.
 set local role ntanova_comptes;
 for e in select x from jsonb_array_elements(identite.horaires_du_site(sn,s_palmiers)->'propositions') x
            union all select x from jsonb_array_elements(identite.horaires_du_site(sr,s_palmiers)->'propositions') x loop
  if e->>'id'<>e1::text or e->>'statut'<>'precision_demandee' or e->>'version'<>'2' or e->'motif'<>'null'::jsonb
   or jsonb_array_length(e->'echanges')<>1
   or (e->'echanges'->0)-'le'-'heure'<>jsonb_build_object('auteur','ntanova','genre','precision','texte',question)
   or e->'echanges'->0->>'le'<>to_char(now() at time zone 'Africa/Brazzaville','YYYY-MM-DD')
   or e->'echanges'->0->>'heure'!~'^\d\d:\d\d$'
   or e::text ~ (ada::text||'|'||nina::text||'|'||rose::text)
  then raise exception 'Question mal lue : %',e; end if;
 end loop;

 -- Refus sans effet : tiers, autre établissement, autre site, autre rubrique, urgence, identifiant inconnu, versions
 -- périmées, session sans facteur ou inconnue, saisies vides, trop courtes ou trop longues.
 if identite.repondre_horaires(sm,s_palmiers,e1,2,r1,reponse)<>sans_mandat
  or identite.repondre_horaires(st,s_palmiers,e1,2,r1,reponse)<>sans_mandat
  or identite.repondre_horaires(sp,s_palmiers,e1,2,r1,reponse)<>sans_mandat
  or identite.repondre_horaires(sn,s_centre,e1,2,r1,reponse)<>sans_mandat
  or identite.repondre_horaires(sr,s_mpita,e1,2,r1,reponse)<>introuvable
  or identite.repondre_horaires(sn,s_palmiers,autre_rubrique,1,r1,reponse)<>introuvable
  or identite.repondre_horaires(sn,s_palmiers,urgente,1,r1,reponse)<>introuvable
  or identite.repondre_horaires(sr,s_palmiers,urgente,1,r1,reponse)<>introuvable
  or identite.repondre_horaires(sn,s_palmiers,gen_random_uuid(),2,r1,reponse)<>introuvable
  or identite.repondre_horaires(sn,s_palmiers,e1,1,r1,reponse)<>'{"etat":"a_relire"}'
  or identite.repondre_horaires(sn,s_palmiers,e1,3,r1,reponse)<>'{"etat":"a_relire"}'
  or identite.repondre_horaires(sa,s_palmiers,e1,2,r1,reponse)<>session_
  or identite.repondre_horaires('inconnue',s_palmiers,e1,2,r1,reponse)<>session_
  or identite.repondre_horaires(sn,s_palmiers,e1,2,r1,'')<>saisie
  or identite.repondre_horaires(sn,s_palmiers,e1,2,r1,'   ab   ')<>saisie
  or identite.repondre_horaires(sn,s_palmiers,e1,2,r1,longue||'x')<>saisie
  or identite.repondre_horaires(sn,s_palmiers,e1,2,r1,null)<>saisie
  or identite.repondre_horaires(sn,s_palmiers,e1,2,null,reponse)<>saisie
  or identite.repondre_horaires(sn,s_palmiers,e1,null,r1,reponse)<>saisie
  or identite.repondre_horaires(sn,null,e1,2,r1,reponse)<>saisie
 then raise exception 'Réponse permise ou mal refusée'; end if;
 reset role;
 if (select status::text||'/'||row_version from prive.page_proposals where id=e1)<>'precision_demandee/2'
  or (select count(*) from prive.page_proposal_messages where proposal_id in (e1,autre_rubrique,urgente))<>3
  or (select count(*) from prive.page_proposals where id in (autre_rubrique,urgente) and status='precision_demandee')<>2
  or (select count(*) from prive.journal_propositions)<>journal
 then raise exception 'Un refus a écrit'; end if;

 -- Rose, collègue au mandat actif sur le site, répond au nom de l'école : la même proposition repasse à « envoyee »,
 -- le message est gardé tel quel, un seul événement au journal, à son nom. Elle ne peut toujours pas la retirer.
 set local role ntanova_comptes;
 r:=identite.repondre_horaires(sr,s_palmiers,e1,2,r1,'  '||reponse||'  ');
 if r<>'{"etat":"repondue","statut":"envoyee"}' then raise exception 'Réponse du collègue refusée : %',r; end if;
 if identite.retirer_horaires(sr,s_palmiers,e1,3)<>introuvable then raise exception 'Retrait du collègue permis'; end if;
 reset role;
 if (select status::text||'/'||row_version||'/'||coalesce(status_reason,'-') from prive.page_proposals where id=e1)<>'envoyee/3/-'
  or (select string_agg(author_kind||'/'||kind||'/'||coalesce(author_id::text,'-')||'/'||body,'|' order by at,id)
      from prive.page_proposal_messages where proposal_id=e1)
     <>'ntanova/precision/'||ada||'/'||question||'|ecole/reponse/'||rose||'/'||reponse
  or (select count(*) from prive.journal_propositions)<>journal+1
  or (select action||'/'||actor||'/'||from_status||'/'||to_status||'/'||campus_id||'/'||rubric from prive.journal_propositions
      where proposal_id=e1 order by id desc limit 1)<>'proposition_etat/'||rose||'/precision_demandee/envoyee/'||s_palmiers||'/horaires'
 then raise exception 'Réponse, message ou journal inexacts'; end if;

 -- Double clic, réponse perdue : le même identifiant et le même texte ne réécrivent rien ; un autre texte, une autre
 -- personne ou une autre proposition sous cet identifiant sont refusés ; une nouvelle réponse n'est plus attendue.
 set local role ntanova_comptes;
 if identite.repondre_horaires(sr,s_palmiers,e1,2,r1,reponse)<>'{"etat":"rejouee","statut":"envoyee"}'
  or identite.repondre_horaires(sr,s_palmiers,e1,2,r1,reponse||' bis')<>'{"etat":"conflit_reponse"}'
  or identite.repondre_horaires(sn,s_palmiers,e1,2,r1,reponse)<>'{"etat":"conflit_reponse"}'
  or identite.repondre_horaires(sn,s_palmiers,e1,3,r2,'Une autre réponse')<>'{"etat":"deja_repondue"}'
  or identite.repondre_horaires(sn,s_palmiers,e1,2,r2,'Une autre réponse')<>'{"etat":"deja_repondue"}'
 then raise exception 'Rejeu de la réponse mal tenu'; end if;
 r:=identite.horaires_du_site(sn,s_palmiers)->'propositions'->0;
 if r->>'statut'<>'envoyee' or r->>'version'<>'3' or not (r->>'mienne')::boolean
  or jsonb_path_query_array(r->'echanges','$[*].auteur')<>'["ntanova","ecole"]'
  or r->'echanges'->1->>'texte'<>reponse or r->'motif'<>'null'::jsonb
 then raise exception 'Échange mal relu : %',r; end if;
 reset role;
 if (select count(*) from prive.page_proposal_messages where proposal_id=e1)<>2
  or (select count(*) from prive.journal_propositions)<>journal+1
 then raise exception 'Un rejeu a écrit'; end if;

 -- Un deuxième échange : la nouvelle question n'est pas résolue par un ancien formulaire ni par le rejeu de la première
 -- réponse ; Nina y répond (1 000 caractères), sans écraser le premier échange.
 perform set_config('ntanova.session',adm,true);
 perform public.decide_page_proposal(e1,3,'preciser','Recette : et le samedi ?');
 set local role ntanova_comptes;
 if identite.repondre_horaires(sn,s_palmiers,e1,2,r2,'Ancien formulaire')<>'{"etat":"a_relire"}'
  or identite.repondre_horaires(sr,s_palmiers,e1,2,r1,reponse)<>'{"etat":"rejouee","statut":"precision_demandee"}'
 then raise exception 'Nouvelle question mal protégée'; end if;
 r:=identite.repondre_horaires(sn,s_palmiers,e1,4,r3,longue);
 if r<>'{"etat":"repondue","statut":"envoyee"}' then raise exception 'Deuxième réponse refusée : %',r; end if;
 r:=identite.horaires_du_site(sr,s_palmiers)->'propositions'->0;
 if jsonb_path_query_array(r->'echanges','$[*].genre')<>'["precision","reponse","precision","reponse"]'
  or r->'echanges'->1->>'texte'<>reponse or r->'echanges'->3->>'texte'<>longue or r->>'version'<>'5'
 then raise exception 'Deuxième échange mal relu : %',r; end if;

 -- L'auteur reste seul à pouvoir retirer, à la version relue : une version d'avant la réponse fait relire.
 if identite.retirer_horaires(sn,s_palmiers,e1,4)<>'{"etat":"a_relire"}'
  or identite.retirer_horaires(sn,s_palmiers,e1,5)->>'etat'<>'retiree'
  or identite.repondre_horaires(sn,s_palmiers,e1,5,r4,reponse)<>'{"etat":"deja_traitee"}'
 then raise exception 'Retrait après réponse incorrect'; end if;
 reset role;
 if (select count(*) from prive.journal_propositions)<>journal+4
  or (select count(*) from prive.page_proposal_messages where proposal_id=e1)<>4
 then raise exception 'Journal du deuxième échange inexact'; end if;

 -- Un refus : le motif destiné à l'école est servi avec la proposition refusée, et rien ne s'y répond.
 set local role ntanova_comptes;
 if identite.proposer_horaires(sn,e2,s_palmiers,base,array['journee'])->>'etat'<>'envoyee' then raise exception 'Envoi e2 refusé'; end if;
 reset role;
 perform set_config('ntanova.session',adm,true);
 perform public.decide_page_proposal(e2,1,'refuser','Recette : le site ferme le soir.');
 set local role ntanova_comptes;
 r:=(select x from jsonb_array_elements(identite.horaires_du_site(sr,s_palmiers)->'propositions') x where x->>'id'=e2::text);
 if r->>'statut'<>'refusee' or r->>'motif'<>'Recette : le site ferme le soir.'
  or (r->'echanges')-0<>'[]'::jsonb or r->'echanges'->0->>'genre'<>'refus'
  or identite.repondre_horaires(sr,s_palmiers,e2,2,gen_random_uuid(),reponse)<>'{"etat":"deja_traitee"}'
 then raise exception 'Refus mal servi : %',r; end if;

 -- Le mandat perdu entre l'affichage et la réponse : suspendu, puis retiré, plus rien ne part, même rejoué. Rose, au
 -- mandat toujours actif, répond encore pour l'école : la réponse n'appartient pas à l'auteur.
 if identite.proposer_horaires(sn,e3,s_palmiers,base,array['apres_midi'])->>'etat'<>'envoyee' then raise exception 'Envoi e3 refusé'; end if;
 reset role;
 perform set_config('ntanova.session',adm,true);
 perform public.decide_page_proposal(e3,1,'preciser','Recette : l’après-midi seulement ?');
 perform public.suspend_school_membership((select id from public.school_memberships where account_id=nina and status='actif'),
  'Recette : suspension');
 journal:=(select count(*) from prive.journal_propositions);
 set local role ntanova_comptes;
 if identite.repondre_horaires(sn,s_palmiers,e3,2,r4,reponse)<>sans_mandat then raise exception 'Réponse sans mandat permise'; end if;
 reset role;
 perform set_config('ntanova.session',adm,true);
 perform public.revoke_school_membership((select id from public.school_memberships where account_id=nina and status='suspendu'),
  'Recette : retrait');
 set local role ntanova_comptes;
 if identite.repondre_horaires(sn,s_palmiers,e3,2,r4,reponse)<>sans_mandat
  or identite.repondre_horaires(sn,s_palmiers,e1,2,r3,longue)<>sans_mandat
 then raise exception 'Réponse après mandat retiré permise'; end if;
 reset role;
 if (select count(*) from prive.page_proposal_messages where proposal_id=e3 and kind='reponse')<>0
  or (select count(*) from prive.journal_propositions)<>journal
 then raise exception 'Écriture sans mandat'; end if;
 set local role ntanova_comptes;
 if identite.repondre_horaires(sr,s_palmiers,e3,2,r4,'Oui, de 13 h à 17 h.')<>'{"etat":"repondue","statut":"envoyee"}' then
  raise exception 'Réponse du collègue refusée après le départ de l’auteur'; end if;
 reset role;

 -- Le catalogue et le campus témoin n'ont pas bougé.
 if (select jsonb_object_agg(x.id,to_jsonb(x)) from public.public_campuses x where x.id in (s_palmiers,s_centre,s_quartier))
     is distinct from public_avant
  or (select jsonb_object_agg(c.id,jsonb_build_array(c.shifts,c.shifts_source,c.shifts_declared_on,c.updated_at))
      from public.campuses c where c.id in (s_palmiers,s_centre,s_quartier)) is distinct from campus_avant
 then raise exception 'Fiche ou campus témoin modifiés'; end if;
end $$;
rollback;
