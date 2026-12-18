-- Invitations nominatives depuis « Mon compte » (lot 19), copie autonome seulement.
-- Aucune fonction métier n'est réécrite : `my_school_invitations`, `accept_my_school_invitation` et
-- `decline_my_school_invitation` gardent leurs contrôles (adresse confirmée, état, échéance, site actif), leurs verrous et
-- leur journal. Le rôle web n'obtient aucun droit sur les tables ; il passe par deux fonctions qui retrouvent le compte
-- dans la session vivante, jamais dans un paramètre.
set role ntanova_proprietaire;

-- Le compte de la session vivante, si le second facteur est passé quand le compte en exige un (appareil enregistré ou
-- administration). Pose aussi le contexte lu par `public.current_user_id()`.
create function identite.compte_verifie(p_session text) returns uuid
language plpgsql security definer set search_path='' as $$
declare cible uuid;
begin
 perform set_config('ntanova.session',coalesce(p_session,''),true);
 select s.compte into cible from identite.ouvertes s
 where s.empreinte=p_session
   and (s.facteur is not null
        or (s.minimum=1 and not exists(select from identite.facteurs f where f.compte=s.compte)));
 return cible;
end $$;

-- Les invitations en attente à l'adresse confirmée du compte, telles que la base les rend, avec la délégation du numéro
-- public. Null si la session n'est plus valable.
create function identite.invitations(p_session text) returns jsonb
language plpgsql security definer set search_path='' as $$
begin
 if identite.compte_verifie(p_session) is null then return null; end if;
 return (select coalesce(jsonb_agg(jsonb_build_object(
     'id',m.invitation_id,'ecole',m.institution_name,'site',m.campus_name,'role',m.role,
     'echeance',to_char(m.expires_at at time zone 'Africa/Brazzaville','YYYY-MM-DD'),
     'numero_public',i.can_authorize_public_phone) order by m.created_at,m.invitation_id),'[]'::jsonb)
  from public.my_school_invitations() m join prive.school_invitations i on i.id=m.invitation_id);
end $$;

-- Une décision explicite. Rend un code fermé, jamais le message de la base : une invitation d'autrui, absente, close ou
-- dont le site n'est plus actif répond `indisponible`, sans dire laquelle.
create function identite.repondre_invitation(p_session text,p_invitation uuid,p_accepter boolean) returns text
language plpgsql security definer set search_path='' as $$
declare cible uuid;
begin
 cible:=identite.compte_verifie(p_session);
 if cible is null or p_accepter is null then return 'session'; end if;
 if p_invitation is null then return 'indisponible'; end if;
 -- Attendre un changement de mot de passe ou d'appareil en cours sur ce compte, puis relire la session.
 perform 1 from identite.comptes where id=cible for share;
 if identite.compte_verifie(p_session) is distinct from cible then return 'session'; end if;
 begin
  if p_accepter then
   perform public.accept_my_school_invitation(p_invitation);
   return 'acceptee';
  end if;
  perform public.decline_my_school_invitation(p_invitation);
  return 'refusee';
 exception
  when sqlstate 'PT409' then return case when p_accepter then 'suspendu' else 'deja_acceptee' end;
  when sqlstate 'PT404' or sqlstate 'PT410' or sqlstate '42501' then return 'indisponible';
 end;
end $$;
revoke all on function identite.compte_verifie(text),identite.invitations(text),
 identite.repondre_invitation(text,uuid,boolean) from public;
grant execute on function identite.invitations(text),identite.repondre_invitation(text,uuid,boolean) to ntanova_comptes;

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
