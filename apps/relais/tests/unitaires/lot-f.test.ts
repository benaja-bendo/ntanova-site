// Lot F du ticket 165 : « Ma paie » en facture, « Une de mes fiches », le détail des formations et la preuve d'un agrément.
import { describe, expect, it } from 'vitest';
import {
  ceQuiManqueEncore,
  ceQuiVientDuReleve,
  etapesDeLaFiche,
  raisonDeNTanova,
} from '@/domain/ma-fiche';
import { factureDeLaPaie, paieDeLaFiche } from '@/domain/paie';
import type { ReleveRecu } from '@/domain/types';

const nbsp = (t: string) => t.replace(/\u00a0/g, ' ');

describe('« Ma paie » en facture', () => {
  it('écrit « N × tarif = sous-total », fiches puis missions puis essai', () => {
    const lignes = factureDeLaPaie({
      fiches: 2,
      contacts: 0,
      essais: 1,
      missions: 1,
      lignes: [
        { genre: 'essai', tarifXaf: 1500, nombre: 1, fiches: [] },
        { genre: 'mission', tarifXaf: 2000, nombre: 1, fiches: ['r3'] },
        { genre: 'fiche', tarifXaf: 500, nombre: 2, fiches: ['r1', 'r2'] },
      ],
    });
    expect(lignes.map((l) => [l.libelle, l.calcul && nbsp(l.calcul), l.sousTotal])).toEqual([
      ['2 fiches acceptées', '2 × 500 FCFA', 1000],
      ['1 mission faite', '1 × 2 000 FCFA', 2000],
      ['L’essai validé', null, 1500],
    ]);
  });

  it('deux missions à des montants différents font deux lignes', () => {
    const lignes = factureDeLaPaie({
      fiches: 0,
      contacts: 0,
      essais: 0,
      missions: 2,
      lignes: [
        { genre: 'mission', tarifXaf: 1000, nombre: 1, fiches: ['a'] },
        { genre: 'mission', tarifXaf: 2500, nombre: 1, fiches: ['b'] },
      ],
    });
    expect(lignes.map((l) => l.sousTotal)).toEqual([2500, 1000]);
  });

  it('une paie gardée avant la mise à jour (sans tarifs) se lit en quantités, comme avant', () => {
    expect(factureDeLaPaie({ fiches: 3, contacts: 1, essais: 0 })).toEqual([
      { libelle: '3 fiches acceptées', calcul: null, sousTotal: null },
      { libelle: '1 contact de direction confirmé', calcul: null, sousTotal: null },
    ]);
  });

  it('dit ce que rapporte une fiche : acquise, à payer ou payée', () => {
    const paie = {
      acquis: {
        vendredi: '2026-11-20',
        etat: 'acquis' as const,
        payeLe: null,
        lignes: [{ genre: 'fiche' as const, tarifXaf: 500, nombre: 1, fiches: ['r1'] }],
      },
      historique: [
        {
          vendredi: '2026-11-13',
          etat: 'paye' as const,
          payeLe: '2026-11-13T18:00:00Z',
          lignes: [
            { genre: 'fiche' as const, tarifXaf: 500, nombre: 1, fiches: ['r0'] },
            { genre: 'contact' as const, tarifXaf: 300, nombre: 1, fiches: ['r0'] },
          ],
        },
      ],
    };
    expect(paieDeLaFiche(paie, 'r1')).toMatchObject({ montantXaf: 500, etat: 'acquis' });
    expect(paieDeLaFiche(paie, 'r0')).toMatchObject({ montantXaf: 800, etat: 'paye' });
    expect(paieDeLaFiche(paie, 'inconnue')).toBeNull();
  });
});

const recu = (champs: Partial<ReleveRecu> = {}): ReleveRecu => ({
  id: 'r1',
  type: 'releve',
  nomEnseigne: '[École exemple]',
  prisLe: '2026-11-10T09:00:00Z',
  statut: 'a_valider',
  motif: null,
  messageAuRelais: null,
  direction: 'vue',
  ficheLiaisonRemise: false,
  repasser: null,
  contactConfirmeLe: null,
  contactFonction: null,
  campusId: null,
  niveaux: ['primaire'],
  typeEcole: 'privee',
  programme: null,
  programmesVus: null,
  programmesEnPhoto: false,
  formationsVues: [],
  repere: 'Face au marché',
  numeroEnseigne: null,
  position: { latitude: -4.79, longitude: 11.92 },
  precisionM: 12,
  photos: ['signboard'],
  aContact: true,
  ...champs,
});

