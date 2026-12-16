#!/usr/bin/env node
// Lot 3c (ticket 316), critère 7 : le PASSAGE COMPLET en local, dans l'ordre où la séance en ligne le fera.
//   site statique (celui d'aujourd'hui)  →  publication ciblée  →  retour `aucun`  →  publication ciblée de nouveau.
// Une même pile éphémère, un même état durable du registre (comme le Worker de production qui garde son registre d'une mise en
// ligne à l'autre), quatre constructions. L'exercice prouve que, l'ordre écrit étant suivi, AUCUNE école retirée ne se voit :
//   - ciblée : un retrait est visible à l'adresse sans attendre ; un nom changé sert à sa nouvelle adresse, l'ancienne y renvoie ;
//   - retour : la construction est refaite DEPUIS LA BASE avant de passer à `aucun` (contre-épreuve : sans cette reconstruction,
//     l'école retirée revient, d'où l'ordre écrit et l'interdiction du retour arrière de version chez Cloudflare) ;
//   - ciblée de nouveau : un horaire changé pendant `aucun` est servi à sa dernière révision, jamais à celle que le registre avait
//     gardée d'avant ; une école retirée pendant `aucun` n'est pas servie.
// Anciennes adresses et retraits sont aussi lus par deux vrais navigateurs, après l'annulation et au retour du ciblé.
//
//   node outils/recette/exercice-passage.mjs [--journal fichier] [--mesures fichier.json]
import { writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { creerBanc, RACINE } from './banc-publication.mjs';
import { NAVIGATEURS, verifierApresAnnulation } from './navigateurs-recette.mjs';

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

const ECOLES = 9;
// Les écoles du scénario, par rang de semis ; leur numéro public est tiré par la base et se lit après le semis (voir `numeroDe`).
let X; // retirée pendant la publication ciblée
let Y; // horaires changés, deux fois
let W; // témoin : ne change jamais
let V; // retirée pendant `aucun`
let Z; // renommée pendant la publication ciblée : sa nouvelle adresse sert, l'ancienne renvoie vers elle, avant comme après le retour
const NOM_Z = '[Exemple] École renommée du passage';
let cheminZ0 = '';
let cheminZ1 = '';
let U; // renommée PUIS retirée : ni son ancienne adresse ni la nouvelle ne doivent la servir, avant comme après l'annulation
const NOM_U = '[Exemple] École renommée puis retirée';
let cheminU0 = '';
let cheminU1 = '';
let K; // gardée d'une fusion : l'ancienne adresse du doublon M mène à elle, avant comme après le retour
let M; // doublon fusionné dans K : sa fiche ne se sert plus
let N; // ajoutée (publiée) après la construction : « une première publication attend la construction », sans demande dans la file
let cheminK = '';
let cheminM = '';
let nomK = '';
let nomX = '';
let slugU0;
let nomN = '';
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
const nomDe = (n) =>
  sql(
    `select name from public.institutions where id = (select institution_id from public.campuses where public_number = ${n})`,
  );
/** L'état public que laisse \`public.merge_campuses\` (qui exige une session d'administration, absente de ce banc) : le doublon retiré, remplacé par l'école gardée. */
const fusionner = (doublon, gardee) =>
  sql(
    `update public.campuses set publication = 'retiree', retired_at = now(), retirement_reason = 'doublon',
       replaced_by_campus_id = (select id from public.campuses where public_number = ${gardee}) where public_number = ${doublon}`,
  );
const horairesBase = (n) =>
  sql(`select array_to_string(shifts, ' ') from public.campuses where public_number = ${n}`);
const revisionBase = (n) =>
  sql(`select shifts_revision from public.campuses where public_number = ${n}`);
const horairesServis = (html) => /data-horaires-servis="([^"]*)"/.exec(html)?.[1] ?? null;
const voir = async (n) => {
  const l = await banc.lire(chemin(n));
  return { ...l, horaires: l.statut === 200 ? horairesServis(l.html) : null };
};
const renommer = (n, nom) =>
  sql(
    `update public.institutions set name = '${nom}', updated_at = now() where id = (select institution_id from public.campuses where public_number = ${n});
     update public.campuses c set slug = prive.slug_campus_renomme(c.id, c.division_id, '${nom}'), updated_at = now() where public_number = ${n}`,
  );
