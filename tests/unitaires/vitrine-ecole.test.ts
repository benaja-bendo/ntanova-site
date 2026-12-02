// Lot 2 SaaS (ticket 258) : les règles que l'écran « Ma page » applique avant d'appeler la base (qui décide). Les droits,
// l'envoi rejoué et la version de départ : `supabase/tests/lot_2_propositions*.test.sql` et la vraie API.
import { describe, expect, it } from 'vitest';
import {
  basculerHoraire,
  erreurHoraires,
  etapesDuSuivi,
  horairesDansLOrdre,
  memeEnvoi,
  peutRetirer,
  phraseDuRefus,
  refusPropositionSelonCode,
  type PageHoraires,
} from '../../src/modele/vitrine-ecole';

const PAGE: PageHoraires = {
  siteId: 's',
  etablissement: 'É',
  site: 'Centre',
  numeroPublic: null,
  publie: true,
  horaires: ['matin'],
  source: 'ecole',
  ditLe: '2026-11-20',
  base: {},
  entreesOuvertes: true,
};

describe('la correction des horaires', () => {
  it('garde l’ordre de la journée et tait une valeur inconnue', () => {
    expect(horairesDansLOrdre(['soir', 'matin', 'nuit'])).toEqual(['matin', 'soir']);
    expect(basculerHoraire(['soir'], 'matin')).toEqual(['matin', 'soir']);
    expect(basculerHoraire(['matin', 'soir'], 'matin')).toEqual(['soir']);
  });

  it('ne laisse partir ni une liste vide ni des horaires identiques à ceux du catalogue', () => {
    expect(erreurHoraires(PAGE, [])).toBe('Choisissez au moins un horaire.');
    expect(erreurHoraires(PAGE, ['matin'])).toMatch(/Rien ne change/);
    expect(erreurHoraires(PAGE, ['matin', 'apres_midi'])).toBeNull();
  });

  it('rejoue le même identifiant pour le même contenu seulement', () => {
    const a = { siteId: 's', horaires: ['matin', 'soir'] as const };
    expect(
      memeEnvoi({ ...a, horaires: [...a.horaires] }, { siteId: 's', horaires: ['soir', 'matin'] }),
    ).toBe(true);
    expect(
      memeEnvoi({ ...a, horaires: [...a.horaires] }, { siteId: 's', horaires: ['matin'] }),
    ).toBe(false);
    expect(
      memeEnvoi({ ...a, horaires: [...a.horaires] }, { siteId: 't', horaires: ['matin', 'soir'] }),
    ).toBe(false);
  });
});

describe('le suivi', () => {
  it('distingue l’attente de relecture, l’acceptation en attente de mise en ligne et la page à jour', () => {
    const etats = (statut: Parameters<typeof etapesDuSuivi>[0]['statut']) =>
      etapesDuSuivi({ statut }).map((e) => e.etat);
    expect(etats('envoyee')).toEqual(['fait', 'encours', 'avenir']);
    expect(etats('acceptee')).toEqual(['fait', 'fait', 'encours']);
    expect(etats('en_ligne')).toEqual(['fait', 'fait', 'fait']);
    expect(etats('refusee')).toEqual(['fait', 'fait', 'avenir']);
    expect(etapesDuSuivi({ statut: 'precision_demandee' })[1]!.titre).toBe(
      'NTanova attend votre réponse',
    );
  });

  it('seul l’auteur retire, et seulement avant la décision de NTanova', () => {
    expect(peutRetirer({ statut: 'envoyee', mienne: true })).toBe(true);
    expect(peutRetirer({ statut: 'precision_demandee', mienne: true })).toBe(true);
    expect(peutRetirer({ statut: 'envoyee', mienne: false })).toBe(false);
    expect(peutRetirer({ statut: 'acceptee', mienne: true })).toBe(false);
  });

  it('lit la phrase du refus, jamais la question d’avant ni un motif interne', () => {
    const m = (genre: 'precision' | 'reponse' | 'refus', texte: string) => ({
      id: texte,
      le: '2026-12-02T10:00:00Z',
      auteur: genre === 'reponse' ? ('ecole' as const) : ('ntanova' as const),
      genre,
      texte,
    });
    const echange = [m('precision', 'Question ?'), m('reponse', 'Réponse.'), m('refus', 'Non.')];
    expect(phraseDuRefus({ statut: 'refusee', message: 'Non.', dialogue: echange })).toBe('Non.');
    // Un refus d'avant le dialogue : la phrase servie seule.
    expect(phraseDuRefus({ statut: 'refusee', message: 'Hors agrément.', dialogue: [] })).toBe(
      'Hors agrément.',
    );
    // La question seule n'est pas un refus ; une autre décision ne montre rien.
    expect(
      phraseDuRefus({ statut: 'refusee', message: null, dialogue: [m('precision', 'Q ?')] }),
    ).toBeNull();
    expect(phraseDuRefus({ statut: 'remplacee', message: 'interne', dialogue: [] })).toBeNull();
  });

  it('traduit chaque refus de la base, et ne prend pas une panne pour un refus', () => {
    expect(
      ['42501', 'PT409', '23505', 'PT423', '22023', 'PT404'].map(refusPropositionSelonCode),
    ).toEqual(['sans_mandat', 'a_relire', 'deja_en_attente', 'suspendu', 'saisie', 'introuvable']);
    expect(refusPropositionSelonCode('PGRST301')).toBeNull();
    expect(refusPropositionSelonCode(undefined)).toBeNull();
  });
});
