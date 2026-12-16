import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

/**
 * Lot 3c (ticket 316) : la publication ciblée dans la mise en ligne.
 *
 * Le test LIT `.github/workflows/mise-en-ligne.yml` et le JOUE pour chaque situation (nuit du lundi ou lancement à la main,
 * chaque valeur de `cible`, variables posées ou non, `main` ou une branche) : on ne peut pas déclencher GitHub pour l'essayer.
 * Il répond à trois questions :
 *   1. la nouvelle valeur `essai-cible` n'atteint JAMAIS la production, ni `essai.ntanova.com` ;
 *   2. sans la variable `PUBLICATION_CIBLEE_PRODUCTION`, chaque situation d'avant exécute exactement les mêmes étapes qu'avant ;
 *   3. avec elle, la production envoie la construction ciblée, avec le fichier de production, et jamais l'ordinaire.
 *
 * `MISE_EN_LIGNE_REFERENCE=<fichier>` compare en plus ce workflow à un autre (le workflow d'avant le lot, par
 * `git show 6b70a9c:.github/workflows/mise-en-ligne.yml`) : même plan pour chaque situation d'avant.
 */

const CHEMIN = '.github/workflows/mise-en-ligne.yml';

interface Etape {
  id: string;
  si: string | null;
  /** Ce que l'étape fait : `run: …` (une ligne) ou `uses: dépôt (artefact)`. */
  acte: string;
  env: Record<string, string>;
}
interface Travail {
  id: string;
  si: string | null;
  etapes: Etape[];
}

/** Le contenu d'une clé YAML : sur une ligne, ou en bloc (`>-` ou `|`) indenté plus loin. */
function valeurDe(lignes: string[], cle: string, indentation: number): string | null {
  const marge = ' '.repeat(indentation);
  const debut = lignes.findIndex((l) => l.startsWith(`${marge}${cle}:`));
  if (debut < 0) return null;
  const reste = lignes[debut]!.slice(marge.length + cle.length + 1).trim();
  if (reste !== '>-' && reste !== '|') return reste;
  const bloc: string[] = [];
  for (const l of lignes.slice(debut + 1)) {
    if (l.trim() === '') {
      bloc.push('');
      continue;
    }
    if (!l.startsWith(`${marge}  `)) break;
    bloc.push(l.slice(marge.length + 2));
  }
  return reste === '>-'
    ? bloc
        .map((l) => l.trim())
        .filter(Boolean)
        .join(' ')
    : bloc.join('\n').trim();
}

function envDe(lignes: string[]): Record<string, string> {
  const debut = lignes.findIndex((l) => /^ {8}env:\s*$/.test(l));
  if (debut < 0) return {};
  const env: Record<string, string> = {};
  for (const l of lignes.slice(debut + 1)) {
    const m = /^ {10}([A-Z_a-z0-9]+): (.*)$/.exec(l);
    if (!m) {
      if (l.trim() === '' || l.startsWith('          ')) continue;
      break;
    }
    env[m[1]!] = m[2]!.replace(/^'(.*)'$/, '$1');
  }
  return env;
}

