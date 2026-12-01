#!/usr/bin/env node
// Lot 1 SaaS, première étape (ticket 254) : un compte n'est plus un relais d'office. Par la VRAIE API, sur la pile
// ÉPHÉMÈRE `source` seulement, avec des comptes et des données fictifs. À la main, jamais en CI :
//
//   node outils/recette/exercice-comptes.mjs
//
// pgTAP prouve les règles dans la base (`supabase/tests/lot_1_comptes*.test.sql`). Cet exercice prouve la MIGRATION sur
// des données d'avant elle, et ce que PostgREST et Auth en font réellement :
//   1. une recette à la fois : verrou, pile `source` arrêtée à la migration d'avant ce lot ;
//   2. des relais d'avant, inscrits par l'ancien déclencheur : Ada (administratrice), Rémi (actif, un relevé envoyé par
//      l'API), Sara (suspendue, un relevé), Noé (en attente) ;
//   3. la migration, appliquée sur ces données : statuts, secteurs, dates, prénoms, adresses et relevés identiques ; un
//      profil pour chacun ;
//   4. livrée éteinte : un compte neuf est encore inscrit relais en attente (le client d'avant le retrouve) ; Rémi reprend
//      sa file ; les profils par l'API, permis et refusés ; Sara reste suspendue ; un visiteur n'a rien ;
//   5. la candidature exigée (maintenance) : un compte neuf n'a que son profil et aucun droit relais ; il le demande, deux
//      fois, puis deux appels simultanés pour un autre ; l'administration l'active ;
//   6. levée : le comportement d'avant revient, sans migration ;
//   7. le retour arrière SQL : refusé tant que la candidature est exigée, puis appliqué ; relais et relevés intacts ; la
//      migration se rejoue sur ces données ;
//   8. la pile effacée, vérifié.
import { spawnSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
const VERSION_AVANT = '20261201200000';
const VERSION_LOT = '20261201220000';
const RETOUR = join(
  RACINE,
  `supabase/retours/${VERSION_LOT}_lot_1_comptes_et_entree_relais.retour.sql`,
);
const JETON = randomUUID();
const env = {
  ...process.env,
  NTANOVA_RECETTE_JETON: JETON,
  NTANOVA_RECETTE_PID: String(process.pid),
};

let echecs = 0;
let total = 0;
const constat = (vrai, texte) => {
  total += 1;
  if (!vrai) echecs += 1;
  console.log(`${vrai ? 'OK    ' : 'ÉCHEC '} ${texte}`);
};
const etape = (titre) => console.log(`\n— ${titre}`);
const pile = (args, entree) => {
  const r = spawnSync(PILE, args, { encoding: 'utf8', env, input: entree });
  if (r.status !== 0) throw new Error(`pile-ephemere ${args[0]} : ${(r.stderr ?? '').trim()}`);
  return (r.stdout ?? '').trim();
};
const sql = (requete) => pile(['psql', 'source', '-Atc', requete]);
const version = () => sql('select max(version) from supabase_migrations.schema_migrations');
// Ce que fait la fonction du déclencheur `creer_relais` sur `auth.users` (son nom ne change pas).
const corpsDuDeclencheur = () =>
  sql(
    "select prosrc from pg_proc where oid = 'supabase_layer.register_relay_from_auth()'::regprocedure",
  );

let verrouille = false;
try {
  // 1. La pile, arrêtée à la migration d'avant ce lot -------------------------------------------------------------------
  etape('Verrou et pile éphémère');
  console.log(pile(['verrouiller']));
  verrouille = true;
  console.log(pile(['demarrer', 'source', VERSION_LOT]));
  console.log(pile(['vider', 'source', VERSION_AVANT]));
  const S = JSON.parse(pile(['etat', 'source']));
  for (const a of [S.API_URL, S.DB_URL]) {
    const u = new URL(a);
    if (u.hostname !== '127.0.0.1' || !u.port.startsWith('564'))
      throw new Error(`Cible refusée : ${u.host}`);
  }
  constat(
    version() === VERSION_AVANT,
    `La pile est à la migration d’avant ce lot (${VERSION_AVANT})`,
  );
  constat(
    sql("select count(*) from pg_trigger where tgname = 'creer_relais'") === '1' &&
      sql("select to_regclass('public.profiles') is null") === 't',
    'L’ancien déclencheur inscrit les relais ; aucune table de profils',
  );

  const appel = async (
    chemin,
    { methode = 'GET', jeton, corps, cle = S.PUBLISHABLE_KEY, entetes = {} } = {},
  ) => {
    const r = await fetch(`${S.API_URL}${chemin}`, {
      method: methode,
      headers: {
        apikey: cle,
        Authorization: `Bearer ${jeton ?? cle}`,
        'Content-Type': 'application/json',
        ...entetes,
      },
      body: corps === undefined ? undefined : JSON.stringify(corps),
    });
    const texte = await r.text();
    let json;
    try {
      json = texte ? JSON.parse(texte) : null;
    } catch {
      json = null;
    }
    return { statut: r.status, json };
  };
  const rpc = (fonction, corps, jeton) =>
    appel(`/rest/v1/rpc/${fonction}`, { methode: 'POST', corps: corps ?? {}, jeton });
  const refuse = (r) => r.statut >= 400 && r.json?.code === '42501';
  const lignes = (r) => (r.statut === 200 && Array.isArray(r.json) ? r.json : null);

  const personnes = {};
  const creerCompte = async (cle) => {
    const p = { cle, courriel: `${cle}@recette.invalid`, motDePasse: `recette-${randomUUID()}` };
    const r = await appel('/auth/v1/admin/users', {
      methode: 'POST',
      cle: S.SECRET_KEY,
      jeton: S.SECRET_KEY,
      corps: {
        email: p.courriel,
        password: p.motDePasse,
        email_confirm: true,
        user_metadata: { given_name: cle[0].toUpperCase() + cle.slice(1) },
      },
    });
    if (r.statut !== 200) throw new Error(`Compte ${cle} : ${r.statut}`);
    p.id = r.json.id;
    personnes[cle] = p;
    return p;
  };
  const connecter = async (p) => {
    const r = await appel('/auth/v1/token?grant_type=password', {
      methode: 'POST',
      corps: { email: p.courriel, password: p.motDePasse },
    });
    if (r.statut !== 200) throw new Error(`Connexion de ${p.cle} : ${r.statut}`);
    p.jeton = r.json.access_token;
    return p.jeton;
  };
  // Ce que lit le client relais (`monProfil`) : sa ligne `relais`, par l'API.
  const ligneRelais = async (p) =>
    lignes(
      await appel(`/rest/v1/relais?select=id,prenom,statut,lot_id&id=eq.${p.id}`, {
        jeton: p.jeton,
      }),
    );
  const envoyerReleve = (p, nom) =>
    appel('/rest/v1/field_submissions', {
      methode: 'POST',
      jeton: p.jeton,
      corps: {
        id: randomUUID(),
        kind: 'releve',
        taken_at: new Date().toISOString(),
        sign_name: `[Exemple] ${nom}`,
      },
    });

  // 2. Les relais d'avant ------------------------------------------------------------------------------------------------
  etape('Relais d’avant, inscrits par l’ancien déclencheur');
  for (const cle of ['ada', 'remi', 'sara', 'noe']) await creerCompte(cle);
  const { ada, remi, sara, noe } = personnes;
  const ids = (liste = Object.values(personnes)) => liste.map((p) => `'${p.id}'`).join(', ');
  sql(`
    insert into prive.admins (id) values ('${ada.id}');
    select public.activer_relais(r.id, (select id from public.lots where nom = 'Tié-Tié'))
      from public.relais r where r.id in ('${remi.id}', '${sara.id}');`);
  for (const p of [ada, remi, sara, noe]) await connecter(p);
  const avantSara = await envoyerReleve(sara, 'Relevé de Sara, avant sa suspension');
  sql(`update public.relais set statut = 'suspendu' where id = '${sara.id}';`);
  const avantRemi = await envoyerReleve(remi, 'Relevé de Rémi, avant la migration');
  constat(
    avantRemi.statut === 201 && avantSara.statut === 201,
    'Rémi et Sara (encore active) envoient un relevé par l’API',
  );
  constat(
    sql(
      `select string_agg(statut, ',' order by statut) from public.relais where id in (${ids()})`,
    ) === 'actif,en_attente,en_attente,suspendu',
    'Avant : Rémi actif, Sara suspendue, Noé et Ada en attente (Ada administratrice)',
  );
  // Ce que la base sait de ces relais : statut, secteur, dates, prénom, identifiant Google, adresse gardée, relevés.
  const photo = (liste) =>
    sql(`select json_agg(x order by x.id)::text from (
      select r.id, r.statut, r.lot_id, r.active_le, r.prenom, r.google_sub, r.cree_le, i.email,
             (select count(*) from public.field_submissions s where s.relay_id = r.id) as releves
      from public.relais r left join prive.relay_identity i on i.relay_id = r.id
      where r.id in (${ids(liste)})) x`);
  const dAvant = [ada, remi, sara, noe];
  const avant = photo(dAvant);

  // 3. La migration, sur ces données ---------------------------------------------------------------------------------------
  etape(`Migration ${VERSION_LOT} appliquée sur les données d’avant`);
  console.log(pile(['migrer', 'source']));
  constat(version() === VERSION_LOT, `La pile est à ${VERSION_LOT}`);
  constat(
    photo(dAvant) === avant,
    'Statuts, secteurs, dates, prénoms, identifiants Google, adresses et relevés : identiques',
  );
  constat(
    sql(
      `select string_agg(p.display_name, ',' order by p.display_name) from public.profiles p where p.id in (${ids()})`,
    ) === 'Ada,Noe,Remi,Sara',
    'Chaque compte a son profil, au prénom que l’administration connaît',
  );
  constat(
    sql("select count(*) from pg_trigger where tgname = 'creer_relais'") === '1' &&
      corpsDuDeclencheur().includes('register_account') &&
      sql("select count(*) from pg_constraint where conname = 'relais_profil_fkey'") === '1',
    '`creer_relais`, même nom, crée d’abord le profil ; un relais est un compte (clé étrangère)',
  );
  constat(
    sql('select prive.candidature_relais_exigee()') === 'f',
    'La candidature n’est pas encore exigée (livrée éteinte)',
  );

  // 4. Livrée éteinte : le client d'avant reste servi -----------------------------------------------------------------------
  etape('Livrée éteinte : comptes d’avant et compte neuf');
  for (const p of [remi, sara, noe]) await connecter(p);
  const lRemi = await ligneRelais(remi);
  constat(
    lRemi?.length === 1 && lRemi[0].statut === 'actif',
    'Rémi relit sa ligne relais : actif, comme avant',
  );
  constat(
    lignes(await rpc('my_submissions', {}, remi.jeton))?.length === 1,
    'Rémi relit son relevé',
  );
  constat(
    (await envoyerReleve(remi, 'Relevé de Rémi, après la migration')).statut === 201,
    'Rémi reprend sa file : un relevé de plus est reçu',
  );
  constat(
    (await rpc('apply_as_relay', {}, remi.jeton)).json === 'actif',
    'Rémi qui redemande à être relais reste actif',
  );
  constat(
    (await rpc('apply_as_relay', {}, sara.jeton)).json === 'suspendu' &&
      (await ligneRelais(sara))?.[0]?.statut === 'suspendu',
    'Sara qui le redemande reste suspendue : seule l’administration en décide',
  );
  constat(
    refuse(await envoyerReleve(sara, 'Relevé de Sara, suspendue')),
    'Sara suspendue n’envoie rien (42501)',
  );
  constat(
    (await rpc('apply_as_relay', {}, noe.jeton)).json === 'en_attente',
    'Noé reste en attente',
  );

  const lea = await creerCompte('lea');
  await connecter(lea);
  const lLea = await ligneRelais(lea);
  constat(
    lLea?.length === 1 && lLea[0].statut === 'en_attente',
    'Un compte neuf est encore inscrit relais en attente : le client d’avant (`.single()`) le retrouve',
  );

  etape('Le profil par l’API');
  const profils = lignes(
    await appel('/rest/v1/profiles?select=id,display_name', { jeton: remi.jeton }),
  );
  constat(profils?.length === 1 && profils[0].id === remi.id, 'Rémi ne lit que son profil');
  const change = await appel(`/rest/v1/profiles?id=eq.${remi.id}&select=display_name`, {
    methode: 'PATCH',
    jeton: remi.jeton,
    corps: { display_name: '  Rémi   Mabiala ' },
    entetes: { Prefer: 'return=representation' },
  });
  constat(
    change.statut === 200 && change.json?.[0]?.display_name === 'Rémi Mabiala',
    'Il change son nom d’affichage, normalisé',
  );
  const chezSara = await appel(`/rest/v1/profiles?id=eq.${sara.id}&select=display_name`, {
    methode: 'PATCH',
    jeton: remi.jeton,
    corps: { display_name: '[Pris]' },
    entetes: { Prefer: 'return=representation' },
  });
  constat(
    chezSara.statut === 200 &&
      chezSara.json?.length === 0 &&
      sql(`select display_name from public.profiles where id = '${sara.id}'`) === 'Sara',
    'Il ne change pas celui de Sara : aucune ligne touchée',
  );
  constat(
    refuse(
      await appel(`/rest/v1/profiles?id=eq.${remi.id}`, {
        methode: 'PATCH',
        jeton: remi.jeton,
        corps: { id: sara.id },
      }),
    ),
    'Il ne réécrit pas son identifiant (42501)',
  );
  constat(
    refuse(
      await appel('/rest/v1/profiles', {
        methode: 'POST',
        jeton: remi.jeton,
        corps: { id: randomUUID(), display_name: '[Faux]' },
      }),
    ),
    'Il ne crée aucun profil (42501)',
  );
  constat(
    refuse(
      await appel(`/rest/v1/profiles?id=eq.${remi.id}`, { methode: 'DELETE', jeton: remi.jeton }),
    ),
    'Il n’efface aucun profil (42501)',
  );
  const tropLong = await appel(`/rest/v1/profiles?id=eq.${remi.id}`, {
    methode: 'PATCH',
    jeton: remi.jeton,
    corps: { display_name: 'x'.repeat(81) },
  });
  constat(
    tropLong.statut >= 400 && tropLong.json?.code === '23514',
    'Un nom de plus de 80 caractères est refusé (23514)',
  );
  constat(
    refuse(await appel('/rest/v1/profiles?select=id')),
    'Un visiteur ne lit aucun profil (42501)',
  );
  constat(
    refuse(await rpc('apply_as_relay', {})),
    'Un visiteur ne demande pas à devenir relais (42501)',
  );
  constat(
    (await rpc('exiger_candidature_relais', { p_exigee: true, p_motif: 'Par l’API' }, ada.jeton))
      .statut === 404,
    'La bascule n’existe pas pour l’API, même pour l’administration',
  );

  // 5. La candidature exigée ---------------------------------------------------------------------------------------------
  etape('Candidature exigée (opération de maintenance)');
  sql(`select prive.exiger_candidature_relais(true, 'Recette du lot 1 : nouveau client servi')`);
  constat(
    sql('select prive.candidature_relais_exigee()') === 't',
    'La maintenance exige la candidature, journalisé',
  );
  const marc = await creerCompte('marc');
  await connecter(marc);
  constat(
    sql(`select display_name from public.profiles where id = '${marc.id}'`) === 'Marc' &&
      sql(`select count(*) from public.relais where id = '${marc.id}'`) === '0' &&
      sql(`select count(*) from prive.relay_identity where relay_id = '${marc.id}'`) === '0',
    'Un compte neuf n’a que son profil : ni ligne relais, ni adresse copiée',
  );
  constat((await ligneRelais(marc))?.length === 0, 'Par l’API, il ne lit aucune ligne relais');
  constat(
    refuse(await envoyerReleve(marc, 'Relevé d’un compte ordinaire')),
    'Il n’envoie aucun relevé (42501)',
  );
  constat(lignes(await rpc('my_batch', {}, marc.jeton))?.length === 0, 'Il n’a aucun secteur');
  const depot = await fetch(
    `${S.API_URL}/storage/v1/object/releves/${randomUUID()}/${randomUUID()}.webp`,
    {
      method: 'POST',
      headers: {
        apikey: S.PUBLISHABLE_KEY,
        Authorization: `Bearer ${marc.jeton}`,
        'Content-Type': 'image/webp',
      },
      body: new Uint8Array([1, 2, 3]),
    },
  );
  constat(depot.status >= 400, `Il ne dépose aucune photo (${depot.status})`);
  const premiere = await rpc('apply_as_relay', {}, marc.jeton);
  const seconde = await rpc('apply_as_relay', {}, marc.jeton);
  constat(
    premiere.json === 'en_attente' &&
      seconde.json === 'en_attente' &&
      (await ligneRelais(marc))?.length === 1,
    'Il demande à devenir relais, deux fois : une seule ligne, en attente',
  );
  constat(
    sql(`select email from prive.relay_identity where relay_id = '${marc.id}'`) ===
      'marc@recette.invalid',
    'Son adresse rejoint la partie privée, pour que l’administration le reconnaisse',
  );
  const nina = await creerCompte('nina');
  await connecter(nina);
  const simultanes = await Promise.all([
    rpc('apply_as_relay', {}, nina.jeton),
    rpc('apply_as_relay', {}, nina.jeton),
  ]);
  constat(
    simultanes.every((r) => r.statut === 200 && r.json === 'en_attente') &&
      sql(`select count(*) from public.relais where id = '${nina.id}'`) === '1',
    'Deux demandes simultanées : deux réponses « en attente », une seule ligne',
  );
  const lot = sql("select id from public.lots where nom = 'Tié-Tié'");
  const activation = await rpc('activer_relais', { relais: marc.id, lot }, ada.jeton);
  constat(activation.statut === 204 || activation.statut === 200, 'L’administration active Marc');
  constat(
    (await rpc('apply_as_relay', {}, marc.jeton)).json === 'actif' &&
      (await envoyerReleve(marc, 'Premier relevé de Marc')).statut === 201,
    'Actif, Marc envoie son premier relevé ; redemander ne change rien',
  );
  constat(
    refuse(await rpc('activer_relais', { relais: nina.id, lot }, marc.jeton)),
    'Un relais n’active personne (42501)',
  );

  // 6. Levée : le comportement d'avant, sans migration ---------------------------------------------------------------------
  etape('Candidature levée');
  sql(
    `select prive.exiger_candidature_relais(false, 'Recette du lot 1 : retour au comportement d’avant')`,
  );
  const otto = await creerCompte('otto');
  await connecter(otto);
  constat(
    (await ligneRelais(otto))?.[0]?.statut === 'en_attente',
    'Levée, un compte neuf est de nouveau relais en attente',
  );
  constat(
    sql(`select string_agg(quoi, ',' order by id) from prive.journal_comptes`) ===
      'candidature_relais_exigee,candidature_relais_levee',
    'Les deux gestes sont journalisés',
  );

  // 7. Le retour arrière SQL, puis la migration rejouée -------------------------------------------------------------------
  etape('Retour arrière SQL');
  sql(`select prive.exiger_candidature_relais(true, 'Avant l’essai du retour')`);
  let refusAttendu = '';
  try {
    pile(['psql', 'source'], readFileSync(RETOUR, 'utf8'));
  } catch (e) {
    refusAttendu = e instanceof Error ? e.message : String(e);
  }
  constat(/retour refusé/.test(refusAttendu), 'Refusé tant que la candidature est exigée');
  constat(sql("select to_regclass('public.profiles') is not null") === 't', 'Et rien n’a bougé');
  sql(`select prive.exiger_candidature_relais(false, 'Avant le retour')`);
  // Les relais d'avant ET ceux inscrits par leur candidature (Marc, Nina).
  const tous = Object.values(personnes);
  const avantRetour = photo(tous);
  pile(['psql', 'source'], readFileSync(RETOUR, 'utf8'));
  constat(
    sql("select to_regclass('public.profiles') is null") === 't' &&
      sql("select count(*) from pg_trigger where tgname = 'creer_relais'") === '1' &&
      !corpsDuDeclencheur().includes('register_account') &&
      sql("select to_regprocedure('public.apply_as_relay()') is null") === 't',
    'Appliqué : plus de profils ni de candidature ; le déclencheur fait de nouveau ce qu’il faisait',
  );
  constat(photo(tous) === avantRetour, 'Relais (candidats compris), adresses et relevés intacts');
  const paul = await creerCompte('paul');
  await connecter(paul);
  constat(
    (await ligneRelais(paul))?.[0]?.statut === 'en_attente',
    'Après le retour, un compte neuf est relais en attente, comme avant le lot',
  );
  sql(`delete from supabase_migrations.schema_migrations where version = '${VERSION_LOT}'`);
  console.log(pile(['migrer', 'source']));
  constat(
    version() === VERSION_LOT && photo(tous) === avantRetour,
    'La migration se rejoue : relais et relevés identiques',
  );
  constat(
    sql(
      `select count(*) from auth.users u left join public.profiles p on p.id = u.id where p.id is null`,
    ) === '0',
    'Chaque compte a de nouveau son profil',
  );
} catch (e) {
  echecs += 1;
  console.error(`\nArrêt : ${e instanceof Error ? e.message : e}`);
} finally {
  if (verrouille) {
    etape('Nettoyage');
    try {
      console.log(pile(['liberer']));
    } catch (e) {
      echecs += 1;
      console.error(e instanceof Error ? e.message : e);
    }
  }
  console.log(
    `\n${total - Math.min(echecs, total)} / ${total} constats vérifiés${echecs ? `, ${echecs} échec(s)` : ''}.`,
  );
  process.exitCode = echecs ? 1 : 0;
}
