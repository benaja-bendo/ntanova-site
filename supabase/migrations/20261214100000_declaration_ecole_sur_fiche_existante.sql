-- Déclaration de l'école sur une fiche qui existe déjà (11/12/2026).
--
-- Constat : « Déclarée par l'école » ne se posait qu'à la création (`create_school_declaration`) ; le garde-fou
-- `prive.proteger_declaration_ecole` refuse toute écriture directe de `origin = 'school'` ou de `school_declared_on`. Une fiche
-- ajoutée par NTanova (« Ajoutée par NTanova ») ou importée, dont la direction transmet ensuite ses informations, n'avait donc
-- aucun geste pour porter la mention : il fallait la recréer.
--
-- `record_school_declaration` pose cette mention sur une fiche existante, avec les mêmes exigences que la création : session
-- administrateur, date réelle et non future (jour du Congo), transmission explicite par l'école. Elle ne publie rien, ne touche ni
-- `verified_on` ni `surveyed_at` : « Confirmée par la direction » garde sa règle (relevé accepté ET accord daté), « Vue sur place »
-- se lit sur le relevé. Une fiche relevée par un relais (`origin = 'field'`) n'est pas convertie : son origine terrain reste
-- l'origine, et la convertir effacerait ce que le paiement et les statistiques en lisent. Une fiche déjà déclarée ne se déclare
-- pas une seconde fois : la date de la preuve ne se réécrit pas. L'historique privé `prive.school_declarations` reçoit la trace.

create function public.record_school_declaration(p_campus uuid, p_declared_on date, p_confirmed boolean)
returns void
language plpgsql security definer set search_path = '' as $$
declare
  v_origin text;
begin
  perform public.exiger_admin_session();
  if p_confirmed is distinct from true or p_declared_on is null
    or p_declared_on > (current_timestamp at time zone 'Africa/Brazzaville')::date then
    raise exception 'Date réelle et transmission par l’école pour publication requises.' using errcode = '22023';
  end if;
  select c.origin::text into v_origin from public.campuses c where c.id = p_campus for update;
  if not found then
    raise exception 'Campus introuvable.' using errcode = 'P0002';
  end if;
  if v_origin = 'school' then
    raise exception 'Cette fiche est déjà déclarée par l’école : la date de la déclaration ne se réécrit pas.' using errcode = '22023';
  end if;
  if v_origin not in ('admin', 'import') then
    raise exception 'Cette fiche vient d’un relevé de relais : son origine reste « relevée », la déclaration de l’école ne la remplace pas.' using errcode = '22023';
  end if;
  update public.campuses set origin = 'school', school_declared_on = p_declared_on where id = p_campus;
  insert into prive.school_declarations (campus_id, declared_on, recorded_by)
  values (p_campus, p_declared_on, public.current_user_id());
end;
$$;

revoke all on function public.record_school_declaration(uuid, date, boolean) from public, anon, authenticated, service_role;
grant execute on function public.record_school_declaration(uuid, date, boolean) to authenticated;