export function lireLeWorkflow(texte: string): Travail[] {
  const apres = texte.split('\njobs:\n')[1];
  if (!apres) throw new Error('Aucune section `jobs:`.');
  const parties = `\n${apres}`.split(/\n {2}([a-z_]+):\n/);
  const travaux: Travail[] = [];
  for (let i = 1; i < parties.length; i += 2) {
    const id = parties[i]!;
    const lignes = parties[i + 1]!.split('\n');
    const avantEtapes = lignes.slice(
      0,
      lignes.findIndex((l) => l === '    steps:'),
    );
    const etapes = (parties[i + 1]!.split('\n    steps:\n')[1] ?? '')
      .split(/(?:^|\n) {6}- /)
      .filter((b) => b.trim() !== '')
      .map((bloc): Etape => {
        // Le premier champ suit « - » : on le remet à la marge des autres (8 espaces) pour les lire tous pareil.
        const champs = bloc.split('\n');
        champs[0] = `        ${champs[0]!}`;
        const run = valeurDe(champs, 'run', 8);
        const utilise = valeurDe(champs, 'uses', 8);
        const artefact = /\n {10}name: (\S+)/.exec(`\n${champs.join('\n')}`)?.[1];
        return {
          id: valeurDe(champs, 'id', 8) ?? '',
          si: valeurDe(champs, 'if', 8),
          acte: run
            ? `run: ${run.replace(/\s+/g, ' ')}`
            : `uses: ${(utilise ?? '').split('@')[0]!}${artefact ? ` (${artefact})` : ''}`,
          env: envDe(champs),
        };
      });
    travaux.push({ id, si: valeurDe(avantEtapes, 'if', 4), etapes });
  }
  return travaux;
}

export interface Situation {
  evenement: 'schedule' | 'workflow_dispatch';
  cible?: string;
  nuit?: string;
  ciblee?: string;
  perimetre?: string;
  reference?: string;
}

/** Évalue une expression comme GitHub : contexte absent = chaîne vide, `always()` vrai. Nos expressions n'emploient que && || == != . */
function evaluer(expression: string | null, contexte: Record<string, unknown>): unknown {
  if (expression === null) return true;
  const nettoyee = expression.replace(/^\$\{\{\s*|\s*\}\}$/g, '');
  const f = new Function(...Object.keys(contexte), `return (${nettoyee});`) as (
    ...v: unknown[]
  ) => unknown;
  return f(...Object.values(contexte));
}

/** Pour chaque travail exécuté : ses étapes exécutées, dans l'ordre (la vérification et les contrôles ne sont pas listés). */
export function rejouer(
  travaux: Travail[],
  s: Situation,
): { plan: Record<string, string[]>; envois: Record<string, Record<string, string>> } {
  const resultats: Record<string, string> = {};
  const plan: Record<string, string[]> = {};
  const envois: Record<string, Record<string, string>> = {};
  for (const t of travaux) {
    const needs = Object.fromEntries(
      travaux.map((x) => [
        x.id,
        {
          result: resultats[x.id] ?? 'skipped',
          outputs: { reutiliser: 'false', execution: '' },
        },
      ]),
    );
    const contexte = {
      github: { event_name: s.evenement, ref: s.reference ?? 'refs/heads/main' },
      inputs: { cible: s.cible ?? '', tout_verifier: false },
      vars: {
        NUIT_VERS_PRODUCTION: s.nuit ?? '',
        PUBLICATION_CIBLEE_PRODUCTION: s.ciblee ?? '',
        PUBLICATION_PERIMETRE: s.perimetre ?? '',
      },
      needs,
      always: () => true,
    };
    const lance = t.id === 'verification' || Boolean(evaluer(t.si, contexte));
    if (!lance) {
      resultats[t.id] = 'skipped';
      continue;
    }
    resultats[t.id] = 'success';
    const faites: string[] = [];
    // Comme GitHub : une étape qui n'a pas tourné existe quand même, sans sortie (`steps.cible.outputs.demandee` vaut « »).
    const sorties: Record<string, { outcome: string; outputs: Record<string, string> }> =
      Object.fromEntries(
        t.etapes.filter((e) => e.id).map((e) => [e.id, { outcome: 'skipped', outputs: {} }]),
      );
    for (const e of t.etapes) {
      const ctxEtape = {
        ...contexte,
        steps: sorties,
        success: () => true,
        failure: () => false,
        cancelled: () => false,
      };
      if (e.si !== null && !evaluer(e.si, ctxEtape)) continue;
      faites.push(e.acte);
      if (e.id) {
        // Une sortie écrite par l'étape : `echo "nom=valeur" >> "$GITHUB_OUTPUT"`.
        const ecrite = /echo "([a-z_]+)=([^"]*)" >> "\$GITHUB_OUTPUT"/.exec(e.acte);
        sorties[e.id] = {
          outcome: 'success',
          outputs: ecrite ? { [ecrite[1]!]: ecrite[2]! } : {},
        };
      }
      if (/wrangler deploy|astro build/.test(e.acte)) {
        envois[`${t.id} : ${e.acte}`] = Object.fromEntries(
          Object.entries(e.env).map(([k, v]) => [
            k,
            v.includes('${{') && v.includes('&&') ? String(evaluer(v, contexte)) : v,
          ]),
        );
      }
    }
    plan[t.id] = faites;
  }
  return { plan, envois };
}
export const jouer = (travaux: Travail[], s: Situation) => rejouer(travaux, s).plan;

