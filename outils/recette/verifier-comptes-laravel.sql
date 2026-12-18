-- La copie est jetable. Même ici, ne laisser ni session ni proposition de cet exercice.
begin;
do $$
declare
  rose uuid := 'c7000000-0000-4000-8000-0000000000a3';
  palmiers uuid := 'b7000000-0000-4000-8000-000000000011';
  autre uuid;
  jeton text := gen_random_uuid()::text;

  resultat text;
begin
  if to_regnamespace('auth') is not null or has_schema_privilege('ntanova_comptes','prive','usage')
    or has_schema_privilege('ntanova_comptes','public','usage') or not prive.aal2_exige()
  then raise exception 'La copie doit rester isolée avec double facteur obligatoire'; end if;

  insert into identite.sessions(empreinte,compte) values (jeton,rose);
  set local role ntanova_comptes;
  resultat := identite.essayer_horaire(jeton,palmiers);
  if resultat is distinct from 'envoyee' then raise exception 'Proposition refusée'; end if;
  foreach autre in array array['b7000000-0000-4000-8000-000000000021'::uuid,'b7000000-0000-4000-8000-000000000031'::uuid] loop
    begin
      perform identite.essayer_horaire(jeton,autre);
      raise exception 'Écriture hors mandat';
    exception when insufficient_privilege then null;
    end;
  end loop;
  reset role;
  update identite.comptes set actif=false where id=rose;
  set local role ntanova_comptes;
  if identite.acces(jeton) is not null then raise exception 'Session encore reconnue'; end if;
end $$;
rollback;
-- Cet outil de preuve ne fait pas partie de la surface utilisable par le serveur.
drop function identite.essayer_horaire(text,uuid);

-- Aucun rôle hérité, serveur Auth, JWT, ni accès direct du compte web aux secrets de maintenance.
begin;
do $$
declare ada uuid := 'c7000000-0000-4000-8000-0000000000a1'; bilan jsonb;
begin
 if exists(select from pg_roles where rolname in ('anon','authenticated','service_role') or rolname like 'supabase%')
 or exists(select from pg_namespace where nspname in ('auth','storage','supabase_layer'))
 or exists(select from pg_proc where pronamespace in ('prive'::regnamespace,'public'::regnamespace,'identite'::regnamespace)
     and prosrc ~ 'supabase_layer[.]|request[.]jwt|auth[.]users')
 or (select count(*) from pg_policy)<>54
 or has_function_privilege('ntanova_comptes','identite.effacer_facteurs_et_sessions(uuid)','execute')
 or has_function_privilege('ntanova_comptes','identite.comptes_d_auth()','execute')
 then raise exception 'Dépendance résiduelle ou privilèges incorrects'; end if;
 if (select count(*) from prive.comptes_d_auth())<>6 or (select count(*) from identite.facteurs)<>2
 or exists(select from identite.comptes c left join public.profiles p on p.id=c.id where p.id is null)
 or (select email from prive.adresse_confirmee(ada)) is distinct from 'ada@recette.invalid'
 then raise exception 'Identités incomplètes'; end if;
 perform prive.exiger_aal2_admin(true,'Recette fictive');
 insert into identite.sessions(empreinte,compte) values (gen_random_uuid()::text,ada);
 bilan:=prive.reinitialiser_double_verification(ada,'Recette fictive');
 if bilan <> '{"facteurs":2,"sessions":1}'::jsonb then raise exception 'Réinitialisation incomplète'; end if;
 begin
   perform prive.exiger_aal2_admin(true,'Recette fictive après retrait');
   raise exception 'Deux appareils manquants non détectés';
 exception when sqlstate '55000' then null;
 end;
end $$;
rollback;

-- Vérifier les délais sans attendre ni toucher à l’horloge du poste.
begin;
do $$
declare cible uuid; adresse text:='nina@recette.invalid'; session_test text:=gen_random_uuid()::text;
begin
 select id into strict cible from identite.comptes where courriel=adresse;
 if not identite.demander_code(adresse,'preuve-fictive') then raise exception 'Code non créé'; end if;
 update identite.recuperations set demandee=now()-interval '16 minutes' where compte=cible;
 if identite.changer_mot_de_passe(adresse,'preuve-fictive','interdit') then raise exception 'Code expiré accepté'; end if;
 insert into identite.sessions(empreinte,compte,preuve_le) values(session_test,cible,now()-interval '6 minutes');
 if identite.modifier_appareil(session_test,null,'Tardif','fictif',1,'cle') then raise exception 'Preuve trop ancienne'; end if;
 update identite.comptes set google='google-seul-fictif',empreinte=null where id=cible;
 if identite.demander_code(adresse,'google') then raise exception 'Mot de passe créé pour Google seul'; end if;
 if has_function_privilege('ntanova_laravel_lecture','identite.demander_code(text,text)','execute')
   or has_table_privilege('ntanova_comptes','identite.recuperations','select')
   or has_column_privilege('ntanova_comptes','identite.comptes','empreinte','update')
   or has_column_privilege('ntanova_comptes','identite.sessions','empreinte','insert')
 then raise exception 'Droits de récupération trop larges'; end if;
end $$;
rollback;
