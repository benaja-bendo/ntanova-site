-- Retours d'essai du 02/12/2026 : Contact accepte désormais le contexte structuré (`contact_context`, 160 signes au plus) et la
-- fiche publiée concernée (`campus_id`). Le champ `message` garde ainsi intégralement ses 2 000 signes pour le texte écrit par la
-- personne, sans qu'un en-tête de contexte ne vienne les réduire ni provoquer un refus `trop_long`.

create or replace function prive.normalize_public_request(p_kind text, p_request jsonb) returns jsonb
language plpgsql stable set search_path = '' as $$
declare
  v_content jsonb := '{}';
  v_errors jsonb := '{}';
  v_champs text[] := '{}';
  f record;
  v jsonb;
  t text;
begin
  if p_request is null or jsonb_typeof(p_request) <> 'object' then
    return jsonb_build_object('content', '{}'::jsonb, 'errors', jsonb_build_object('request', 'illisible'));
  end if;
  for f in
    select s.field, s.form, s.max_length, p_kind = any (s.required_kinds) as required
    from (values
      -- champ, natures, forme, longueur, natures où il est requis
      ('origin',          '{contact,absente,erreur,retrait}'::text[], 'origin',    null, '{contact,absente,erreur,retrait}'::text[]),
      ('subject',         '{contact}',                                'subject',   null, '{}'),
      ('contact_context', '{contact}',                                'ligne',      160, '{}'),
      ('message',         '{contact}',                                'texte',     2000, '{contact}'),
      ('school_name',     '{absente,erreur,retrait}',                 'ligne',      120, '{absente}'),
      ('town',            '{absente}',                                'ligne',       80, '{absente}'),
      ('landmark',        '{absente}',                                'ligne',      160, '{}'),
      ('other_details',   '{absente}',                                'texte',      300, '{}'),
      ('levels',          '{absente}',                                'niveaux',   null, '{}'),
      ('is_from_school',  '{absente}',                                'booleen',   null, '{}'),
      ('campus_id',       '{contact,erreur,retrait}',                 'fiche',     null, '{}'),
      ('topic',           '{erreur}',                                 'topic',     null, '{erreur}'),
      ('correction',      '{erreur}',                                 'texte',     1000, '{erreur}'),
      ('knowledge',       '{erreur}',                                 'knowledge', null, '{}'),
      ('removal',         '{retrait}',                                'removal',   null, '{retrait}'),
      ('removal_details', '{retrait}',                                'texte',      500, '{}'),
      ('reply',           '{contact,absente,erreur,retrait}',         'reply',     null, '{contact,absente,erreur,retrait}'),
      ('contact',         '{contact,absente,erreur,retrait}',         'ligne',      254, '{}'),
      ('person_name',     '{contact,absente,erreur,retrait}',         'ligne',       80, '{}')
    ) as s(field, kinds, form, max_length, required_kinds)
    where p_kind = any (s.kinds)
  loop
    v_champs := v_champs || f.field;
    v := p_request -> f.field;
    t := null;
    if v is not null and jsonb_typeof(v) <> 'null' then
      if f.form = 'booleen' then
        if jsonb_typeof(v) = 'boolean' then
          v_content := v_content || jsonb_build_object(f.field, v);
        else
          v_errors := v_errors || jsonb_build_object(f.field, 'format');
        end if;
        continue;
      elsif f.form = 'niveaux' then
        if jsonb_typeof(v) <> 'array' or jsonb_array_length(v) > 6 then
          v_errors := v_errors || jsonb_build_object(f.field, 'format');
        elsif exists (select 1 from jsonb_array_elements(v) e
                      where jsonb_typeof(e) <> 'string' or not prive.public_request_in_list(e #>> '{}', 'level')) then
          v_errors := v_errors || jsonb_build_object(f.field, 'hors_liste');
        elsif jsonb_array_length(v) > 0 then
          v_content := v_content || jsonb_build_object(f.field,
            (select jsonb_agg(distinct e order by e) from jsonb_array_elements_text(v) e));
        end if;
        continue;
      elsif jsonb_typeof(v) <> 'string' then
        v_errors := v_errors || jsonb_build_object(f.field, 'format');
        continue;
      end if;
      t := prive.public_request_text(v #>> '{}', f.form <> 'texte');
    end if;
    if t is null then
      if f.required then v_errors := v_errors || jsonb_build_object(f.field, 'requis'); end if;
    elsif f.form in ('texte', 'ligne') then
      if char_length(t) > f.max_length then
        v_errors := v_errors || jsonb_build_object(f.field, 'trop_long');
      else
        v_content := v_content || jsonb_build_object(f.field, t);
      end if;
    elsif f.form = 'fiche' then
      if t ~ '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$' then
        v_content := v_content || jsonb_build_object(f.field, t);
      else
        v_errors := v_errors || jsonb_build_object(f.field, 'format');
      end if;
    elsif prive.public_request_in_list(t, f.form) then
      v_content := v_content || jsonb_build_object(f.field, t);
    else
      v_errors := v_errors || jsonb_build_object(f.field, 'hors_liste');
    end if;
  end loop;

  if exists (select 1 from jsonb_object_keys(p_request) k where k <> all (v_champs)) then
    v_errors := v_errors || jsonb_build_object('request', 'champ_inconnu');
  end if;
  -- Une fiche connue, ou son nom.
  if p_kind in ('erreur', 'retrait') and not (v_content ? 'campus_id' or v_content ? 'school_name' or v_errors ? 'campus_id' or v_errors ? 'school_name') then
    v_errors := v_errors || jsonb_build_object('school_name', 'requis');
  end if;
  -- Un retrait a toujours une réponse ; une coordonnée sans réponse demandée n'est pas gardée.
  if p_kind = 'retrait' and v_content ->> 'reply' = 'non' then
    v_errors := v_errors || jsonb_build_object('reply', 'requis');
  elsif v_content ->> 'reply' = 'non' then
    v_content := v_content - 'contact';
    v_errors := v_errors - 'contact';
  elsif v_content ->> 'reply' in ('whatsapp', 'email') and not v_errors ? 'contact' then
    if not v_content ? 'contact' then
      v_errors := v_errors || jsonb_build_object('contact', 'requis');
    elsif v_content ->> 'reply' = 'whatsapp' and v_content ->> 'contact' !~ '^[1-9][0-9]{7,14}$' then
      v_errors := v_errors || jsonb_build_object('contact', 'format');
    elsif v_content ->> 'reply' = 'email' and v_content ->> 'contact' !~ '^[^[:space:]@<>()",;:]+@[^[:space:]@<>()",;:.]+(\.[^[:space:]@<>()",;:.]+)*\.[^[:space:]@<>()",;:.]{2,}$' then
      v_errors := v_errors || jsonb_build_object('contact', 'format');
    end if;
  end if;
  if octet_length(v_content::text) > 8192 then
    v_errors := v_errors || jsonb_build_object('request', 'trop_long');
  end if;
  return jsonb_build_object('content', v_content, 'errors', v_errors);
end;
$$;
