#!/usr/bin/env node
// Lot 3c (ticket 316) : de quoi MESURER ce qu'une alarme du registre appelle, sur n'importe quelle version du code, sans changer
// son comportement. Réservé aux exercices locaux ; jamais livré : à lancer sur un arbre de travail jetable (celui d'avant le lot,
// ou une copie du code actuel), jamais sur le dépôt de livraison.
//
//   node outils/recette/instrumenter-alarme.mjs <arbre>
//
// `alarm()` devient `alarmeOrigine()`, et une nouvelle `alarm()` compte les appels sortants (`fetch`) de l'alarme et en écrit le
// total sur la sortie de Wrangler : `MESURE alarme appels=N ms=M`. Rejouable : sans effet si déjà fait.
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
const mesure = `  /** MESURE (exercice local) : les appels sortants d'une alarme, indépendamment de tout compteur du code. */
  async alarm(): Promise<void> {
    const original = globalThis.fetch;
    let appels = 0;
    globalThis.fetch = ((...a: Parameters<typeof fetch>) => {
      appels += 1;
      return original(...a);
    }) as typeof fetch;
    const debut = Date.now();
    try {
      await this.alarmeOrigine();
    } finally {
      globalThis.fetch = original;
      console.log(\`MESURE alarme appels=\${appels} ms=\${Date.now() - debut}\`);
    }
  }

`;
writeFileSync(chemin, source.replace(motif, `${mesure}  async alarmeOrigine(): Promise<void> {`));
console.log(`Instrumenté : ${chemin}`);
