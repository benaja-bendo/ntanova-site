import { describe, expect, it } from 'vitest';
import {
  enTeteContexteContact,
  estMotifContact,
  INFO_MOTIF,
  lienMailtoContact,
  lireCodeLiaison,
  messageCanalContact,
  MOTIFS_CONTACT,
  objetMailContact,
} from '../../src/modele/contact-contexte';
import type { FicheConcernee } from '../../src/modele/envoi-public';

const FICHE: FicheConcernee = {
  numero: '482913',
  id: '20000000-0000-4000-8000-000000000001',
  nom: '[Complexe Scolaire Exemple]',
  lieu: 'Tié-Tié, Pointe-Noire',
  lien: '/ecoles/complexe-scolaire-exemple-482913/',
};

describe('contexte Contact', () => {
  it('chaque motif est dans la liste fermée et possède titre, aide et sujet', () => {
    for (const m of MOTIFS_CONTACT) {
      expect(estMotifContact(m)).toBe(true);
      expect(INFO_MOTIF[m].titre.length).toBeGreaterThan(3);
      expect(INFO_MOTIF[m].aide.length).toBeGreaterThan(10);
      expect(
        messageCanalContact({ fiche: null, motif: m, code: null }, 'https://ntanova.com'),
      ).toContain('Bonjour NTanova');
    }
    expect(estMotifContact('inconnu')).toBe(false);
    expect(estMotifContact('')).toBe(false);
    expect(estMotifContact(null)).toBe(false);
  });

  it('le code de liaison n’accepte que quatre chiffres', () => {
    expect(lireCodeLiaison('4821')).toBe('4821');
    expect(lireCodeLiaison('0000')).toBe('0000');
    for (const mauvais of ['', '123', '12345', '482a', 'a@b.cg', '48 21', null, undefined, 4821]) {
      expect(lireCodeLiaison(mauvais)).toBeNull();
    }
  });

  it('construit l’en-tête et les messages de canal avec le seul contexte public', () => {
    const ctxFiche = { fiche: FICHE, motif: 'completer' as const, code: null };
    expect(enTeteContexteContact(ctxFiche)).toBe(
      'Fiche : [Complexe Scolaire Exemple] (n° 482913) · Compléter cette fiche',
    );
    const waFiche = messageCanalContact(ctxFiche, 'https://ntanova.com');
    expect(waFiche).toContain('[Complexe Scolaire Exemple] (Tié-Tié, Pointe-Noire)');
    expect(waFiche).toContain('n° 482913');
    expect(waFiche).toContain('https://ntanova.com/ecoles/complexe-scolaire-exemple-482913/');

    const waSansLieu = messageCanalContact(
      { fiche: { ...FICHE, lieu: '' }, motif: 'maj', code: null },
      'https://ntanova.com',
    );
    expect(waSansLieu).not.toContain('()');
    expect(waSansLieu).toContain('mettre à jour sa fiche (n° 482913)');

    const waProspectus = messageCanalContact(
      { fiche: FICHE, motif: 'prospectus', code: null },
      'https://ntanova.com',
    );
    expect(waProspectus).toContain('prospectus');
    expect(waProspectus).toContain('482913');

    const ctxCode = { fiche: null, motif: 'liaison' as const, code: '4821' };
    expect(enTeteContexteContact(ctxCode)).toBe('Code de fiche de liaison : 4821');
    expect(messageCanalContact(ctxCode, 'https://ntanova.com')).toContain('4821');
    expect(objetMailContact(ctxCode)).toBe('NTanova · Code de fiche de liaison : 4821');

    const mailto = lienMailtoContact('bonjour@ntanova.com', ctxFiche, 'https://ntanova.com');
    expect(mailto).toMatch(/^mailto:bonjour@ntanova\.com\?subject=/);
    expect(decodeURIComponent(mailto)).toContain('482913');
    expect(
      lienMailtoContact('bonjour@ntanova.com', { fiche: null, motif: null, code: null }, ''),
    ).toBe('mailto:bonjour@ntanova.com');
  });
});