const workflow = readFileSync(CHEMIN, 'utf8');
const travaux = lireLeWorkflow(workflow);

const TOUTES: Situation[] = [];
for (const ref of ['refs/heads/main', 'refs/heads/une-branche'])
  for (const nuit of ['', 'oui', 'non'])
    for (const ciblee of ['', 'oui', 'non']) {
      TOUTES.push({ evenement: 'schedule', nuit, ciblee, reference: ref });
      for (const cible of ['essai', 'production', 'les deux', 'essai-cible'])
        TOUTES.push({ evenement: 'workflow_dispatch', cible, nuit, ciblee, reference: ref });
    }
const nom = (s: Situation) =>
  `${s.evenement}${s.cible ? ` ${s.cible}` : ''} nuit=${s.nuit || '-'} ciblée=${s.ciblee || '-'} ${s.reference?.replace('refs/heads/', '')}`;

describe('le workflow est lu comme GitHub le lit', () => {
  it('trouve les travaux et leurs étapes', () => {
    expect(travaux.map((t) => t.id)).toEqual([
      'verification',
      'controles',
      'construction',
      'essai',
      'essai_cible',
      'production',
    ]);
    for (const t of travaux.filter((x) => x.id !== 'controles'))
      expect(t.etapes.length, t.id).toBeGreaterThan(2);
  });
});

