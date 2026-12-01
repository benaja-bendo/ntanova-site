import { describe, expect, it } from 'vitest';
import {
  dejaNote,
  erreursFormulaireEcole,
  erreursProfil,
  profilApresEcriture,
  formulaireDe,
  saisieProfilDe,
  versCorrection,
  versProfil,
  type FormulaireEcole,
} from '../../src/modele/correction-ecole';
import type { EcoleVue, ProfilDuSite } from '../../src/modele/ports';

const ecole: EcoleVue = {
  id: 'e1',
  institutionId: 'i1',
  nom: '[École]',
  etiquette: null,
  quartier: null,
  division: 'Tié-Tié',
  divisionId: 'd1',
  publication: 'publiee',
  origine: 'field',
  retrait: null,
  corbeille: null,
  aSituer: false,
  position: { latitude: -4.79105, longitude: 11.925 },
  confiee: null,
  typeEcole: 'privee',
  niveaux: ['primaire', 'college'],
  programme: 'Bilingue',
  repere: '[Repère]',
  numeroEnseigne: '242060000001',
  formations: 0,
  verifieeLe: null,
  etatVerification: 'relevee',
};

const formulaire = (champs: Partial<FormulaireEcole> = {}): FormulaireEcole => ({
  ...formulaireDe(ecole),
  ...champs,
});

describe('corriger une fiche à la main (administration)', () => {
  it('le formulaire part de la fiche, le numéro écrit par groupes', () => {
    expect(formulaireDe(ecole)).toEqual({
      nom: '[École]',
      typeEcole: 'privee',
      niveaux: ['primaire', 'college'],
      programme: 'Bilingue',
      repere: '[Repère]',
      numeroEnseigne: '+242 06 000 00 01',
    });
    expect(
      formulaireDe({ ...ecole, programme: null, repere: null, numeroEnseigne: null }),
    ).toMatchObject({ programme: '', repere: '', numeroEnseigne: '' });
  });

  describe('ce qui part vers la base', () => {
    it('rien quand rien n’a changé', () => {
      expect(versCorrection(ecole, formulaire())).toEqual({});
    });

    it('seulement ce qui a changé : le reste de la fiche n’est pas touché', () => {
      expect(versCorrection(ecole, formulaire({ typeEcole: 'publique' }))).toEqual({
        typeEcole: 'publique',
      });
      expect(versCorrection(ecole, formulaire({ niveaux: ['creche', 'primaire'] }))).toEqual({
        niveaux: ['creche', 'primaire'],
      });
    });

    it('l’ordre des niveaux ne compte pas', () => {
      expect(versCorrection(ecole, formulaire({ niveaux: ['college', 'primaire'] }))).toEqual({});
    });

    it('nettoie le nom et le numéro', () => {
      expect(
        versCorrection(ecole, formulaire({ nom: '  [École B] ', numeroEnseigne: '06 000 00 02' })),
      ).toEqual({ nom: '[École B]', numeroEnseigne: '242060000002' });
    });

    it('un champ vidé devient « rien », pas une ligne vide', () => {
      expect(
        versCorrection(ecole, formulaire({ programme: '  ', repere: '', numeroEnseigne: '' })),
      ).toEqual({ programme: null, repere: null, numeroEnseigne: null });
    });
  });

  describe('les contrôles', () => {
    it('une fiche complète, ou presque vide, ne dit rien', () => {
      expect(erreursFormulaireEcole(formulaire())).toEqual({});
      expect(
        erreursFormulaireEcole(
          formulaire({ niveaux: [], programme: '', repere: '', numeroEnseigne: '' }),
        ),
      ).toEqual({});
    });

    it('veut un nom, et dit tout en français, en tutoyant', () => {
      expect(erreursFormulaireEcole(formulaire({ nom: '   ' })).nom).toBe(
        'Écris le nom de l’école.',
      );
      expect(erreursFormulaireEcole(formulaire({ nom: 'a'.repeat(201) })).nom).toMatch(/trop long/);
    });

    it('refuse un numéro incomplet, et des lignes trop longues', () => {
      expect(erreursFormulaireEcole(formulaire({ numeroEnseigne: '06 12' }))).toHaveProperty(
        'numeroEnseigne',
      );
      expect(erreursFormulaireEcole(formulaire({ programme: 'a'.repeat(201) }))).toHaveProperty(
        'programme',
      );
      expect(erreursFormulaireEcole(formulaire({ repere: 'a'.repeat(301) }))).toHaveProperty(
        'repere',
      );
    });

    it('une valeur que la version ne connaît pas dit un message, jamais « Invalid option »', () => {
      const e = erreursFormulaireEcole(
        formulaire({ typeEcole: 'demain' as never, niveaux: ['demain' as never] }),
      );
      expect(e.typeEcole).toMatch(/type/i);
      expect(e.niveaux).toMatch(/niveau/i);
      expect(`${e.typeEcole} ${e.niveaux}`).not.toMatch(/invalid|expected/i);
    });
  });
});

