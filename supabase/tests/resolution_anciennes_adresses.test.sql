-- Ticket 316 (lot 3b, V4) : résolution SQL durable des anciennes adresses d'écoles (F4, F5, B1, B2, B3).
-- Vérifie : non-réattribution après retrait (circuit normal, insertion directe avant migration sans published_at, période sans
-- revendication), fusions multi-renommages d'écoles publiées, fusion administrative d'un brouillon/prête jamais publié sans
-- redirection ni exposition publique, école prête jamais publiée, corbeille depuis brouillon vs publiée, retrait puis
-- rétablissement de la cible, chaînes de fusions bloquées, homonymes dans des divisions différentes, garde `delete_division`,
-- et droits stricts pour `anon`, `authenticated` et `service_role`.

begin;
create extension if not exists pgtap with schema extensions;
select plan(52);

insert into prive.admins (id) values ('00000000-0000-4000-8000-0000000000e1');
select set_config('request.jwt.claims', '{"sub":"00000000-0000-4000-8000-0000000000e1","role":"authenticated"}', true);

-- Mise en place des divisions et écoles fictives --------------------------------------------------------------------------
do $$
declare
  v_tt uuid;
  v_ng uuid;
  v_pp uuid;
  v_q1 uuid := '81000000-0000-4000-8000-000000000001';
  v_q2 uuid := '81000000-0000-4000-8000-000000000002';
  v_i uuid := '82000000-0000-4000-8000-000000000001';
