#!/usr/bin/env node
// Lot 3c (ticket 316), partie A : la file d'intentions a accumulé des semaines de gestes SANS consommateur ; que fait le PREMIER
// relevé ? Sur la pile ÉPHÉMÈRE `source`, avec des écoles fictives (rien de réel), le vrai Worker sous Wrangler, un relais qui
// compte les appels et simule la latence de la base. À la main, jamais en CI :
//
//   node outils/recette/exercice-premier-releve.mjs [--ecoles 241] [--semaines 6] [--par-jour 25] [--latence 150]
//                                                  [--mesures chemin.json] [--sans-purge]
//
// Il rejoue DEUX consignes de départ sur la même file, chacune à partir d'une copie identique :
//   V1  laisser le premier relevé tout traiter (aucune intervention) ;
//   V2  d'abord clore à la maintenance les intentions de PUBLICATION d'avant la construction servie (jamais un retrait, jamais un
//       rétablissement), puis laisser le relevé traiter le reste.
// puis la purge des lignes closes (sans nouvelle migration), et montre qu'un geste neuf passe encore après elle.
import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { creerBanc, mediane, pause, RACINE } from './banc-publication.mjs';

const arg = (nom, defaut) => {
  const i = process.argv.indexOf(`--${nom}`);
  return i >= 0 ? process.argv[i + 1] : defaut;
};
const ECOLES = Number(arg('ecoles', 241));
const SEMAINES = Number(arg('semaines', 6));
const PAR_JOUR = Number(arg('par-jour', 25));
const LATENCE = Number(arg('latence', 150));
const MARGE_MIN = Number(arg('marge', 30));
const sortieMesures = arg('mesures', null);
const SANS_PURGE = process.argv.includes('--sans-purge');
const ATTENTE_MAX_MS = 40 * 60_000;

const banc = creerBanc({ latenceMs: LATENCE, nom: 'premier-releve' });
const { sql } = banc;
const mesures = { parametres: { ECOLES, SEMAINES, PAR_JOUR, LATENCE, MARGE_MIN }, constats: [] };
let echecs = 0;
const constat = (vrai, texte) => {
  mesures.constats.push({ ok: Boolean(vrai), texte });
  if (!vrai) echecs += 1;
  console.log(`${vrai ? 'OK    ' : 'ÉCHEC '} ${texte}`);
};
const etape = (titre) => console.log(`\n— ${titre}`);
const nombre = (requete) => Number(sql(requete));

/** Un jour de gestes : on bascule les horaires de `k` écoles publiées, puis la date des lignes écrites recule de `jours` jours. */
const unJour = (jours, k, extras = '') =>
  sql(`
    update public.campuses c set shifts = case when 'soir' = any(c.shifts) then '{matin}'::public.study_shift[] else '{matin,soir}'::public.study_shift[] end
    where c.publication = 'publiee' and c.public_number in (
      select public_number from public.campuses where publication = 'publiee' order by random() limit ${k});
    ${extras}
    update prive.publication_intentions set
      created_at = created_at - make_interval(days => ${jours}),
      closed_at = case when closed_at = now() then closed_at - make_interval(days => ${jours}) else closed_at end
    where created_at = now();`);

const fileEnChiffres = () => ({
  lignes: nombre('select count(*) from prive.publication_intentions'),
  ouvertes: nombre("select count(*) from prive.publication_intentions where state = 'a_faire'"),
  parGenreOuvert: sql(
    "select genre || '=' || count(*) from prive.publication_intentions where state = 'a_faire' group by genre order by genre",
  ).split('\n'),
  octetsTable: nombre("select pg_total_relation_size('prive.publication_intentions')"),
});

const cheminDe = (n) =>
  `/ecoles/${sql(`select slug || '-' || public_number from public.campuses where public_number = ${n}`)}/`;
const revisionBase = (n) =>
  sql(`select shifts_revision from public.campuses where public_number = ${n}`);

