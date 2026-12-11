import { describe, expect, it } from 'vitest';
import {
  compteDesFormations,
  diplomesEnMots,
  filtresDesFormations,
  invitationDirection,
  libelleProgramme,
  libellesDesHoraires,
  lignePosition,
  messageFiliere,
  nombresInsecables,
  nomDUneFormation,
  preuvesDeLaFiche,
  rythmesEnMots,
  titreDesFormations,
  titreOuTrouver,
} from '../../src/modele/presentation-fiche';
import { dateCourte } from '../../src/modele/pointe-noire';
it('distingue une langue seule d’un programme, sans inventer d’homologation', () => {
  expect(libelleProgramme(' Français ')).toBe('Langue d’enseignement');
  expect(libelleProgramme('ANGLAIS')).toBe('Langue d’enseignement');
  for (const texte of [
    null,
    '',
    'Programme français',
    'Programme congolais',
    'français-congolais, bilingue',
  ]) {
    expect(libelleProgramme(texte)).toBe('Programme et langues');
  }
});
it('dit les horaires dans l’ordre de la journée ; un seul moment se dit « seulement » (maternelle, 29/11)', () => {
  expect(libellesDesHoraires(['matin'])).toEqual(['Le matin seulement']);
  expect(libellesDesHoraires(['apres_midi'])).toEqual(['L’après-midi seulement']);
  expect(libellesDesHoraires(['journee'])).toEqual(['Toute la journée']);
  // La base rend l'ordre alphabétique.
  expect(libellesDesHoraires(['apres_midi', 'matin'])).toEqual(['Le matin', 'L’après-midi']);
  expect(libellesDesHoraires(['journee', 'soir'])).toEqual(['Toute la journée', 'Le soir']);
  expect(libellesDesHoraires(['soir'])).toEqual(['Le soir']);
  // Une valeur inconnue ou rien : rien d'inventé.
  expect(libellesDesHoraires(['demain', 'matin'])).toEqual(['Le matin seulement']);
  expect(libellesDesHoraires(null)).toEqual([]);
});
it('date les preuves au Congo dans un format court', () => {
  expect(dateCourte('2026-11-02T23:30:00Z')).toBe('3 nov. 2026');
});

const FICHE = {
  etat: 'relevee' as const,
  verifieeLe: null,
  origine: 'relais',
  declareeLe: null,
  releveeLe: '2026-11-02T09:00:00Z',
  situeeLe: null,
};
const textes = (e: Parameters<typeof preuvesDeLaFiche>[0]) =>
  preuvesDeLaFiche(e).map((p) => p.texte);

describe('les preuves d’une fiche (canevas du 08/11/2026)', () => {
  it('une école vue sur place, pas encore confirmée : les deux pastilles, séparées', () => {
    expect(textes(FICHE)).toEqual([
      'Vue sur place · 2 nov. 2026',
      'Pas encore confirmée par la direction',
    ]);
  });
  it('une école confirmée garde ses deux preuves et ne dit plus « pas encore »', () => {
    expect(textes({ ...FICHE, etat: 'verifiee', verifieeLe: '2026-11-05T09:00:00Z' })).toEqual([
      'Confirmée par la direction · 5 nov. 2026',
      'Vue sur place · 2 nov. 2026',
    ]);
  });
  it('« Ajoutée par NTanova » ne s’empile jamais avec « Pas encore confirmée »', () => {
    expect(
      textes({ ...FICHE, releveeLe: null, origine: 'import', situeeLe: '2026-11-03T09:00:00Z' }),
    ).toEqual(['Ajoutée par NTanova · pas encore vue sur place']);
  });
  it('une école qui s’est déclarée elle-même attend encore sa confirmation', () => {
    expect(
      textes({ ...FICHE, releveeLe: null, origine: 'school', declareeLe: '2026-11-01' }),
    ).toEqual(['Déclarée par l’école · 1 nov. 2026', 'Pas encore confirmée par la direction']);
  });
});

describe('les mots qui suivent le nom', () => {
  it('accorde le titre et l’invitation, crochets et majuscules compris', () => {
    expect(titreOuTrouver('École Les Petits Baobabs')).toBe('Où la trouver');
    expect(titreOuTrouver('Institut Horizon Sup')).toBe('Où le trouver');
    expect(titreOuTrouver('[Institut supérieur Exemple]')).toBe('Où le trouver');
    expect(titreOuTrouver('Lycée de la Paix')).toBe('Où le trouver');
    expect(invitationDirection('Crèche Petits Pas')).toBe('Vous dirigez cette école ?');
    expect(invitationDirection('Centre de formation')).toBe('Vous dirigez cet établissement ?');
    // « Cours » est un mot entier : « Coursiers » n'est pas un cours.
    expect(titreOuTrouver('Coursiers du savoir')).toBe('Où la trouver');
  });
});

