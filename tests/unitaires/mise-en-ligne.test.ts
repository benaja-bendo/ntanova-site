import { verifierEnseignes } from '../../outils/verifier-enseignes';
import { readdirSync, readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

/**
 * La mise en ligne de nuit n'envoie la production que sur ordre (ticket #55, décision du fondateur du 02/11/2026) :
 * tant que la variable GitHub `NUIT_VERS_PRODUCTION` ne vaut pas « oui », la nuit met à jour essai seulement.
 * Un lancement à la main garde son sens : `cible` dit où aller.
 *
 * Le test lit la condition de la tâche `production` dans le workflow et l'évalue pour chaque situation :
 * on ne peut pas déclencher une nuit de GitHub pour l'essayer.
 */

const workflow = readFileSync('.github/workflows/mise-en-ligne.yml', 'utf8');

function conditionDeLaProduction(): string {
  const bloc = /\n {2}production:\n[\s\S]*?\n {4}if: >-\n((?: {6}.*\n)+)/.exec(workflow);
  if (!bloc?.[1]) throw new Error('La condition de la tâche `production` est introuvable.');
  return bloc[1]
    .split('\n')
    .map((ligne) => ligne.trim())
    .filter(Boolean)
    .join(' ');
}

interface Situation {
  evenement: 'schedule' | 'workflow_dispatch';
  cible?: 'essai' | 'production' | 'les deux';
  variable?: string;
  reference?: string;
  construction?: string;
  essai?: string;
  controles?: string;
}

/** Évalue la condition comme GitHub : un contexte absent vaut une chaîne vide, `always()` est vrai. */
function production(s: Situation): boolean {
  const expression = conditionDeLaProduction();
  const contexte = {
    github: { event_name: s.evenement, ref: s.reference ?? 'refs/heads/main' },
    inputs: { cible: s.cible ?? '' },
    vars: { NUIT_VERS_PRODUCTION: s.variable ?? '' },
    needs: {
      construction: { result: s.construction ?? 'success' },
      controles: { result: s.controles ?? 'success' },
      essai: { result: s.essai ?? 'success' },
    },
    always: () => true,
  };
  // L'expression est écrite dans notre propre workflow ; ses opérateurs (&&, ||, ==, !=) sont ceux de JavaScript.
  const evaluer = new Function(...Object.keys(contexte), `return (${expression});`) as (
    ...valeurs: unknown[]
  ) => boolean;
  return evaluer(...Object.values(contexte));
}

describe('la mise en ligne de nuit', () => {
  it('ne va pas en production quand la variable n’est pas posée', () => {
    expect(production({ evenement: 'schedule' })).toBe(false);
  });

  it('ne va pas en production quand la variable dit « non »', () => {
    expect(production({ evenement: 'schedule', variable: 'non' })).toBe(false);
  });

  it('ne va pas en production pour toute autre valeur que « oui »', () => {
    expect(production({ evenement: 'schedule', variable: 'Oui ' })).toBe(false);
    expect(production({ evenement: 'schedule', variable: 'true' })).toBe(false);
  });

  it('va en production quand la variable dit « oui »', () => {
    expect(production({ evenement: 'schedule', variable: 'oui' })).toBe(true);
  });

  it('reste soumise aux contrôles, même quand la variable dit « oui »', () => {
    expect(production({ evenement: 'schedule', variable: 'oui', construction: 'failure' })).toBe(
      false,
    );
    expect(production({ evenement: 'schedule', variable: 'oui', essai: 'failure' })).toBe(false);
  });
});

describe('un lancement à la main', () => {
  it('exige tous les contrôles avant production, jamais leur simple réutilisation', () => {
    for (const controles of ['failure', 'cancelled', 'skipped', ''])
      expect(production({ evenement: 'workflow_dispatch', cible: 'production', controles })).toBe(
        false,
      );
  });
  it('va en production quand on le demande, sans dépendre de la variable', () => {
    expect(production({ evenement: 'workflow_dispatch', cible: 'production' })).toBe(true);
    expect(production({ evenement: 'workflow_dispatch', cible: 'les deux' })).toBe(true);
  });

  it('ne va pas en production quand on ne veut que l’essai', () => {
    expect(production({ evenement: 'workflow_dispatch', cible: 'essai' })).toBe(false);
    expect(production({ evenement: 'workflow_dispatch', cible: 'essai', variable: 'oui' })).toBe(
      false,
    );
  });

  it('ne part jamais d’une branche autre que main', () => {
    expect(
      production({
        evenement: 'workflow_dispatch',
        cible: 'production',
        reference: 'refs/heads/une-branche',
      }),
    ).toBe(false);
  });

  it('ne va pas en production quand l’essai a échoué', () => {
    expect(
      production({ evenement: 'workflow_dispatch', cible: 'les deux', essai: 'failure' }),
    ).toBe(false);
  });
});

describe('ce que l’administration promet de la mise en ligne', () => {
  // La nuit ne met à jour qu'essai tant que `NUIT_VERS_PRODUCTION` n'est pas « oui » : « cette nuit à 2 h »,
  // écrit sous un geste de publication, annonçait ntanova.com à une heure que rien ne garantissait (ticket #62, M3).
  // L'administration dit « à la prochaine mise à jour du site », vrai dans les deux cas.
  const ecrans = readdirSync('src/app/admin')
    .filter((nom) => nom.endsWith('.tsx'))
    .map((nom) => ({ nom, texte: readFileSync(`src/app/admin/${nom}`, 'utf8') }));

  it('lit bien les écrans de l’administration', () => {
    expect(ecrans.length).toBeGreaterThan(5);
    expect(ecrans.some((e) => e.texte.includes('prochaine mise à jour du site'))).toBe(true);
  });

  it('ne promet aucune heure ni aucune nuit pour l’arrivée d’un changement sur ntanova.com', () => {
    const promesses = ecrans.flatMap(({ nom, texte }) =>
      texte
        .split('\n')
        .map((ligne, i) => ({ ligne, endroit: `${nom}:${i + 1}` }))
        .filter(({ ligne }) => /cette nuit|chaque nuit|à 2 h|à 2 heures/.test(ligne))
        .map(({ endroit }) => endroit),
    );
    expect(promesses).toEqual([]);
  });
});

describe('la construction réelle ne contourne pas les contrôles', () => {
  const bloc = /\n {2}construction:\n[\s\S]*?\n {4}if: >-\n((?: {6}.*\n)+)/.exec(workflow);
  if (!bloc?.[1]) throw new Error('Condition de construction absente.');
  const expression = bloc[1]
    .split('\n')
    .map((l) => l.trim())
    .filter(Boolean)
    .join(' ');
  function construire({
    cible = 'essai',
    evenement = 'workflow_dispatch',
    preuve = 'false',
    verification = 'success',
    controles = 'skipped',
    force = false,
  } = {}) {
    const evaluer = new Function('github', 'inputs', 'needs', 'always', `return (${expression});`);
    return evaluer(
      { event_name: evenement },
      { cible, tout_verifier: force },
      {
        verification: { result: verification, outputs: { reutiliser: preuve } },
        controles: { result: controles },
      },
      () => true,
    );
  }
  it('réutilise seulement pour essai après une preuve valide', () => {
    expect(construire({ preuve: 'true' })).toBe(true);
    expect(construire({ preuve: 'true', cible: 'production' })).toBe(false);
    expect(construire({ preuve: 'true', force: true })).toBe(false);
    expect(construire({ preuve: 'true', evenement: 'schedule' })).toBe(false);
  });
  it('une preuve absente ou défaillante impose des contrôles réussis', () => {
    expect(construire()).toBe(false);
    expect(construire({ controles: 'success' })).toBe(true);
    expect(construire({ preuve: 'true', verification: 'failure' })).toBe(false);
    for (const controles of ['failure', 'cancelled'])
      expect(construire({ preuve: 'true', controles })).toBe(false);
  });
});

describe('déploiement essai après réutilisation des contrôles', () => {
  it('évalue explicitement la construction même si un ancêtre est sauté', () => {
    const condition = /\n {2}essai:\n[\s\S]*?\n {4}if: >-\n((?: {6}.*\n)+)/.exec(workflow)?.[1];
    expect(condition).toBeDefined();
    const evaluer = new Function(
      'github',
      'inputs',
      'needs',
      'always',
      `return (${condition!.trim().replace(/\n/g, ' ')});`,
    );
    const resultat = (construction: string, cible = 'essai') =>
      evaluer(
        { event_name: 'workflow_dispatch' },
        { cible },
        { construction: { result: construction } },
        () => true,
      );
    expect(resultat('success')).toBe(true);
    expect(resultat('success', 'production')).toBe(false);
    for (const etat of ['failure', 'cancelled', 'skipped']) expect(resultat(etat)).toBe(false);
  });
});

describe('les contrôles en ligne juste après un envoi', () => {
  // 11/12/2026 : la production était bien partie chez Cloudflare, mais /relais/ réclamait un fichier de l'ancienne
  // construction, absent depuis l'envoi. Le seul contrôle en ligne échoué a rougi toute la mise en ligne ; rejoué
  // ensuite, il passait. Les contrôles attendent donc la bascule et se rejouent, sans jamais être sautés.
  const etapes = workflow
    .split('      - name: Contrôles en ligne\n')
    .slice(1)
    .map((suite) => suite.split('\n      - uses:')[0] ?? '');

  for (const adresse of [
    'https://essai.ntanova.com',
    'https://publication-essai.ntanova.com',
    'https://ntanova.com',
  ]) {
    it(`se rejouent avant de conclure à un échec (${adresse})`, () => {
      const etape = etapes.find((e) => e.endsWith(`ADRESSE: ${adresse}`));
      expect(etape, `étape « Contrôles en ligne » de ${adresse}`).toBeDefined();
      expect(etape).toContain('for essai in 1 2 3 4');
      expect(etape).toContain('pnpm test:en-ligne && exit 0');
      expect(etape).toContain('sleep 60');
      // Quatre échecs de suite : la mise en ligne reste rouge, rien n'est avalé.
      expect(etape).toMatch(/done\n\s+exit 1\n/);
      expect(etape).not.toContain('continue-on-error');
      expect(etape).not.toContain('|| true');
    });
  }
});

describe('la construction mise en ligne', () => {
  // Recette de la refonte (25/11) : `PUBLIC_FORMULAIRES` existait dans le code, aucune mise en ligne ne le transmettait.
  it('reçoit chaque réglage public déclaré par le site (le faux serveur mis à part)', () => {
    const reglages = [
      ...readFileSync('astro.config.mjs', 'utf8').matchAll(/^ {6}(PUBLIC_[A-Z_]+): envField/gm),
    ]
      .map((m) => m[1]!)
      .filter((nom) => nom !== 'PUBLIC_ADAPTATEUR');
    expect(reglages).toContain('PUBLIC_FORMULAIRES');
    const manquants = reglages.filter((nom) => !workflow.includes(`${nom}: \${{ vars.${nom} }}`));
    expect(manquants).toEqual([]);
  });
});

it('revérifie les enseignes de chaque artefact avant chaque envoi', () => {
  expect(workflow).toContain("NTANOVA_RELEVE_ENSEIGNES: 'oui'");
  expect(workflow).toMatch(/dist\/\s+\.astro\/enseignes\.json/);
  for (const cible of ['essai', 'production']) {
    const bloc = workflow.split('\n  ' + cible + ':\n')[1]!.split(/\n {2}\w+:\n/)[0]!;
    expect(bloc).toMatch(
      /download-artifact@[\s\S]*run: node outils\/verifier-enseignes.ts[\s\S]*run: pnpm exec wrangler deploy/,
    );
  }
});

describe('les enseignes déjà construites', () => {
  const id = '94000000-0000-4000-8000-000000000001';
  const campus_id = '24000000-0000-4000-8000-000000000001';
  const photo = { campus_id, id };
  const fichiers = [
    id + '.webp',
    'vignettes/' + id + '-carree.webp',
    'vignettes/' + id + '-large.webp',
  ];
  const verifier = (lire: typeof fetch, liste = fichiers) =>
    verifierEnseignes([photo], liste, 'https://exemple.invalid', 'publique', lire);
  it('refuse un retrait ou un changement de campus même après un premier envoi réussi', async () => {
    let reponse = [photo];
    const lire: typeof fetch = async (url, options) => {
      expect(String(url)).toContain('/rest/v1/public_campus_photos?select=campus_id%2Cid');
      expect(options?.cache).toBe('no-store');
      return Response.json(reponse);
    };
    await verifier(lire);
    reponse = [];
    await expect(verifier(lire)).rejects.toThrow('retirée');
    reponse = [{ ...photo, campus_id: id }];
    await expect(verifier(lire)).rejects.toThrow('réaffectée');
  });
  it('bloque une panne, une réponse invalide et toute variante sans justificatif', async () => {
    await expect(verifier(async () => new Response(null, { status: 503 }))).rejects.toThrow(
      'indisponibles',
    );
    await expect(verifier(async () => Response.json([{}]))).rejects.toThrow();
    await expect(
      verifier(async () => Response.json([photo]), [...fichiers, 'autre.webp']),
    ).rejects.toThrow('incohérents');
    await expect(verifier(async () => Response.json([photo]), fichiers.slice(1))).rejects.toThrow(
      'incohérents',
    );
  });
  it('poursuit au-delà des mille premiers couples', async () => {
    const page = Array.from({ length: 1000 }, () => ({ ...photo, campus_id: id }));
    await verifier(async (url) => Response.json(String(url).endsWith('offset=0') ? page : [photo]));
  });
});
