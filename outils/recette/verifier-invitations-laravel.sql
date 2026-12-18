-- Invitations nominatives (lot 19) : preuve SQL sur la copie restaurée, annulée à la fin. Les invitations d'essai sont
-- créées par le circuit existant (Ada, administratrice au second facteur) ; les décisions passent par le rôle web.
begin;
do $$
declare
 ada uuid:='c7000000-0000-4000-8000-0000000000a1'; paul uuid:='c7000000-0000-4000-8000-0000000000a4';
 theo uuid:='c7000000-0000-4000-8000-0000000000a5'; nina uuid:='c7000000-0000-4000-8000-0000000000a6';
 e_palmiers uuid:='a7000000-0000-4000-8000-000000000001'; e_manguiers uuid:='a7000000-0000-4000-8000-000000000002';
 s_palmiers uuid:='b7000000-0000-4000-8000-000000000011'; s_centre uuid:='b7000000-0000-4000-8000-000000000021';
 s_mpita uuid:='b7000000-0000-4000-8000-000000000022';
 adm text:=gen_random_uuid()::text; sn text:=gen_random_uuid()::text; sn2 text:=gen_random_uuid()::text;
 st text:=gen_random_uuid()::text; sp text:=gen_random_uuid()::text; sa text:=gen_random_uuid()::text;
 i1 uuid; i2 uuid; ix uuid; r text; m public.school_memberships; liste jsonb; comptes_avant text; nb int;
