-- Retirer sa proposition d'horaires (lot 19) : preuve SQL sur la copie restaurée, annulée à la fin. Les gestes de
-- l'école passent par le rôle web ; l'administration (Ada au second facteur) pose une question, refuse ou retire un
-- mandat par les fonctions existantes.
begin;
do $$
declare
 ada uuid:='c7000000-0000-4000-8000-0000000000a1'; remi uuid:='c7000000-0000-4000-8000-0000000000a2';
 rose uuid:='c7000000-0000-4000-8000-0000000000a3'; paul uuid:='c7000000-0000-4000-8000-0000000000a4';
 theo uuid:='c7000000-0000-4000-8000-0000000000a5'; nina uuid:='c7000000-0000-4000-8000-0000000000a6';
 s_palmiers uuid:='b7000000-0000-4000-8000-000000000011'; s_centre uuid:='b7000000-0000-4000-8000-000000000021';
 s_mpita uuid:='b7000000-0000-4000-8000-000000000022'; s_quartier uuid:='b7000000-0000-4000-8000-000000000031';
 adm text:=gen_random_uuid()::text; sn text:=gen_random_uuid()::text; sr text:=gen_random_uuid()::text;
 st text:=gen_random_uuid()::text; sp text:=gen_random_uuid()::text; sm text:=gen_random_uuid()::text;
 sa text:=gen_random_uuid()::text;
 e1 uuid:=gen_random_uuid(); e2 uuid:=gen_random_uuid(); e3 uuid:=gen_random_uuid(); e5 uuid:=gen_random_uuid();
 pc uuid:=gen_random_uuid(); tc uuid:=gen_random_uuid(); autre_rubrique uuid:=gen_random_uuid();
 urgente uuid:=gen_random_uuid(); base jsonb; r jsonb; public_avant jsonb; campus_avant jsonb; journal int; m uuid;
 introuvable jsonb:='{"etat":"introuvable"}'; sans_mandat jsonb:='{"etat":"sans_mandat"}';