// 29/11 : les horaires et les langues du site, écrits ensemble par `set_campus_profile`, avec une seule source et un seul jour.
describe('les horaires et les langues du site, dans « En bref »', () => {
  const AUJOURDHUI = '2026-11-29';
  const DIT: ProfilDuSite = {
    horaires: ['journee', 'soir'],
    langues: ['francais', 'anglais'],
    source: 'ecole',
    ditLe: '2026-11-20',
  };

  it('la saisie part de la fiche, sans source ni jour remplis d’avance', () => {
    expect(saisieProfilDe(DIT)).toEqual({
      horaires: ['journee', 'soir'],
      langues: ['francais', 'anglais'],
      source: '',
      ditLe: '',
    });
    expect(saisieProfilDe(null)).toEqual({ horaires: [], langues: [], source: '', ditLe: '' });
  });

  it('rien ne part si les puces n’ont pas changé et que rien n’est redit', () => {
    expect(versProfil(DIT, saisieProfilDe(DIT))).toBeNull();
    expect(versProfil(null, saisieProfilDe(null))).toBeNull();
    // Une liste vide redite ne fait rien : il n'y a rien à dater.
    expect(versProfil(null, { horaires: [], langues: [], source: 'ecole', ditLe: '' })).toBeNull();
  });

  it('une maternelle au matin seulement garde ses langues, et dit qui et quand', () => {
    const saisie = { ...saisieProfilDe(DIT), horaires: ['matin' as const] };
    expect(versProfil(DIT, { ...saisie, source: 'administration', ditLe: '2026-11-29' })).toEqual({
      horaires: ['matin'],
      langues: ['francais', 'anglais'],
      source: 'administration',
      ditLe: '2026-11-29',
    });
  });

  it('les listes partent dans l’ordre de la journée et de la liste, sans doublon', () => {
    expect(
      versProfil(null, {
        horaires: ['soir', 'matin', 'soir'],
        langues: ['lingala', 'francais'],
        source: 'ecole',
        ditLe: '2026-11-28',
      }),
    ).toEqual({
      horaires: ['matin', 'soir'],
      langues: ['francais', 'lingala'],
      source: 'ecole',
      ditLe: '2026-11-28',
    });
  });

  it('tout décocher retire le profil, sa source et son jour', () => {
    expect(versProfil(DIT, { horaires: [], langues: [], source: '', ditLe: '' })).toEqual({
      horaires: [],
      langues: [],
      source: null,
      ditLe: null,
    });
    expect(erreursProfil(DIT, { horaires: [], langues: [], source: '', ditLe: '' })).toEqual({});
  });

  it('l’école qui redit les mêmes horaires change seulement la source et le jour', () => {
    expect(
      versProfil(DIT, { ...saisieProfilDe(DIT), source: 'ecole', ditLe: '2026-11-29' }),
    ).toEqual({ ...DIT, ditLe: '2026-11-29' });
  });

  it('un changement sans source ni jour, ou avec un jour à venir, est refusé en français', () => {
    const change = { ...saisieProfilDe(DIT), horaires: ['matin' as const] };
    expect(erreursProfil(DIT, change, AUJOURDHUI)).toEqual({
      sourceProfil: 'Dis qui le dit : l’école, ou NTanova.',
      ditLeProfil: 'Indique le jour où ce fut dit, pas une date future.',
    });
    expect(
      erreursProfil(DIT, { ...change, source: 'ecole', ditLe: '2026-11-30' }, AUJOURDHUI),
    ).toEqual({ ditLeProfil: 'Indique le jour où ce fut dit, pas une date future.' });
    expect(
      erreursProfil(DIT, { ...change, source: 'ecole', ditLe: AUJOURDHUI }, AUJOURDHUI),
    ).toEqual({});
    // Un jour redit sans la source : la source manque.
    expect(erreursProfil(DIT, { ...saisieProfilDe(DIT), ditLe: AUJOURDHUI }, AUJOURDHUI)).toEqual({
      sourceProfil: 'Dis qui le dit : l’école, ou NTanova.',
    });
    expect(erreursProfil(DIT, saisieProfilDe(DIT), AUJOURDHUI)).toEqual({});
  });
});

