import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

/**
 * La vérification d'une pull request construit le site et joue les parcours dans l'image officielle de Playwright
 * (04/12) : Chromium et ses dépendances y sont déjà, plus d'apt-get à chaque exécution. L'image ne vaut que si elle
 * porte la version exacte de `@playwright/test` fixée par le verrou : sinon la bibliothèque cherche un navigateur que
 * l'image n'a pas, et toute la vérification tombe. Une montée de version de Playwright échoue donc ici, en local,
 * tant que l'image (et son empreinte) n'a pas suivi.
 */

const workflow = readFileSync('.github/workflows/verif.yml', 'utf8');
const verrou = readFileSync('pnpm-lock.yaml', 'utf8');

function versionVerrouillee(): string {
  const v =
    /\n {6}'@playwright\/test':\n {8}specifier: [^\n]+\n {8}version: (\d+\.\d+\.\d+)\n/.exec(
      verrou,
    )?.[1];
  if (!v) throw new Error('La version de @playwright/test est introuvable dans pnpm-lock.yaml.');
  return v;
}

describe('la vérification tourne dans l’image de Playwright', () => {
  it('pour la construction et pour les parcours, à la version du verrou, épinglée par empreinte', () => {
    const images = [...workflow.matchAll(/\n {6}image: (\S+)\n/g)].map((m) => m[1]);
    expect(images).toHaveLength(2);
    const attendue = new RegExp(
      `^mcr\\.microsoft\\.com/playwright:v${versionVerrouillee().replaceAll('.', '\\.')}-[a-z]+@sha256:[0-9a-f]{64}$`,
    );
    for (const image of images) expect(image).toMatch(attendue);
    expect(new Set(images).size).toBe(1);
  });

  it('n’installe plus de navigateur ni de paquet système à chaque exécution', () => {
    const sansCommentaires = workflow.replace(/^\s*#.*$/gm, '');
    expect(sansCommentaires).not.toMatch(/playwright install|apt-get|apt install/);
  });
});