describe('`essai-cible` n’atteint jamais la production ni essai.ntanova.com', () => {
  const situations = TOUTES.filter((s) => s.cible === 'essai-cible');
  it('ne lance ni le travail essai ordinaire, ni la production, quelles que soient les variables', () => {
    expect(situations.length).toBeGreaterThan(10);
    for (const s of situations) {
      const plan = jouer(travaux, s);
      expect(plan['essai'], nom(s)).toBeUndefined();
      expect(plan['production'], nom(s)).toBeUndefined();
      expect(Object.keys(plan).sort(), nom(s)).toEqual([
        'construction',
        'controles',
        'essai_cible',
        'verification',
      ]);
      expect(
        plan['construction']!.some((a) => /dist-cible/.test(a)),
        nom(s),
      ).toBe(true);
    }
  });

  it('n’envoie vers Cloudflare que le Worker d’essai ciblé, construit avec son fichier d’essai', () => {
    for (const s of situations) {
      const { plan, envois } = rejouer(travaux, s);
      const deploiements = Object.values(plan)
        .flat()
        .filter((a) => /wrangler deploy/.test(a));
      expect(deploiements, nom(s)).toHaveLength(1);
      expect(deploiements[0], nom(s)).toContain('--config dist-cible/server/wrangler.json');
      expect(deploiements[0], nom(s)).not.toContain('--env essai');
      const construction = Object.entries(envois).find(([k]) => /astro build/.test(k));
      expect(construction?.[1]['PUBLICATION_WRANGLER'], nom(s)).toBe(
        './wrangler.publication-essai.jsonc',
      );
    }
  });

  it('ne contrôle en ligne que publication-essai.ntanova.com', () => {
    const essaiCible = travaux.find((t) => t.id === 'essai_cible')!;
    const controles = essaiCible.etapes.find((e) => e.acte.includes('pnpm test:en-ligne'))!;
    expect(controles.env['ADRESSE']).toBe('https://publication-essai.ntanova.com');
    for (const t of travaux.filter((x) => x.id !== 'essai_cible'))
      for (const e of t.etapes) {
        expect(e.env['ADRESSE'] ?? '', `${t.id} : ${e.acte}`).not.toContain('publication-essai');
      }
  });

  it('ne se lance jamais seul de la nuit ni sur une autre valeur', () => {
    for (const s of TOUTES.filter((x) => x.cible !== 'essai-cible')) {
      expect(jouer(travaux, s)['essai_cible'], nom(s)).toBeUndefined();
    }
  });

  it('serait détectée : les conditions d’AVANT le lot la laissaient entrer à la fois dans essai et dans la production', () => {
    // Les deux lignes d'origine. `!= 'production'` et `!= 'essai'` laissent passer toute valeur nouvelle : c'est la fuite que ce
    // test sait voir. Si quelqu'un réécrivait les conditions ainsi, `essai-cible` irait sur essai.ntanova.com et en production.
    const ancienEssai =
      "always() && (github.event_name == 'schedule' || inputs.cible != 'production')";
    const ancienneProduction =
      "always() && ((github.event_name == 'schedule' && vars.NUIT_VERS_PRODUCTION == 'oui') || (github.event_name == 'workflow_dispatch' && inputs.cible != 'essai'))";
    const contexte = {
      github: { event_name: 'workflow_dispatch', ref: 'refs/heads/main' },
      inputs: { cible: 'essai-cible' },
      vars: { NUIT_VERS_PRODUCTION: '' },
      always: () => true,
    };
    expect(evaluer(ancienEssai, contexte)).toBe(true);
    expect(evaluer(ancienneProduction, contexte)).toBe(true);
    // Et les conditions d'aujourd'hui, elles, le refusent :
    const essai = travaux.find((t) => t.id === 'essai')!;
    const production = travaux.find((t) => t.id === 'production')!;
    const ctx = {
      ...contexte,
      needs: {
        construction: { result: 'success' },
        controles: { result: 'success' },
        essai: { result: 'skipped' },
      },
    };
    expect(evaluer(essai.si, ctx)).toBe(false);
    expect(evaluer(production.si, ctx)).toBe(false);
  });
});

/** Ce que chaque situation d'AVANT le lot exécutait (relevé du workflow à `6b70a9c`). */
const ENVOI_ESSAI = [
  'run: node outils/verifier-enseignes.ts',
  'run: pnpm exec wrangler deploy --env essai',
];
const ENVOI_PRODUCTION = [
  'run: node outils/verifier-enseignes.ts',
  'run: pnpm exec wrangler deploy',
];
const sans = (actes: string[] | undefined) =>
  (actes ?? []).filter((a) => !/^uses:|pnpm install|test:en-ligne|^run: for essai/.test(a));

