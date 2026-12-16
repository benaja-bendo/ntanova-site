#!/usr/bin/env node
// Lot 3c (ticket 316), critère 7 : le PASSAGE COMPLET en local, dans l'ordre où la séance en ligne le fera.
//   site statique (celui d'aujourd'hui)  →  publication ciblée  →  retour `aucun`  →  publication ciblée de nouveau.
// Une même pile éphémère, un même état durable du registre (comme le Worker de production qui garde son registre d'une mise en
// ligne à l'autre), quatre constructions. L'exercice prouve que, l'ordre écrit étant suivi, AUCUNE école retirée ne se voit :
//   - ciblée : un retrait est visible à l'adresse sans attendre ;
//   - retour : la construction est refaite DEPUIS LA BASE avant de passer à `aucun` (contre-épreuve : sans cette reconstruction,
//     l'école retirée revient, d'où l'ordre écrit et l'interdiction du retour arrière de version chez Cloudflare) ;
//   - ciblée de nouveau : un horaire changé pendant `aucun` est servi à sa dernière révision, jamais à celle que le registre avait
//     gardée d'avant ; une école retirée pendant `aucun` n'est pas servie.
//
//   node outils/recette/exercice-passage.mjs [--journal fichier] [--mesures fichier.json]
import { writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { creerBanc, RACINE } from './banc-publication.mjs';

const arg = (nom, defaut) => {
  const i = process.argv.indexOf(`--${nom}`);
  return i >= 0 ? process.argv[i + 1] : defaut;
};
const banc = creerBanc({ nom: 'passage', port: 4491, portRelais: 4492, portInspecteur: 9491 });
const sql = (q) => banc.sql(q);
const nombre = (q) => Number(sql(q));
const mesures = {};
let echecs = 0;
const constat = (vrai, texte) => {
  if (!vrai) echecs += 1;
  console.log(`${vrai ? 'OK    ' : 'ÉCHEC '} ${texte}`);
};
const etape = (t) => console.log(`\n— ${t}`);

const ECOLES = 8;
// Les écoles du scénario, par rang de semis ; leur numéro public est tiré par la base et se lit après le semis (voir `numeroDe`).
let X; // retirée pendant la publication ciblée
let Y; // horaires changés, deux fois
let W; // témoin : ne change jamais
let V; // retirée pendant `aucun`
const numeroDe = (i) =>
  Number(sql(`select public_number from public.campuses where slug = 'exemple-ecole-${i}'`));
const chemin = (n) =>
  `/ecoles/${sql(`select slug || '-' || public_number from public.campuses where public_number = ${n}`)}/`;
const bascule = (n) =>
  sql(
    `update public.campuses set shifts = case when 'soir' = any(shifts) then '{matin}'::public.study_shift[] else '{matin,soir}'::public.study_shift[] end where public_number = ${n}`,
  );
const retirer = (n) =>
  sql(
    `update public.campuses set publication = 'retiree', retirement_reason = 'demande_ecole' where public_number = ${n}`,
  );
const horairesBase = (n) =>
  sql(`select array_to_string(shifts, ',') from public.campuses where public_number = ${n}`);
const revisionBase = (n) =>
  sql(`select shifts_revision from public.campuses where public_number = ${n}`);
const horairesServis = (html) => /data-horaires-servis="([^"]*)"/.exec(html)?.[1] ?? null;
const voir = async (n) => {
  const l = await banc.lire(chemin(n));
  return { ...l, horaires: l.statut === 200 ? horairesServis(l.html) : null };
};
const ouvertes = () =>
  nombre("select count(*) from prive.publication_intentions where state = 'a_faire'");
const pause = (ms) => new Promise((r) => setTimeout(r, ms));
const sansDate = (html) => html.replaceAll(/ data-construite-le="[^"]*"/g, '');