begin
 if not has_function_privilege('ntanova_comptes','identite.retirer_horaires(text,uuid,uuid,integer)','execute')
  or has_function_privilege('ntanova_laravel_lecture','identite.retirer_horaires(text,uuid,uuid,integer)','execute')
  or has_function_privilege('ntanova_comptes','public.withdraw_page_proposal(uuid,integer)','execute')
  or has_function_privilege('ntanova_laravel_lecture','public.withdraw_page_proposal(uuid,integer)','execute')
  or has_function_privilege('ntanova_comptes','public.decide_page_proposal(uuid,integer,text,text)','execute')
 then raise exception 'Droits du retrait incorrects'; end if;

 insert into identite.sessions(empreinte,compte,facteur)
  values(adm,ada,(select f.id from identite.facteurs f where f.compte=ada order by f.nom limit 1));
 insert into identite.sessions(empreinte,compte) values(sn,nina),(sr,rose),(st,theo),(sp,paul),(sm,remi),(sa,ada);
 public_avant:=(select jsonb_object_agg(x.id,to_jsonb(x)) from public.public_campuses x
                where x.id in (s_palmiers,s_centre,s_quartier));
 campus_avant:=(select jsonb_object_agg(c.id,jsonb_build_array(c.shifts,c.shifts_source,c.shifts_declared_on,c.updated_at))
                from public.campuses c where c.id in (s_palmiers,s_centre,s_quartier));
 select id into strict m from prive.school_invitations where email='nina@recette.invalid' and campus_id=s_palmiers;

 set local role ntanova_comptes;
 if identite.repondre_invitation(sn,m,true)<>'acceptee' then raise exception 'Invitation non acceptée'; end if;
 base:=identite.horaires_du_site(sn,s_palmiers)->'base';
 if identite.proposer_horaires(sn,e1,s_palmiers,base,array['matin','soir'])->>'etat'<>'envoyee'
  or identite.proposer_horaires(sp,pc,s_centre,identite.horaires_du_site(sp,s_centre)->'base',array['soir'])->>'etat'<>'envoyee'
 then raise exception 'Envois de départ refusés'; end if;
 if identite.horaires_du_site(sn,s_palmiers)->'propositions'->0->>'version'<>'1' then raise exception 'Version non rendue'; end if;

 -- Une autre rubrique et une urgence de Nina sur le même site (écrites par la maintenance, hors parcours) : jamais
 -- visées par le retrait des horaires, jamais listées avec eux.
 reset role;
 insert into prive.page_proposals(id,institution_id,institution_name,campus_id,campus_name,rubric,author_id,membership_id,
   base,proposed,is_urgent,urgent_reason,status)
  select x.id_,p.institution_id,p.institution_name,p.campus_id,p.campus_name,x.rubrique::public.rubrique_vitrine,p.author_id,
   p.membership_id,'{}'::jsonb,'{}'::jsonb,x.urgent,x.motif,'envoyee'
  from prive.page_proposals p,(values(autre_rubrique,'equipements',false,null::text),(urgente,'contact',true,'Recette : urgence'))
   as x(id_,rubrique,urgent,motif)
  where p.id=e1;
 journal:=(select count(*) from prive.journal_propositions);
 set local role ntanova_comptes;

 -- Refus sans effet : collègue mandaté, tiers, autre établissement, mauvaise rubrique, urgence, mauvais site,
 -- identifiant inconnu, version périmée, session sans facteur ou inconnue, saisie incomplète.
 if identite.retirer_horaires(sr,s_palmiers,e1,1)<>introuvable
  or identite.retirer_horaires(sm,s_palmiers,e1,1)<>sans_mandat or identite.retirer_horaires(st,s_palmiers,e1,1)<>sans_mandat
  or identite.retirer_horaires(sp,s_palmiers,e1,1)<>sans_mandat
  or identite.retirer_horaires(sn,s_palmiers,autre_rubrique,1)<>introuvable
  or identite.retirer_horaires(sn,s_palmiers,urgente,1)<>introuvable
  or identite.retirer_horaires(sp,s_mpita,pc,1)<>introuvable or identite.retirer_horaires(st,s_centre,pc,1)<>introuvable
  or identite.retirer_horaires(sn,s_centre,e1,1)<>sans_mandat
  or identite.retirer_horaires(sn,s_palmiers,gen_random_uuid(),1)<>introuvable
  or identite.retirer_horaires(sn,s_palmiers,e1,0)<>'{"etat":"a_relire"}' or identite.retirer_horaires(sn,s_palmiers,e1,2)<>'{"etat":"a_relire"}'
  or identite.retirer_horaires(sa,s_palmiers,e1,1)<>'{"etat":"session"}' or identite.retirer_horaires('inconnue',s_palmiers,e1,1)<>'{"etat":"session"}'
  or identite.retirer_horaires(sn,null,e1,1)<>'{"etat":"saisie"}' or identite.retirer_horaires(sn,s_palmiers,null,1)<>'{"etat":"saisie"}'
  or identite.retirer_horaires(sn,s_palmiers,e1,null)<>'{"etat":"saisie"}'
 then raise exception 'Retrait permis ou mal refusé'; end if;
 if jsonb_array_length(identite.horaires_du_site(sn,s_palmiers)->'propositions')<>1 then raise exception 'Autres rubriques listées'; end if;
 reset role;
 if (select count(*) from prive.page_proposals where status='envoyee' and id in (e1,pc,autre_rubrique,urgente))<>4
  or (select count(*) from prive.journal_propositions)<>journal
 then raise exception 'Un refus a écrit'; end if;

 -- Retirer : l'état, la version et un seul événement au journal, au nom de Nina ; la fiche ne bouge pas.
 set local role ntanova_comptes;
 r:=identite.retirer_horaires(sn,s_palmiers,e1,1);
 if r<>jsonb_build_object('etat','retiree','proposition',e1,'rejoue',false) then raise exception 'Retrait refusé : %',r; end if;
 reset role;
 if (select status::text||'/'||row_version||'/'||coalesce(status_reason,'-') from prive.page_proposals where id=e1)<>'retiree/2/-'
  or (select count(*) from prive.journal_propositions)<>journal+1
  or (select action||'/'||actor||'/'||from_status||'/'||to_status||'/'||campus_id||'/'||rubric from prive.journal_propositions
      where proposal_id=e1 order by id desc limit 1)<>'proposition_etat/'||nina||'/envoyee/retiree/'||s_palmiers||'/horaires'
 then raise exception 'Retrait ou journal inexacts'; end if;

 -- Double clic, réponse perdue : rien de plus. L'ancien envoi rejoué ne rouvre rien ; un nouvel envoi part, et
 -- l'ancien retrait rejoué ne le touche pas. Le collègue lit « Retirée », sans auteur.
 set local role ntanova_comptes;
 if identite.retirer_horaires(sn,s_palmiers,e1,1)<>jsonb_build_object('etat','retiree','proposition',e1,'rejoue',true)
  or identite.retirer_horaires(sn,s_palmiers,e1,2)<>jsonb_build_object('etat','retiree','proposition',e1,'rejoue',true)
 then raise exception 'Rejeu du retrait incorrect'; end if;
 if identite.proposer_horaires(sn,e1,s_palmiers,base,array['matin','soir'])<>jsonb_build_object('etat','envoi_clos',
     'proposition',e1,'statut','retiree')
  or identite.proposer_horaires(sn,e1,s_palmiers,base,array['journee'])->>'etat'<>'conflit_envoi'
 then raise exception 'Ancien envoi rouvert'; end if;
 r:=identite.horaires_du_site(sr,s_palmiers);
 if r->'propositions'->0->>'statut'<>'retiree' or (r->'propositions'->0->>'mienne')::boolean or r->'horaires'<>'[]'::jsonb
 then raise exception 'Historique incorrect : %',r; end if;
 if identite.proposer_horaires(sn,e2,s_palmiers,base,array['journee'])->>'etat'<>'envoyee'
  or identite.retirer_horaires(sn,s_palmiers,e1,2)->>'etat'<>'retiree'
 then raise exception 'Nouvel envoi refusé'; end if;
 reset role;
 if (select status from prive.page_proposals where id=e2)<>'envoyee'
  or (select count(*) from prive.page_proposals where campus_id=s_palmiers and rubric='horaires')<>2
  or (select count(*) from prive.journal_propositions)<>journal+2
 then raise exception 'Nouvel envoi ou ancien retrait inexacts'; end if;

 -- Une question de NTanova : la proposition reste retirable, à la version relue seulement.
 perform set_config('ntanova.session',adm,true);
 perform public.decide_page_proposal(e2,1,'preciser','Recette : quelle période ?');
 set local role ntanova_comptes;
 -- Dans la même transaction, toutes les dates d'envoi sont égales : chercher la proposition par son identifiant.
 r:=(select e from jsonb_array_elements(identite.horaires_du_site(sn,s_palmiers)->'propositions') e where e->>'id'=e2::text);
 if r->>'statut'<>'precision_demandee' or r->>'version'<>'2'
  or identite.retirer_horaires(sn,s_palmiers,e2,1)<>'{"etat":"a_relire"}'
  or identite.retirer_horaires(sn,s_palmiers,e2,2)->>'etat'<>'retiree'
 then raise exception 'Retrait après question incorrect : %',r; end if;

 -- Déjà tranchée par NTanova : elle ne se retire plus.
 if identite.proposer_horaires(sn,e3,s_palmiers,base,array['soir'])->>'etat'<>'envoyee' then raise exception 'Envoi e3 refusé'; end if;
 reset role;
 perform set_config('ntanova.session',adm,true);
 perform public.decide_page_proposal(e3,1,'refuser','Recette : non retenu');
 set local role ntanova_comptes;
 if identite.retirer_horaires(sn,s_palmiers,e3,2)<>'{"etat":"deja_traitee"}'
  or identite.retirer_horaires(sn,s_palmiers,e3,1)<>'{"etat":"deja_traitee"}'
 then raise exception 'Proposition tranchée retirée'; end if;

 -- Session révoquée ; mandat suspendu, puis retiré : refus, même au rejeu d'un retrait déjà fait.
 if identite.proposer_horaires(st,tc,s_centre,identite.horaires_du_site(st,s_centre)->'base',array['journee'])->>'etat'<>'deja_en_attente'
 then raise exception 'Unicité par site perdue'; end if;
 reset role;
 delete from identite.sessions where empreinte=sp;
 set local role ntanova_comptes;
 if identite.retirer_horaires(sp,s_centre,pc,1)<>'{"etat":"session"}' then raise exception 'Session révoquée acceptée'; end if;
 if identite.proposer_horaires(sn,e5,s_palmiers,base,array['apres_midi'])->>'etat'<>'envoyee' then raise exception 'Envoi e5 refusé'; end if;
 reset role;
 perform set_config('ntanova.session',adm,true);
 perform public.suspend_school_membership((select id from public.school_memberships where account_id=nina and status='actif'),
  'Recette : suspension');
 set local role ntanova_comptes;
 if identite.retirer_horaires(sn,s_palmiers,e5,1)<>sans_mandat or identite.retirer_horaires(sn,s_palmiers,e1,2)<>sans_mandat
 then raise exception 'Retrait sans mandat permis'; end if;
 reset role;
 perform set_config('ntanova.session',adm,true);
 perform public.revoke_school_membership((select id from public.school_memberships where account_id=nina and status='suspendu'),
  'Recette : retrait');
 set local role ntanova_comptes;
 if identite.retirer_horaires(sn,s_palmiers,e5,1)<>sans_mandat then raise exception 'Retrait après mandat retiré permis'; end if;
 reset role;
 if (select status from prive.page_proposals where id=e5) not in ('envoyee','a_reverifier','refusee')
  or (select count(*) from prive.journal_propositions where proposal_id=e5 and actor=nina and action='proposition_etat')<>0
  or (select count(*) from prive.journal_propositions where actor=nina and to_status='retiree')<>2
 then raise exception 'Écriture sans mandat'; end if;

 -- Le catalogue et le campus témoin n'ont pas bougé.
 if (select jsonb_object_agg(x.id,to_jsonb(x)) from public.public_campuses x where x.id in (s_palmiers,s_centre,s_quartier))
     is distinct from public_avant
  or (select jsonb_object_agg(c.id,jsonb_build_array(c.shifts,c.shifts_source,c.shifts_declared_on,c.updated_at))
      from public.campuses c where c.id in (s_palmiers,s_centre,s_quartier)) is distinct from campus_avant
 then raise exception 'Fiche ou campus témoin modifiés'; end if;
end $$;
rollback;
