#!/usr/bin/env node
// Lot 3c (ticket 316), critère 8 : le CHANGEMENT DE CONSOMMATEUR de la file des intentions, de l'essai ciblé à la production.
// Deux Worker locaux (A = « essai », B = « production »), deux états durables séparés, une seule pile éphémère, un seul jeton valide
// à la base à la fois. L'exercice prouve, dans l'ordre écrit de B-SEANCE.md :
//   1. A relève et publie avec son jeton T1 ;
//   2. la base passe à T2 : l'ancien jeton T1 est REFUSÉ (« Relevé fermé »), A ne traite plus rien, sans rien perdre ;
//   3. des gestes posés pendant l'intervalle (horaires, retrait) attendent dans la file, le retrait est visible tout de suite à
//      l'adresse d'A comme de B (les droits viennent de la base) ;
//   4. B démarre avec T2 : il traite tout ce qui attend, une fois ; aucune intention n'est traitée par les deux ;
//   5. l'ORDRE INVERSE (le secret du Worker déposé avant que la base ait le nouveau jeton, ou l'inverse) : le relevé est refusé, recule
//      d'au plus quatre intervalles, puis rattrape tout quand les deux jetons se rejoignent.
//
//   node outils/recette/exercice-consommateur.mjs [--ecoles 12] [--journal fichier] [--mesures fichier.json]
import { writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { randomUUID } from 'node:crypto';
import { creerBanc, RACINE } from './banc-publication.mjs';

const arg = (nom, defaut) => {
  const i = process.argv.indexOf(`--${nom}`);
  return i >= 0 ? process.argv[i + 1] : defaut;
};
const ECOLES = Number(arg('ecoles', 12));
const RELEVE_S = 5; // l'intervalle du relevé, resserré pour l'exercice (15 s en vrai)
const pause = (ms) => new Promise((r) => setTimeout(r, ms));

if (!process.env.NTANOVA_RECETTE_JETON) {
  console.error(
    'Prendre d’abord le verrou de recette : outils/recette/pile-ephemere.sh verrouiller (puis exporter NTANOVA_RECETTE_JETON).',
  );
  process.exit(2);
}
const A = creerBanc({ nom: 'consommateur-a', port: 4491, portRelais: 4492, portInspecteur: 9491 });
const B = creerBanc({ nom: 'consommateur-b', port: 4493, portRelais: 4494, portInspecteur: 9493 });
const T1 = `${randomUUID()}${randomUUID()}`;
const T2 = `${randomUUID()}${randomUUID()}`;
const T3 = `${randomUUID()}${randomUUID()}`;
const mesures = { relevesSecondes: RELEVE_S };
let echecs = 0;
const constat = (vrai, texte) => {
  if (!vrai) echecs += 1;
  console.log(`${vrai ? 'OK    ' : 'ÉCHEC '} ${texte}`);
};
const etape = (t) => console.log(`\n— ${t}`);
const sql = (q) => A.sql(q);
const nombre = (q) => Number(sql(q));
const reglerJeton = (jeton) =>
  sql(
    jeton === null
      ? 'select prive.regler_releve_publication(null)'
      : `select prive.regler_releve_publication('${jeton}')`,
  );
const chemin = (n) =>
  `/ecoles/${sql(`select slug || '-' || public_number from public.campuses where public_number = ${n}`)}/`;
const bascule = (n) =>
  sql(
    `update public.campuses set shifts = case when 'soir' = any(shifts) then '{matin}'::public.study_shift[] else '{matin,soir}'::public.study_shift[] end where public_number = ${n}`,
  );
const revisionBase = (n) =>
  sql(`select shifts_revision from public.campuses where public_number = ${n}`);
const ouvertes = () =>
  nombre("select count(*) from prive.publication_intentions where state = 'a_faire'");
const numeros = () =>
  sql('select public_number from public.campuses order by public_number').split('\n').map(Number);

/** Une visite à l'adresse d'un Worker : statut, révision lue, origine. */
const visite = async (banc, n) => {
  const l = await banc.lire(chemin(n));
  return { statut: l.statut, revision: l.revision, origine: l.origine };
};
const toutLesAppliques = async (banc) =>
  new Set(((await banc.etat()).appliques ?? []).map((a) => `${a.numero}#${a.rang}`));
const releveDe = async (banc) => (await banc.etat()).releves;

/** Le jeton refusé à la base, par la même porte que le Worker (REST, clé publiable). */
const refuse = async (jeton) => {
  const r = await fetch(`${A.S.API_URL}/rest/v1/rpc/read_publication_intentions`, {
    method: 'POST',
    headers: { apikey: A.S.PUBLISHABLE_KEY, 'Content-Type': 'application/json' },
    body: JSON.stringify({ p_jeton: jeton }),
  });
  return { statut: r.status, corps: (await r.text()).slice(0, 160) };
};

let code = 1;
try {
  etape('Pile éphémère, écoles fictives, une construction avec publication');
  await A.ouvrir();
  B.S = A.S;
  A.pile(['vider', 'source']);
  A.semerEcoles(ECOLES);
  sql(`update prive.reglages_vitrine set origine_publique = 'http://127.0.0.1:4491'`);
  sql('delete from prive.publication_intentions');
  const dossier = join(RACINE, '.publication/consommateur');
  console.log(`construction : ${await A.construire('.publication/consommateur', true)} s`);
  const N = numeros();
  const reglages = (jeton) => ({
    PUBLICATION_RELEVE_JETON: jeton,
    PUBLICATION_RELEVE_S: String(RELEVE_S),
  });

  // 1. A relève avec T1 ---------------------------------------------------------------------------------------------------------
  etape('1. L’essai (A) relève avec le jeton T1');
  reglerJeton(T1);
  await A.demarrerPublication(dossier, join(A.travail, 'etat-a'), reglages(T1));
  await A.cron();
  const six = N.slice(0, 6);
  for (const n of six) bascule(n);
  await A.jusqua('A traite les six horaires', () => ouvertes() === 0, 90_000, 500);
  for (const n of six) {
    const v = await visite(A, n);
    constat(
      v.statut === 200 && v.revision === revisionBase(n) && v.origine === 'calculee',
      `A sert l'école ${n} à sa nouvelle révision (page calculée)`,
    );
  }
  const appliquesA1 = await toutLesAppliques(A);
  constat(appliquesA1.size === 6, `A a appliqué ${appliquesA1.size} intentions (6 attendues)`);

  // 2. La base passe à T2 : T1 est refusé ------------------------------------------------------------------------------------------
  etape(
    '2. Le geste écrit : la base reçoit T2 ; l’ancien jeton T1 est refusé, A ne relève plus rien',
  );
  reglerJeton(T2);
  const r1 = await refuse(T1);
  constat(
    r1.statut >= 400 && /Relevé fermé|42501/.test(r1.corps),
    `T1 refusé à la base : ${r1.statut} ${r1.corps.replaceAll('\n', ' ')}`,
  );
  const r2 = await refuse(T2);
  constat(r2.statut === 200, `T2 accepté à la base : ${r2.statut}`);
  // T2 vient d'être lu par le test : lire la file ne retire rien (une présentation ne clôt jamais), mais compte comme une présentation.

  // 3. Pendant l'intervalle : des gestes qui comptent -------------------------------------------------------------------------------
  etape(
    '3. Pendant l’intervalle (personne ne relève) : 3 horaires, 1 retrait ; rien ne se perd, le retrait est immédiat',
  );
  const fenetre = N.slice(6, 9);
  const retire = N[9];
  for (const n of fenetre) bascule(n);
  sql(
    `update public.campuses set publication = 'retiree', retirement_reason = 'demande_ecole' where public_number = ${retire}`,
  );
  await pause(RELEVE_S * 1000 * 5);
  const eA = await A.etat();
  constat(
    ouvertes() === 4,
    `Les 4 gestes de l'intervalle attendent dans la file (${ouvertes()} ouvertes)`,
  );
  const appliquesA2 = await toutLesAppliques(A);
  constat(
    appliquesA2.size === 6,
    `A n'a rien appliqué de plus avec l'ancien jeton (${appliquesA2.size} intentions appliquées)`,
  );
  constat(
    eA.releves.echecs >= 1,
    `A signale ses relevés refusés (échecs ${eA.releves.echecs}, erreur « ${eA.releves.erreur} »)`,
  );
  mesures.refusDeA = { echecs: eA.releves.echecs, erreur: eA.releves.erreur };
  const vRetireA = await visite(A, retire);
  constat(
    vRetireA.statut === 404,
    `Le retrait est visible tout de suite à l'adresse d'A, sans relevé (${vRetireA.statut})`,
  );

  // 4. B démarre avec T2 ----------------------------------------------------------------------------------------------------------
  etape('4. La production (B) démarre avec T2 : elle traite ce qui attend, une seule fois');
  const debutB = performance.now();
  await B.demarrerPublication(dossier, join(B.travail, 'etat-b'), reglages(T2));
  await B.cron();
  await A.jusqua('B traite la file', () => ouvertes() === 0, 120_000, 500);
  mesures.rattrapageDeBSecondes = Math.round((performance.now() - debutB) / 1000);
  for (const n of fenetre) {
    const v = await visite(B, n);
    constat(
      v.statut === 200 && v.revision === revisionBase(n),
      `B sert l'école ${n} (posée pendant l'intervalle) à sa nouvelle révision`,
    );
  }
  const vRetireB = await visite(B, retire);
  constat(
    vRetireB.statut === 404,
    `B répond 404 pour l'école retirée pendant l'intervalle (${vRetireB.statut})`,
  );
  const appliquesB = await toutLesAppliques(B);
  constat(
    appliquesB.size === 4,
    `B a appliqué ${appliquesB.size} intentions (4 attendues : 3 horaires, 1 retrait)`,
  );
  const doubles = [...appliquesB].filter((x) => appliquesA2.has(x));
  constat(
    doubles.length === 0,
    `Aucune intention traitée par les deux (${doubles.length} en commun)`,
  );
  const fermees = nombre("select count(*) from prive.publication_intentions where state = 'faite'");
  constat(
    fermees === 10,
    `À la base, chaque intention est close une fois : ${fermees} closes pour 10 gestes`,
  );
  const eB = await B.etat();
  constat(eB.releves.echecs === 0, `B relève sans échec (échecs ${eB.releves.echecs})`);
  const pagesA = new Set((await A.etat()).pages.map((p) => p.numero));
  const pagesB = new Set(eB.pages.map((p) => p.numero));
  // Ce qui prouve « une seule fois » : aucune tâche de PUBLICATION de B pour une école qu'A a déjà traitée. B recalcule bien certaines
  // de ces pages, mais comme VOISINES de l'école retirée (« retrait de N ») : c'est voulu, leur section « Écoles proches » change.
  const refaites = eB.taches.filter(
    (t) => six.includes(t.numero) && (t.motif === 'publication' || t.motif.startsWith('reprise')),
  );
  const parVoisinage = eB.taches.filter(
    (t) => six.includes(t.numero) && /^(retrait|rétablissement) de /.test(t.motif),
  );
  constat(
    refaites.length === 0,
    `B ne refait aucune des 6 publications déjà faites par A (${refaites.length} tâche de publication sur ces écoles ; ${parVoisinage.length} pages recalculées parce que voisines de l'école retirée, ce qui est voulu ; ${pagesB.size} pages calculées par B en tout)`,
  );
  mesures.appliques = {
    a: appliquesA2.size,
    b: appliquesB.size,
    communes: doubles.length,
    pagesA: pagesA.size,
    pagesB: pagesB.size,
  };

  // 5. L'ordre inversé : le jeton du Worker déposé AVANT celui de la base ------------------------------------------------------------
  etape(
    '5. Ordre inversé : B reçoit T3 avant que la base l’ait ; le relevé est refusé, recule, puis rattrape à l’arrivée de T3',
  );
  const dernier = N.slice(10, 12);
  await B.demarrerPublication(dossier, join(B.travail, 'etat-b'), reglages(T3));
  await B.cron();
  for (const n of dernier) bascule(n);
  const debutRefus = performance.now();
  await B.jusqua('B refusé', async () => ((await releveDe(B))?.echecs ?? 0) >= 2, 90_000, 500);
  const eRefus = await releveDe(B);
  constat(eRefus.echecs >= 2, `B refusé : ${eRefus.echecs} échecs, erreur « ${eRefus.erreur} »`);
  constat(ouvertes() === dernier.length, `Les gestes attendent (${ouvertes()} ouvertes)`);
  const recul = (eRefus.prochain - Date.now()) / 1000;
  mesures.reculObservePrisS = Math.round(recul);
  constat(
    recul <= RELEVE_S * 4 + 1,
    `Le recul ne dépasse pas 4 intervalles (prochain relevé dans ${Math.round(recul)} s, borne ${RELEVE_S * 4} s)`,
  );
  reglerJeton(T3);
  const debutRetour = performance.now();
  await B.jusqua('B rattrape', () => ouvertes() === 0, 120_000, 500);
  mesures.rattrapageApresJetonSecondes = Math.round((performance.now() - debutRetour) / 1000);
  mesures.refusAvantRetourSecondes = Math.round((debutRetour - debutRefus) / 1000);
  for (const n of dernier) {
    const v = await visite(B, n);
    constat(
      v.statut === 200 && v.revision === revisionBase(n),
      `Après T3, B sert l'école ${n} à sa nouvelle révision`,
    );
  }
  constat((await releveDe(B)).echecs === 0, 'Après T3, les échecs du relevé sont remis à zéro');
  console.log(
    `rattrapage une fois T3 posé : ${mesures.rattrapageApresJetonSecondes} s (borne : ${RELEVE_S * 4} s + un calcul)`,
  );

  const bilan = { ...mesures, echecs };
  const fichier = arg('mesures');
  if (fichier) writeFileSync(fichier, JSON.stringify(bilan, null, 2));
  console.log(
    `\n${echecs === 0 ? 'TOUT EST BON' : `${echecs} CONSTAT(S) EN ÉCHEC`} — ${JSON.stringify(mesures)}`,
  );
  code = echecs === 0 ? 0 : 1;
} catch (e) {
  console.error(e.stack ?? String(e));
} finally {
  await B.fermer();
  await A.fermer();
}
process.exit(code);