describe('sans la variable PUBLICATION_CIBLEE_PRODUCTION, la mise en ligne est celle d’avant', () => {
  const anciennes = TOUTES.filter((s) => s.cible !== 'essai-cible' && s.ciblee !== 'oui');

  it('construit comme avant : aucune construction ciblée, aucun artefact en plus', () => {
    for (const s of anciennes) {
      const construction = jouer(travaux, s)['construction'];
      expect(construction, nom(s)).toBeDefined();
      expect(
        construction!.some((a) => /dist-cible|site-cible|astro build/.test(a)),
        nom(s),
      ).toBe(false);
      expect(
        construction!.filter((a) => /^run:/.test(a)),
        nom(s),
      ).toContain('run: pnpm build && pnpm poids');
    }
  });

  it('envoie sur essai et en production exactement ce qu’elle envoyait', () => {
    for (const s of anciennes) {
      const plan = jouer(travaux, s);
      if (plan['essai']) expect(sans(plan['essai']), nom(s)).toEqual(ENVOI_ESSAI);
      if (plan['production']) expect(sans(plan['production']), nom(s)).toEqual(ENVOI_PRODUCTION);
      expect(plan['essai_cible'], nom(s)).toBeUndefined();
    }
  });

  it('va aux mêmes endroits qu’avant pour chaque cible et chaque nuit', () => {
    const endroits = (s: Situation) => {
      const plan = jouer(travaux, s);
      return ['essai', 'production'].filter((j) => plan[j]);
    };
    const main = 'refs/heads/main';
    // nuit du lundi
    expect(endroits({ evenement: 'schedule', nuit: '', reference: main })).toEqual(['essai']);
    expect(endroits({ evenement: 'schedule', nuit: 'non', reference: main })).toEqual(['essai']);
    expect(endroits({ evenement: 'schedule', nuit: 'oui', reference: main })).toEqual([
      'essai',
      'production',
    ]);
    // lancement à la main
    for (const nuit of ['', 'oui']) {
      expect(
        endroits({ evenement: 'workflow_dispatch', cible: 'essai', nuit, reference: main }),
      ).toEqual(['essai']);
      expect(
        endroits({ evenement: 'workflow_dispatch', cible: 'production', nuit, reference: main }),
      ).toEqual(['production']);
      expect(
        endroits({ evenement: 'workflow_dispatch', cible: 'les deux', nuit, reference: main }),
      ).toEqual(['essai', 'production']);
    }
    // jamais la production depuis une branche
    for (const cible of ['production', 'les deux'])
      expect(
        endroits({ evenement: 'workflow_dispatch', cible, reference: 'refs/heads/une-branche' }),
      ).not.toContain('production');
  });

  it('se compare, situation par situation, au workflow d’avant le lot quand on le donne', () => {
    const reference = process.env['MISE_EN_LIGNE_REFERENCE'];
    if (!reference) return;
    const avant = lireLeWorkflow(readFileSync(reference, 'utf8'));
    expect(avant.map((t) => t.id)).toEqual([
      'verification',
      'controles',
      'construction',
      'essai',
      'production',
    ]);
    let comparees = 0;
    for (const s of anciennes) {
      expect(jouer(travaux, s), nom(s)).toEqual(jouer(avant, s));
      comparees += 1;
    }
    expect(comparees).toBeGreaterThan(40);
  });
});

describe('avec la variable PUBLICATION_CIBLEE_PRODUCTION = oui', () => {
  const main = 'refs/heads/main';
  it('la production envoie la construction ciblée, avec le fichier de production, et jamais l’ordinaire', () => {
    for (const s of [
      { evenement: 'workflow_dispatch', cible: 'production', ciblee: 'oui', reference: main },
      { evenement: 'workflow_dispatch', cible: 'les deux', ciblee: 'oui', reference: main },
      { evenement: 'schedule', nuit: 'oui', ciblee: 'oui', reference: main },
    ] as Situation[]) {
      const { plan, envois } = rejouer(travaux, s);
      const production = plan['production']!;
      expect(production, nom(s)).toBeDefined();
      expect(
        production.some((a) => a === 'run: pnpm exec wrangler deploy'),
        nom(s),
      ).toBe(false);
      const envoi = production.find((a) => /wrangler deploy/.test(a))!;
      expect(envoi, nom(s)).toContain('--config dist-cible/server/wrangler.json');
      expect(envoi, nom(s)).not.toContain('--env essai');
      expect(
        production.some((a) => a.includes('(site-cible)')),
        nom(s),
      ).toBe(true);
      const construction = Object.entries(envois).find(([k]) => /astro build/.test(k));
      expect(construction?.[1]['PUBLICATION_WRANGLER'], nom(s)).toBe(
        './wrangler.publication-production.jsonc',
      );
    }
  });

  it('la nuit, sans NUIT_VERS_PRODUCTION, la production n’est toujours pas envoyée', () => {
    for (const nuit of ['', 'non']) {
      const plan = jouer(travaux, { evenement: 'schedule', nuit, ciblee: 'oui', reference: main });
      expect(plan['production'], nuit).toBeUndefined();
      // Aucune construction ciblée gaspillée : rien ne sera envoyé.
      expect(
        plan['construction']!.some((a) => /dist-cible/.test(a)),
        nuit,
      ).toBe(false);
    }
  });

  it('valeur autre que « oui » : comme sans la variable', () => {
    for (const ciblee of ['non', 'Oui', 'true', ' oui'])
      expect(
        jouer(travaux, {
          evenement: 'workflow_dispatch',
          cible: 'production',
          ciblee,
          reference: main,
        })['production']!.some((a) => a === 'run: pnpm exec wrangler deploy'),
        ciblee,
      ).toBe(true);
  });
});

