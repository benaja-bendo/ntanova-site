import { createContext } from 'astro/middleware';
import { expect, it, vi } from 'vitest';
import sharp from 'sharp';
import { BUDGET_PHOTO_PUBLIQUE } from '../../src/modele/photos-publiques';
import { photoPourLeSite, preparerEnseignes } from '../../src/partage/photos';
it('allège une image, retire les métadonnées et borne les dimensions', async () => {
  const source = await sharp({
    create: { width: 1600, height: 1200, channels: 3, background: 'white' },
  })
    .jpeg()
    .withMetadata()
    .toBuffer();
  const photo = await photoPourLeSite(source);
  expect(photo.length).toBeLessThanOrEqual(BUDGET_PHOTO_PUBLIQUE);
  const m = await sharp(photo).metadata();
  expect(m.format).toBe('webp');
  expect(m.width).toBeLessThanOrEqual(720);
  expect(m.height).toBeLessThanOrEqual(480);
  expect(m.exif).toBeUndefined();
});
it('arrête la construction si le fichier ne se décode pas', async () => {
  await expect(photoPourLeSite(new Uint8Array([1, 2, 3]))).rejects.toThrow();
});

it('partage les formats entre les passes, jamais entre deux constructions', async () => {
  const source = await sharp({
    create: { width: 40, height: 20, channels: 3, background: 'blue' },
  })
    .jpeg()
    .withMetadata({ orientation: 6 })
    .toBuffer();
  const lire = vi.fn(async () => source);
  const obtenir = preparerEnseignes(lire);
  const premiere = obtenir('0');
  expect(obtenir('0')).toBe(premiere);
  for (let i = 1; i <= 33; i++) await obtenir(String(i));
  const formats = await obtenir('0');
  expect(lire).toHaveBeenCalledTimes(34);
  expect(formats.portrait).toBe(true);
  for (const image of [formats.fiche, formats.carree, formats.large]) {
    const m = await sharp(image).metadata();
    expect(m.format).toBe('webp');
    expect(m.exif).toBeUndefined();
  }
  lire.mockRejectedValueOnce(new Error('Retrait'));
  await expect(preparerEnseignes(lire)('0')).rejects.toThrow('Retrait');
});

it('les routes statiques partagent la lecture entre la fiche et les deux vignettes', async () => {
  const image = await sharp({ create: { width: 40, height: 20, channels: 3, background: 'blue' } })
    .jpeg()
    .toBuffer();
  const lire = vi.fn(async () => image);
  vi.stubEnv('DEV', false);
  // Lot 3a (ticket 314) : le module des images expose aussi les versions et les médias ; chaque rendu relit la version.
  vi.doMock('../../src/infra/index', () => ({
    obtenirPhotoPublique: lire,
    obtenirVersionPhotoPublique: vi.fn(async () => 'v1'),
    obtenirMedia: vi.fn(),
    obtenirVersionMedia: vi.fn(),
    obtenirVersionsMedia: vi.fn(),
    obtenirVersionsPhotosPubliques: vi.fn(
      async (ids: readonly string[]) => new Map(ids.map((id) => [id, 'v1'])),
    ),
  }));
  try {
    const fiche = await import('../../src/pages/photos/[id].webp');
    const vignette = await import('../../src/pages/photos/vignettes/[fichier].webp');
    const id = 'photo';
    const contexte = createContext({
      request: new Request('https://exemple.invalid/photos/photo.webp'),
      defaultLocale: 'fr',
      params: { id },
    });
    const resultat = await fiche.GET(contexte);
    expect(resultat.headers.get('Content-Type')).toBe('image/webp');
    for (const forme of ['large', 'carree']) {
      Object.assign(contexte.props, { id, forme });
      const r = await vignette.GET(contexte);
      expect(r.headers.get('Content-Type')).toBe('image/webp');
    }
    expect(lire).toHaveBeenCalledExactlyOnceWith(id);
  } finally {
    vi.doUnmock('../../src/infra/index');
    vi.unstubAllEnvs();
  }
});
