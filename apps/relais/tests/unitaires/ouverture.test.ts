import { readFileSync } from 'node:fs';
import { expect, test } from 'vitest';

const page = readFileSync(new URL('../../index.html', import.meta.url), 'utf8');

test("la page d'entrée propose « Réessayer » sans attendre un seul fichier", () => {
  const racine = page.slice(page.indexOf('id="racine"'), page.indexOf('<noscript>'));
  expect(racine).toMatch(/id="ouverture-longue"[\s\S]*<a href="">Réessayer<\/a>/);
  expect(page).toMatch(/<style>[\s\S]*animation: ouverture-longue 0s \d+s forwards/);
  // La politique de sécurité refuse un script écrit dans la page : le message n'en dépend pas.
  expect(page.match(/<script\b[^>]*>/g)).toEqual(['<script type="module" src="/src/main.tsx">']);
});