describe('les envois ciblés', () => {
  const envoi = (travail: string) =>
    travaux.find((t) => t.id === travail)!.etapes.find((e) => /--config dist-cible/.test(e.acte))!;

  for (const travail of ['essai_cible', 'production']) {
    it(`${travail} : le périmètre vient de la variable GitHub et se limite à « fiches » ou « aucun »`, () => {
      const e = envoi(travail);
      expect(e.acte).toContain('--var "PUBLICATION_PERIMETRE:${PERIMETRE:-fiches}"');
      expect(e.acte).toMatch(/aucun\|fiches\) ;;/);
      expect(e.acte).toContain('exit 1');
      expect(e.env['PERIMETRE']).toBe('${{ vars.PUBLICATION_PERIMETRE }}');
    });
    it(`${travail} : aucun secret du registre ne passe par GitHub`, () => {
      const texte = JSON.stringify(travaux.find((t) => t.id === travail));
      expect(texte).not.toMatch(/PUBLICATION_SECRET|PUBLICATION_RELEVE_JETON/);
    });
  }

  it('le fichier de production garde le nom et l’adresse du site, celui d’essai ni l’un ni l’autre', () => {
    const production = readFileSync('wrangler.publication-production.jsonc', 'utf8');
    const essai = readFileSync('wrangler.publication-essai.jsonc', 'utf8');
    const ordinaire = readFileSync('wrangler.jsonc', 'utf8');
    for (const motif of [/"name": "ntanova-site"/, /"pattern": "ntanova\.com"/])
      expect(production, String(motif)).toMatch(motif);
    expect(ordinaire).toMatch(/"name": "ntanova-site"/);
    expect(essai).toMatch(/"name": "ntanova-site-publication-essai"/);
    expect(essai).toMatch(/"pattern": "publication-essai\.ntanova\.com"/);
    expect(essai).not.toMatch(/"pattern": "(essai\.)?ntanova\.com"/);
    for (const [nomFichier, texte] of [
      ['essai', essai],
      ['production', production],
    ] as const) {
      expect(texte, nomFichier).toContain('"workers_dev": false');
      expect(texte, nomFichier).toContain('"preview_urls": false');
      expect(texte, nomFichier).toContain('"upload_source_maps": false');
      expect(texte, nomFichier).toContain('"new_sqlite_classes": ["RegistrePublication"]');
      // Les commentaires nomment les deux secrets ; aucune ligne ne leur donne de valeur.
      expect(texte, nomFichier).not.toMatch(/"PUBLICATION_(SECRET|RELEVE_JETON)"\s*:/);
    }
    // L'essai se ferme aux moteurs de recherche ; la production ne le fait jamais.
    expect(essai).toContain('"PUBLICATION_SANS_MOTEURS": "oui"');
    expect(essai).toContain('"run_worker_first": true');
    expect(production).not.toContain('PUBLICATION_SANS_MOTEURS');
  });
});