/**
 * Une ancienne adresse mène à la nouvelle (anciennes adresses, avant et après le retour) : nom changé ou doublon fusionné.
 * Ciblée : le Worker renvoie lui-même (307). Statique (`aucun`, après reconstruction) : comme avant le lot, la construction écrit une
 * page de renvoi (200) dont la balise `refresh` et l'adresse canonique pointent vers la nouvelle adresse, sans JavaScript.
 */
const verifierRenvoi = async (
  contexte,
  quoi,
  adresseAncienne,
  adresseNouvelle,
  titreAttendu,
  { statique = false } = {},
) => {
  const nouvelle = await banc.lire(adresseNouvelle);
  const titre = /<title>([^<]*)<\/title>/.exec(nouvelle.html)?.[1] ?? '';
  constat(
    nouvelle.statut === 200 && titre.includes(titreAttendu),
    `${contexte} : la fiche ${quoi} répond ${nouvelle.statut} à sa nouvelle adresse (« ${titre} »)`,
  );
  const ancienne = await banc.lire(adresseAncienne);
  const lieu = ancienne.entetes.get('location') ?? '';
  const renvoye = [301, 302, 307, 308].includes(ancienne.statut) && lieu.endsWith(adresseNouvelle);
  if (!statique) {
    constat(
      renvoye,
      `${contexte} : l'ancienne adresse (${quoi}) renvoie vers la nouvelle (${ancienne.statut} ${lieu})`,
    );
    return;
  }
  const refresh =
    /<meta http-equiv="refresh" content="0; url=([^"]+)"/.exec(ancienne.html)?.[1] ?? '';
  const canonique = /<link rel="canonical" href="([^"]+)"/.exec(ancienne.html)?.[1] ?? '';
  constat(
    renvoye ||
      (ancienne.statut === 200 &&
        refresh.endsWith(adresseNouvelle) &&
        canonique.endsWith(adresseNouvelle)),
    `${contexte} : l'ancienne adresse (${quoi}) mène à la nouvelle (${ancienne.statut}, ${lieu ? `renvoi ${lieu}` : `page de renvoi : refresh ${refresh}, canonique ${canonique}`})`,
  );
  constat(
    ancienne.statut !== 200 ||
      (ancienne.html.includes('Cette page a une nouvelle adresse') &&
        !ancienne.html.includes('data-horaires-servis')),
    `${contexte} : l'ancienne adresse (${quoi}) n'est qu'une page de renvoi, pas une copie de la fiche sous deux adresses`,
  );
};
const verifierRenommee = (contexte, o) =>
  verifierRenvoi(contexte, 'renommée', cheminZ0, cheminZ1, 'École renommée du passage', o);
const verifierFusion = (contexte, o) =>
  verifierRenvoi(contexte, 'doublon fusionné', cheminM, cheminK, nomK, o);
/** L'école ajoutée après la construction : sa page est dans la construction suivante, avec son titre et ses horaires. */
const verifierAjout = async (contexte) => {
  const l = await voir(N);
  const titre = /<title>([^<]*)<\/title>/.exec(l.html)?.[1] ?? '';
  constat(
    l.statut === 200 && titre.includes(nomN) && l.horaires === horairesBase(N),
    `${contexte} : l'école ajoutée (${N}) répond ${l.statut}, « ${titre} », horaires ${l.horaires}`,
  );
};
/** L'école renommée puis retirée : ni l'ancienne adresse ni la nouvelle ne servent quoi que ce soit (404 ou 410, jamais la fiche). */
const verifierRetireeRenommee = async (contexte) => {
  for (const [quoi, adresse] of [
    ['sa nouvelle adresse', cheminU1],
    ['son ancienne adresse', cheminU0],
  ]) {
    const l = await banc.lire(adresse);
    constat(
      (l.statut === 404 || l.statut === 410) && !l.html.includes('data-horaires-servis'),
      `${contexte} : l'école renommée puis retirée (${U}) répond ${l.statut} à ${quoi} (${adresse}), sans fiche`,
    );
  }
};
/**
 * Les liens directs d'une école, ceux que la construction écrit pour chacune : sa page préremplie de contact, sa contribution, son
 * QR, son image de partage et son lien court. Un lien direct d'une école retirée ne sert rien, ni au Worker ni après l'annulation.
 * `slugs` : les noms que l'adresse de l'image de partage a pu porter (le nom change, l'ancien nom reste une adresse).
 */