describe('« Une de mes fiches »', () => {
  it('suit les trois étapes : envoyée, acceptée, en ligne', () => {
    const etats = (r: ReleveRecu) => etapesDeLaFiche(r).map((e) => `${e.libelle}:${e.etat}`);
    expect(etats(recu())).toEqual(['Envoyée:faite', 'Acceptée:en_cours', 'Page en ligne:a_venir']);
    expect(etats(recu({ statut: 'accepte' }))).toEqual([
      'Envoyée:faite',
      'Acceptée:faite',
      'Page en ligne:en_cours',
    ]);
    expect(etats(recu({ statut: 'accepte', pageEnLigne: 158427 }))).toEqual([
      'Envoyée:faite',
      'Acceptée:faite',
      'Page en ligne:faite',
    ]);
    expect(etats(recu({ statut: 'refuse' }))[1]).toBe('Refusée:arretee');
  });

  it('donne le message de NTanova dès sa décision, jamais avant', () => {
    expect(raisonDeNTanova(recu({ statut: 'refuse', motif: 'photo_floue' }))).toBeTruthy();
    expect(
      raisonDeNTanova(recu({ statut: 'a_corriger', messageAuRelais: 'Reprenez le nom.' })),
    ).toBe('Reprenez le nom.');
    expect(
      raisonDeNTanova(
        recu({ statut: 'accepte', messageAuRelais: 'Merci. NTanova connaît déjà cette école.' }),
      ),
    ).toBe('Merci. NTanova connaît déjà cette école.');
    // Un motif n'explique qu'un refus ou une correction ; tant que rien n'est décidé, le dernier mot est au relais.
    expect(raisonDeNTanova(recu({ statut: 'accepte', motif: 'photo_floue' }))).toBeNull();
    expect(raisonDeNTanova(recu({ messageAuRelais: 'Ma réponse' }))).toBeNull();
  });

  it('dit ce qui vient du relevé, sans le contact lui-même', () => {
    const lignes = ceQuiVientDuReleve(recu());
    expect(lignes.map((l) => l.libelle)).toEqual([
      'Photo',
      'Nom',
      'Type',
      'Niveaux',
      'Comment la trouver',
      'Position',
      'La rencontre',
    ]);
    expect(lignes.find((l) => l.libelle === 'La rencontre')?.valeur).toBe(
      'Oui · contact envoyé à NTanova',
    );
  });

  it('ne coche la photo d’un relevé accepté que si la page la montre', () => {
    const photo = (r: Partial<ReleveRecu>) =>
      ceQuiVientDuReleve(recu({ photos: ['signboard', 'building'], ...r })).find((l) =>
        l.libelle.startsWith('Photo'),
      )?.valeur;
    expect(photo({ statut: 'a_valider', photosSurLaPage: [] })).toContain(',');
    expect(photo({ statut: 'accepte', photosSurLaPage: [] })).toBeUndefined();
    expect(photo({ statut: 'accepte', photosSurLaPage: ['signboard'] })).not.toContain(',');
  });

  it('dit ce qui manque encore à la page, jamais le contact d’une direction qui a refusé', () => {
    expect(ceQuiManqueEncore(recu())).toEqual(['Des photos des lieux, vides (bonus)']);
    expect(
      ceQuiManqueEncore(
        recu({
          photos: [],
          position: null,
          repere: null,
          niveaux: ['superieur'],
          aContact: false,
          direction: 'refus',
        }),
      ),
    ).toEqual([
      'La photo de l’enseigne',
      'La position devant l’entrée',
      'Comment la trouver (un repère)',
      'Les formations affichées',
      'Des photos des lieux, vides (bonus)',
    ]);
    expect(ceQuiManqueEncore(recu({ precisionM: 80, aContact: false }))).toContain(
      'Une position plus précise',
    );
  });
});