begin
 -- Droits : le rôle web n'a que deux fonctions d'entrée, aucune table ; le lecteur n'a rien.
 if not has_function_privilege('ntanova_comptes','identite.invitations(text)','execute')
  or not has_function_privilege('ntanova_comptes','identite.repondre_invitation(text,uuid,boolean)','execute')
  or has_function_privilege('ntanova_comptes','identite.compte_verifie(text)','execute')
  or has_function_privilege('ntanova_laravel_lecture','identite.invitations(text)','execute')
  or has_function_privilege('ntanova_laravel_lecture','identite.repondre_invitation(text,uuid,boolean)','execute')
  or has_schema_privilege('ntanova_laravel_lecture','identite','usage')
  or exists(select from pg_proc p where p.pronamespace in ('public'::regnamespace,'prive'::regnamespace)
            and has_function_privilege('ntanova_comptes',p.oid,'execute'))
  or has_table_privilege('ntanova_comptes','prive.school_invitations','select,insert,update,delete')
  or has_table_privilege('ntanova_comptes','public.school_memberships','select,insert,update,delete')
  or has_table_privilege('ntanova_comptes','prive.journal_mandats','select,insert,update,delete')
  or has_table_privilege('ntanova_laravel_lecture','public.school_memberships','insert,update,delete')
  or has_table_privilege('ntanova_laravel_lecture','prive.school_invitations','select,insert,update,delete')
 then raise exception 'Droits des invitations incorrects'; end if;

 select id into strict i1 from prive.school_invitations
  where email='nina@recette.invalid' and campus_id=s_palmiers and status='en_attente';
 select id into strict i2 from prive.school_invitations
  where email='nina@recette.invalid' and institution_id=e_manguiers and campus_id is null and status='en_attente';
 insert into identite.sessions(empreinte,compte,facteur)
  values(adm,ada,(select f.id from identite.facteurs f where f.compte=ada order by f.nom limit 1));
 insert into identite.sessions(empreinte,compte) values(sn,nina),(sn2,nina),(st,theo),(sp,paul),(sa,ada);
 comptes_avant:=(select string_agg(id::text||courriel||coalesce(google,''),',' order by id) from identite.comptes);

 -- Lire : seulement ses invitations, champs choisis, rien sans session valable ni second facteur.
 set local role ntanova_comptes;
 liste:=identite.invitations(sn);
 if jsonb_array_length(liste)<>2
  or exists(select from jsonb_array_elements(liste) e
            where (select array_agg(k order by k) from jsonb_object_keys(e) k)<>array['echeance','ecole','id','numero_public','role','site'])
  or identite.invitations(st)<>'[]'::jsonb or identite.invitations(sa) is not null or identite.invitations('inconnue') is not null
 then raise exception 'Lecture des invitations incorrecte'; end if;

 -- Refus sans effet : tiers avec l'identifiant exact, invitation absente, second facteur manquant, session inconnue.
 if identite.repondre_invitation(st,i1,true)<>'indisponible' or identite.repondre_invitation(st,i1,false)<>'indisponible'
  or identite.repondre_invitation(sn,gen_random_uuid(),true)<>'indisponible'
  or identite.repondre_invitation(sn,null,true)<>'indisponible'
  or identite.repondre_invitation(sa,i1,true)<>'session' or identite.repondre_invitation('inconnue',i1,false)<>'session'
 then raise exception 'Décision d''autrui ou sans preuve acceptée'; end if;
 reset role;
 if (select status from prive.school_invitations where id=i1)<>'en_attente'
  or exists(select from prive.journal_mandats where invitation_id=i1 and action<>'invitation_creee')
 then raise exception 'Un refus a modifié l''invitation'; end if;

 -- Accepter : le mandat exact, au compte de la session, journalisé une fois ; le double clic le rend sans rien dupliquer.
 set local role ntanova_comptes;
 r:=identite.repondre_invitation(sn,i1,true);
 reset role;
 select * into strict m from public.school_memberships where invitation_id=i1;
 if r<>'acceptee' or m.account_id<>nina or m.institution_id<>e_palmiers or m.campus_id is distinct from s_palmiers
  or m.role<>'tient_la_page' or not m.can_authorize_public_phone or m.status<>'actif'
  or (select (status,accepted_by,membership_id)::text from prive.school_invitations where id=i1)<>('acceptee',nina,m.id)::text
  or (select count(*) from prive.journal_mandats where invitation_id=i1 and action='invitation_acceptee' and account_id=nina)<>1
  or (select count(*) from prive.journal_mandats where membership_id=m.id and action='mandat_ouvert'
      and details->>'delegation_contact'='true')<>1
 then raise exception 'Acceptation inexacte'; end if;
 nb:=(select count(*) from prive.journal_mandats);
 set local role ntanova_comptes;
 if identite.repondre_invitation(sn,i1,true)<>'acceptee' or identite.repondre_invitation(sn2,i1,true)<>'acceptee'
  or identite.repondre_invitation(sn,i1,false)<>'deja_acceptee'
  or jsonb_array_length(identite.acces(sn)->'mandats')<>1
  or (identite.acces(sn)->'mandats'->0->>'can_authorize_public_phone')<>'true'
  or jsonb_array_length(identite.invitations(sn))<>1
 then raise exception 'Double clic mal rejoué'; end if;
 reset role;
 if (select count(*) from public.school_memberships where account_id=nina)<>1 or (select count(*) from prive.journal_mandats)<>nb
  or (select status from prive.school_invitations where id=i1)<>'acceptee'
 then raise exception 'Double clic dupliqué'; end if;

 -- Refuser : aucune ouverture, l'invitation disparaît, son courrier en attente ne part plus ; rejouable une fois.
 set local role ntanova_comptes;
 r:=identite.repondre_invitation(sn,i2,false);
 reset role;
 if r<>'refusee' or (select (status,closed_by)::text from prive.school_invitations where id=i2)<>('refusee',nina)::text
  or exists(select from public.school_memberships where account_id=nina and institution_id=e_manguiers)
  or (select count(*) from prive.journal_mandats where invitation_id=i2 and action='invitation_refusee' and account_id=nina)<>1
  or (select state from prive.school_invitation_mails where invitation_id=i2)<>'sans_objet'
 then raise exception 'Refus inexact'; end if;
 nb:=(select count(*) from prive.journal_mandats);
 set local role ntanova_comptes;
 if identite.repondre_invitation(sn,i2,false)<>'refusee' or identite.repondre_invitation(sn,i2,true)<>'indisponible'
  or identite.invitations(sn)<>'[]'::jsonb
 then raise exception 'Refus mal rejoué'; end if;
 reset role;
 if (select count(*) from prive.journal_mandats)<>nb then raise exception 'Refus dupliqué'; end if;

 -- Session révoquée entre deux gestes.
 delete from identite.sessions where empreinte=sn2;
 set local role ntanova_comptes;
 if identite.repondre_invitation(sn2,i1,true)<>'session' then raise exception 'Session révoquée acceptée'; end if;
 reset role;

 -- Mandat retiré par l'administration, puis nouvel essai : rien ne se rouvre.
 perform set_config('ntanova.session',adm,true);
 perform public.revoke_school_membership(m.id,'Recette : retrait');
 nb:=(select count(*) from prive.journal_mandats);
 set local role ntanova_comptes;
 r:=identite.repondre_invitation(sn,i1,true);
 if r<>'indisponible' or identite.acces(sn)->'mandats'<>'[]'::jsonb then raise exception 'Accès retiré rétabli'; end if;
 reset role;
 if (select status from public.school_memberships where id=m.id)<>'retire'
  or (select count(*) from public.school_memberships where account_id=nina)<>1 or (select count(*) from prive.journal_mandats)<>nb
 then raise exception 'Retrait défait'; end if;

 -- Expirée, annulée, site retiré : invisibles et sans effet.
 perform set_config('ntanova.session',adm,true);
 select invitation_id into ix from public.invite_school_member(e_palmiers,s_palmiers,'site','responsable','theo@recette.invalid',
  'appel',now()-interval '1 hour','Adjoint',null,1);
 -- Simuler une invitation créée il y a deux jours et échue : le déclencheur interdit de réécrire ces dates, il est
 -- suspendu pour cette seule ligne.
 set local session_replication_role=replica;
 update prive.school_invitations
  set verified_at=now()-interval '3 days',created_at=now()-interval '2 days',expires_at=now()-interval '1 minute' where id=ix;
 set local session_replication_role=origin;
 set local role ntanova_comptes;
 if identite.invitations(st)<>'[]'::jsonb or identite.repondre_invitation(st,ix,true)<>'indisponible'
  or identite.repondre_invitation(st,ix,false)<>'indisponible' then raise exception 'Invitation expirée acceptée'; end if;
 reset role;
 perform set_config('ntanova.session',adm,true);
 select invitation_id into ix from public.invite_school_member(e_palmiers,null,'etablissement','responsable',
  'theo@recette.invalid','appel',now()-interval '1 hour','Adjoint');
 perform public.cancel_school_invitation(ix,'Recette : annulation');
 set local role ntanova_comptes;
 if identite.repondre_invitation(st,ix,true)<>'indisponible' then raise exception 'Invitation annulée acceptée'; end if;
 reset role;
 perform set_config('ntanova.session',adm,true);
 select invitation_id into ix from public.invite_school_member(e_manguiers,s_mpita,'site','responsable',
  'theo@recette.invalid','appel',now()-interval '1 hour','Adjoint');
 set local role ntanova_comptes;
 if jsonb_array_length(identite.invitations(st))<>1 then raise exception 'Invitation de Théo absente'; end if;
 reset role;
 perform set_config('ntanova.session',adm,true);
 perform public.retire_campus(s_mpita,'fermeture','Recette : site retiré');
 set local role ntanova_comptes;
 if identite.invitations(st)<>'[]'::jsonb or identite.repondre_invitation(st,ix,true)<>'indisponible'
 then raise exception 'Invitation d''un site retiré acceptée'; end if;
 reset role;
 if exists(select from public.school_memberships where account_id=theo and campus_id is not distinct from s_mpita)
  or exists(select from public.school_memberships where account_id=theo and institution_id=e_palmiers)
 then raise exception 'Mandat ouvert sur une invitation close'; end if;

 -- Mandat déjà actif : l'invitation le rend, ajoute la délégation notée une fois, sans second mandat.
 select * into strict m from public.school_memberships where account_id=theo and campus_id=s_centre and status='actif';
 perform set_config('ntanova.session',adm,true);
 select invitation_id into ix from public.invite_school_member(e_manguiers,s_centre,'site','tient_la_page',
  'theo@recette.invalid','appel',now()-interval '1 hour','Surveillant',null,7,null,true);
 set local role ntanova_comptes;
 if identite.repondre_invitation(st,ix,true)<>'acceptee' or identite.repondre_invitation(st,ix,true)<>'acceptee'
 then raise exception 'Mandat préexistant refusé'; end if;
 reset role;
 if (select count(*) from public.school_memberships where account_id=theo)<>1
  or not (select can_authorize_public_phone from public.school_memberships where id=m.id)
  or (select membership_id from prive.school_invitations where id=ix)<>m.id
  or (select count(*) from prive.journal_mandats where invitation_id=ix and action='delegation_contact_accordee')<>1
  or exists(select from prive.journal_mandats where invitation_id=ix and action='mandat_ouvert')
 then raise exception 'Mandat préexistant mal repris'; end if;

 -- Mandat suspendu : l'invitation ne le rétablit pas.
 select * into strict m from public.school_memberships where account_id=paul and status='actif';
 perform set_config('ntanova.session',adm,true);
 perform public.suspend_school_membership(m.id,'Recette : suspension');
 select invitation_id into ix from public.invite_school_member(m.institution_id,m.campus_id,
  case when m.campus_id is null then 'etablissement' else 'site' end,m.role,'paul@recette.invalid','appel',
  now()-interval '1 hour','Proviseur');
 set local role ntanova_comptes;
 if identite.repondre_invitation(sp,ix,true)<>'suspendu' then raise exception 'Mandat suspendu rétabli'; end if;
 reset role;
 if (select status from public.school_memberships where id=m.id)<>'suspendu'
  or (select status from prive.school_invitations where id=ix)<>'en_attente'
 then raise exception 'Mandat suspendu modifié'; end if;

 -- Aucune fusion ni création d'identité : mêmes comptes, mêmes UUID, mêmes adresses et sujets Google.
 if (select string_agg(id::text||courriel||coalesce(google,''),',' order by id) from identite.comptes)<>comptes_avant
 then raise exception 'Identités modifiées'; end if;
end $$;
rollback;
