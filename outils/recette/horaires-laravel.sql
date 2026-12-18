-- Proposer les horaires d'un site depuis un mandat, retirer sa proposition, répondre à la question de NTanova (lot 19,
-- premières écritures du lot 09), copie autonome seulement.
-- Aucune fonction métier n'est réécrite : `my_proposable_sites`, `my_campus_page`, `my_page_proposals` et
-- `submit_page_proposal` (donc `prive.inserer_proposition`) gardent leurs contrôles, leurs verrous et leur journal. Le
-- rôle web n'obtient aucun droit sur les tables ni sur ces fonctions : il passe par des fonctions limitées à la
-- rubrique fixe « horaires », qui retrouvent le compte dans la session vivante (`identite.compte_verifie`), jamais dans un
-- paramètre. Le site, la base lue et l'identifiant d'envoi viennent de la page ; la base les recontrôle tous. Le retrait
-- reprend de même `withdraw_page_proposal` (verrous, version, idempotence et journal compris), la réponse
-- `answer_page_proposal`.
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
-- dernières propositions d'horaires de ce site (sans auteur : seulement « la vôtre » ou non ; leur version affichée,
-- que le retrait et la réponse renvoient). Leurs échanges avec NTanova viennent de `prive.dialogue_de`, servi par
-- `my_page_proposals` : qui parle (NTanova ou l'école), le genre, le texte et l'heure au Congo, sans identifiant de message
-- ni de personne. Le motif (`status_reason`) n'est rendu que pour un refus : pour une question, il répète le dialogue.
-- Un site hors mandat, inconnu ou retiré répond `sans_mandat`, sans rien dire de plus.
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
      'mienne',p.mine,'version',p.row_version,
      'echanges',(select coalesce(jsonb_agg(jsonb_build_object('auteur',m->>'auteur','genre',m->>'genre','texte',m->>'texte',
          'le',to_char((m->>'at')::timestamptz at time zone 'Africa/Brazzaville','YYYY-MM-DD'),
          'heure',to_char((m->>'at')::timestamptz at time zone 'Africa/Brazzaville','HH24:MI')) order by o),'[]'::jsonb)
        from jsonb_array_elements(p.messages) with ordinality as d(m,o)),
      'motif',case when p.status='refusee' then p.status_reason end)
     order by p.submitted_at desc,p.proposal_id),'[]'::jsonb)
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
 -- Un ancien envoi rejoué après son retrait (ou sa décision) ne rouvre rien et ne touche aucune autre proposition.
 if r.replayed and r.status not in ('envoyee','precision_demandee') then
  return jsonb_build_object('etat','envoi_clos','proposition',r.proposal_id,'statut',r.status);
 end if;
 return jsonb_build_object('etat',case when r.replayed then 'rejouee' else 'envoyee' end,'proposition',r.proposal_id,
  'statut',r.status);
end $$;

-- Retirer sa proposition ordinaire d'horaires, sur ce site, à la version affichée. Rend un état fermé. Avant l'appel
-- historique, seulement des lectures sans verrou sur des colonnes que la base interdit de changer (auteur, site, rubrique,
-- urgence) : `withdraw_page_proposal` garde ainsi l'ordre de verrouillage de la décision (site, puis proposition). Elle
-- relit le mandat vivant avant même de reconnaître un retrait déjà fait, et le journal s'écrit dans sa transaction.
create function identite.retirer_horaires(p_session text,p_site uuid,p_proposition uuid,p_version integer)
returns jsonb
language plpgsql security definer set search_path='' as $$
declare cible uuid; avant public.statut_proposition; apres public.statut_proposition;
begin
 cible:=identite.compte_verifie(p_session);
 if cible is null then return jsonb_build_object('etat','session'); end if;
 if p_site is null or p_proposition is null or p_version is null then return jsonb_build_object('etat','saisie'); end if;
 perform 1 from identite.comptes where id=cible for share;
 if identite.compte_verifie(p_session) is distinct from cible then return jsonb_build_object('etat','session'); end if;
 if not public.school_membership_allows(p_site,'proposer_site') then return jsonb_build_object('etat','sans_mandat'); end if;
 -- Autrui, une autre rubrique, une urgence, un autre site ou un identifiant inconnu : la même réponse, sans rien dire.
 select x.status into avant from prive.page_proposals x
  where x.id=p_proposition and x.author_id=cible and x.campus_id=p_site and x.rubric='horaires' and not x.is_urgent;
 if not found then return jsonb_build_object('etat','introuvable'); end if;
 begin
  apres:=public.withdraw_page_proposal(p_proposition,p_version);
 exception
  when sqlstate '42501' then return jsonb_build_object('etat','sans_mandat');
  when sqlstate 'PT404' then return jsonb_build_object('etat','introuvable');
  -- Même code pour deux causes : NTanova a tranché, ou la proposition a changé depuis la lecture.
  when sqlstate 'PT409' then
   return jsonb_build_object('etat',case when (select x.status from prive.page_proposals x where x.id=p_proposition)
    in ('envoyee','precision_demandee') then 'a_relire' else 'deja_traitee' end);
 end;
 return jsonb_build_object('etat','retiree','proposition',p_proposition,'rejoue',avant='retiree');
