-- Proposer les horaires d'un site depuis un mandat (lot 19, première écriture du lot 09), copie autonome seulement.
-- Aucune fonction métier n'est réécrite : `my_proposable_sites`, `my_campus_page`, `my_page_proposals` et
-- `submit_page_proposal` (donc `prive.inserer_proposition`) gardent leurs contrôles, leurs verrous et leur journal. Le
-- rôle web n'obtient aucun droit sur les tables ni sur ces fonctions : il passe par trois fonctions limitées à la
-- rubrique fixe « horaires », qui retrouvent le compte dans la session vivante (`identite.compte_verifie`), jamais dans un
-- paramètre. Le site, la base lue et l'identifiant d'envoi viennent de la page ; la base les recontrôle tous.
set role ntanova_proprietaire;

-- Les sites où la personne peut proposer, selon ses mandats actifs : le site d'un mandat de site, les sites non retirés
-- de l'établissement pour un mandat d'établissement. Null si la session n'est plus valable.
create function identite.sites_horaires(p_session text) returns jsonb
language plpgsql security definer set search_path='' as $$
begin
 if identite.compte_verifie(p_session) is null then return null; end if;
 return (select coalesce(jsonb_agg(jsonb_build_object('site',s.campus_id,'ecole',s.institution_name,'nom',s.campus_name,
     'publie',s.published) order by s.institution_name,s.campus_name,s.campus_id),'[]'::jsonb)
  from public.my_proposable_sites() s);
end $$;

-- La rubrique horaires d'un site telle que la base la rend à la personne, avec la base exacte à renvoyer et les
-- dernières propositions d'horaires de ce site (sans auteur : seulement « la vôtre » ou non). Un site hors mandat,
-- inconnu ou retiré répond `sans_mandat`, sans rien dire de plus.
create function identite.horaires_du_site(p_session text,p_site uuid) returns jsonb
language plpgsql security definer set search_path='' as $$
declare page record; propositions jsonb;
begin
 if identite.compte_verifie(p_session) is null then return jsonb_build_object('etat','session'); end if;
 if p_site is null or not public.school_membership_allows(p_site,'proposer_site') then
  return jsonb_build_object('etat','sans_mandat');
 end if;
 begin
  select * into strict page from public.my_campus_page(p_site,'horaires');
  select coalesce(jsonb_agg(jsonb_build_object('id',p.proposal_id,'statut',p.status,'depart',p.base->'shifts',
      'propose',p.proposed->'shifts','envoyee_le',to_char(p.submitted_at at time zone 'Africa/Brazzaville','YYYY-MM-DD'),
      'mienne',p.mine) order by p.submitted_at desc,p.proposal_id),'[]'::jsonb)
   into propositions
   from (select * from public.my_page_proposals(p_site) m where m.rubric='horaires' and not m.is_urgent
         order by m.submitted_at desc,m.proposal_id limit 5) p;
 exception when sqlstate '42501' or no_data_found then
  return jsonb_build_object('etat','sans_mandat');
 end;
 return jsonb_build_object('etat','ok','site',page.campus_id,'ecole',page.institution_name,'nom',page.campus_name,
  'publie',page.published,'horaires',to_jsonb(page.shifts),'source',page.shifts_source,
  'dit_le',to_char(page.shifts_declared_on,'YYYY-MM-DD'),'base',page.base,'entrees_ouvertes',page.entries_open,
  'propositions',propositions);
end $$;

-- Un envoi. Rend un état fermé, jamais le message de la base. Le mandat vivant sur ce site est contrôlé avant l'appel
-- et de nouveau après un rejeu : la fonction historique reconnaît un envoi déjà reçu avant de relire le mandat.
create function identite.proposer_horaires(p_session text,p_envoi uuid,p_site uuid,p_base jsonb,p_horaires text[])
returns jsonb
language plpgsql security definer set search_path='' as $$
declare cible uuid; r record;
begin
 cible:=identite.compte_verifie(p_session);
 if cible is null then return jsonb_build_object('etat','session'); end if;
 if p_envoi is null or p_site is null or p_horaires is null then return jsonb_build_object('etat','saisie'); end if;
 -- Attendre un changement de mot de passe ou d'appareil en cours sur ce compte, puis relire la session.
 perform 1 from identite.comptes where id=cible for share;
 if identite.compte_verifie(p_session) is distinct from cible then return jsonb_build_object('etat','session'); end if;
 if not public.school_membership_allows(p_site,'proposer_site') then return jsonb_build_object('etat','sans_mandat'); end if;
 begin
  select * into strict r from public.submit_page_proposal(p_envoi,p_site,'horaires',p_base,
   jsonb_build_object('shifts',to_jsonb(p_horaires)));
 exception
  when sqlstate '42501' then return jsonb_build_object('etat','sans_mandat');
  -- Même code pour deux causes : l'identifiant déjà pris par un autre contenu, ou la page changée depuis la lecture.
  when sqlstate 'PT409' then
   return jsonb_build_object('etat',case when exists(select from prive.page_proposals x where x.id=p_envoi)
    then 'conflit_envoi' else 'a_relire' end);
  when sqlstate '23505' then return jsonb_build_object('etat','deja_en_attente');
  when sqlstate 'PT423' then return jsonb_build_object('etat','suspendu');
  when sqlstate '22023' then return jsonb_build_object('etat','saisie');
 end;
 if r.replayed and not public.school_membership_allows(p_site,'proposer_site') then
  return jsonb_build_object('etat','sans_mandat');
 end if;
 return jsonb_build_object('etat',case when r.replayed then 'rejouee' else 'envoyee' end,'proposition',r.proposal_id,
  'statut',r.status);
end $$;
revoke all on function identite.sites_horaires(text),identite.horaires_du_site(text,uuid),
 identite.proposer_horaires(text,uuid,uuid,jsonb,text[]) from public;
grant execute on function identite.sites_horaires(text),identite.horaires_du_site(text,uuid),
 identite.proposer_horaires(text,uuid,uuid,jsonb,text[]) to ntanova_comptes;
reset role;