const ressourcesDe = (n, slugs) => [
  ['contact', `/contact/fiche/${n}/`],
  ['contribution', `/contribuer/fiche/${n}.json`],
  ['QR', `/partage/qr/${n}.svg`],
  ...slugs.map((slug) => [`image de partage « ${slug} »`, `/partage/ecoles/${slug}-${n}.png`]),
  ['lien court', `/ecoles/${n}/`],
];
const slugDe = (n) =>
  chemin(n)
    .split('/')[2]
    .replace(new RegExp(`-${n}$`), '');
/**
 * `fermees` : chacune répond 404 ou 410 (le lien court d'un doublon fusionné peut renvoyer vers l'école gardée, jamais servir) ;
 * `servies` : chacune répond 200 (l'école témoin, qui ne bouge pas).
 */
const verifierRessources = async (
  contexte,
  n,
  attendu,
  { slugs = [slugDe(n)], renvoiVers, statique = false } = {},
) => {
  const lues = [];
  for (const [quoi, adresse] of ressourcesDe(n, slugs))
    lues.push([quoi, adresse, await banc.lire(adresse)]);
  // Le lien court d'un doublon fusionné renvoie vers l'école gardée : 307 du Worker, ou la page de renvoi que la construction écrit.
  const renvoi = (l) =>
    [301, 302, 307, 308].includes(l.statut)
      ? (l.entetes.get('location') ?? '').endsWith(renvoiVers)
      : statique &&
        l.statut === 200 &&
        l.html.includes('Cette page a une nouvelle adresse') &&
        !l.html.includes('data-horaires-servis') &&
        (/<meta http-equiv="refresh" content="0; url=([^"]+)"/.exec(l.html)?.[1] ?? '').endsWith(
          renvoiVers,
        );
  const bonnes = lues.filter(([quoi, , l]) =>
    attendu === 'servies'
      ? l.statut === 200
      : l.statut === 404 || l.statut === 410 || (quoi === 'lien court' && renvoiVers && renvoi(l)),
  );
  constat(
    bonnes.length === lues.length,
    `${contexte} : les ${lues.length} liens directs de l'école ${n} sont ${attendu === 'servies' ? 'servis' : 'fermés'} (${lues.map(([quoi, , l]) => `${quoi} ${l.statut}`).join(', ')})`,
  );
};
/** Les mêmes constats vus par de vrais navigateurs (deux, de moteur Blink : voir navigateurs-recette.mjs). */
const verifierSurNavigateurs = async (contexte, mode, retirees) => {
  mesures.navigateurs ??= {};
  mesures.navigateurs[mode] = [];
  for (const cle of Object.keys(NAVIGATEURS)) {
    const r = await verifierApresAnnulation({
      cle,
      adresse: banc.origine,
      mode,
      retirees,
      renvois: [
        { ancienne: cheminZ0, nouvelle: cheminZ1, titre: 'École renommée du passage' },
        { ancienne: cheminM, nouvelle: cheminK, titre: nomK },
      ],
      presentes: [
        { chemin: chemin(N), titre: nomN },
        { chemin: cheminK, titre: nomK },
      ],
      journal: (t) => console.log(`        ${t}`),
    });
    mesures.navigateurs[mode].push({ cle: r.cle, nom: r.nom, vert: r.vert, constats: r.constats });
    constat(
      r.vert,
      `${contexte} : ${r.nom} voit ce que voit un visiteur (${r.constats.length} constats)`,
    );
  }
};
const verifierRetabli = async () => {
  for (const cle of Object.keys(NAVIGATEURS)) {
    const r = await verifierApresAnnulation({
      cle,
      adresse: banc.origine,
      mode: 'ciblee',
      retirees: [],
      renvois: [],
      presentes: [{ chemin: chemin(X), titre: nomX }],
      journal: (t) => console.log(`        ${t}`),
    });
    constat(
      r.vert,
      `Rétablie : ${r.nom} voit l'école ${X} de nouveau (${r.constats.length} constats)`,
    );
  }
};
const ouvertes = () =>
  nombre("select count(*) from prive.publication_intentions where state = 'a_faire'");
