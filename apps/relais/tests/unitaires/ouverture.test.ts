import { readFileSync } from 'node:fs';
import { expect, test } from 'vitest';

const page = readFileSync(new URL('../../index.html', import.meta.url), 'utf8');

test("la page d'entrée propose « Réessayer » sans attendre un seul fichier", () => {
  const racine = page.slice(page.indexOf('id="racine"'), page.indexOf('<noscript>'));
  expect(racine).toMatch(/<div class="ouverture-longue">[\s\S]*<a href="">Réessayer<\/a>/);
  expect(page).toMatch(/<style>[\s\S]*animation: ouverture-longue 0s \d+s forwards/);
  // En dessous de 200 caractères visibles, Safari garde la page blanche tant que des fichiers manquent.
  const visibles = racine.slice(0, racine.indexOf('<div class="ouverture-longue">'));
  expect(visibles.replace(/^[^>]*>|<[^>]*>|\s/g, '').length).toBeGreaterThan(220);
  expect(page).toMatch(/p\.ouverture-longue \{\s*opacity: 0;/);
  // La politique de sécurité refuse un script écrit dans la page : le message n'en dépend pas.
  expect(page.match(/<script\b[^>]*>/g)).toEqual(['<script type="module" src="/src/main.tsx">']);
});
