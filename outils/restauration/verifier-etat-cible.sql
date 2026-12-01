-- Dans la transaction de l'import, sous le même verrou que la préparation et la remise en service.
select pg_advisory_xact_lock(248, 1);

do $$
declare
  relation regclass;
  peuplee boolean;
begin
  if to_regclass('cible.identite') is null then
    raise exception 'Marqueur absent.' using errcode = 'P2481';
  end if;
  if (select count(*) from cible.identite) <> 1 or not exists (
    select 1 from cible.identite
    where nom = current_setting('reprise.cible') and jeton = current_setting('reprise.jeton')::uuid
  ) then
    raise exception 'Marqueur différent.' using errcode = 'P2481';
  end if;
  if to_regclass('reprise.restaurations') is not null then
    raise exception 'Une archive a déjà été importée dans cette cible.' using errcode = 'P2484';
  end if;
  if (select array_agg(version order by version) from supabase_migrations.schema_migrations)
      is distinct from (select array_agg(version order by version) from pg_temp.migrations_attendues) then
    raise exception 'Migrations différentes.' using errcode = 'P2482';
  end if;
  if exists (select 1 from auth.users) or exists (select 1 from storage.objects) then
    raise exception 'Cible déjà peuplée.' using errcode = 'P2483';
  end if;
  -- Seuls les référentiels et réglages par défaut alimentés par les migrations peuvent avoir des lignes.
  for relation in
    select c.oid::regclass
    from pg_class c join pg_namespace n on n.oid = c.relnamespace
    where c.relkind in ('r', 'p') and n.nspname in ('public', 'prive')
      and (n.nspname, c.relname) not in (
        ('public', 'arrondissements'), ('public', 'lots'), ('public', 'education_domains'),
        ('public', 'geo_divisions'), ('public', 'payout_rates'), ('prive', 'public_request_settings'),
        ('prive', 'reglages_securite'), ('prive', 'reglages_comptes'), ('prive', 'reglages_vitrine')
      )
  loop
    execute format('select exists (select 1 from %s)', relation) into peuplee;
    if peuplee then
      raise exception 'Cible déjà peuplée.' using errcode = 'P2483';
    end if;
  end loop;
end
$$;