describe('les formations', () => {
  const f = (diplome: 'bts' | 'licence' | null, ...rythmes: ('jour' | 'soir')[]) => ({
    diplome,
    rythmes,
  });

  it('nomme le bloc d’après ce qu’il contient', () => {
    expect(titreDesFormations(['superieur'], true)).toBe('Filières et frais');
    expect(titreDesFormations(['lycee'], false)).toBe('Séries');
    expect(titreDesFormations(['lycee', 'superieur'], false)).toBe('Filières');
    expect(titreDesFormations(['college'], true)).toBe('Formations et frais');
    expect(compteDesFormations(4, ['superieur'])).toBe('4 filières');
    expect(nomDUneFormation(['lycee'])).toBe('Série');
    expect(nomDUneFormation(['superieur'])).toBe('Filière');
    expect(compteDesFormations(1, ['lycee'])).toBe('1 série');
  });

  it('écrit les rythmes et les diplômes sans répétition', () => {
    expect(rythmesEnMots([f('bts', 'soir'), f('licence', 'jour')])).toBe(
      'Cours du jour et du soir',
    );
    expect(rythmesEnMots([f('bts', 'soir')])).toBe('Cours du soir');
    expect(rythmesEnMots([f('bts')])).toBeNull();
    expect(diplomesEnMots([f('licence'), f('bts'), f('bts')])).toBe('BTS, Licence');
    expect(diplomesEnMots([f(null)])).toBeNull();
  });

  it('ne propose un filtre que s’il retire quelque chose', () => {
    const quatre = [
      f('bts', 'jour'),
      f('bts', 'jour'),
      f('licence', 'jour'),
      f('licence', 'jour', 'soir'),
    ];
    const filtres = filtresDesFormations(quatre);
    expect(filtres.map((x) => x.libelle)).toEqual(['BTS', 'Licence', 'Cours du soir']);
    expect([...filtres[2]!.membres]).toEqual([3]);
    // Sous quatre formations, on lit la liste : pas de filtre.
    expect(filtresDesFormations(quatre.slice(0, 3))).toEqual([]);
  });

  it('prépare le message d’une filière', () => {
    expect(messageFiliere('Informatique de gestion')).toBe(
      'Bonjour, je vous contacte depuis NTanova au sujet de la filière Informatique de gestion : ',
    );
  });
});

// Cas extrêmes de la fiche (18/11/2026) : une note de frais tapée par l'école coupait « 50 000 » en fin de ligne.
it('ne coupe jamais un montant tapé avec des espaces', () => {
  expect(nombresInsecables('Frais annexes : 75 000 (kit) et 50 000.')).toBe(
    'Frais annexes : 75\u202f000 (kit) et 50\u202f000.',
  );
  expect(nombresInsecables('1 250 000 FCFA')).toBe('1\u202f250\u202f000\u00a0FCFA');
  expect(nombresInsecables('2 photos d’identité, 10 % de réduction')).toBe(
    '2 photos d’identité, 10\u00a0% de réduction',
  );
  expect(nombresInsecables('en 2026 2027')).toBe('en 2026 2027');
});

// Piste B (11/12/2026) : la position dit sa source et sa date, et rien quand la source n'a jamais été dite.
describe('lignePosition', () => {
  const situee = { latitude: -4.26, longitude: 15.26 };
  it('dit la source et le jour, comme la fiche l’a reçu', () => {
    expect(
      lignePosition({
        ...situee,
        sourcePosition: 'carte_en_ligne',
        situeeLe: '2026-12-11T09:00:00Z',
        releveeLe: null,
      }),
    ).toBe('Position prise sur une carte en ligne le 11 décembre 2026.');
    expect(
      lignePosition({
        ...situee,
        sourcePosition: 'ecole',
        situeeLe: '2026-11-06T09:00:00Z',
        releveeLe: null,
      }),
    ).toBe('Position donnée par l’école le 6 novembre 2026.');
  });

  it('prend le jour du relevé pour un relais, et se tait sans jour plutôt que d’en inventer un', () => {
    expect(
      lignePosition({
        ...situee,
        sourcePosition: 'relais',
        situeeLe: '2026-12-01T09:00:00Z',
        releveeLe: '2026-11-02T10:00:00Z',
      }),
    ).toBe('Position relevée sur place le 2 novembre 2026.');
    expect(
      lignePosition({ ...situee, sourcePosition: 'relais', situeeLe: null, releveeLe: null }),
    ).toBe('Position relevée sur place.');
  });

  it('n’écrit rien sans source dite, ni sans position', () => {
    expect(
      lignePosition({
        ...situee,
        sourcePosition: null,
        situeeLe: '2026-11-06T09:00:00Z',
        releveeLe: null,
      }),
    ).toBeNull();
    expect(lignePosition({ ...situee, situeeLe: null, releveeLe: null })).toBeNull();
    expect(
      lignePosition({
        latitude: null,
        longitude: null,
        sourcePosition: 'ecole',
        situeeLe: '2026-11-06T09:00:00Z',
        releveeLe: null,
      }),
    ).toBeNull();
  });
});
