// Lot C1 de « Mon école » : l'aperçu de « Ma page » d'après la version publiée. Ce qui est protégé ici : aucun bloc ne
// dit « Publié » ce que les familles ne voient pas (mot de la direction d'une fiche non confirmée, admission passée), rien
// n'est inventé quand rien n'est publié, et la porte vers Contact ne porte que des codes fermés et le numéro public.
// La lecture elle-même (projection publique, droits d'un visiteur) : `outils/recette/` sur une pile éphémère.
import { describe, expect, it } from 'vitest';
import {
  admissionOuverte,
  blocsDeLApercu,
  lienDemandeDeChangement,
  ORDRE_DES_RUBRIQUES,
} from '../../src/modele/apercu-page';
import type { EcolePubliee } from '../../src/modele/ports';

const AUJOURDHUI = '2026-12-05';
const ctx = { aujourdhui: AUJOURDHUI, plusieursSites: false };

const ecole = (e: Partial<EcolePubliee> = {}): EcolePubliee => ({
  id: 's',
  institutionId: 'i',
  divisionId: 'd',
  slug: 'ecole',
  numero: '731406',
  nom: '[Exemple] École',
  etiquette: null,
  arrondissement: 'plateau',
  adresse: ['congo', 'brazzaville', 'plateau'],
  divisionNoms: ['Congo', 'Brazzaville', 'Plateau'],
  quartier: null,
  typeEcole: 'privee',
  niveaux: ['primaire'],
  programme: null,
  formations: [],
  repere: null,
  numeroEnseigne: null,
  latitude: null,
  longitude: null,
  etat: 'relevee',
  verifieeLe: null,
  releveeLe: null,
  situeeLe: null,
  misAJourLe: '2026-12-01T00:00:00Z',
  ...e,
});

const blocDe = (e: EcolePubliee | null, rubrique: string, c = ctx) =>
  blocsDeLApercu(e, c).find((b) => b.rubrique === rubrique);

describe('les blocs de l’aperçu', () => {
  it('suivent l’ordre des planches, sans les deux rubriques à circuit, ni l’admission hors du supérieur', () => {
    expect(blocsDeLApercu(ecole(), ctx).map((b) => b.rubrique)).toEqual(
      ORDRE_DES_RUBRIQUES.filter((r) => !['horaires', 'equipements', 'admission'].includes(r)),
    );
    expect(admissionOuverte(ecole({ niveaux: ['superieur'] }))).toBe(true);
    expect(blocDe(ecole({ niveaux: ['superieur'] }), 'admission')?.etat).toBe('absent');
  });

  it('un seul site : rien n’est dit « commun »', () => {
    expect(blocsDeLApercu(ecole(), ctx).some((b) => b.commun)).toBe(false);
  });

  it('rien de publié : chaque bloc le dit, sans contenu', () => {
    const blocs = blocsDeLApercu(null, { ...ctx, plusieursSites: true });
    expect(blocs.every((b) => b.etat === 'sans_page' && b.lignes.length === 0)).toBe(true);
    expect(blocs.filter((b) => b.commun).map((b) => b.rubrique)).toEqual([
      'identite',
      'presentation',
      'photos',
    ]);
  });

  it('le mot de la direction d’une fiche non confirmée n’est pas affiché ; confirmée, il est publié', () => {
    const mot = { texte: 'Bienvenue.', ditLe: '2026-11-20' };
    expect(blocDe(ecole({ motDirection: mot }), 'presentation')?.etat).toBe('masque');
    expect(
      blocDe(
        ecole({ motDirection: mot, etat: 'verifiee', verifieeLe: '2026-11-21' }),
        'presentation',
      )?.etat,
    ).toBe('publie');
    expect(blocDe(ecole(), 'presentation')?.etat).toBe('absent');
  });

  it('les frais : les lignes de l’école ; au supérieur, ceux des formations se disent sans être recopiés', () => {
    const ligne = {
      id: 'f',
      cycle: 'primaire' as const,
      minimum: 15_000,
      maximum: 15_000,
      periode: 'mois' as const,
      precisionPeriode: null,
      inscription: 10_000,
      anneeScolaire: '2026-2027',
      declaresLe: '2026-11-01',
      note: null,
      confirmeLe: '2026-11-01',
    };
    const frais = blocDe(ecole({ frais: [ligne] }), 'frais')!;
    expect(frais.etat).toBe('publie');
    expect(frais.lignes.map((l) => l.libelle)).toEqual(['Primaire', 'Inscription']);
    const superieur = blocDe(
      ecole({
        niveaux: ['superieur'],
        frais: [{ ...ligne, cycle: 'superieur', formationId: 'p' }],
      }),
      'frais',
    )!;
    expect(superieur).toMatchObject({ etat: 'publie', lignes: [] });
    expect(superieur.phrase).toMatch(/1 formation/);
    expect(blocDe(ecole(), 'frais')?.etat).toBe('absent');
  });

  it('une admission ou une date d’inscription passée ne paraît plus', () => {
    const admission = {
      anneeScolaire: '2025-2026',
      pieces: [],
      ouDeposer: null,
      surPlaceSeulement: false,
      declareeLe: '2025-05-01',
      etapes: [{ etape: 'rentree' as const, debut: '2025-10-01', fin: null }],
    };
    expect(blocDe(ecole({ niveaux: ['superieur'], admission }), 'admission')?.etat).toBe('masque');
    const passee = {
      id: 'd',
      anneeScolaire: '2025-2026',
      limite: '2025-09-01',
      declareeLe: '2025-05-01',
    };
    expect(blocDe(ecole({ inscriptions: [passee] }), 'contacts')?.etat).toBe('absent');
  });
});

describe('« Demander un changement à NTanova »', () => {
  it('ouvre Contact avec le motif et le numéro public, rien d’autre', () => {
    const lien = new URL(lienDemandeDeChangement('frais', '731406'), 'https://ntanova.com');
    expect(lien.pathname).toBe('/contact/fiche/731406/');
    expect([...lien.searchParams.keys()].sort()).toEqual(['depuis', 'motif', 'sujet']);
    expect(lien.searchParams.get('motif')).toBe('frais');
  });

  it('sans fiche, « Mettre à jour cette fiche » n’a pas de sens : le sujet seul ; un numéro douteux est tu', () => {
    expect(lienDemandeDeChangement('maj', null)).toBe('/contact/?sujet=ecole&depuis=direct');
    expect(lienDemandeDeChangement('photos', 'abc')).toBe(
      '/contact/?sujet=ecole&motif=photos&depuis=direct',
    );
  });
});
