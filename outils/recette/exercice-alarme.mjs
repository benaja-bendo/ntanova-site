#!/usr/bin/env node
// Lot 3c (ticket 316), partie B4 : ce qu'UNE alarme du registre appelle, avant et après le lot, par le vrai Worker sous Wrangler
// et la pile ÉPHÉMÈRE (écoles fictives). Le forfait gratuit de Cloudflare limite à 50 les appels sortants d'une invocation ;
// l'exercice dit, pour chaque situation, combien d'appels fait l'alarme la plus lourde, en les comptant de l'extérieur
// (`instrumenter-alarme.mjs` : un compteur sur `fetch`, indépendant de tout compteur du code).
//
//   node outils/recette/exercice-alarme.mjs --arbre <arbre jetable> --etiquette avant|apres [--mesures out.json] [--journal wrangler.log]
//
// L'arbre est un arbre de travail JETABLE (jamais ce dépôt) : le script y ajoute le compteur. « avant » : le code de `6b70a9c` ;
// « apres » : le code du lot. Situations : une alarme au repos ; vingt demandes d'un coup ; le rétablissement d'une école qui a des
// voisines ; un retrait posé pendant que vingt pages attendent.
import { existsSync, readFileSync, statSync, writeFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { spawnSync } from 'node:child_process';
import { creerBanc, mediane, pause, RACINE } from './banc-publication.mjs';

const arg = (nom, defaut) => {
  const i = process.argv.indexOf(`--${nom}`);
  return i >= 0 ? process.argv[i + 1] : defaut;
};
const arbre = arg('arbre', '') ? resolve(arg('arbre', '')) : '';
const etiquette = arg('etiquette', '');
const ECOLES = Number(arg('ecoles', 60));
const LATENCE = Number(arg('latence', 50));
const sortieMesures = arg('mesures', null);
const journal = resolve(
  arg('journal', join(arbre || '.', '.publication', `alarme-${etiquette}.log`)),
);
if (!arbre || arbre === resolve(RACINE) || !existsSync(join(arbre, 'src/publication/registre.ts')))
  throw new Error('--arbre : un arbre de travail jetable, jamais ce dépôt.');
if (!['avant', 'apres'].includes(etiquette)) throw new Error('--etiquette avant|apres');

const instrumentation = spawnSync(
  'node',
  [join(RACINE, 'outils/recette/instrumenter-alarme.mjs'), arbre],
  {
    encoding: 'utf8',
  },
);
console.log(instrumentation.stdout.trim());
writeFileSync(journal, '');
// Wrangler y écrit sa sortie (le compteur d'appels de chaque alarme) : `banc-publication.mjs` lit cette variable.
process.env.NTANOVA_JOURNAL = journal;

const banc = creerBanc({ latenceMs: LATENCE, nom: `alarme-${etiquette}`, racine: arbre });
const { sql } = banc;
const mesures = { etiquette, ECOLES, LATENCE, situations: {}, constats: [] };
let echecs = 0;
const constat = (vrai, texte) => {
  mesures.constats.push({ ok: Boolean(vrai), texte });
  if (!vrai) echecs += 1;
  console.log(`${vrai ? 'OK    ' : 'ÉCHEC '} ${texte}`);
};
const etape = (titre) => console.log(`\n— ${titre}`);
const nombre = (requete) => Number(sql(requete));

/**
 * Les alarmes que Wrangler a notées entre deux positions du journal. Les positions sont des OCTETS (la sortie de Wrangler contient
 * des caractères sur plusieurs octets) : le tampon se découpe avant d'être lu en texte. Les appels d'une alarme sont ceux que
 * l'instrument a vus dans son contexte, y compris ceux des tâches qu'elle a lancées sans les attendre.
 */
const alarmesEntre = (debut, fin) => {
  const texte = readFileSync(journal).subarray(debut, fin).toString('utf8');
  const appels = new Map();
  for (const m of texte.matchAll(/MESURE appel alarme=(\d+)/g))
    appels.set(m[1], (appels.get(m[1]) ?? 0) + 1);
  return [...texte.matchAll(/MESURE alarme id=(\d+) ms=(\d+)/g)].map((m) => ({
    id: m[1],
    appels: appels.get(m[1]) ?? 0,
    ms: Number(m[2]),
  }));
};
const position = () => statSync(journal).size;
const resume = (alarmes) => {
  const avecAppels = alarmes.filter((a) => a.appels > 0);
  return {
    alarmes: alarmes.length,
    alarmesAvecAppels: avecAppels.length,
    appelsMax: Math.max(0, ...alarmes.map((a) => a.appels)),
    appelsMediane: mediane(avecAppels.map((a) => a.appels)),
    appelsTotal: alarmes.reduce((s, a) => s + a.appels, 0),
    msMax: Math.max(0, ...alarmes.map((a) => a.ms)),
  };
};
const ouvertes = () =>
  nombre("select count(*) from prive.publication_intentions where state = 'a_faire'");
const calme = async (delaiMs = 240_000) => {
  const debut = performance.now();
  // « Calme » : plus d'intention ouverte, plus de tâche en attente ni en cours, deux relevés de suite.
  let bon = 0;
  for (;;) {
    const e = await banc.etat();
    // Le code d'avant le lot ne rend que les cent dernières tâches (`taches`), pas le compte par état : les deux se lisent ici.
    const reste = (e.tachesParEtat ?? e.taches.map((t) => ({ etat: t.etat, n: 1 })))
      .filter((t) => ['attente', 'en_cours'].includes(t.etat))
      .reduce((somme, t) => somme + t.n, 0);
    bon = ouvertes() === 0 && reste === 0 ? bon + 1 : 0;
    if (bon >= 3) return e;
    if (performance.now() - debut > delaiMs)
      throw new Error(`Attente dépassée : ${ouvertes()} ouvertes, ${reste} tâches`);
    await pause(700);
  }
};
const revisionBase = (n) =>
  sql(`select shifts_revision from public.campuses where public_number = ${n}`);
const cheminDe = (n) =>
  `/ecoles/${sql(`select slug || '-' || public_number from public.campuses where public_number = ${n}`)}/`;
const basculer = (numeros) =>
  sql(`update public.campuses c set shifts = case when 'soir' = any(c.shifts) then '{matin}'::public.study_shift[] else '{matin,soir}'::public.study_shift[] end
       where public_number in (${numeros.join(',')})`);

try {
  etape(`Pile éphémère, ${ECOLES} écoles fictives, construction dans l'arbre « ${etiquette} »`);
  await banc.ouvrir();
  banc.pile(['vider', 'source']);
  banc.semerEcoles(ECOLES);
  sql('delete from prive.publication_intentions');
  sql(`update prive.reglages_vitrine set origine_publique = '${banc.origine}'`);
  sql(`select prive.regler_releve_publication('${banc.jeton}')`);
  console.log(`construction : ${await banc.construire('.publication/alarme', true)} s`);
  const numeros = sql('select public_number from public.campuses order by public_number')
    .split('\n')
    .map(Number);
  await banc.demarrerPublication(
    join(arbre, '.publication/alarme'),
    join(banc.travail, 'etat'),
    {},
    [],
  );
  // Le Worker écrit sur le fichier de journal : `demarrerServeur` l'ouvre en ajout (NTANOVA_JOURNAL).
  await banc.etat();

  etape('Au repos : une alarme qui ne fait que relever (trois relevés)');
  let p0 = position();
  await pause(35_000);
  mesures.situations.repos = resume(alarmesEntre(p0, position()));
  console.log(JSON.stringify(mesures.situations.repos));

  etape('Vingt demandes d’un coup (vingt horaires changés dans la même seconde)');
  const vingt = numeros.slice(0, 20);
  p0 = position();
  const t0 = performance.now();
  basculer(vingt);
  const e1 = await calme();
  const duree1 = Math.round((performance.now() - t0) / 1000);
  mesures.situations.vingtDemandes = {
    ...resume(alarmesEntre(p0, position())),
    dureeS: duree1,
    pagesCalculees: e1.pages.filter((p) => p.octets).length,
  };
  console.log(JSON.stringify(mesures.situations.vingtDemandes));
  let fausses = 0;
  for (const n of vingt) {
    const l = await banc.lire(cheminDe(n));
    if (l.statut !== 200 || l.revision !== revisionBase(n)) fausses += 1;
  }
  constat(
    fausses === 0,
    `Les vingt demandes passent : vingt pages servies à leur nouvelle révision (${duree1} s)`,
  );

  etape('Le rétablissement d’une école qui a des voisines');
  const centre = numeros[Math.floor(ECOLES / 2) + 7];
  const retirer = (n) =>
    sql(
      `update public.campuses set publication = 'retiree', retirement_reason = 'demande_ecole' where public_number = ${n}`,
    );
  retirer(centre);
  await calme();
  p0 = position();
  const t1 = performance.now();
  sql(`update public.campuses set publication = 'publiee' where public_number = ${centre}`);
  const e2 = await calme();
  const duree2 = Math.round((performance.now() - t1) / 1000);
  mesures.situations.retablissement = {
    ...resume(alarmesEntre(p0, position())),
    dureeS: duree2,
    tachesFaites:
      e2.tachesParEtat?.find((t) => t.etat === 'faite')?.n ??
      e2.taches.filter((t) => t.etat === 'faite').length,
  };
  console.log(JSON.stringify(mesures.situations.retablissement));
  const l = await banc.lire(cheminDe(centre));
  constat(l.statut === 200, `L'école rétablie est de nouveau servie (${duree2} s)`);

  etape('Un retrait posé pendant que vingt pages attendent');
  const autres = numeros.slice(20, 40);
  const victime = numeros[ECOLES - 1];
  p0 = position();
  const t2 = performance.now();
  basculer(autres);
  retirer(victime);
  const delai = await banc.jusqua(
    'retrait relevé',
    async () => {
      const e = await banc.etat();
      return e.retraits.some((r) => r.numero === victime && r.actif === 1)
        ? Math.round(performance.now() - t2)
        : null;
    },
    120_000,
    250,
  );
  const alors = await banc.lire(cheminDe(victime));
  const e3 = await calme();
  mesures.situations.retraitPendantAttente = {
    ...resume(alarmesEntre(p0, position())),
    retraitNoteApresMs: delai,
    pagesCalculees: e3.pages.filter((p) => p.octets).length,
    statutServiAuMomentDuRetrait: alors.statut,
  };
  console.log(JSON.stringify(mesures.situations.retraitPendantAttente));
  constat(
    alors.statut !== 200,
    `Le retrait se voit à l'adresse même (${alors.statut}) ; le registre l'a noté en ${delai} ms`,
  );

  // Constats communs ----------------------------------------------------------------------------------------------------------
  const maxi = Math.max(...Object.values(mesures.situations).map((s) => s.appelsMax));
  mesures.appelsMaxToutesSituations = maxi;
  console.log(`\nAlarme la plus lourde, toutes situations : ${maxi} appels sortants`);
  if (etiquette === 'apres') {
    constat(maxi < 50, `Après le lot : aucune alarme n'atteint 50 appels (maximum ${maxi})`);
    const e = await banc.etat();
    constat(
      e.alarmesMax.appels <= maxi,
      `Le compteur du code (${e.alarmesMax.appels}) ne dépasse pas la mesure extérieure (${maxi})`,
    );
  } else {
    console.log(
      `Avant le lot : ${maxi} appels pour l'alarme la plus lourde (limite 50 du forfait gratuit).`,
    );
  }
} catch (e) {
  echecs += 1;
  console.error(`ERREUR : ${e.stack ?? e}`);
} finally {
  if (sortieMesures) writeFileSync(sortieMesures, JSON.stringify(mesures, null, 2));
  await banc.fermer();
}
console.log(
  `\n${echecs === 0 ? 'TOUT EST BON' : `${echecs} ÉCHEC(S)`} — ${mesures.constats.filter((c) => c.ok).length}/${mesures.constats.length} constats`,
);
process.exit(echecs === 0 ? 0 : 1);
