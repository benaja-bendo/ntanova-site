-- Proposer les horaires (lot 19, première écriture du lot 09) : preuve SQL sur la copie restaurée, annulée à la fin.
-- Nina accepte d'abord l'invitation des Palmiers par le rôle web ; l'administration (Ada au second facteur) joue les
-- changements intervenus entre la lecture et l'envoi. Les envois passent tous par le rôle web.
begin;
do $$
declare
 ada uuid:='c7000000-0000-4000-8000-0000000000a1'; remi uuid:='c7000000-0000-4000-8000-0000000000a2';
 rose uuid:='c7000000-0000-4000-8000-0000000000a3'; paul uuid:='c7000000-0000-4000-8000-0000000000a4';
 theo uuid:='c7000000-0000-4000-8000-0000000000a5'; nina uuid:='c7000000-0000-4000-8000-0000000000a6';
 e_palmiers uuid:='a7000000-0000-4000-8000-000000000001';
 s_palmiers uuid:='b7000000-0000-4000-8000-000000000011'; s_centre uuid:='b7000000-0000-4000-8000-000000000021';
 s_mpita uuid:='b7000000-0000-4000-8000-000000000022'; s_quartier uuid:='b7000000-0000-4000-8000-000000000031';
 s_brouillon uuid:='b7000000-0000-4000-8000-000000000033';
 adm text:=gen_random_uuid()::text; sn text:=gen_random_uuid()::text; sr text:=gen_random_uuid()::text;
 st text:=gen_random_uuid()::text; sp text:=gen_random_uuid()::text; sm text:=gen_random_uuid()::text;
 sa text:=gen_random_uuid()::text;
 e1 uuid:=gen_random_uuid(); e4 uuid:=gen_random_uuid(); page jsonb; base_mpita jsonb; r jsonb;
 public_avant jsonb; campus_avant jsonb; p prive.page_proposals; m_nina uuid; m uuid; nb int;