end $$;
-- Répondre au nom de l'école à la question de NTanova sur une proposition ordinaire d'horaires de ce site, à la version
-- affichée, sous l'identifiant de réponse tiré par la page. Pas seulement l'auteur : toute personne au mandat actif pour
-- proposer sur ce site (règle d'Astro, `peutRepondre`) ; le retrait, lui, reste à l'auteur. Rend un état fermé. Avant
-- l'appel historique, seulement une lecture sans verrou de colonnes que la base interdit de changer (site, rubrique,
-- urgence) : `answer_page_proposal` garde son ordre de verrous (site partagé par le mandat, puis proposition), relit le
-- mandat avant de reconnaître une réponse déjà reçue, contrôle le texte (3 à 1 000 caractères après nettoyage), la
-- version et l'état, écrit le message et repasse la proposition à `envoyee` ; le journal s'écrit dans sa transaction.
-- Un rejeu rend l'état du moment : une nouvelle question posée depuis reste à traiter.
create function identite.repondre_horaires(p_session text,p_site uuid,p_proposition uuid,p_version integer,p_reponse uuid,
 p_texte text)
returns jsonb
language plpgsql security definer set search_path='' as $$
declare cible uuid; r record; maintenant public.statut_proposition;
begin
 cible:=identite.compte_verifie(p_session);
 if cible is null then return jsonb_build_object('etat','session'); end if;
 if p_site is null or p_proposition is null or p_version is null or p_reponse is null or p_texte is null then
  return jsonb_build_object('etat','saisie');
 end if;
 perform 1 from identite.comptes where id=cible for share;
 if identite.compte_verifie(p_session) is distinct from cible then return jsonb_build_object('etat','session'); end if;
 if not public.school_membership_allows(p_site,'proposer_site') then return jsonb_build_object('etat','sans_mandat'); end if;
 -- Une autre rubrique, une urgence, un autre site ou un identifiant inconnu : la même réponse, sans rien dire.
 perform from prive.page_proposals x
  where x.id=p_proposition and x.campus_id=p_site and x.rubric='horaires' and not x.is_urgent;
 if not found then return jsonb_build_object('etat','introuvable'); end if;
 begin
  select * into strict r from public.answer_page_proposal(p_proposition,p_version,p_reponse,p_texte);
 exception
  when sqlstate '42501' then return jsonb_build_object('etat','sans_mandat');
  when sqlstate 'PT404' then return jsonb_build_object('etat','introuvable');
  when sqlstate '22023' then return jsonb_build_object('etat','saisie');
  -- Un même code pour plusieurs causes, relues après coup : l'identifiant de réponse déjà pris (autre texte, autre
  -- personne ou autre proposition), une question changée depuis la lecture, une réponse déjà partie, une proposition
  -- retirée ou tranchée.
  when sqlstate 'PT409' then
   if exists(select from prive.page_proposal_messages m where m.id=p_reponse) then
    return jsonb_build_object('etat','conflit_reponse');
   end if;
   maintenant:=(select x.status from prive.page_proposals x where x.id=p_proposition);
   return jsonb_build_object('etat',case when maintenant='precision_demandee' then 'a_relire'
    when maintenant in ('envoyee','a_reverifier') then 'deja_repondue' else 'deja_traitee' end);
 end;
 if r.replayed then return jsonb_build_object('etat','rejouee','statut',r.status); end if;
 return jsonb_build_object('etat','repondue','statut',r.status);
end $$;
revoke all on function identite.sites_horaires(text),identite.horaires_du_site(text,uuid),
 identite.proposer_horaires(text,uuid,uuid,jsonb,text[]),identite.retirer_horaires(text,uuid,uuid,integer),
 identite.repondre_horaires(text,uuid,uuid,integer,uuid,text) from public;
grant execute on function identite.sites_horaires(text),identite.horaires_du_site(text,uuid),
 identite.proposer_horaires(text,uuid,uuid,jsonb,text[]),identite.retirer_horaires(text,uuid,uuid,integer),
 identite.repondre_horaires(text,uuid,uuid,integer,uuid,text) to ntanova_comptes;
reset role;
