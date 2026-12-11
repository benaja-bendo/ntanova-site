-- La fiche déclarée par l'école se passe du relais (décision du fondateur, 11/12/2026, piste A). Deux règles, deux fonctions
-- remplacées, aucune donnée touchée :
--
-- 1. La visite sur place n'est plus un manque pour une fiche déclarée par l'école. Quand l'école transmet elle-même ses
--    informations, « un relais devrait passer » n'est pas une information qui manque : le manque restait rouge dans
--    « À compléter » et la fiche ne pouvait jamais se dire complète. Il reste pour les fiches ajoutées par NTanova. L'épingle
--    de la carte ne change pas : elle reste en tirets tant qu'aucun relais n'est passé et que la direction n'a pas confirmé.
-- 2. « Confirmée par la direction » ne demande plus un relevé accepté quand l'école a déclaré sa fiche (`origin = 'school'`,
--    `school_declared_on`) : l'accord daté de la direction reste exigé, avec sa fonction, son canal et sa date. Une fiche
--    ni relevée ni déclarée garde la règle d'avant : le badge ne s'achète pas.
--
-- Rien n'est publié par ces fonctions ; elles ne touchent ni `surveyed_at` ni `position`.

create or replace function prive.campus_gaps_for(p_campus uuid)
returns table (topic text, detail text, who_can text[], requested_on date, requested_to text, request_id uuid)
language sql stable security definer set search_path = '' as $$
  with c as (
    select k.id, k.institution_id, k.public_phone, k.surveyed_at, k.verification_state, k.origin, i.kind
    from public.campuses k join public.institutions i on i.id = k.institution_id
    where k.id = p_campus
  ),
  calcules as (
    select 'logo'::text as topic, array['ecole'] as who_can from c
    where not exists (select 1 from public.campus_media m where m.institution_id = c.institution_id and m.kind = 'logo')
    union all
    select 'photos', array['relais', 'ecole'] from c
    where not exists (select 1 from public.campus_media m where m.campus_id = c.id and m.is_public)
      and not exists (select 1 from public.public_campus_photos p where p.campus_id = c.id)
    union all
    select 'frais', array['ecole', 'relais'] from c
    where not exists (select 1 from public.campus_fees f where f.campus_id = c.id)
    union all
    select 'contact', array['ecole'] from c where c.public_phone is null
    union all
    -- ni passage d'un relais ni confirmation de la direction : l'épingle reste en tirets tant qu'un relais n'y est pas allé.
    -- Une fiche déclarée par l'école n'a pas à attendre ce passage : elle n'est plus ajoutée par NTanova (11/12).
    select 'visite', array['relais'] from c
    where c.surveyed_at is null and c.verification_state <> 'verifiee' and c.origin <> 'school'
    union all
    select 'agrement', array['ecole'] from c
    where c.kind in ('privee', 'confessionnelle')
      and not exists (select 1 from public.campus_accreditations a where a.campus_id = c.id and a.program_id is null)
  ),
  ouvertes as (
    select distinct on (r.topic, coalesce(r.detail, '')) r.id, r.topic::text as topic, r.detail, r.asked_on, r.asked_to::text as asked_to
    from public.campus_requests r
    where r.campus_id = p_campus and r.state = 'ouverte'
    order by r.topic, coalesce(r.detail, ''), r.asked_on desc
  )
  select k.topic, o.detail, k.who_can, o.asked_on, o.asked_to, o.id
  from calcules k left join ouvertes o on o.topic = k.topic and o.detail is null
  union all
  -- ce qu'aucun calcul ne voit (une ligne illisible, un sujet précisé) : la demande ouverte suffit
  select o.topic, o.detail, array[o.asked_to], o.asked_on, o.asked_to, o.id
  from ouvertes o
  where o.detail is not null or not exists (select 1 from calcules k where k.topic = o.topic)
$$;

create or replace function public.record_verification(
  p_campus uuid, p_agreed_on date, p_role public.fonction_direction,
  p_channel text default 'whatsapp', p_note text default null
) returns void
language plpgsql security definer set search_path = '' as $$
begin
  perform public.exiger_admin_session();
  if p_agreed_on is null or p_agreed_on > current_date then
    raise exception 'Il faut la date de l''accord de la direction, pas dans le futur.' using errcode = '22023';
  end if;
  -- Un relevé accepté, ou une déclaration de l'école : le badge « Vérifié » exige l'une des deux, plus l'accord daté.
  if not exists (
    select 1 from public.field_submissions s
    where s.campus_id = p_campus and s.status = 'accepte' and s.kind <> 'correction'
  ) and not exists (
    select 1 from public.campuses c
    where c.id = p_campus and c.origin = 'school' and c.school_declared_on is not null
  ) then
    raise exception 'Aucun relais n''a constaté ce campus sur place et l''école ne l''a pas déclaré : le badge « Vérifié » exige l''un des deux, avec l''accord daté de la direction.' using errcode = '22023';
  end if;
  insert into prive.verification_agreements (campus_id, agreed_on, agreed_role, channel, note, recorded_by)
  values (p_campus, p_agreed_on, p_role, coalesce(p_channel, 'whatsapp'), p_note, (select public.current_user_id()));
  update public.campuses c set verification_state = 'verifiee', verified_on = p_agreed_on, verified_role = p_role
  where c.id = p_campus;
  if not found then
    raise exception 'Campus introuvable.' using errcode = 'P0002';
  end if;
end;
$$;
