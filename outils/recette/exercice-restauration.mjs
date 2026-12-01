#!/usr/bin/env node
// L'exercice de restauration des identités et des droits (lot 0, ticket 248), sur la pile ÉPHÉMÈRE de recette seulement.
//
//   node outils/recette/exercice-restauration.mjs [--garder]
//
// 1. Une pile neuve (`pile-ephemere.sh vider`), cinq comptes fictifs (`@recette.invalid`) et des données métier fictives :
//    Ada (administration), Rémi (relais actif), Sara (relais suspendu), Wil (relais actif, retiré APRÈS la sauvegarde),
//    Xavier (administration, retirée APRÈS la sauvegarde).
// 2. La vraie sauvegarde nocturne (`outils/sauvegarder-la-base.sh`), chiffrée pour une clé jetable.
// 3. Après la sauvegarde : Wil est suspendu, Xavier perd l'administration, notés dans un registre tenu HORS de la base
//    (la source indépendante du rapprochement).
// 4. Le sinistre : la base est remise à zéro, comptes compris (un projet neuf), puis reçoit les migrations.
// 5. La restauration (`outils/restaurer-la-base.sh`), chronométrée.
// 6. Le rapprochement : on ne rouvre que ce que le registre indépendant confirme, identité vérifiée
//    (`outils/restauration/rouvrir-un-acces.sql`), et on essaie aussi des réouvertures qui doivent être refusées.
// 7. Les contrôles, par la vraie API (Auth et PostgREST) : chacun se reconnecte avec le même identifiant ; Ada et Rémi
//    retrouvent leur rôle ; Sara reste suspendue ; Wil et Xavier restent fermés ; les anciennes sessions ne servent plus ;
//    les données métier sont revenues à l'identique.
// Toute écriture vise la pile de recette (127.0.0.1, ports 564xx), refusée sinon. `--garder` laisse la pile tourner.
import { execFileSync } from 'node:child_process';
import {
  mkdtempSync,
  readFileSync,
  readdirSync,
  rmSync,
  writeFileSync,
  appendFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const RACINE = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PILE = join(RACINE, 'outils/recette/pile-ephemere.sh');
const PG17 = '/opt/homebrew/opt/postgresql@17/bin';
const env = { ...process.env, PATH: `${PG17}:${process.env.PATH}` };
const garder = process.argv.includes('--garder');

const resultats = [];
let echecs = 0;
const constat = (vrai, texte) => {
  resultats.push(`${vrai ? 'OK    ' : 'ÉCHEC '} ${texte}`);
  if (!vrai) echecs += 1;
  console.log(`${vrai ? 'OK    ' : 'ÉCHEC '} ${texte}`);
};
const pile = (...args) => execFileSync(PILE, args, { encoding: 'utf8', env }).trim();
const sql = (requete) =>
  execFileSync(PILE, ['psql', '-Atc', requete], { encoding: 'utf8', env }).trim();

// La cible : la pile de recette, et elle seule.
pile('demarrer');
const etat = JSON.parse(pile('etat'));
const api = new URL(etat.API_URL);
const base = new URL(etat.DB_URL);
for (const u of [api, base]) {
  if (u.hostname !== '127.0.0.1' || !u.port.startsWith('564'))
    throw new Error(`Cible refusée : ${u.host}`);
}
console.log(`Cible : pile éphémère ${api.host} (API) et ${base.host} (base). Aucune autre.`);

const travail = mkdtempSync(join(tmpdir(), 'ntanova-exercice-'));
const registre = join(travail, 'registre-independant.txt');
try {
  // 1. Une pile neuve ----------------------------------------------------------------------------------------------------
  console.log(pile('vider'));

  // Une connexion gardée d'avant la remise à zéro est coupée par la passerelle redémarrée : une seule nouvelle tentative.
  const envoyer = (url, init) => fetch(url, init).catch(() => fetch(url, init));
  const appel = async (
    chemin,
    { methode = 'GET', jeton, corps, cle = etat.PUBLISHABLE_KEY } = {},
  ) => {
    const r = await envoyer(`${etat.API_URL}${chemin}`, {
      method: methode,
      headers: {
        apikey: cle,
        Authorization: `Bearer ${jeton ?? cle}`,
        'Content-Type': 'application/json',
        Prefer: 'return=minimal',
      },
      body: corps === undefined ? undefined : JSON.stringify(corps),
    });
    const texte = await r.text();
    const lire = () => {
      try {
        return texte ? JSON.parse(texte) : null;
      } catch {
        return texte;
      }
    };
    return { statut: r.status, json: lire() };
  };
  const connexion = async (courriel, motDePasse) =>
    appel('/auth/v1/token?grant_type=password', {
      methode: 'POST',
      corps: { email: courriel, password: motDePasse },
    });

  const personnes = {
    ada: { prenom: 'Ada' },
    remi: { prenom: 'Rémi' },
    sara: { prenom: 'Sara' },
    wil: { prenom: 'Wil' },
    xavier: { prenom: 'Xavier' },
  };
  for (const [cle, p] of Object.entries(personnes)) {
    p.courriel = `${cle}@recette.invalid`;
    p.motDePasse = `recette-${cle}-${Math.random().toString(36).slice(2)}`;
    const r = await appel('/auth/v1/admin/users', {
      methode: 'POST',
      cle: etat.SECRET_KEY,
      jeton: etat.SECRET_KEY,
      corps: {
        email: p.courriel,
        password: p.motDePasse,
        email_confirm: true,
        user_metadata: { given_name: p.prenom },
      },
    });
    if (r.statut !== 200) throw new Error(`Compte ${cle} : ${r.statut} ${JSON.stringify(r.json)}`);
    p.id = r.json.id;
  }
  const { ada, remi, sara, wil, xavier } = personnes;
  // Les droits, posés comme le fait l'administration (`activer_relais`, la suspension, l'inscription dans `prive.admins`).
  sql(`insert into prive.admins (id) values ('${ada.id}'), ('${xavier.id}');
       select public.activer_relais(r.id, (select id from public.lots where nom = 'Tié-Tié'))
         from public.relais r where r.id in ('${remi.id}', '${sara.id}', '${wil.id}');
       update public.relais set statut = 'suspendu' where id = '${sara.id}';`);
  // Des données métier fictives : une école, un site, une fiche de relevé de Rémi, son numéro de paie.
  sql(`insert into public.institutions (id, name) values ('a0000000-0000-4000-8000-00000000e001', '[Exemple] École de recette');
       insert into public.campuses (id, institution_id, slug, publication, origin)
       values ('b0000000-0000-4000-8000-00000000e001', 'a0000000-0000-4000-8000-00000000e001', 'ecole-de-recette', 'brouillon', 'field');
       insert into public.field_submissions (id, relay_id, batch_id, taken_at, sign_name)
       values ('c0000000-0000-4000-8000-00000000e001', '${remi.id}', (select id from public.lots where nom = 'Tié-Tié'), now(), '[Exemple] Enseigne');
       select public.set_relay_payment_details('${remi.id}', 'mtn', '242060000000');`);

  // Avant la sauvegarde : chacun se connecte (des sessions existent, qui ne doivent pas survivre).
  const avant = {};
  for (const [cle, p] of Object.entries(personnes)) {
    const r = await connexion(p.courriel, p.motDePasse);
    if (r.statut !== 200) throw new Error(`Connexion de ${cle} : ${r.statut}`);
    avant[cle] = { acces: r.json.access_token, rafraichir: r.json.refresh_token };
  }
  const estAdmin = async (jeton) =>
    (await appel('/rest/v1/rpc/est_admin', { methode: 'POST', jeton, corps: {} })).json;
  constat(
    (await estAdmin(avant.ada.acces)) === true,
    'Avant : Ada est administratrice (est_admin par l’API)',
  );
  constat((await estAdmin(avant.xavier.acces)) === true, 'Avant : Xavier est administrateur');

  // Le compte exact de chaque table des deux schémas (pas une estimation).
  const comptes = () => {
    const noms = sql(`select string_agg(format('%I.%I', schemaname, tablename), ',' order by 1, 2)
                      from pg_tables where schemaname in ('public', 'prive')`).split(',');
    const requete = noms.map((n) => `select '${n}', count(*) from ${n}`).join(' union all ');
    return Object.fromEntries(
      sql(requete)
        .split('\n')
        .map((l) => l.split('|'))
        .map(([n, c]) => [n, Number(c)]),
    );
  };

  // 2. La sauvegarde nocturne, telle quelle -------------------------------------------------------------------------------
  const cle = join(travail, 'cle-jetable.txt');
  execFileSync('age-keygen', ['-o', cle], { stdio: 'ignore' });
  const publique = execFileSync('age-keygen', ['-y', cle], { encoding: 'utf8' }).trim();
  const comptesSauvegarde = comptes();
  console.log(
    execFileSync(join(RACINE, 'outils/sauvegarder-la-base.sh'), [travail], {
      encoding: 'utf8',
      env: {
        ...env,
        PG_DUMP: join(PG17, 'pg_dump'),
        SAUVEGARDE_DB_URL: etat.DB_URL,
        SUPABASE_URL: etat.API_URL,
        SUPABASE_SECRET_KEY: etat.SECRET_KEY,
        SAUVEGARDE_CLE_PUBLIQUE: publique,
      },
    }).trim(),
  );
  const archive = join(
    travail,
    readdirSync(travail).find((f) => f.endsWith('.tar.gz.age')),
  );
  constat(
    !readFileSync(archive).subarray(0, 40).toString('latin1').includes('CREATE'),
    'La sauvegarde est chiffrée',
  );

  // 3. Après la sauvegarde : deux accès retirés, notés hors de la base ----------------------------------------------------
  sql(`update public.relais set statut = 'suspendu' where id = '${wil.id}';
       delete from prive.admins where id = '${xavier.id}';`);
  writeFileSync(registre, `${new Date().toISOString()} relais suspendu ${wil.id}\n`);
  appendFileSync(registre, `${new Date().toISOString()} administration retirée ${xavier.id}\n`);
  constat(
    (await estAdmin(avant.xavier.acces)) === false,
    'Après le retrait : Xavier n’est plus administrateur',
  );

  // 4. Le sinistre : un projet neuf, au même schéma -------------------------------------------------------------------------
  const t0 = Date.now();
  console.log(pile('vider'));
  constat(
    sql('select count(*) from auth.users') === '0',
    'Projet neuf : aucun compte, aucune donnée',
  );

  // 5. La restauration ------------------------------------------------------------------------------------------------------
  const t1 = Date.now();
  console.log(
    execFileSync(join(RACINE, 'outils/restaurer-la-base.sh'), [archive], {
      encoding: 'utf8',
      env: {
        ...env,
        PSQL: join(PG17, 'psql'),
        RESTAURATION_DB_URL: etat.DB_URL,
        RESTAURATION_CLE_PRIVEE: cle,
        RESTAURATION_CIBLE: 'locale',
      },
    }).trim(),
  );
  const t2 = Date.now();

  // Les identités sont revenues : mêmes identifiants, même mot de passe (en ligne : même lien Google).
  const apres = {};
  for (const [k, p] of Object.entries(personnes)) {
    const r = await connexion(p.courriel, p.motDePasse);
    apres[k] = r.json;
    constat(
      r.statut === 200 && r.json.user.id === p.id,
      `${p.prenom} se reconnecte, avec le même identifiant de compte`,
    );
  }
  // Aucun droit n'est revenu seul.
  for (const k of ['ada', 'xavier']) {
    constat(
      (await estAdmin(apres[k].access_token)) === false,
      `Avant rapprochement : ${personnes[k].prenom} n’a aucun droit d’administration`,
    );
  }
  const statut = (id) => sql(`select statut from public.relais where id = '${id}'`);
  constat(
    statut(remi.id) === 'suspendu' && statut(wil.id) === 'suspendu',
    'Avant rapprochement : Rémi et Wil (actifs dans la copie) sont fermés',
  );
  // Les anciennes sessions ne servent plus.
  for (const k of ['ada', 'xavier']) {
    const r = await appel('/auth/v1/token?grant_type=refresh_token', {
      methode: 'POST',
      corps: { refresh_token: avant[k].rafraichir },
    });
    constat(
      r.statut >= 400,
      `L’ancienne session de ${personnes[k].prenom} est refusée (HTTP ${r.statut})`,
    );
  }
  const ancienAcces = await estAdmin(avant.ada.acces);
  constat(
    ancienAcces === false,
    'L’ancien jeton d’accès d’Ada, encore signé, ne donne aucun droit (droits fermés)',
  );

  // 6. Le rapprochement -----------------------------------------------------------------------------------------------------
  const retires = readFileSync(registre, 'utf8');
  const rouvrir = (p, droit, adresse) => {
    try {
      execFileSync(
        join(PG17, 'psql'),
        [
          etat.DB_URL,
          '-X',
          '-q',
          '-v',
          'ON_ERROR_STOP=1',
          '-v',
          `compte=${p.id}`,
          '-v',
          `droit=${droit}`,
          '-v',
          `adresse=${adresse}`,
          '-v',
          'source=exercice : registre indépendant du fondateur',
          '-f',
          join(RACINE, 'outils/restauration/rouvrir-un-acces.sql'),
        ],
        { encoding: 'utf8', env, stdio: ['ignore', 'pipe', 'pipe'] },
      );
      return 'rouvert';
    } catch (e) {
      return (
        String(e.stderr)
          .split('\n')
          .find((l) => l.includes('ERR')) ?? 'refusé'
      );
    }
  };
  // Des réouvertures qui doivent échouer.
  constat(
    rouvrir(ada, 'admin', 'quelquun@recette.invalid') !== 'rouvert',
    'Refusé : rouvrir Ada avec une autre adresse que la sienne',
  );
  constat(
    rouvrir(sara, 'relais_actif', sara.courriel) !== 'rouvert',
    'Refusé : rouvrir Sara, déjà suspendue dans la copie',
  );
  constat(
    rouvrir(remi, 'admin', remi.courriel) !== 'rouvert',
    'Refusé : donner à Rémi un droit qu’il n’avait pas',
  );
  // Le registre dit ce qui a été retiré depuis la sauvegarde : on ne rouvre que le reste, identité vérifiée.
  for (const [p, droit] of [
    [ada, 'admin'],
    [remi, 'relais_actif'],
    [wil, 'relais_actif'],
    [xavier, 'admin'],
  ]) {
    if (retires.includes(p.id)) continue;
    constat(
      rouvrir(p, droit, p.courriel) === 'rouvert',
      `Rouvert après rapprochement : ${p.prenom} (${droit})`,
    );
  }
  constat(
    rouvrir(ada, 'admin', ada.courriel) !== 'rouvert',
    'Refusé : rouvrir deux fois le même droit',
  );
  const t3 = Date.now();

  // 7. Les droits, par l'API ------------------------------------------------------------------------------------------------
  const neuf = {};
  for (const [k, p] of Object.entries(personnes))
    neuf[k] = (await connexion(p.courriel, p.motDePasse)).json.access_token;
  constat((await estAdmin(neuf.ada)) === true, 'Ada retrouve l’administration');
  const lecture = await appel('/rest/v1/rpc/relay_identities', {
    methode: 'POST',
    jeton: neuf.ada,
    corps: {},
  });
  constat(
    lecture.statut === 200 && lecture.json.length === 5,
    'Ada lit les 5 adresses de connexion (fonction réservée à l’administration ; chaque compte a aujourd’hui sa ligne relais)',
  );
  const refus = await appel('/rest/v1/rpc/relay_identities', {
    methode: 'POST',
    jeton: neuf.xavier,
    corps: {},
  });
  constat(
    refus.statut === 403 && (await estAdmin(neuf.xavier)) === false,
    `Xavier, retiré après la sauvegarde, reste refusé (HTTP ${refus.statut})`,
  );
  const fiche = (jeton, n) =>
    appel('/rest/v1/field_submissions', {
      methode: 'POST',
      jeton,
      corps: {
        id: `c0000000-0000-4000-8000-00000000f00${n}`,
        batch_id: sql(`select id from public.lots where nom = 'Tié-Tié'`),
        taken_at: new Date().toISOString(),
        sign_name: '[Exemple] Enseigne',
      },
    });
  const envoiRemi = await fiche(neuf.remi, 1);
  constat(
    envoiRemi.statut === 201,
    `Rémi, relais actif, envoie une fiche (HTTP ${envoiRemi.statut})`,
  );
  const envoiSara = await fiche(neuf.sara, 2);
  constat(
    envoiSara.statut >= 400 && statut(sara.id) === 'suspendu',
    `Sara reste suspendue : envoi refusé (HTTP ${envoiSara.statut})`,
  );
  const envoiWil = await fiche(neuf.wil, 3);
  constat(
    envoiWil.statut >= 400 && statut(wil.id) === 'suspendu',
    `Wil, retiré après la sauvegarde, reste fermé (HTTP ${envoiWil.statut})`,
  );

  // Les données métier : chaque table revient à l'identique, hormis ce que l'exercice a changé lui-même.
  const comptesRestaures = comptes();
  const attendus = {
    ...comptesSauvegarde,
    'prive.admins': 1,
    'public.field_submissions': comptesSauvegarde['public.field_submissions'] + 1,
  };
  const ecarts = Object.keys({ ...attendus, ...comptesRestaures }).filter(
    (t) => attendus[t] !== comptesRestaures[t],
  );
  constat(
    ecarts.length === 0,
    `Données métier : ${Object.keys(comptesRestaures).length} tables de public et prive au même nombre de lignes${ecarts.length ? ` (écarts : ${ecarts.join(', ')})` : ''}`,
  );
  const enAttente = sql(
    `select coalesce(string_agg(right_kind, ', '), 'aucun') from reprise.droits_en_attente`,
  );
  const journal = sql(
    `select string_agg(action || ' ' || right_kind, ', ' order by id) from reprise.journal`,
  );

  console.log('\n— Résumé —');
  console.log(
    `Restauration (script) : ${((t2 - t1) / 1000).toFixed(1)} s ; projet neuf → droits rapprochés : ${((t3 - t0) / 1000).toFixed(1)} s`,
  );
  console.log(`Droits encore en attente (retirés depuis la sauvegarde) : ${enAttente}`);
  console.log(`Journal de reprise : ${journal}`);
  console.log(`${resultats.length - echecs} constats vérifiés, ${echecs} échec(s).`);
} finally {
  rmSync(travail, { recursive: true, force: true });
  if (!garder) console.log(pile('arreter'));
}
process.exit(echecs === 0 ? 0 : 1);
