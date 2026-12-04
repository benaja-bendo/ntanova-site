-- Lot 3 SaaS (`20261206100000`), revue de la PR 274 : le contenu des équipements qu'une construction publie correspond
-- EXACTEMENT à la révision qu'elle annonce (`data-revision-equipements`). La construction lit les deux dans une seule ligne
-- de `public_campuses` (`facts_revision`, `facts`), donc au même instant : jamais le contenu d'une lecture avec la révision
-- d'une autre. Ce test échoue dès que le contenu servi et la révision annoncée divergent. Établissements fictifs.

begin;
create extension if not exists pgtap with schema extensions;
select plan(8);

select public.register_account('00000000-0000-4000-8000-0000000009d1', 'Ada');
insert into prive.admins (id) values ('00000000-0000-4000-8000-0000000009d1');
insert into public.institutions (id, name, kind) values ('a9000000-0000-4000-8000-000000000001', '[Exemple] École du Port', 'privee');
insert into public.campuses (id, institution_id, slug, division_id, origin, label, publication)
select v.id::uuid, 'a9000000-0000-4000-8000-000000000001', v.slug, d.id, 'admin', v.label, v.pub
from (values
  ('b9000000-0000-4000-8000-000000000011', 'essai9-port', null, 'publiee'),
  ('b9000000-0000-4000-8000-000000000012', 'essai9-port-vide', 'Sans équipement', 'publiee'),
  ('b9000000-0000-4000-8000-000000000013', 'essai9-port-annexe', 'Annexe', 'brouillon')
) v(id, slug, label, pub)
cross join (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie') d;

create function pg_temp.s(p int) returns uuid language sql immutable as $$ select ('b9000000-0000-4000-8000-0000000000' || p)::uuid $$;
create function pg_temp.admin() returns void language sql as $$
  select set_config('request.jwt.claims', '{"sub":"00000000-0000-4000-8000-0000000009d1","role":"authenticated"}', true);
$$;
create function pg_temp.suite(p_campus uuid) returns void language sql as $$
  select set_config('ntanova.revision_equipements_' || replace(p_campus::text, '-', ''), '', true);
$$;
-- Le contenu d'une révision, tel qu'elle l'a gardé (droits du propriétaire).
create function pg_temp.contenu(p_revision uuid) returns jsonb language sql security definer as $$
  select facts from prive.revisions_equipements where revision = p_revision;
$$;
-- Chaque site publié : ce qu'une construction lit (droits d'un visiteur) correspond-il à la révision annoncée ?
create function pg_temp.divergences() returns text language sql as $$
  select coalesce(string_agg(pc.slug::text, ',' order by pc.slug), '')
  from public.public_campuses pc
  where pc.facts is distinct from coalesce(pg_temp.contenu(pc.facts_revision), '[]'::jsonb);
$$;

set local role anon;
select is(pg_temp.divergences(), '', 'Au départ, chaque site publié sert le contenu de la révision qu''il annonce');
reset role;

set local role authenticated;
select pg_temp.admin();
select public.set_school_fact(pg_temp.s(11), null, 'cantine', null, 'absent', 'ecole', '2026-11-12', 'Repas apportés');
select public.set_school_fact(pg_temp.s(11), null, 'cloture', null, 'present', 'terrain', '2026-11-10', null);
select public.set_school_fact(pg_temp.s(13), null, 'eau', null, 'present', 'ecole', '2026-11-12', null);
reset role;
set local role anon;
select is(pg_temp.divergences(), '', 'Après une saisie : le contenu et sa révision vont ensemble');
select is((select jsonb_array_length(facts) from public.public_campuses where id = pg_temp.s(11)), 2,
  'La construction lit les équipements dans la ligne du site');
select is((select facts from public.public_campuses where id = pg_temp.s(12)), '[]'::jsonb,
  'Un site sans équipement sert une liste vide, avec sa révision');
select is((select count(*)::int from public.public_campuses where id = pg_temp.s(13)), 0, 'Rien d''un site non publié');
reset role;

-- Une autre transaction change la cantine : nouvelle révision, nouveau contenu, ensemble.
select pg_temp.suite(pg_temp.s(11));
select set_config('essai.avant', (select facts_revision::text from public.public_campuses where id = pg_temp.s(11)), true);
set local role authenticated;
select pg_temp.admin();
select public.set_school_fact(pg_temp.s(11), (select id from public.campus_facts where campus_id = pg_temp.s(11) and key = 'cantine'),
                              'cantine', null, 'present', 'ecole', '2026-11-20', null);
reset role;
set local role anon;
select isnt((select facts_revision::text from public.public_campuses where id = pg_temp.s(11)), current_setting('essai.avant'),
  'Le contenu change : la révision annoncée aussi');
select is(pg_temp.divergences(), '', 'Et le contenu servi est celui de la nouvelle révision');
reset role;
select is(to_regclass('public.public_campus_facts'), null,
  'Plus de seconde lecture des équipements publiés : une construction ne peut pas les lire à un autre instant');

select * from finish();
rollback;
