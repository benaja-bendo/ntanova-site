#!/usr/bin/env node
// Lot 3c (ticket 316) : de quoi MESURER ce qu'une alarme du registre appelle, sur n'importe quelle version du code, sans changer
// son comportement. Réservé aux exercices locaux ; jamais livré : à lancer sur un arbre de travail jetable (celui d'avant le lot,
// ou une copie du code actuel), jamais sur le dépôt de livraison.
//
//   node outils/recette/instrumenter-alarme.mjs <arbre>
//
// Deux ajouts à l'arbre jetable :
//   - `registre.ts` : `alarm()` devient `alarmeOrigine()`, et une nouvelle `alarm()` ouvre un contexte asynchrone (AsyncLocalStorage)
//     portant le numéro de l'alarme. Chaque appel sortant (`fetch`) fait dans ce contexte écrit `MESURE appel alarme=<n>` sur la
//     sortie de Wrangler, y compris ceux des tâches que l'alarme lance sans les attendre (`waitUntil`) et qui continuent après son
//     retour : ils comptent dans la même invocation. Fin d'alarme : `MESURE alarme id=<n> ms=<durée>`.
//   - `wrangler.publication.jsonc` : le drapeau `nodejs_als`, seul moyen pour ce contexte d'exister dans le Worker.
// Rejouable : sans effet si déjà fait.
import { readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

const arbre = process.argv[2];
if (!arbre) {
  console.error('Usage : instrumenter-alarme.mjs <arbre>');
  process.exit(2);
}
const chemin = join(arbre, 'src/publication/registre.ts');
const source = readFileSync(chemin, 'utf8');
if (source.includes('alarmeOrigine')) {
  console.log('Déjà instrumenté.');
  process.exit(0);
}
const motif = '  async alarm(): Promise<void> {';
if (source.split(motif).length !== 2) throw new Error('`async alarm()` introuvable ou en double.');
const classe = 'export class RegistrePublication {';
if (source.split(classe).length !== 2) throw new Error('`class RegistrePublication` introuvable.');

const prelude = `/** MESURE (exercice local) : les appels sortants attribuables à une alarme, ceux des tâches lancées sans être attendues compris. */
const alarmeCourante = new AsyncLocalStorage<{ id: number }>();
let numeroAlarme = 0;
const fetchOrigine = globalThis.fetch;
globalThis.fetch = ((...a: Parameters<typeof fetch>) => {
  const dansUneAlarme = alarmeCourante.getStore();
  if (dansUneAlarme) console.log(\`MESURE appel alarme=\${dansUneAlarme.id}\`);
  return fetchOrigine(...a);
}) as typeof fetch;

`;
const mesure = `  /** MESURE (exercice local) : ouvre le contexte de l'alarme, puis note sa durée. */
  async alarm(): Promise<void> {
    numeroAlarme += 1;
    const id = numeroAlarme;
    const debut = Date.now();
    try {
      await alarmeCourante.run({ id }, () => this.alarmeOrigine());
    } finally {
      console.log(\`MESURE alarme id=\${id} ms=\${Date.now() - debut}\`);
    }
  }

`;
writeFileSync(
  chemin,
  `import { AsyncLocalStorage } from 'node:async_hooks';\n${source
    .replace(classe, `${prelude}${classe}`)
    .replace(motif, `${mesure}  async alarmeOrigine(): Promise<void> {`)}`,
);
console.log(`Instrumenté : ${chemin}`);

const configuration = join(arbre, 'wrangler.publication.jsonc');
const texte = readFileSync(configuration, 'utf8');
if (!texte.includes('nodejs_als')) {
  const date = /("compatibility_date":\s*"[^"]*",)/;
  if (!date.test(texte)) throw new Error('`compatibility_date` introuvable dans la configuration.');
  writeFileSync(configuration, texte.replace(date, `$1\n  "compatibility_flags": ["nodejs_als"],`));
  console.log(`Drapeau nodejs_als ajouté : ${configuration}`);
}
