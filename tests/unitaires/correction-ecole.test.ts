import { describe, expect, it } from 'vitest';
import {
  erreursFormulaireEcole,
  erreursProfil,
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