begin
 -- Droits : les fonctions d'entrée des horaires pour le rôle web, rien d'autre ; rien pour le lecteur.
 if not has_function_privilege('ntanova_comptes','identite.sites_horaires(text)','execute')
  or not has_function_privilege('ntanova_comptes','identite.horaires_du_site(text,uuid)','execute')
  or not has_function_privilege('ntanova_comptes','identite.proposer_horaires(text,uuid,uuid,jsonb,text[])','execute')
  or not has_function_privilege('ntanova_comptes','identite.retirer_horaires(text,uuid,uuid,integer)','execute')
  or has_function_privilege('ntanova_laravel_lecture','identite.retirer_horaires(text,uuid,uuid,integer)','execute')
  or not has_function_privilege('ntanova_comptes','identite.repondre_horaires(text,uuid,uuid,integer,uuid,text)','execute')
  or has_function_privilege('ntanova_laravel_lecture','identite.repondre_horaires(text,uuid,uuid,integer,uuid,text)','execute')
  or has_function_privilege('ntanova_laravel_lecture','identite.sites_horaires(text)','execute')
  or has_function_privilege('ntanova_laravel_lecture','identite.horaires_du_site(text,uuid)','execute')
  or has_function_privilege('ntanova_laravel_lecture','identite.proposer_horaires(text,uuid,uuid,jsonb,text[])','execute')
  or exists(select from pg_proc x where x.pronamespace in ('public'::regnamespace,'prive'::regnamespace)
            and (has_function_privilege('ntanova_comptes',x.oid,'execute')
                 or has_function_privilege('ntanova_laravel_lecture',x.oid,'execute') and x.provolatile='v'))
  or has_table_privilege('ntanova_comptes','prive.page_proposals','select,insert,update,delete')
  or has_table_privilege('ntanova_comptes','prive.journal_propositions','select,insert,update,delete')
  or has_table_privilege('ntanova_comptes','public.campuses','select,insert,update,delete')
  or has_table_privilege('ntanova_laravel_lecture','prive.page_proposals','select,insert,update,delete')
  or has_table_privilege('ntanova_laravel_lecture','public.campuses','insert,update,delete')
 then raise exception 'Droits des horaires incorrects'; end if;

 insert into identite.sessions(empreinte,compte,facteur)
  values(adm,ada,(select f.id from identite.facteurs f where f.compte=ada order by f.nom limit 1));
 insert into identite.sessions(empreinte,compte) values(sn,nina),(sr,rose),(st,theo),(sp,paul),(sm,remi),(sa,ada);
 public_avant:=(select jsonb_object_agg(x.id,to_jsonb(x)) from public.public_campuses x
                where x.id in (s_palmiers,s_centre,s_quartier));
 campus_avant:=(select jsonb_object_agg(c.id,jsonb_build_array(c.shifts,c.shifts_source,c.shifts_declared_on,c.updated_at))
                from public.campuses c where c.id in (s_palmiers,s_centre,s_quartier));

 -- Nina accepte l'invitation des Palmiers : le mandat de site apparaît, et ses horaires deviennent lisibles.
 set local role ntanova_comptes;
 if identite.horaires_du_site(sn,s_palmiers)->>'etat'<>'sans_mandat' then raise exception 'Horaires lus avant le mandat'; end if;
 reset role;
 select id into strict m from prive.school_invitations where email='nina@recette.invalid' and campus_id=s_palmiers;
 set local role ntanova_comptes;
 if identite.repondre_invitation(sn,m,true)<>'acceptee' then raise exception 'Invitation non acceptée'; end if;

 -- Lire : les sites du mandat, jamais au-delà ; la base exacte, valeur vide comprise.
 if identite.sites_horaires(sn)<>jsonb_build_array(jsonb_build_object('site',s_palmiers,
     'ecole','[Exemple] École des Palmiers','nom','exemple-ecole-des-palmiers','publie',true))
  or (select array_agg(e->>'nom' order by e->>'nom') from jsonb_array_elements(identite.sites_horaires(sp)) e)<>array['Centre','Mpita']
  or identite.sites_horaires(st)->0->>'nom'<>'Centre' or jsonb_array_length(identite.sites_horaires(st))<>1
  or identite.sites_horaires(sm)<>'[]'::jsonb or identite.sites_horaires(sa) is not null
  or identite.sites_horaires('inconnue') is not null
 then raise exception 'Sites proposables incorrects'; end if;
 page:=identite.horaires_du_site(sn,s_palmiers);
 if page->>'etat'<>'ok' or page->'horaires'<>'[]'::jsonb or page->'propositions'<>'[]'::jsonb
  or page->'base'<>'{"shifts":[],"source":null,"declared_on":null}'::jsonb
  or (select array_agg(k order by k) from jsonb_object_keys(page) k)<>array['base','dit_le','ecole','entrees_ouvertes','etat',
      'horaires','nom','propositions','publie','site','source']
 then raise exception 'Page des horaires incorrecte : %',page; end if;
 -- Hors mandat, inconnu, autre site de la même école, autre établissement, brouillon d'autrui : même réponse.
 if identite.horaires_du_site(sn,s_centre)<>'{"etat":"sans_mandat"}' or identite.horaires_du_site(st,s_mpita)<>'{"etat":"sans_mandat"}'
  or identite.horaires_du_site(sm,s_palmiers)<>'{"etat":"sans_mandat"}' or identite.horaires_du_site(sn,gen_random_uuid())<>'{"etat":"sans_mandat"}'
  or identite.horaires_du_site(sp,s_brouillon)<>'{"etat":"sans_mandat"}' or identite.horaires_du_site(sn,null)<>'{"etat":"sans_mandat"}'
  or identite.horaires_du_site(sa,s_palmiers)<>'{"etat":"session"}' or identite.horaires_du_site('inconnue',s_palmiers)<>'{"etat":"session"}'
 then raise exception 'Lecture hors mandat permise'; end if;

 -- Envoyer : une proposition unique, au compte de la session, sur son mandat, journalisée une fois.
 r:=identite.proposer_horaires(sn,e1,s_palmiers,page->'base',array['soir','matin']);
 if r<>jsonb_build_object('etat','envoyee','proposition',e1,'statut','envoyee') then raise exception 'Envoi refusé : %',r; end if;
 reset role;
 select id into strict m_nina from public.school_memberships where account_id=nina and campus_id=s_palmiers and status='actif';
 select * into strict p from prive.page_proposals where id=e1;
 if p.author_id<>nina or p.membership_id<>m_nina or p.campus_id<>s_palmiers or p.institution_id<>e_palmiers
  or p.rubric<>'horaires' or p.status<>'envoyee' or p.base<>page->'base' or p.proposed<>'{"shifts":["matin","soir"]}'
  or p.is_urgent or p.batch_id is not null or p.row_version<>1
  or (select count(*) from prive.page_proposals where campus_id=s_palmiers)<>1
  or (select array_agg(j.action||'/'||j.actor||'/'||j.to_status||'/'||j.campus_id||'/'||j.rubric)
      from prive.journal_propositions j where j.proposal_id=e1)
     <>array['proposition_envoyee/'||nina||'/envoyee/'||s_palmiers||'/horaires']
 then raise exception 'Proposition ou journal inexacts'; end if;

 -- Rejouer : la réponse perdue ou le double clic rend la même proposition, sans doublon ni journal ; un autre contenu
 -- sous le même identifiant est un conflit ; un autre identifiant ou une autre personne trouvent la proposition ouverte.
 set local role ntanova_comptes;
 if identite.proposer_horaires(sn,e1,s_palmiers,page->'base',array['matin','soir'])->>'etat'<>'rejouee'
  or identite.proposer_horaires(sn,e1,s_palmiers,page->'base',array['journee'])->>'etat'<>'conflit_envoi'
  or identite.proposer_horaires(sn,gen_random_uuid(),s_palmiers,page->'base',array['journee'])->>'etat'<>'deja_en_attente'
  or identite.proposer_horaires(sr,gen_random_uuid(),s_palmiers,page->'base',array['journee'])->>'etat'<>'deja_en_attente'
  or identite.proposer_horaires(sr,e1,s_palmiers,page->'base',array['matin','soir'])->>'etat'<>'conflit_envoi'
 then raise exception 'Rejeu ou doublon mal tenu'; end if;
 -- Rose, sur le même site, voit la proposition ouverte sans savoir de qui ; Nina la voit comme la sienne.
 if identite.horaires_du_site(sr,s_palmiers)->'propositions'<>jsonb_build_array(jsonb_build_object('id',e1,'statut','envoyee',
     'depart','[]'::jsonb,'propose','["matin","soir"]'::jsonb,'envoyee_le',to_char(now() at time zone 'Africa/Brazzaville','YYYY-MM-DD'),'mienne',false,'version',1,
     'echanges','[]'::jsonb,'motif',null::text))
  or (identite.horaires_du_site(sn,s_palmiers)->'propositions'->0->>'mienne')::boolean is not true
 then raise exception 'Suivi de la proposition incorrect'; end if;
 reset role;
 if (select count(*) from prive.page_proposals)<>1 or (select count(*) from prive.journal_propositions)<>1
 then raise exception 'Doublon écrit au rejeu'; end if;

 -- Saisie refusée sans écriture : horaire inconnu, aucun choix ; valeur inchangée après un changement de l'administration,
 -- et la base lue avant ce changement est périmée.
 set local role ntanova_comptes;
 base_mpita:=identite.horaires_du_site(sp,s_mpita)->'base';
 if identite.proposer_horaires(sp,gen_random_uuid(),s_mpita,base_mpita,array['nuit'])->>'etat'<>'saisie'
  or identite.proposer_horaires(sp,gen_random_uuid(),s_mpita,base_mpita,array[]::text[])->>'etat'<>'saisie'
  or identite.proposer_horaires(sp,gen_random_uuid(),s_mpita,base_mpita,null)->>'etat'<>'saisie'
  or identite.proposer_horaires(sp,null,s_mpita,base_mpita,array['matin'])->>'etat'<>'saisie'
 then raise exception 'Saisie invalide acceptée'; end if;
 reset role;
 perform set_config('ntanova.session',adm,true);
 perform public.set_campus_profile(s_mpita,'{matin}',(select c.teaching_languages from public.campuses c where c.id=s_mpita),
  (current_timestamp at time zone 'Africa/Brazzaville')::date,'ecole');
 set local role ntanova_comptes;
 if identite.proposer_horaires(sp,gen_random_uuid(),s_mpita,base_mpita,array['soir'])->>'etat'<>'a_relire'
  or identite.proposer_horaires(sp,gen_random_uuid(),s_mpita,identite.horaires_du_site(sp,s_mpita)->'base',array['matin'])->>'etat'<>'saisie'
  or identite.horaires_du_site(sp,s_mpita)->'horaires'<>'["matin"]'
 then raise exception 'Base périmée ou valeur inchangée acceptée'; end if;
 reset role;
 if exists(select from prive.page_proposals where campus_id=s_mpita) then raise exception 'Écriture partielle'; end if;

 -- Hors mandat : autre site de la même école, autre établissement, relais sans mandat ; sans preuve : second facteur
 -- manquant, session inconnue ou révoquée. Rien n'est écrit.
 set local role ntanova_comptes;
 if identite.proposer_horaires(st,gen_random_uuid(),s_mpita,base_mpita,array['soir'])->>'etat'<>'sans_mandat'
  or identite.proposer_horaires(sn,gen_random_uuid(),s_centre,'{}',array['soir'])->>'etat'<>'sans_mandat'
  or identite.proposer_horaires(sm,gen_random_uuid(),s_palmiers,page->'base',array['soir'])->>'etat'<>'sans_mandat'
  or identite.proposer_horaires(sp,gen_random_uuid(),s_quartier,'{}',array['soir'])->>'etat'<>'sans_mandat'
  or identite.proposer_horaires(sa,gen_random_uuid(),s_palmiers,page->'base',array['soir'])->>'etat'<>'session'
  or identite.proposer_horaires('inconnue',gen_random_uuid(),s_palmiers,page->'base',array['soir'])->>'etat'<>'session'
 then raise exception 'Envoi hors mandat ou sans preuve accepté'; end if;
 reset role;
 delete from identite.sessions where empreinte=sr;
 set local role ntanova_comptes;
 if identite.proposer_horaires(sr,e1,s_palmiers,page->'base',array['matin','soir'])->>'etat'<>'session'
 then raise exception 'Session révoquée acceptée'; end if;

 -- Mandat suspendu après la lecture : ni lecture ni envoi.
 page:=identite.horaires_du_site(st,s_centre);
 reset role;
 perform set_config('ntanova.session',adm,true);
 perform public.suspend_school_membership((select id from public.school_memberships where account_id=theo),'Recette : suspension');
 set local role ntanova_comptes;
 if identite.proposer_horaires(st,gen_random_uuid(),s_centre,page->'base',array['soir'])->>'etat'<>'sans_mandat'
  or identite.horaires_du_site(st,s_centre)<>'{"etat":"sans_mandat"}' or identite.sites_horaires(st)<>'[]'
 then raise exception 'Mandat suspendu accepté'; end if;

 -- Mandat retiré après un premier envoi : le rejeu du même envoi ne rend plus la proposition.
 r:=identite.proposer_horaires(sp,e4,s_centre,page->'base',array['journee']);
 if r->>'etat'<>'envoyee' then raise exception 'Envoi de Paul refusé : %',r; end if;
 reset role;
 perform set_config('ntanova.session',adm,true);
 perform public.revoke_school_membership((select id from public.school_memberships where account_id=paul),'Recette : retrait');
 nb:=(select count(*) from prive.journal_propositions);
 set local role ntanova_comptes;
 if identite.proposer_horaires(sp,e4,s_centre,page->'base',array['journee'])<>'{"etat":"sans_mandat"}'
  or identite.horaires_du_site(sp,s_centre)<>'{"etat":"sans_mandat"}' or identite.sites_horaires(sp)<>'[]'
 then raise exception 'Rejeu accepté après le retrait du mandat'; end if;
 reset role;
 if (select count(*) from prive.page_proposals where id=e4)<>1 or (select count(*) from prive.journal_propositions)<>nb
 then raise exception 'Le rejeu refusé a écrit'; end if;

 -- Rien de publié ne bouge : projection publique et horaires des sites concernés, campus témoin compris.
 if (select jsonb_object_agg(x.id,to_jsonb(x)) from public.public_campuses x where x.id in (s_palmiers,s_centre,s_quartier))<>public_avant
  or (select jsonb_object_agg(c.id,jsonb_build_array(c.shifts,c.shifts_source,c.shifts_declared_on,c.updated_at))
      from public.campuses c where c.id in (s_palmiers,s_centre,s_quartier))<>campus_avant
 then raise exception 'Une proposition a modifié la fiche publiée'; end if;
end $$;
rollback;
