// Lot 3 SaaS : ce que l'écran « Ma page · Équipements et services » calcule avant d'appeler la base (qui décide :
// `supabase/tests/lot_3_equipements_proposes.test.sql`). Lecture de la version de départ, nettoyage, refus avant envoi,
// aperçu après acceptation (même règle que `prive.equipements_apres`), mots de la provenance.
import { describe, expect, it } from 'vitest';
import {
  CHANGEMENTS_MAX,
  apercuApres,
  changementInutile,
  changementsDeLaProposition,
  changementsNormalises,
  ecartsDeLaPage,
  erreurEquipements,
  lignesDeLaBase,
  lignesEncoreServies,
  memesLignes,
  memeEnvoiEquipements,
  phraseDeLEcart,
  phraseDuChangement,
  provenance,
  type ChangementEquipement,
  type LigneEquipement,
} from '../../src/modele/equipements-proposes';
import { suiviDeLaCorrection } from '../../src/modele/vitrine-ecole';

const ligne = (l: Partial<LigneEquipement> & Pick<LigneEquipement, 'cle'>): LigneEquipement => ({
  nom: null,
  etat: 'present',
  source: 'ecole',
  ditLe: '2026-11-20',
  precision: null,
  ...l,
});
const change = (
  c: Partial<ChangementEquipement> & Pick<ChangementEquipement, 'cle'>,
): ChangementEquipement => ({ nom: null, etat: 'present', precision: null, ...c });

const FICHE = [
  ligne({ cle: 'cantine', etat: 'absent', precision: 'Repas apportés' }),
  ligne({ cle: 'cloture', source: 'terrain', ditLe: '2026-11-10' }),
  ligne({ cle: 'electricite' }),
];

describe('la version de départ', () => {
  it('se lit dans l’ordre de la base ; un « autre » garde son nom, les autres non', () => {
    expect(
      lignesDeLaBase({
        facts: [
          {
            key: 'eau',
            label: 'x',
            value: 'present',
            source: 'terrain',
            observed_on: '2026-11-10',
            note: null,
          },
          {
            key: 'autre',
            label: 'Infirmerie',
            value: 'present',
            source: 'ecole',
            observed_on: '2026-11-20',
            note: '',
          },
          {
            key: 'autre',
            label: null,
            value: 'absent',
            source: 'ecole',
            observed_on: '2026-11-20',
            note: null,
          },
        ],
      }),
    ).toEqual([
      ligne({ cle: 'autre', etat: 'absent' }),
      ligne({ cle: 'autre', nom: 'Infirmerie' }),
      ligne({ cle: 'eau', source: 'terrain', ditLe: '2026-11-10' }),
    ]);
  });
  it('ignore une ligne illisible plutôt que d’inventer', () => {
    expect(lignesDeLaBase(null)).toEqual([]);
    expect(
      lignesDeLaBase({
        facts: [
          null,
          { key: 'piscine', value: 'present', source: 'ecole', observed_on: '2026-11-20' },
          { key: 'eau', value: 'peut-etre', source: 'ecole', observed_on: '2026-11-20' },
          { key: 'eau', value: 'present', source: 'releve', observed_on: '2026-11-20' },
          { key: 'eau', value: 'present', source: 'ecole' },
        ],
      }),
    ).toEqual([]);
  });
  it('les changements gardés par la base se relisent ; « non précisé » n’a pas de précision', () => {
    expect(
      changementsDeLaProposition({
        changes: [
          { key: 'cantine', label: null, value: 'non_precise', note: 'x' },
          { key: 'bibliotheque', label: 'ignoré', value: 'absent', note: ' Fermée ' },
          { key: 'inconnu', value: 'present' },
        ],
      }),
    ).toEqual([
      change({ cle: 'bibliotheque', etat: 'absent', precision: 'Fermée' }),
      change({ cle: 'cantine', etat: 'non_precise' }),
    ]);
  });
});