const pause = (ms) => new Promise((r) => setTimeout(r, ms));
const sansDate = (html) => html.replaceAll(/ data-construite-le="[^"]*"/g, '');

let code = 1;
try {
  etape('Pile éphémère, neuf écoles fictives');
  await banc.ouvrir();
  banc.pile(['vider', 'source']);
  banc.semerEcoles(ECOLES);
  [X, Y, W, V, Z, U, K, M, N] = [1, 2, 3, 4, 5, 6, 7, 8, 9].map(numeroDe);
  cheminZ0 = chemin(Z);
  cheminU0 = chemin(U);
  cheminK = chemin(K);
  cheminM = chemin(M);
  nomK = nomDe(K);
  nomX = nomDe(X);
  slugU0 = slugDe(U);
  nomN = nomDe(N);
  // N n'est pas encore publiée : aucune construction d'aujourd'hui ne la contient (elle sera publiée pendant la période ciblée).
  sql(`update public.campuses set publication = 'brouillon' where public_number = ${N}`);
  // Le témoin est loin de toutes les autres (plus de 5 km) : sa page ne change que si elle change à tort. Voisin de l'école dont
  // les horaires changent, il changerait à bon droit (« Écoles proches »), et l'exercice ne prouverait rien.
  sql(
    `update public.campuses set position = extensions.st_setsrid(extensions.st_makepoint(11.80, -4.60), 4326) where public_number = ${W}`,
  );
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
  constat(
    (await voir(N)).statut === 404 &&
      (await voir(M)).statut === 200 &&
      (await voir(K)).statut === 200,
    `Statique : l'école ${N}, pas encore publiée, répond 404 ; ${M} et ${K}, encore deux écoles, répondent 200`,
  );
  await verifierRessources('Statique', X, 'servies');
  await verifierRessources('Statique', W, 'servies');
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
  await banc.cron();
  bascule(Y);
  retirer(X);
  const retraitX = await banc.jusqua(
    `école ${X} fermée`,
    async () => (await voir(X)).statut === 404,
    30_000,
    200,
  );
  constat(Boolean(retraitX), `Ciblée : l'école retirée (${X}) répond 404`);
  await verifierRessources('Ciblée', X, 'fermees');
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
  renommer(Z, NOM_Z);
  cheminZ1 = chemin(Z);
  await banc.jusqua(
    `école ${Z} renommée`,
    async () => (await banc.lire(cheminZ1)).statut === 200,
    90_000,
    500,
  );
  await verifierRenommee('Ciblée');
  // L'école U : renommée (son ancienne adresse y mène), puis retirée (plus rien ne la sert, ni sous l'un ni sous l'autre nom).
  renommer(U, NOM_U);
  cheminU1 = chemin(U);
  await banc.jusqua(
    `école ${U} renommée`,
    async () => (await banc.lire(cheminU1)).statut === 200,
    90_000,
    500,
  );
  const u0 = await banc.lire(cheminU0);
  constat(
    [301, 302, 307, 308].includes(u0.statut) &&
      (u0.entetes.get('location') ?? '').endsWith(cheminU1),
    `Ciblée : l'école ${U}, renommée, est joignable par son ancienne adresse (${u0.statut} ${u0.entetes.get('location') ?? ''})`,
  );
  retirer(U);
  await banc.jusqua(
    `école ${U} retirée`,
    async () => (await banc.lire(cheminU1)).statut === 404,
    30_000,
    200,
  );
  await verifierRetireeRenommee('Ciblée');
  await verifierRessources('Ciblée', U, 'fermees', { slugs: [slugU0, slugDe(U)] });
  // La fusion : le doublon M est fusionné dans K ; son adresse mène à K, sa fiche ne se sert plus.
  fusionner(M, K);
  await banc.jusqua(
    `doublon ${M} renvoyé`,
    async () => [301, 302, 307, 308].includes((await banc.lire(cheminM)).statut),
    60_000,
    500,
  );
  // La page de l'école gardée montrait peut-être le doublon parmi ses voisines : elle n'est servie qu'une fois recalculée (503 d'ici là).
  await banc.jusqua(
    `école gardée ${K} recalculée`,
    async () => (await banc.lire(cheminK)).statut === 200,
    90_000,
    500,
  );
  await verifierFusion('Ciblée');
  await verifierRessources('Ciblée', M, 'fermees', { renvoiVers: cheminK });
  await verifierRessources('Ciblée', W, 'servies');
  // L'ajout : N est publiée après la construction. Une première publication attend la construction (aucune demande dans la file) ;
  // ce que le visiteur voit d'ici là est noté, la page entre dans la construction suivante.
  sql(`update public.campuses set publication = 'publiee' where public_number = ${N}`);
  await banc.jusqua("file vide après l'ajout", () => ouvertes() === 0, 90_000, 500);
  constat(
    nombre(`select count(*) from prive.publication_intentions where public_number = ${N}`) === 0,
    `Ciblée : l'ajout de l'école ${N} n'écrit aucune demande (une première publication attend la construction)`,
  );
  // Ce que voit un visiteur d'ici la construction suivante est mesuré, pas supposé : la première visite demande au registre de
  // recalculer la page, les suivantes disent si elle est servie. Quoi qu'il arrive, jamais la page d'une autre école.
  const suiteN = [];
  let nServie = null;
  for (let i = 0; i < 14; i++) {
    const l = await voir(N);
    suiteN.push(l.statut);
    if (l.statut === 200) {
      nServie = l;
      break;
    }
    await pause(2_500);
  }
  console.log(
    `NOTE   Ciblée : avant la construction suivante, visites de l'école ajoutée (${N}) : ${suiteN.join(', ')}${nServie ? ` (page ${nServie.origine || 'sans origine'})` : ''}`,
  );
  constat(
    !nServie || (/<title>([^<]*)<\/title>/.exec(nServie.html)?.[1] ?? '').includes(nomN),
    `Ciblée : ce qui est servi pour l'école ajoutée (${N}) est bien sa page`,
  );
  constat(
    suiteN.every((c) => [200, 404, 503].includes(c)),
    `Ciblée : l'école ajoutée ne répond jamais autre chose que 200, 404 ou 503 (${[...new Set(suiteN)].join(', ')})`,
  );
  mesures.ajoutAvantConstruction = {
    ecole: N,
    visites: suiteN,
    servie: Boolean(nServie),
    origine: nServie?.origine ?? null,
  };

  // 2. Contre-épreuve : le retour sans reconstruire ---------------------------------------------------------------------------------
  etape(
    '2. Contre-épreuve : repasser à `aucun` SANS reconstruire (ou revenir à une version antérieure) fait revenir l’école retirée',
  );
  await banc.demarrerPublication(dossier('passage-cible-1'), etatDir, {
    PUBLICATION_PERIMETRE: 'aucun',
    PUBLICATION_RELEVE_S: '5',
  });
  await banc.cron();
  const xSansReconstruire = await voir(X);
  constat(
    xSansReconstruire.statut === 200,
    `Sans reconstruire, \`aucun\` sert la construction 1 : l'école retirée (${X}) revient (${xSansReconstruire.statut}). C'est pourquoi l'ordre écrit reconstruit d'abord.`,
  );
  mesures.contreEpreuve = { retiree: X, statutSansReconstruire: xSansReconstruire.statut };
  await verifierRessources('Sans reconstruire, `aucun`', X, 'servies');
  constat(
    (await voir(M)).statut === 200,
    `Sans reconstruire, \`aucun\` sert aussi le doublon fusionné (${M}) : sa fiche revient (${(await voir(M)).statut})`,
  );

  // 3. L'ordre écrit : reconstruire depuis la base, puis `aucun` ---------------------------------------------------------------------
  etape('3. L’ordre écrit : reconstruire depuis la base (construction 2), puis `aucun`');
  console.log(`construction : ${await banc.construire('.publication/passage-cible-2', true)} s`);
  await banc.demarrerPublication(dossier('passage-cible-2'), etatDir, {
    PUBLICATION_PERIMETRE: 'aucun',
    PUBLICATION_RELEVE_S: '5',
  });
  await banc.cron();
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
  await verifierRenommee('Aucun, après reconstruction', { statique: true });
  await verifierRetireeRenommee('Aucun, après reconstruction');
  await verifierFusion('Aucun, après reconstruction', { statique: true });
  await verifierAjout('Aucun, après reconstruction');
  await verifierRessources('Aucun, après reconstruction', X, 'fermees');
  await verifierRessources('Aucun, après reconstruction', U, 'fermees', {
    slugs: [slugU0, slugDe(U)],
  });
  await verifierRessources('Aucun, après reconstruction', M, 'fermees', {
    renvoiVers: cheminK,
    statique: true,
  });
  await verifierRessources('Aucun, après reconstruction', W, 'servies');
  await verifierSurNavigateurs('Aucun, après reconstruction', 'aucun', [
    chemin(X),
    cheminU0,
    cheminU1,
  ]);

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
  await banc.cron();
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
  await verifierRenommee('Ciblée de nouveau');
  await verifierRetireeRenommee('Ciblée de nouveau');
  await verifierFusion('Ciblée de nouveau');
  await verifierAjout('Ciblée de nouveau');
  for (const [n, nom, o] of [
    [X, 'retirée avant le retour', {}],
    [V, 'retirée pendant aucun', {}],
    [U, 'renommée puis retirée', { slugs: [slugU0, slugDe(U)] }],
    [M, 'doublon fusionné', { renvoiVers: cheminK }],
  ])
    await verifierRessources(`Ciblée de nouveau (${nom})`, n, 'fermees', o);
  await verifierRessources('Ciblée de nouveau', W, 'servies');
  await verifierSurNavigateurs('Ciblée de nouveau', 'ciblee', [
    chemin(X),
    chemin(V),
    cheminU0,
    cheminU1,
  ]);
  const toutes = [];
  for (const n of sql('select public_number from public.campuses order by public_number')
    .split('\n')
    .map(Number)) {
    const publiee =
      sql(`select publication from public.campuses where public_number = ${n}`) === 'publiee';
    const v = await voir(n);
    toutes.push({ n, publiee, statut: v.statut });
  }
  // Un doublon fusionné renvoie vers l'école gardée (307) : il ne se sert pas, il mène ailleurs.
  const visiblesRetirees = toutes.filter(
    (t) =>
      !t.publiee &&
      t.statut !== 404 &&
      t.statut !== 410 &&
      !(t.n === M && [301, 302, 307, 308].includes(t.statut)),
  );
  constat(
    visiblesRetirees.length === 0,
    `Aucune école retirée n'est visible (${toutes.filter((t) => !t.publiee).length} retirées, ${visiblesRetirees.length} visibles) ; les ${toutes.filter((t) => t.publiee).length} autres répondent ${[...new Set(toutes.filter((t) => t.publiee).map((t) => t.statut))].join(', ')}`,
  );
  constat(
    nombre("select count(*) from prive.publication_intentions where state = 'a_faire'") === 0,
    'Plus aucune intention ouverte à la base',
  );

  // 6. Le rétablissement après l'aller-retour ----------------------------------------------------------------------------------------
  etape(
    "6. Le rétablissement : l'école X, retirée avant la construction 2, absente de la construction 3, est publiée de nouveau",
  );
  sql(`update public.campuses set publication = 'publiee' where public_number = ${X}`);
  const retablie = await banc.jusqua(
    `école ${X} rétablie`,
    async () => (await voir(X)).statut === 200,
    90_000,
    500,
  );
  constat(Boolean(retablie), `Ciblée : l'école rétablie (${X}) répond de nouveau 200`);
  await banc.jusqua('file vide après le rétablissement', () => ouvertes() === 0, 90_000, 500);
  const x6 = await voir(X);
  constat(
    (/<title>([^<]*)<\/title>/.exec(x6.html)?.[1] ?? '').includes(nomX) &&
      x6.horaires === horairesBase(X),
    `Ciblée : l'école rétablie montre son nom et les horaires de la base (${x6.horaires}, page ${x6.origine || 'sans origine'})`,
  );
  // Ses liens directs n'existent que dans la construction suivante : mesuré, pas supposé. Jamais le contenu d'une autre école.
  const directs = [];
  for (const [quoi, adresse] of ressourcesDe(X, [slugDe(X)])) {
    const l = await banc.lire(adresse);
    directs.push(`${quoi} ${l.statut}`);
  }
  console.log(
    `NOTE   Ciblée : liens directs de l'école rétablie avant la construction suivante : ${directs.join(', ')}`,
  );
  mesures.retablissementApresAnnulation = { ecole: X, page: x6.statut, liensDirects: directs };
  await verifierRetabli();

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