begin
  select id into v_tt from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie';
  select id into v_ng from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.ngoyo';
  select id into v_pp from public.geo_divisions where path::text = 'congo.brazzaville.brazzaville.poto_poto';

  insert into public.geo_divisions (id, parent_id, level, kind, country_code, name, slug, source) values
    (v_q1, v_tt, 4, 'quarter', 'CG', '[Quartier Un]', 'test-q1', 'test'),
    (v_q2, v_tt, 4, 'quarter', 'CG', '[Quartier Deux]', 'test-q2', 'test');

  insert into public.institutions (id, name) values (v_i, '[Institution Test Adresses]');

  -- c4 : publiée (insertion directe `publiee` sans published_at -> horodatée par le déclencheur), renommée deux fois
  insert into public.campuses (id, institution_id, slug, division_id, publication, origin)
  values ('83000000-0000-4000-8000-000000000004', v_i, 'ancien-nom-libre', v_tt, 'publiee', 'admin');
  update public.campuses set slug = 'ecole-rang-06' where id = '83000000-0000-4000-8000-000000000004';
  update public.campuses set slug = 'ecole-rang-04' where id = '83000000-0000-4000-8000-000000000004';

  -- c5 : publiée par le circuit normal (`prete` -> `publish_campus`), renommée puis retirée
  insert into public.campuses (id, institution_id, slug, division_id, publication, origin)
  values ('83000000-0000-4000-8000-000000000005', v_i, 'circuit-normal-ancien', v_tt, 'prete', 'admin');
  perform public.publish_campus('83000000-0000-4000-8000-000000000005');
  update public.campuses set slug = 'circuit-normal-final' where id = '83000000-0000-4000-8000-000000000005';
  perform public.retire_campus('83000000-0000-4000-8000-000000000005', 'fermeture', 'retrait circuit normal');
  -- c5b : reprend l'ancien nom de c5
  insert into public.campuses (id, institution_id, slug, division_id, publication, origin)
  values ('83000000-0000-4000-8000-000000000055', v_i, 'circuit-normal-ancien', v_tt, 'publiee', 'admin');

  -- c6 : porte `ecole-rang-06` dans Tié-Tié (collision avec l'ancien nom de c4)
  insert into public.campuses (id, institution_id, slug, division_id, publication, origin)
  values ('83000000-0000-4000-8000-000000000006', v_i, 'ecole-rang-06', v_tt, 'publiee', 'admin');

  -- c7 : portera `ancien-nom-libre` après le retrait de c4
  insert into public.campuses (id, institution_id, slug, division_id, publication, origin)
  values ('83000000-0000-4000-8000-000000000007', v_i, 'ecole-rang-07', v_tt, 'publiee', 'admin');

  -- c13 : publiée (circuit normal), renommée deux fois et déplacée de test-q1 vers Tié-Tié, puis fusionnée dans c14
  insert into public.campuses (id, institution_id, slug, division_id, publication, origin)
  values ('83000000-0000-4000-8000-000000000013', v_i, 'rang-site-1', v_q1, 'prete', 'admin');
  perform public.publish_campus('83000000-0000-4000-8000-000000000013');
  update public.campuses set slug = 'rang-site-2', division_id = v_tt where id = '83000000-0000-4000-8000-000000000013';
  update public.campuses set slug = 'ecole-rang-13' where id = '83000000-0000-4000-8000-000000000013';

  -- c14 : cible de la fusion de c13
  insert into public.campuses (id, institution_id, slug, division_id, publication, origin)
  values ('83000000-0000-4000-8000-000000000014', v_i, 'ecole-rang-14', v_tt, 'publiee', 'admin');

  -- c15 : pour tester une chaîne de fusion c13 -> c14 -> c15
  insert into public.campuses (id, institution_id, slug, division_id, publication, origin)
  values ('83000000-0000-4000-8000-000000000015', v_i, 'ecole-rang-15', v_tt, 'publiee', 'admin');

  -- Homonymes dans des divisions différentes : Tié-Tié vs Poto-Poto, et Tié-Tié vs sous-quartier test-q2
  insert into public.campuses (id, institution_id, slug, division_id, publication, origin) values
    ('83000000-0000-4000-8000-000000000021', v_i, 'homonyme-ville', v_tt, 'publiee', 'admin'),
    ('83000000-0000-4000-8000-000000000022', v_i, 'homonyme-ville', v_pp, 'publiee', 'admin'),
    ('83000000-0000-4000-8000-000000000023', v_i, 'homonyme-arrond', v_tt, 'publiee', 'admin'),
    ('83000000-0000-4000-8000-000000000024', v_i, 'homonyme-arrond', v_q2, 'publiee', 'admin');

  -- Brouillon jamais publié renommé avant publication : ne doit pas polluer `campus_former_addresses`
  insert into public.campuses (id, institution_id, slug, division_id, publication, origin)
  values ('83000000-0000-4000-8000-000000000030', v_i, 'typo-brouillon', v_tt, 'brouillon', 'admin');
  update public.campuses set slug = 'nom-final-brouillon' where id = '83000000-0000-4000-8000-000000000030';
  -- Fiche prête jamais publiée portant le même slug dans un sous-quartier : ne bloque pas une école publiée et ne publie rien
  insert into public.campuses (id, institution_id, slug, division_id, publication, origin)
  values ('83000000-0000-4000-8000-000000000031', v_i, 'homonyme-ville', v_q2, 'prete', 'admin');
  -- Fiche prête jamais publiée sous un slug propre : aucune exposition
  insert into public.campuses (id, institution_id, slug, division_id, publication, origin)
  values ('83000000-0000-4000-8000-000000000032', v_i, 'prete-jamais-publiee', v_tt, 'prete', 'admin');

  -- B1 : état hérité d'avant migration (école insérée `publiee` sans `published_at`, renommée puis retirée -> `published_at` NULL)
  insert into public.campuses (id, institution_id, slug, division_id, publication, published_at, retired_at, retirement_reason, origin)
  values ('83000000-0000-4000-8000-000000000041', v_i, 'b1-dernier-nom', v_tt, 'retiree', null, now() - interval '2 days', 'fermeture', 'admin');
  insert into public.campus_former_addresses (campus_id, slug, division_id)
  values ('83000000-0000-4000-8000-000000000041', 'b1-ancien-historique', v_tt);
  -- Une école publiée B reprend `b1-ancien-historique` dans Tié-Tié et `b1-dernier-nom` dans test-q2
  insert into public.campuses (id, institution_id, slug, division_id, publication, origin) values
    ('83000000-0000-4000-8000-000000000042', v_i, 'b1-ancien-historique', v_tt, 'publiee', 'admin'),
    ('83000000-0000-4000-8000-000000000043', v_i, 'b1-dernier-nom', v_q2, 'publiee', 'admin');

  -- B2 : brouillon jamais publié renommé (y compris trace héritée d'avant migration) puis fusionné dans c14
  insert into public.campuses (id, institution_id, slug, division_id, publication, origin)
  values ('83000000-0000-4000-8000-000000000051', v_i, 'b2-brouillon-final', v_tt, 'brouillon', 'admin');
  insert into public.campus_former_addresses (campus_id, slug, division_id)
  values ('83000000-0000-4000-8000-000000000051', 'b2-brouillon-avant', v_tt);
  -- Autre brouillon jamais publié en sous-quartier portant le même slug que c21 (`homonyme-ville`), fusionné dans c21 :
  -- ne doit ni créer de redirection pour le brouillon ni casser l'adresse légitime de c21 !
  insert into public.campuses (id, institution_id, slug, division_id, publication, origin)
  values ('83000000-0000-4000-8000-000000000052', v_i, 'homonyme-ville', v_q1, 'brouillon', 'admin');

  -- Corbeille issue directement d'un brouillon (ne bloque pas) vs corbeille issue d'une école publiée (bloque)
  insert into public.campuses (id, institution_id, slug, division_id, publication, origin) values
    ('83000000-0000-4000-8000-000000000061', v_i, 'corbeille-brouillon', v_q2, 'brouillon', 'admin'),
    ('83000000-0000-4000-8000-000000000062', v_i, 'corbeille-brouillon', v_tt, 'publiee', 'admin'),
    ('83000000-0000-4000-8000-000000000063', v_i, 'corbeille-publiee', v_q2, 'publiee', 'admin'),
    ('83000000-0000-4000-8000-000000000064', v_i, 'corbeille-publiee', v_tt, 'publiee', 'admin');
  perform public.trash_campus('83000000-0000-4000-8000-000000000061', 'erreur', 'brouillon jeté');
  perform public.trash_campus('83000000-0000-4000-8000-000000000063', 'erreur', 'publiée jetée');
end $$;

-- 1. Garde d'horodatage, brouillons/prêtes jamais publiés, corbeille et B1 ------------------------------------------------

select ok((select published_at is not null from public.campuses where id = '83000000-0000-4000-8000-000000000004'),
  'Un campus inséré publié reçoit aussitôt published_at');
select ok((select published_at is null from public.campuses where id = '83000000-0000-4000-8000-000000000041'),
  'B1 : un campus retiré d''avant migration conserve published_at NULL (aucune date inventée)');
select is((select count(*)::int from public.campus_former_addresses where campus_id = '83000000-0000-4000-8000-000000000030'), 0,
  'Un renommage en brouillon jamais publié n''entre pas dans campus_former_addresses');

set local role anon;
select is((select count(*)::int from public.public_campus_address_resolutions where lookup_slug = 'prete-jamais-publiee'), 0,
  'Une fiche prête jamais publiée n''apparaît jamais dans public_campus_address_resolutions');
select is((select count(*)::int from public.public_campus_address_resolutions where lookup_slug = 'circuit-normal-ancien'), 0,
  'Circuit normal publié puis retiré : la reprise de l''ancien nom par c5b est bloquée sur les deux formes');
select is((select count(*)::int from public.public_campus_address_resolutions
           where address_path in (
             'tie-tie/b1-ancien-historique', 'congo/pointe-noire/tie-tie/b1-ancien-historique',
             'tie-tie/b1-dernier-nom', 'congo/pointe-noire/tie-tie/b1-dernier-nom'
           )), 0,
  'B1 : un campus retiré avant migration sans published_at bloque la réattribution de toutes ses formes (ancien nom et dernier nom)');
select is((select target_number from public.public_campus_address_resolutions where address_path = 'congo/pointe-noire/tie-tie/test-q2/b1-dernier-nom'),
  (select public_number from public.public_campuses where id = '83000000-0000-4000-8000-000000000043'),
  'B1 : une école homonyme dans un autre sous-quartier conserve sa propre forme longue distincte');
select is((select target_number from public.public_campus_address_resolutions where address_path = 'tie-tie/corbeille-brouillon'),
  (select public_number from public.public_campuses where id = '83000000-0000-4000-8000-000000000062'),
  'Corbeille issue d''un brouillon : ne bloque pas l''adresse courte légitime d''une école publiée');
select is((select count(*)::int from public.public_campus_address_resolutions where address_path = 'tie-tie/corbeille-publiee'), 0,
  'Corbeille issue d''une école publiée : bloque la réattribution de l''adresse courte');
reset role;

-- 2. B2 : fusion administrative d'un brouillon jamais publié (autorisée en admin, 0 exposition publique) ------------------

select lives_ok($$select public.merge_campuses('83000000-0000-4000-8000-000000000051', '83000000-0000-4000-8000-000000000014')$$,
  'B2 : l''administration peut toujours fusionner un brouillon interne jamais publié');
select lives_ok($$select public.merge_campuses('83000000-0000-4000-8000-000000000052', '83000000-0000-4000-8000-000000000021')$$,
  'B2 : l''administration peut fusionner un brouillon homonyme en sous-quartier vers la fiche publiée gardée');

-- Une école tierce reprend l'ancien nom du brouillon fusionné (publication incertaine -> bloqué sans publier de renvoi!)
insert into public.campuses (id, institution_id, slug, division_id, publication, origin)
values ('83000000-0000-4000-8000-000000000053', '82000000-0000-4000-8000-000000000001', 'b2-brouillon-avant',
        (select id from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie'), 'publiee', 'admin');

set local role anon;
select is((select count(*)::int from public.public_campus_redirects where from_slug in ('b2-brouillon-final', 'homonyme-ville')), 0,
  'B2 (anon) : public_campus_redirects n''expose aucun brouillon fusionné jamais publié');
select is((select count(*)::int from public.public_campus_address_resolutions
           where lookup_slug in ('b2-brouillon-final', 'b2-brouillon-avant')), 0,
  'B2 (anon) : public_campus_address_resolutions n''expose ni le nom, ni le numéro, ni l''ancien nom du brouillon fusionné, et bloque la reprise par un tiers');
select is((select target_number from public.public_campus_address_resolutions where address_path = 'tie-tie/homonyme-ville'),
  (select public_number from public.public_campuses where id = '83000000-0000-4000-8000-000000000021'),
  'B2 : fusionner un brouillon homonyme en sous-quartier dans c21 préserve l''adresse courte légitime de c21');
reset role;

set local role authenticated;
select is((select count(*)::int from public.public_campus_redirects where from_slug in ('b2-brouillon-final', 'homonyme-ville')), 0,
  'B2 (authenticated) : public_campus_redirects n''expose aucun brouillon fusionné');
select is((select count(*)::int from public.public_campus_address_resolutions
           where lookup_slug in ('b2-brouillon-final', 'b2-brouillon-avant')), 0,
  'B2 (authenticated) : public_campus_address_resolutions n''expose aucun brouillon fusionné');
reset role;

-- 3. Avant retrait : collisions et résolutions attendues ------------------------------------------------------------------

set local role anon;
select is((select target_number from public.public_campus_address_resolutions where address_path = 'tie-tie/ancien-nom-libre'),
  (select public_number from public.public_campuses where id = '83000000-0000-4000-8000-000000000004'),
  'Avant retrait, tie-tie/ancien-nom-libre mène à c4');
select is((select count(*)::int from public.public_campus_address_resolutions where address_path in ('tie-tie/ecole-rang-06', 'congo/pointe-noire/tie-tie/ecole-rang-06')), 0,
  'Avant retrait, les deux formes disputées entre c4 et c6 ne renvoient nulle part');
select is((select target_number from public.public_campus_address_resolutions where address_path = 'congo/brazzaville/poto-poto/homonyme-ville'),
  (select public_number from public.public_campuses where id = '83000000-0000-4000-8000-000000000022'),
  'Homonymes dans deux villes : Poto-Poto résout sans conflit vers c22');
select is((select target_number from public.public_campus_address_resolutions where address_path = 'congo/pointe-noire/tie-tie/homonyme-arrond'),
  (select public_number from public.public_campuses where id = '83000000-0000-4000-8000-000000000023'),
  'Homonymes dans arrondissement et sous-quartier : forme longue arrondissement résout vers c23');
select is((select target_number from public.public_campus_address_resolutions where address_path = 'congo/pointe-noire/tie-tie/test-q2/homonyme-arrond'),
  (select public_number from public.public_campuses where id = '83000000-0000-4000-8000-000000000024'),
  'Homonymes dans arrondissement et sous-quartier : forme longue sous-quartier résout vers c24');
select is((select count(*)::int from public.public_campus_address_resolutions where address_path = 'tie-tie/homonyme-arrond'), 0,
  'Homonymes dans arrondissement et sous-quartier : forme courte tie-tie/ reste ambiguë (aucune ligne)');
reset role;

-- 4. Retrait de c4 -> période sans revendication -> reprise de `ancien-nom-libre` par c7 ---------------------------------

select public.retire_campus('83000000-0000-4000-8000-000000000004', 'fermeture', 'retrait test');

set local role anon;
select is((select count(*)::int from public.public_campus_address_resolutions
           where address_path in ('tie-tie/ancien-nom-libre', 'congo/pointe-noire/tie-tie/ancien-nom-libre',
                                  'tie-tie/ecole-rang-06', 'congo/pointe-noire/tie-tie/ecole-rang-06',
                                  'tie-tie/ecole-rang-04', 'congo/pointe-noire/tie-tie/ecole-rang-04')), 0,
  'Après retrait de c4, toutes ses adresses et collisions disparaissent sans passer à c6');
reset role;

-- c7 reprend `ancien-nom-libre` dans Tié-Tié (scénario bloquant de Codex)
update public.campuses set slug = 'ancien-nom-libre' where id = '83000000-0000-4000-8000-000000000007';

set local role anon;
select is((select count(*)::int from public.public_campus_address_resolutions
           where address_path in ('tie-tie/ancien-nom-libre', 'congo/pointe-noire/tie-tie/ancien-nom-libre')), 0,
  'Scénario Codex : même après période sans revendication, c7 ne récupère aucune des deux formes d''ancien-nom-libre');
select is((select count(*)::int from public.public_campus_address_resolutions where target_number = (select public_number from public.public_campuses where id = '83000000-0000-4000-8000-000000000007') and lookup_slug = 'ecole-rang-07'), 3,
  'Les propres anciennes adresses de c7 (longue, courte, numérotée) restent fonctionnelles');
select is((select count(*)::int from public.public_campus_address_resolutions
           where address_path like '%ecole-rang-04%'), 0,
  'Aucune fuite du dernier nom ou numéro de c4 retirée');
reset role;

-- 5. Fusion explicite c13 (publiée) -> c14 après plusieurs renommages et changement de division (F5) ----------------------

select public.merge_campuses('83000000-0000-4000-8000-000000000013', '83000000-0000-4000-8000-000000000014');

set local role anon;
select is((select count(*)::int from public.public_campus_redirects where from_slug = 'ecole-rang-13'), 1,
  'Fusion d''une école publiée : public_campus_redirects conserve le renvoi légitime (lien court)');
select is((select count(*)::int from public.public_campus_address_resolutions
           where address_path in (
             'tie-tie/ecole-rang-13', 'congo/pointe-noire/tie-tie/ecole-rang-13',
             'tie-tie/rang-site-2', 'congo/pointe-noire/tie-tie/rang-site-2',
             'tie-tie/rang-site-1', 'congo/pointe-noire/tie-tie/test-q1/rang-site-1'
           ) and target_number = (select public_number from public.public_campuses where id = '83000000-0000-4000-8000-000000000014')), 6,
  'Fusion F5 : les six formes géographiques du dernier nom et des deux anciens noms de c13 mènent à c14');
select is((select count(*)::int from public.public_campus_address_resolutions
           where kind = 'numerotee'
             and lookup_slug in ('ecole-rang-13', 'rang-site-2', 'rang-site-1')
             and target_number = (select public_number from public.public_campuses where id = '83000000-0000-4000-8000-000000000014')), 3,
  'Fusion F5 : les trois formes numérotées (<slug>-<num13>) mènent à c14');
reset role;

-- Renommage de la cible c14 -> toutes les résolutions suivent vers `nouveau`
update public.campuses set slug = 'nouveau' where id = '83000000-0000-4000-8000-000000000014';

set local role anon;
select is((select distinct target_slug from public.public_campus_address_resolutions
           where address_path in ('tie-tie/rang-site-2', 'tie-tie/ecole-rang-13', 'tie-tie/ecole-rang-14')),
  'nouveau', 'Renommage de c14 : les adresses du doublon et l''ancien nom de c14 pointent aussitôt vers nouveau');
reset role;

-- 6. Retrait puis rétablissement de la cible c14 --------------------------------------------------------------------------

select public.retire_campus('83000000-0000-4000-8000-000000000014', 'fermeture', 'retrait cible');

set local role anon;
select is((select count(*)::int from public.public_campus_address_resolutions
           where lookup_slug in ('ecole-rang-13', 'rang-site-2', 'rang-site-1', 'ecole-rang-14', 'nouveau')), 0,
  'Retrait de la cible c14 : tous les liens du doublon et de la cible disparaissent immédiatement');
select is((select count(*)::int from public.public_campus_redirects where from_slug = 'ecole-rang-13'), 0,
  'Retrait de la cible c14 : public_campus_redirects se ferme aussi immédiatement');
reset role;

select public.publish_campus('83000000-0000-4000-8000-000000000014');

set local role anon;
select is((select count(*)::int from public.public_campus_address_resolutions
           where address_path in ('tie-tie/ecole-rang-13', 'tie-tie/rang-site-2', 'tie-tie/ecole-rang-14')
             and target_slug = 'nouveau'), 3,
  'Rétablissement de c14 : les renvois légitimes reviennent immédiatement vers nouveau');
select is((select count(*)::int from public.public_campus_redirects where from_slug = 'ecole-rang-13' and to_slug = 'nouveau'), 1,
  'Rétablissement de c14 : public_campus_redirects revient immédiatement vers nouveau');
reset role;

-- 7. Chaîne de fusions c13 -> c14 -> c15 : jamais suivie pour c13 ---------------------------------------------------------

select public.merge_campuses('83000000-0000-4000-8000-000000000014', '83000000-0000-4000-8000-000000000015');

set local role anon;
select is((select count(*)::int from public.public_campus_address_resolutions
           where lookup_slug in ('ecole-rang-13', 'rang-site-2', 'rang-site-1')), 0,
  'Chaîne de fusion c13 -> c14 -> c15 : aucune adresse de c13 ne saute deux fois vers c15');
select is((select target_number from public.public_campus_address_resolutions where address_path = 'tie-tie/nouveau'),
  (select public_number from public.public_campuses where id = '83000000-0000-4000-8000-000000000015'),
  'Le lien direct c14 -> c15 fonctionne');
reset role;

-- 8. Garde delete_division spécifique sur une zone sans aucun campus mais présente dans campus_former_addresses -----------
do $$
declare v_tt uuid; v_q3 uuid := '81000000-0000-4000-8000-000000000003';
begin
  select id into v_tt from public.geo_divisions where path::text = 'congo.pointe_noire.pointe_noire.tie_tie';
  insert into public.geo_divisions (id, parent_id, level, kind, country_code, name, slug, source)
  values (v_q3, v_tt, 4, 'quarter', 'CG', '[Quartier Historique]', 'test-q3', 'test');
  insert into public.campus_former_addresses (campus_id, slug, division_id)
  values ('83000000-0000-4000-8000-000000000015', 'ancien-q3', v_q3);
end $$;
select throws_like($$select public.delete_division('81000000-0000-4000-8000-000000000003')$$,
  '%ancienne(s) adresse(s)%', 'delete_division refuse spécifiquement de casser campus_former_addresses');

-- 9. Contrôle strict des droits SQL et absence de fuite -------------------------------------------------------------------

select ok((select reloptions::text like '%security_barrier=true%'
           from pg_class where oid = 'public.public_campus_address_resolutions'::regclass),
  'public_campus_address_resolutions porte security_barrier = true');
select ok((select reloptions::text like '%security_barrier=true%'
           from pg_class where oid = 'public.public_campus_redirects'::regclass),
  'public_campus_redirects porte security_barrier = true');
select ok(has_table_privilege('anon', 'public.public_campus_address_resolutions', 'SELECT'),
  'anon peut lire public_campus_address_resolutions');
select ok(not has_table_privilege('anon', 'public.public_campus_address_resolutions', 'INSERT'),
  'anon ne peut pas écrire dans public_campus_address_resolutions');
select ok(not has_table_privilege('anon', 'public.campus_former_addresses', 'SELECT'),
  'anon ne lit toujours pas campus_former_addresses');
select ok(not has_table_privilege('authenticated', 'public.campus_former_addresses', 'SELECT'),
  'authenticated ne lit toujours pas campus_former_addresses');
select ok(not has_table_privilege('anon', 'public.campuses', 'SELECT'),
  'anon ne lit toujours pas campuses');
select ok(not has_function_privilege('anon', 'prive.horodatage_publication()', 'EXECUTE'),
  'anon n''exécute pas prive.horodatage_publication');
select ok(not has_function_privilege('authenticated', 'prive.horodatage_publication()', 'EXECUTE'),
  'authenticated n''exécute pas prive.horodatage_publication');
select ok(not has_function_privilege('service_role', 'prive.horodatage_publication()', 'EXECUTE'),
  'service_role n''exécute pas prive.horodatage_publication');

set local role anon;
select is((select count(*)::int from public.public_campus_address_resolutions r
           where not exists (select 1 from public.public_campuses p where p.public_number = r.target_number)), 0,
  'Toute ligne de public_campus_address_resolutions vise exclusivement une école actuellement publiée');
reset role;

-- B3 : état hérité juste après migration, avant que restore_campus efface trashed_from.
update public.campuses set published_at = null, was_published_before_trash = true
where id = '83000000-0000-4000-8000-000000000063';
insert into public.campus_former_addresses (campus_id, slug, division_id)
select '83000000-0000-4000-8000-000000000063', slug, division_id
from public.campuses where id = '83000000-0000-4000-8000-000000000064';
select public.restore_campus('83000000-0000-4000-8000-000000000063');
select ok((select publication = 'prete' and trashed_from is null and published_at is null
           from public.campuses where id = '83000000-0000-4000-8000-000000000063'),
  'B3 : restauration en prête sans date inventée');
select is((select count(*)::int from public.public_campus_address_resolutions
           where lookup_slug = 'corbeille-publiee'), 0,
  'B3 : aucune réattribution courte ou longue et aucun renvoi numéroté après restauration');
select public.restore_campus('83000000-0000-4000-8000-000000000061');
select is((select count(*)::int from public.public_campus_address_resolutions
           where lookup_slug = 'corbeille-brouillon'), 2,
  'B3 : restaurer un brouillon jamais publié laisse les deux adresses légitimes libres');
select ok((select not was_published_before_trash and published_at is null from public.campuses
           where id = '83000000-0000-4000-8000-000000000061'),
  'B3 : aucune preuve pour un brouillon jamais publié');

select * from finish();
rollback;