describe('avant l’envoi', () => {
  it('nettoie : espaces, nom d’un « autre » seulement, pas de précision pour « non précisé », trié', () => {
    expect(
      changementsNormalises([
        change({ cle: 'eau', nom: 'x', precision: '  ' }),
        change({ cle: 'autre', nom: '  Infirmerie ', precision: ' Ouverte le matin ' }),
        change({ cle: 'cantine', etat: 'non_precise', precision: 'x' }),
      ]),
    ).toEqual([
      change({ cle: 'autre', nom: 'Infirmerie', precision: 'Ouverte le matin' }),
      change({ cle: 'cantine', etat: 'non_precise' }),
      change({ cle: 'eau' }),
    ]);
  });
  it('un changement qui ne change rien : la même règle que la base', () => {
    const [cantine, cloture] = FICHE;
    // « Non précisé » là où rien n'est dit.
    expect(changementInutile(undefined, change({ cle: 'eau', etat: 'non_precise' }))).toBe(true);
    // L'école redit ce qu'elle a déclaré.
    expect(
      changementInutile(
        cantine,
        change({ cle: 'cantine', etat: 'absent', precision: ' Repas apportés ' }),
      ),
    ).toBe(true);
    // Une autre précision, un autre état : un changement.
    expect(changementInutile(cantine, change({ cle: 'cantine', etat: 'absent' }))).toBe(false);
    expect(changementInutile(cantine, change({ cle: 'cantine' }))).toBe(false);
    // Une ligne vue sur place que l'école déclare devient la sienne : un changement.
    expect(changementInutile(cloture, change({ cle: 'cloture' }))).toBe(false);
    // Retirer ce que la fiche dit : un changement.
    expect(changementInutile(cloture, change({ cle: 'cloture', etat: 'non_precise' }))).toBe(false);
  });
  it('dit ce qui empêche l’envoi, en mots de l’école', () => {
    expect(erreurEquipements(FICHE, [])).toMatch(/au moins un équipement/);
    expect(
      erreurEquipements(
        FICHE,
        Array.from({ length: CHANGEMENTS_MAX + 1 }, (_, i) =>
          change({ cle: 'autre', nom: `A${i}` }),
        ),
      ),
    ).toMatch(/au plus 40 changements/);
    expect(erreurEquipements(FICHE, [change({ cle: 'autre', nom: '  ' })])).toMatch(/Nommez/);
    expect(erreurEquipements(FICHE, [change({ cle: 'autre', nom: 'x'.repeat(81) })])).toMatch(
      /80 caractères/,
    );
    expect(erreurEquipements(FICHE, [change({ cle: 'eau', precision: 'x'.repeat(301) })])).toMatch(
      /300 caractères/,
    );
    expect(
      erreurEquipements(FICHE, [change({ cle: 'eau' }), change({ cle: 'eau', etat: 'absent' })]),
    ).toBe('« Eau » est proposé deux fois.');
    expect(erreurEquipements(FICHE, [change({ cle: 'electricite' })])).toMatch(
      /^Rien ne change pour « Électricité »/,
    );
    expect(erreurEquipements(FICHE, [change({ cle: 'eau' })])).toBeNull();
  });
  it('un même contenu garde son identifiant (double appui, réponse perdue) ; un autre en tire un neuf', () => {
    const a = {
      siteId: 's',
      base: { facts: [] },
      changements: [change({ cle: 'eau', precision: 'Puits' })],
    };
    expect(
      memeEnvoiEquipements(a, {
        ...a,
        changements: [change({ cle: 'eau', precision: ' Puits ' })],
      }),
    ).toBe(true);
    expect(memeEnvoiEquipements(a, { ...a, changements: [change({ cle: 'eau' })] })).toBe(false);
    expect(memeEnvoiEquipements(a, { ...a, base: { facts: [{}] } })).toBe(false);
    expect(memeEnvoiEquipements(a, { ...a, siteId: 't' })).toBe(false);
  });
});

describe('l’aperçu après relecture', () => {
  it('les équipements nommés deviennent une déclaration de l’école datée ; « non précisé » retire ; le reste ne bouge pas', () => {
    expect(
      apercuApres(
        FICHE,
        [
          change({ cle: 'cantine', precision: 'Repas chauds' }),
          change({ cle: 'cloture', etat: 'non_precise' }),
          change({ cle: 'autre', nom: 'Infirmerie', etat: 'absent' }),
        ],
        '2026-12-04',
      ),
    ).toEqual([
      ligne({ cle: 'autre', nom: 'Infirmerie', etat: 'absent', ditLe: '2026-12-04' }),
      ligne({ cle: 'cantine', precision: 'Repas chauds', ditLe: '2026-12-04' }),
      FICHE[2],
    ]);
  });
  it('une absence ne se déduit jamais d’un silence : retirer n’écrit pas « absent »', () => {
    const apres = apercuApres(
      FICHE,
      [change({ cle: 'electricite', etat: 'non_precise' })],
      '2026-12-04',
    );
    expect(apres.find((l) => l.cle === 'electricite')).toBeUndefined();
    expect(apres.some((l) => l.etat === 'non_precise')).toBe(false);
  });
});

describe('les mots de l’écran', () => {
  it('disent qui le dit et quand, comme la fiche publique', () => {
    const [cantine, cloture, electricite] = FICHE;
    expect(provenance(cloture!)).toBe('vu sur place par NTanova le 10 nov. 2026');
    expect(provenance(electricite!)).toBe('dit par l’école le 20 nov. 2026');
    expect(provenance(cantine!)).toBe('absent, d’après l’école (20 nov. 2026)');
  });
  it('un changement en une phrase ; « non précisé » dit qu’il retire', () => {
    expect(phraseDuChangement(change({ cle: 'cantine', precision: 'Repas chauds' }))).toBe(
      'Cantine : il y en a — Repas chauds',
    );
    expect(phraseDuChangement(change({ cle: 'cloture', etat: 'non_precise' }))).toBe(
      'Clôture : non précisé (retiré de votre page)',
    );
    expect(phraseDuChangement(change({ cle: 'autre', nom: 'Infirmerie', etat: 'absent' }))).toBe(
      'Infirmerie : il n’y en a pas',
    );
  });
  it('le suivi parle des équipements, avec les mêmes trois temps', () => {
    const p = { dialogue: [], enLigneLe: '2026-12-04T10:00:00Z' };
    expect(suiviDeLaCorrection({ ...p, statut: 'acceptee' }, undefined, 'equipements').phrase).toBe(
      'Équipements acceptés. NTanova doit encore confirmer leur mise en ligne.',
    );
    expect(
      suiviDeLaCorrection({ ...p, statut: 'en_ligne' }, { publie: true }, 'equipements').phrase,
    ).toBe('Vos équipements sont sur votre page.');
    expect(
      suiviDeLaCorrection({ ...p, statut: 'remplacee' }, undefined, 'equipements').phrase,
    ).toBe('Une version plus récente des équipements a été mise en ligne à sa place.');
  });
});

