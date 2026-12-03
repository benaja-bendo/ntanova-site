import { afterEach, describe, expect, it } from 'vitest';
import {
  CLE_ETAT_ONGLET,
  CLE_INVITATION_ONGLET,
  ecrireEtatOnglet,
  ecrireInvitationOnglet,
  effacerEtatOnglet,
  effacerInvitationOnglet,
  rubriqueLue,
  lireEtatOnglet,
  lireInvitationOnglet,
} from '../../src/app/ecole/session-onglet';

// Stockage de session minimal pour tester la persistance par onglet en environnement Node.
const memoire = new Map<string, string>();
const fauxSessionStorage = {
  getItem: (k: string) => memoire.get(k) ?? null,
  setItem: (k: string, v: string) => void memoire.set(k, v),
  removeItem: (k: string) => void memoire.delete(k),
  clear: () => memoire.clear(),
  key: () => null,
  length: 0,
} as Storage;

Object.defineProperty(globalThis, 'sessionStorage', {
  value: fauxSessionStorage,
  configurable: true,
});

const JETON = '0123456789abcdef'.repeat(4);

afterEach(() => memoire.clear());

describe('état de navigation propre à l’onglet', () => {
  it('conserve le site et la rubrique pour le même compte, et les ignore pour un autre compte', () => {
    ecrireEtatOnglet('compte-a', { siteId: 'site-2', rubrique: 'suivi' });
    expect(lireEtatOnglet('compte-a')).toEqual({ siteId: 'site-2', rubrique: 'suivi' });
    expect(lireEtatOnglet('compte-b')).toEqual({ siteId: null, rubrique: 'accueil' });
    effacerEtatOnglet();
    expect(memoire.has(CLE_ETAT_ONGLET)).toBe(false);
    expect(lireEtatOnglet('compte-a')).toEqual({ siteId: null, rubrique: 'accueil' });
  });

  it('ignore un état corrompu ou une rubrique inconnue', () => {
    memoire.set(CLE_ETAT_ONGLET, '{invalide');
    expect(lireEtatOnglet('compte-a')).toEqual({ siteId: null, rubrique: 'accueil' });
    memoire.set(
      CLE_ETAT_ONGLET,
      JSON.stringify({ compteId: 'compte-a', siteId: 's-1', rubrique: 'autre' }),
    );
    expect(lireEtatOnglet('compte-a')).toEqual({ siteId: 's-1', rubrique: 'accueil' });
  });

  it('lot E : un onglet ouvert avant la mise à jour garde sa place (« tout » → Accueil, « horaires » → Ma page)', () => {
    for (const [ancienne, nouvelle] of [
      ['tout', 'accueil'],
      ['horaires', 'page'],
    ] as const) {
      memoire.set(
        CLE_ETAT_ONGLET,
        JSON.stringify({ compteId: 'compte-a', siteId: 's-1', rubrique: ancienne }),
      );
      expect(lireEtatOnglet('compte-a')).toEqual({ siteId: 's-1', rubrique: nouvelle });
    }
    expect(rubriqueLue('suivi')).toBe('suivi');
    expect(rubriqueLue('acces')).toBe('acces');
    expect(rubriqueLue('#page')).toBeNull();
    expect(rubriqueLue(42)).toBeNull();
  });
});

describe('invitation en attente dans l’onglet', () => {
  it('garde un jeton à 64 caractères hexadécimaux, rejette le reste et s’efface proprement', () => {
    ecrireInvitationOnglet('trop-court');
    expect(lireInvitationOnglet()).toBeNull();
    ecrireInvitationOnglet(JETON);
    expect(lireInvitationOnglet()).toBe(JETON);
    expect(memoire.get(CLE_INVITATION_ONGLET)).toBe(JETON);
    effacerInvitationOnglet();
    expect(lireInvitationOnglet()).toBeNull();
  });
});
