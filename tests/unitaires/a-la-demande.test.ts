import sharp from 'sharp';
import { describe, expect, it } from 'vitest';
import { demandeDe } from '../../src/a-la-demande/routage';
import { avecLesStylesDe } from '../../src/a-la-demande/styles';
import { dimensionsWebp } from '../../src/a-la-demande/webp';

describe('rendu à la demande (ticket 311) : les adresses', () => {
  it('ne prend que les fiches, leurs photos et leurs liens courts', () => {
    expect(demandeDe('/ecoles/complexe-exemple-482913/')).toEqual({
      genre: 'fiche',
      slug: 'complexe-exemple',
      numero: '482913',
      exacte: true,
    });
    expect(demandeDe('/ecoles/cs-2000-482913')).toMatchObject({
      genre: 'fiche',
      slug: 'cs-2000',
      exacte: false,
    });
    expect(demandeDe('/ecoles/cs-482913/index.html')).toMatchObject({
      genre: 'fiche',
      exacte: false,
    });
    expect(demandeDe('/ecoles/482913/')).toEqual({ genre: 'lienCourt', numero: '482913' });
    expect(demandeDe('/ecoles/cs-482913/photos/')).toEqual({
      genre: 'photos',
      slug: 'cs',
      numero: '482913',
    });
  });

  it('laisse la liste, les lieux et le reste aux fichiers construits', () => {
    for (const chemin of [
      '/ecoles/',
      '/ecoles/pointe-noire/',
      '/ecoles/pointe-noire/tie-tie/',
      '/ecoles/ecole-12345/',
      '/ecoles/ecole-1234567/',
      '/ecoles/Ecole-482913/',
      '/contact/',
      '/ecoles/482913/photos/',
    ])
      expect(demandeDe(chemin), chemin).toEqual({ genre: 'passe' });
  });
});

describe('rendu à la demande (ticket 311) : la photo en hauteur sans Sharp', () => {
  const image = (width: number, height: number) =>
    sharp({ create: { width, height, channels: 3, background: '#884422' } });

  it('lit les dimensions des trois formes du WebP', async () => {
    const avecPerte = await image(480, 320).webp({ quality: 50 }).toBuffer();
    const sansPerte = await image(300, 700).webp({ lossless: true }).toBuffer();
    const etendu = await image(641, 359).ensureAlpha(0.5).webp().toBuffer();
    expect(dimensionsWebp(avecPerte)).toEqual({ largeur: 480, hauteur: 320 });
    expect(dimensionsWebp(sansPerte)).toEqual({ largeur: 300, hauteur: 700 });
    expect(dimensionsWebp(etendu)).toEqual({ largeur: 641, hauteur: 359 });
    expect(dimensionsWebp(new Uint8Array([1, 2, 3]))).toBeNull();
  });
});

describe('rendu à la demande (ticket 311) : les styles d’une fiche construite', () => {
  const reference =
    '<head><meta charset="utf-8"><style>.a{}</style><link rel="stylesheet" href="/_astro/base.css"><style>.b{}</style>';
  const calculee =
    '<html><head><meta charset="utf-8"><link rel="stylesheet" href="/_astro/fiche.css"></head><body><style>.c{}</style></body></html>';

  it('remplace les siens par ceux de la fiche construite, dans le même ordre, sans toucher au corps', () => {
    expect(avecLesStylesDe(calculee, reference)).toBe(
      '<html><head><meta charset="utf-8"><style>.a{}</style><link rel="stylesheet" href="/_astro/base.css"><style>.b{}</style></head><body><style>.c{}</style></body></html>',
    );
  });

  it('ne change rien sans fiche construite de référence', () => {
    expect(avecLesStylesDe(calculee, undefined)).toBe(calculee);
    expect(avecLesStylesDe(calculee, '<head></head>')).toBe(calculee);
  });
});
