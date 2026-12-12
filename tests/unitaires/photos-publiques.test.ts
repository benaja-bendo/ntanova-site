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
