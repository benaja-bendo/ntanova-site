import { createContext } from 'astro/middleware';
import { expect, it, vi } from 'vitest';
import sharp from 'sharp';
import { BUDGET_PHOTO_PUBLIQUE } from '../../src/modele/photos-publiques';
import { photoPourLeSite, preparerEnseignes } from '../../src/partage/photos';
// Lot 3a (correction) : le site de la fiche qui attend l'enseigne.
const ICI = 'site:00000000-0000-4000-8000-000000000001';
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
  const premiere = obtenir('0', ICI);
  expect(obtenir('0', ICI)).toBe(premiere);
  for (let i = 1; i <= 33; i++) await obtenir(String(i), ICI);
  const formats = await obtenir('0', ICI);
  expect(lire).toHaveBeenCalledTimes(34);
  expect(formats.portrait).toBe(true);
  for (const image of [formats.fiche, formats.carree, formats.large]) {
    const m = await sharp(image).metadata();
    expect(m.format).toBe('webp');
    expect(m.exif).toBeUndefined();
  }
  lire.mockRejectedValueOnce(new Error('Retrait'));
  await expect(preparerEnseignes(lire)('0', ICI)).rejects.toThrow('Retrait');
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
    // Lot 3a (correction) : le lot reçoit le rattachement attendu de chaque image.
    obtenirVersionsPhotosPubliques: vi.fn(
      async (attendus: ReadonlyMap<string, string>) =>
        new Map([...attendus.keys()].map((id) => [id, 'v1'])),
    ),
    obtenirSourceMedia: vi.fn(async () => undefined),
    obtenirSourcePhotoPublique: vi.fn(async () => undefined),
    verifierSourceMedia: vi.fn(async () => true),
    verifierSourcePhotoPublique: vi.fn(async () => true),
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
    Object.assign(contexte.props, { attendu: ICI });
    const resultat = await fiche.GET(contexte);
    expect(resultat.headers.get('Content-Type')).toBe('image/webp');
    for (const forme of ['large', 'carree']) {
      Object.assign(contexte.props, { id, forme, attendu: ICI });
      const r = await vignette.GET(contexte);
      expect(r.headers.get('Content-Type')).toBe('image/webp');
    }
    // La lecture reçoit la version autorisée : l'adaptateur télécharge alors les chemins déjà lus, sans requête REST.
    expect(lire).toHaveBeenCalledExactlyOnceWith(id, 'v1');
  } finally {
    vi.doUnmock('../../src/infra/index');
    vi.unstubAllEnvs();
  }
});
