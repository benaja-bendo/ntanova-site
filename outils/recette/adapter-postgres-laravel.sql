grant usage on schema public to ntanova_laravel_lecture;
grant select(id,institution_id,institution_name,kind,label,slug,public_number,division_slugs,division_names,latitude,longitude,shifts) on public.public_campuses to ntanova_laravel_lecture;
grant select(campus_id,cycle) on public.public_campus_cycles to ntanova_laravel_lecture;
grant select(campus_id,rhythms) on public.public_campus_programs to ntanova_laravel_lecture;
grant execute on function public.photo_role_is_public(text),public.school_name_core(text) to ntanova_laravel_lecture;

-- Ces fonctions sont privées. Le rôle web ne gère ni les facteurs ni les comptes d'autrui.
create function identite.identite_du_compte(p_compte uuid)
returns table(email text,google_sub text,prenom text) language sql stable set search_path='' as $$
 select c.courriel,c.google,nullif(split_part(p.display_name,' ',1),'')
 from identite.comptes c join public.profiles p on p.id=c.id where c.id=p_compte and c.actif
$$;
create function identite.adresse_confirmee(p_compte uuid) returns text language sql stable set search_path='' as $$
 select courriel from identite.comptes where id=p_compte and actif
$$;
create function identite.comptes_d_auth() returns table(account_id uuid,email text,created_at timestamptz,last_sign_in_at timestamptz)
language sql stable set search_path='' as $$
 select id,courriel,creation,derniere_connexion from identite.comptes where actif
$$;
create function identite.facteurs_totp_verifies(p_compte uuid) returns integer language sql stable set search_path='' as $$
 select count(*)::int from identite.facteurs where compte=p_compte
$$;
create function identite.effacer_facteurs_et_sessions(p_compte uuid) returns jsonb language plpgsql set search_path='' as $$
declare nb_sessions integer; nb_facteurs integer;
begin
 delete from identite.sessions where compte=p_compte;
 get diagnostics nb_sessions=row_count;
 delete from identite.facteurs where compte=p_compte;
 get diagnostics nb_facteurs=row_count;
 return jsonb_build_object('sessions',nb_sessions,'facteurs',nb_facteurs);
end $$;
create function identite.marquer_connexion() returns trigger language plpgsql security definer set search_path='' as $$
begin
 update identite.comptes set derniere_connexion=now() where id=new.compte and actif;
 if not found then raise insufficient_privilege; end if;
 return new;
end $$;
create trigger connexion after insert on identite.sessions for each row execute function identite.marquer_connexion();

-- Conserver les vérifications, signatures et journaux du schéma effectivement exporté.
-- Ne modifier que les appels à l'adaptateur et les noms des rôles dans ces huit corps.
do $$
declare f regprocedure;
begin
 foreach f in array array['prive.adresse_confirmee(uuid)'::regprocedure,'prive.comptes_d_auth()',
  'prive.exiger_aal2_admin(boolean,text)','prive.reinitialiser_double_verification(uuid,text)','public.apply_as_relay()']
 loop
   execute replace(pg_get_functiondef(f),'supabase_layer.','identite.');
 end loop;
 foreach f in array array['prive.proteger_contact_public()'::regprocedure,'prive.proteger_declaration_ecole()','prive.proteger_selection_photo()']
 loop
   execute replace(replace(pg_get_functiondef(f),'''anon''','''ntanova_visiteur'''),'''authenticated''','''ntanova_membre''');
 end loop;
end $$;
reset role;
-- ALTER ROLE conserve les OID référencés par les politiques de lignes.
alter role anon rename to ntanova_visiteur;
alter role authenticated rename to ntanova_membre;
revoke create,temporary on database comptes_laravel from ntanova_proprietaire;