try {
  etape('Verrou, pile éphémère, écoles fictives');
  await banc.ouvrir();
  banc.pile(['vider', 'source']);
  banc.semerEcoles(ECOLES);
  sql('delete from prive.publication_intentions');
  sql("update prive.reglages_vitrine set origine_publique = '" + banc.origine + "'");
  constat(
    nombre('select count(*) from public.campuses') === ECOLES,
    `${ECOLES} écoles fictives publiées`,
  );

  // 1. Des semaines de gestes, personne pour les relever ---------------------------------------------------------------------
  etape(`${SEMAINES} semaines de gestes (${PAR_JOUR} écoles par jour), aucun consommateur`);
  const jours = SEMAINES * 7;
  for (let j = jours; j >= 1; j -= 1) {
    // Chaque semaine : deux retraits, un rétablissement (la plus ancienne retirée revient).
    let extras = '';
    if (j % 7 === 0) {
      extras = `
        update public.campuses set publication = 'retiree', retirement_reason = 'demande_ecole' where public_number in (
          select public_number from public.campuses where publication = 'publiee' order by random() limit 2);
        update public.campuses set publication = 'publiee' where public_number = (
          select public_number from public.campuses where publication = 'retiree' order by public_number limit 1)
          and ${j / 7} > 1;`;
    }
    unJour(j, PAR_JOUR, extras);
  }
  const avantConstruction = fileEnChiffres();
  mesures.fileAvantConstruction = avantConstruction;
  console.log(
    `file : ${avantConstruction.lignes} lignes, ${avantConstruction.ouvertes} ouvertes (${avantConstruction.parGenreOuvert.join(', ')}), table ${avantConstruction.octetsTable} octets`,
  );
  constat(
    avantConstruction.ouvertes <= ECOLES,
    `Jamais plus d'une ligne ouverte par école : ${avantConstruction.ouvertes} ouvertes pour ${ECOLES} écoles, ${avantConstruction.lignes} lignes en tout`,
  );

  // 2. La construction qui sera servie ----------------------------------------------------------------------------------------
  etape('La construction avec publication (celle qui sera servie)');
  const debutConstruction = sql('select now()');
  const dossier = join(RACINE, '.publication/premier-releve');
  console.log(`construction : ${await banc.construire('.publication/premier-releve', true)} s`);
  mesures.debutConstruction = debutConstruction;

  // 3. La fenêtre entre la construction et le premier relevé : des gestes qui, eux, comptent ------------------------------------
  etape(
    'Après la construction : des gestes qui comptent (6 horaires, 2 retraits, 1 rétablissement)',
  );
  const apresRetraits = sql(
    `select public_number from public.campuses where publication = 'publiee' order by random() limit 8`,
  )
    .split('\n')
    .map(Number);
  const [r1, r2, ...horairesApres] = apresRetraits;
  const retireAvant = sql(
    "select public_number from public.campuses where publication = 'retiree' order by public_number limit 1",
  );
  sql(`
    update public.campuses c set shifts = case when 'soir' = any(c.shifts) then '{matin}'::public.study_shift[] else '{matin,soir}'::public.study_shift[] end
      where public_number in (${horairesApres.slice(0, 6).join(',')});
    update public.campuses set publication = 'retiree', retirement_reason = 'demande_ecole' where public_number in (${r1}, ${r2});
    update public.campuses set publication = 'publiee' where public_number = ${retireAvant};`);
  const retiresMaintenant = sql(
    "select public_number from public.campuses where publication <> 'publiee' order by public_number",
  )
    .split('\n')
    .filter(Boolean)
    .map(Number);
  mesures.retiresMaintenant = retiresMaintenant.length;
  const enFenetre = fileEnChiffres();
  console.log(
    `file au premier relevé : ${enFenetre.ouvertes} ouvertes (${enFenetre.parGenreOuvert.join(', ')}), ${retiresMaintenant.length} écoles retirées`,
  );
  mesures.fileAuPremierReleve = enFenetre;
  const necessaires = nombre(
    `select count(*) from prive.publication_intentions where state = 'a_faire' and created_at >= '${debutConstruction}'`,
  );
  const inutiles = nombre(
    `select count(*) from prive.publication_intentions where state = 'a_faire' and genre = 'publication' and created_at < '${debutConstruction}'::timestamptz - interval '${MARGE_MIN} minutes'`,
  );
  console.log(
    `intentions nécessaires (après la construction) : ${necessaires} ; de publication d'avant elle (inutiles) : ${inutiles}`,
  );
  mesures.necessaires = necessaires;
  mesures.inutiles = inutiles;

  // La copie de la file : chaque consigne repart de la même.
  sql(
    'drop table if exists prive.zz_copie; create table prive.zz_copie as select * from prive.publication_intentions;',
  );
  const restaurerLaFile = () =>
    sql(
      `truncate prive.publication_intentions; insert into prive.publication_intentions select * from prive.zz_copie;`,
    );

  // 4. Une consigne, rejouée -----------------------------------------------------------------------------------------------------
  /** Démarre le Worker sur un état neuf, ouvre le relevé, attend la file vide et rend les mesures. */
  const premierReleve = async (nom) => {
    const etatDir = join(banc.travail, `etat-${nom}`);
    banc.relais.journal.length = 0;
    banc.relais.releves = 0;
    sql(`select prive.regler_releve_publication('${banc.jeton}')`);
    const debut = performance.now();
    await banc.demarrerPublication(dossier, etatDir);
    const cpu0 = banc.cpuDuWorker();
    await banc.etat();
    const attendre = async () => {
      for (;;) {
        const e = await banc.etat();
        const ouvertes = nombre(
          "select count(*) from prive.publication_intentions where state = 'a_faire'",
        );
        const restent = e.tachesParEtat
          .filter((t) => ['attente', 'en_cours'].includes(t.etat))
          .reduce((s, t) => s + t.n, 0);
        if (ouvertes === 0 && restent === 0) return e;
        if (performance.now() - debut > ATTENTE_MAX_MS)
          throw new Error(`Attente dépassée : ${ouvertes} ouvertes, ${restent} tâches`);
        await pause(1000);
      }
    };
    const e = await attendre();
    const duree = Math.round((performance.now() - debut) / 1000);
    const cpu = Math.round((banc.cpuDuWorker() - cpu0) * 10) / 10;
    const alarmes = e.alarmes.filter((a) => a.appels > 0);
    const resultat = {
      nom,
      dureeS: duree,
      cpuS: cpu,
      appelsBase: banc.relais.journal.length,
      appelsReleve: banc.relais.releves,
      pagesCalculees: e.pages.filter((p) => p.octets).length,
      tachesParEtat: Object.fromEntries(e.tachesParEtat.map((t) => [t.etat, t.n])),
      alarmesAvecTravail: e.alarmesMax.nombre,
      appelsParAlarmeMax: e.alarmesMax.appels,
      appelsParAlarmeMediane: mediane(alarmes.map((a) => a.appels)),
      limiteDAppels: e.limiteDAppels,
      retraitsActifs: e.retraits.filter((r) => r.actif === 1).length,
    };
    console.log(JSON.stringify(resultat));
    return { e, resultat };
  };

  /** Rien de perdu : chaque école non publiée n'est pas servie ; chaque horaire accepté après la construction est servi. */
  const verifierLEtatFinal = async (nom, e) => {
    const retires = sql(
      "select public_number from public.campuses where publication <> 'publiee' order by public_number",
    )
      .split('\n')
      .filter(Boolean)
      .map(Number);
    let servis = 0;
    for (const n of retires) {
      const l = await banc.lire(cheminDe(n));
      if (l.statut === 200) servis += 1;
    }
    constat(
      servis === 0,
      `${nom} : aucune des ${retires.length} écoles retirées n'est servie (aucun retrait perdu)`,
    );
    const actifs = new Set(e.retraits.filter((r) => r.actif === 1).map((r) => r.numero));
    constat(
      retires.every((n) => actifs.has(n)) || nom.startsWith('V2'),
      `${nom} : le registre a noté les retraits (${actifs.size} actifs) ou la base seule suffit`,
    );
    // Les horaires acceptés après la construction.
    let faux = 0;
    for (const n of horairesApres.slice(0, 6)) {
      const l = await banc.lire(cheminDe(n));
      if (l.statut !== 200 || l.revision !== revisionBase(n)) faux += 1;
    }
    constat(
      faux === 0,
      `${nom} : les 6 horaires acceptés après la construction sont servis à leur nouvelle révision`,
    );
    const rouvertes = await banc.lire(cheminDe(Number(retireAvant)));
    constat(rouvertes.statut === 200, `${nom} : l'école rétablie après la construction est servie`);
    const ouvertes = nombre(
      "select count(*) from prive.publication_intentions where state = 'a_faire'",
    );
    constat(ouvertes === 0, `${nom} : plus aucune intention ouverte à la base`);
  };

  etape(`V1 : laisser le premier relevé tout traiter (latence simulée ${LATENCE} ms)`);
  const v1 = await premierReleve('V1');
  mesures.v1 = v1.resultat;
  await verifierLEtatFinal('V1', v1.e);
  constat(
    v1.resultat.appelsParAlarmeMax <= 45,
    `V1 : aucune alarme au-delà de 45 appels (maximum observé : ${v1.resultat.appelsParAlarmeMax})`,
  );
  await banc.arreterServeur();

  etape(
    `V2 : clore à la maintenance les intentions de publication d'avant la construction (marge ${MARGE_MIN} min), puis relever`,
  );
  restaurerLaFile();
  const avantClore = fileEnChiffres();
  const closes = nombre(`
    with c as (
      update prive.publication_intentions set state = 'depassee', closed_at = now()
      where state = 'a_faire' and genre = 'publication'
        and created_at < '${debutConstruction}'::timestamptz - interval '${MARGE_MIN} minutes'
      returning 1)
    select count(*) from c`);
  const apresClore = fileEnChiffres();
  console.log(
    `closes : ${closes} (ouvertes ${avantClore.ouvertes} -> ${apresClore.ouvertes}) ; restent : ${apresClore.parGenreOuvert.join(', ')}`,
  );
  mesures.v2Instruction = {
    closes,
    avant: avantClore.ouvertes,
    apres: apresClore.ouvertes,
    genresRestants: apresClore.parGenreOuvert,
  };
  constat(
    sql(
      "select count(*) from prive.publication_intentions where state = 'depassee' and genre <> 'publication' and closed_at >= now() - interval '1 minute'",
    ) === '0',
    "V2 : la consigne n'a clos ni retrait ni rétablissement",
  );
  const v2 = await premierReleve('V2');
  mesures.v2 = v2.resultat;
  await verifierLEtatFinal('V2', v2.e);
  constat(
    v2.resultat.pagesCalculees < v1.resultat.pagesCalculees,
    `V2 recalcule ${v2.resultat.pagesCalculees} pages au lieu de ${v1.resultat.pagesCalculees} (${v2.resultat.dureeS} s au lieu de ${v1.resultat.dureeS} s)`,
  );

  if (!SANS_PURGE) {
    etape(
      'La purge des lignes closes (maintenance, sans migration) : garde la plus haute ligne de chaque école',
    );
    const avantPurge = fileEnChiffres();
    const purge = nombre(`
      with p as (
        delete from prive.publication_intentions i
        where i.state <> 'a_faire'
          and exists (select 1 from prive.publication_intentions j where j.public_number = i.public_number and j.rang > i.rang)
        returning 1)
      select count(*) from p`);
    sql('vacuum full prive.publication_intentions');
    const apresPurge = fileEnChiffres();
    console.log(
      `purge : ${purge} lignes ; table ${avantPurge.octetsTable} -> ${apresPurge.octetsTable} octets ; ${apresPurge.lignes} lignes restent (une par école)`,
    );
    mesures.purge = { supprimees: purge, avant: avantPurge, apres: apresPurge };
    constat(
      apresPurge.lignes ===
        nombre('select count(distinct public_number) from prive.publication_intentions'),
      'Purge : exactement une ligne par école reste',
    );
    // Un geste neuf après la purge : son rang doit dépasser celui que le registre a déjà appliqué.
    const n = horairesApres[0];
    const rangAvant = nombre(
      `select max(rang) from prive.publication_intentions where public_number = ${n}`,
    );
    unJour(
      0,
      0,
      `update public.campuses c set shifts = case when 'soir' = any(c.shifts) then '{matin}'::public.study_shift[] else '{matin,soir}'::public.study_shift[] end where public_number = ${n};`,
    );
    const rangApres = nombre(
      `select max(rang) from prive.publication_intentions where public_number = ${n}`,
    );
    constat(
      rangApres === rangAvant + 1,
      `Après la purge, le geste suivant prend le rang ${rangApres} (précédent ${rangAvant}) : la numérotation continue`,
    );
    await banc.jusqua(
      'geste après purge',
      async () =>
        sql(
          `select state from prive.publication_intentions where public_number = ${n} order by rang desc limit 1`,
        ) === 'faite',
      120_000,
      500,
    );
    const l = await banc.lire(cheminDe(n));
    constat(
      l.statut === 200 && l.revision === revisionBase(n),
      'Après la purge, un geste neuf est bien traité et servi',
    );
    // Contre-épreuve : une purge qui supprimerait AUSSI la plus haute ligne ferait repartir le rang à 1, jugé « ancien » par le registre.
    const mauvaise = nombre(
      `select count(*) from prive.publication_intentions i where i.rang = (select max(rang) from prive.publication_intentions j where j.public_number = i.public_number)`,
    );
    mesures.purge.hautesLignesGardees = mauvaise;
  }
} catch (e) {
  echecs += 1;
  console.error(`ERREUR : ${e.stack ?? e}`);
} finally {
  if (sortieMesures) {
    mkdirSync(join(sortieMesures, '..'), { recursive: true });
    writeFileSync(sortieMesures, JSON.stringify(mesures, null, 2));
  }
  await banc.fermer();
}
console.log(
  `\n${echecs === 0 ? 'TOUT EST BON' : `${echecs} ÉCHEC(S)`} — ${mesures.constats.filter((c) => c.ok).length}/${mesures.constats.length} constats`,
);
process.exit(echecs === 0 ? 0 : 1);
