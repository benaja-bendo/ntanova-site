-- La copie est jetable. Même ici, ne laisser ni session ni proposition de cet exercice.
begin;
grant ntanova_comptes to postgres with set true;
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
