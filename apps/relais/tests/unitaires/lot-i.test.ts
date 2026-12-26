import { describe, expect, it } from 'vitest';
import { lireTitulaire } from '@/domain/numero-de-paie';
import { basculerCeQuOnVoit, nouvelleFiche, type PhotoLocale } from '@/domain/fiche';
import { REPERES_RAPIDES } from '@/domain/repere';

describe('Lot I : « Au nom de »', () => {
  it('resserre les espaces et refuse un nom vide ou trop court', () => {
    expect(lireTitulaire('  [Titulaire   Exemple] ')).toEqual({
      ok: true,
      titulaire: '[Titulaire Exemple]',
    });
    expect(lireTitulaire('').ok).toBe(false);
    expect(lireTitulaire('X').ok).toBe(false);
    expect(lireTitulaire('a'.repeat(81)).ok).toBe(false);
  });
});

describe('Lot I : « On y voit »', () => {
  const photo = (role: PhotoLocale['role'], onYVoit?: PhotoLocale['onYVoit']): PhotoLocale => ({
    id: role,
    role,
    contenu: null,
    mime: 'image/webp',
    octets: 1,
    largeur: 1,
    hauteur: 1,
    prisLe: '2026-11-13T10:00:00Z',
    envoyee: false,
    ...(onYVoit ? { onYVoit } : {}),
  });
  it('coche et décoche sur la photo de l’enseigne seulement, dans l’ordre des puces', () => {
    const f = {
      ...nouvelleFiche('f', '2026-11-13T10:00:00Z', null),
      photos: [photo('signboard', ['signboard']), photo('courtyard')],
    };
    const g = basculerCeQuOnVoit(basculerCeQuOnVoit(f, 'building'), 'entrance');
    expect(g.photos[0]!.onYVoit).toEqual(['signboard', 'entrance', 'building']);
    expect(g.photos[1]!.onYVoit).toBeUndefined();
    expect(basculerCeQuOnVoit(g, 'signboard').photos[0]!.onYVoit).toEqual(['entrance', 'building']);
  });
});

describe('Lot I : les six repères de la planche', () => {
  it('dans l’ordre : Marché, Église, Pharmacie, Station, Carrefour, École', () => {
    expect(REPERES_RAPIDES.map((r) => r.libelle)).toEqual([
      'Marché',
      'Église',
      'Pharmacie',
      'Station',
      'Carrefour',
      'École',
    ]);
  });
});
