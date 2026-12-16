import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

/**
 * La vérification d'une pull request construit le site et joue les parcours dans l'image officielle de Playwright
 * (04/12) : Chromium et ses dépendances y sont déjà, plus d'apt-get à chaque exécution. La mise en ligne fait de même
 * pour sa construction (export du guide du relais) et pour les contrôles en ligne d'essai et de production. L'image ne
 * vaut que si elle porte la version exacte de `@playwright/test` fixée par le verrou : sinon la bibliothèque cherche un
 * navigateur que l'image n'a pas, et tout tombe. Une montée de version de Playwright échoue donc ici, en local, tant
 * que l'image (et son empreinte) n'a pas suivi, dans chaque workflow.
 */

const workflows = {
  // verif et ses deux partitions de parcours.
  'verif.yml': 2,
  // Construction, Essai, Essai ciblé (lot 3c : ses contrôles en ligne ouvrent Chromium) et Production.
  'mise-en-ligne.yml': 4,
} as const;

const lire = (nom: string) => readFileSync(`.github/workflows/${nom}`, 'utf8');
const sansCommentaires = (texte: string) => texte.replace(/^\s*#.*$/gm, '');
const verrou = readFileSync('pnpm-lock.yaml', 'utf8');

function versionVerrouillee(): string {
  const v =
    /\n {6}'@playwright\/test':\n {8}specifier: [^\n]+\n {8}version: (\d+\.\d+\.\d+)\n/.exec(
      verrou,
    )?.[1];
  if (!v) throw new Error('La version de @playwright/test est introuvable dans pnpm-lock.yaml.');
  return v;
}

const images = (texte: string) => [...texte.matchAll(/\n {6}image: (\S+)\n/g)].map((m) => m[1]);

describe.each(Object.entries(workflows))('%s tourne dans l’image de Playwright', (nom, nombre) => {
  const workflow = lire(nom);

  it('pour chaque travail qui ouvre Chromium, à la version du verrou, épinglée par empreinte', () => {
    const trouvees = images(workflow);
    expect(trouvees).toHaveLength(nombre);
    const attendue = new RegExp(
      `^mcr\\.microsoft\\.com/playwright:v${versionVerrouillee().replaceAll('.', '\\.')}-[a-z]+@sha256:[0-9a-f]{64}$`,
    );
    for (const image of trouvees) expect(image).toMatch(attendue);
  });

  it('n’installe plus de navigateur ni de paquet système à chaque exécution', () => {
    expect(sansCommentaires(workflow)).not.toMatch(/playwright install|apt-get|apt install/);
  });

  it('donne un second essai à chaque installation de pnpm', () => {
    const texte = sansCommentaires(workflow);
    const installations = texte.match(/uses: pnpm\/action-setup@/g) ?? [];
    const premiers = [
      ...texte.matchAll(
        / {6}- id: pnpm\n {8}uses: pnpm\/action-setup@\S+.*\n {8}timeout-minutes: \d+\n {8}continue-on-error: true\n {6}- if: steps\.pnpm\.outcome != 'success'\n {8}uses: pnpm\/action-setup@/g,
      ),
    ];
    expect(premiers.length).toBeGreaterThan(0);
    // Chaque installation est soit un premier essai borné, soit le second essai qui le suit.
    expect(installations).toHaveLength(premiers.length * 2);
  });
});

it('la vérification et la mise en ligne utilisent la même image', () => {
  const toutes = Object.keys(workflows).flatMap((nom) => images(lire(nom)));
  expect(new Set(toutes).size).toBe(1);
});
