-- Uniquement dans la base de recette autonome. Aucune permission générale de modification des comptes.
set role ntanova_proprietaire;
create table identite.recuperations (
 compte uuid primary key references identite.comptes on delete cascade,
 preuve text not null unique, demandee timestamptz not null default clock_timestamp()
);
alter table identite.sessions add column preuve_le timestamptz not null default clock_timestamp();

-- Le formulaire montre uniquement les choix disponibles. L’écriture les vérifie de nouveau.
create or replace view identite.ouvertes as
 select s.empreinte,s.compte,c.courriel,p.display_name,s.facteur,s.via_google,
   s.preuve_le>statement_timestamp()-interval '5 minutes' as recente,
   case when exists(select from prive.admins a where a.id=c.id) then 2 else 1 end as minimum
 from identite.sessions s join identite.comptes c on c.id=s.compte
 join public.profiles p on p.id=c.id where c.actif and s.expiration>now();

create function identite.dater_preuve() returns trigger language plpgsql set search_path='' as $$
begin
 new.preuve_le:=clock_timestamp();
 return new;
end $$;
create trigger preuve before update of facteur on identite.sessions
 for each row execute function identite.dater_preuve();

-- Sérialiser connexion, réinitialisation et modification des appareils par compte.
create function identite.ouvrir(p_id uuid,p_preuve text,p_google boolean,p_session text)
returns boolean language plpgsql security definer set search_path='' as $$
begin
 perform 1 from identite.comptes where id=p_id and actif
  and (case when p_google then google else empreinte end)=p_preuve for update;
 if not found then return false; end if;
 insert into identite.sessions(empreinte,compte,via_google) values(p_session,p_id,p_google);
 return true;
end $$;
revoke insert(empreinte,compte,via_google) on identite.sessions from ntanova_comptes;

create function identite.demander_code(p_courriel text,p_preuve text)
returns boolean language plpgsql security definer set search_path='' as $$
declare cible uuid;
begin
 select id into cible from identite.comptes where actif and courriel=p_courriel and empreinte is not null for update;
 if not found then return false; end if;
 insert into identite.recuperations(compte,preuve) values(cible,p_preuve)
 on conflict(compte) do update set preuve=excluded.preuve,demandee=excluded.demandee
 where identite.recuperations.demandee < clock_timestamp()-interval '1 minute';
 return found;
end $$;

create function identite.changer_mot_de_passe(p_courriel text,p_preuve text,p_nouveau text)
returns boolean language plpgsql security definer set search_path='' as $$
declare cible uuid;
begin
 select id into cible from identite.comptes where actif and courriel=p_courriel and empreinte is not null for update;
 if not found then return false; end if;
 delete from identite.recuperations where compte=cible and preuve=p_preuve
   and demandee>clock_timestamp()-interval '15 minutes';
 if not found then return false; end if;
 update identite.comptes set empreinte=p_nouveau where id=cible;
 delete from identite.sessions where compte=cible;
 return true;
end $$;

-- Une modification exige une session récente et, si un appareil existe,
-- une preuve obtenue avec un appareil conservé. Aucune étape intermédiaire à un seul appareil pour un admin.
create function identite.modifier_appareil(p_session text,p_ancien uuid,p_nom text,p_secret text,p_pas bigint,p_cle text)
returns boolean language plpgsql security definer set search_path='' as $$
declare cible uuid; appareil uuid; admin boolean; nombre int;
begin
 select c.id into cible from identite.comptes c join identite.sessions s on s.compte=c.id
 where s.empreinte=p_session and c.actif for update of c;
 if not found then return false; end if;
 select facteur into appareil from identite.sessions where empreinte=p_session and compte=cible
   and expiration>clock_timestamp() and preuve_le>clock_timestamp()-interval '5 minutes' for update;
 if not found then return false; end if;
 select count(*) into nombre from identite.facteurs where compte=cible;
 admin:=exists(select from prive.admins where id=cible);
 if (nombre>0 or admin) and appareil is null then return false; end if;
 if p_ancien is not null then
   if p_ancien=appareil or not exists(select from identite.facteurs where id=p_ancien and compte=cible)
     then return false; end if;
   nombre:=nombre-1;
 end if;
 if p_secret is not null then
   if p_pas is null or p_nom is null or length(btrim(p_nom)) not between 1 and 50
      or exists(select from identite.facteurs where compte=cible and id is distinct from p_ancien and lower(nom)=lower(btrim(p_nom)))
     then return false; end if;
   nombre:=nombre+1;
 elsif p_ancien is null then return false;
 end if;
 if nombre>3 or (admin and nombre<2) then return false; end if;
 delete from identite.facteurs where id=p_ancien and compte=cible;
 if p_secret is not null then
  insert into identite.facteurs(id,compte,nom,secret,dernier)
   values(gen_random_uuid(),cible,btrim(p_nom),extensions.pgp_sym_encrypt(p_secret,p_cle),p_pas);
 end if;
 delete from identite.sessions where compte=cible;
 delete from identite.recuperations where compte=cible;
 return true;
end $$;
revoke execute on function identite.ouvrir(uuid,text,boolean,text),identite.demander_code(text,text),
 identite.changer_mot_de_passe(text,text,text),identite.modifier_appareil(text,uuid,text,text,bigint,text) from public;
grant execute on function identite.ouvrir(uuid,text,boolean,text),identite.demander_code(text,text),
 identite.changer_mot_de_passe(text,text,text),identite.modifier_appareil(text,uuid,text,text,bigint,text) to ntanova_comptes;
reset role;