// Lot 2 SaaS (ticket 258) : chaque rubrique garde sa provenance ; la même règle que `set_campus_profile`.
describe('la provenance des horaires et des langues, rubrique par rubrique', () => {
  const AVANT: ProfilDuSite = {
    horaires: ['matin'],
    langues: ['francais', 'lingala'],
    source: 'ecole',
    ditLe: '2026-11-20',
    provenance: {
      horaires: { source: 'ecole', ditLe: '2026-11-20' },
      langues: { source: 'ecole', ditLe: '2026-11-20' },
    },
  };
  // Ce que l'écran envoie : les listes, qui le dit et quand, sans provenance lue.
  const ENVOYE: ProfilDuSite = {
    horaires: AVANT.horaires,
    langues: AVANT.langues,
    source: 'ecole',
    ditLe: '2026-11-20',
  };
  const ecrire = (p: Partial<ProfilDuSite>): ProfilDuSite => ({
    ...ENVOYE,
    ...p,
  });

  it('changer les horaires seuls ne redate pas les langues', () => {
    expect(
      profilApresEcriture(
        AVANT,
        ecrire({
          horaires: ['matin', 'apres_midi'],
          source: 'administration',
          ditLe: '2026-11-25',
        }),
      ),
    ).toEqual({
      horaires: ['matin', 'apres_midi'],
      langues: ['francais', 'lingala'],
      source: 'administration',
      ditLe: '2026-11-25',
      provenance: {
        horaires: { source: 'administration', ditLe: '2026-11-25' },
        langues: { source: 'ecole', ditLe: '2026-11-20' },
      },
    });
  });

  it('redire le profil sans rien changer date de nouveau les deux rubriques', () => {
    expect(
      profilApresEcriture(AVANT, ecrire({ source: 'administration', ditLe: '2026-11-26' }))
        ?.provenance,
    ).toEqual({
      horaires: { source: 'administration', ditLe: '2026-11-26' },
      langues: { source: 'administration', ditLe: '2026-11-26' },
    });
  });

  it('une rubrique vidée perd sa provenance ; tout vider ne laisse rien', () => {
    expect(
      profilApresEcriture(AVANT, ecrire({ langues: [], source: 'ecole', ditLe: '2026-11-27' }))
        ?.provenance,
    ).toEqual({
      horaires: { source: 'ecole', ditLe: '2026-11-20' },
      langues: null,
    });
    expect(
      profilApresEcriture(AVANT, ecrire({ horaires: [], langues: [], source: null, ditLe: null })),
    ).toBeNull();
  });

  it('un profil lu avant le lot 2 prête sa paire commune aux rubriques non vides', () => {
    const ancien: ProfilDuSite = {
      horaires: ['soir'],
      langues: [],
      source: 'administration',
      ditLe: '2026-11-18',
    };
    expect(
      profilApresEcriture(ancien, {
        ...ancien,
        langues: ['anglais'],
        source: 'ecole',
        ditLe: '2026-11-28',
      })?.provenance,
    ).toEqual({
      horaires: { source: 'administration', ditLe: '2026-11-18' },
      langues: { source: 'ecole', ditLe: '2026-11-28' },
    });
  });

  it('« Déjà noté » dit la provenance de chaque rubrique', () => {
    const p = profilApresEcriture(
      AVANT,
      ecrire({ horaires: ['soir'], source: 'administration', ditLe: '2026-11-25' }),
    );
    expect(dejaNote(p, (d) => d)).toBe(
      'Déjà noté : horaires notés par NTanova le 2026-11-25 ; langues dites par l’école le 2026-11-20.',
    );
    expect(dejaNote(null, (d) => d)).toBeUndefined();
  });
});