describe('deux listes qui disent la même chose', () => {
  it('se comparent champ par champ, quel que soit l’ordre des clés ou des lignes', () => {
    const [cantine, cloture] = FICHE;
    const renverse = {
      precision: cantine!.precision,
      ditLe: cantine!.ditLe,
      source: cantine!.source,
      etat: cantine!.etat,
      nom: null,
      cle: cantine!.cle,
    };
    expect(memesLignes([cantine!, cloture!], [cloture!, renverse])).toBe(true);
    expect(memesLignes([cantine!], [{ ...cantine!, ditLe: '2026-12-04' }])).toBe(false);
    expect(memesLignes([cantine!], [{ ...cantine!, precision: null }])).toBe(false);
    expect(memesLignes([cantine!], [])).toBe(false);
    expect(memesLignes([undefined], [undefined])).toBe(true);
    expect(memesLignes([cantine!], [undefined])).toBe(false);
  });
});

describe('une correction acceptée, servie dans une révision plus récente (revue de la PR 274)', () => {
  const correction = [
    change({ cle: 'cantine', precision: 'Repas chauds' }),
    change({ cle: 'cloture', etat: 'non_precise' }),
  ];
  const acceptee = apercuApres(FICHE, correction, '2026-12-04');
  it('est en ligne quand ses lignes y sont encore, telles que l’acceptation les a écrites (même règle que la base)', () => {
    // Un relevé ou une saisie de NTanova a changé un autre équipement : la correction est sur la page.
    expect(
      lignesEncoreServies(
        [...acceptee, ligne({ cle: 'eau', source: 'terrain', ditLe: '2026-12-05' })],
        correction,
        '2026-12-04',
      ),
    ).toBe(true);
  });
  it('est remplacée quand une de ses lignes a changé, ou qu’une ligne retirée est revenue', () => {
    const autreCantine = acceptee.map((l) =>
      l.cle === 'cantine' ? { ...l, precision: 'Le midi', ditLe: '2026-12-05' } : l,
    );
    expect(lignesEncoreServies(autreCantine, correction, '2026-12-04')).toBe(false);
    expect(lignesEncoreServies([...acceptee, FICHE[1]!], correction, '2026-12-04')).toBe(false);
    expect(lignesEncoreServies(acceptee, [], '2026-12-04')).toBe(false);
  });
});

describe('un brouillon repris sur une page qui a changé (revue de la PR 274)', () => {
  const [cantine, cloture, electricite] = FICHE;
  const redite = { ...cantine!, precision: 'Repas le mercredi', ditLe: '2026-12-02' };
  const maintenant = [
    redite,
    electricite!,
    ligne({ cle: 'eau', source: 'terrain', ditLe: '2026-12-01' }),
  ];
  const brouillon = [change({ cle: 'cantine', precision: 'Repas chauds' })];
  it('liste chaque ligne qui a changé, dans l’ordre de la page, et dit si le brouillon la corrige aussi', () => {
    expect(ecartsDeLaPage(FICHE, maintenant, brouillon)).toEqual([
      { cle: 'cantine', nom: null, avant: cantine, maintenant: redite, corrigee: brouillon[0] },
      { cle: 'cloture', nom: null, avant: cloture, maintenant: null, corrigee: null },
      { cle: 'eau', nom: null, avant: null, maintenant: maintenant[2], corrigee: null },
    ]);
    expect(ecartsDeLaPage(FICHE, [...FICHE].reverse(), brouillon)).toEqual([]);
  });
  it('dit chaque écart en une phrase : avant → maintenant, avec qui le dit', () => {
    const [c, retiree, ajoutee] = ecartsDeLaPage(FICHE, maintenant, brouillon);
    expect(phraseDeLEcart(c!)).toBe(
      'Cantine : il n’y en a pas (« Repas apportés »), dit par l’école le 20 nov. 2026 → il n’y en a pas (« Repas le mercredi »), dit par l’école le 2 déc. 2026.',
    );
    expect(phraseDeLEcart(retiree!)).toBe(
      'Clôture : il y en a, vu sur place par NTanova le 10 nov. 2026 → plus rien n’est dit.',
    );
    expect(phraseDeLEcart(ajoutee!)).toBe(
      'Eau : rien n’était dit → il y en a, vu sur place par NTanova le 1 déc. 2026.',
    );
  });
});