let code = 1;
try {
  etape('Pile éphémère, huit écoles fictives');
  await banc.ouvrir();
  banc.pile(['vider', 'source']);
  banc.semerEcoles(ECOLES);
  [X, Y, W, V] = [1, 2, 3, 4].map(numeroDe);
  sql(`update prive.reglages_vitrine set origine_publique = '${banc.origine}'`);
  sql('delete from prive.publication_intentions');
  const etatDir = join(banc.travail, 'etat-registre');
  const dossier = (nom) => join(RACINE, '.publication', nom);

  // 0. Le site statique d'aujourd'hui -------------------------------------------------------------------------------------------
  etape('0. Le site statique (la construction ordinaire, comme aujourd’hui)');
  const t0 = await banc.construire('.publication/passage-statique', false);
  await banc.servirStatique(dossier('passage-statique'));
  const h0 = { x: await voir(X), y: await voir(Y), w: await voir(W) };
  constat(
    h0.x.statut === 200 && h0.y.statut === 200,
    `Statique : les écoles ${X} et ${Y} sont servies (construction ${t0} s)`,
  );
  const horairesY0 = h0.y.horaires;
  const empreinteW = sansDate(h0.w.html);

  // 1. La publication ciblée ----------------------------------------------------------------------------------------------------
  etape('1. La publication ciblée (construction 1) : un horaire change, une école est retirée');
  console.log(`construction : ${await banc.construire('.publication/passage-cible-1', true)} s`);
  sql(`select prive.regler_releve_publication('${banc.jeton}')`);
  await banc.demarrerPublication(dossier('passage-cible-1'), etatDir, {
    PUBLICATION_PERIMETRE: 'fiches',
    PUBLICATION_RELEVE_S: '5',
  });
  bascule(Y);
  retirer(X);
  const retraitX = await banc.jusqua(
    `école ${X} fermée`,
    async () => (await voir(X)).statut === 404,
    30_000,
    200,
  );
  constat(Boolean(retraitX), `Ciblée : l'école retirée (${X}) répond 404`);
  await banc.jusqua('file vide', () => ouvertes() === 0, 90_000, 500);
  const y1 = await voir(Y);
  constat(
    y1.horaires === horairesBase(Y) && y1.horaires !== horairesY0,
    `Ciblée : l'école ${Y} est servie avec ses nouveaux horaires (${horairesY0} → ${y1.horaires})`,
  );
  constat(
    y1.origine === 'calculee',
    `Ciblée : la page de l'école ${Y} vient du calcul (« ${y1.origine} »)`,
  );
  constat(
    sansDate((await voir(W)).html) === empreinteW,
    `Ciblée : l'école témoin ${W} n'a pas bougé`,
  );

  // 2. Contre-épreuve : le retour sans reconstruire ---------------------------------------------------------------------------------
  etape(
    '2. Contre-épreuve : repasser à `aucun` SANS reconstruire (ou revenir à une version antérieure) fait revenir l’école retirée',
  );
  await banc.demarrerPublication(dossier('passage-cible-1'), etatDir, {
    PUBLICATION_PERIMETRE: 'aucun',
    PUBLICATION_RELEVE_S: '5',
  });
  const xSansReconstruire = await voir(X);
  constat(
    xSansReconstruire.statut === 200,
    `Sans reconstruire, \`aucun\` sert la construction 1 : l'école retirée (${X}) revient (${xSansReconstruire.statut}). C'est pourquoi l'ordre écrit reconstruit d'abord.`,
  );
  mesures.contreEpreuve = { retiree: X, statutSansReconstruire: xSansReconstruire.statut };

  // 3. L'ordre écrit : reconstruire depuis la base, puis `aucun` ---------------------------------------------------------------------
  etape('3. L’ordre écrit : reconstruire depuis la base (construction 2), puis `aucun`');
  console.log(`construction : ${await banc.construire('.publication/passage-cible-2', true)} s`);
  await banc.demarrerPublication(dossier('passage-cible-2'), etatDir, {
    PUBLICATION_PERIMETRE: 'aucun',
    PUBLICATION_RELEVE_S: '5',
  });
  const x3 = await voir(X);
  constat(
    x3.statut === 404,
    `Aucun, après reconstruction : l'école retirée (${X}) répond ${x3.statut} (elle n'est plus dans la construction)`,
  );
  const y3 = await voir(Y);
  constat(
    y3.statut === 200 && y3.horaires === horairesBase(Y),
    `Aucun : l'école ${Y} montre les horaires de la base au moment de la construction (${y3.horaires})`,
  );
  constat(
    y3.origine === 'construite',
    `Aucun : la page vient des fichiers construits (« ${y3.origine} »)`,
  );
  constat(
    sansDate((await voir(W)).html) === empreinteW,
    `Aucun : l'école témoin ${W} n'a pas bougé`,
  );

  // 4. Pendant `aucun` : le site se comporte comme avant le lot ----------------------------------------------------------------------
  etape(
    '4. Pendant `aucun`, le consommateur arrêté : un horaire change, une école est retirée ; comme avant le lot, cela attend la construction suivante',
  );
  sql('select prive.regler_releve_publication(null)');
  bascule(Y);
  retirer(V);
  await pause(15_000);
  const vPendant = await voir(V);
  const yPendant = await voir(Y);
  constat(
    ouvertes() === 2,
    `Les 2 gestes attendent dans la file, personne ne relève (${ouvertes()} ouvertes)`,
  );
  constat(
    vPendant.statut === 200,
    `Aucun : l'école retirée pendant la période (${V}) reste lisible jusqu'à la construction suivante (${vPendant.statut}), comme avant le lot`,
  );
  constat(
    yPendant.horaires !== horairesBase(Y),
    `Aucun : les nouveaux horaires de l'école ${Y} n'apparaissent pas avant la construction suivante`,
  );
  mesures.pendantAucun = {
    retiree: V,
    statut: vPendant.statut,
    horairesServis: yPendant.horaires,
    horairesBase: horairesBase(Y),
  };

  // 5. La publication ciblée de nouveau ---------------------------------------------------------------------------------------------
  etape('5. La publication ciblée de nouveau (construction 3, même registre)');
  const revisionAttendue = revisionBase(Y);
  console.log(`construction : ${await banc.construire('.publication/passage-cible-3', true)} s`);
  await banc.demarrerPublication(dossier('passage-cible-3'), etatDir, {
    PUBLICATION_PERIMETRE: 'fiches',
    PUBLICATION_RELEVE_S: '5',
  });
  // Avant même que le consommateur revienne : la construction est neuve, le registre garde encore la page d'avant `aucun`.
  const yAvantReleve = await voir(Y);
  constat(
    yAvantReleve.statut === 200 &&
      yAvantReleve.horaires === horairesBase(Y) &&
      yAvantReleve.revision === revisionAttendue,
    `Au déploiement, avant tout relevé : l'école ${Y} est servie à sa dernière révision, pas à la page que le registre gardait (${yAvantReleve.origine})`,
  );
  const vAvantReleve = await voir(V);
  constat(
    vAvantReleve.statut === 404,
    `Au déploiement, avant tout relevé : l'école retirée pendant aucun (${V}) répond ${vAvantReleve.statut}`,
  );
  sql(`select prive.regler_releve_publication('${banc.jeton}')`);
  await banc.jusqua('relevé et file vides', () => ouvertes() === 0, 90_000, 500);
  for (const [n, nom] of [
    [X, 'retirée avant le retour'],
    [V, 'retirée pendant aucun'],
  ]) {
    const v = await voir(n);
    constat(v.statut === 404, `Ciblée de nouveau : l'école ${n} (${nom}) répond ${v.statut}`);
  }
  const y5 = await voir(Y);
  constat(
    y5.statut === 200 && y5.horaires === horairesBase(Y),
    `Ciblée de nouveau : l'école ${Y} montre les horaires de la base (${y5.horaires})`,
  );
  constat(
    y5.revision === revisionAttendue,
    `Ciblée de nouveau : l'école ${Y} est servie à sa dernière révision, pas à celle gardée d'avant`,
  );
  constat(
    sansDate((await voir(W)).html) === empreinteW,
    `Ciblée de nouveau : l'école témoin ${W} n'a pas bougé`,
  );
  const toutes = [];
  for (let n = 1; n <= ECOLES; n += 1) {
    const publiee =
      sql(`select publication from public.campuses where public_number = ${n}`) === 'publiee';
    const v = await voir(n);
    toutes.push({ n, publiee, statut: v.statut });
  }
  const visiblesRetirees = toutes.filter((t) => !t.publiee && t.statut !== 404 && t.statut !== 410);
  constat(
    visiblesRetirees.length === 0,
    `Aucune école retirée n'est visible (${toutes.filter((t) => !t.publiee).length} retirées, ${visiblesRetirees.length} visibles) ; les ${toutes.filter((t) => t.publiee).length} autres répondent ${[...new Set(toutes.filter((t) => t.publiee).map((t) => t.statut))].join(', ')}`,
  );
  constat(
    nombre("select count(*) from prive.publication_intentions where state = 'a_faire'") === 0,
    'Plus aucune intention ouverte à la base',
  );

  const fichier = arg('mesures');
  if (fichier) writeFileSync(fichier, JSON.stringify({ ...mesures, echecs }, null, 2));
  console.log(`\n${echecs === 0 ? 'TOUT EST BON' : `${echecs} CONSTAT(S) EN ÉCHEC`}`);
  code = echecs === 0 ? 0 : 1;
} catch (e) {
  console.error(e.stack ?? String(e));
} finally {
  await banc.fermer();
}
process.exit(code);
